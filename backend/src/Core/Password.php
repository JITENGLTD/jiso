<?php
declare(strict_types=1);

namespace App\Core;

/** Password hashing helpers. Argon2id is preferred, bcrypt is the fallback. */
final class Password
{
    private static ?string $algo = null;

    private static function algo(): string
    {
        if (self::$algo !== null) {
            return self::$algo;
        }
        if (defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)) {
            self::$algo = PASSWORD_ARGON2ID;
        } else {
            self::$algo = PASSWORD_BCRYPT;
        }
        return self::$algo;
    }

    public static function hash(string $plain): string
    {
        return password_hash($plain, self::algo());
    }

    public static function verify(string $plain, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }
        return password_verify($plain, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }

    /** Password strength check used at registration. */
    public static function strength(string $plain): array
    {
        $score = 0;
        if (mb_strlen($plain) >= 8) {
            $score++;
        }
        if (mb_strlen($plain) >= 12) {
            $score++;
        }
        if (preg_match('/[a-z]/', $plain) === 1 && preg_match('/[A-Z]/', $plain) === 1) {
            $score++;
        }
        if (preg_match('/\d/', $plain) === 1) {
            $score++;
        }
        if (preg_match('/[^A-Za-z0-9]/', $plain) === 1) {
            $score++;
        }
        return ['score' => $score, 'acceptable' => mb_strlen($plain) >= 8];
    }
}
