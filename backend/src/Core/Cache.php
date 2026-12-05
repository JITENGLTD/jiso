<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Tiny cache abstraction.
 *
 * APCu is used when available (fast, per-process), otherwise files are used.
 * Shared hosting frequently has APCu disabled, so the file fallback must work.
 */
final class Cache
{
    private static ?string $dir = null;
    private static bool $apcu = false;
    private static string $prefix = 'app';

    public static function configure(string $dir, string $prefix = 'app'): void
    {
        self::$dir = rtrim($dir, '/');
        self::$prefix = $prefix;
        self::$apcu = function_exists('apcu_enabled') && apcu_enabled();
        if (!is_dir(self::$dir)) {
            @mkdir(self::$dir, 0775, true);
        }
    }

    public static function available(): bool
    {
        return self::$apcu;
    }

    private static function key(string $key): string
    {
        return self::$prefix . ':' . $key;
    }

    private static function filePath(string $key): string
    {
        return self::$dir . '/' . hash('sha256', self::key($key)) . '.cache';
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$apcu) {
            $hit = apcu_fetch(self::key($key), $ok);
            return $ok ? $hit : $default;
        }
        $path = self::filePath($key);
        if (!is_file($path)) {
            return $default;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return $default;
        }
        $payload = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($payload) || !array_key_exists('expires', $payload)) {
            return $default;
        }
        if ($payload['expires'] !== 0 && $payload['expires'] < time()) {
            @unlink($path);
            return $default;
        }
        return $payload['value'];
    }

    public static function set(string $key, mixed $value, int $ttl = 300): bool
    {
        if (self::$apcu) {
            return apcu_store(self::key($key), $value, $ttl > 0 ? $ttl : 0);
        }
        $path = self::filePath($key);
        $payload = serialize(['expires' => $ttl > 0 ? time() + $ttl : 0, 'value' => $value]);
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return false;
        }
        return @rename($tmp, $path);
    }

    public static function forget(string $key): bool
    {
        if (self::$apcu) {
            apcu_delete(self::key($key));
            return true;
        }
        $path = self::filePath($key);
        return is_file($path) ? @unlink($path) : true;
    }

    /** Remove every cache entry whose key starts with the given prefix. */
    public static function forgetPrefix(string $prefix): void
    {
        if (self::$apcu) {
            if (function_exists('apcu_cache_info')) {
                $info = apcu_cache_info();
                foreach (($info['cache_list'] ?? []) as $item) {
                    if (!isset($item['info'])) {
                        continue;
                    }
                    if (str_starts_with((string) $item['info'], self::$prefix . ':' . $prefix)) {
                        apcu_delete((string) $item['info']);
                    }
                }
            }
            return;
        }
        if (self::$dir === null || !is_dir(self::$dir)) {
            return;
        }
        foreach ((array) glob(self::$dir . '/*.cache') as $file) {
            @unlink((string) $file);
        }
    }

    public static function remember(string $key, int $ttl, callable $producer): mixed
    {
        $sentinel = "\0__miss__\0";
        $cached = self::get($key, $sentinel);
        if ($cached !== $sentinel) {
            return $cached;
        }
        $value = $producer();
        self::set($key, $value, $ttl);
        return $value;
    }
}
