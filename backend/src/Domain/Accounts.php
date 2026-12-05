<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Mailer;
use App\Core\Password;
use App\Core\Settings;
use App\Core\Str;

/**
 * Account lifecycle helpers: creation, verification codes, password resets.
 */
final class Accounts
{
    /* ------------------------------------------------------------------ */
    /* Registration                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Create a user plus its profile, wallet and referral record.
     *
     * @param array<string,mixed> $data
     */
    public static function create(array $data, ?int $referrerId = null): array
    {
        $now = Db::now();
        $email = isset($data['email']) && $data['email'] !== '' ? strtolower(trim((string) $data['email'])) : null;
        $phone = isset($data['phone']) && $data['phone'] !== '' ? trim((string) $data['phone']) : null;
        $username = isset($data['username']) && $data['username'] !== ''
            ? strtolower(trim((string) $data['username']))
            : self::deriveUsername($email, $phone);

        if ($email === null && $phone === null) {
            throw HttpException::validation(['email' => 'Provide an email address or a phone number.']);
        }
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw HttpException::validation(['email' => 'Enter a valid email address.']);
        }
        if ($username === null) {
            throw HttpException::validation(['username' => 'Choose a username.']);
        }

        if (Db::exists('users', '`email` = ?', [$email]) && $email !== null) {
            throw HttpException::conflict('An account with that email already exists.', ['field' => 'email']);
        }
        if ($phone !== null && Db::exists('users', '`phone` = ?', [$phone])) {
            throw HttpException::conflict('An account with that phone number already exists.', ['field' => 'phone']);
        }
        if (Db::exists('users', '`username` = ?', [$username])) {
            throw HttpException::conflict('That username is taken.', ['field' => 'username']);
        }

        $password = (string) ($data['password'] ?? '');
        $strength = Password::strength($password);
        $minLength = Settings::settingInt('security.password_min_length', null, 8);
        if (mb_strlen($password) < $minLength) {
            throw HttpException::validation(['password' => 'Use at least ' . $minLength . ' characters.']);
        }
        if (!$strength['acceptable']) {
            throw HttpException::validation(['password' => 'That password is too easy to guess.']);
        }

