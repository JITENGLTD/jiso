<?php
declare(strict_types=1);

namespace App\Domain\Groups;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Group membership, roles and the authorisation rules that depend on them.
 *
 * A group chat is two linked rows: `groups` (the profile) and `conversations`
 * (type = 'group'). This service keeps the membership rows of both in step:
 * every member gets a `group_members` row and a `conversation_members` row
 * so the chat module can authorise a conversation on its own.
 *
 * Role ladder: owner > admin > moderator > member.
 */
final class MemberService
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MODERATOR = 'moderator';
    public const ROLE_MEMBER = 'member';

    /** @var string[] */
    public const ROLES = [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_MODERATOR, self::ROLE_MEMBER];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REMOVED = 'removed';
    public const STATUS_BANNED = 'banned';

    /** @var array<string,int> higher number = more power */
    private const RANK = [
        self::ROLE_OWNER => 40,
        self::ROLE_ADMIN => 30,
        self::ROLE_MODERATOR => 20,
        self::ROLE_MEMBER => 10,
    ];

    /* ------------------------------------------------------------------ */
    /* Reads                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The membership row of one user (any status).
     *
     * @return array<string,mixed>|null
     */
    public static function row(int $groupId, int $userId): ?array
    {
        return Db::one(
            'SELECT * FROM `group_members` WHERE `group_id` = ? AND `user_id` = ? LIMIT 1',
            [$groupId, $userId]
        );
    }

    /**
     * The membership row of one user, but only when it is active.
     *
     * @return array<string,mixed>|null
     */
    public static function activeRow(int $groupId, int $userId): ?array
    {
        $row = self::row($groupId, $userId);
        if ($row === null || (string) $row['status'] !== self::STATUS_ACTIVE) {
            return null;
        }
        return $row;
    }

    /**
     * Membership check for every group endpoint.
     *
     * @return array<string,mixed> the active membership row
     * @throws HttpException 403 when the caller is not an active member
     */
    public static function requireMember(int $groupId, int $userId): array
    {
        $row = self::activeRow($groupId, $userId);
        if ($row === null) {
            throw HttpException::forbidden('You are not a member of this group.');
        }
        return $row;
    }

    public static function rank(string $role): int
    {
        return self::RANK[$role] ?? 0;
    }

    /**
     * Check that the caller holds one of the given roles.
     *
     * @param string[] $roles
     * @return array<string,mixed> the active membership row
     * @throws HttpException 403
     */
    public static function requireRole(int $groupId, int $userId, array $roles): array
    {
        $membership = self::requireMember($groupId, $userId);
        $role = (string) $membership['role'];
        if (!in_array($role, $roles, true)) {
            throw HttpException::forbidden('Your role in this group does not allow this action.', [
                'role' => $role,
                'required' => $roles,
            ]);
        }
        return $membership;
    }

    /**
     * True when the caller is at least as powerful as $role.
     */
    public static function hasAtLeast(array $membership, string $role): bool
    {
        return self::rank((string) ($membership['role'] ?? '')) >= self::rank($role);
    }

    /**
     * @return array<string,mixed> the membership row of every member
     */
    public static function listMembers(int $groupId, int $limit, int $offset, string $status = self::STATUS_ACTIVE): array
    {
        return Db::all(
            'SELECT gm.*, u.`username`, p.`display_name`, p.`avatar_path`
             FROM `group_members` gm
             JOIN `users` u ON u.`id` = gm.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = gm.`user_id`
             WHERE gm.`group_id` = ? AND gm.`status` = ?
             ORDER BY gm.`joined_at` ASC, gm.`id` ASC
             LIMIT ? OFFSET ?',
            [$groupId, $status, $limit, $offset]
        );
    }

    /**
     * Member counts per role - used by the group profile header.
     *
     * @return array<string,int>
     */
    public static function summary(int $groupId): array
    {
        $rows = Db::all(
            'SELECT `role`, COUNT(*) AS `total` FROM `group_members`
             WHERE `group_id` = ? AND `status` = ? GROUP BY `role`',
            [$groupId, self::STATUS_ACTIVE]
        );
        $summary = array_fill_keys(self::ROLES, 0);
        foreach ($rows as $row) {
            $summary[(string) $row['role']] = (int) $row['total'];
        }
        $summary['total'] = array_sum($summary);
        return $summary;
    }

    /* ------------------------------------------------------------------ */
    /* Privacy: who may be added to a group                               */
    /* ------------------------------------------------------------------ */

    /**
     * The `group_add_permission` privacy switch of a user.
     *
     * everybody - anyone may add them
     * contacts - only their contacts may add them
     * nobody   - nobody may add them
     */
    public static function addPermission(int $userId): string
    {
        $row = Db::one('SELECT `group_add_permission` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $permission = (string) ($row['group_add_permission'] ?? 'contacts');
        return in_array($permission, ['everyone', 'contacts', 'nobody'], true) ? $permission : 'contacts';
    }

    /**
     * Whether $actorId may add $targetUserId to a group.
     *
     * Contact rows are stored one direction per row but the product treats an
     * accepted link as mutual, so either direction satisfies the check.
     */
    public static function canBeAdded(int $targetUserId, int $actorId): bool
    {
        if ($targetUserId === $actorId) {
            return false;
        }
        $permission = self::addPermission($targetUserId);
        if ($permission === 'nobody') {
            return false;
        }
        if ($permission === 'everyone') {
            return true;
        }
        return self::areContacts($targetUserId, $actorId);
    }

    /**
     * True when the two users share an accepted contact link.
     */
    public static function areContacts(int $a, int $b): bool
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
    /* Writes                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Add a user to a group (and to its conversation).
     *
     * @return array<string,mixed> the membership row
     */
    public static function add(int $groupId, int $targetUserId, int $actorId, bool $skipPrivacy = false): array
    {
        if ($targetUserId === $actorId) {
            throw HttpException::validation(['user_id' => 'You are already in this group.']);
        }
        $user = Db::one('SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$targetUserId]);
        if ($user === null) {
            throw HttpException::notFound('That user does not exist.');
        }
        $existing = self::row($groupId, $targetUserId);
        if ($existing !== null && (string) $existing['status'] === self::STATUS_BANNED) {
            throw HttpException::forbidden('This user is banned from the group.');
        }
        if ($existing !== null && (string) $existing['status'] === self::STATUS_ACTIVE) {
            throw HttpException::conflict('That user is already a member of this group.');
        }
        if (!$skipPrivacy && !self::canBeAdded($targetUserId, $actorId)) {
            throw HttpException::forbidden('That user does not accept group invitations.', [
                'user_id' => $targetUserId,
                'group_add_permission' => self::addPermission($targetUserId),
            ]);
        }

        $group = Db::one('SELECT * FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
        if ($group === null) {
            throw HttpException::notFound('Group not found.');
        }
        $limit = (int) ($group['max_members'] ?: Settings::settingInt('chat.max_group_size', $actorId, 500));
        $active = (int) Db::val(
            'SELECT COUNT(*) FROM `group_members` WHERE `group_id` = ? AND `status` = ?',
            [$groupId, self::STATUS_ACTIVE],
            0
        );
        if ($active >= $limit) {
            throw HttpException::conflict('This group has reached its member limit.', ['member_limit' => $limit]);
        }

        $now = Db::now();
        return Db::transaction(static function () use ($groupId, $targetUserId, $existing, $now): array {
            $data = [
                'group_id' => $groupId,
                'user_id' => $targetUserId,
                'role' => self::ROLE_MEMBER,
                'status' => self::STATUS_ACTIVE,
                'joined_at' => $now,
                'left_at' => null,
                'updated_at' => $now,
            ];
            if ($existing === null) {
                $data['premium_paid'] = 0;
                $data['created_at'] = $now;
                Db::insert('group_members', $data);
            } else {
                Db::update('group_members', $data, '`id` = ?', [(int) $existing['id']]);
            }

            $conversationId = self::conversationId($groupId);
            if ($conversationId !== null) {
                self::joinConversation($conversationId, $targetUserId, self::ROLE_MEMBER, $now);
            }

            $row = self::row($groupId, $targetUserId);
            return $row ?? [];
        });
    }

    /**
     * Remove a member (status = removed) or ban them (status = banned).
     */
    public static function remove(int $groupId, int $targetUserId, int $actorId, bool $ban): array
    {
        $membership = self::row($groupId, $targetUserId);
        if ($membership === null) {
            throw HttpException::notFound('That user is not a member of this group.');
        }
        if ((string) $membership['status'] !== self::STATUS_ACTIVE) {
            throw HttpException::conflict('That user is not an active member of this group.');
        }
        if ((string) $membership['role'] === self::ROLE_OWNER) {
            throw HttpException::forbidden('The group owner cannot be removed. Transfer ownership or delete the group.');
        }
        if ($targetUserId === $actorId) {
            throw HttpException::badRequest('Use the leave endpoint to remove yourself from the group.');
        }

        $status = $ban ? self::STATUS_BANNED : self::STATUS_REMOVED;
        $now = Db::now();

        return Db::transaction(static function () use ($groupId, $targetUserId, $status, $now): array {
            Db::update('group_members', [
                'status' => $status,
                'left_at' => $now,
                'updated_at' => $now,
            ], '`group_id` = ? AND `user_id` = ?', [$groupId, $targetUserId]);

            $conversationId = self::conversationId($groupId);
            if ($conversationId !== null) {
                Db::update('conversation_members', [
                    'status' => $status === self::STATUS_BANNED ? 'banned' : 'left',
                    'left_at' => $now,
                    'updated_at' => $now,
                ], '`conversation_id` = ? AND `user_id` = ?', [$conversationId, $targetUserId]);
            }

            $row = self::row($groupId, $targetUserId);
            return $row ?? [];
        });
    }

    /**
     * Leave the group voluntarily.
     */
    public static function leave(int $groupId, int $userId): array
    {
        $membership = self::row($groupId, $userId);
        if ($membership === null || (string) $membership['status'] !== self::STATUS_ACTIVE) {
            throw HttpException::conflict('You are not a member of this group.');
        }
        if ((string) $membership['role'] === self::ROLE_OWNER) {
            throw HttpException::forbidden('The owner cannot leave the group. Delete the group or transfer ownership first.');
        }

        $now = Db::now();
        return Db::transaction(static function () use ($groupId, $userId, $now): array {
            Db::update('group_members', [
                'status' => self::STATUS_REMOVED,
                'left_at' => $now,
                'updated_at' => $now,
            ], '`group_id` = ? AND `user_id` = ?', [$groupId, $userId]);

            $conversationId = self::conversationId($groupId);
            if ($conversationId !== null) {
                Db::update('conversation_members', [
                    'status' => 'left',
                    'left_at' => $now,
                    'updated_at' => $now,
                ], '`conversation_id` = ? AND `user_id` = ?', [$conversationId, $userId]);
            }

            $row = self::row($groupId, $userId);
            return $row ?? [];
        });
    }

    /**
     * Change the role of a member.
     *
     * Assigning the owner role transfers the ownership of the group.
     */
    public static function setRole(int $groupId, int $targetUserId, string $role, int $actorId): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw HttpException::validation(['role' => 'Choose one of: ' . implode(', ', self::ROLES) . '.']);
        }
        $target = self::row($groupId, $targetUserId);
        if ($target === null || (string) $target['status'] !== self::STATUS_ACTIVE) {
            throw HttpException::notFound('That user is not an active member of this group.');
        }
        $actor = self::activeRow($groupId, $actorId);
        if ($actor === null) {
            throw HttpException::forbidden('You are not a member of this group.');
        }
        if (!in_array((string) $actor['role'], [self::ROLE_OWNER, self::ROLE_ADMIN], true)) {
            throw HttpException::forbidden('Only the owner and admins may change roles.');
        }
        if ((string) $target['role'] === self::ROLE_OWNER && $role !== self::ROLE_OWNER) {
            throw HttpException::forbidden('The group owner cannot be demoted. Transfer the ownership instead.');
        }
        if ($role === self::ROLE_OWNER && (string) $actor['role'] !== self::ROLE_OWNER) {
            throw HttpException::forbidden('Only the owner may transfer the ownership of the group.');
        }
        if ((string) $target['role'] === $role) {
            return $target;
        }

        $now = Db::now();
        return Db::transaction(static function () use ($groupId, $targetUserId, $target, $role, $actorId, $now): array {
            if ($role === self::ROLE_OWNER) {
                // Ownership transfer: the previous owner stays as an admin.
                Db::update('group_members', [
                    'role' => self::ROLE_ADMIN,
                    'updated_at' => $now,
                ], '`group_id` = ? AND `role` = ?', [$groupId, self::ROLE_OWNER]);
                Db::update('groups', ['owner_id' => $targetUserId, 'updated_at' => $now], '`id` = ?', [$groupId]);
                $conversationId = self::conversationId($groupId);
                if ($conversationId !== null) {
                    Db::update('conversations', ['owner_id' => $targetUserId, 'updated_at' => $now], '`id` = ?', [$conversationId]);
                    Db::update('conversation_members', [
                        'role' => self::ROLE_ADMIN,
                        'updated_at' => $now,
                    ], '`conversation_id` = ? AND `role` = ?', [$conversationId, self::ROLE_OWNER]);
                    Db::update('conversation_members', [
                        'role' => self::ROLE_OWNER,
                        'updated_at' => $now,
                    ], '`conversation_id` = ? AND `user_id` = ?', [$conversationId, $targetUserId]);
                }
            } else {
                Db::update('group_members', ['role' => $role, 'updated_at' => $now], '`id` = ?', [(int) $target['id']]);
                $conversationId = self::conversationId($groupId);
                if ($conversationId !== null) {
                    Db::update('conversation_members', [
                        'role' => $role,
                        'updated_at' => $now,
                    ], '`conversation_id` = ? AND `user_id` = ?', [$conversationId, $targetUserId]);
                }
            }

            $row = self::row($groupId, $targetUserId);
            return $row ?? [];
        });
    }

    /* ------------------------------------------------------------------ */
    /* Posting rights                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Who may post in the group conversation.
     *
     * `who_can_post = 'admins'` limits posting to the owner, admins and
     * moderators. The `groups.who_can_post` flag decides whether the
     * restriction is applied at all.
     */
    public static function canPost(int $groupId, int $userId): bool
    {
        $membership = self::activeRow($groupId, $userId);
        if ($membership === null) {
            return false;
        }
        $group = Db::one('SELECT `who_can_post` FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
        $policy = (string) ($group['who_can_post'] ?? GroupService::WHO_CAN_POST_ALL);
        if ($policy !== GroupService::WHO_CAN_POST_ADMINS) {
            return true;
        }
        if (!Settings::enabled('groups.who_can_post', $userId)) {
            return true;
        }
        return in_array((string) $membership['role'], [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_MODERATOR], true);
    }

    /**
     * @return array<string,mixed> the active membership row
     * @throws HttpException 403 when the caller may not post
     */
    public static function assertCanPost(int $groupId, int $userId): array
    {
        $membership = self::requireMember($groupId, $userId);
        if (!self::canPost($groupId, $userId)) {
            throw HttpException::forbidden('Only group admins can post in this group.');
        }
        return $membership;
    }

    /* ------------------------------------------------------------------ */
    /* Conversation plumbing                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The conversation that backs a group.
     */
    public static function conversationId(int $groupId): ?int
    {
        $id = Db::val(
            'SELECT `id` FROM `conversations` WHERE `group_id` = ? AND `type` = ? LIMIT 1',
            [$groupId, 'group'],
            null
        );
        return $id === null ? null : (int) $id;
    }

    /**
     * Add a user to the group conversation (idempotent).
     */
    public static function joinConversation(int $conversationId, int $userId, string $role, string $now): void
    {
        $existing = Db::one(
            'SELECT `id` FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` = ? LIMIT 1',
            [$conversationId, $userId]
        );
        if ($existing !== null) {
            Db::update('conversation_members', [
                'role' => $role,
                'status' => 'active',
                'left_at' => null,
                'updated_at' => $now,
            ], '`id` = ?', [(int) $existing['id']]);
            return;
        }

        Db::insert('conversation_members', [
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'role' => $role,
            'status' => 'active',
            'joined_at' => $now,
            'left_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
