<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Server-side feature gate.
 *
 * Called from the router for every guarded route so a disabled feature is
 * rejected at the API layer - the UI merely mirrors this state.
 */
final class FeatureGate
{
    /** @throws HttpException */
    public static function assert(string $key, ?int $userId = null): void
    {
        $resolved = Settings::resolveFlag($key, $userId);
        if (!$resolved['enabled']) {
            $flag = Settings::flag($key);
            $label = (string) ($flag['label'] ?? $key);
            throw HttpException::featureDisabled(
                $key,
                sprintf('"%s" is not available on your account right now.', $label)
            );
        }
    }

    /**
     * @param string[] $keys
     * @throws HttpException
     */
    public static function assertAll(array $keys, ?int $userId = null): void
    {
        foreach ($keys as $key) {
            self::assert($key, $userId);
        }
    }

    /** @param string[] $keys */
    public static function allAllowed(array $keys, ?int $userId = null): bool
    {
        foreach ($keys as $key) {
            if (!Settings::enabled($key, $userId)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve a limit from the settings registry, falling back to the feature
     * flag default when the setting is missing.
     */
    public static function limit(string $settingKey, ?int $userId = null, int $default = 0): int
    {
        $value = Settings::setting($settingKey, $userId);
        if ($value === null) {
            return $default;
        }
        return is_numeric($value) ? (int) $value : $default;
    }
}
