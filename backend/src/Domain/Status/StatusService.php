<?php
declare(strict_types=1);

namespace App\Domain\Status;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Notifications\NotificationService;
use App\Domain\Rbac\GeographicAreaService;
use App\Domain\Rbac\RbacService;

/**
 * Statuses ("stories") that expire after a configurable number of hours.
 *
 * Supports multi-media story sequences, granular privacy controls, emoji
 * reactions, direct replies, mentions, and moderation reports.
 *
 * Two rules drive visibility:
 *   1. A status is never visible after `expires_at`.
 *   2. Visibility follows the author's privacy mode + privacy lists +
 *      the viewer's status mutes.
 */
final class StatusService
{
    public const TYPE_TEXT   = 'text';
    public const TYPE_IMAGE  = 'image';
    public const TYPE_VIDEO  = 'video';
    public const TYPE_GIF    = 'gif';
    public const TYPE_VOICE  = 'voice';

    /** @var string[] */
    public const TYPES = [self::TYPE_TEXT, self::TYPE_IMAGE, self::TYPE_VIDEO, self::TYPE_GIF, self::TYPE_VOICE];

    /** Privacy modes. */
    public const PRIVACY_EVERYONE   = 'everyone';
    public const PRIVACY_CONTACTS   = 'contacts';
    public const PRIVACY_FRIENDS    = 'friends';
    public const PRIVACY_FRIENDS_EXCEPT = 'friends_except';
    public const PRIVACY_ONLY_SHARE_WITH = 'only_share_with';
    public const PRIVACY_NOBODY     = 'nobody';

    /** @var string[] */
    public const PRIVACY_MODES = [
        self::PRIVACY_EVERYONE,
        self::PRIVACY_CONTACTS,
        self::PRIVACY_FRIENDS,
        self::PRIVACY_FRIENDS_EXCEPT,
        self::PRIVACY_ONLY_SHARE_WITH,
        self::PRIVACY_NOBODY,
    ];

    /** Reaction types. */
    public const REACTION_HEART = '\u{2764}';
    public const REACTION_LAUGH = '\u{1F606}';
    public const REACTION_WOW   = '\u{1F62E}';
    public const REACTION_SAD   = '\u{1F622}';
    public const REACTION_ANGRY = '\u{1F620}';
    public const REACTION_CELEBRATE = '\u{1F389}';

    /** @var string[] */
    public const REACTIONS = [
        self::REACTION_HEART, self::REACTION_LAUGH, self::REACTION_WOW,
        self::REACTION_SAD, self::REACTION_ANGRY, self::REACTION_CELEBRATE,
    ];

    /** Report reasons. */
    public const REPORT_SPAM        = 'spam';
    public const REPORT_SCAM        = 'scam';
    public const REPORT_HARASSMENT  = 'harassment';
    public const REPORT_HATE        = 'hate';
    public const REPORT_IMPERSONATION = 'impersonation';
    public const REPORT_NUDITY      = 'nudity';
    public const REPORT_VIOLENCE    = 'violence';
    public const REPORT_CHILD_SAFETY = 'child_safety';
    public const REPORT_ILLEGAL     = 'illegal';
    public const REPORT_OTHER       = 'other';

    /** @var string[] */
    public const REPORT_REASONS = [
        self::REPORT_SPAM, self::REPORT_SCAM, self::REPORT_HARASSMENT,
        self::REPORT_HATE, self::REPORT_IMPERSONATION, self::REPORT_NUDITY,
        self::REPORT_VIOLENCE, self::REPORT_CHILD_SAFETY, self::REPORT_ILLEGAL,
        self::REPORT_OTHER,
    ];

    /** Maximum length of status body / caption. */
    private const BODY_MAX = 700;

    /** The caption of a status with a picture or a video. */
    private const CAPTION_MAX = 300;

    /** Maximum number of media items in a single story sequence. */
    private const MAX_SEQUENCE_ITEMS = 30;

