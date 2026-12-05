<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Auth;
use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\RequestIp;

/**
 * Core RBAC service.
 *
 * Resolves a user's roles and permissions, checks jurisdiction scope
 * (system > state > lga > ward > community_unit > group), and enforces that
 * actors cannot operate outside their assigned jurisdiction.
 *
 * Role inheritance: a role granted at a higher scope implicitly covers
 * lower scopes. E.g. a state_coordinator can act on any LGA/ward within
 * their state.
 */
final class RbacService
{
    public const SCOPE_SYSTEM        = 'system';
    public const SCOPE_STATE         = 'state';
    public const SCOPE_LGA           = 'lga';
    public const SCOPE_WARD          = 'ward';
    public const SCOPE_COMMUNITY     = 'community';
    public const SCOPE_COMMUNITY_UNIT = 'community_unit';
    public const SCOPE_GROUP         = 'group';

    /** Scope rank: higher number = broader authority. */
    private const SCOPE_RANK = [
        self::SCOPE_GROUP         => 0,
        self::SCOPE_COMMUNITY_UNIT => 1,
        self::SCOPE_COMMUNITY     => 1, // alias: community now maps to community_unit level
        self::SCOPE_WARD          => 2,
        self::SCOPE_LGA           => 3,
        self::SCOPE_STATE         => 4,
        self::SCOPE_SYSTEM        => 5,
    ];

    /** Role -> scope level mapping (derived from roles table). */
    private static array $roleScope = [];

    /** Permission -> scope level mapping. */
    private static array $permScope = [];

    /** Cached permissions per (user_id, scope_type, scope_id). */
    private static array $permCache = [];

    /** Cached user roles. */
    private static array $roleCache = [];

    /** Cached jurisdiction per user. */
    private static array $jurisdictionCache = [];

