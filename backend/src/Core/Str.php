<?php
declare(strict_types=1);

namespace App\Core;

/** Small string/byte helpers used across the app. */
final class Str
{
    /** Cryptographically strong random token, URL safe. */
    public static function random(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** Hex random string. */
    public static function hex(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** RFC 4122 v4 UUID. */
    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    /** Timing-safe string comparison. */
    public static function secureEquals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }

    public static function slug(string $text, int $max = 60): string
    {
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9]+/u', '-', $text) ?? '';
        $text = trim($text, '-');
        return substr($text, 0, $max);
    }

    /** Truncate on a word boundary. */
    public static function excerpt(string $text, int $limit = 140): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit);
        $pos = mb_strrpos($cut, ' ');
        return ($pos !== false ? mb_substr($cut, 0, $pos) : $cut) . '…';
    }

    /** Normalise text for similarity comparison (case, diacritics, punctuation, spaces). */
    public static function normaliseForSimilarity(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        // Strip diacritics where possible (mbstring intl may be absent).
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($converted !== false && $converted !== '') {
            $text = $converted;
        }
        $text = preg_replace('/[^a-z0-9 ]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }
}
