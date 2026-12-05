<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Group and subgroup management with RBAC.
 *
 * Group Admins: create/manage groups, create subgroups, assign moderators.
 * Group Moderators: moderate assigned groups/subgroups only (remove content,
 * warn users, report violations).
 *
 * Jurisdiction: a group moderator's authority is limited to their assigned
 * group/subgroup. Community/LGA/State coordinators can moderate groups
 * within their jurisdiction.
 */
final class GroupManagementService
{
    public const ROLE_OWNER   = 'owner';
    public const ROLE_ADMIN   = 'admin';
    public const ROLE_MODERATOR = 'moderator';
    public const ROLE_MEMBER  = 'member';

    public const STATUS_ACTIVE   = 'active';
    public const STATUS_PENDING  = 'pending';
    public const STATUS_BANNED   = 'banned';
    public const STATUS_LEFT     = 'left';

    /* ------------------------------------------------------------------ */
    /* Group management                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Create a group. The creator becomes the owner.
     */
    public static function createGroup(
        int $creatorId,
        string $name,
        string $description = '',
        string $privacy = 'public',
        string $whoCanPost = 'all'
    ): array {
        $now = Db::now();

        // Insert into existing `groups` table.
        $groupId = Db::insert('groups', [
            'owner_id' => $creatorId,
            'name' => trim($name),
            'description' => mb_substr(trim($description), 0, 255),
            'privacy' => $privacy,
            'who_can_post' => $whoCanPost,
            'max_members' => 500,
            'member_limit' => 500,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Create group_memberships entry for the owner.
        Db::insert('group_memberships', [
            'group_id' => $groupId,
            'user_id' => $creatorId,
            'role' => self::ROLE_OWNER,
            'status' => self::STATUS_ACTIVE,
            'joined_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('group.create', $creatorId, 'group', $groupId, [
            'name' => trim($name), 'privacy' => $privacy,
        ]);

        return [
            'id' => (int) $groupId,
            'owner_id' => $creatorId,
            'name' => trim($name),
            'role' => self::ROLE_OWNER,
            'created_at' => $now,
        ];
    }

    /**
     * Get group details with membership info for the actor.
     */
    public static function groupDetail(int $groupId, int $actorId): array
    {
        $row = Db::one('SELECT * FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
        if ($row === null) {
            throw HttpException::notFound('Group not found.');
        }

        $membership = Db::one(
            'SELECT * FROM `group_memberships` WHERE `group_id` = ? AND `user_id` = ? LIMIT 1',
            [$groupId, $actorId]
        );

        $canModerate = $membership !== null
            && in_array((string) $membership['role'], [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_MODERATOR], true)
            && (string) $membership['status'] === self::STATUS_ACTIVE;

        return [
            'id' => (int) $row['id'],
            'owner_id' => (int) $row['owner_id'],
            'name' => (string) $row['name'],
            'description' => $row['description'],
            'privacy' => (string) $row['privacy'],
            'who_can_post' => (string) $row['who_can_post'],
            'max_members' => (int) $row['max_members'],
            'is_premium' => (bool) ($row['is_premium'] ?? 0),
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'user_role' => $membership === null ? null : (string) $membership['role'],
            'user_status' => $membership === null ? null : (string) $membership['status'],
            'can_moderate' => $canModerate,
        ];
    }

    /**
     * Assign or remove a Group Moderator (owner/admin only).
     */
    public static function setModerator(int $groupId, int $actorId, int $targetUserId, bool $assign): void
    {
        $actorMembership = self::requireGroupRole($actorId, $groupId, [self::ROLE_OWNER, self::ROLE_ADMIN]);

        if ($actorId === $targetUserId) {
            throw HttpException::validation(['target_user_id' => 'You cannot change your own moderator status.']);
        }

        $targetMembership = Db::one(
            'SELECT * FROM `group_memberships` WHERE `group_id` = ? AND `user_id` = ? LIMIT 1',
            [$groupId, $targetUserId]
        );
        if ($targetMembership === null) {
            throw HttpException::notFound('User is not a member of this group.');
        }

        $newRole = $assign ? self::ROLE_MODERATOR : self::ROLE_MEMBER;
        $now = Db::now();

        Db::update(
            'group_memberships',
            ['role' => $newRole, 'updated_at' => $now],
            '`id` = ?',
            [(int) $targetMembership['id']]
        );

        Audit::log('group.moderator.' . ($assign ? 'assign' : 'remove'), $actorId, 'group', $groupId, [
            'target_user_id' => $targetUserId,
            'new_role' => $newRole,
        ]);
    }

    /**
     * Create a subgroup within a group (group admin/owner only).
     */
    public static function createSubgroup(
        int $actorId,
        int $groupId,
        string $name,
        string $description = '',
        bool $isPrivate = false,
        ?int $parentId = null
    ): array {
        self::requireGroupRole($actorId, $groupId, [self::ROLE_OWNER, self::ROLE_ADMIN]);

        if ($parentId !== null) {
            $parent = Db::one('SELECT `id` FROM `subgroups` WHERE `id` = ? AND `group_id` = ? LIMIT 1', [$parentId, $groupId]);
            if ($parent === null) {
                throw HttpException::notFound('Parent subgroup not found.');
            }
        }

        $now = Db::now();
        $id = Db::insert('subgroups', [
            'group_id' => $groupId,
            'parent_id' => $parentId,
            'name' => trim($name),
            'description' => mb_substr(trim($description), 0, 255),
            'is_private' => $isPrivate ? 1 : 0,
            'created_by' => $actorId,
            'created_at' => $now,
        ]);

        // Creator becomes subgroup owner.
        Db::insert('subgroup_memberships', [
            'subgroup_id' => $id,
            'user_id' => $actorId,
            'role' => self::ROLE_OWNER,
            'status' => self::STATUS_ACTIVE,
            'joined_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('subgroup.create', $actorId, 'subgroup', $id, [
            'group_id' => $groupId, 'name' => trim($name), 'is_private' => $isPrivate,
        ]);

        return [
            'id' => (int) $id,
            'group_id' => $groupId,
            'parent_id' => $parentId,
            'name' => trim($name),
            'role' => self::ROLE_OWNER,
            'created_at' => $now,
        ];
    }

    /**
     * Add a user to a subgroup (subgroup owner/moderator or group admin/owner).
     */
    public static function addSubgroupMember(int $actorId, int $subgroupId, int $userId): void
    {
        $subgroup = Db::one('SELECT * FROM `subgroups` WHERE `id` = ? LIMIT 1', [$subgroupId]);
        if ($subgroup === null) {
            throw HttpException::notFound('Subgroup not found.');
        }

        // Actor must be subgroup owner/moderator or group owner/admin.
        $subMembership = Db::one(
            'SELECT * FROM `subgroup_memberships` WHERE `subgroup_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [$subgroupId, $actorId, self::STATUS_ACTIVE]
        );
        $isSubMod = $subMembership !== null
            && in_array((string) $subMembership['role'], [self::ROLE_OWNER, self::ROLE_MODERATOR], true);

        $groupMembership = Db::one(
            'SELECT * FROM `group_memberships` WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [(int) $subgroup['group_id'], $actorId, self::STATUS_ACTIVE]
        );
        $isGroupAdmin = $groupMembership !== null
            && in_array((string) $groupMembership['role'], [self::ROLE_OWNER, self::ROLE_ADMIN], true);

        if (!$isSubMod && !$isGroupAdmin) {
            throw HttpException::forbidden('You cannot add members to this subgroup.');
        }

        $existing = Db::one(
            'SELECT * FROM `subgroup_memberships` WHERE `subgroup_id` = ? AND `user_id` = ? LIMIT 1',
            [$subgroupId, $userId]
        );
        if ($existing !== null) {
            throw HttpException::conflict('User is already a member of this subgroup.');
        }

        $now = Db::now();
        Db::insert('subgroup_memberships', [
            'subgroup_id' => $subgroupId,
            'user_id' => $userId,
            'role' => self::ROLE_MEMBER,
            'status' => self::STATUS_ACTIVE,
            'joined_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('subgroup.member.add', $actorId, 'subgroup', $subgroupId, [
            'target_user_id' => $userId,
        ]);
    }

    /**
     * Remove a user from a subgroup.
     */
    public static function removeSubgroupMember(int $actorId, int $subgroupId, int $userId): void
    {
        $subgroup = Db::one('SELECT * FROM `subgroups` WHERE `id` = ? LIMIT 1', [$subgroupId]);
        if ($subgroup === null) {
            throw HttpException::notFound('Subgroup not found.');
        }

        if ($actorId === $userId) {
            // Self-leave is allowed.
            Db::update(
                'subgroup_memberships',
                ['status' => self::STATUS_LEFT, 'left_at' => Db::now(), 'updated_at' => Db::now()],
                '`subgroup_id` = ? AND `user_id` = ? AND `status` = ?',
                [$subgroupId, $userId, self::STATUS_ACTIVE]
            );
            return;
        }

        // Actor must be subgroup owner/moderator or group owner/admin.
        $subMembership = Db::one(
            'SELECT * FROM `subgroup_memberships` WHERE `subgroup_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [$subgroupId, $actorId, self::STATUS_ACTIVE]
        );
        $isSubMod = $subMembership !== null
            && in_array((string) $subMembership['role'], [self::ROLE_OWNER, self::ROLE_MODERATOR], true);

        $groupMembership = Db::one(
            'SELECT * FROM `group_memberships` WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [(int) $subgroup['group_id'], $actorId, self::STATUS_ACTIVE]
        );
        $isGroupAdmin = $groupMembership !== null
            && in_array((string) $groupMembership['role'], [self::ROLE_OWNER, self::ROLE_ADMIN], true);

        if (!$isSubMod && !$isGroupAdmin) {
            throw HttpException::forbidden('You cannot remove members from this subgroup.');
        }

        Db::update(
            'subgroup_memberships',
            ['status' => self::STATUS_LEFT, 'left_at' => Db::now(), 'updated_at' => Db::now()],
            '`subgroup_id` = ? AND `user_id` = ? AND `status` = ?',
            [$subgroupId, $userId, self::STATUS_ACTIVE]
        );

        Audit::log('subgroup.member.remove', $actorId, 'subgroup', $subgroupId, [
            'target_user_id' => $userId,
        ]);
    }

    /**
     * List members of a group.
     */
    public static function groupMembers(int $groupId, int $actorId, int $limit = 25, int $offset = 0): array
    {
        $group = Db::one('SELECT `id` FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
        if ($group === null) {
            throw HttpException::notFound('Group not found.');
        }

        $rows = Db::all(
            'SELECT gm.*, u.`username`, u.`email`
             FROM `group_memberships` gm
             JOIN `users` u ON u.`id` = gm.`user_id`
             WHERE gm.`group_id` = ? AND gm.`status` = ?
             ORDER BY gm.`joined_at` ASC
             LIMIT ? OFFSET ?',
            [$groupId, self::STATUS_ACTIVE, $limit, $offset]
        );

        $items = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
                'status' => (string) $row['status'],
                'joined_at' => $row['joined_at'],
            ];
        }, $rows);

        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * Require that the actor has one of the given roles in the group.
     */
    private static function requireGroupRole(int $actorId, int $groupId, array $allowedRoles): array
    {
        $membership = Db::one(
            'SELECT * FROM `group_memberships` WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [$groupId, $actorId, self::STATUS_ACTIVE]
        );
        if ($membership === null || !in_array((string) $membership['role'], $allowedRoles, true)) {
            throw HttpException::forbidden('You do not have the required role in this group.');
        }
        return $membership;
    }
}
