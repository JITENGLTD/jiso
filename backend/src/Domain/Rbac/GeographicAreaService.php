<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Recursive geographic area service.
 *
 * Single backbone table supporting arbitrary administrative depth:
 * Country -> State -> Senatorial District -> LGA -> Ward -> Community -> Estate
 *
 * Used for importing government/INEC datasets without schema changes.
 */
final class GeographicAreaService
{
    public const TYPE_COUNTRY         = 'country';
    public const TYPE_STATE           = 'state';
    public const TYPE_SENATORIAL      = 'senatorial_district';
    public const TYPE_LGA             = 'lga';
    public const TYPE_WARD            = 'ward';
    public const TYPE_COMMUNITY       = 'community';
    public const TYPE_ESTATE          = 'estate';

    /** Valid parent -> child type transitions. */
    private const ALLOWED_CHILDREN = [
        self::TYPE_COUNTRY    => [self::TYPE_STATE, self::TYPE_SENATORIAL],
        self::TYPE_STATE      => [self::TYPE_SENATORIAL, self::TYPE_LGA],
        self::TYPE_SENATORIAL => [self::TYPE_LGA],
        self::TYPE_LGA        => [self::TYPE_WARD],
        self::TYPE_WARD       => [self::TYPE_COMMUNITY, self::TYPE_ESTATE],
        self::TYPE_COMMUNITY  => [self::TYPE_ESTATE],
        self::TYPE_ESTATE     => [],
    ];