    /* ------------------------------------------------------------------ */
    /* Create                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Publish a status (single item or multi-media story sequence).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function create(int $userId, array $data): array
    {
        $type = strtolower(trim((string) ($data['type'] ?? self::TYPE_TEXT)));
        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::validation(['type' => 'Choose one of: ' . implode(', ', self::TYPES) . '.']);
        }

        self::requireFeatureForType($type);
        $body     = trim((string) ($data['body'] ?? ''));
        $caption  = trim((string) ($data['caption'] ?? ''));
        $background = trim((string) ($data['background'] ?? ''));
        $privacyMode = strtolower(trim((string) ($data['privacy_mode'] ?? self::PRIVACY_CONTACTS)));
        if (!in_array($privacyMode, self::PRIVACY_MODES, true)) {
            $privacyMode = self::PRIVACY_CONTACTS;
        }

        if ($type === self::TYPE_TEXT) {
            if ($body === '') {
                throw HttpException::validation(['body' => 'The status cannot be empty.']);
            }
            if (mb_strlen($body) > self::BODY_MAX) {
                throw HttpException::validation(['body' => 'The status is too long (max ' . self::BODY_MAX . ' characters).']);
            }
        } else {
            if ($body !== '' && mb_strlen($body) > self::BODY_MAX) {
                throw HttpException::validation(['body' => 'Caption is too long (max ' . self::BODY_MAX . ' characters).']);
            }
        }
        if ($caption !== '' && mb_strlen($caption) > self::CAPTION_MAX) {
            throw HttpException::validation(['caption' => 'The caption is too long (max ' . self::CAPTION_MAX . ' characters).']);
        }

        // The post this status is a share of.
        $sharedPostId = (int) ($data['shared_post_id'] ?? 0);
        $sharedPost = null;
        if ($sharedPostId > 0) {
            $sharedPost = Db::one(
                'SELECT `id`, `author_id`, `body`, `deleted_at` FROM `posts` WHERE `id` = ? LIMIT 1',
                [$sharedPostId]
            );
            if ($sharedPost === null || $sharedPost['deleted_at'] !== null) {
                throw HttpException::validation(['shared_post_id' => 'The post you are sharing does not exist.']);
            }
        }

        $now = Db::now();
        $expiresAt = self::expiry($userId);
        $storyGroupId = $data['story_group_id'] ?? null;
        if ($storyGroupId === null || $storyGroupId === '') {
            $storyGroupId = 'sg_' . $userId . '_' . $now;
        }

        // Determine sequence number: max + 1 for this user's active group.
        $seq = (int) Db::val(
            'SELECT COALESCE(MAX(`sequence_number`), 0) + 1 FROM `statuses`
             WHERE `user_id` = ? AND `story_group_id` = ? AND `deleted_at` IS NULL',
            [$userId, $storyGroupId], 1
        );

        Db::transaction(static function () use ($userId, $type, $body, $caption, $background,
                                                $privacyMode, $storyGroupId, $seq, $expiresAt, $now,
                                                $sharedPostId, $data): int {
            // The media of the status. A photo can carry a sound of its own,
            // so the list may hold a picture and a recording.
            $mediaItems = $data['media_ids'] ?? null;
            if ($mediaItems === null && isset($data['media_id']) && is_numeric($data['media_id'])) {
                $mediaItems = [(int) $data['media_id']];
            }
            $mediaItems = is_array($mediaItems)
                ? array_values(array_filter(array_map('intval', $mediaItems), static fn (int $id): bool => $id > 0))
                : [];
            $primaryMedia = $data['media_id'] ?? null;
            if ((!is_numeric($primaryMedia) || (int) $primaryMedia <= 0) && $mediaItems !== []) {
                $primaryMedia = $mediaItems[0];
            }

            $statusId = Db::insert('statuses', [
                'user_id'        => $userId,
                'type'           => $type,
                'body'           => $body !== '' ? $body : null,
                'caption'        => $caption !== '' ? $caption : null,
                'media_id'       => is_numeric($primaryMedia) ? (int) $primaryMedia : null,
                'background'     => $background !== '' ? $background : null,
                'story_group_id' => $storyGroupId,
                'sequence_number'=> $seq,
                'privacy_mode'   => $privacyMode,
                'shared_post_id' => $sharedPostId > 0 ? $sharedPostId : null,
                'is_public'      => 1,
                'expires_at'     => $expiresAt,
                'created_at'     => $now,
            ]);

            // Attach media items if provided (story sequence).
            if ($mediaItems !== []) {
                $position = 1;
                foreach ($mediaItems as $mediaId) {
                    $exists = Db::exists('media', '`id` = ? AND `deleted_at` IS NULL', [$mediaId]);
                    if (!$exists) {
                        continue;
                    }
                    Db::insert('status_media', [
                        'status_id'   => $statusId,
                        'media_id'    => $mediaId,
                        'position'    => $position,
                        'duration_ms' => $data['media_durations'][$position - 1] ?? null,
                        'created_at'  => $now,
                    ]);
                    $position++;
                }
            }

            // Mentions.
            $mentions = $data['mentions'] ?? null;
            if ($mentions !== null && is_array($mentions)) {
                foreach ($mentions as $mentionId) {
                    $mentionId = (int) $mentionId;
                    if ($mentionId <= 0 || $mentionId === $userId) {
                        continue;
                    }
                    $exists = Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$mentionId]);
                    if (!$exists) {
                        continue;
                    }
                    $already = Db::exists('status_mentions', '`status_id` = ? AND `user_id` = ?', [$statusId, $mentionId]);
                    if (!$already) {
                        Db::insert('status_mentions', [
                            'status_id' => $statusId,
                            'user_id'   => $mentionId,
                            'created_at'=> $now,
                        ]);
                    }
                }
            }

            return $statusId;
        });

        // Save privacy lists (friends_except / only_share_with).
        $privacyLists = $data['privacy_lists'] ?? null;
        if ($privacyLists !== null && is_array($privacyLists)) {
            self::setPrivacyLists($userId, $privacyMode, $privacyLists);
        }

        // Save privacy mode setting.
        self::setPrivacyMode($userId, $privacyMode);

        // Notify contacts of new status.
        self::notifyNewStatus($userId, (int) Db::val(
            'SELECT `id` FROM `statuses` WHERE `user_id` = ? AND `story_group_id` = ? AND `deleted_at` IS NULL ORDER BY `id` DESC LIMIT 1',
            [$userId, $storyGroupId], 0
        ));

        Audit::log('status.create', $userId, 'status', 0, [
            'type' => $type, 'privacy_mode' => $privacyMode, 'story_group_id' => $storyGroupId,
        ]);

        return self::findByGroup($storyGroupId, $userId);
    }

    /**
     * Edit a status - only the author may do that.
     *
     * A correction of the text carries the edited notice. Changing the
     * audience is not a correction, so it does not.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function update(int $statusId, int $userId, array $data): array
    {
        $status = self::find($statusId);
        if ($status === null || $status['deleted_at'] !== null) {
            throw HttpException::notFound('That status does not exist.');
        }
        if ((int) $status['user_id'] !== $userId) {
            throw HttpException::forbidden('You can only edit your own statuses.');
        }

        $changes = [];

        if (array_key_exists('body', $data)) {
            $body = trim((string) ($data['body'] ?? ''));
            if ($body === '' && empty($status['media_id'])) {
                throw HttpException::validation(['body' => 'The status cannot be empty.']);
            }
            if (mb_strlen($body) > self::BODY_MAX) {
                throw HttpException::validation(['body' => 'The status is too long (max ' . self::BODY_MAX . ' characters).']);
            }
            $newBody = $body !== '' ? $body : null;
            // Only a real correction carries the notice.
            if ($newBody !== ($status['body'] ?? null)) {
                $changes['body'] = $newBody;
                $changes['edited_at'] = Db::now();
            }
        }

        if (array_key_exists('caption', $data)) {
            $caption = trim((string) ($data['caption'] ?? ''));
            if (mb_strlen($caption) > self::CAPTION_MAX) {
                throw HttpException::validation(['caption' => 'The caption is too long (max ' . self::CAPTION_MAX . ' characters).']);
            }
            $newCaption = $caption !== '' ? $caption : null;
            if ($newCaption !== ($status['caption'] ?? null)) {
                $changes['caption'] = $newCaption;
                $changes['edited_at'] = $changes['edited_at'] ?? Db::now();
            }
        }

        if (array_key_exists('privacy_mode', $data)) {
            $privacyMode = strtolower(trim((string) ($data['privacy_mode'] ?? '')));
            if (!in_array($privacyMode, self::PRIVACY_MODES, true)) {
                throw HttpException::validation(['privacy_mode' => 'Choose one of: ' . implode(', ', self::PRIVACY_MODES) . '.']);
            }
            if ($privacyMode !== (string) ($status['privacy_mode'] ?? '')) {
                $changes['privacy_mode'] = $privacyMode;
            }
        }

        if ($changes !== []) {
            Db::update('statuses', $changes, '`id` = ?', [$statusId]);
            Audit::log('status.update', $userId, 'status', $statusId, [
                'fields' => array_values(array_diff(array_keys($changes), ['edited_at'])),
            ]);
        }

        $fresh = self::find($statusId);
        $media = self::mediaFor([$statusId]);
        return self::shape($fresh ?? [], $userId, $media[$statusId] ?? []);
    }

    /**
     * Get all statuses in a story group (sequence).
     */
    public static function findByGroup(string $storyGroupId, int $viewerId): array
    {
        $rows = Db::all(
            'SELECT s.*, u.`username`, p.`display_name`, p.`status_visibility`
             FROM `statuses` s
             JOIN `users` u ON u.`id` = s.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = s.`user_id`
             WHERE s.`story_group_id` = ?
               AND s.`deleted_at` IS NULL
               AND s.`expires_at` > ?
             ORDER BY s.`sequence_number` ASC',
            [$storyGroupId, Db::now()]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row, $viewerId);
        }
        return $items;
    }

    /**
     * Get a single status with its media items.
     */
    public static function find(int $statusId): ?array
    {
        return Db::one('SELECT * FROM `statuses` WHERE `id` = ? LIMIT 1', [$statusId]);
    }

    /**
     * Get media items for a status, ordered by position.
     */
    public static function media(int $statusId): array
    {
        return Db::all(
            'SELECT sm.*, m.`storage_path`, m.`thumb_path`, m.`mime_type`, m.`kind`, m.`width`, m.`height`, m.`duration_ms`
             FROM `status_media` sm
             JOIN `media` m ON m.`id` = sm.`media_id`
             WHERE sm.`status_id` = ? AND m.`deleted_at` IS NULL
             ORDER BY sm.`position` ASC',
            [$statusId]
        );
    }

    /**
     * The media of several statuses in one query.
     *
     * The list of the statuses needs the pictures of the story rings and the
     * viewer needs the file of the status, so the media is fetched in one go
     * instead of one query per status.
     *
     * The path on the disk is not sent to the browser: the file is fetched
     * through the media endpoint, like everywhere else in the app.
     *
     * @param int[] $statusIds
     * @return array<int,array<int,array<string,mixed>>>
     */
    public static function mediaFor(array $statusIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $statusIds)));
        if ($ids === []) {
            return [];
        }

        $rows = Db::all(
            'SELECT sm.`status_id`, sm.`position`, sm.`duration_ms`, m.`id`, m.`kind`, m.`mime_type`,
                    m.`original_name`, m.`width`, m.`height`
             FROM `status_media` sm
             JOIN `media` m ON m.`id` = sm.`media_id`
             WHERE sm.`status_id` IN (' . self::placeholders($ids) . ')
               AND m.`deleted_at` IS NULL
             ORDER BY sm.`status_id` ASC, sm.`position` ASC',
            $ids
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['status_id']][] = [
                'id'             => (int) $row['id'],
                'position'       => (int) $row['position'],
                'kind'           => (string) $row['kind'],
                'mime_type'      => (string) $row['mime_type'],
                'original_name'  => (string) $row['original_name'],
                'width'          => $row['width'] === null ? null : (int) $row['width'],
                'height'         => $row['height'] === null ? null : (int) $row['height'],
                'duration_ms'    => $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
            ];
        }
        return $out;
    }

    /** @param int[] $ids */
    private static function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }

    /* ------------------------------------------------------------------ */
    /* Reads                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The statuses the viewer may see: their own plus allowed contacts.
     * Groups by story_group_id so the client can render story sequences.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listForViewer(int $viewerId, int $limit, int $offset): array
    {
        $now = Db::now();

        $rows = Db::all(
            'SELECT s.*, u.`username`, p.`display_name`, p.`status_visibility`
             FROM `statuses` s
             JOIN `users` u ON u.`id` = s.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = s.`user_id`
             WHERE s.`deleted_at` IS NULL
               AND s.`expires_at` > ?
               AND s.`user_id` NOT IN (SELECT `target_user_id` FROM `status_mutes` WHERE `user_id` = ?)
               AND (s.`user_id` = ?
                    OR p.`status_visibility` = \'everyone\'
                    OR s.`user_id` IN (SELECT `contact_id` FROM `contacts` WHERE `owner_id` = ? AND `status` = \'accepted\')
                    OR s.`user_id` IN (SELECT `owner_id` FROM `contacts` WHERE `contact_id` = ? AND `status` = \'accepted\'))
             ORDER BY s.`id` DESC
             LIMIT ? OFFSET ?',
            [$now, $viewerId, $viewerId, $viewerId, $viewerId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $authorId = (int) $row['user_id'];
            $visibility = self::resolvePrivacyMode($authorId);
            if (!self::isVisible($visibility, $authorId, $viewerId)) {
                continue;
            }
            $items[] = self::shape($row, $viewerId);
        }

        // The media of every status of the list, in one query.
        $media = self::mediaFor(array_map(static fn (array $item): int => (int) $item['id'], $items));
        foreach ($items as $index => $item) {
            $items[$index]['media'] = array_values($media[(int) $item['id']] ?? []);
        }

        $total = count($items);

        return ['items' => array_slice($items, $offset, $limit), 'total' => $total];
    }

    /**
     * The statuses of one person that the viewer may see.
     *
     * The privacy of every status is the one it was published with, so a
     * status that was shared with everybody stays visible even when the
     * person changes their default afterwards.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function forUser(int $userId, int $viewerId, int $limit = 30, int $offset = 0): array
    {
        $rows = Db::all(
            'SELECT s.*, u.`username`, p.`display_name`, p.`status_visibility`
             FROM `statuses` s
             JOIN `users` u ON u.`id` = s.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = s.`user_id`
             WHERE s.`user_id` = ?
               AND s.`deleted_at` IS NULL
               AND s.`expires_at` > ?
             ORDER BY s.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, Db::now(), $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $authorId = (int) $row['user_id'];
            $mode = (string) ($row['privacy_mode'] ?? '');
            if (!in_array($mode, self::PRIVACY_MODES, true)) {
                $mode = self::resolvePrivacyMode($authorId);
            }
            if (!self::isVisible($mode, $authorId, $viewerId)) {
                continue;
            }
            $items[] = self::shape($row, $viewerId);
        }

        $media = self::mediaFor(array_map(static fn (array $item): int => (int) $item['id'], $items));
        foreach ($items as $index => $item) {
            $items[$index]['media'] = array_values($media[(int) $item['id']] ?? []);
        }

        return $items;
    }

    /**
     * A status the viewer is allowed to open.
     */
    public static function viewable(int $statusId, int $viewerId): ?array
    {
        $status = self::find($statusId);
        if ($status === null || $status['deleted_at'] !== null) {
            return null;
        }
        if (strtotime((string) $status['expires_at']) <= time()) {
            return null;
        }
        $authorId = (int) $status['user_id'];
        if (self::isMuted($viewerId, $authorId)) {
            return null;
        }
        if ($authorId === $viewerId) {
            return $status;
        }
        $visibility = self::resolvePrivacyMode($authorId);
        if (!self::isVisible($visibility, $authorId, $viewerId)) {
            return null;
        }
        return $status;
    }

    /**
     * The full story for a user (all their active status groups).
     */
    public static function storyForUser(int $authorId, int $viewerId): array
    {
        $now = Db::now();
        $groups = Db::all(
            'SELECT DISTINCT s.`story_group_id` AS `story_group_id`,
                    MAX(s.`id`) AS `latest_status_id`,
                    MAX(s.`expires_at`) AS `expires_at`,
                    COUNT(*) AS `item_count`
             FROM `statuses` s
             WHERE s.`user_id` = ?
               AND s.`deleted_at` IS NULL
               AND s.`expires_at` > ?
             GROUP BY s.`story_group_id`
             ORDER BY MAX(s.`id`) DESC',
            [$authorId, $now]
        );

        $items = [];
        foreach ($groups as $g) {
            $statusId = (int) $g['latest_status_id'];
            $status = self::viewable($statusId, $viewerId);
            if ($status === null) {
                continue;
            }
            $mediaItems = self::mediaFor([$statusId])[$statusId] ?? [];
            $items[] = [
                'story_group_id' => (string) $g['story_group_id'],
                'latest_status_id' => $statusId,
                'expires_at' => (string) $g['expires_at'],
                'item_count' => (int) $g['item_count'],
                'media_count' => count($mediaItems),
                'status' => self::shape($status, $viewerId, $mediaItems),
            ];
        }

        return $items;
    }

    /**
     * The view list of a status (owner only).
     */
    public static function views(int $statusId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `status_views` WHERE `status_id` = ?', [$statusId], 0);
        $rows = Db::all(
            'SELECT sv.*, u.`username`, p.`display_name`, p.`avatar_path` AS `avatar_url`
             FROM `status_views` sv
             JOIN `users` u ON u.`id` = sv.`viewer_id`
             LEFT JOIN `profiles` p ON p.`user_id` = sv.`viewer_id`
             WHERE sv.`status_id` = ?
             ORDER BY sv.`id` DESC
             LIMIT ? OFFSET ?',
            [$statusId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * The number of times a status was viewed.
     */
    public static function viewCount(int $statusId): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM `status_views` WHERE `status_id` = ?', [$statusId], 0);
    }

    /* ------------------------------------------------------------------ */
    /* Views                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Record that a viewer opened a status.
     */
    public static function recordView(int $statusId, int $viewerId, int $durationMs = 0): array
    {
        $exists = Db::exists('status_views', '`status_id` = ? AND `viewer_id` = ?', [$statusId, $viewerId]);
        if (!$exists) {
            Db::insert('status_views', [
                'status_id'   => $statusId,
                'viewer_id'   => $viewerId,
                'viewed_at'   => Db::now(),
                'duration_ms' => $durationMs > 0 ? $durationMs : null,
            ]);
        }
        return ['viewed' => true, 'view_count' => self::viewCount($statusId)];
    }

    /* ------------------------------------------------------------------ */
    /* Reactions                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Add or remove an emoji reaction on a status.
     */
    public static function react(int $statusId, int $userId, string $emoji): array
    {
        if (!in_array($emoji, self::REACTIONS, true)) {
            throw HttpException::validation(['emoji' => 'Invalid emoji.']);
        }

        $status = self::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $exists = Db::exists('status_reactions', '`status_id` = ? AND `user_id` = ? AND `emoji` = ?',
            [$statusId, $userId, $emoji]);

        if ($exists) {
            Db::delete('status_reactions', '`status_id` = ? AND `user_id` = ? AND `emoji` = ?',
                [$statusId, $userId, $emoji]);
            $action = 'removed';
        } else {
            Db::insert('status_reactions', [
                'status_id' => $statusId,
                'user_id'   => $userId,
                'emoji'     => $emoji,
                'created_at'=> Db::now(),
            ]);
            $action = 'added';

            // Notify the author (unless reacting to own status).
            $authorId = (int) $status['user_id'];
            if ($authorId !== $userId) {
                $reactor = Db::one('SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
                $name = (string) ($reactor['username'] ?? 'Someone');
                NotificationService::notifyOne(
                    $authorId,
                    NotificationService::TYPE_STATUS_REACTION,
                    $name . ' reacted to your status',
                    $emoji,
                    ['status_id' => $statusId, 'emoji' => $emoji]
                );
            }
        }

        return ['action' => $action, 'status_id' => $statusId, 'emoji' => $emoji];
    }

    /**
     * Get all reactions for a status.
     */
    public static function reactions(int $statusId): array
    {
        $rows = Db::all(
            'SELECT `emoji`, COUNT(*) AS `count`,
                    GROUP_CONCAT(`user_id`) AS `user_ids`
             FROM `status_reactions`
             WHERE `status_id` = ?
             GROUP BY `emoji`',
            [$statusId]
        );

        return array_map(static function (array $r): array {
            return [
                'emoji' => (string) $r['emoji'],
                'count' => (int) $r['count'],
                'user_ids' => $r['user_ids'] !== null ? explode(',', (string) $r['user_ids']) : [],
            ];
        }, $rows);
    }

    /* ------------------------------------------------------------------ */
    /* Replies                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Reply to a status (direct message to the author).
     */
    public static function reply(int $statusId, int $userId, string $body, ?int $mediaId = null): array
    {
        $status = self::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $authorId = (int) $status['user_id'];
        if ($userId === $authorId) {
            throw HttpException::validation(['body' => 'You cannot reply to your own status.']);
        }

        $body = trim($body);
        if ($body === '' && $mediaId === null) {
            throw HttpException::validation(['body' => 'Reply cannot be empty.']);
        }

        $now = Db::now();
        $id = Db::insert('status_replies', [
            'status_id'  => $statusId,
            'reply_to_id'=> $authorId,
            'body'       => $body !== '' ? $body : null,
            'media_id'   => $mediaId,
            'created_at' => $now,
        ]);

        // Notify the author.
        $sender = Db::one('SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        $name = (string) ($sender['username'] ?? 'Someone');
        $preview = $body !== '' ? mb_substr($body, 0, 100) : 'Media';
        NotificationService::notifyOne(
            $authorId,
            NotificationService::TYPE_STATUS_REPLY,
            $name . ' replied to your status',
            $preview,
            ['status_id' => $statusId, 'reply_id' => $id]
        );

        Audit::log('status.reply', $userId, 'status_reply', $id, [
            'status_id' => $statusId, 'reply_to_id' => $authorId,
        ]);

        return ['id' => (int) $id, 'status_id' => $statusId, 'reply_to_id' => $authorId];
    }

    /**
     * Get replies for a status (author only).
     */
    public static function replies(int $statusId, int $userId, int $limit = 50, int $offset = 0): array
    {
        $status = self::find($statusId);
        if ($status === null || (int) $status['user_id'] !== $userId) {
            throw HttpException::forbidden('Only the author can see replies.');
        }

        $total = (int) Db::val('SELECT COUNT(*) FROM `status_replies` WHERE `status_id` = ? AND `deleted_at` IS NULL', [$statusId], 0);
        $rows = Db::all(
            'SELECT sr.*, u.`username`, p.`display_name`, p.`avatar_path` AS `avatar_url`
             FROM `status_replies` sr
             JOIN `users` u ON u.`id` = sr.`reply_to_id`
             LEFT JOIN `profiles` p ON p.`user_id` = sr.`reply_to_id`
             WHERE sr.`status_id` = ? AND sr.`deleted_at` IS NULL
             ORDER BY sr.`id` DESC
             LIMIT ? OFFSET ?',
            [$statusId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /* ------------------------------------------------------------------ */
    /* Mentions                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Get users mentioned in a status.
     */
    public static function mentions(int $statusId): array
    {
        return Db::all(
            'SELECT sm.*, u.`username`, p.`display_name`
             FROM `status_mentions` sm
             JOIN `users` u ON u.`id` = sm.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = sm.`user_id`
             WHERE sm.`status_id` = ?
             ORDER BY sm.`id` ASC',
            [$statusId]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Privacy                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Set the privacy mode for a user's statuses.
     */
    public static function setPrivacyMode(int $userId, string $privacyMode): void
    {
        if (!in_array($privacyMode, self::PRIVACY_MODES, true)) {
            throw HttpException::validation(['privacy_mode' => 'Invalid privacy mode.']);
        }
        $now = Db::now();
        $existing = Db::one('SELECT `id` FROM `status_privacy_settings` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($existing !== null) {
            Db::update('status_privacy_settings', ['privacy_mode' => $privacyMode, 'updated_at' => $now], '`id` = ?', [(int) $existing['id']]);
        } else {
            Db::insert('status_privacy_settings', ['user_id' => $userId, 'privacy_mode' => $privacyMode, 'updated_at' => $now]);
        }
    }

    /**
     * Set the privacy exclusion/inclusion lists.
     */
    public static function setPrivacyLists(int $userId, string $privacyMode, array $lists): void
    {
        // Clear existing lists for this user.
        Db::delete('status_privacy_lists', '`user_id` = ?', [$userId]);

        $now = Db::now();
        foreach ($lists as $item) {
            $listType = strtolower(trim((string) ($item['list_type'] ?? '')));
            $targetId = isset($item['target_user_id']) ? (int) $item['target_user_id'] : 0;
            if ($listType === '' || $targetId <= 0 || $targetId === $userId) {
                continue;
            }
            if ($privacyMode === self::PRIVACY_FRIENDS_EXCEPT && $listType !== 'except') {
                continue;
            }
            if ($privacyMode === self::PRIVACY_ONLY_SHARE_WITH && $listType !== 'only') {
                continue;
            }
            $exists = Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$targetId]);
            if (!$exists) {
                continue;
            }
            $already = Db::exists('status_privacy_lists', '`user_id` = ? AND `list_type` = ? AND `target_user_id` = ?', [$userId, $listType, $targetId]);
            if (!$already) {
                Db::insert('status_privacy_lists', [
                    'user_id'       => $userId,
                    'list_type'     => $listType,
                    'target_user_id'=> $targetId,
                    'created_at'    => $now,
                ]);
            }
        }
    }

    /**
     * Get the resolved privacy mode for a user (from settings table, fallback to profile).
     */
    public static function resolvePrivacyMode(int $userId): string
    {
        $row = Db::one('SELECT `privacy_mode` FROM `status_privacy_settings` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $mode = (string) ($row['privacy_mode'] ?? '');
        return in_array($mode, self::PRIVACY_MODES, true) ? $mode : self::PRIVACY_CONTACTS;
    }

    /**
     * Whether a viewer may see the status of an author under the given privacy mode.
     */
    public static function isVisible(string $privacyMode, int $authorId, int $viewerId): bool
    {
        if ($authorId === $viewerId) {
            return true;
        }
        if ($privacyMode === self::PRIVACY_NOBODY) {
            return false;
        }
        if ($privacyMode === self::PRIVACY_EVERYONE) {
            return true;
        }
        if ($privacyMode === self::PRIVACY_CONTACTS || $privacyMode === self::PRIVACY_FRIENDS) {
            return self::areContacts($authorId, $viewerId);
        }
        if ($privacyMode === self::PRIVACY_FRIENDS_EXCEPT) {
            if (!self::areContacts($authorId, $viewerId)) {
                return false;
            }
            $excepted = Db::one('SELECT 1 FROM `status_privacy_lists` WHERE `user_id` = ? AND `list_type` = ? AND `target_user_id` = ? LIMIT 1',
                [$authorId, 'except', $viewerId]);
            return $excepted === null;
        }
        if ($privacyMode === self::PRIVACY_ONLY_SHARE_WITH) {
            $only = Db::one('SELECT 1 FROM `status_privacy_lists` WHERE `user_id` = ? AND `list_type` = ? AND `target_user_id` = ? LIMIT 1',
                [$authorId, 'only', $viewerId]);
            return $only !== null;
        }
        return false;
    }

    /**
     * Contact rows are stored one direction per row; an accepted link in
     * either direction means the two users are contacts.
     */
    private static function areContacts(int $a, int $b): bool
    {
        if ($a === $b) {
            return false;
        }
        return Db::exists(
            'contacts',
            '((`owner_id` = ? AND `contact_id` = ?) OR (`owner_id` = ? AND `contact_id` = ?)) AND `status` = ?',
            [$a, $b, $b, $a, 'accepted']
        );
    }

    /* ------------------------------------------------------------------ */
    /* Delete                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Delete a status (owner or moderator). Soft delete.
     */
    public static function delete(int $statusId, int $actorId): void
    {
        $status = self::find($statusId);
        if ($status === null || $status['deleted_at'] !== null) {
            throw HttpException::notFound('Status not found.');
        }
        $authorId = (int) $status['user_id'];
        if ($actorId !== $authorId && !RbacService::hasRole($actorId, 'super_admin') && !RbacService::hasRole($actorId, 'admin')) {
            throw HttpException::forbidden('You can only delete your own status.');
        }
        Db::transaction(static function () use ($statusId): void {
            Db::delete('status_views', '`status_id` = ?', [$statusId]);
            Db::delete('status_reactions', '`status_id` = ?', [$statusId]);
            Db::delete('status_replies', '`status_id` = ?', [$statusId]);
            Db::delete('status_mentions', '`status_id` = ?', [$statusId]);
            Db::delete('status_media', '`status_id` = ?', [$statusId]);
            Db::update('statuses', ['deleted_at' => Db::now()], '`id` = ?', [$statusId]);
        });
    }

    /* ------------------------------------------------------------------ */
    /* Mutes                                                                */
    /* ------------------------------------------------------------------ */

    public static function mute(int $userId, int $targetUserId): array
    {
        if ($userId === $targetUserId) {
            throw HttpException::validation(['user_id' => 'You cannot mute yourself.']);
        }
        $exists = Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$targetUserId]);
        if (!$exists) {
            throw HttpException::notFound('That user does not exist.');
        }
        $exists = Db::exists('status_mutes', '`user_id` = ? AND `target_user_id` = ?', [$userId, $targetUserId]);
        if (!$exists) {
            Db::insert('status_mutes', [
                'user_id' => $userId,
                'target_user_id' => $targetUserId,
                'created_at' => Db::now(),
            ]);
        }
        return ['muted' => true, 'user_id' => $targetUserId];
    }

    public static function unmute(int $userId, int $targetUserId): array
    {
        $exists = Db::exists('status_mutes', '`user_id` = ? AND `target_user_id` = ?', [$userId, $targetUserId]);
        if (!$exists) {
            throw HttpException::notFound('That user is not muted.');
        }
        Db::delete('status_mutes', '`user_id` = ? AND `target_user_id` = ?', [$userId, $targetUserId]);
        return ['muted' => false, 'user_id' => $targetUserId];
    }

    public static function isMuted(int $userId, int $targetUserId): bool
    {
        return Db::exists('status_mutes', '`user_id` = ? AND `target_user_id` = ?', [$userId, $targetUserId]);
    }

    public static function muted(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `status_mutes` WHERE `user_id` = ?', [$userId], 0);
        $rows = Db::all(
            'SELECT sm.*, u.`username`, p.`display_name`
             FROM `status_mutes` sm
             JOIN `users` u ON u.`id` = sm.`target_user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = sm.`target_user_id`
             WHERE sm.`user_id` = ?
             ORDER BY sm.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /* ------------------------------------------------------------------ */
    /* Expiry                                                               */
    /* ------------------------------------------------------------------ */

    public static function expiry(int $userId): string
    {
        $hours = max(1, Settings::settingInt('chat.status_expire_hours', $userId, 24));
        return gmdate('Y-m-d H:i:s', time() + $hours * 3600);
    }

    /* ------------------------------------------------------------------ */
    /* Shaping                                                              */
    /* ------------------------------------------------------------------ */

    public static function shape(array $row, ?int $viewerId = null, array $media = []): array
    {
        $isOwner = $viewerId !== null && (int) ($row['user_id'] ?? 0) === $viewerId;
        return [
            'id'             => (int) ($row['id'] ?? 0),
            'user_id'        => (int) ($row['user_id'] ?? 0),
            'type'           => (string) ($row['type'] ?? self::TYPE_TEXT),
            'body'           => $row['body'] ?? null,
            'caption'        => $row['caption'] ?? null,
            'media_id'       => isset($row['media_id']) && $row['media_id'] !== null ? (int) $row['media_id'] : null,
            'background'     => $row['background'] ?? null,
            'story_group_id' => $row['story_group_id'] ?? null,
            'sequence_number'=> (int) ($row['sequence_number'] ?? 1),
            'privacy_mode'   => (string) ($row['privacy_mode'] ?? self::PRIVACY_CONTACTS),
            // The post this status is a share of.
            'shared_post_id' => isset($row['shared_post_id']) && $row['shared_post_id'] !== null
                ? (int) $row['shared_post_id']
                : null,
            'expires_at'     => (string) ($row['expires_at'] ?? ''),
            'created_at'     => (string) ($row['created_at'] ?? ''),
            // The notice of the edit: the app shows that the status was
            // corrected after it was published.
            'edited_at'      => isset($row['edited_at']) && $row['edited_at'] !== null
                ? (string) $row['edited_at']
                : null,
            'edited'         => !empty($row['edited_at']),
            'author'         => [
                'id'    => (int) ($row['user_id'] ?? 0),
                'username' => isset($row['username']) ? (string) $row['username'] : null,
                'name'   => isset($row['display_name']) ? (string) $row['display_name'] : null,
            ],
            'view_count'     => isset($row['view_count']) ? (int) $row['view_count'] : null,
            'is_owner'       => $isOwner,
            'can_react'      => !$isOwner,
            'can_reply'      => !$isOwner,
            // The pictures, the sound and the video of the status. The files
            // themselves are fetched through the media endpoint.
            'media'          => array_values($media),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    private static function requireFeatureForType(string $type): void
    {
        $flag = 'status.' . $type;
        $resolved = Settings::resolveFlag($flag, null);
        if (!$resolved['enabled']) {
            throw HttpException::featureDisabled($flag, sprintf('"%s" statuses are not available.', $type));
        }
    }

    private static function notifyNewStatus(int $authorId, int $statusId): void
    {
        // Find contacts to notify (limit to avoid spam). The limit sits on
        // the whole union: a limit inside the brackets is a syntax error on
        // SQLite and only works on MySQL.
        $contacts = Db::all(
            'SELECT `contact_id` AS `id` FROM `contacts` WHERE `owner_id` = ? AND `status` = ?
             UNION
             SELECT `owner_id` AS `id` FROM `contacts` WHERE `contact_id` = ? AND `status` = ?
             LIMIT 200',
            [$authorId, 'accepted', $authorId, 'accepted']
        );

        $author = Db::one('SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1', [$authorId]);
        $name = (string) ($author['username'] ?? 'Someone');

        foreach ($contacts as $c) {
            $viewerId = (int) $c['id'];
            // Skip if muted.
            if (self::isMuted($viewerId, $authorId)) {
                continue;
            }
            // Resolve privacy for this viewer.
            $privacyMode = self::resolvePrivacyMode($authorId);
            if (!self::isVisible($privacyMode, $authorId, $viewerId)) {
                continue;
            }
            NotificationService::notifyOne(
                $viewerId,
                NotificationService::TYPE_NEW_STATUS,
                $name . ' posted a new status',
                'Tap to view',
                ['status_id' => $statusId, 'author_id' => $authorId]
            );
        }
    }
}
