<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Settings registry + feature-flag engine.
 *
 * ONE resolution engine serves both "feature flags" (on/off/allow-list) and
 * "settings" (limits, prices, thresholds, texts). Both support:
 *
 *   - a global default
 *   - a per-group override
 *   - a per-user override  (highest precedence)
 *
 * Feature flag modes
 *   off        - disabled for everybody
 *   on         - enabled for everybody
 *   allowlist  - enabled only for the listed users and/or groups
 *
 * A per-user override can additionally grant or revoke a single feature for
 * one account regardless of the global mode.
 *
 * Every read is cached (APCu or file cache) and the cache is invalidated with a
 * monotonically increasing version number so changes take effect immediately.
 */
final class Settings
{
    /** @var array<string,array<string,mixed>>|null */
    private static ?array $flagCache = null;
    /** @var array<string,array<string,mixed>>|null */
    private static ?array $settingCache = null;
    private static ?int $version = null;
    /** @var array<int,array<string,mixed>> userId => resolved overrides */
    private static array $userOverrideCache = [];
    /** @var array<int,array<string,mixed>> userId => resolved allow-list grants */
    private static array $grantCache = [];

    /* ------------------------------------------------------------------ */
    /* Versioning / cache                                                   */
    /* ------------------------------------------------------------------ */

    public static function version(): int
    {
        if (self::$version !== null) {
            return self::$version;
        }
        try {
            $row = Db::one('SELECT `value` FROM `settings_meta` WHERE `key` = ? LIMIT 1', ['version']);
            self::$version = (int) ($row['value'] ?? 1);
        } catch (\Throwable) {
            self::$version = 1;
        }
        return self::$version;
    }

    public static function bumpVersion(): void
    {
        try {
            $current = self::version();
            Db::run(
                'UPDATE `settings_meta` SET `value` = ? WHERE `key` = ?',
                [(string) ($current + 1), 'version']
            );
            if (Db::count('settings_meta', '`key` = ?', ['version']) === 0) {
                Db::insert('settings_meta', ['`key`' => 'version', 'value' => (string) ($current + 1), 'updated_at' => Db::now()]);
            }
        } catch (\Throwable $e) {
            Logger::warning('Unable to bump settings version', ['error' => $e->getMessage()]);
        }
        self::$version = null;
        self::$flagCache = null;
        self::$settingCache = null;
        self::$userOverrideCache = [];
        self::$grantCache = [];
        Cache::forgetPrefix('settings');
    }

    private static function cacheKey(string $kind): string
    {
        return 'settings:' . $kind . ':' . self::version();
    }

    /* ------------------------------------------------------------------ */
    /* Feature flags                                                        */
    /* ------------------------------------------------------------------ */

    /** @return array<string,array<string,mixed>> */
    public static function allFlags(): array
    {
        if (self::$flagCache !== null) {
            return self::$flagCache;
        }
        self::$flagCache = Cache::remember(self::cacheKey('flags'), 300, static function (): array {
            try {
                $rows = Db::all('SELECT * FROM `feature_flags` ORDER BY `sort_order` ASC, `flag_key` ASC');
            } catch (\Throwable) {
                return [];
            }
            $out = [];
            foreach ($rows as $row) {
                $row['id'] = (int) $row['id'];
                $out[(string) $row['flag_key']] = $row;
            }
            return $out;
        });
        return self::$flagCache;
    }

    /** @return array<string,mixed>|null */
    public static function flag(string $key): ?array
    {
        return self::allFlags()[$key] ?? null;
    }

    /** @return array<int,array<string,mixed>> */
    private static function userOverrides(int $userId): array
    {
        if (isset(self::$userOverrideCache[$userId])) {
            return self::$userOverrideCache[$userId];
        }
        $rows = Cache::remember(self::cacheKey('override:' . $userId), 300, static function () use ($userId): array {
            try {
                $rows = Db::all(
                    'SELECT o.*, f.`flag_key` FROM `user_feature_overrides` o
                     JOIN `feature_flags` f ON f.`id` = o.`flag_id`
                     WHERE o.`user_id` = ?',
                    [$userId]
                );
            } catch (\Throwable) {
                return [];
            }
            $out = [];
            foreach ($rows as $row) {
                $out[(string) $row['flag_key']] = $row;
            }
            return $out;
        });
        self::$userOverrideCache[$userId] = $rows;
        return $rows;
    }