        $userId = Db::insert('users', [
            'email'         => $email,
            'phone'         => $phone,
            'username'      => $username,
            'password_hash' => Password::hash($password),
            'role'          => 'user',
            'status'        => 'active',
            'token_version' => 1,
            'referrer_id'   => $referrerId,
            'referral_code' => strtoupper(Str::hex(4)),
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        Db::insert('profiles', [
            'user_id'      => $userId,
            'display_name' => (string) ($data['name'] ?? $username),
            'about'        => (string) ($data['about'] ?? ''),
            'locale'       => (string) ($data['locale'] ?? 'en'),
            'data_saver'   => Settings::settingBool('app.data_saver_default', $userId, false) ? 1 : 0,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        // Every user gets a wallet so the ledger can reference it later.
        Db::insert('wallets', [
            'user_id'    => $userId,
            'currency'   => 'COIN',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($referrerId !== null) {
            Db::upsert('referrals', [
                'referrer_id' => $referrerId,
                'referee_id'  => $userId,
                'code'        => (string) ($data['referral_code'] ?? ''),
                'status'      => 'active',
                'created_at'  => $now,
            ], ['referee_id']);
        }

        // Welcome gift, if the administrator configured one.
        $welcomeCoins = Settings::settingInt('wallet.welcome_bonus_units', $userId, 0);
        if ($welcomeCoins > 0) {
            try {
                \App\Domain\Wallet\Ledger::credit(
                    $userId,
                    $welcomeCoins,
                    'welcome_bonus',
                    $userId,
                    'Welcome bonus'
                );
            } catch (\Throwable $e) {
                // A missing wallet must never block registration.
            }
        }

        return Db::one('SELECT * FROM `users` WHERE `id` = ? LIMIT 1', [$userId]) ?? [];
    }

    /** Build a unique username from the email local part or the phone number. */
    private static function deriveUsername(?string $email, ?string $phone): ?string
    {
        $base = $email !== null
            ? (string) strtok($email, '@')
            : ($phone !== null ? 'user' . preg_replace('/\D+/', '', $phone) : 'user');
        $base = Str::slug($base, 24);
        if ($base === '') {
            $base = 'user';
        }
        $candidate = $base;
        $suffix = 1;
        while (Db::exists('users', '`username` = ?', [$candidate])) {
            $suffix++;
            $candidate = $base . $suffix;
            if ($suffix > 1000) {
                $candidate = $base . Str::hex(3);
                break;
            }
        }
        return $candidate;
    }

    /* ------------------------------------------------------------------ */
    /* Verification codes                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Issue a one-time code (email verification, phone sign-in).
     *
     * @return string the plain code - it is never stored
     */
    public static function issueCode(string $destination, string $purpose, ?int $userId = null, string $channel = 'email'): string
    {
        $code = (string) random_int(100000, 999999);
        Db::insert('verification_codes', [
            'user_id'     => $userId,
            'destination' => $destination,
            'channel'     => $channel,
            'purpose'     => $purpose,
            'code_hash'   => hash('sha256', $code),
            'expires_at'  => gmdate('Y-m-d H:i:s', time() + 15 * 60),
            'created_at'  => Db::now(),
        ]);

        $body = Mailer::template(
            'Your verification code',
            '<p>Your verification code is:</p>'
            . '<p style="font-size:28px;font-weight:700;letter-spacing:4px">' . htmlspecialchars($code, ENT_QUOTES) . '</p>'
            . '<p style="color:#57606a">It expires in 15 minutes. If you did not request this, you can ignore this email.</p>'
        );
        Mailer::send($destination, 'Your verification code', $body, "Your verification code is {$code}. It expires in 15 minutes.");

        return $code;
    }

    /** Check a one-time code. Throws when the code is wrong or expired. */
    public static function consumeCode(string $destination, string $purpose, string $code): ?int
    {
        $row = Db::one(
            'SELECT * FROM `verification_codes` WHERE `destination` = ? AND `purpose` = ? AND `used_at` IS NULL ORDER BY `id` DESC LIMIT 1',
            [$destination, $purpose]
        );
        if ($row === null) {
            throw HttpException::validation(['code' => 'That code is not valid.']);
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            throw HttpException::validation(['code' => 'That code has expired. Request a new one.']);
        }
        if ((int) $row['attempts'] >= 5) {
            throw HttpException::tooManyRequests('Too many attempts. Request a new code.');
        }
        Db::update('verification_codes', ['attempts' => (int) $row['attempts'] + 1], '`id` = ?', [(int) $row['id']]);

        if (!hash_equals((string) $row['code_hash'], hash('sha256', trim($code)))) {
            throw HttpException::validation(['code' => 'That code is not valid.']);
        }

        Db::update('verification_codes', ['used_at' => Db::now()], '`id` = ?', [(int) $row['id']]);
        return $row['user_id'] === null ? null : (int) $row['user_id'];
    }

    /* ------------------------------------------------------------------ */
    /* Password reset                                                      */
    /* ------------------------------------------------------------------ */

    /** Create a password reset token and email it. Always returns void to the caller. */
    public static function startPasswordReset(string $identifier, string $ip = ''): void
    {
        $user = Db::one(
            'SELECT * FROM `users` WHERE (`email` = ? OR `phone` = ?) AND `deleted_at` IS NULL LIMIT 1',
            [strtolower($identifier), $identifier]
        );
        if ($user === null || ($user['email'] ?? null) === null) {
            // Do not reveal whether the account exists.
            return;
        }
        $token = Str::hex(32);
        Db::insert('password_resets', [
            'user_id'    => (int) $user['id'],
            'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 60 * 60),
            'ip'         => $ip !== '' ? $ip : null,
            'created_at' => Db::now(),
        ]);

        $link = rtrim(Config::str('APP_URL', ''), '/') . '/reset-password?token=' . $token;
        $body = Mailer::template(
            'Reset your password',
            '<p>We received a request to reset your password.</p>'
            . '<p><a href="' . htmlspecialchars($link, ENT_QUOTES) . '" style="display:inline-block;background:#1f6feb;color:#fff;padding:12px 18px;border-radius:10px;text-decoration:none">Choose a new password</a></p>'
            . '<p style="color:#57606a">The link expires in one hour. If you did not ask for this, you can ignore this email - your password stays unchanged.</p>'
        );
        Mailer::send((string) $user['email'], 'Reset your password', $body, "Open this link to reset your password: {$link}");
    }

    /** Consume a reset token and set a new password. */
    public static function completePasswordReset(string $token, string $newPassword): int
    {
        $row = Db::one(
            'SELECT * FROM `password_resets` WHERE `token_hash` = ? AND `used_at` IS NULL ORDER BY `id` DESC LIMIT 1',
            [hash('sha256', $token)]
        );
        if ($row === null) {
            throw HttpException::badRequest('That reset link is not valid. Request a new one.');
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            throw HttpException::badRequest('That reset link has expired. Request a new one.');
        }
        $minLength = Settings::settingInt('security.password_min_length', null, 8);
        if (mb_strlen($newPassword) < $minLength) {
            throw HttpException::validation(['password' => 'Use at least ' . $minLength . ' characters.']);
        }

        $userId = (int) $row['user_id'];
        Db::update('password_resets', ['used_at' => Db::now()], '`id` = ?', [(int) $row['id']]);
        Db::update('users', [
            'password_hash' => Password::hash($newPassword),
            'failed_attempts' => 0,
            'locked_until' => null,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$userId]);

        // Every existing session is invalidated after a password change.
        \App\Core\Auth::revokeAllTokens($userId, 'password_reset');

        return $userId;
    }
}
