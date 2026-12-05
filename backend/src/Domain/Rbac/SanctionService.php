<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Sanction management.
 *
 * Sanctions can be applied by authorized roles within their jurisdiction.
 * Types: warning, mute, restrict, suspend, ban, freeze_wallet.
 * Each sanction has a scope (system/state/LGA/community/group) and optional expiry.
 */
final class SanctionService
{
    public const TYPE_WARNING   = 'warning';
    public const TYPE_MUTE      = 'mute';
    public const TYPE_RESTRICT  = 'restrict';
    public const TYPE_SUSPEND   = 'suspend';
    public const TYPE_BAN       = 'ban';
    public const TYPE_FREEZE    = 'freeze_wallet';

    public const SCOPE_SYSTEM  = 'system';
    public const SCOPE_STATE   = 'state';
    public const SCOPE_LGA     = 'lga';
    public const SCOPE_COMMUNITY = 'community';
    public const SCOPE_GROUP   = 'group';

    /**
     * Apply a sanction to a user.
     *
     * The actor must hold a permission that allows sanctions at the given scope,
     * and their jurisdiction must cover the target user.
     */
    public static function apply(
        int $actorId,
        int $targetUserId,
        string $type,
        string $reason,
        string $scopeType = self::SCOPE_COMMUNITY,
        ?int $scopeId = null,
        ?string $expiresAt = null,
        ?int $disputeId = null
    ): array {
        $targetUserId = (int) $targetUserId;
        if ($actorId === $targetUserId) {
            throw HttpException::validation(['target_user_id' => 'You cannot sanction yourself.']);
        }

        // Permission check: actor must hold sanctions.<type> at the required scope.
        $perm = 'sanctions.' . $type;
        RbacService::require($actorId, $perm, $targetUserId, $scopeId, $scopeType);

        // Jurisdiction check: actor's jurisdiction must cover target.
        $actorJuris = RbacService::userJurisdiction($actorId);
        $targetJuris = RbacService::userJurisdiction($targetUserId);
        if ($actorJuris === null || $targetJuris === null) {
            throw HttpException::forbidden('Both parties must be assigned to a jurisdiction.');
        }

        if (!self::jurisdictionCovers($actorJuris, $targetJuris, $scopeType, $scopeId)) {
            throw HttpException::forbidden('Target is outside your jurisdiction.');
        }

        $now = Db::now();
        $id = Db::insert('sanctions', [
            'user_id' => $targetUserId,
            'applied_by' => $actorId,
            'dispute_id' => $disputeId,
            'type' => $type,
            'reason' => mb_substr(trim($reason), 0, 500),
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Apply status changes for suspend/ban.
        if ($type === self::TYPE_SUSPEND) {
            Db::update('users', ['status' => 'suspended', 'updated_at' => $now], '`id` = ?', [$targetUserId]);
        } elseif ($type === self::TYPE_BAN) {
            Db::update('users', ['status' => 'banned', 'updated_at' => $now], '`id` = ?', [$targetUserId]);
        }

        Audit::log('sanction.apply', $actorId, 'user', $targetUserId, [
            'type' => $type,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'expires_at' => $expiresAt,
            'dispute_id' => $disputeId,
        ]);

        return [
            'id' => (int) $id,
            'user_id' => $targetUserId,
            'applied_by' => $actorId,
            'type' => $type,
            'reason' => trim($reason),
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'expires_at' => $expiresAt,
            'created_at' => $now,
        ];
    }

    /**
     * Lift (expire) a sanction early.
     */
    public static function lift(int $sanctionId, int $actorId, string $reason = ''): void
    {
        $row = Db::one('SELECT * FROM `sanctions` WHERE `id` = ? LIMIT 1', [$sanctionId]);
        if ($row === null) {
            throw HttpException::notFound('Sanction not found.');
        }

        // Only the applier or a super admin can lift.
        if ((int) $row['applied_by'] !== $actorId && !RbacService::hasRole($actorId, 'super_admin')) {
            throw HttpException::forbidden('Only the sanction applier or a super admin can lift it.');
        }

        $now = Db::now();
        Db::update(
            'sanctions',
            ['expires_at' => $now, 'updated_at' => $now, 'reason' => mb_substr(trim($reason), 0, 500) . ' [lifted]'],
            '`id` = ?',
            [$sanctionId]
        );

        // If this was a suspend/ban, restore status if no other active sanctions.
        if (in_array((string) $row['type'], [self::TYPE_SUSPEND, self::TYPE_BAN], true)) {
            $active = Db::one(
                'SELECT `id` FROM `sanctions` WHERE `user_id` = ? AND `type` IN (?, ?)
                 AND (`expires_at` IS NULL OR `expires_at` >= ?) AND `id` != ?
                 LIMIT 1',
                [(int) $row['user_id'], self::TYPE_SUSPEND, self::TYPE_BAN, Db::now(), $sanctionId]
            );
            if ($active === null) {
                Db::update('users', ['status' => 'active', 'updated_at' => $now], '`id` = ?', [(int) $row['user_id']]);
            }
        }

        Audit::log('sanction.lift', $actorId, 'sanction', $sanctionId, ['reason' => trim($reason)]);
    }

    /**
     * All active sanctions for a user.
     */
    public static function activeForUser(int $userId): array
    {
        return Db::all(
            'SELECT s.*, u.`username` AS applied_by_name
             FROM `sanctions` s
             LEFT JOIN `users` u ON u.`id` = s.`applied_by`
             WHERE s.`user_id` = ?
               AND (s.`expires_at` IS NULL OR s.`expires_at` >= ?)
             ORDER BY s.`created_at` DESC',
            [$userId, Db::now()]
        );
    }

    /**
     * Check if a user has any active sanction of a given type.
     */
    public static function hasActive(int $userId, ?string $type = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM `sanctions` WHERE `user_id` = ?
                AND (`expires_at` IS NULL OR `expires_at` >= ?)';
        $params = [$userId, Db::now()];
        if ($type !== null) {
            $sql .= ' AND `type` = ?';
            $params[] = $type;
        }
        return (int) Db::val($sql, $params, 0) > 0;
    }

    /**
     * Does the actor's jurisdiction cover the target's jurisdiction at the given scope?
     */
    private static function jurisdictionCovers(array $actorJuris, array $targetJuris, string $scopeType, ?int $scopeId): bool
    {
        $ranks = ['community' => 1, 'lga' => 2, 'state' => 3, 'system' => 4];

        // System covers all.
        if ($scopeType === self::SCOPE_SYSTEM) {
            return true;
        }

        // Super admin covers all.
        // (handled by caller via permission check, but here too)

        // Community scope: same community.
        if ($scopeType === self::SCOPE_COMMUNITY) {
            return $actorJuris['community_id'] === $targetJuris['community_id'];
        }

        // LGA scope: same LGA.
        if ($scopeType === self::SCOPE_LGA) {
            return $actorJuris['lga_id'] === $targetJuris['lga_id'];
        }

        // State scope: same state.
        if ($scopeType === self::SCOPE_STATE) {
            return $actorJuris['state_id'] === $targetJuris['state_id'];
        }

        return false;
    }
}
