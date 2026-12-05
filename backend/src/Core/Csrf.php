<?php
declare(strict_types=1);

namespace App\Core;

/**
 * CSRF protection for the cookie-authenticated web UI.
 *
 * The API is authenticated with bearer tokens, which are immune to CSRF by
 * construction; web form posts therefore carry a double-submit token.
 */
final class Csrf
{
    public const COOKIE = 'csrf_token';
    public const HEADER = 'x-csrf-token';

    public static function token(): string
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || strlen($token) < 16) {
            $token = Str::random(32);
            self::issue($token);
        }
        return $token;
    }

    public static function issue(string $token): void
    {
        $expires = time() + 60 * 60 * 24 * 30;
        setcookie(self::COOKIE, $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => Config::bool('SESSION_SECURE_COOKIE', true),
            'httponly' => false, // the client must be able to read it to echo it back
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $token;
    }

    public static function validate(Request $request): bool
    {
        $cookie = $_COOKIE[self::COOKIE] ?? '';
        $header = $request->header(self::HEADER) ?? '';
        if (!is_string($cookie) || $cookie === '' || !is_string($header) || $header === '') {
            return false;
        }
        return hash_equals($cookie, $header);
    }

    /** @throws HttpException */
    public static function check(Request $request): void
    {
        if (!self::validate($request)) {
            throw new HttpException(419, 'CSRF_FAILED', 'Your session token expired. Please refresh the page and try again.');
        }
    }
}
