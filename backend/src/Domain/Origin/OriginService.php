<?php
declare(strict_types=1);

namespace App\Domain\Origin;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;

/**
 * Provenance ("origin") service.
 *
 * The origin system answers one question for every piece of content: "who
 * shared this first?". The rules that make it work:
 *
 *  1. A file (or a public text) gets exactly ONE origin record. It stores the
 *     content hash, the first sender and the moment it was first shared.
 *  2. Every later share of the same file creates a LINK (origin_links) to
 *     that same record - never a second record - so the original creator
 *     stays traceable through any number of reshares.
 *  3. Images are matched through a perceptual hash (content_fingerprints,
 *     kind = 'phash') with a Hamming distance of at most 10.
 *  4. Texts are matched through a normalised shingle/simhash comparison. A
 *     text shorter than `origin.quote_prompt_min_chars` never triggers the
 *     prompt, and a match above `origin.similarity_threshold` makes the API
 *     answer with a "similarity_warning" so the client can offer to quote
 *     instead of copying.
 *  5. Private conversations are only fingerprinted when the flag
 *     `origin.tracking_private` is on for the caller.
 */
final class OriginService
{
    /** Content type of an origin that tracks a file. */
    public const CONTENT_FILE = 'file';

    /** Content type of an origin that tracks a public text. */
    public const CONTENT_TEXT = 'text';

    /** Link type of the first (owning) share. */
    public const LINK_ORIGINAL = 'original';

    /** Link type of a reshare / forward. */
    public const LINK_RESHARE = 'reshare';

    /** Link type of a quote (a link, never a new origin). */
    public const LINK_QUOTE = 'quote';

    /** Feature flag that switches origin tracking on/off. */
    public const FLAG_TRACKING = 'origin.tracking';

    /** Feature flag that additionally allows tracking inside private chats. */
    public const FLAG_TRACKING_PRIVATE = 'origin.tracking_private';

    /** Feature flag that enables the similar-text prompt. */
    public const FLAG_SIMILARITY_PROMPT = 'origin.similarity_prompt';

    /** Feature flag that enables the /quote command. */
    public const FLAG_FIND_QUOTE = 'origin.find_quote';

    /** Feature flag that enables ownership disputes. */
    public const FLAG_DISPUTES = 'origin.disputes';

    /** Setting: similarity above which the user is warned. */
    public const SETTING_THRESHOLD = 'origin.similarity_threshold';

    /** Setting: texts shorter than this never trigger the prompt. */
    public const SETTING_MIN_CHARS = 'origin.quote_prompt_min_chars';

    /** Setting: how many matches /quote returns. */
    public const SETTING_MAX_QUOTE_RESULTS = 'origin.max_quote_results';

    /**
     * How many recent fingerprints are compared during a similarity check.
     * Bounded on purpose: the endpoint must answer immediately on a shared
     * host, and the newest content is the relevant one.
     */
    private const TEXT_CANDIDATE_LIMIT = 300;

    /**
     * Simhash pre-filter. Candidates whose simhash is further away than
     * this cannot reach the threshold with the other two estimators, so the
     * expensive full comparison is skipped.
     */
    private const SIMHASH_PREFILTER_DISTANCE = 24;

    /* ------------------------------------------------------------------ */
    /* Media origins                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Find the origin of a file by its exact content hash.
     *
     * @return array<string,mixed>|null
     */
    public static function findExactMatch(string $sha256): ?array
    {
        $sha256 = strtolower(trim($sha256));
        if ($sha256 === '') {
            return null;
        }
        return Db::one(
            'SELECT * FROM `origin_records` WHERE `content_hash` = ? ORDER BY `id` ASC LIMIT 1',
            [$sha256]
        );
    }

