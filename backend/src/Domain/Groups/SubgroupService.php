<?php
declare(strict_types=1);

namespace App\Domain\Groups;

use App\Core\Db;
use App\Core\HttpException;

/**
 * Breakout rooms ("subgroups") inside a group chat.
 *
 * A subgroup is a small room that only a subset of the group can see. It is
 * used for team channels, moderators' rooms and private announcements.
 */
final class SubgroupService
{
    /** Maximum number of subgroups per group - keeps the list bounded. */
    private const MAX_SUBGROUPS = 200;

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $groupId, int $subgroupId): ?array
    {
        return Db::one(
            'SELECT * FROM `subgroups` WHERE `id` = ? AND `group_id` = ? LIMIT 1',
            [$subgroupId, $groupId]
        );
    }

    /**
     * @return array<string,mixed>
     */
    public static function require(int $groupId, int $subgroupId): array
    {
        $subgroup = self::find($groupId, $subgroupId);
        if ($subgroup === null) {
            throw HttpException::notFound('Subgroup not found.');
        }
        return $subgroup;
    }

    /**
     * List the subgroups of a group with their member counts.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function list(int $groupId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `subgroups` WHERE `group_id` = ?', [$groupId], 0);
        $rows = Db::all(
            'SELECT s.*, (SELECT COUNT(*) FROM `subgroup_members` sm WHERE sm.`subgroup_id` = s.`id`) AS `member_count`
             FROM `subgroups` s
             WHERE s.`group_id` = ?
             ORDER BY s.`created_at` DESC, s.`id` DESC
             LIMIT ? OFFSET ?',
            [$groupId, $limit, $offset]
        );
        return ['items' => array_map([self::class, 'shape'], $rows), 'total' => $total];
    }

    /**
     * Create a subgroup.
     *
     * @return array<string,mixed>
     */
    public static function create(int $groupId, int $creatorId, string $name, string $description, bool $isPrivate): array
    {
        $name = trim($name);
        if ($name === '') {
            throw HttpException::validation(['name' => 'The subgroup needs a name.']);
        }
        $total = (int) Db::val('SELECT COUNT(*) FROM `subgroups` WHERE `group_id` = ?', [$groupId], 0);
        if ($total >= self::MAX_SUBGROUPS) {
            throw HttpException::conflict('This group has reached its subgroup limit.');
        }

        $now = Db::now();
        $subgroupId = Db::insert('subgroups', [
            'group_id' => $groupId,
            'parent_id' => null,
            'name' => $name,
            'description' => trim($description),
            'is_private' => $isPrivate ? 1 : 0,
            'created_by' => $creatorId,
            'created_at' => $now,
        ]);

        // The creator is always the first member of a subgroup.
        Db::insert('subgroup_members', [
            'subgroup_id' => $subgroupId,
            'user_id' => $creatorId,
            'role' => MemberService::ROLE_OWNER,
            'joined_at' => $now,
        ]);

        $subgroup = self::require($groupId, $subgroupId);
        return self::shape($subgroup);
    }

    /**
     * List the members of a subgroup.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listMembers(int $groupId, int $subgroupId, int $limit, int $offset): array
    {
        self::require($groupId, $subgroupId);
        $total = (int) Db::val('SELECT COUNT(*) FROM `subgroup_members` WHERE `subgroup_id` = ?', [$subgroupId], 0);
        $rows = Db::all(
            'SELECT sm.*, u.`username`, p.`display_name`
             FROM `subgroup_members` sm
             JOIN `users` u ON u.`id` = sm.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = sm.`user_id`
             WHERE sm.`subgroup_id` = ?
             ORDER BY sm.`joined_at` ASC, sm.`id` ASC
             LIMIT ? OFFSET ?',
            [$subgroupId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Add a group member to a subgroup.
     *
     * @return array<string,mixed>
     */
    public static function addMember(int $groupId, int $subgroupId, int $userId, int $actorId): array
    {
        self::require($groupId, $subgroupId);
        // Only members of the parent group may join one of its subgroups.
        $membership = MemberService::row($groupId, $userId);
        if ($membership === null || (string) $membership['status'] !== MemberService::STATUS_ACTIVE) {
            throw HttpException::validation(['user_id' => 'That user is not a member of the group.']);
        }
        $existing = Db::one(
            'SELECT * FROM `subgroup_members` WHERE `subgroup_id` = ? AND `user_id` = ? LIMIT 1',
            [$subgroupId, $userId]
        );
        if ($existing !== null) {
            throw HttpException::conflict('That user is already in the subgroup.');
        }
        $now = Db::now();
        $id = Db::insert('subgroup_members', [
            'subgroup_id' => $subgroupId,
            'user_id' => $userId,
            'role' => MemberService::ROLE_MEMBER,
            'joined_at' => $now,
        ]);
        return Db::one('SELECT * FROM `subgroup_members` WHERE `id` = ? LIMIT 1', [$id]) ?? [];
    }

    /**
     * Remove a member from a subgroup.
     */
    public static function removeMember(int $groupId, int $subgroupId, int $userId): void
    {
        self::require($groupId, $subgroupId);
        $existing = Db::one(
            'SELECT * FROM `subgroup_members` WHERE `subgroup_id` = ? AND `user_id` = ? LIMIT 1',
            [$subgroupId, $userId]
        );
        if ($existing === null) {
            throw HttpException::notFound('That user is not in the subgroup.');
        }
        Db::delete('subgroup_members', '`id` = ?', [(int) $existing['id']]);
    }

    /**
     * Shape a subgroup row for the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function shape(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'group_id' => (int) ($row['group_id'] ?? 0),
            'parent_id' => isset($row['parent_id']) && $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'name' => (string) ($row['name'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'is_private' => (bool) ($row['is_private'] ?? false),
            'created_by' => (int) ($row['created_by'] ?? 0),
            'member_count' => isset($row['member_count']) ? (int) $row['member_count'] : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
}
