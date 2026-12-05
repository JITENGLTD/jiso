<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Authentication.
 *
 * Access tokens  - short lived JWT (HS256) carrying the user id, the session
 *                  id and a token version, so every session can be revoked.
 * Refresh tokens - opaque random strings stored hashed in `sessions`; they are
 *                  rotated on every refresh and can be revoked by a device.
 *
 * The mobile app uses exactly the same bearer tokens as the web client.
 */
final class Auth
{
    /** @var array<string,mixed>|null */
    private static ?array $user = null;
    private static ?int $sessionId = null;
    private static bool $booted = false;

    public static function boot(Request $request): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        $token = $request->bearerToken();
        if ($token === null) {
            // The web UI may fall back to the httpOnly cookie holding the token.
            $cookieToken = $request->cookie(Config::str('AUTH_COOKIE', 'access_token'));
            if (is_string($cookieToken) && $cookieToken !== '') {
                $token = $cookieToken;
            }
        }
        if ($token === null || $token === '') {
            return;
        }
        self::authenticate($token);
    }

    public static function authenticate(string $token): bool
    {
        try {
            $claims = Jwt::decode($token, Config::str('APP_KEY', 'change-me'));
        } catch (HttpException) {
            return false;
        }
        if (($claims['typ'] ?? '') !== 'access') {
            return false;
        }
        $userId = (int) ($claims['sub'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$userId]);
        if ($user === null) {
            return false;
        }
        if ((int) ($user['token_version'] ?? 1) !== (int) ($claims['tv'] ?? 1)) {
            return false; // all sessions were revoked
        }
        if ((string) ($user['status'] ?? 'active') !== 'active') {
            return false;
        }
        $sessionId = (int) ($claims['sid'] ?? 0);
        if ($sessionId > 0) {
            $session = Db::one('SELECT `id`, `expires_at`, `revoked_at` FROM `sessions` WHERE `id` = ? LIMIT 1', [$sessionId]);
            if ($session === null || $session['revoked_at'] !== null) {
                return false;
            }
            if (strtotime((string) $session['expires_at']) < time()) {
                return false;
            }
            self::$sessionId = $sessionId;
        }
        self::$user = self::hydrate($user);
        return true;
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        return self::$user;
    }

    /** @throws HttpException */
    public static function requireUser(): array
    {
        if (self::$user === null) {
            throw HttpException::unauthorized();
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return self::$user === null ? null : (int) self::$user['id'];
    }

    public static function role(): string
    {
        return (string) (self::$user['role'] ?? 'user');
    }

    public static function isAdmin(): bool
    {
        return in_array(self::role(), ['super_admin', 'moderator'], true);
    }

    public static function isSuperAdmin(): bool
    {
        return self::role() === 'super_admin';
    }

    public static function sessionId(): ?int
    {
        return self::$sessionId;
    }

    public static function setUser(array $user): void
    {
        self::$user = $user;
    }

    /**
     * Verify credentials and return the user row.
     *
     * @throws HttpException on invalid credentials, lockout or a blocked account
     */
    public static function attempt(string $identifier, string $password, string $ip = ''): array
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $password === '') {
            throw HttpException::unauthorized('Enter your email/phone and password.');
        }

        $user = Db::one(
            'SELECT * FROM `users` WHERE (`email` = ? OR `phone` = ? OR `username` = ?) AND `deleted_at` IS NULL LIMIT 1',
            [strtolower($identifier), $identifier, $identifier]
        );
        if ($user === null) {
            // Constant-ish work even for unknown accounts (timing defence).
            Password::verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            throw HttpException::unauthorized('Those credentials do not match our records.');
        }

        $status = (string) ($user['status'] ?? 'active');
        if ($status === 'banned') {
            throw new HttpException(403, 'ACCOUNT_BANNED', 'This account has been permanently banned.');
        }
        if ($status === 'suspended') {
            throw new HttpException(403, 'ACCOUNT_SUSPENDED', 'This account is suspended. Contact support if you think this is a mistake.');
        }

        $lockedUntil = $user['locked_until'] ?? null;
        if ($lockedUntil !== null && strtotime((string) $lockedUntil) > time()) {
            $minutes = (int) ceil((strtotime((string) $lockedUntil) - time()) / 60);
            throw new HttpException(423, 'ACCOUNT_LOCKED', "Too many failed attempts. Try again in {$minutes} minute(s).");
        }

        if (!Password::verify((string) $password, (string) $user['password_hash'])) {
            self::registerFailure($user);
            throw HttpException::unauthorized('Those credentials do not match our records.');
        }

        if (Password::needsRehash((string) $user['password_hash'])) {
            Db::update('users', ['password_hash' => Password::hash($password), 'updated_at' => Db::now()], '`id` = ?', [(int) $user['id']]);
        }

        Db::update('users', [
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_seen_at' => Db::now(),
            'updated_at' => Db::now(),
        ], '`id` = ?', [(int) $user['id']]);

        return self::hydrate($user);
    }

    private static function registerFailure(array $user): void
    {
        $attempts = (int) ($user['failed_attempts'] ?? 0) + 1;
        $data = ['failed_attempts' => $attempts, 'updated_at' => Db::now()];
        $maxAttempts = Settings::settingInt('security.max_login_attempts', null, 5);
        if ($maxAttempts > 0 && $attempts >= $maxAttempts) {
            $data['locked_until'] = gmdate('Y-m-d H:i:s', time() + 15 * 60);
            $data['failed_attempts'] = 0;
            Audit::log('account.locked', (int) $user['id'], 'user', (int) $user['id'], ['attempts' => $attempts]);
        }
        Db::update('users', $data, '`id` = ?', [(int) $user['id']]);
    }

    /**
     * Create a session and issue an access + refresh token pair.
     *
     * @return array{access_token:string,refresh_token:string,expires_in:int,token_type:string}
     */
    public static function issueTokens(array $user, string $deviceId = 'web', string $deviceName = '', string $ip = '', string $userAgent = ''): array
    {
        $ttl = Settings::settingInt('security.access_token_ttl', (int) $user['id'], 7200);
        $refreshDays = Settings::settingInt('security.refresh_token_ttl_days', (int) $user['id'], 30);

        $refreshToken = 'rt_' . Str::hex(40);
        $sessionId = Db::insert('sessions', [
            'user_id' => (int) $user['id'],
            'refresh_token_hash' => hash('sha256', $refreshToken),
            'device_id' => substr($deviceId, 0, 64),
            'device_name' => substr($deviceName, 0, 120),
            'ip' => $ip !== '' ? $ip : null,
            'user_agent' => substr($userAgent, 0, 255),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $refreshDays * 86400),
            'created_at' => Db::now(),
            'last_used_at' => Db::now(),
        ]);

        $accessToken = Jwt::encode([
            'sub' => (int) $user['id'],
            'sid' => $sessionId,
            'tv' => (int) ($user['token_version'] ?? 1),
            'role' => (string) ($user['role'] ?? 'user'),
            'typ' => 'access',
        ], Config::str('APP_KEY', 'change-me'), $ttl);

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
        ];
    }

    /**
     * Rotate a refresh token: the old one is revoked and a new pair is issued.
     */
    public static function refresh(string $refreshToken, string $deviceId = 'web', string $ip = '', string $userAgent = ''): array
    {
        if ($refreshToken === '') {
            throw HttpException::unauthorized('Missing refresh token.');
        }
        $session = Db::one(
            'SELECT * FROM `sessions` WHERE `refresh_token_hash` = ? LIMIT 1',
            [hash('sha256', $refreshToken)]
        );
        if ($session === null || $session['revoked_at'] !== null) {
            throw HttpException::unauthorized('Your session is no longer valid. Please sign in again.');
        }
        if (strtotime((string) $session['expires_at']) < time()) {
            throw HttpException::unauthorized('Your session has expired. Please sign in again.');
        }
        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [(int) $session['user_id']]);
        if ($user === null || (string) ($user['status'] ?? '') !== 'active') {
            throw HttpException::unauthorized('Your account is not active.');
        }

        Db::update('sessions', [
            'revoked_at' => Db::now(),
            'revoked_reason' => 'rotated',
        ], '`id` = ?', [(int) $session['id']]);

        return self::issueTokens($user, $deviceId, (string) ($session['device_name'] ?? ''), $ip, $userAgent);
    }

    public static function revokeSession(int $sessionId, string $reason = 'logout'): void
    {
        Db::update('sessions', ['revoked_at' => Db::now(), 'revoked_reason' => substr($reason, 0, 64)], '`id` = ?', [$sessionId]);
    }

    public static function revokeAllSessions(int $userId, string $reason = 'logout_all'): void
    {
        Db::update('sessions', ['revoked_at' => Db::now(), 'revoked_reason' => substr($reason, 0, 64)], '`user_id` = ? AND `revoked_at` IS NULL', [$userId]);
    }

    /** Bump the token version - invalidates every outstanding access token. */
    public static function revokeAllTokens(int $userId, string $reason = 'password_changed'): void
    {
        Db::update('users', [
            'token_version' => (int) (Db::val('SELECT `token_version` FROM `users` WHERE `id` = ?', [$userId], 1) ?? 1) + 1,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$userId]);
        self::revokeAllSessions($userId, $reason);
    }

    /**
     * Shape a user row for the API: no password hash, no internal flags.
     *
     * @return array<string,mixed>
     */
    public static function hydrate(array $row): array
    {
        $id = (int) $row['id'];
        $profile = null;
        try {
            $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$id]);
        } catch (\Throwable) {
            $profile = null;
        }
        return [
            'id' => $id,
            'username' => (string) ($row['username'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'role' => (string) ($row['role'] ?? 'user'),
            'status' => (string) ($row['status'] ?? 'active'),
            'email_verified' => ($row['email_verified_at'] ?? null) !== null,
            'phone_verified' => ($row['phone_verified_at'] ?? null) !== null,
            // The verified badge: only a verified member may, for example,
            // put a price on a post. The server checks it again on every
            // call; this is the mirror, not the gate.
            'verified' => (int) ($row['verified'] ?? 0) === 1,
            'badge_colour' => $row['badge_colour'] ?? null,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'profile' => $profile === null ? null : [
                'name' => (string) ($profile['display_name'] ?? ''),
                'about' => (string) ($profile['about'] ?? ''),
                'avatar_url' => $profile['avatar_path'] ?? null,
                'last_seen_visibility' => (string) ($profile['last_seen_visibility'] ?? 'contacts'),
                'profile_photo_visibility' => (string) ($profile['profile_photo_visibility'] ?? 'contacts'),
                'status_visibility' => (string) ($profile['status_visibility'] ?? 'contacts'),
                'group_add_permission' => (string) ($profile['group_add_permission'] ?? 'contacts'),
            ],
        ];
    }
}
