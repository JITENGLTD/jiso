<?php
declare(strict_types=1);

namespace App\Domain\Feed;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;
use App\Domain\Origin\OriginService;
use App\Domain\Premium\PremiumService;
use App\Domain\Verification\VerificationService;

/**
 * Feed posts.
 *
 * A post is the "Facebook style" entry of the app: a text, some media and a
 * visibility. Three rules shape everything in here:
 *
 *  - Visibility is enforced on every read: a private post is only visible to
 *    its author, a friends post to the contacts of the author.
 *  - Only the author may edit or delete a post - moderators and admins may
 *    delete any post.
 *  - A post that reuses media somebody else shared stays linked to the
 *    origin of that media, so the first sharer remains traceable.
 */
final class PostService
{
    /** Visible to everybody. */
    public const VISIBILITY_PUBLIC = 'public';

    /** Visible to the contacts of the author. */
    public const VISIBILITY_FRIENDS = 'friends';

    /** Visible to the author only. */
    public const VISIBILITY_PRIVATE = 'private';

    /** The visibilities a post may have. */
    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_FRIENDS, self::VISIBILITY_PRIVATE];

    /** Feature flag: publishing posts at all. */
    public const FLAG_POSTS = 'feed.posts';

    /** Feature flag: posts that everybody may see. */
    public const FLAG_PUBLIC_POSTS = 'feed.public_posts';

    /** Feature flag: posts that only contacts may see. */
    public const FLAG_FRIENDS_POSTS = 'feed.friends_posts';

    /** Longest post body. */
    public const MAX_BODY_LENGTH = 5000;

    /** How many media files one post may carry. */
    public const MAX_MEDIA = 10;

    /**
     * Publish a post.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed> the post and (optionally) a similarity warning
     */
    public static function create(int $userId, array $input): array
    {
        $body = trim((string) ($input['body'] ?? ''));
        $mediaIds = self::normaliseMediaIds($input['media_ids'] ?? []);

        if ($body === '' && $mediaIds === []) {
            throw HttpException::validation(['body' => 'Write something or attach a file.']);
        }
        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw HttpException::validation(['body' => 'A post may not be longer than ' . self::MAX_BODY_LENGTH . ' characters.']);
        }

        // The price of the post. Only a verified member may sell a post.
        $priceUnits = (int) ($input['price_units'] ?? 0);
        if ($priceUnits > 0 && !VerificationService::isVerified($userId)) {
            throw HttpException::forbidden('Only a verified member can put a price on a post.');
        }
        if ($priceUnits < 0) {
            throw HttpException::validation(['price_units' => 'The price cannot be negative.']);
        }

        // How long the access lasts: "permanent" is the lifetime access, and
        // "timed" is the one time access that expires after a number of hours.
        $accessMode = self::accessMode((string) ($input['access_mode'] ?? PremiumService::ACCESS_PERMANENT));
        $durationHours = (int) ($input['duration_hours'] ?? 0);
        if ($priceUnits > 0 && $accessMode === PremiumService::ACCESS_TIMED && $durationHours <= 0) {
            $durationHours = PremiumService::DEFAULT_TIMED_HOURS;
        }

        // The post this one is a share of.
        $sharedPostId = (int) ($input['shared_post_id'] ?? 0);
        $sharedPost = null;
        if ($sharedPostId > 0) {
            $sharedPost = self::find($sharedPostId);
            if ($sharedPost === null || $sharedPost['deleted_at'] !== null) {
                throw HttpException::notFound('The post you are sharing does not exist.');
            }
            if (!self::canView($sharedPost, $userId)) {
                throw HttpException::notFound('The post you are sharing does not exist.');
            }
        }

        $visibility = strtolower(trim((string) ($input['visibility'] ?? self::VISIBILITY_FRIENDS)));
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            throw HttpException::validation(['visibility' => 'Choose one of: ' . implode(', ', self::VISIBILITIES) . '.']);
        }
        if ($visibility === self::VISIBILITY_PUBLIC && !Settings::enabled(self::FLAG_PUBLIC_POSTS, $userId)) {
            throw HttpException::featureDisabled(self::FLAG_PUBLIC_POSTS, 'Public posts are not available on your account right now.');
        }
        if ($visibility === self::VISIBILITY_FRIENDS && !Settings::enabled(self::FLAG_FRIENDS_POSTS, $userId)) {
            throw HttpException::featureDisabled(self::FLAG_FRIENDS_POSTS, 'Posts for your contacts are not available on your account right now.');
        }

        $now = Db::now();
        $postId = Db::insert('posts', [
            'author_id' => $userId,
            'body' => $body !== '' ? $body : null,
            'visibility' => $visibility,
            'origin_id' => null,
            'shared_post_id' => $sharedPostId > 0 ? $sharedPostId : null,
            'comment_count' => 0,
            'like_count' => 0,
            'share_count' => 0,
            'view_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        // 1. The media - every file keeps the origin it already had.
        foreach ($mediaIds as $mediaId) {
            self::attachMedia($postId, $userId, $mediaId);
        }

        // 2. The text - the similarity check runs BEFORE the text becomes an
        //    origin, otherwise every post would match itself.
        $warning = null;
        if ($body !== '') {
            $warning = OriginService::checkText($userId, $body, null);
        }

        // 3. The text origin of a public (or friends) post.
        if ($body !== '' && self::tracks($userId, $visibility)) {
            $origin = OriginService::registerText($userId, $body, null, $postId, null, $visibility);
            if ($origin !== null) {
                Db::update('posts', ['origin_id' => (int) $origin['id']], '`id` = ?', [$postId]);
            }
        }

        // 4. The price of the post. It is set after the post exists, so the
        //    price always points at a real post.
        if ($priceUnits > 0) {
            PremiumService::setPrice($userId, PremiumService::TYPE_POST, $postId, [
                'price_units'    => $priceUnits,
                'access_mode'    => $accessMode,
                'duration_hours' => $durationHours,
            ]);
        }

        // 5. A share counts as a share of the post it came from.
        if ($sharedPostId > 0) {
            Db::update(
                'posts',
                ['share_count' => (int) Db::val('SELECT `share_count` FROM `posts` WHERE `id` = ?', [$sharedPostId], 0) + 1],
                '`id` = ?',
                [$sharedPostId]
            );
        }

        $post = self::find($postId);
        if ($post === null) {
            throw HttpException::notFound('That post does not exist.');
        }

        return [
            'post' => self::shape($post, $userId),
            'similarity_warning' => $warning,
        ];
    }

    /**
     * One post with everything the client needs to render it.
     *
     * @return array<string,mixed>
     */
    public static function show(int $postId, int $viewerId): array
    {
        $post = self::find($postId);
        if ($post === null) {
            throw HttpException::notFound('That post does not exist.');
        }
        if (!self::canView($post, $viewerId)) {
            // The post exists but is not for this eye - the same answer as
            // for a post that does not exist at all.
            throw HttpException::notFound('That post does not exist.');
        }

        Db::update('posts', ['view_count' => (int) $post['view_count'] + 1], '`id` = ?', [$postId]);

        return ['post' => self::shape($post, $viewerId)];
    }

    /**
     * Edit a post - only the author may do that.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function update(int $postId, int $userId, array $input): array
    {
        $post = self::find($postId);
        if ($post === null) {
            throw HttpException::notFound('That post does not exist.');
        }
        if ((int) $post['author_id'] !== $userId) {
            throw HttpException::forbidden('You can only edit your own posts.');
        }

        $changes = [];
        if (array_key_exists('body', $input)) {
            $body = trim((string) ($input['body'] ?? ''));
            if ($body === '' && !self::hasMedia($postId)) {
                throw HttpException::validation(['body' => 'A post needs a text or a file.']);
            }
            if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
                throw HttpException::validation(['body' => 'A post may not be longer than ' . self::MAX_BODY_LENGTH . ' characters.']);
            }
            $newBody = $body !== '' ? $body : null;
            // Only a real correction carries the edited notice. Saving the
            // same text again is not an edit.
            if ($newBody !== ($post['body'] ?? null)) {
                $changes['body'] = $newBody;
                $changes['edited_at'] = Db::now();
            }
        }

        if (array_key_exists('visibility', $input)) {
            $visibility = strtolower(trim((string) ($input['visibility'] ?? '')));
            if (!in_array($visibility, self::VISIBILITIES, true)) {
                throw HttpException::validation(['visibility' => 'Choose one of: ' . implode(', ', self::VISIBILITIES) . '.']);
            }
            if ($visibility === self::VISIBILITY_PUBLIC && !Settings::enabled(self::FLAG_PUBLIC_POSTS, $userId)) {
                throw HttpException::featureDisabled(self::FLAG_PUBLIC_POSTS, 'Public posts are not available on your account right now.');
            }
            if ($visibility === self::VISIBILITY_FRIENDS && !Settings::enabled(self::FLAG_FRIENDS_POSTS, $userId)) {
                throw HttpException::featureDisabled(self::FLAG_FRIENDS_POSTS, 'Posts for your contacts are not available on your account right now.');
            }
            $changes['visibility'] = $visibility;
        }

        if ($changes !== []) {
            $changes['updated_at'] = Db::now();
            Db::update('posts', $changes, '`id` = ?', [$postId]);
        }

        // The price may be changed, raised, lowered or removed while the
        // post is being edited.
        self::applyBilling($postId, $userId, $input);

        $post = self::find($postId);
        return ['post' => self::shape($post ?? [], $userId)];
    }

    /**
     * Change the billing of a post: the price in coins and whether the
     * access is for one time or for the lifetime of the post.
     *
     * A price of zero frees the post again. The billing is not part of the
     * text of the post, so it never carries the edited notice.
     *
     * @param array<string,mixed> $input
     */
    private static function applyBilling(int $postId, int $userId, array $input): void
    {
        $hasPrice = array_key_exists('price_units', $input);
        $hasMode  = array_key_exists('access_mode', $input);
        $hasHours = array_key_exists('duration_hours', $input);

        if (!$hasPrice && !$hasMode && !$hasHours) {
            return;
        }

        $current = PremiumService::priceInfo($userId, PremiumService::TYPE_POST, $postId);
        $priceUnits = $hasPrice ? (int) ($input['price_units'] ?? 0) : (int) ($current['price_units'] ?? 0);

        if ($priceUnits < 0) {
            throw HttpException::validation(['price_units' => 'The price cannot be negative.']);
        }

        if ($priceUnits === 0) {
            // The post becomes free again.
            if ((int) ($current['price_units'] ?? 0) > 0) {
                PremiumService::removePrice($userId, PremiumService::TYPE_POST, $postId);
            }
            return;
        }

        // Selling is for the verified members only - the same rule as when
        // the post is published.
        if (!VerificationService::isVerified($userId)) {
            throw HttpException::forbidden('Only a verified member can put a price on a post.');
        }

        $accessMode = $hasMode
            ? self::accessMode((string) ($input['access_mode'] ?? ''))
            : (string) ($current['access_mode'] ?? PremiumService::ACCESS_PERMANENT);

        $durationHours = $hasHours
            ? (int) ($input['duration_hours'] ?? 0)
            : (int) ($current['duration_hours'] ?? 0);

        if ($accessMode === PremiumService::ACCESS_TIMED && $durationHours <= 0) {
            $durationHours = PremiumService::DEFAULT_TIMED_HOURS;
        }

        PremiumService::setPrice($userId, PremiumService::TYPE_POST, $postId, [
            'price_units'    => $priceUnits,
            'access_mode'    => $accessMode,
            'duration_hours' => $durationHours,
        ]);
    }

    /**
     * The access mode of a price: the lifetime access or the one time
     * access that expires.
     */
    private static function accessMode(string $value): string
    {
        $mode = strtolower(trim($value));
        if ($mode === '') {
            return PremiumService::ACCESS_PERMANENT;
        }
        if (!in_array($mode, [PremiumService::ACCESS_PERMANENT, PremiumService::ACCESS_TIMED], true)) {
            throw HttpException::validation(['access_mode' => 'Choose the lifetime access or the one time access.']);
        }
        return $mode;
    }

    /**
     * Remove a post - the author, a moderator or an admin may do that.
     *
     * @return array<string,mixed>
     */
    public static function delete(int $postId, int $userId, bool $isAdmin = false): array
    {
        $post = self::find($postId);
        if ($post === null) {
            throw HttpException::notFound('That post does not exist.');
        }
        if ((int) $post['author_id'] !== $userId && !$isAdmin) {
            throw HttpException::forbidden('You can only delete your own posts.');
        }

        // Soft delete: the row stays so the moderation trail keeps working.
        Db::update('posts', ['deleted_at' => Db::now(), 'updated_at' => Db::now()], '`id` = ?', [$postId]);

        return ['deleted' => true, 'post_id' => $postId];
    }

    /**
     * The home feed: public posts plus the posts of the contacts of the
     * caller, newest first, paginated with a cursor.
     *
     * @return array<string,mixed>
     */
    public static function feed(int $viewerId, ?int $cursor, int $limit): array
    {
        $limit = max(1, min($limit, 50));

        // One group holds the visibility rules: public posts, the posts of
        // the caller and the posts of the contacts of the caller. A super
        // administrator may deliberately restrict the monetized feed to
        // public posts while keeping the author's own posts visible.
        $policy = Settings::settingString('feed.monetization_visibility', null, 'all');
        $visibilityRule = $policy === 'public_only'
            ? '(p.`visibility` = ? OR p.`author_id` = ?)'
            : '(p.`visibility` = ? OR p.`author_id` = ?'
                . ' OR (p.`visibility` = ? AND ('
                . 'p.`author_id` IN (SELECT `contact_id` FROM `contacts` WHERE `owner_id` = ? AND `status` = ?)'
                . ' OR p.`author_id` IN (SELECT `owner_id` FROM `contacts` WHERE `contact_id` = ? AND `status` = ?)'
                . ')))';
        $where = [
            'p.`deleted_at` IS NULL',
            $visibilityRule,
        ];
        $params = [self::VISIBILITY_PUBLIC, $viewerId];
        if ($policy !== 'public_only') {
            array_push($params, self::VISIBILITY_FRIENDS, $viewerId, 'accepted', $viewerId, 'accepted');
        }

        // Blocked people stay out of the feed in both directions.
        $where[] = 'p.`author_id` NOT IN (SELECT `blocked_id` FROM `user_blocks` WHERE `blocker_id` = ?)';
        $params[] = $viewerId;
        $where[] = 'p.`author_id` NOT IN (SELECT `blocker_id` FROM `user_blocks` WHERE `blocked_id` = ?)';
        $params[] = $viewerId;

        if ($cursor !== null && $cursor > 0) {
            $where[] = 'p.`id` < ?';
            $params[] = $cursor;
        }

        $sql = 'SELECT p.* FROM `posts` p WHERE ' . implode(' AND ', $where) . ' ORDER BY p.`id` DESC LIMIT ?';
        $params[] = $limit + 1;

        $rows = Db::all($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = self::shapeMany($rows, $viewerId);
        $lastId = $items === [] ? ($cursor ?? 0) : (int) $rows[count($rows) - 1]['id'];

        return [
            'items' => $items,
            '_meta' => [
                'last_id' => $lastId,
                'count' => count($items),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $lastId : null,
            ],
        ];
    }

    /**
     * The posts of one user (same visibility rules as the feed).
     *
     * @return array<string,mixed>
     */
    public static function userPosts(int $authorId, int $viewerId, ?int $cursor, int $limit): array
    {
        $limit = max(1, min($limit, 50));

        $where = ['p.`deleted_at` IS NULL', 'p.`author_id` = ?'];
        $params = [$authorId];

        if ($cursor !== null && $cursor > 0) {
            $where[] = 'p.`id` < ?';
            $params[] = $cursor;
        }

        $sql = 'SELECT p.* FROM `posts` p WHERE ' . implode(' AND ', $where) . ' ORDER BY p.`id` DESC LIMIT ?';
        $params[] = $limit + 1;

        $rows = Db::all($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        // The visibility filter is applied in PHP: the author list is small
        // and the rules depend on the relation between the two users.
        $visible = [];
        foreach ($rows as $row) {
            if (self::canView($row, $viewerId)) {
                $visible[] = $row;
            }
        }

        $items = self::shapeMany($visible, $viewerId);
        $lastId = $items === [] ? ($cursor ?? 0) : (int) $visible[count($visible) - 1]['id'];

        return [
            'items' => $items,
            '_meta' => [
                'last_id' => $lastId,
                'count' => count($items),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $lastId : null,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Reading helpers                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $postId): ?array
    {
        if ($postId <= 0) {
            return null;
        }
        return Db::one('SELECT * FROM `posts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$postId]);
    }

    /**
     * May the viewer see this post?
     *
     * @param array<string,mixed> $post
     */
    public static function canView(array $post, int $viewerId): bool
    {
        $authorId = (int) ($post['author_id'] ?? 0);
        if ($authorId === $viewerId) {
            return true;
        }

        $visibility = (string) ($post['visibility'] ?? self::VISIBILITY_FRIENDS);
        if ($visibility === self::VISIBILITY_PRIVATE) {
            return false;
        }
        if ($visibility === self::VISIBILITY_PUBLIC) {
            return !self::blockedBetween($viewerId, $authorId);
        }

        // Friends: only the contacts of the author.
        $isContact = Db::exists(
            'contacts',
            '`owner_id` = ? AND `contact_id` = ? AND `status` = ?',
            [$authorId, $viewerId, 'accepted']
        ) || Db::exists(
            'contacts',
            '`owner_id` = ? AND `contact_id` = ? AND `status` = ?',
            [$viewerId, $authorId, 'accepted']
        );
        if (!$isContact) {
            return false;
        }
        return !self::blockedBetween($viewerId, $authorId);
    }

    /**
     * The public shape of a post.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function shape(array $post, int $viewerId): array
    {
        $postId = (int) ($post['id'] ?? 0);
        $authorId = (int) ($post['author_id'] ?? 0);

        $media = self::mediaOf($postId);
        $reactions = $postId > 0 ? ReactionService::counts(ReactionService::TARGET_POST, $postId) : [];
        $myReaction = $postId > 0 && $viewerId > 0
            ? (ReactionService::userReactions($viewerId, ReactionService::TARGET_POST, [$postId])[$postId] ?? null)
            : null;

        $origin = null;
        $originId = (int) ($post['origin_id'] ?? 0);
        if ($originId > 0) {
            $record = OriginService::find($originId);
            if ($record !== null) {
                $origin = OriginService::shape($record);
            }
        }

        $premium = $postId > 0
            ? PremiumService::priceInfo($viewerId, PremiumService::TYPE_POST, $postId)
            : null;

        // A paid post that was not unlocked shows only the lock: the text
        // and the files never leave the server.
        $locked = (bool) ($premium['locked'] ?? false);
        $priceUnits = (int) ($premium['price_units'] ?? 0);
        $isPaid = $locked && $priceUnits > 0;
        $body = $post['body'] === null ? null : (string) $post['body'];
        if ($isPaid) {
            $body = null;
            $media = [];
        }

        // The post this one is a share of.
        $sharedPostId = isset($post['shared_post_id']) && $post['shared_post_id'] !== null
            ? (int) $post['shared_post_id']
            : 0;
        $sharedPost = null;
        if ($sharedPostId > 0) {
            $cards = self::sharedCards([$sharedPostId]);
            $sharedPost = $cards[$sharedPostId] ?? null;
        }

        return [
            'id' => $postId,
            'author' => self::authorShape($authorId),
            'body' => $body,
            'visibility' => (string) ($post['visibility'] ?? self::VISIBILITY_FRIENDS),
            'media' => $media,
            // The post this one is a share of, so the reader can go back to
            // the source.
            'shared_post_id' => $sharedPostId > 0 ? $sharedPostId : null,
            'shared_post' => $sharedPost,
            'counts' => [
                'comments' => (int) ($post['comment_count'] ?? 0),
                'likes' => (int) ($post['like_count'] ?? 0),
                'shares' => (int) ($post['share_count'] ?? 0),
                'views' => (int) ($post['view_count'] ?? 0),
            ],
            'reactions' => $reactions,
            'my_reaction' => $myReaction,
            'origin' => $origin,
            'premium' => $premium,
            'locked' => $locked,
            'price_units' => $priceUnits,
            // True only for a post that really costs something and is not
            // unlocked yet.
            'is_paid' => $isPaid,
            'created_at' => (string) ($post['created_at'] ?? ''),
            'updated_at' => (string) ($post['updated_at'] ?? ''),
            // The notice of the edit: the app shows that the post was
            // corrected after it was published.
            'edited_at' => isset($post['edited_at']) && $post['edited_at'] !== null
                ? (string) $post['edited_at']
                : null,
            'edited' => !empty($post['edited_at']),
            'can_edit' => $authorId === $viewerId,
            'can_delete' => $authorId === $viewerId,
        ];
    }

    /**
     * Shape a list of posts with one reaction query for the whole page.
     *
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,array<string,mixed>>
     */
    public static function shapeMany(array $posts, int $viewerId): array
    {
        if ($posts === []) {
            return [];
        }

        $ids = array_map(static fn(array $p): int => (int) $p['id'], $posts);
        $mine = $viewerId > 0
            ? ReactionService::userReactions($viewerId, ReactionService::TARGET_POST, $ids)
            : [];
        $prices = PremiumService::priceInfoMany($viewerId, PremiumService::TYPE_POST, $ids);

        $out = [];
        foreach ($posts as $post) {
            $postId = (int) $post['id'];
            $shaped = self::shape($post, $viewerId);
            $shaped['my_reaction'] = $mine[$postId] ?? null;
            // The price information of the page overwrites the single one.
            if (isset($prices[$postId])) {
                $shaped['premium'] = $prices[$postId];
                $shaped['locked'] = (bool) ($prices[$postId]['locked'] ?? false);
                $shaped['price_units'] = (int) ($prices[$postId]['price_units'] ?? 0);
                $shaped['is_paid'] = $shaped['locked'] && $shaped['price_units'] > 0;
                if ($shaped['is_paid']) {
                    // A paid post that was not unlocked shows only the lock.
                    $shaped['body'] = null;
                    $shaped['media'] = [];
                }
            }
            $out[] = $shaped;
        }

        // The cards of the posts the page points back to, in one query.
        $sharedIds = [];
        foreach ($out as $item) {
            if (!empty($item['shared_post_id'])) {
                $sharedIds[] = (int) $item['shared_post_id'];
            }
        }
        if ($sharedIds !== []) {
            $cards = self::sharedCards($sharedIds);
            foreach ($out as $index => $item) {
                $sharedId = (int) ($item['shared_post_id'] ?? 0);
                $out[$index]['shared_post'] = $sharedId > 0 ? ($cards[$sharedId] ?? null) : null;
            }
        }

        return $out;
    }

    /**
     * The files of a post.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function mediaOf(int $postId): array
    {
        if ($postId <= 0) {
            return [];
        }
        $rows = Db::all(
            'SELECT m.* FROM `post_media` pm JOIN `media` m ON m.`id` = pm.`media_id`
             WHERE pm.`post_id` = ? AND m.`deleted_at` IS NULL ORDER BY pm.`position` ASC',
            [$postId]
        );

        $out = [];
        foreach ($rows as $row) {
            if (class_exists('\App\Domain\Media\MediaService')) {
                $out[] = \App\Domain\Media\MediaService::publicShape($row);
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'owner_id' => (int) $row['owner_id'],
                'kind' => (string) $row['kind'],
                'mime_type' => (string) $row['mime_type'],
                'size_bytes' => (int) $row['size_bytes'],
                'width' => $row['width'] === null ? null : (int) $row['width'],
                'height' => $row['height'] === null ? null : (int) $row['height'],
            ];
        }
        return $out;
    }

    /**
     * A short public shape of the author.
     *
     * @return array<string,mixed>
     */
    private static function authorShape(int $userId): array
    {
        $summary = OriginService::userSummary($userId);
        $avatar = null;
        try {
            $profile = Db::one('SELECT `avatar_path` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
            $avatar = $profile['avatar_path'] ?? null;
        } catch (\Throwable) {
            $avatar = null;
        }

        return [
            'id' => $summary['id'],
            'username' => $summary['username'],
            'name' => $summary['name'],
            'avatar_url' => $avatar,
        ];
    }

    /**
     * The card of the post a share points back to.
     *
     * The card carries the author and a short excerpt, so the reader can
     * go back to the source without the whole post.
     *
     * @param int[] $sharedIds
     * @return array<int,array<string,mixed>>
     */
    private static function sharedCards(array $sharedIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sharedIds))));
        if ($ids === []) {
            return [];
        }

        $rows = Db::all(
            'SELECT p.`id`, p.`author_id`, p.`body`, p.`created_at`, p.`deleted_at`,
                    u.`username`, pr.`display_name`, pr.`avatar_path`
             FROM `posts` p
             LEFT JOIN `users` u ON u.`id` = p.`author_id`
             LEFT JOIN `profiles` pr ON pr.`user_id` = p.`author_id`
             WHERE p.`id` IN (' . self::placeholders($ids) . ')',
            $ids
        );

        $out = [];
        foreach ($rows as $row) {
            if ($row['deleted_at'] !== null) {
                continue;
            }
            $out[(int) $row['id']] = [
                'id'         => (int) $row['id'],
                'author'     => [
                    'id'         => (int) $row['author_id'],
                    'username'   => $row['username'] ?? null,
                    'name'       => $row['display_name'] ?? null,
                    'avatar_url' => $row['avatar_path'] ?? null,
                ],
                'excerpt'    => Str::excerpt((string) ($row['body'] ?? ''), 160),
                'created_at' => (string) ($row['created_at'] ?? ''),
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
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Attach a file to a post and keep the origin of that file intact.
     */
    private static function attachMedia(int $postId, int $userId, int $mediaId): void
    {
        $media = Db::one('SELECT * FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$mediaId]);
        if ($media === null) {
            throw HttpException::notFound('That file is no longer available.');
        }
        if ((int) $media['owner_id'] !== $userId) {
            throw HttpException::forbidden('You can only attach files that you uploaded.');
        }

        if (class_exists('\App\Domain\Media\MediaService')) {
            \App\Domain\Media\MediaService::attachToPost($mediaId, $postId, $userId);
        } else {
            $exists = Db::exists('post_media', '`post_id` = ? AND `media_id` = ?', [$postId, $mediaId]);
            if (!$exists) {
                $position = (int) Db::val(
                    'SELECT COALESCE(MAX(`position`), -1) + 1 FROM `post_media` WHERE `post_id` = ?',
                    [$postId],
                    0
                );
                Db::insert('post_media', [
                    'post_id' => $postId,
                    'media_id' => $mediaId,
                    'position' => $position,
                ]);
            }
        }

        // The origin of the file is reused - a reshare never creates a new
        // record, it only adds a link.
        $origin = OriginService::registerMedia(
            $mediaId,
            (string) ($media['sha256'] ?? ''),
            $media['phash'] === null ? null : (string) $media['phash'],
            $userId
        );
        $originId = (int) ($origin['id'] ?? 0);
        if ($originId <= 0) {
            return;
        }

        $firstPostLink = Db::one(
            'SELECT `post_id` FROM `origin_links`
             WHERE `origin_id` = ? AND `post_id` IS NOT NULL ORDER BY `id` ASC LIMIT 1',
            [$originId]
        );
        $isReshare = $firstPostLink !== null && (int) $firstPostLink['post_id'] !== $postId;

        OriginService::linkReshare(
            $originId,
            null,
            $mediaId,
            $postId,
            $userId,
            $isReshare ? OriginService::LINK_RESHARE : OriginService::LINK_ORIGINAL
        );

        if ($isReshare) {
            Db::update(
                'posts',
                ['share_count' => (int) Db::val('SELECT `share_count` FROM `posts` WHERE `id` = ?', [(int) $firstPostLink['post_id']], 0) + 1],
                '`id` = ?',
                [(int) $firstPostLink['post_id']]
            );
        }
    }

    /**
     * May this content be fingerprinted?
     *
     * Public content is always tracked, private content only when the
     * private tracking flag is on for the author.
     */
    private static function tracks(int $userId, string $visibility): bool
    {
        if (!Settings::enabled(OriginService::FLAG_TRACKING, $userId)) {
            return false;
        }
        if ($visibility === self::VISIBILITY_PRIVATE) {
            return Settings::enabled(OriginService::FLAG_TRACKING_PRIVATE, $userId);
        }
        return true;
    }

    /**
     * @return int[]
     */
    private static function normaliseMediaIds(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!is_array($value)) {
            $value = [$value];
        }

        $ids = [];
        foreach ($value as $item) {
            if (!is_numeric($item)) {
                throw HttpException::validation(['media_ids' => 'Every file id must be a number.']);
            }
            $id = (int) $item;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        if (count($ids) > self::MAX_MEDIA) {
            throw HttpException::validation(['media_ids' => 'A post may not carry more than ' . self::MAX_MEDIA . ' files.']);
        }
        return $ids;
    }

    private static function hasMedia(int $postId): bool
    {
        return Db::exists('post_media', '`post_id` = ?', [$postId]);
    }

    private static function blockedBetween(int $a, int $b): bool
    {
        return Db::exists(
            'user_blocks',
            '(`blocker_id` = ? AND `blocked_id` = ?) OR (`blocker_id` = ? AND `blocked_id` = ?)',
            [$a, $b, $b, $a]
        );
    }
}
