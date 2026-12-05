<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Conversations: listing, creation, per-member state and metadata.
 *
 * The membership row is the authorisation boundary of the whole chat module -
 * a request without an active membership never reaches the message tables.
 */
final class ConversationService
{
    public const TYPE_DIRECT = 'direct';
    public const TYPE_GROUP = 'group';

    public const MEMBER_STATUS_ACTIVE = 'active';
    public const MEMBER_STATUS_LEFT = 'left';

    public const ROLE_ADMIN = 'admin';
    public const ROLE_MEMBER = 'member';

    public const NOTIFY_ALL = 'all';
    public const NOTIFY_MENTIONS = 'mentions';
    public const NOTIFY_MUTE = 'mute';
    public const NOTIFY_NONE = 'none';

    public const NOTIFICATION_LEVELS = [
        self::NOTIFY_ALL,
        self::NOTIFY_MENTIONS,
        self::NOTIFY_MUTE,
        self::NOTIFY_NONE,
    ];

    /** A direct chat is exactly two people - used to spot half-finished rows. */
    private const DIRECT_MEMBERS = 2;

    /** Sentinel for "muted until the end of time". */
    public const MUTED_FOREVER = '9999-12-31 23:59:59';

    /**
     * Conversations of one user, pinned chats first, then by last activity.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function listForUser(int $userId, bool $archived, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT c.*, cm.`pinned` AS `member_pinned`, cm.`archived` AS `member_archived`,
                    cm.`notification_level` AS `member_notification_level`,
                    cm.`muted_until` AS `member_muted_until`,
                    cm.`last_read_message_id` AS `member_last_read_message_id`,
                    cm.`role` AS `member_role`
             FROM `conversations` c
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = c.`id` AND cm.`user_id` = ?
             WHERE cm.`status` = ? AND cm.`archived` = ?
             ORDER BY cm.`pinned` DESC, c.`last_activity_at` DESC, c.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, self::MEMBER_STATUS_ACTIVE, $archived ? 1 : 0, $limit, $offset]
        );
        return self::hydrate($rows, $userId);
    }

    /** Total number of conversations in the requested bucket (for pagination). */
    public static function countForUser(int $userId, bool $archived): int
    {
        return (int) Db::val(
            'SELECT COUNT(*)
             FROM `conversations` c
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = c.`id` AND cm.`user_id` = ?
             WHERE cm.`status` = ? AND cm.`archived` = ?',
            [$userId, self::MEMBER_STATUS_ACTIVE, $archived ? 1 : 0],
            0
        );
    }

    /**
     * One conversation with everything the client needs to render the header.
     *
     * @return array<string,mixed>
     */
    public static function details(int $conversationId, int $viewerId): array
    {
        $guard = self::assertMember($conversationId, $viewerId);
        $rows = self::hydrate([self::memberView($guard['conversation'], $guard['member'])], $viewerId);
        return $rows[0] ?? [];
    }

    /**
     * Load a conversation and the caller's membership row.
     *
     * @return array{conversation:array<string,mixed>,member:array<string,mixed>}
     * @throws HttpException 404 when the conversation is gone, 403 when the caller is not a member
     */
    public static function assertMember(int $conversationId, int $userId): array
    {
        $conversation = self::find($conversationId);
        if ($conversation === null) {
            throw HttpException::notFound('That conversation does not exist.');
        }
        $member = Db::one(
            'SELECT * FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [$conversationId, $userId, self::MEMBER_STATUS_ACTIVE]
        );
        if ($member === null) {
            throw HttpException::forbidden('You are not a member of this conversation.');
        }
        return ['conversation' => $conversation, 'member' => $member];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $conversationId): ?array
    {
        return Db::one('SELECT * FROM `conversations` WHERE `id` = ? LIMIT 1', [$conversationId]);
    }

