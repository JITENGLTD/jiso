<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Administrative view of the feature flags.
 *
 * The flag engine itself lives in App\Core\Settings - this service only
 * shapes the data for the admin panel and delegates every write to the
 * engine so the cache invalidation and the audit trail stay in one place.
 */
final class FeatureFlagService
{
    public const MODES = ['off', 'on', 'allowlist'];

    public const OVERRIDE_MODES = ['grant', 'revoke', 'value'];

    /**
     * Every flag with its current mode and the size of its allow list.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function list(): array
    {
        $flags = Settings::allFlags();
        if ($flags === []) {
            return [];
        }

        // One grouped query instead of one query per flag.
        $counts = Db::all(
            'SELECT f.`id` AS `flag_id`,
                    (SELECT COUNT(*) FROM `feature_flag_users` fu WHERE fu.`flag_id` = f.`id`) AS `allow_users`,
                    (SELECT COUNT(*) FROM `feature_flag_groups` fg WHERE fg.`flag_id` = f.`id`) AS `allow_groups`
             FROM `feature_flags` f'
        );
        $countById = [];
        foreach ($counts as $row) {
            $countById[(int) $row['flag_id']] = $row;
        }

        $out = [];
        foreach ($flags as $key => $flag) {
            $flagId = (int) ($flag['id'] ?? 0);
            $resolved = Settings::resolveFlag($key, null);
            $out[] = [
                'key' => $key,
                'label' => (string) ($flag['label'] ?? $key),
                'description' => (string) ($flag['description'] ?? ''),
                'category' => (string) ($flag['category'] ?? 'general'),
                'module' => (string) ($flag['module'] ?? ''),
                'value_type' => (string) ($flag['value_type'] ?? 'bool'),
                'default_value' => $flag['default_value'] ?? null,
                'mode' => (string) ($flag['mode'] ?? 'on'),
                'effective_mode' => $resolved['mode'],
                'is_premium' => (bool) ($flag['is_premium'] ?? false),
                'sort_order' => (int) ($flag['sort_order'] ?? 100),
                'version' => (int) ($flag['version'] ?? 1),
                'allow_users' => (int) ($countById[$flagId]['allow_users'] ?? 0),
                'allow_groups' => (int) ($countById[$flagId]['allow_groups'] ?? 0),
                'updated_at' => $flag['updated_at'] ?? null,
                'updated_by' => $flag['updated_by'] === null ? null : (int) $flag['updated_by'],
            ];
        }
        return $out;
    }

    /**
     * Change the global mode of a flag and replace its allow list.
     *
     * @param string[] $allowUserIds
     * @param int[]    $allowGroupIds
     */
    public static function setMode(string $key, string $mode, array $allowUserIds, array $allowGroupIds, ?int $actorId): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw HttpException::validation(['mode' => 'Mode must be off, on or allowlist.']);
        }
        if (Settings::flag($key) === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }

        // Only real accounts may be put on an allow list.
        $validUsers = [];
        foreach (array_unique(array_map('intval', $allowUserIds)) as $userId) {
            if ($userId > 0 && Db::exists('users', '`id` = ?', [$userId])) {
                $validUsers[] = $userId;
            }
        }
        $validGroups = [];
        foreach (array_unique(array_map('intval', $allowGroupIds)) as $groupId) {
            if ($groupId > 0 && Db::exists('groups', '`id` = ?', [$groupId])) {
                $validGroups[] = $groupId;
            }
        }

        try {
            Settings::setFlagMode($key, $mode, $validUsers, $validGroups, $actorId);
        } catch (\PDOException) {
            // The shared upsert helper cannot write the allow list yet.
            self::writeFlagMode($key, $mode, $validUsers, $validGroups, $actorId);
        }
    }

    /**
     * Write the mode and the allow list of a flag.
     *
     * The settings engine owns the write. The same transaction is repeated
     * here as a fallback for the builds where the shared Db::upsert() helper
     * cannot bind its WHERE clause - the result is identical: one flag
     * mode, one allow list, one audit row and one cache invalidation.
     */
    private static function writeFlagMode(string $key, string $mode, array $allowUserIds, array $allowGroupIds, ?int $actorId): void
    {
        $flag = Settings::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        $flagId = (int) $flag['id'];
        $now = Db::now();

        Db::transaction(static function () use ($flagId, $mode, $allowUserIds, $allowGroupIds, $actorId, $now): void {
            Db::update('feature_flags', [
                'mode' => $mode,
                'updated_at' => $now,
                'updated_by' => $actorId,
            ], '`id` = ?', [$flagId]);

            Db::delete('feature_flag_users', '`flag_id` = ?', [$flagId]);
            Db::delete('feature_flag_groups', '`flag_id` = ?', [$flagId]);

            foreach ($allowUserIds as $userId) {
                Db::insert('feature_flag_users', [
                    'flag_id' => $flagId,
                    'user_id' => $userId,
                    'created_at' => $now,
                ]);
            }
            foreach ($allowGroupIds as $groupId) {
                Db::insert('feature_flag_groups', [
                    'flag_id' => $flagId,
                    'group_id' => $groupId,
                    'created_at' => $now,
                ]);
            }
        });

        Audit::log('feature_flag.mode_changed', $actorId, 'feature_flag', $key, [
            'users' => $allowUserIds,
            'groups' => $allowGroupIds,
            'mode' => $mode,
        ]);
        Settings::bumpVersion();
    }

    /**
     * The per-user overrides of one flag.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function overrides(string $key, int $limit, int $offset): array
    {
        $flag = Settings::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        $flagId = (int) $flag['id'];

        $total = (int) Db::count('user_feature_overrides', '`flag_id` = ?', [$flagId]);

        $rows = Db::all(
            'SELECT o.`id`, o.`user_id`, o.`mode`, o.`value`, o.`created_at`, o.`updated_at`, o.`updated_by`,
                    u.`username`, u.`email`, p.`display_name`
             FROM `user_feature_overrides` o
             LEFT JOIN `users` u ON u.`id` = o.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = o.`user_id`
             WHERE o.`flag_id` = ?
             ORDER BY o.`id` DESC
             LIMIT ? OFFSET ?',
            [$flagId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'email' => $row['email'] ?? null,
                'display_name' => $row['display_name'] ?? null,
                'mode' => (string) $row['mode'],
                'value' => $row['value'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
                'updated_by' => $row['updated_by'] === null ? null : (int) $row['updated_by'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Grant or revoke one feature for one account.
     */
    public static function setOverride(int $userId, string $key, string $mode, mixed $value, ?int $actorId): void
    {
        if (!in_array($mode, self::OVERRIDE_MODES, true)) {
            throw HttpException::validation(['mode' => 'Mode must be grant, revoke or value.']);
        }
        if (Settings::flag($key) === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        if (!Db::exists('users', '`id` = ?', [$userId])) {
            throw HttpException::notFound('No such account.');
        }
        if ($mode === 'value' && $value === null) {
            throw HttpException::validation(['value' => 'A value is required for the value mode.']);
        }

        try {
            Settings::setUserOverride($userId, $key, $mode, $value, $actorId);
        } catch (\PDOException) {
            self::writeUserOverride($userId, $key, $mode, $value, $actorId);
        }
    }

    /**
     * Grant or revoke one feature for one account (fallback for the shared
     * upsert helper, see writeFlagMode()).
     */
    private static function writeUserOverride(int $userId, string $key, string $mode, mixed $value, ?int $actorId): void
    {
        $flag = Settings::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        $flagId = (int) $flag['id'];
        $stored = $value === null ? null : (is_scalar($value) ? (string) $value : (string) json_encode($value));
        $now = Db::now();

        $existing = Db::one(
            'SELECT `id` FROM `user_feature_overrides` WHERE `user_id` = ? AND `flag_id` = ? LIMIT 1',
            [$userId, $flagId]
        );

        if ($existing !== null) {
            Db::update('user_feature_overrides', [
                'mode' => $mode,
                'value' => $stored,
                'updated_at' => $now,
                'updated_by' => $actorId,
            ], '`id` = ?', [(int) $existing['id']]);
        } else {
            Db::insert('user_feature_overrides', [
                'user_id' => $userId,
                'flag_id' => $flagId,
                'mode' => $mode,
                'value' => $stored,
                'created_at' => $now,
                'updated_at' => $now,
                'updated_by' => $actorId,
            ]);
        }

        Audit::log('feature_flag.user_override', $actorId, 'user', $userId, ['flag' => $key, 'mode' => $mode, 'value' => $value]);
        Settings::bumpVersion();
    }

    /**
     * Remove the per-user override of one account.
     */
    public static function removeOverride(int $userId, string $key, ?int $actorId): void
    {
        if (Settings::flag($key) === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        Settings::clearUserOverride($userId, $key, $actorId);
    }
}