    /**
     * Find the origins whose perceptual hash is (nearly) identical.
     *
     * The Hamming distance is computed in PHP because neither MySQL nor
     * SQLite can compare two hex hashes bit by bit.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function findSimilarMedia(string $phash): array
    {
        $phash = trim($phash);
        if ($phash === '') {
            return [];
        }

        $rows = Db::all(
            'SELECT f.`origin_id`, f.`fingerprint`, f.`distance`, o.`media_id`, o.`first_sender_id`,
                    o.`first_shared_at`, o.`content_hash`, o.`visibility`, o.`is_disputed`
             FROM `content_fingerprints` f
             JOIN `origin_records` o ON o.`id` = f.`origin_id`
             WHERE f.`kind` = ? AND f.`fingerprint` IS NOT NULL AND f.`fingerprint` <> \'\'
             ORDER BY f.`id` DESC LIMIT 500',
            [self::FINGERPRINT_PHASH]
        );

        $out = [];
        foreach ($rows as $row) {
            $distance = Similarity::hammingDistance((string) $row['fingerprint'], $phash);
            if ($distance > Similarity::PHASH_MAX_DISTANCE) {
                continue;
            }
            $out[] = [
                'origin_id' => (int) $row['origin_id'],
                'media_id' => $row['media_id'] === null ? null : (int) $row['media_id'],
                'distance' => $distance,
                'similarity' => max(0.0, min(1.0, 1.0 - ($distance / Similarity::HASH_BITS))),
                'first_sender_id' => (int) $row['first_sender_id'],
                'first_shared_at' => (string) $row['first_shared_at'],
                'content_hash' => (string) $row['content_hash'],
                'visibility' => (string) $row['visibility'],
                'is_disputed' => (bool) $row['is_disputed'],
            ];
        }

        usort($out, static fn(array $a, array $b): int => $a['distance'] <=> $b['distance']);
        return $out;
    }

    /**
     * Register the origin of a media file.
     *
     * A file that was already registered keeps its origin - that is what
     * makes a reshare a link and not a new record. When the same content is
     * uploaded again under a new media id the existing origin is reused as
     * well, so "first shared by" always points at the true first sender.
     *
     * @return array<string,mixed> the origin record
     */
    public static function registerMedia(int $mediaId, string $sha256, ?string $phash, int $senderId): array
    {
        $media = Db::one('SELECT * FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$mediaId]);
        if ($media === null) {
            throw HttpException::notFound('That file does not exist.');
        }

        $sha256 = strtolower(trim($sha256));
        if ($sha256 === '') {
            $sha256 = strtolower(trim((string) ($media['sha256'] ?? '')));
        }
        $phash = $phash !== null ? trim($phash) : null;
        if ($phash === '') {
            $phash = null;
        }

        // 1. The media already knows its origin - reuse it.
        $originId = (int) ($media['origin_id'] ?? 0);
        if ($originId > 0) {
            $origin = Db::one('SELECT * FROM `origin_records` WHERE `id` = ? LIMIT 1', [$originId]);
            if ($origin !== null) {
                self::storeFingerprint($originId, self::FINGERPRINT_PHASH, $phash);
                if ($phash !== null && (string) ($media['phash'] ?? '') === '') {
                    Db::update('media', ['phash' => $phash], '`id` = ?', [$mediaId]);
                }
                return $origin;
            }
        }

        // 2. The very same content was shared before - attach to that origin.
        $existing = $sha256 !== '' ? self::findExactMatch($sha256) : null;
        if ($existing !== null && (string) ($existing['content_type'] ?? '') !== self::CONTENT_TEXT) {
            self::storeFingerprint((int) $existing['id'], self::FINGERPRINT_PHASH, $phash);
            Db::update('media', [
                'origin_id' => (int) $existing['id'],
                'phash' => $phash ?? ($media['phash'] ?? null),
            ], '`id` = ?', [$mediaId]);
            $existing['media_id'] = (int) $existing['media_id'] ?: $mediaId;
            return $existing;
        }

        // 3. A brand new file - this is the first time it is shared.
        $now = Db::now();
        $newOriginId = Db::insert('origin_records', [
            'content_hash' => $sha256 !== '' ? $sha256 : hash('sha256', (string) $mediaId),
            'content_type' => self::CONTENT_FILE,
            'media_id' => $mediaId,
            'first_sender_id' => $senderId,
            'first_shared_at' => $now,
            'visibility' => (string) ($media['visibility'] ?? 'private'),
            'is_disputed' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::storeFingerprint($newOriginId, self::FINGERPRINT_PHASH, $phash);
        Db::update('media', [
            'origin_id' => $newOriginId,
            'phash' => $phash ?? ($media['phash'] ?? null),
        ], '`id` = ?', [$mediaId]);

        $origin = Db::one('SELECT * FROM `origin_records` WHERE `id` = ? LIMIT 1', [$newOriginId]);
        return $origin ?? [];
    }

    /**
     * Link a reshare to an existing origin.
     *
     * The link is the whole point of the module: the content keeps one
     * origin while every share is recorded individually.
     */
    public static function linkReshare(
        int $originId,
        ?int $messageId,
        ?int $mediaId,
        ?int $postId,
        int $userId,
        string $linkType
    ): void {
        self::linkContent($originId, $messageId, $mediaId, $postId, null, $userId, $linkType);
    }

    /**
     * Link any content (message, media, post or comment) to an origin.
     */
    public static function linkContent(
        int $originId,
        ?int $messageId,
        ?int $mediaId,
        ?int $postId,
        ?int $commentId,
        int $userId,
        string $linkType
    ): void {
        if ($originId <= 0) {
            return;
        }
        Db::insert('origin_links', [
            'origin_id' => $originId,
            'message_id' => $messageId,
            'media_id' => $mediaId,
            'post_id' => $postId,
            'comment_id' => $commentId,
            'link_type' => $linkType,
            'created_by' => $userId,
            'created_at' => Db::now(),
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Text origins                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Register the origin of a public text (post, status, comment).
     *
     * The content hash is built from the NORMALISED text, so a text that
     * only differs in punctuation or capitalisation shares one origin.
     *
     * @return array<string,mixed>|null the origin record
     */
    public static function registerText(
        int $senderId,
        string $text,
        ?int $messageId = null,
        ?int $postId = null,
        ?int $commentId = null,
        string $visibility = 'public'
    ): ?array {
        $normalised = Similarity::normalise($text);
        if ($normalised === '') {
            return null;
        }

        $hash = hash('sha256', $normalised);
        $existing = Db::one(
            'SELECT * FROM `origin_records` WHERE `content_hash` = ? AND `content_type` = ? ORDER BY `id` ASC LIMIT 1',
            [$hash, self::CONTENT_TEXT]
        );
        if ($existing !== null) {
            self::storeFingerprint((int) $existing['id'], self::FINGERPRINT_SIMHASH, Similarity::simhash($normalised));
            return $existing;
        }

        $now = Db::now();
        $originId = Db::insert('origin_records', [
            'content_hash' => $hash,
            'content_type' => self::CONTENT_TEXT,
            'media_id' => null,
            'first_sender_id' => $senderId,
            'first_shared_at' => $now,
            'visibility' => $visibility,
            'is_disputed' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::storeFingerprint($originId, self::FINGERPRINT_SIMHASH, Similarity::simhash($normalised));
        self::linkContent($originId, $messageId, null, $postId, $commentId, $senderId, self::LINK_ORIGINAL);

        return Db::one('SELECT * FROM `origin_records` WHERE `id` = ? LIMIT 1', [$originId]);
    }

    /**
     * Check a text against the known origins.
     *
     * Returns null when nothing similar was found, otherwise the warning
     * object the client shows before the text is published.
     *
     * @return array<string,mixed>|null
     */
    public static function checkText(int $userId, string $text, ?int $messageId): ?array
    {
        if (!Settings::enabled(self::FLAG_SIMILARITY_PROMPT, $userId)) {
            return null;
        }

        // Short texts never trigger the prompt - the product decision is
        // stored in the settings registry, not hard coded.
        $minChars = Settings::settingInt(self::SETTING_MIN_CHARS, $userId, 160);
        if ($minChars > 0 && mb_strlen(trim($text)) < $minChars) {
            return null;
        }

        $normalised = Similarity::normalise($text);
        if ($normalised === '') {
            return null;
        }

        $threshold = self::threshold($userId);
        $queryFingerprint = Similarity::simhash($normalised);
        $best = null;
        $bestScore = 0.0;

        foreach (self::textCandidates($userId) as $candidate) {
            // The simhash is order insensitive, so it is the cheap way to
            // rule out a candidate: two texts that share three quarters of
            // their words always have a small Hamming distance.
            $fingerprint = (string) $candidate['fingerprint'];
            if ($fingerprint !== '') {
                $distance = Similarity::hammingDistance($fingerprint, $queryFingerprint);
                if ($distance > self::SIMHASH_PREFILTER_DISTANCE) {
                    continue;
                }
            }

            $score = Similarity::textSimilarity($candidate['text'], $normalised);
            if ($score <= $bestScore) {
                continue;
            }
            $bestScore = $score;
            $best = $candidate;
        }

        if ($best === null || $bestScore < $threshold) {
            return null;
        }

        $structure = Similarity::structureSimilarity($best['text'], $normalised);

        return self::warningPayload($best, $bestScore, $threshold, $messageId, $structure);
    }

    /**
     * Build the "this looks copied" payload the client renders.
     *
     * @param array<string,mixed> $candidate
     * @return array<string,mixed>
     */
    private static function warningPayload(
        array $candidate,
        float $score,
        float $threshold,
        ?int $messageId,
        float $structureSimilarity = 0.0
    ): array {
        $author = self::userSummary((int) $candidate['first_sender_id']);

        return [
            'original_message_id' => $candidate['message_id'],
            'original_post_id' => $candidate['post_id'],
            'original_comment_id' => $candidate['comment_id'],
            'original_origin_id' => (int) $candidate['origin_id'],
            'original_author' => (int) $candidate['first_sender_id'],
            'original_author_username' => $author['username'],
            'original_author_name' => $author['name'],
            'first_shared_by' => '@' . $author['username'],
            'first_shared_at' => (string) $candidate['first_shared_at'],
            'original_text' => Str::excerpt((string) $candidate['text'], 280),
            'similarity' => round($score, 4),
            'threshold' => round($threshold, 4),
            'action_required' => true,
            'message_id' => $messageId,
            'options' => [
                [
                    'key' => 'view_original',
                    'label' => 'View the original',
                    'target_id' => $candidate['post_id'] ?? $candidate['message_id'],
                    'target_type' => $candidate['post_id'] !== null ? 'post' : 'message',
                ],
                [
                    'key' => 'share_reference',
                    'label' => 'Share a reference to the original',
                    'target_id' => (int) $candidate['origin_id'],
                    'target_type' => 'origin',
                ],
                [
                    'key' => 'quote',
                    'label' => 'Quote the original',
                    'target_id' => $candidate['post_id'] ?? $candidate['message_id'],
                    'target_type' => $candidate['post_id'] !== null ? 'post' : 'message',
                ],
                [
                    'key' => 'upload_anyway',
                    'label' => 'Publish anyway',
                ],
            ],
        ];
    }

    /**
     * Collect the public texts a similarity check may be compared against.
     *
     * Only public posts are always visible. Messages inside a private chat
     * are only considered when the caller is a member of that chat and the
     * flag `origin.tracking_private` is enabled - otherwise the check would
     * leak the existence of a private text.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function textCandidates(int $userId): array
    {
        $rows = Db::all(
            'SELECT f.`origin_id`, f.`fingerprint`, o.`first_sender_id`, o.`first_shared_at`,
                    l.`message_id`, l.`post_id`, l.`comment_id`
             FROM `content_fingerprints` f
             JOIN `origin_records` o ON o.`id` = f.`origin_id`
             LEFT JOIN `origin_links` l ON l.`origin_id` = o.`id`
             WHERE f.`kind` = ? AND o.`content_type` = ? AND o.`is_disputed` = 0
             ORDER BY f.`id` DESC, l.`id` ASC LIMIT ?',
            [self::FINGERPRINT_SIMHASH, self::CONTENT_TEXT, self::TEXT_CANDIDATE_LIMIT]
        );

        $trackPrivate = Settings::enabled(self::FLAG_TRACKING_PRIVATE, $userId);
        $candidates = [];
        $seen = [];

        foreach ($rows as $row) {
            $originId = (int) $row['origin_id'];
            if (isset($seen[$originId])) {
                continue;
            }

            $text = self::originalTextOf($originId);
            if ($text === null || $text === '') {
                continue;
            }

            if (!self::isVisibleCandidate($row, $userId, $trackPrivate)) {
                continue;
            }

            $seen[$originId] = true;
            $candidates[] = [
                'origin_id' => $originId,
                'text' => $text,
                'fingerprint' => (string) ($row['fingerprint'] ?? ''),
                'first_sender_id' => (int) $row['first_sender_id'],
                'first_shared_at' => (string) $row['first_shared_at'],
                'message_id' => $row['message_id'] === null ? null : (int) $row['message_id'],
                'post_id' => $row['post_id'] === null ? null : (int) $row['post_id'],
                'comment_id' => $row['comment_id'] === null ? null : (int) $row['comment_id'],
            ];
        }

        return $candidates;
    }

    /**
     * The original text behind an origin (the first link wins).
     */
    private static function originalTextOf(int $originId): ?string
    {
        $link = Db::one(
            'SELECT `message_id`, `post_id`, `comment_id` FROM `origin_links`
             WHERE `origin_id` = ? ORDER BY `id` ASC LIMIT 1',
            [$originId]
        );
        if ($link === null) {
            return null;
        }
        if ($link['post_id'] !== null) {
            $post = Db::one('SELECT `body` FROM `posts` WHERE `id` = ? LIMIT 1', [(int) $link['post_id']]);
            return $post === null ? null : (string) ($post['body'] ?? '');
        }
        if ($link['message_id'] !== null) {
            $message = Db::one('SELECT `body` FROM `messages` WHERE `id` = ? LIMIT 1', [(int) $link['message_id']]);
            return $message === null ? null : (string) ($message['body'] ?? '');
        }
        if ($link['comment_id'] !== null) {
            $comment = Db::one('SELECT `body` FROM `comments` WHERE `id` = ? LIMIT 1', [(int) $link['comment_id']]);
            return $comment === null ? null : (string) ($comment['body'] ?? '');
        }
        return null;
    }

    /**
     * May the caller be told that this origin exists?
     *
     * @param array<string,mixed> $row
     */
    private static function isVisibleCandidate(array $row, int $userId, bool $trackPrivate): bool
    {
        if ($row['post_id'] !== null) {
            $post = Db::one('SELECT `visibility`, `author_id`, `deleted_at` FROM `posts` WHERE `id` = ? LIMIT 1', [(int) $row['post_id']]);
            if ($post === null || $post['deleted_at'] !== null) {
                return false;
            }
            if ((string) $post['visibility'] === 'public') {
                return true;
            }
            return (int) $post['author_id'] === $userId;
        }

        if ($row['message_id'] !== null) {
            if (!$trackPrivate) {
                return false;
            }
            return Db::exists(
                'conversation_members',
                '`conversation_id` = (SELECT `conversation_id` FROM `messages` WHERE `id` = ? LIMIT 1)
                 AND `user_id` = ? AND `status` = ?',
                [(int) $row['message_id'], $userId, 'active']
            );
        }

        if ($row['comment_id'] !== null) {
            $comment = Db::one(
                'SELECT c.`author_id`, p.`visibility`, p.`deleted_at` FROM `comments` c
                 JOIN `posts` p ON p.`id` = c.`post_id`
                 WHERE c.`id` = ? LIMIT 1',
                [(int) $row['comment_id']]
            );
            if ($comment === null || $comment['deleted_at'] !== null) {
                return false;
            }
            return (string) $comment['visibility'] === 'public' || (int) $comment['author_id'] === $userId;
        }

        return false;
    }

    /* ------------------------------------------------------------------ */
    /* Quotes                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Store the link between a quoting message and the message it quotes.
     *
     * A quote never creates a new origin: the quoted content keeps the
     * origin it already had.
     */
    public static function recordQuote(int $messageId, int $originalMessageId, ?int $originId, string $quotedText): void
    {
        Db::insert('quote_links', [
            'message_id' => $messageId,
            'original_message_id' => $originalMessageId,
            'origin_id' => $originId,
            'quoted_text' => $quotedText !== '' ? Str::excerpt($quotedText, 500) : null,
            'created_at' => Db::now(),
        ]);
    }

    /**
     * Search the texts the caller is allowed to quote.
     *
     * Only public posts and the caller's own conversations are searched, and
     * premium content the caller has not paid for is left out entirely.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function searchQuotable(string $query, int $userId, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $limit = max(1, min($limit, 50));
        $like = '%' . self::escapeLike($query) . '%';

        $out = [];

        // 1. Public posts.
        $posts = Db::all(
            'SELECT `id`, `author_id`, `body`, `created_at`, `origin_id` FROM `posts`
             WHERE `deleted_at` IS NULL AND `visibility` = ? AND `body` LIKE ?
             ORDER BY `id` DESC LIMIT ?',
            ['public', $like, $limit]
        );
        foreach ($posts as $post) {
            if (!self::hasPremiumAccess($userId, 'post', (int) $post['id'])) {
                continue;
            }
            $out[] = [
                'id' => (int) $post['id'],
                'type' => 'post',
                'author' => self::userSummary((int) $post['author_id']),
                'text' => (string) $post['body'],
                'created_at' => (string) $post['created_at'],
                'origin_id' => $post['origin_id'] === null ? null : (int) $post['origin_id'],
                'quote' => ['type' => 'post', 'id' => (int) $post['id']],
            ];
        }

        // 2. Messages inside the conversations the caller takes part in.
        $messages = Db::all(
            'SELECT m.`id`, m.`sender_id`, m.`body`, m.`created_at`, m.`origin_id`
             FROM `messages` m
             JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id`
             WHERE cm.`user_id` = ? AND cm.`status` = ? AND m.`deleted_at` IS NULL
               AND m.`body` IS NOT NULL AND m.`body` LIKE ?
             ORDER BY m.`id` DESC LIMIT ?',
            [$userId, 'active', $like, $limit]
        );
        foreach ($messages as $message) {
            if (!self::hasPremiumAccess($userId, 'message', (int) $message['id'])) {
                continue;
            }
            $out[] = [
                'id' => (int) $message['id'],
                'type' => 'message',
                'author' => self::userSummary((int) $message['sender_id']),
                'text' => (string) $message['body'],
                'created_at' => (string) $message['created_at'],
                'origin_id' => $message['origin_id'] === null ? null : (int) $message['origin_id'],
                'quote' => ['type' => 'message', 'id' => (int) $message['id']],
            ];
        }

        usort($out, static fn(array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        return array_slice($out, 0, $limit);
    }

    /**
     * Is the content behind this reference behind a paywall the caller has
     * not unlocked?
     */
    public static function hasPremiumAccess(int $userId, string $itemType, int $refId): bool
    {
        if ($refId <= 0) {
            return true;
        }

        // The premium module owns the paywall rules; when it is not
        // installed yet the same rules are applied locally.
        if (class_exists('\App\Domain\Premium\PremiumService')) {
            return \App\Domain\Premium\PremiumService::hasAccess($userId, $itemType, $refId);
        }

        $item = Db::one(
            'SELECT `id`, `creator_id` FROM `premium_items` WHERE `item_type` = ? AND `ref_id` = ? AND `is_active` = 1 LIMIT 1',
            [$itemType, $refId]
        );
        if ($item === null) {
            return true;
        }
        if ((int) $item['creator_id'] === $userId) {
            return true;
        }
        $unlock = Db::one(
            'SELECT `id` FROM `unlocks` WHERE `user_id` = ? AND `premium_item_id` = ?
             AND (`expires_at` IS NULL OR `expires_at` > ?) LIMIT 1',
            [$userId, (int) $item['id'], Db::now()]
        );
        return $unlock !== null;
    }

    /* ------------------------------------------------------------------ */
    /* Reading origins                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Load one origin record.
     *
     * @return array<string,mixed>|null
     */
    public static function find(int $originId): ?array
    {
        if ($originId <= 0) {
            return null;
        }
        return Db::one('SELECT * FROM `origin_records` WHERE `id` = ? LIMIT 1', [$originId]);
    }

    /**
     * Public shape of an origin record.
     *
     * @param array<string,mixed> $origin
     * @return array<string,mixed>
     */
    public static function shape(array $origin): array
    {
        $originId = (int) $origin['id'];
        $author = self::userSummary((int) $origin['first_sender_id']);

        return [
            'id' => $originId,
            'content_type' => (string) $origin['content_type'],
            'content_hash' => (string) $origin['content_hash'],
            'media_id' => $origin['media_id'] === null ? null : (int) $origin['media_id'],
            'first_sender' => $author,
            'first_shared_at' => (string) $origin['first_shared_at'],
            'visibility' => (string) $origin['visibility'],
            'is_disputed' => (bool) $origin['is_disputed'],
            'status' => (bool) $origin['is_disputed'] ? 'disputed' : 'verified',
            'links_count' => Db::count('origin_links', '`origin_id` = ?', [$originId]),
        ];
    }

    /**
     * The shares that belong to one origin.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function links(int $originId, int $limit = 25, int $offset = 0): array
    {
        $rows = Db::all(
            'SELECT l.*, u.`username` FROM `origin_links` l
             LEFT JOIN `users` u ON u.`id` = l.`created_by`
             WHERE l.`origin_id` = ? ORDER BY l.`id` DESC LIMIT ? OFFSET ?',
            [$originId, $limit, $offset]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'origin_id' => (int) $row['origin_id'],
                'link_type' => (string) $row['link_type'],
                'message_id' => $row['message_id'] === null ? null : (int) $row['message_id'],
                'media_id' => $row['media_id'] === null ? null : (int) $row['media_id'],
                'post_id' => $row['post_id'] === null ? null : (int) $row['post_id'],
                'comment_id' => $row['comment_id'] === null ? null : (int) $row['comment_id'],
                'shared_by' => [
                    'id' => (int) $row['created_by'],
                    'username' => (string) ($row['username'] ?? ''),
                ],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /** Fingerprint kind of a perceptual (image) hash. */
    public const FINGERPRINT_PHASH = 'phash';

    /** Fingerprint kind of a text simhash. */
    public const FINGERPRINT_SIMHASH = 'simhash';

    /**
     * The similarity threshold that applies to the caller.
     */
    public static function threshold(int $userId): float
    {
        $value = Settings::setting(self::SETTING_THRESHOLD, $userId);
        $threshold = is_numeric($value) ? (float) $value : 0.75;
        return max(0.0, min(1.0, $threshold));
    }

    /**
     * Store a fingerprint once - the same hash is never stored twice for an
     * origin.
     */
    private static function storeFingerprint(int $originId, string $kind, ?string $fingerprint): void
    {
        if ($originId <= 0 || $fingerprint === null || $fingerprint === '') {
            return;
        }
        $exists = Db::exists(
            'content_fingerprints',
            '`origin_id` = ? AND `kind` = ? AND `fingerprint` = ?',
            [$originId, $kind, $fingerprint]
        );
        if ($exists) {
            return;
        }
        Db::insert('content_fingerprints', [
            'origin_id' => $originId,
            'kind' => $kind,
            'fingerprint' => $fingerprint,
            'distance' => 0,
            'created_at' => Db::now(),
        ]);
    }

    /**
     * A short, safe summary of a user (used in the origin payloads).
     *
     * @return array<string,mixed>
     */
    public static function userSummary(int $userId): array
    {
        static $cache = [];
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }

        $user = Db::one('SELECT `id`, `username` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$userId]);
        $profile = null;
        try {
            $profile = Db::one('SELECT `display_name` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        } catch (\Throwable) {
            $profile = null;
        }

        $cache[$userId] = [
            'id' => $userId,
            'username' => (string) ($user['username'] ?? ''),
            'name' => (string) ($profile['display_name'] ?? ''),
        ];
        return $cache[$userId];
    }

    /** Escape the LIKE wildcards so a search term cannot break the query. */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
