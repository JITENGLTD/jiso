<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Relocation service.
 *
 * Handles temporal jurisdiction changes:
 *   - User submits a relocation request (pending)
 *   - Authorized reviewer approves/rejects
 *   - On approval: archive current jurisdiction, create new one, record address history
 */
final class RelocationService
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_APPROVED  = 'approved';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Request a relocation to a new State/LGA/Ward.
     */
    public static function request(
        int $userId,
        int $toStateId,
        int $toLgaId,
        int $toWardId,
        ?int $toCommunityUnitId,
        ?string $toAddress,
        ?string $reason
    ): array {
        $current = Db::one(
            'SELECT * FROM `user_jurisdictions` WHERE `user_id` = ? AND `is_current` = 1 LIMIT 1',
            [$userId]
        );

        $fromStateId = $current['state_id'] ?? null;
        $fromLgaId = $current['lga_id'] ?? null;
        $fromWardId = $current['ward_id'] ?? null;

        // Validate target hierarchy.
        if (!GeographicAreaService::validateHierarchy($toStateId, $toLgaId, $toWardId)) {
            throw HttpException::validation(['to_ward_id' => 'Invalid State/LGA/Ward combination.']);
        }

        // Community unit must belong to the selected ward (if provided).
        if ($toCommunityUnitId !== null) {
            $unit = Db::one(
                'SELECT `id`, `ward_id`, `status` FROM `community_units` WHERE `id` = ? AND `is_active` = 1 LIMIT 1',
                [$toCommunityUnitId]
            );
            if ($unit === null) {
                throw HttpException::notFound('Community unit not found or inactive.');
            }
            if ((int) $unit['ward_id'] !== $toWardId) {
                throw HttpException::validation(['to_community_unit_id' => 'Community unit does not belong to the selected ward.']);
            }
            if ((string) $unit['status'] !== CommunityUnitService::STATUS_APPROVED) {
                throw HttpException::validation(['to_community_unit_id' => 'Community unit is not approved.']);
            }
        }

        // No-op if nothing changed.
        if ($fromStateId === $toStateId && $fromLgaId === $toLgaId && $fromWardId === $toWardId
            && ((int) ($current['community_unit_id'] ?? 0) === (int) ($toCommunityUnitId ?? 0))) {
            throw HttpException::validation(['to_ward_id' => 'No jurisdiction change detected.']);
        }

        // Prevent duplicate pending relocation requests.
        $existing = Db::one(
            'SELECT `id` FROM `relocation_requests` WHERE `user_id` = ? AND `status` = ? LIMIT 1',
            [$userId, self::STATUS_PENDING]
        );
        if ($existing !== null) {
            throw HttpException::conflict('You already have a pending relocation request.');
        }

        $now = Db::now();
        $id = Db::insert('relocation_requests', [
            'user_id' => $userId,
            'from_state_id' => $fromStateId,
            'from_lga_id' => $fromLgaId,
            'from_ward_id' => $fromWardId,
            'to_state_id' => $toStateId,
            'to_lga_id' => $toLgaId,
            'to_ward_id' => $toWardId,
            'to_community_unit_id' => $toCommunityUnitId,
            'to_address' => $toAddress,
            'reason' => mb_substr(trim((string) $reason), 0, 500),
            'status' => self::STATUS_PENDING,
            'requested_at' => $now,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('relocation.request', $userId, 'relocation_request', $id, [
            'from_state_id' => $fromStateId,
            'to_state_id' => $toStateId,
            'to_ward_id' => $toWardId,
        ]);

        return self::findRequest((int) $id);
    }

    /** Find a relocation request by ID. */
    public static function findRequest(int $requestId): array
    {
        $row = Db::one(
            'SELECT rr.*, u.`username` AS user_name, r.`username` AS reviewer_name
             FROM `relocation_requests` rr
             JOIN `users` u ON u.`id` = rr.`user_id`
             LEFT JOIN `users` r ON r.`id` = rr.`reviewed_by`
             WHERE rr.`id` = ? LIMIT 1',
            [$requestId]
        );
        if ($row === null) {
            throw HttpException::notFound('Relocation request not found.');
        }
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'user_name' => (string) $row['user_name'],
            'from_state_id' => $row['from_state_id'] === null ? null : (int) $row['from_state_id'],
            'from_lga_id' => $row['from_lga_id'] === null ? null : (int) $row['from_lga_id'],
            'from_ward_id' => $row['from_ward_id'] === null ? null : (int) $row['from_ward_id'],
            'to_state_id' => (int) $row['to_state_id'],
            'to_lga_id' => (int) $row['to_lga_id'],
            'to_ward_id' => (int) $row['to_ward_id'],
            'to_community_unit_id' => $row['to_community_unit_id'] === null ? null : (int) $row['to_community_unit_id'],
            'to_address' => $row['to_address'],
            'reason' => $row['reason'],
            'status' => (string) $row['status'],
            'requested_at' => $row['requested_at'],
            'reviewed_by' => $row['reviewed_by'] === null ? null : (int) $row['reviewed_by'],
            'reviewed_by_name' => $row['reviewer_name'] ?? null,
            'reviewed_at' => $row['reviewed_at'],
            'review_note' => $row['review_note'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * Approve or reject a relocation request.
     *
     * On approval:
     *   - Archive current user_jurisdiction (effective_to = now, is_current = 0)
     *   - Insert new user_jurisdiction (is_current = 1)
     *   - Insert address_history record
     */
    public static function review(int $requestId, int $reviewerId, string $action, string $note = ''): array
    {
        $request = self::findRequest($requestId);
        if ($request['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('This relocation request has already been reviewed.');
        }

        // Authorization: reviewer must have jurisdiction over the TARGET ward.
        $wardPath = GeographicAreaService::wardPath((int) $request['to_ward_id']);
        if ($wardPath === null) {
            throw HttpException::notFound('Target ward not found.');
        }

        $authorized = false;
        if (RbacService::hasRole($reviewerId, 'super_admin')) {
            $authorized = true;
        } elseif (RbacService::hasRole($reviewerId, 'state_coordinator')) {
            $jur = RbacService::userJurisdiction($reviewerId);
            $authorized = $jur !== null && $jur['state_id'] === $wardPath['state']['id'];
        } elseif (RbacService::hasRole($reviewerId, 'lga_coordinator')) {
            $jur = RbacService::userJurisdiction($reviewerId);
            $authorized = $jur !== null && $jur['lga_id'] === $wardPath['lga']['id'];
        } elseif (RbacService::hasRole($reviewerId, 'community_coordinator')) {
            $jur = RbacService::userJurisdiction($reviewerId);
            $authorized = $jur !== null && $jur['ward_id'] === (int) $request['to_ward_id'];
        }

        if (!$authorized) {
            throw HttpException::forbidden('You do not have jurisdiction over the target ward.');
        }

        $newStatus = $action === 'approve' ? self::STATUS_APPROVED : self::STATUS_REJECTED;
        $now = Db::now();

        Db::update(
            'relocation_requests',
            [
                'status' => $newStatus,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => $now,
                'review_note' => mb_substr(trim($note), 0, 500),
                'updated_at' => $now,
            ],
            '`id` = ?',
            [$requestId]
        );

        if ($action === 'approve') {
            self::applyRelocation((int) $request['user_id'], $request, $reviewerId);
        }

        Audit::log('relocation.review', $reviewerId, 'relocation_request', $requestId, [
            'action' => $action,
            'new_status' => $newStatus,
            'user_id' => (int) $request['user_id'],
        ]);

        return self::findRequest($requestId);
    }

    /** Apply an approved relocation: archive old jurisdiction, create new one, record history. */
    private static function applyRelocation(int $userId, array $request, int $reviewerId): void
    {
        $now = Db::now();
        $toCommunityUnitId = $request['to_community_unit_id'] ?? null;

        // 1. Archive current jurisdiction.
        Db::update(
            'user_jurisdictions',
            ['effective_to' => $now, 'is_current' => 0, 'updated_at' => $now],
            '`user_id` = ? AND `is_current` = 1',
            [$userId]
        );

        // 2. Record address history for the old jurisdiction.
        $old = Db::one(
            'SELECT * FROM `user_jurisdictions` WHERE `user_id` = ? AND `is_current` = 0 AND `effective_to` = ? ORDER BY `id` DESC LIMIT 1',
            [$userId, $now]
        );
        if ($old !== null) {
            Db::insert('address_history', [
                'user_id' => $userId,
                'state_id' => (int) $old['state_id'],
                'lga_id' => (int) $old['lga_id'],
                'ward_id' => (int) $old['ward_id'],
                'community_unit_id' => $old['community_unit_id'] === null ? null : (int) $old['community_unit_id'],
                'address' => $old['address'],
                'effective_from' => $old['effective_from'],
                'effective_to' => $now,
                'created_at' => $now,
            ]);
        }

        // 3. Create new current jurisdiction.
        Db::insert('user_jurisdictions', [
            'user_id' => $userId,
            'state_id' => (int) $request['to_state_id'],
            'lga_id' => (int) $request['to_lga_id'],
            'ward_id' => (int) $request['to_ward_id'],
            'community_unit_id' => $toCommunityUnitId,
            'address' => $request['to_address'],
            'effective_from' => $now,
            'effective_to' => null,
            'is_current' => 1,
            'created_by' => $reviewerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Clear Rbac cache so permission recalculation picks up the new jurisdiction.
        RbacService::clearCache();

        Audit::log('relocation.apply', $reviewerId, 'user', $userId, [
            'to_state_id' => (int) $request['to_state_id'],
            'to_lga_id' => (int) $request['to_lga_id'],
            'to_ward_id' => (int) $request['to_ward_id'],
            'to_community_unit_id' => $toCommunityUnitId,
        ]);
    }

    /** Cancel a pending relocation request (user or admin). */
    public static function cancel(int $requestId, int $actorId): void
    {
        $request = self::findRequest($requestId);
        if ($request['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('Only pending requests can be cancelled.');
        }
        if ($request['user_id'] !== $actorId && !RbacService::hasRole($actorId, 'super_admin')) {
            throw HttpException::forbidden('Only the requester or a super admin can cancel this request.');
        }

        Db::update(
            'relocation_requests',
            ['status' => self::STATUS_CANCELLED, 'updated_at' => Db::now()],
            '`id` = ?',
            [$requestId]
        );

        Audit::log('relocation.cancel', $actorId, 'relocation_request', $requestId, []);
    }

    /** List relocation requests, optionally filtered by user or status. */
    public static function list(?int $userId = null, ?string $status = null, int $limit = 25, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'rr.`user_id` = ?';
            $params[] = $userId;
        }
        if ($status !== null) {
            $where[] = 'rr.`status` = ?';
            $params[] = $status;
        }
        $whereClause = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $total = (int) Db::val(
            "SELECT COUNT(*) FROM `relocation_requests` rr {$whereClause}",
            $params,
            0
        );

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all(
            "SELECT rr.*, u.`username` AS user_name
             FROM `relocation_requests` rr
             JOIN `users` u ON u.`id` = rr.`user_id`
             {$whereClause}
             ORDER BY rr.`requested_at` DESC
             LIMIT ? OFFSET ?",
            $params
        );

        return [
            'items' => array_map(static function (array $r): array {
                return [
                    'id' => (int) $r['id'],
                    'user_id' => (int) $r['user_id'],
                    'user_name' => (string) $r['user_name'],
                    'status' => (string) $r['status'],
                    'to_state_id' => (int) $r['to_state_id'],
                    'to_lga_id' => (int) $r['to_lga_id'],
                    'to_ward_id' => (int) $r['to_ward_id'],
                    'requested_at' => $r['requested_at'],
                    'reviewed_at' => $r['reviewed_at'],
                ];
            }, $rows),
            'total' => $total,
        ];
    }

    /** Get the current jurisdiction for a user. */
    public static function currentJurisdiction(int $userId): ?array
    {
        $row = Db::one(
            'SELECT uj.*, s.`name` AS state_name, s.`code` AS state_code,
                    l.`name` AS lga_name, l.`code` AS lga_code,
                    w.`name` AS ward_name, w.`code` AS ward_code,
                    cu.`name` AS community_unit_name, cu.`type` AS community_unit_type
             FROM `user_jurisdictions` uj
             JOIN `states` s ON s.`id` = uj.`state_id`
             JOIN `lgas` l ON l.`id` = uj.`lga_id`
             JOIN `wards` w ON w.`id` = uj.`ward_id`
             LEFT JOIN `community_units` cu ON cu.`id` = uj.`community_unit_id`
             WHERE uj.`user_id` = ? AND uj.`is_current` = 1 LIMIT 1',
            [$userId]
        );
        if ($row === null) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'state_id' => (int) $row['state_id'],
            'state_name' => (string) $row['state_name'],
            'state_code' => (string) $row['state_code'],
            'lga_id' => (int) $row['lga_id'],
            'lga_name' => (string) $row['lga_name'],
            'lga_code' => (string) $row['lga_code'],
            'ward_id' => (int) $row['ward_id'],
            'ward_name' => (string) $row['ward_name'],
            'ward_code' => (string) $row['ward_code'],
            'community_unit_id' => $row['community_unit_id'] === null ? null : (int) $row['community_unit_id'],
            'community_unit_name' => $row['community_unit_name'] ?? null,
            'community_unit_type' => $row['community_unit_type'] ?? null,
            'address' => $row['address'],
            'effective_from' => $row['effective_from'],
            'is_current' => (bool) ($row['is_current'] ?? 0),
        ];
    }

    /** Get jurisdiction history for a user. */
    public static function history(int $userId): array
    {
        return Db::all(
            'SELECT uj.*, s.`name` AS state_name, l.`name` AS lga_name, w.`name` AS ward_name,
                    cu.`name` AS community_unit_name
             FROM `user_jurisdictions` uj
             JOIN `states` s ON s.`id` = uj.`state_id`
             JOIN `lgas` l ON l.`id` = uj.`lga_id`
             JOIN `wards` w ON w.`id` = uj.`ward_id`
             LEFT JOIN `community_units` cu ON cu.`id` = uj.`community_unit_id`
             WHERE uj.`user_id` = ?
             ORDER BY uj.`effective_from` DESC',
            [$userId]
        );
    }
}
