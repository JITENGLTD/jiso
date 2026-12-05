<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Configuration loader.
 *
 * Values come from (in order of increasing precedence):
 *   1. config/config.php  - shipped defaults
 *   2. .env in the APP ROOT (outside the public web root) - deployment secrets
 *   3. real $_ENV / getenv() values
 *
 * The .env file must never live inside public/ on a shared host.
 */
final class Config
{
    private static array $values = [];
    private static bool $loaded = false;

    public static function load(string $appRoot): void
    {
        if (self::$loaded) {
            return;
        }

        $defaults = require $appRoot . '/config/config.php';
        self::$values = is_array($defaults) ? $defaults : [];

        $envFile = self::findEnvFile($appRoot);
        if ($envFile !== null) {
            foreach (self::parseEnvFile($envFile) as $key => $value) {
                self::$values[$key] = $value;
            }
        }

        // Real environment variables win over the .env file.
        foreach (array_keys(self::$values) as $key) {
            $env = getenv($key);
            if ($env !== false && $env !== '') {
                self::$values[$key] = $env;
            }
        }

        self::$loaded = true;
    }

    /** Locate the .env file: APP_ROOT/.env, or one level above for classic layouts. */
    private static function findEnvFile(string $appRoot): ?string
    {
        $candidates = [$appRoot . '/.env', dirname($appRoot) . '/.env'];
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }

    /** @return array<string,string> */
    private static function parseEnvFile(string $path): array
    {
        $out = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return $out;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            // Strip matching quotes.
            if (strlen($value) >= 2) {
                $first = $value[0];
                if (($first === '"' || $first === "'") && str_ends_with($value, $first)) {
                    $value = substr($value, 1, -1);
                }
            }
            $out[$key] = $value;
        }
        return $out;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$values[$key] ?? $default;
    }

    /** Runtime override (used by the bootstrap to publish resolved paths). */
    public static function set(string $key, mixed $value): void
    {
        self::$values[$key] = $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::$values[$key] ?? $default;
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::$values[$key] ?? $default;
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function str(string $key, mixed $default = ''): string
    {
        $value = self::$values[$key] ?? $default;
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        return is_scalar($value) ? (string) $value : (is_string($default) ? $default : '');
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        return self::$values;
    }
}