    /* ------------------------------------------------------------------ */
    /* Role resolution                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * All role keys held by the signed-in user.
     */
    public static function userRoles(int $userId): array
    {
        if (isset(self::$roleCache[$userId])) {
            return self::$roleCache[$userId];
        }

        $rows = Db::all(
            'SELECT r.`key`, r.`scope_level`, ur.`scope_type`, ur.`scope_id`, ur.`expires_at`
             FROM `user_roles` ur
             JOIN `roles` r ON r.`id` = ur.`role_id`
             WHERE ur.`user_id` = ? AND r.`is_active` = 1
                AND (ur.`expires_at` IS NULL OR ur.`expires_at` >= ?)',
            [$userId, Db::now()]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'key'        => (string) $row['key'],
                'scope_level'=> (string) $row['scope_level'],
                'scope_type' => (string) $row['scope_type'],
                'scope_id'   => $row['scope_id'] === null ? null : (int) $row['scope_id'],
                'expires_at' => $row['expires_at'],
            ];
        }
        self::$roleCache[$userId] = $out;
        return $out;
    }

    /**
     * Does the user hold the given role key (at any scope)?
     */
    public static function hasRole(int $userId, string $roleKey): bool
    {
        foreach (self::userRoles($userId) as $role) {
            if ($role['key'] === $roleKey) {
                return true;
            }
        }
        return false;
    }

    /**
     * All permissions held by the signed-in user (flattened, with scope).
     */
    public static function userPermissions(int $userId): array
    {
        $cacheKey = (string) $userId;
        if (isset(self::$permCache[$cacheKey])) {
            return self::$permCache[$cacheKey];
        }

        $roles = self::userRoles($userId);
        if ($roles === []) {
            self::$permCache[$cacheKey] = [];
            return [];
        }

        $roleIds = [];
        foreach ($roles as $role) {
            $roleRow = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? AND `is_active` = 1 LIMIT 1', [$role['key']]);
            if ($roleRow !== null) {
                $roleIds[] = (int) $roleRow['id'];
            }
        }

        if ($roleIds === []) {
            self::$permCache[$cacheKey] = [];
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
        $rows = Db::all(
            "SELECT p.`key`, p.`scope_level`
             FROM `role_permissions` rp
             JOIN `permissions` p ON p.`id` = rp.`permission_id`
             WHERE rp.`role_id` IN ({$placeholders}) AND p.`is_active` = 1",
            $roleIds
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'key'        => (string) $row['key'],
                'scope_level'=> (string) $row['scope_level'],
            ];
        }
        self::$permCache[$cacheKey] = $out;
        return $out;
    }

    /**
     * Check whether the signed-in user holds a permission.
     *
     * Permission scope is resolved from the permission definition. An actor
     * can exercise a permission if their role scope rank >= the permission's
     * required scope rank, AND the actor's jurisdiction covers the target.
     */
    public static function can(int $userId, string $permission, ?int $targetUserId = null, ?int $targetScopeId = null, string $targetScopeType = self::SCOPE_SYSTEM): bool
    {
        $perms = self::userPermissions($userId);
        $hasPerm = false;
        $permScopeLevel = self::SCOPE_SYSTEM;

        foreach ($perms as $p) {
            if ($p['key'] === $permission) {
                $hasPerm = true;
                $permScopeLevel = $p['scope_level'] ?? self::SCOPE_SYSTEM;
                break;
            }
        }
        if (!$hasPerm) {
            return false;
        }

        // Super admin bypass.
        if (self::hasRole($userId, 'super_admin')) {
            return true;
        }

        // Jurisdiction check: actor must have authority over the target scope.
        $jurisdiction = self::userJurisdiction($userId);
        if ($jurisdiction === null) {
            return false;
        }

        // Rank comparison: actor's role scope must be at least the permission's scope.
        $actorScope = self::highestUserScope($userId);
        if ($actorScope === null) {
            return false;
        }
        if ((self::SCOPE_RANK[$actorScope] ?? 0) < (self::SCOPE_RANK[$permScopeLevel] ?? 0)) {
            return false;
        }

        // Resource ownership / jurisdiction coverage.
        if ($targetUserId !== null && $targetUserId !== $userId) {
            return self::jurisdictionCovers($jurisdiction, $targetUserId, $targetScopeId, $targetScopeType);
        }

        return true;
    }

    /**
     * Require a permission, throwing HttpException::forbidden if missing.
     */
    public static function require(
        int $userId,
        string $permission,
        ?int $targetUserId = null,
        ?int $targetScopeId = null,
        string $targetScopeType = self::SCOPE_SYSTEM
    ): void {
        if (!self::can($userId, $permission, $targetUserId, $targetScopeId, $targetScopeType)) {
            throw HttpException::forbidden('Insufficient permissions.', [
                'permission' => $permission,
                'user_id' => $userId,
                'scope_type' => $targetScopeType,
                'scope_id' => $targetScopeId,
            ]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Jurisdiction                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Get the user's current jurisdiction (state, lga, ward, community_unit).
     */
    public static function userJurisdiction(?int $userId): ?array
    {
        if ($userId === null) {
            return null;
        }
        if (isset(self::$jurisdictionCache[$userId])) {
            return self::$jurisdictionCache[$userId];
        }

        $row = Db::one(
            'SELECT uj.`state_id`, uj.`lga_id`, uj.`ward_id`, uj.`community_unit_id`,
                    s.`name` AS state_name, s.`code` AS state_code,
                    l.`name` AS lga_name, l.`code` AS lga_code,
                    w.`name` AS ward_name, w.`code` AS ward_code,
                    cu.`name` AS community_unit_name,
                    cu.`type` AS community_unit_type
             FROM `user_jurisdictions` uj
             JOIN `states` s ON s.`id` = uj.`state_id`
             JOIN `lgas` l ON l.`id` = uj.`lga_id`
             JOIN `wards` w ON w.`id` = uj.`ward_id`
             LEFT JOIN `community_units` cu ON cu.`id` = uj.`community_unit_id`
             WHERE uj.`user_id` = ? AND uj.`is_current` = 1 LIMIT 1',
            [$userId]
        );

        if ($row === null) {
            self::$jurisdictionCache[$userId] = null;
            return null;
        }

        $out = [
            'state_id'          => (int) $row['state_id'],
            'state_name'        => (string) $row['state_name'],
            'state_code'        => (string) $row['state_code'],
            'lga_id'            => (int) $row['lga_id'],
            'lga_name'          => (string) $row['lga_name'],
            'lga_code'          => (string) $row['lga_code'],
            'ward_id'           => (int) $row['ward_id'],
            'ward_name'         => (string) $row['ward_name'],
            'ward_code'         => (string) $row['ward_code'],
            'community_unit_id' => $row['community_unit_id'] === null ? null : (int) $row['community_unit_id'],
            'community_unit_name' => $row['community_unit_name'] ?? null,
            'community_unit_type' => $row['community_unit_type'] ?? null,
        ];
        self::$jurisdictionCache[$userId] = $out;
        return $out;
    }

    /**
     * Set (or update) a user's current jurisdiction.
     * Each user has exactly one current jurisdiction (state, lga, ward).
     * community_unit_id is optional.
     */
    public static function setJurisdiction(
        int $userId,
        int $stateId,
        int $lgaId,
        int $wardId,
        ?int $communityUnitId,
        int $assignedBy
    ): void {
        $now = Db::now();

        // Validate hierarchy: ward must belong to lga which must belong to state.
        if (!GeographicAreaService::validateHierarchy($stateId, $lgaId, $wardId)) {
            throw HttpException::validation(['ward_id' => 'Invalid State/LGA/Ward combination.']);
        }

        // Community unit must belong to the selected ward (if provided).
        if ($communityUnitId !== null) {
            $unit = Db::one(
                'SELECT `id`, `status` FROM `community_units` WHERE `id` = ? AND `is_active` = 1 LIMIT 1',
                [$communityUnitId]
            );
            if ($unit === null) {
                throw HttpException::notFound('Community unit not found or inactive.');
            }
            if ((string) $unit['status'] !== CommunityUnitService::STATUS_APPROVED) {
                throw HttpException::validation(['community_unit_id' => 'Community unit is not approved.']);
            }
        }

        // Archive any existing current jurisdiction.
        Db::update(
            'user_jurisdictions',
            ['is_current' => 0, 'updated_at' => $now],
            '`user_id` = ? AND `is_current` = 1',
            [$userId]
        );

        $existing = Db::one(
            'SELECT `id` FROM `user_jurisdictions` WHERE `user_id` = ? AND `effective_to` IS NULL LIMIT 1',
            [$userId]
        );

        if ($existing !== null) {
            Db::update(
                'user_jurisdictions',
                [
                    'state_id' => $stateId,
                    'lga_id' => $lgaId,
                    'ward_id' => $wardId,
                    'community_unit_id' => $communityUnitId,
                    'effective_from' => $now,
                    'effective_to' => null,
                    'is_current' => 1,
                    'updated_by' => $assignedBy,
                    'updated_at' => $now,
                ],
                '`id` = ?',
                [(int) $existing['id']]
            );
        } else {
            Db::insert('user_jurisdictions', [
                'user_id' => $userId,
                'state_id' => $stateId,
                'lga_id' => $lgaId,
                'ward_id' => $wardId,
                'community_unit_id' => $communityUnitId,
                'address' => null,
                'effective_from' => $now,
                'effective_to' => null,
                'is_current' => 1,
                'created_by' => $assignedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        unset(self::$jurisdictionCache[$userId]);

        Audit::log('jurisdiction.assign', $assignedBy, 'user', $userId, [
            'state_id' => $stateId, 'lga_id' => $lgaId, 'ward_id' => $wardId,
            'community_unit_id' => $communityUnitId,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Role assignment                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Grant a role to a user within a scope.
     */
    public static function grantRole(
        int $userId,
        string $roleKey,
        string $scopeType,
        ?int $scopeId,
        int $grantedBy,
        ?string $expiresAt = null
    ): int {
        $role = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? AND `is_active` = 1 LIMIT 1', [$roleKey]);
        if ($role === null) {
            throw HttpException::notFound("Unknown role: {$roleKey}");
        }

        $now = Db::now();
        $id = Db::insert('user_roles', [
            'user_id' => $userId,
            'role_id' => (int) $role['id'],
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'granted_by' => $grantedBy,
            'granted_at' => $now,
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        unset(self::$roleCache[$userId]);
        unset(self::$permCache[(string) $userId]);

        Audit::log('role.grant', $grantedBy, 'user', $userId, [
            'role' => $roleKey, 'scope_type' => $scopeType, 'scope_id' => $scopeId,
        ]);

        return (int) $id;
    }

    /**
     * Revoke a role from a user within a scope.
     */
    public static function revokeRole(int $userId, string $roleKey, string $scopeType, ?int $scopeId, int $revokedBy): void
    {
        $role = Db::one('SELECT `id` FROM `roles` WHERE `key` = ? LIMIT 1', [$roleKey]);
        if ($role === null) {
            return;
        }

        Db::delete(
            'user_roles',
            '`user_id` = ? AND `role_id` = ? AND `scope_type` = ? AND (`scope_id` IS ? OR `scope_id` = ?)',
            [$userId, (int) $role['id'], $scopeType, $scopeId, $scopeId]
        );

        unset(self::$roleCache[$userId]);
        unset(self::$permCache[(string) $userId]);

        Audit::log('role.revoke', $revokedBy, 'user', $userId, [
            'role' => $roleKey, 'scope_type' => $scopeType, 'scope_id' => $scopeId,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Highest scope level the user holds any role at.
     */
    private static function highestUserScope(int $userId): ?string
    {
        $best = null;
        $bestRank = 0;
        foreach (self::userRoles($userId) as $role) {
            $rank = self::SCOPE_RANK[$role['scope_level']] ?? 0;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $role['scope_level'];
            }
        }
        return $best;
    }

    /**
     * Normalize a scope type string for comparison.
     * 'community' is treated as 'community_unit' level since communities
     * were replaced by wards + community_units.
     */
    private static function normalizeScope(string $scopeType): string
    {
        return $scopeType === self::SCOPE_COMMUNITY ? self::SCOPE_COMMUNITY_UNIT : $scopeType;
    }

    /**
     * Does the actor's jurisdiction cover the target user/scope?
     */
    private static function jurisdictionCovers(array $jurisdiction, int $targetUserId, ?int $targetScopeId, string $targetScopeType): bool
    {
        $targetJuris = self::userJurisdiction($targetUserId);
        if ($targetJuris === null) {
            return false;
        }

        $actorType = self::normalizeScope($jurisdiction['scope_type'] ?? self::SCOPE_SYSTEM);

        // System scope covers everything.
        if ((self::SCOPE_RANK[$actorType] ?? 0) >= self::SCOPE_RANK[self::SCOPE_SYSTEM]) {
            return true;
        }

        // State scope: same state.
        if ($actorType === self::SCOPE_STATE) {
            return $jurisdiction['state_id'] === $targetJuris['state_id'];
        }

        // LGA scope: same LGA.
        if ($actorType === self::SCOPE_LGA) {
            return $jurisdiction['lga_id'] === $targetJuris['lga_id'];
        }

        // Ward scope: same ward (covers community_units under it).
        if ($actorType === self::SCOPE_WARD) {
            return $jurisdiction['ward_id'] === $targetJuris['ward_id'];
        }

        // Community unit scope: same community unit.
        if ($actorType === self::SCOPE_COMMUNITY_UNIT) {
            return $jurisdiction['community_unit_id'] !== null
                && $jurisdiction['community_unit_id'] === $targetJuris['community_unit_id'];
        }

        return false;
    }

    /**
     * All users within the same jurisdiction as the actor, for listing.
     */
    public static function usersInJurisdiction(int $actorId, string $scopeType = self::SCOPE_WARD, ?int $scopeId = null): array
    {
        $jur = self::userJurisdiction($actorId);
        if ($jur === null) {
            return [];
        }

        $stateId = $jur['state_id'];
        $lgaId = $jur['lga_id'];
        $wardId = $jur['ward_id'];
        $communityUnitId = $jur['community_unit_id'];

        $where = [];
        $params = [];

        switch ($scopeType) {
            case self::SCOPE_STATE:
                $where[] = 'uj.`state_id` = ?';
                $params[] = $stateId;
                break;
            case self::SCOPE_LGA:
                $where[] = 'uj.`state_id` = ? AND uj.`lga_id` = ?';
                $params[] = $stateId;
                $params[] = $lgaId;
                break;
            case self::SCOPE_WARD:
            default:
                $where[] = 'uj.`ward_id` = ?';
                $params[] = $wardId;
                break;
            case self::SCOPE_COMMUNITY_UNIT:
                if ($communityUnitId === null) {
                    return [];
                }
                $where[] = 'uj.`community_unit_id` = ?';
                $params[] = $communityUnitId;
                break;
        }

        // Override with explicit scope_id if provided.
        if ($scopeId !== null) {
            $where = [];
            $params = [];
            switch ($scopeType) {
                case self::SCOPE_STATE:
                    $where[] = 'uj.`state_id` = ?';
                    $params[] = $scopeId;
                    break;
                case self::SCOPE_LGA:
                    $where[] = 'uj.`lga_id` = ?';
                    $params[] = $scopeId;
                    break;
                case self::SCOPE_WARD:
                default:
                    $where[] = 'uj.`ward_id` = ?';
                    $params[] = $scopeId;
                    break;
                case self::SCOPE_COMMUNITY_UNIT:
                    $where[] = 'uj.`community_unit_id` = ?';
                    $params[] = $scopeId;
                    break;
            }
        }

        $whereClause = implode(' AND ', $where);

        $rows = Db::all(
            "SELECT uj.`user_id` AS `id`, u.`username`, u.`email`, u.`phone`, u.`status`,
                    uj.`state_id`, uj.`lga_id`, uj.`ward_id`, uj.`community_unit_id`
             FROM `user_jurisdictions` uj
             JOIN `users` u ON u.`id` = uj.`user_id`
             WHERE u.`deleted_at` IS NULL AND uj.`is_current` = 1 AND {$whereClause}
             ORDER BY u.`username` ASC",
            $params
        );

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'email' => (string) $row['email'],
                'phone' => (string) $row['phone'],
                'status' => (string) $row['status'],
                'state_id' => (int) $row['state_id'],
                'lga_id' => (int) $row['lga_id'],
                'ward_id' => (int) $row['ward_id'],
                'community_unit_id' => $row['community_unit_id'] === null ? null : (int) $row['community_unit_id'],
            ];
        }, $rows);
    }

    /** Clear all caches (used by tests/seeding). */
    public static function clearCache(): void
    {
        self::$roleCache = [];
        self::$permCache = [];
        self::$jurisdictionCache = [];
        self::$roleScope = [];
        self::$permScope = [];
    }
}
