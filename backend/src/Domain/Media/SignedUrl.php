<?php
declare(strict_types=1);

namespace App\Domain\Media;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Str;

/**
 * Signed delivery tokens.
 *
 * A media file is never addressable by its path. To let a client (an <img>
 * tag, a native player, a share link) fetch the bytes without an
 * Authorization header, the API hands out a short lived token that is signed
 * with the APP_KEY:
 *
 *     base64url(payload) . '.' . base64url(hmac_sha256(payload, APP_KEY))
 *
 * The payload carries the media id, the viewer id and the expiry. Because the
 * token is signed it cannot be forged, and because it carries the viewer the
 * entitlement check still runs when the token is used.
 */
final class SignedUrl
{
    /** Default lifetime of a delivery token in seconds. */
    public const DEFAULT_TTL = 300;

    /** Longest lifetime a caller may ask for. */
    public const MAX_TTL = 3600;

    /**
     * Create a signed token.
     */
    public static function sign(int $mediaId, int $viewerId, int $ttl = self::DEFAULT_TTL): string
    {
        $ttl = max(1, min(self::MAX_TTL, $ttl));
        $payload = json_encode([
            'mid' => $mediaId,
            'uid' => $viewerId,
            'exp' => time() + $ttl,
        ], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw HttpException::internal('The delivery token could not be created.');
        }
        $encoded = Str::base64UrlEncode($payload);
        return $encoded . '.' . Str::base64UrlEncode(self::mac($encoded));
    }

    /**
     * Verify a token and return its payload.
     *
     * @return array{mid:int,uid:int,exp:int}
     * @throws HttpException 403 when the token is invalid or expired
     */
    public static function verify(string $token): array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            throw HttpException::forbidden('This delivery link is not valid.');
        }
        [$encoded, $signature] = explode('.', $token, 2);
        $expected = Str::base64UrlEncode(self::mac($encoded));
        if (!Str::secureEquals($expected, $signature)) {
            throw HttpException::forbidden('This delivery link is not valid.');
        }
        $raw = Str::base64UrlDecode($encoded);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw HttpException::forbidden('This delivery link is not valid.');
        }
        $expiry = (int) ($payload['exp'] ?? 0);
        if ($expiry <= 0 || $expiry < time()) {
            throw HttpException::forbidden('This delivery link has expired.');
        }
        return [
            'mid' => (int) ($payload['mid'] ?? 0),
            'uid' => (int) ($payload['uid'] ?? 0),
            'exp' => $expiry,
        ];
    }

    /**
     * The signed URL a client can use instead of the Authorization header.
     */
    public static function url(int $mediaId, int $viewerId, int $ttl = self::DEFAULT_TTL): string
    {
        $base = rtrim((string) Config::get('APP_URL', ''), '/');
        $path = '/api/v1/media/' . $mediaId . '/file';
        $query = 'token=' . rawurlencode(self::sign($mediaId, $viewerId, $ttl));
        return $base !== '' ? $base . $path . '?' . $query : $path . '?' . $query;
    }

    /**
     * HMAC of the encoded payload, keyed with the application key.
     */
    private static function mac(string $encoded): string
    {
        $key = Config::str('APP_KEY', '');
        if ($key === '') {
            throw HttpException::internal('The application key is not configured.');
        }
        return hash_hmac('sha256', $encoded, $key, true);
    }
}
