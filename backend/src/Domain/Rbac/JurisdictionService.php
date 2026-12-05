<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Jurisdiction hierarchy service.
 *
 * State -> LGA -> Ward. Each user belongs to exactly one of each.
 * Higher levels can view and act on everything beneath them within their
 * jurisdiction.
 */
final class JurisdictionService
{
    public const SCOPE_SYSTEM  = 'system';
    public const SCOPE_STATE   = 'state';
    public const SCOPE_LGA     = 'lga';
    public const SCOPE_WARD    = 'ward';

    /** All states. */
    public static function states(?string $code = null): array
    {
        if ($code !== null) {
            $row = Db::one('SELECT * FROM `states` WHERE `code` = ? AND `is_active` = 1 LIMIT 1', [$code]);
            return $row === null ? [] : [$row];
        }
        return Db::all('SELECT * FROM `states` WHERE `is_active` = 1 ORDER BY `name` ASC');
    }

    /** All LGAs, optionally filtered by state. */
    public static function lgas(?int $stateId = null): array
    {
        if ($stateId !== null) {
            return Db::all(
                'SELECT * FROM `lgas` WHERE `state_id` = ? AND `is_active` = 1 ORDER BY `name` ASC',
                [$stateId]
            );
        }
        return Db::all('SELECT * FROM `lgas` WHERE `is_active` = 1 ORDER BY `name` ASC');
    }

    /** All wards, optionally filtered by LGA. */
    public static function wards(?int $lgaId = null): array
    {
        if ($lgaId !== null) {
            return Db::all(
                'SELECT * FROM `wards` WHERE `lga_id` = ? AND `is_active` = 1 ORDER BY `name` ASC',
                [$lgaId]
            );
        }
        return Db::all('SELECT * FROM `wards` WHERE `is_active` = 1 ORDER BY `name` ASC');
    }

    /**
     * Create a state (super admin only).
     */
    public static function createState(string $name, string $code, int $createdBy): int
    {
        $exists = Db::one('SELECT `id` FROM `states` WHERE `code` = ? LIMIT 1', [strtoupper($code)]);
        if ($exists !== null) {
            throw HttpException::conflict("State code '{$code}' already exists.");
        }

        $now = Db::now();
        $id = Db::insert('states', [
            'name' => $name,
            'code' => strtoupper($code),
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('jurisdiction.state.create', $createdBy, 'state', $id, ['name' => $name, 'code' => strtoupper($code)]);
        return (int) $id;
    }

    /**
     * Create an LGA within a state (super admin only).
     */
    public static function createLga(string $name, string $code, int $stateId, int $createdBy): int
    {
        $state = Db::one('SELECT `id` FROM `states` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$stateId]);
        if ($state === null) {
            throw HttpException::notFound('State not found.');
        }
        $exists = Db::one('SELECT `id` FROM `lgas` WHERE `code` = ? LIMIT 1', [strtoupper($code)]);
        if ($exists !== null) {
            throw HttpException::conflict("LGA code '{$code}' already exists.");
        }

        $now = Db::now();
        $id = Db::insert('lgas', [
            'state_id' => $stateId,
            'name' => $name,
            'code' => strtoupper($code),
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('jurisdiction.lga.create', $createdBy, 'lga', $id, ['name' => $name, 'code' => strtoupper($code), 'state_id' => $stateId]);
        return (int) $id;
    }

    /**
     * Create a ward within an LGA (super admin only).
     */
    public static function createWard(string $name, string $code, int $lgaId, int $createdBy): int
    {
        $lga = Db::one('SELECT `id`, `state_id` FROM `lgas` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$lgaId]);
        if ($lga === null) {
            throw HttpException::notFound('LGA not found.');
        }
        $exists = Db::one('SELECT `id` FROM `wards` WHERE `code` = ? LIMIT 1', [strtoupper($code)]);
        if ($exists !== null) {
            throw HttpException::conflict("Ward code '{$code}' already exists.");
        }

        $now = Db::now();
        $id = Db::insert('wards', [
            'lga_id' => $lgaId,
            'name' => $name,
            'code' => strtoupper($code),
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('jurisdiction.ward.create', $createdBy, 'ward', $id, [
            'name' => $name, 'code' => strtoupper($code), 'lga_id' => $lgaId, 'state_id' => (int) $lga['state_id'],
        ]);
        return (int) $id;
    }

    /**
     * Full path for a jurisdiction assignment (state > LGA > ward).
     */
    public static function jurisdictionPath(int $userId): ?array
    {
        $row = Db::one(
            'SELECT s.`name` AS state, l.`name` AS lga, w.`name` AS ward
             FROM `user_jurisdictions` uj
             JOIN `states` s ON s.`id` = uj.`state_id`
             JOIN `lgas` l ON l.`id` = uj.`lga_id`
             JOIN `wards` w ON w.`id` = uj.`ward_id`
             WHERE uj.`user_id` = ? AND uj.`is_current` = 1 LIMIT 1',
            [$userId]
        );
        return $row === null ? null : [
            'state' => (string) $row['state'],
            'lga' => (string) $row['lga'],
            'ward' => (string) $row['ward'],
        ];
    }
}