    /** Create a geographic area (super admin only). */
    public static function createArea(string $type, string $name, string $code, int $createdBy, ?int $parentId = null): int
    {
        if ($parentId !== null) {
            $parent = Db::one('SELECT `type` FROM `geographic_areas` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$parentId]);
            if ($parent === null) {
                throw HttpException::notFound('Parent geographic area not found.');
            }
            $allowed = self::ALLOWED_CHILDREN[(string) $parent['type']] ?? [];
            if (!in_array($type, $allowed, true)) {
                throw HttpException::validation(['type' => "A '{$type}' cannot be a child of '{$parent['type']}'."]);
            }
        }

        $exists = Db::one('SELECT `id` FROM `geographic_areas` WHERE `code` = ? LIMIT 1', [$code]);
        if ($exists !== null) {
            throw HttpException::conflict("Geographic area code '{$code}' already exists.");
        }

        $now = Db::now();
        $id = Db::insert('geographic_areas', [
            'parent_id' => $parentId,
            'type' => $type,
            'name' => trim($name),
            'code' => $code,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('geographic_area.create', $createdBy, 'geographic_area', $id, [
            'type' => $type, 'name' => trim($name), 'code' => $code, 'parent_id' => $parentId,
        ]);

        return (int) $id;
    }

    /** Get an area by ID with its full ancestor path. */
    public static function area(int $id): ?array
    {
        $row = Db::one('SELECT * FROM `geographic_areas` WHERE `id` = ? LIMIT 1', [$id]);
        if ($row === null) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'parent_id' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'code' => (string) $row['code'],
            'is_active' => (bool) ($row['is_active'] ?? 0),
            'ancestors' => self::ancestors((int) $row['id']),
            'descendants_count' => (int) Db::val(
                'SELECT COUNT(*) FROM `geographic_areas` WHERE `parent_id` = ?',
                [(int) $row['id']], 0
            ),
        ];
    }

    /** Get all ancestor areas from root to the given area's parent. */
    public static function ancestors(int $areaId): array
    {
        $path = [];
        $currentId = $areaId;
        for ($i = 0; $i < 20; $i++) { // safety against cycles
            $row = Db::one('SELECT `id`, `parent_id`, `type`, `name`, `code` FROM `geographic_areas` WHERE `id` = ? LIMIT 1', [$currentId]);
            if ($row === null) {
                break;
            }
            $path[] = [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'name' => (string) $row['name'],
                'code' => (string) $row['code'],
            ];
            if ($row['parent_id'] === null) {
                break;
            }
            $currentId = (int) $row['parent_id'];
        }
        return array_reverse($path);
    }

    /** Get direct children of an area. */
    public static function children(int $parentId): array
    {
        return Db::all(
            'SELECT * FROM `geographic_areas` WHERE `parent_id` = ? AND `is_active` = 1 ORDER BY `name` ASC',
            [$parentId]
        );
    }

    /** Get all root-level areas (countries). */
    public static function roots(): array
    {
        return Db::all('SELECT * FROM `geographic_areas` WHERE `parent_id` IS NULL AND `is_active` = 1 ORDER BY `name` ASC');
    }

    /** Get all areas of a given type, optionally filtered by parent. */
    public static function byType(string $type, ?int $parentId = null): array
    {
        if ($parentId !== null) {
            return Db::all(
                'SELECT * FROM `geographic_areas` WHERE `type` = ? AND `parent_id` = ? AND `is_active` = 1 ORDER BY `name` ASC',
                [$type, $parentId]
            );
        }
        return Db::all(
            'SELECT * FROM `geographic_areas` WHERE `type` = ? AND `is_active` = 1 ORDER BY `name` ASC',
            [$type]
        );
    }

    /** Validate that a ward belongs to an LGA which belongs to a state. */
    public static function validateHierarchy(int $stateId, int $lgaId, int $wardId): bool
    {
        $lga = Db::one('SELECT `id`, `state_id` FROM `lgas` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$lgaId]);
        if ($lga === null || (int) $lga['state_id'] !== $stateId) {
            return false;
        }
        $ward = Db::one('SELECT `id`, `lga_id` FROM `wards` WHERE `id` = ? AND `is_active` = 1 LIMIT 1', [$wardId]);
        return $ward !== null && (int) $ward['lga_id'] === $lgaId;
    }

    /** Get the full jurisdiction path for a ward (state > LGA > ward). */
    public static function wardPath(int $wardId): ?array
    {
        $row = Db::one(
            'SELECT w.`id` AS ward_id, w.`name` AS ward_name, w.`code` AS ward_code,
                    l.`id` AS lga_id, l.`name` AS lga_name, l.`code` AS lga_code,
                    s.`id` AS state_id, s.`name` AS state_name, s.`code` AS state_code,
                    c.`id` AS country_id, c.`name` AS country_name, c.`code` AS country_code
             FROM `wards` w
             JOIN `lgas` l ON l.`id` = w.`lga_id`
             JOIN `states` s ON s.`id` = l.`state_id`
             JOIN `countries` c ON c.`id` = s.`country_id`
             WHERE w.`id` = ? AND w.`is_active` = 1 LIMIT 1',
            [$wardId]
        );
        if ($row === null) {
            return null;
        }
        return [
            'country' => ['id' => (int) $row['country_id'], 'name' => (string) $row['country_name'], 'code' => (string) $row['country_code']],
            'state' => ['id' => (int) $row['state_id'], 'name' => (string) $row['state_name'], 'code' => (string) $row['state_code']],
            'lga' => ['id' => (int) $row['lga_id'], 'name' => (string) $row['lga_name'], 'code' => (string) $row['lga_code']],
            'ward' => ['id' => (int) $row['ward_id'], 'name' => (string) $row['ward_name'], 'code' => (string) $row['ward_code']],
        ];
    }

    /** Deactivate an area (super admin only). */
    public static function deactivate(int $areaId, int $actorId): void
    {
        $row = Db::one('SELECT `id`, `type` FROM `geographic_areas` WHERE `id` = ? LIMIT 1', [$areaId]);
        if ($row === null) {
            throw HttpException::notFound('Geographic area not found.');
        }
        Db::update('geographic_areas', ['is_active' => 0, 'updated_at' => Db::now()], '`id` = ?', [$areaId]);
        Audit::log('geographic_area.deactivate', $actorId, 'geographic_area', $areaId, ['type' => (string) $row['type']]);
    }
}