    /**
     * Grants for an allow-list flag: the user appears directly in
     * feature_flag_users, or belongs to a group listed in feature_flag_groups.
     *
     * @return array<string,true>
     */
    private static function grants(int $userId): array
    {
        if (isset(self::$grantCache[$userId])) {
            return self::$grantCache[$userId];
        }
        $rows = Cache::remember(self::cacheKey('grant:' . $userId), 300, static function () use ($userId): array {
            $granted = [];
            try {
                $direct = Db::all(
                    'SELECT f.`flag_key` FROM `feature_flag_users` fu
                     JOIN `feature_flags` f ON f.`id` = fu.`flag_id`
                     WHERE fu.`user_id` = ?',
                    [$userId]
                );
                foreach ($direct as $row) {
                    $granted[(string) $row['flag_key']] = true;
                }
                $viaGroup = Db::all(
                    'SELECT DISTINCT f.`flag_key` FROM `feature_flag_groups` fg
                     JOIN `feature_flags` f ON f.`id` = fg.`flag_id`
                     JOIN `group_members` gm ON gm.`group_id` = fg.`group_id`
                     WHERE gm.`user_id` = ? AND gm.`status` = ?',
                    [$userId, 'active']
                );
                foreach ($viaGroup as $row) {
                    $granted[(string) $row['flag_key']] = true;
                }
            } catch (\Throwable) {
                return [];
            }
            return $granted;
        });
        self::$grantCache[$userId] = $rows;
        return $rows;
    }

    /**
     * Resolve a feature flag for a user.
     *
     * @return array{enabled:bool, value:mixed, mode:string, source:string}
     */
    public static function resolveFlag(string $key, ?int $userId = null): array
    {
        $flag = self::flag($key);
        if ($flag === null) {
            // Unknown flag: fail closed for anything that looks like a feature.
            return ['enabled' => false, 'value' => null, 'mode' => 'off', 'source' => 'unknown'];
        }

        $defaultValue = $flag['default_value'];
        $mode = (string) ($flag['mode'] ?? 'on');
        $source = 'global';

        if ($userId !== null) {
            $override = self::userOverrides($userId)[$key] ?? null;
            if ($override !== null) {
                $overrideMode = (string) $override['mode'];
                if ($overrideMode === 'revoke') {
                    return ['enabled' => false, 'value' => null, 'mode' => 'revoke', 'source' => 'user_override'];
                }
                if ($overrideMode === 'grant') {
                    $mode = 'on';
                    $source = 'user_override';
                } elseif ($overrideMode === 'value') {
                    return [
                        'enabled' => (bool) $override['value'],
                        'value' => $override['value'],
                        'mode' => 'value',
                        'source' => 'user_override',
                    ];
                }
            }
        }

        if ($mode === 'allowlist') {
            $enabled = $userId !== null && isset(self::grants($userId)[$key]);
            $source = $userId !== null ? 'allowlist' : 'global';
            return ['enabled' => $enabled, 'value' => $defaultValue, 'mode' => $mode, 'source' => $source];
        }

        $enabled = $mode === 'on';
        return ['enabled' => $enabled, 'value' => $defaultValue, 'mode' => $mode, 'source' => $source];
    }

    public static function enabled(string $key, ?int $userId = null): bool
    {
        return self::resolveFlag($key, $userId)['enabled'];
    }

    public static function flagValue(string $key, ?int $userId = null): mixed
    {
        return self::resolveFlag($key, $userId)['value'];
    }

