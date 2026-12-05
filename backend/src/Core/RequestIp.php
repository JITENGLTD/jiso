<?php
declare(strict_types=1);

namespace App\Core;

/** Tiny helper so Audit/Logger can record the client IP outside a request cycle. */
final class RequestIp
{
    private static ?string $ip = null;

    public static function set(?string $ip): void
    {
        self::$ip = $ip;
    }

    public static function current(): ?string
    {
        if (self::$ip !== null) {
            return self::$ip;
        }
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($remote) ? $remote : null;
    }
}