    /**
     * Reuse the existing direct chat between two people, or open a new one.
     *
     * @return array<string,mixed>
     */
    public static function findOrCreateDirect(int $userId, int $otherUserId): array
    {
        if ($otherUserId === $userId) {
            throw HttpException::validation(['user_id' => 'You cannot start a chat with yourself.']);
        }
        $other = Db::one('SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$otherUserId]);
        if ($other === null) {
            throw HttpException::notFound('That person does not exist.');
        }
        if (self::blockedBetween($userId, $otherUserId)) {
            throw HttpException::forbidden('You cannot message this person.');
        }

        $existing = self::findDirect($userId, $otherUserId);
        if ($existing !== null) {
            return $existing;
        }

        // The transaction plus the re-check keeps two parallel requests from
        // opening the same direct chat twice.
        return Db::transaction(static function () use ($userId, $otherUserId): array {
            $existing = self::findDirect($userId, $otherUserId);
            if ($existing !== null) {
                return $existing;
            }
            $now = Db::now();
            $conversationId = Db::insert('conversations', [
                'type' => self::TYPE_DIRECT,
                'title' => null,
                'created_by' => $userId,
                'owner_id' => $userId,
                'last_activity_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ([$userId, $otherUserId] as $memberId) {
                self::addMember($conversationId, $memberId, self::ROLE_MEMBER, $now);
            }
            return self::find($conversationId) ?? [];
        });
    }

    /**
     * Create a group chat. The member cap comes from `chat.max_group_size`.
     *
     * @param int[] $memberIds
     * @return array<string,mixed>
     */
    public static function createGroup(int $userId, string $title, array $memberIds): array
    {
        $title = trim($title);
        if ($title === '') {
            throw HttpException::validation(['title' => 'Give the group a name.']);
        }
        if (mb_strlen($title) > 120) {
            throw HttpException::validation(['title' => 'Use a name of at most 120 characters.']);
        }

        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        $memberIds = array_values(array_filter(
            $memberIds,
            static fn (int $id): bool => $id > 0 && $id !== $userId
        ));

        $maxMembers = max(2, Settings::settingInt('chat.max_group_size', $userId, 500));
        if (count($memberIds) + 1 > $maxMembers) {
            throw HttpException::validation([
                'member_ids' => 'A group can hold at most ' . $maxMembers . ' members.',
            ]);
        }

        foreach ($memberIds as $memberId) {
            $exists = Db::one('SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$memberId]);
            if ($exists === null) {
                throw HttpException::validation(['member_ids' => 'One of the chosen people does not exist.']);
            }
            if (self::blockedBetween($userId, $memberId)) {
                throw HttpException::forbidden('You cannot add this person.');
            }
        }

        return Db::transaction(static function () use ($userId, $title, $memberIds): array {
            $now = Db::now();
            $conversationId = Db::insert('conversations', [
                'type' => self::TYPE_GROUP,
                'title' => $title,
                'created_by' => $userId,
                'owner_id' => $userId,
                'last_activity_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            self::addMember($conversationId, $userId, self::ROLE_ADMIN, $now);
            foreach ($memberIds as $memberId) {
                self::addMember($conversationId, $memberId, self::ROLE_MEMBER, $now);
            }
            return self::find($conversationId) ?? [];
        });
    }

    /**
     * Rename, pin, archive, mute or change the notification level.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed> the updated conversation
     */
    public static function update(int $conversationId, int $userId, array $changes): array
    {
        $guard = self::assertMember($conversationId, $userId);
        $conversation = $guard['conversation'];
        $member = $guard['member'];
        $now = Db::now();

        $conversationUpdate = [];
        $memberUpdate = [];

        if (array_key_exists('title', $changes)) {
            if ((string) $conversation['type'] !== self::TYPE_GROUP) {
                throw HttpException::validation(['title' => 'Only group chats have a name you can change.']);
            }
            $title = trim((string) $changes['title']);
            if ($title === '' || mb_strlen($title) > 120) {
                throw HttpException::validation(['title' => 'Use a name of 1 to 120 characters.']);
            }
            $conversationUpdate['title'] = $title;
        }

        if (array_key_exists('pinned', $changes)) {
            $memberUpdate['pinned'] = $changes['pinned'] ? 1 : 0;
        }

        if (array_key_exists('archived', $changes)) {
            $memberUpdate['archived'] = $changes['archived'] ? 1 : 0;
        }

        if (array_key_exists('notification_level', $changes)) {
            $level = strtolower(trim((string) $changes['notification_level']));
            if (!in_array($level, self::NOTIFICATION_LEVELS, true)) {
                throw HttpException::validation([
                    'notification_level' => 'Choose one of: ' . implode(', ', self::NOTIFICATION_LEVELS) . '.',
                ]);
            }
            $memberUpdate['notification_level'] = $level;
            $memberUpdate['muted_until'] = $level === self::NOTIFY_MUTE ? self::MUTED_FOREVER : null;
        }

        if (array_key_exists('muted', $changes)) {
            $muted = (bool) $changes['muted'];
            $currentLevel = strtolower((string) ($member['notification_level'] ?? self::NOTIFY_ALL));
            $memberUpdate['muted_until'] = $muted ? self::MUTED_FOREVER : null;
            if ($muted) {
                $memberUpdate['notification_level'] = self::NOTIFY_MUTE;
            } elseif ($currentLevel === self::NOTIFY_MUTE) {
                // Only step back to "all" when the mute was the reason for it.
                $memberUpdate['notification_level'] = self::NOTIFY_ALL;
            }
        }

        if ($conversationUpdate !== []) {
            $conversationUpdate['updated_at'] = $now;
            Db::update('conversations', $conversationUpdate, '`id` = ?', [$conversationId]);
        }
        if ($memberUpdate !== []) {
            $memberUpdate['updated_at'] = $now;
            Db::update(
                'conversation_members',
                $memberUpdate,
                '`conversation_id` = ? AND `user_id` = ?',
                [$conversationId, $userId]
            );
        }

        return self::details($conversationId, $userId);
    }

    /** Leave a conversation; the history stays readable for the others. */
    public static function leave(int $conversationId, int $userId): void
    {
        $now = Db::now();
        Db::update(
            'conversation_members',
            ['status' => self::MEMBER_STATUS_LEFT, 'left_at' => $now, 'updated_at' => $now],
            '`conversation_id` = ? AND `user_id` = ?',
            [$conversationId, $userId]
        );
    }

    /**
     * Active members of a conversation.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function members(int $conversationId): array
    {
        return Db::all(
            'SELECT cm.*, u.`username`, p.`display_name`, p.`avatar_path`
             FROM `conversation_members` cm
             INNER JOIN `users` u ON u.`id` = cm.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = cm.`user_id`
             WHERE cm.`conversation_id` = ? AND cm.`status` = ?
             ORDER BY cm.`id` ASC',
            [$conversationId, self::MEMBER_STATUS_ACTIVE]
        );
    }

    /** Ids of every other active member. */
    public static function otherMemberIds(int $conversationId, int $userId): array
    {
        $rows = Db::all(
            'SELECT `user_id` FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` <> ? AND `status` = ?',
            [$conversationId, $userId, self::MEMBER_STATUS_ACTIVE]
        );
        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /** True when either side blocked the other. */
    public static function blockedBetween(int $a, int $b): bool
    {
        return Db::exists(
            'user_blocks',
            '(`blocker_id` = ? AND `blocked_id` = ?) OR (`blocker_id` = ? AND `blocked_id` = ?)',
            [$a, $b, $b, $a]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Find the direct chat of exactly two people, if it still exists.
     *
     * @return array<string,mixed>|null
     */
    private static function findDirect(int $a, int $b): ?array
    {
        $row = Db::one(
            'SELECT c.* FROM `conversations` c
             INNER JOIN `conversation_members` ma ON ma.`conversation_id` = c.`id` AND ma.`user_id` = ? AND ma.`status` = ?
             INNER JOIN `conversation_members` mb ON mb.`conversation_id` = c.`id` AND mb.`user_id` = ? AND mb.`status` = ?
             WHERE c.`type` = ?
             ORDER BY c.`id` DESC LIMIT 1',
            [$a, self::MEMBER_STATUS_ACTIVE, $b, self::MEMBER_STATUS_ACTIVE, self::TYPE_DIRECT]
        );
        if ($row === null) {
            return null;
        }
        $members = (int) Db::val(
            'SELECT COUNT(*) FROM `conversation_members` WHERE `conversation_id` = ? AND `status` = ?',
            [(int) $row['id'], self::MEMBER_STATUS_ACTIVE],
            0
        );
        return $members === self::DIRECT_MEMBERS ? $row : null;
    }

    /** Insert (or revive) one membership row. */
    private static function addMember(int $conversationId, int $userId, string $role, string $now): void
    {
        $existing = Db::one(
            'SELECT `id` FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` = ? LIMIT 1',
            [$conversationId, $userId]
        );
        if ($existing !== null) {
            Db::update(
                'conversation_members',
                [
                    'role' => $role,
                    'status' => self::MEMBER_STATUS_ACTIVE,
                    'left_at' => null,
                    'updated_at' => $now,
                ],
                '`id` = ?',
                [(int) $existing['id']]
            );
            return;
        }
        Db::insert('conversation_members', [
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'role' => $role,
            'status' => self::MEMBER_STATUS_ACTIVE,
            'joined_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Attach participants, unread counters and the last-message preview.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function hydrate(array $rows, int $viewerId): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $participants = self::participantsFor($ids);
        $unread = self::unreadCounts($viewerId, $ids);
        $mentions = self::mentionFlags($viewerId, $ids);
        $previews = self::lastMessagePreviews($rows);

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            // The previews are keyed by message id, the conversation points
            // at its last message.
            $lastMessageId = (int) ($row['last_message_id'] ?? 0);
            $out[] = self::shape(
                $row,
                $participants[$id] ?? [],
                $unread[$id] ?? 0,
                $lastMessageId > 0 ? ($previews[$lastMessageId] ?? null) : null,
                $viewerId,
                (bool) ($mentions[$id] ?? false)
            );
        }
        return $out;
    }

    /**
     * @param int[] $ids
     * @return array<int,array<int,array<string,mixed>>>
     */
    private static function participantsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = Db::all(
            'SELECT cm.`conversation_id`, cm.`user_id`, cm.`role`, u.`username`, u.`badge_colour`, p.`display_name`, p.`avatar_path`
             FROM `conversation_members` cm
             INNER JOIN `users` u ON u.`id` = cm.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = cm.`user_id`
             WHERE cm.`status` = ? AND cm.`conversation_id` IN (' . self::placeholders($ids) . ')
             ORDER BY cm.`id` ASC',
            array_merge([self::MEMBER_STATUS_ACTIVE], $ids)
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['conversation_id']][] = [
                'id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'name' => (string) ($row['display_name'] ?? ''),
                'avatar_url' => $row['avatar_path'] ?? null,
                'badge_colour' => $row['badge_colour'] ?? null,
                'role' => (string) $row['role'],
            ];
        }
        return $out;
    }

    /**
     * Unread counter per conversation in a single grouped query.
     *
     * @param int[] $ids
     * @return array<int,int>
     */
    private static function unreadCounts(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = Db::all(
            'SELECT m.`conversation_id` AS `cid`, COUNT(*) AS `unread`
             FROM `messages` m
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ?
             WHERE m.`conversation_id` IN (' . self::placeholders($ids) . ')
               AND m.`id` > COALESCE(cm.`last_read_message_id`, 0)
               AND COALESCE(m.`sender_id`, 0) <> ?
               AND m.`deleted_at` IS NULL
             GROUP BY m.`conversation_id`',
            array_merge([$userId], $ids, [$userId])
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['cid']] = (int) $row['unread'];
        }
        return $out;
    }

    /**
     * The conversations that hold an unread mention of the caller.
     *
     * A mention is a "@name" in the body of a message that the caller has
     * not read yet. The badge disappears as soon as the conversation is
     * opened and the messages are marked as read.
     *
     * @param int[] $ids
     * @return array<int,bool>
     */
    private static function mentionFlags(int $userId, array $ids): array
    {
        if ($ids === [] || $userId <= 0) {
            return [];
        }

        $username = (string) Db::val('SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1', [$userId], '');
        if ($username === '') {
            return [];
        }

        $rows = Db::all(
            'SELECT m.`conversation_id` AS `cid`
               FROM `messages` m
               INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ?
              WHERE m.`conversation_id` IN (' . self::placeholders($ids) . ')
                AND m.`id` > COALESCE(cm.`last_read_message_id`, 0)
                AND COALESCE(m.`sender_id`, 0) <> ?
                AND m.`deleted_at` IS NULL
                AND m.`body` IS NOT NULL
                AND LOWER(m.`body`) LIKE ?
              GROUP BY m.`conversation_id`',
            array_merge([$userId], $ids, [$userId], ['%@' . strtolower($username) . '%'])
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['cid']] = true;
        }
        return $out;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function lastMessagePreviews(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $messageId = (int) ($row['last_message_id'] ?? 0);
            if ($messageId > 0) {
                $ids[] = $messageId;
            }
        }
        if ($ids === []) {
            return [];
        }
        $messages = Db::all(
            'SELECT `id`, `sender_id`, `type`, `body`, `e2e`, `deleted_at`, `created_at`
             FROM `messages` WHERE `id` IN (' . self::placeholders($ids) . ')',
            $ids
        );
        $out = [];
        foreach ($messages as $message) {
            $e2e = (int) $message['e2e'] === 1;
            $deleted = $message['deleted_at'] !== null;
            $out[(int) $message['id']] = [
                'id' => (int) $message['id'],
                'type' => (string) $message['type'],
                'body' => ($deleted || $e2e) ? null : $message['body'],
                'e2e' => $e2e,
                'deleted' => $deleted,
                'sender_id' => $message['sender_id'] === null ? null : (int) $message['sender_id'],
                'created_at' => (string) $message['created_at'],
            ];
        }
        return $out;
    }

    /**
     * Public shape of one conversation.
     *
     * @param array<int,array<string,mixed>> $participants
     * @return array<string,mixed>
     */
    private static function shape(
        array $row,
        array $participants,
        int $unread,
        ?array $lastMessage,
        int $viewerId,
        bool $hasMention = false
    ): array {
        $type = (string) ($row['type'] ?? self::TYPE_DIRECT);
        $title = (string) ($row['title'] ?? '');
        $avatar = $row['avatar_path'] ?? null;

        if ($type === self::TYPE_DIRECT) {
            // A direct chat borrows the identity of the other participant.
            foreach ($participants as $participant) {
                if ((int) $participant['id'] === $viewerId) {
                    continue;
                }
                $title = $participant['name'] !== '' ? (string) $participant['name'] : (string) $participant['username'];
                $avatar = $participant['avatar_url'];
                break;
            }
        }

        $mutedUntil = $row['member_muted_until'] ?? null;

        // The green shield: end-to-end encryption covers 1-on-1 chats only.
        // A group chat, a broadcast or a one-sided chat stays amber.
        $encrypted = $type === self::TYPE_DIRECT
            && count($participants) === 2
            && Settings::enabled('chat.e2e', $viewerId);

        // The other person of a 1-on-1 chat. The client needs the id to
        // derive the shared encryption key and to open the profile.
        $otherUser = null;
        if ($type === self::TYPE_DIRECT) {
            foreach ($participants as $participant) {
                if ((int) $participant['id'] !== $viewerId) {
                    $otherUser = $participant;
                    break;
                }
            }
        }

        return [
            'id' => (int) $row['id'],
            'type' => $type,
            'title' => $title,
            'avatar_url' => $avatar,
            'description' => $row['description'] ?? null,
            'created_by' => $row['created_by'] === null ? null : (int) $row['created_by'],
            'owner_id' => $row['owner_id'] === null ? null : (int) $row['owner_id'],
            'group_id' => $row['group_id'] === null ? null : (int) $row['group_id'],
            'last_message_id' => $row['last_message_id'] === null ? null : (int) $row['last_message_id'],
            'last_activity_at' => (string) ($row['last_activity_at'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'pinned' => (int) ($row['member_pinned'] ?? 0) === 1,
            'archived' => (int) ($row['member_archived'] ?? 0) === 1,
            'muted' => $mutedUntil !== null && strtotime((string) $mutedUntil) > time(),
            'muted_until' => $mutedUntil,
            'notification_level' => (string) ($row['member_notification_level'] ?? self::NOTIFY_ALL),
            'last_read_message_id' => $row['member_last_read_message_id'] === null
                ? null
                : (int) $row['member_last_read_message_id'],
            'role' => (string) ($row['member_role'] ?? self::ROLE_MEMBER),
            'unread_count' => $unread,
            'has_mention' => $hasMention,
            'participants' => $participants,
            'other_user' => $otherUser,
            'last_message' => $lastMessage,
            'encryption' => [
                'e2e' => $encrypted,
                'level' => $encrypted ? 'green' : 'amber',
                'label' => $encrypted ? 'E2E' : 'not E2E',
                'detail' => $encrypted
                    ? 'End-to-end encrypted'
                    : 'Not end-to-end encrypted',
            ],
        ];
    }

    /**
     * Merge a conversation row with a membership row into the list shape.
     *
     * @param array<string,mixed> $conversation
     * @param array<string,mixed> $member
     * @return array<string,mixed>
     */
    private static function memberView(array $conversation, array $member): array
    {
        return $conversation + [
            'member_pinned' => (int) ($member['pinned'] ?? 0),
            'member_archived' => (int) ($member['archived'] ?? 0),
            'member_notification_level' => (string) ($member['notification_level'] ?? self::NOTIFY_ALL),
            'member_muted_until' => $member['muted_until'] ?? null,
            'member_last_read_message_id' => $member['last_read_message_id'] ?? null,
            'member_role' => (string) ($member['role'] ?? self::ROLE_MEMBER),
        ];
    }

    /** @param int[] $ids */
    private static function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }
}
