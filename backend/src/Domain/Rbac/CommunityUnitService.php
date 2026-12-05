<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Community Unit service.
 *
 * Community Units are user-requested extensions under an existing Ward
 * (estate, village, layout, district, area, colony, settlement, campus, market).
 * They never create new States, LGAs, or Wards.
 *
 * Workflow:
 *   User requests a Community Unit -> status: pending
 *   Community/LGA/State Coordinator or Admin approves/rejects -> status: approved | rejected
 */
final class CommunityUnitService
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_APPROVED  = 'approved';
    public const STATUS_REJECTED  = 'rejected';

    public const TYPE_ESTATE      = 'estate';
    public const TYPE_VILLAGE     = 'village';
    public const TYPE_LAYOUT      = 'layout';
    public const TYPE_DISTRICT    = 'district';
    public const TYPE_AREA        = 'area';
    public const TYPE_COLONY      = 'colony';
    public const TYPE_SETTLEMENT  = 'settlement';
    public const TYPE_CAMPUS      = 'campus';
    public const TYPE_MARKET      = 'market';

    public const TYPES = [
        self::TYPE_ESTATE, self::TYPE_VILLAGE, self::TYPE_LAYOUT, self::TYPE_DISTRICT,
        self::TYPE_AREA, self::TYPE_COLONY, self::TYPE_SETTLEMENT, self::TYPE_CAMPUS, self::TYPE_MARKET,
    ];

    /** Request a new Community Unit under a Ward. */
    public static function request(int $requestedBy, int $wardId, string $name, string $type): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::validation(['type' => 'Invalid community unit type.']);
        }

        $ward = Db::one('SELECT `id`, `lga_id` FROM `wards` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$wardId]);
        if ($ward === null) {
            throw HttpException::notFound('Ward not found or inactive.');
        }

        // Prevent duplicate pending requests for the same name in the same ward.
        $existing = Db::one(
            'SELECT `id` FROM `community_units` WHERE `ward_id` = ? AND `name` = ? AND `status` = ? LIMIT 1',
            [$wardId, trim($name), self::STATUS_PENDING]
        );
        if ($existing !== null) {
            throw HttpException::conflict('A pending request with this name already exists in this ward.');
        }

        $now = Db::now();
        $id = Db::insert('community_units', [
            'ward_id' => $wardId,
            'name' => trim($name),
            'type' => $type,
            'status' => self::STATUS_PENDING,
            'requested_by' => $requestedBy,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('community_unit.request', $requestedBy, 'community_unit', $id, [
            'ward_id' => $wardId, 'name' => trim($name), 'type' => $type,
        ]);

        return self::find((int) $id);
    }

    /** Find a community unit by ID. */
    public static function find(int $unitId): array
    {
        $row = Db::one(
            'SELECT cu.*, w.`name` AS ward_name, w.`code` AS ward_code,
                    l.`name` AS lga_name, s.`name` AS state_name,
                    u.`username` AS requested_by_name, a.`username` AS approved_by_name
             FROM `community_units` cu
             JOIN `wards` w ON w.`id` = cu.`ward_id`
             JOIN `lgas` l ON l.`id` = w.`lga_id`
             JOIN `states` s ON s.`id` = l.`state_id`
             LEFT JOIN `users` u ON u.`id` = cu.`requested_by`
             LEFT JOIN `users` a ON a.`id` = cu.`approved_by`
             WHERE cu.`id` = ? LIMIT 1',
            [$unitId]
        );
        if ($row === null) {
            throw HttpException::notFound('Community unit not found.');
        }
        return [
            'id' => (int) $row['id'],
            'ward_id' => (int) $row['ward_id'],
            'ward_name' => (string) $row['ward_name'],
            'ward_code' => (string) $row['ward_code'],
            'lga_name' => (string) $row['lga_name'],
            'state_name' => (string) $row['state_name'],
            'name' => (string) $row['name'],
            'type' => (string) $row['type'],
            'status' => (string) $row['status'],
            'requested_by' => $row['requested_by'] === null ? null : (int) $row['requested_by'],
            'requested_by_name' => $row['requested_by_name'] ?? null,
            'approved_by' => $row['approved_by'] === null ? null : (int) $row['approved_by'],
            'approved_by_name' => $row['approved_by_name'] ?? null,
            'approved_at' => $row['approved_at'],
            'rejection_reason' => $row['rejection_reason'],
            'is_active' => (bool) ($row['is_active'] ?? 0),
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /** List community units, optionally filtered by ward and/or status. */
    public static function list(?int $wardId = null, ?string $status = null, int $limit = 25, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if ($wardId !== null) {
            $where[] = 'cu.`ward_id` = ?';
            $params[] = $wardId;
        }
        if ($status !== null) {
            $where[] = 'cu.`status` = ?';
            $params[] = $status;
        }
        $whereClause = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $total = (int) Db::val(
            "SELECT COUNT(*) FROM `community_units` cu {$whereClause}",
            $params,
            0
        );

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all(
            "SELECT cu.*, w.`name` AS ward_name
             FROM `community_units` cu
             JOIN `wards` w ON w.`id` = cu.`ward_id`
             {$whereClause}
             ORDER BY cu.`created_at` DESC
             LIMIT ? OFFSET ?",
            $params
        );

        return [
            'items' => array_map(static function (array $r): array {
                return [
                    'id' => (int) $r['id'],
                    'ward_id' => (int) $r['ward_id'],
                    'ward_name' => (string) $r['ward_name'],
                    'name' => (string) $r['name'],
                    'type' => (string) $r['type'],
                    'status' => (string) $r['status'],
                    'requested_by' => $r['requested_by'] === null ? null : (int) $r['requested_by'],
                    'approved_by' => $r['approved_by'] === null ? null : (int) $r['approved_by'],
                    'is_active' => (bool) ($r['is_active'] ?? 0),
                    'created_at' => $r['created_at'],
                ];
            }, $rows),
            'total' => $total,
        ];
    }

    /**
     * Approve or reject a Community Unit request.
     *
     * Authorized: Community Coordinator (same ward), LGA Coordinator (same LGA),
     * State Coordinator (same state), or Super Admin.
     */
    public static function review(int $unitId, int $reviewerId, string $action, string $note = ''): array
    {
        $unit = self::find($unitId);
        if ($unit['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('This request has already been reviewed.');
        }

        // Authorization: reviewer must have jurisdiction over the unit's ward.
        $wardPath = GeographicAreaService::wardPath((int) $unit['ward_id']);
        if ($wardPath === null) {
            throw HttpException::notFound('Ward not found.');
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
            $authorized = $jur !== null && $jur['ward_id'] === (int) $unit['ward_id'];
        }

        if (!$authorized) {
            throw HttpException::forbidden('You do not have jurisdiction over this ward.');
        }

        $newStatus = $action === 'approve' ? self::STATUS_APPROVED : self::STATUS_REJECTED;
        $now = Db::now();

        Db::update(
            'community_units',
            [
                'status' => $newStatus,
                'approved_by' => $reviewerId,
                'approved_at' => $action === 'approve' ? $now : null,
                'rejection_reason' => $action === 'reject' ? mb_substr(trim($note), 0, 255) : null,
                'updated_at' => $now,
            ],
            '`id` = ?',
            [$unitId]
        );

        Audit::log('community_unit.review', $reviewerId, 'community_unit', $unitId, [
            'action' => $action,
            'new_status' => $newStatus,
            'note' => trim($note),
        ]);

        return self::find($unitId);
    }

    /** Get all valid types. */
    public static function types(): array
    {
        return self::TYPES;
    }
}
