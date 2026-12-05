<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal HS256 JSON Web Token implementation (RFC 7519 subset).
 *
 * Access tokens are short lived (default 2h) so a leaked token expires quickly;
 * long lived access is provided by rotating opaque refresh tokens.
 */
final class Jwt
{
    public const ALG = 'HS256';

    public static function encode(array $claims, string $secret, int $ttlSeconds = 7200): string
    {
        $issuedAt = time();
        $payload = array_merge($claims, [
            'iat' => $issuedAt,
            'nbf' => $issuedAt,
            'exp' => $issuedAt + $ttlSeconds,
            'jti' => Str::uuid(),
        ]);
        ksort($payload);

        $header = ['alg' => self::ALG, 'typ' => 'JWT'];
        $segments = [
            Str::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES)),
            Str::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = Str::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    /**
     * @throws HttpException when the token is malformed, expired or tampered with
     */
    public static function decode(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw HttpException::unauthorized('Malformed authentication token.');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $signingInput = $encodedHeader . '.' . $encodedPayload;
        $expected = hash_hmac('sha256', $signingInput, $secret, true);
        $actual = Str::base64UrlDecode($encodedSignature);
        if ($actual === '' || !hash_equals($expected, $actual)) {
            throw HttpException::unauthorized('Invalid authentication token signature.');
        }

        $payload = json_decode(Str::base64UrlDecode($encodedPayload), true);
        if (!is_array($payload)) {
            throw HttpException::unauthorized('Invalid authentication token payload.');
        }
        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp !== 0 && $exp < time()) {
            throw new HttpException(401, 'TOKEN_EXPIRED', 'Your session has expired.');
        }
        $nbf = (int) ($payload['nbf'] ?? 0);
        if ($nbf !== 0 && $nbf > time() + 60) {
            throw HttpException::unauthorized('Invalid authentication token.');
        }
        return $payload;
    }
}
