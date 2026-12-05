<?php
declare(strict_types=1);

namespace App\Domain\Groups;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Group profiles.
 *
 * A group chat is TWO linked rows:
 *   - `groups` holds the profile (title, rules, price, privacy, media library)
 *   - `conversations` holds the chat (type = 'group', group_id set)
 *
 * They are always created (and deleted) together inside one transaction so a
 * half-created group can never exist.
 */
final class GroupService
{
    public const PRIVACY_PUBLIC = 'public';
    public const PRIVACY_PRIVATE = 'private';

    /** @var string[] */
    public const PRIVACIES = [self::PRIVACY_PUBLIC, self::PRIVACY_PRIVATE];

    public const WHO_CAN_POST_ALL = 'all';
    public const WHO_CAN_POST_ADMINS = 'admins';

    /** @var string[] */
    public const WHO_CAN_POST = [self::WHO_CAN_POST_ALL, self::WHO_CAN_POST_ADMINS];

    /** Maximum number of users that may be added when a group is created. */
    private const MAX_INITIAL_MEMBERS = 200;

    /* ------------------------------------------------------------------ */
    /* Create / update / delete                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Create a group with its conversation and the owner membership.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed> the created group
     */
    public static function create(int $ownerId, array $data): array
    {
        $now = Db::now();
        $name = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $rules = trim((string) ($data['rules'] ?? ''));
        $privacy = self::privacy((string) ($data['privacy'] ?? self::PRIVACY_PUBLIC));
        $whoCanPost = self::whoCanPost((string) ($data['who_can_post'] ?? self::WHO_CAN_POST_ALL));
        $avatarMediaId = self::avatarMediaId((int) ($data['avatar_media_id'] ?? 0));
        // The API publishes the price in whole coins, the ledger stores units.
        $priceCoins = array_key_exists('join_price_coins', $data)
            ? max(0, (int) $data['join_price_coins'])
            : max(0, (int) ($data['join_price_units'] ?? 0));
        $priceUnits = self::coinsToUnits($priceCoins, $ownerId);
        $maxMembers = max(2, Settings::settingInt('chat.max_group_size', $ownerId, 500));

        $memberIds = self::initialMemberIds($data['member_ids'] ?? []);

        $groupId = Db::transaction(static function () use (
            $ownerId,
            $name,
            $description,
            $rules,
            $privacy,
            $whoCanPost,
            $avatarMediaId,
            $priceUnits,
            $maxMembers,
            $memberIds,
            $now
        ): int {
            $groupId = Db::insert('groups', [
                'owner_id' => $ownerId,
                'name' => $name,
                'description' => $description,
                'rules' => $rules,
                'avatar_path' => $avatarMediaId === 0 ? null : (string) $avatarMediaId,
                'privacy' => $privacy,
                'who_can_post' => $whoCanPost,
                'max_members' => $maxMembers,
                'join_price_units' => $priceUnits,
                'is_premium' => $priceUnits > 0 ? 1 : 0,
                'member_limit' => $maxMembers,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conversationId = Db::insert('conversations', [
                'type' => 'group',
                'title' => $name,
                'avatar_path' => $avatarMediaId === 0 ? null : (string) $avatarMediaId,
                'description' => $description,
                'created_by' => $ownerId,
                'owner_id' => $ownerId,
                'group_id' => $groupId,
                'last_activity_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Db::insert('group_members', [
                'group_id' => $groupId,
                'user_id' => $ownerId,
                'role' => MemberService::ROLE_OWNER,
                'status' => MemberService::STATUS_ACTIVE,
                'premium_paid' => 0,
                'joined_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            MemberService::joinConversation($conversationId, $ownerId, MemberService::ROLE_OWNER, $now);

            return $groupId;
        });

        // Initial members are added after the group exists: a user whose
        // group_add_permission forbids it is skipped instead of failing the
        // whole creation (the caller is told which ones were skipped).
        $skipped = [];
        foreach ($memberIds as $memberId) {
            try {
                MemberService::add($groupId, $memberId, $ownerId);
            } catch (HttpException $e) {
                $skipped[] = ['user_id' => $memberId, 'reason' => $e->getMessage()];
            }
        }

        $group = self::find($groupId);
        if ($group === null) {
            throw HttpException::internal('The group could not be created.');
        }
        $group['skipped_members'] = $skipped;
        return $group;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $groupId): ?array
    {
        return Db::one('SELECT * FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
    }

    /**
     * The group or a 404.
     *
     * @return array<string,mixed>
     */
    public static function require(int $groupId): array
    {
        $group = self::find($groupId);
        if ($group === null) {
            throw HttpException::notFound('Group not found.');
        }
        return $group;
    }

    /**
     * Update the group profile. Only the owner and admins may call this.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function update(int $groupId, array $data, int $actorId): array
    {
        $group = self::require($groupId);
        $now = Db::now();
        $changes = [];

        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                throw HttpException::validation(['title' => 'The group needs a title.']);
            }
            $changes['name'] = $title;
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = trim((string) $data['description']);
        }
        if (array_key_exists('rules', $data)) {
            $changes['rules'] = trim((string) $data['rules']);
        }
        if (array_key_exists('avatar_media_id', $data)) {
            $avatarMediaId = self::avatarMediaId((int) $data['avatar_media_id']);
            $changes['avatar_path'] = $avatarMediaId === 0 ? null : (string) $avatarMediaId;
        }
        if (array_key_exists('privacy', $data)) {
            $changes['privacy'] = self::privacy((string) $data['privacy']);
        }
        if (array_key_exists('who_can_post', $data)) {
            $changes['who_can_post'] = self::whoCanPost((string) $data['who_can_post']);
        }
        if (array_key_exists('join_price_units', $data) || array_key_exists('join_price_coins', $data)) {
            $coins = array_key_exists('join_price_coins', $data)
                ? max(0, (int) $data['join_price_coins'])
                : max(0, (int) $data['join_price_units']);
            $changes['join_price_units'] = self::coinsToUnits($coins, $actorId);
            $changes['is_premium'] = $changes['join_price_units'] > 0 ? 1 : 0;
        }

        if ($changes === []) {
            return $group;
        }
        $changes['updated_at'] = $now;

        Db::transaction(static function () use ($groupId, $changes, $now): void {
            Db::update('groups', $changes, '`id` = ?', [$groupId]);

            $conversationId = MemberService::conversationId($groupId);
            if ($conversationId !== null) {
                $conversation = [];
                if (isset($changes['name'])) {
                    $conversation['title'] = $changes['name'];
                }
                if (isset($changes['description'])) {
                    $conversation['description'] = $changes['description'];
                }
                if (array_key_exists('avatar_path', $changes)) {
                    $conversation['avatar_path'] = $changes['avatar_path'];
                }
                if ($conversation !== []) {
                    $conversation['updated_at'] = $now;
                    Db::update('conversations', $conversation, '`id` = ?', [$conversationId]);
                }
            }
        });

        $updated = self::find($groupId);
        return $updated ?? $group;
    }

    /**
     * Delete a group and end its conversation. Owner only.
     */
    public static function delete(int $groupId): void
    {
        $now = Db::now();
        Db::transaction(static function () use ($groupId, $now): void {
            $conversationId = MemberService::conversationId($groupId);

            if ($conversationId !== null) {
                Db::delete('messages', '`conversation_id` = ?', [$conversationId]);
                Db::delete('conversation_members', '`conversation_id` = ?', [$conversationId]);
                Db::delete('conversations', '`id` = ?', [$conversationId]);
            }

            $subgroupIds = Db::all('SELECT `id` FROM `subgroups` WHERE `group_id` = ?', [$groupId]);
            foreach ($subgroupIds as $row) {
                Db::delete('subgroup_members', '`subgroup_id` = ?', [(int) $row['id']]);
            }
            Db::delete('subgroups', '`group_id` = ?', [$groupId]);
            Db::delete('group_media', '`group_id` = ?', [$groupId]);
            Db::delete('group_podcasts', '`group_id` = ?', [$groupId]);
            Db::delete('group_announcements', '`group_id` = ?', [$groupId]);
            Db::delete('group_members', '`group_id` = ?', [$groupId]);
            Db::delete('groups', '`id` = ?', [$groupId]);
        });
    }

    /* ------------------------------------------------------------------ */
    /* Lists                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The groups the caller is an active member of.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listForUser(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `group_members` WHERE `user_id` = ? AND `status` = ?',
            [$userId, MemberService::STATUS_ACTIVE],
            0
        );
        $rows = Db::all(
            'SELECT g.*, gm.`role` AS `my_role`, gm.`status` AS `my_status`, gm.`joined_at` AS `my_joined_at`,
                    c.`id` AS `conversation_id`
             FROM `group_members` gm
             JOIN `groups` g ON g.`id` = gm.`group_id`
             LEFT JOIN `conversations` c ON c.`group_id` = g.`id` AND c.`type` = ?
             WHERE gm.`user_id` = ? AND gm.`status` = ?
             ORDER BY gm.`joined_at` DESC, gm.`id` DESC
             LIMIT ? OFFSET ?',
            ['group', $userId, MemberService::STATUS_ACTIVE, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row);
        }
        return ['items' => self::attachCounts($items), 'total' => $total];
    }

    /**
     * The member counts and the features of a page of groups.
     *
     * The list shows "128 members - admins 3", so the counts travel with the
     * group instead of being fetched one group at a time.
     *
     * @param array<int,array<string,mixed>> $items
     */
    private static function attachCounts(array $items): array
    {
        if ($items === []) {
            return $items;
        }
        $ids = array_map(static fn(array $item): int => (int) $item['id'], $items);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $members = Db::all(
            'SELECT `group_id`, COUNT(*) AS `total`,
                    SUM(CASE WHEN `role` IN (?, ?) THEN 1 ELSE 0 END) AS `admins`
             FROM `group_members`
             WHERE `status` = ? AND `group_id` IN (' . $placeholders . ')
             GROUP BY `group_id`',
            array_merge([MemberService::ROLE_ADMIN, MemberService::ROLE_OWNER, MemberService::STATUS_ACTIVE], $ids)
        );
        $byGroup = [];
        foreach ($members as $row) {
            $byGroup[(int) $row['group_id']] = [
                'member_count' => (int) $row['total'],
                'admin_count' => (int) $row['admins'],
            ];
        }

        $media = Db::all(
            'SELECT `group_id`, COUNT(*) AS `total` FROM `group_media` WHERE `group_id` IN (' . $placeholders . ') GROUP BY `group_id`',
            $ids
        );
        $podcasts = Db::all(
            'SELECT `group_id`, COUNT(*) AS `total` FROM `group_podcasts` WHERE `group_id` IN (' . $placeholders . ') GROUP BY `group_id`',
            $ids
        );
        $subgroups = Db::all(
            'SELECT `group_id`, COUNT(*) AS `total` FROM `subgroups` WHERE `group_id` IN (' . $placeholders . ') GROUP BY `group_id`',
            $ids
        );
        $announcements = Db::all(
            'SELECT `group_id`, COUNT(*) AS `total` FROM `group_announcements` WHERE `group_id` IN (' . $placeholders . ') GROUP BY `group_id`',
            $ids
        );

        $count = static function(array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[(int) $row['group_id']] = (int) $row['total'];
            }
            return $out;
        };
        $mediaCounts = $count($media);
        $podcastCounts = $count($podcasts);
        $subgroupCounts = $count($subgroups);
        $announcementCounts = $count($announcements);

        foreach ($items as &$item) {
            $id = (int) $item['id'];
            $item['member_count'] = $byGroup[$id]['member_count'] ?? 0;
            $item['admin_count'] = $byGroup[$id]['admin_count'] ?? 0;
            $item['media_count'] = $mediaCounts[$id] ?? 0;
            $item['podcast_count'] = $podcastCounts[$id] ?? 0;
            $item['subgroup_count'] = $subgroupCounts[$id] ?? 0;
            $item['announcement_count'] = $announcementCounts[$id] ?? 0;
        }
        unset($item);

        return $items;
    }

    /**
     * Public groups - anybody may browse them, members get a badge.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function explore(int $viewerId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `groups` WHERE `privacy` = ?',
            [self::PRIVACY_PUBLIC],
            0
        );
        $rows = Db::all(
            'SELECT g.*, c.`id` AS `conversation_id`, gm.`role` AS `my_role`, gm.`status` AS `my_status`
             FROM `groups` g
             LEFT JOIN `conversations` c ON c.`group_id` = g.`id` AND c.`type` = ?
             LEFT JOIN `group_members` gm ON gm.`group_id` = g.`id` AND gm.`user_id` = ?
             WHERE g.`privacy` = ?
             ORDER BY g.`created_at` DESC, g.`id` DESC
             LIMIT ? OFFSET ?',
            ['group', $viewerId, self::PRIVACY_PUBLIC, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /* ------------------------------------------------------------------ */
    /* Statistics                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Member counts per role, joins per day for the last 30 days and the
     * number of media items and podcasts.
     *
     * @return array<string,mixed>
     */
    public static function stats(int $groupId): array
    {
        $group = self::require($groupId);

        $byRole = MemberService::summary($groupId);

        $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $rows = Db::all(
            'SELECT DATE(`joined_at`) AS `day`, COUNT(*) AS `total`
             FROM `group_members`
             WHERE `group_id` = ? AND `joined_at` >= ?
             GROUP BY DATE(`joined_at`)
             ORDER BY `day` ASC',
            [$groupId, $since]
        );
        $joins = [];
        foreach ($rows as $row) {
            $joins[] = ['date' => (string) $row['day'], 'count' => (int) $row['total']];
        }

        $mediaCount = (int) Db::val('SELECT COUNT(*) FROM `group_media` WHERE `group_id` = ?', [$groupId], 0);
        $podcastCount = (int) Db::val('SELECT COUNT(*) FROM `group_podcasts` WHERE `group_id` = ?', [$groupId], 0);
        $announcementCount = (int) Db::val('SELECT COUNT(*) FROM `group_announcements` WHERE `group_id` = ?', [$groupId], 0);
        $subgroupCount = (int) Db::val('SELECT COUNT(*) FROM `subgroups` WHERE `group_id` = ?', [$groupId], 0);

        return [
            'group_id' => $groupId,
            'members' => [
                'total' => $byRole['total'] ?? 0,
                'by_role' => [
                    'owner' => $byRole[MemberService::ROLE_OWNER] ?? 0,
                    'admin' => $byRole[MemberService::ROLE_ADMIN] ?? 0,
                    'moderator' => $byRole[MemberService::ROLE_MODERATOR] ?? 0,
                    'member' => $byRole[MemberService::ROLE_MEMBER] ?? 0,
                ],
            ],
            'joins_per_day' => $joins,
            'media_count' => $mediaCount,
            'podcast_count' => $podcastCount,
            'announcement_count' => $announcementCount,
            'subgroup_count' => $subgroupCount,
            'member_limit' => (int) ($group['member_limit'] ?? 0),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Shape a group row for the API.
     *
     * @param array<string,mixed> $group
     * @return array<string,mixed>
     */
    public static function shape(array $group): array
    {
        $priceUnits = (int) ($group['join_price_units'] ?? 0);
        $subunits = max(1, Settings::settingInt('wallet.coin_subunits', null, 100));

        return [
            'id' => (int) ($group['id'] ?? 0),
            'name' => (string) ($group['name'] ?? ''),
            'title' => (string) ($group['name'] ?? ''),
            'description' => (string) ($group['description'] ?? ''),
            'rules' => (string) ($group['rules'] ?? ''),
            'avatar_media_id' => self::storedAvatarMediaId($group),
            'privacy' => (string) ($group['privacy'] ?? self::PRIVACY_PUBLIC),
            'who_can_post' => (string) ($group['who_can_post'] ?? self::WHO_CAN_POST_ALL),
            'owner_id' => (int) ($group['owner_id'] ?? 0),
            'max_members' => (int) ($group['max_members'] ?? 0),
            'member_limit' => (int) ($group['member_limit'] ?? 0),
            'is_premium' => (bool) ($group['is_premium'] ?? false),
            // The price is published in whole coins; the ledger stores units.
            'join_price_coins' => intdiv($priceUnits + intdiv($subunits, 2), $subunits),
            'join_price_units' => $priceUnits,
            'coin_subunits' => $subunits,
            'conversation_id' => isset($group['conversation_id']) && $group['conversation_id'] !== null
                ? (int) $group['conversation_id']
                : MemberService::conversationId((int) ($group['id'] ?? 0)),
            'my_role' => isset($group['my_role']) ? (string) $group['my_role'] : null,
            'my_status' => isset($group['my_status']) ? (string) $group['my_status'] : null,
            // The counts travel with the group so a re-shape keeps them.
            'member_count' => (int) ($group['member_count'] ?? 0),
            'admin_count' => (int) ($group['admin_count'] ?? 0),
            'media_count' => (int) ($group['media_count'] ?? 0),
            'podcast_count' => (int) ($group['podcast_count'] ?? 0),
            'subgroup_count' => (int) ($group['subgroup_count'] ?? 0),
            'announcement_count' => (int) ($group['announcement_count'] ?? 0),
            'created_at' => (string) ($group['created_at'] ?? ''),
            'updated_at' => (string) ($group['updated_at'] ?? ''),
        ];
    }

    /**
     * Normalise and validate the privacy value.
     */
    public static function privacy(string $privacy): string
    {
        $privacy = strtolower(trim($privacy));
        if (!in_array($privacy, self::PRIVACIES, true)) {
            throw HttpException::validation(['privacy' => 'Choose one of: ' . implode(', ', self::PRIVACIES) . '.']);
        }
        return $privacy;
    }

    /**
     * Normalise and validate the who_can_post value.
     */
    public static function whoCanPost(string $policy): string
    {
        $policy = strtolower(trim($policy));
        if (!in_array($policy, self::WHO_CAN_POST, true)) {
            throw HttpException::validation(['who_can_post' => 'Choose one of: ' . implode(', ', self::WHO_CAN_POST) . '.']);
        }
        return $policy;
    }

    /**
     * Convert a coin price into ledger units (1 coin = wallet.coin_subunits).
     */
    public static function coinsToUnits(int $coins, ?int $userId = null): int
    {
        $subunits = max(1, Settings::settingInt('wallet.coin_subunits', $userId, 100));
        return max(0, $coins) * $subunits;
    }

    /**
     * The avatar media id stored on the group.
     *
     * The `avatar_path` column keeps the media id (as text) so the avatar can
     * be revoked together with the media row.
     */
    private static function storedAvatarMediaId(array $group): ?int
    {
        $raw = $group['avatar_path'] ?? null;
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null;
        }
        $id = (int) $raw;
        return $id > 0 ? $id : null;
    }

    /**
     * Validate that an avatar media id exists.
     *
     * The media itself may belong to another account (an admin can reuse a
     * picture that is already in the media library), so only existence is
     * checked here.
     */
    private static function avatarMediaId(int $mediaId): int
    {
        if ($mediaId <= 0) {
            return 0;
        }
        $exists = Db::exists('media', '`id` = ? AND `deleted_at` IS NULL', [$mediaId]);
        if (!$exists) {
            throw HttpException::validation(['avatar_media_id' => 'That media item does not exist.']);
        }
        return $mediaId;
    }

    /**
     * Normalise the initial member list of a new group.
     *
     * @param mixed $memberIds
     * @return int[]
     */
    private static function initialMemberIds(mixed $memberIds): array
    {
        if (!is_array($memberIds)) {
            return [];
        }
        $ids = [];
        foreach ($memberIds as $id) {
            if (!is_numeric($id)) {
                continue;
            }
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (count($ids) > self::MAX_INITIAL_MEMBERS) {
            throw HttpException::validation([
                'member_ids' => 'You can add at most ' . self::MAX_INITIAL_MEMBERS . ' members at once.',
            ]);
        }
        return array_values($ids);
    }
}