    public static function flagInt(string $key, ?int $userId = null, int $default = 0): int
    {
        $value = self::flagValue($key, $userId);
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function flagString(string $key, ?int $userId = null, string $default = ''): string
    {
        $value = self::flagValue($key, $userId);
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * The full list of feature flags with their resolved state for a user.
     * This is exactly what the client caches and refreshes after login.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function permittedFeatures(?int $userId = null): array
    {
        $out = [];
        foreach (self::allFlags() as $key => $flag) {
            $resolved = self::resolveFlag($key, $userId);
            $out[] = [
                'key' => $key,
                'label' => (string) ($flag['label'] ?? $key),
                'description' => (string) ($flag['description'] ?? ''),
                'category' => (string) ($flag['category'] ?? 'general'),
                'module' => (string) ($flag['module'] ?? ''),
                'enabled' => $resolved['enabled'],
                'mode' => $resolved['mode'],
                'source' => $resolved['source'],
                'value' => $resolved['value'],
                'value_type' => (string) ($flag['value_type'] ?? 'bool'),
                'is_premium' => (bool) ($flag['is_premium'] ?? false),
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* General settings (limits, prices, thresholds, texts)                 */
    /* ------------------------------------------------------------------ */

    /** @return array<string,array<string,mixed>> */
    public static function allSettings(): array
    {
        if (self::$settingCache !== null) {
            return self::$settingCache;
        }
        self::$settingCache = Cache::remember(self::cacheKey('settings'), 300, static function (): array {
            try {
                $rows = Db::all('SELECT * FROM `settings` ORDER BY `category` ASC, `setting_key` ASC');
            } catch (\Throwable) {
                return [];
            }
            $out = [];
            foreach ($rows as $row) {
                $out[(string) $row['setting_key']] = $row;
            }
            return $out;
        });
        return self::$settingCache;
    }

    public static function setting(string $key, ?int $userId = null, ?int $groupId = null): mixed
    {
        $setting = self::allSettings()[$key] ?? null;
        if ($setting === null) {
            return null;
        }
        $settingId = (int) $setting['id'];

        if ($userId !== null) {
            $userValue = Cache::remember(self::cacheKey('su:' . $settingId . ':' . $userId), 300, static function () use ($settingId, $userId) {
                try {
                    $row = Db::one(
                        'SELECT `value` FROM `setting_user_values` WHERE `setting_id` = ? AND `user_id` = ? LIMIT 1',
                        [$settingId, $userId]
                    );
                    return $row['value'] ?? null;
                } catch (\Throwable) {
                    return null;
                }
            });
            if ($userValue !== null) {
                return self::cast($setting, $userValue);
            }
        }

        if ($groupId !== null) {
            $groupValue = Cache::remember(self::cacheKey('sg:' . $settingId . ':' . $groupId), 300, static function () use ($settingId, $groupId) {
                try {
                    $row = Db::one(
                        'SELECT `value` FROM `setting_group_values` WHERE `setting_id` = ? AND `group_id` = ? LIMIT 1',
                        [$settingId, $groupId]
                    );
                    return $row['value'] ?? null;
                } catch (\Throwable) {
                    return null;
                }
            });
            if ($groupValue !== null) {
                return self::cast($setting, $groupValue);
            }
        }

        $global = $setting['value'] ?? $setting['default_value'] ?? null;
        return self::cast($setting, $global);
    }

    public static function settingInt(string $key, ?int $userId = null, int $default = 0): int
    {
        $value = self::setting($key, $userId);
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function settingBool(string $key, ?int $userId = null, bool $default = false): bool
    {
        $value = self::setting($key, $userId);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function settingString(string $key, ?int $userId = null, string $default = ''): string
    {
        $value = self::setting($key, $userId);
        return is_scalar($value) ? (string) $value : $default;
    }

    /** Cast a raw stored value to the declared type. */
    private static function cast(array $setting, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ((string) ($setting['value_type'] ?? 'string')) {
            'int', 'integer' => (int) $value,
            'float', 'number' => (float) $value,
            'bool', 'boolean' => in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true),
            'json', 'array' => is_array($value) ? $value : json_decode((string) $value, true),
            default => (string) $value,
        };
    }

    /* ------------------------------------------------------------------ */
    /* Writes (admin only - always audited by the caller)                  */
    /* ------------------------------------------------------------------ */

    /**
     * Set the global mode of a feature flag.
     *
     * @param string[] $allowUserIds
     * @param int[]    $allowGroupIds
     */
    public static function setFlagMode(
        string $key,
        string $mode,
        array $allowUserIds = [],
        array $allowGroupIds = [],
        ?int $actorId = null
    ): void {
        if (!in_array($mode, ['off', 'on', 'allowlist'], true)) {
            throw HttpException::badRequest('Unknown feature flag mode: ' . $mode);
        }
        $flag = self::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        $flagId = (int) $flag['id'];

        Db::transaction(static function () use ($flagId, $mode, $allowUserIds, $allowGroupIds, $actorId, $key): void {
            Db::update('feature_flags', [
                'mode' => $mode,
                'updated_at' => Db::now(),
                'updated_by' => $actorId,
            ], '`id` = ?', [$flagId]);

            Db::delete('feature_flag_users', '`flag_id` = ?', [$flagId]);
            Db::delete('feature_flag_groups', '`flag_id` = ?', [$flagId]);

            foreach (array_unique(array_map('intval', $allowUserIds)) as $userId) {
                if ($userId > 0) {
                    Db::upsert('feature_flag_users', ['flag_id' => $flagId, 'user_id' => $userId, 'created_at' => Db::now()], ['flag_id', 'user_id']);
                }
            }
            foreach (array_unique(array_map('intval', $allowGroupIds)) as $groupId) {
                if ($groupId > 0) {
                    Db::upsert('feature_flag_groups', ['flag_id' => $flagId, 'group_id' => $groupId, 'created_at' => Db::now()], ['flag_id', 'group_id']);
                }
            }
        });

        Audit::log('feature_flag.mode_changed', $actorId, 'feature_flag', $key, ['mode' => $mode, 'users' => $allowUserIds, 'groups' => $allowGroupIds]);
        self::bumpVersion();
    }

    /** Grant or revoke one feature for one user. */
    public static function setUserOverride(int $userId, string $key, string $mode, mixed $value = null, ?int $actorId = null): void
    {
        if (!in_array($mode, ['grant', 'revoke', 'value'], true)) {
            throw HttpException::badRequest('Unknown override mode: ' . $mode);
        }
        $flag = self::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        Db::upsert('user_feature_overrides', [
            'user_id' => $userId,
            'flag_id' => (int) $flag['id'],
            'mode' => $mode,
            'value' => $value === null ? null : (is_scalar($value) ? (string) $value : json_encode($value)),
            'updated_at' => Db::now(),
            'updated_by' => $actorId,
        ], ['user_id', 'flag_id']);

        Audit::log('feature_flag.user_override', $actorId, 'user', $userId, ['flag' => $key, 'mode' => $mode, 'value' => $value]);
        self::bumpVersion();
    }

    public static function clearUserOverride(int $userId, string $key, ?int $actorId = null): void
    {
        $flag = self::flag($key);
        if ($flag === null) {
            throw HttpException::notFound('Unknown feature flag: ' . $key);
        }
        Db::delete('user_feature_overrides', '`user_id` = ? AND `flag_id` = ?', [$userId, (int) $flag['id']]);
        Audit::log('feature_flag.override_removed', $actorId, 'user', $userId, ['flag' => $key]);
        self::bumpVersion();
    }

    /**
     * Write a setting value at the requested scope.
     */
    public static function setSetting(
        string $key,
        mixed $value,
        ?int $userId = null,
        ?int $groupId = null,
        ?int $actorId = null,
        string $reason = ''
    ): void {
        $setting = self::allSettings()[$key] ?? null;
        if ($setting === null) {
            throw HttpException::notFound('Unknown setting: ' . $key);
        }
        $settingId = (int) $setting['id'];
        $stored = is_array($value) ? (string) json_encode($value) : (string) $value;

        if ($userId !== null) {
            Db::upsert('setting_user_values', [
                'setting_id' => $settingId,
                'user_id' => $userId,
                'value' => $stored,
                'updated_at' => Db::now(),
                'updated_by' => $actorId,
            ], ['setting_id', 'user_id']);
        } elseif ($groupId !== null) {
            Db::upsert('setting_group_values', [
                'setting_id' => $settingId,
                'group_id' => $groupId,
                'value' => $stored,
                'updated_at' => Db::now(),
                'updated_by' => $actorId,
            ], ['setting_id', 'group_id']);
        } else {
            $old = (string) ($setting['value'] ?? '');
            Db::update('settings', [
                'value' => $stored,
                'version' => (int) ($setting['version'] ?? 1) + 1,
                'updated_at' => Db::now(),
                'updated_by' => $actorId,
            ], '`id` = ?', [$settingId]);

            Db::insert('settings_history', [
                'setting_id' => $settingId,
                'setting_key' => $key,
                'old_value' => $old,
                'new_value' => $stored,
                'reason' => $reason !== '' ? $reason : null,
                'changed_by' => $actorId,
                'changed_at' => Db::now(),
            ]);
        }

        Audit::log('setting.changed', $actorId, 'setting', $key, [
            'value' => $stored,
            'user_id' => $userId,
            'group_id' => $groupId,
            'reason' => $reason,
        ]);
        self::bumpVersion();
    }

    /** Restore a setting to the value it had at a given history entry. */
    public static function rollbackSetting(string $key, int $historyId, ?int $actorId = null): void
    {
        $setting = self::allSettings()[$key] ?? null;
        if ($setting === null) {
            throw HttpException::notFound('Unknown setting: ' . $key);
        }
        $entry = Db::one('SELECT * FROM `settings_history` WHERE `id` = ? AND `setting_key` = ? LIMIT 1', [$historyId, $key]);
        if ($entry === null) {
            throw HttpException::notFound('No such settings history entry.');
        }
        self::setSetting($key, $entry['old_value'], null, null, $actorId, 'rollback to history #' . $historyId);
    }

    /** @return array<int,array<string,mixed>> */
    public static function history(string $key, int $limit = 50): array
    {
        return Db::all(
            'SELECT * FROM `settings_history` WHERE `setting_key` = ? ORDER BY `id` DESC LIMIT ?',
            [$key, $limit]
        );
    }
}
