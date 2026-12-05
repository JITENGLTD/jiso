<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Accounts;
use App\Domain\Terms;

/**
 * Authentication endpoints.
 *
 * The web client and the future mobile app use exactly the same endpoints:
 * a JSON body in, a bearer token out. Nothing here depends on cookies.
 */
final class AuthController extends Controller
{
    /**
     * POST /api/v1/auth/register
     */
    public function register(Request $request): array
    {
        $this->requireFeature('auth.registration');

        $data = $this->validate($request, [
            'email'    => 'nullable|email|max:190',
            'phone'    => 'nullable|phone|max:32',
            'username' => 'nullable|string|min:3|max:40|regex:/^[a-zA-Z0-9_.]+$/',
            'name'     => 'nullable|string|max:80',
            'password' => 'required|string|min:6|max:200',
            'referral_code' => 'nullable|string|max:24',
            'locale'   => 'nullable|string|max:12',
        ]);

        if (($data['email'] ?? '') === '' && ($data['phone'] ?? '') === '') {
            throw HttpException::validation(['email' => 'Provide an email address or a phone number.']);
        }
        if (($data['phone'] ?? '') !== '' && !Settings::enabled('auth.registration_by_phone')) {
            throw HttpException::featureDisabled('auth.registration_by_phone', 'Phone registration is not available right now.');
        }

        // The Terms must be accepted at sign-up.
        if (Settings::settingBool('legal.require_acceptance', null, true)) {
            $accepted = $request->input('terms_accepted', false);
            if (!in_array($accepted, [true, 'true', '1', 1, 'on', 'yes'], true)) {
                throw new HttpException(403, 'TERMS_REQUIRED', 'Please accept the Terms and Conditions to continue.', [
                    'page_key' => Terms::PAGE_TERMS,
                    'version' => Terms::currentVersion(),
                ]);
            }
        }

        $referrerId = null;
        $referralCode = trim((string) ($data['referral_code'] ?? ''));
        if ($referralCode !== '') {
            $referrer = Db::one('SELECT `id` FROM `users` WHERE `referral_code` = ? AND `deleted_at` IS NULL LIMIT 1', [$referralCode]);
            $referrerId = $referrer === null ? null : (int) $referrer['id'];
        }

        $user = Accounts::create($data, $referrerId);
        $userId = (int) $user['id'];

        // Record the acceptance of the current Terms version.
        if (Settings::settingBool('legal.require_acceptance', null, true)) {
            Terms::accept($userId);
        }

        // Send the verification email / phone code.
        $needsVerification = Settings::enabled('auth.email_verification', $userId);
        if ($needsVerification && ($user['email'] ?? null) !== null) {
            Accounts::issueCode((string) $user['email'], 'verify', $userId, 'email');
        }

        $tokens = Auth::issueTokens(
            $user,
            (string) $request->input('device_id', 'web'),
            (string) $request->input('device_name', ''),
            $request->ip(),
            $request->userAgent()
        );

        return [
            '_status' => 201,
            'user' => Auth::hydrate($user),
            'tokens' => $tokens,
            'features' => Settings::permittedFeatures($userId),
            'permissions' => \App\Domain\Rbac\RbacService::userPermissions($userId),
            'requires_email_verification' => $needsVerification,
            'terms_version' => Terms::currentVersion(),
        ];
    }

    /**
     * POST /api/v1/auth/login
     */
    public function login(Request $request): array
    {
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
            'password'   => 'required|string|max:200',
        ]);

        $user = Auth::attempt((string) $data['identifier'], (string) $data['password'], $request->ip());

        // A suspended or banned account is rejected by Auth::attempt already.
        if (Settings::enabled('auth.email_verification', (int) $user['id']) && ($user['email_verified_at'] ?? null) === null && ($user['email'] ?? null) !== null) {
            // Not a hard block: the client shows "please verify your email".
        }

        $tokens = Auth::issueTokens(
            $user,
            (string) $request->input('device_id', 'web'),
            (string) $request->input('device_name', ''),
            $request->ip(),
            $request->userAgent()
        );

        return [
            'user' => Auth::hydrate($user),
            'tokens' => $tokens,
            'features' => Settings::permittedFeatures((int) $user['id']),
            'permissions' => \App\Domain\Rbac\RbacService::userPermissions((int) $user['id']),
            'terms_version' => Terms::currentVersion(),
            'requires_terms_acceptance' => Terms::needsAcceptance((int) $user['id']),
        ];
    }

    /**
     * POST /api/v1/auth/refresh
     */
    public function refresh(Request $request): array
    {
        $data = $this->validate($request, [
            'refresh_token' => 'required|string|max:200',
        ]);

        $tokens = Auth::refresh(
            (string) $data['refresh_token'],
            (string) $request->input('device_id', 'web'),
            $request->ip(),
            $request->userAgent()
        );

        $claims = \App\Core\Jwt::decode((string) $tokens['access_token'], Config::str('APP_KEY', 'change-me'));
        $userId = (int) ($claims['sub'] ?? 0);

        return [
            'tokens' => $tokens,
            'features' => Settings::permittedFeatures($userId),
            'permissions' => \App\Domain\Rbac\RbacService::userPermissions($userId),
        ];
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): array
    {
        $sessionId = Auth::sessionId();
        if ($sessionId !== null) {
            Auth::revokeSession($sessionId);
        }
        return ['logged_out' => true];
    }

    /**
     * POST /api/v1/auth/logout-all
     */
    public function logoutAll(Request $request): array
    {
        Auth::revokeAllSessions($this->userId(), 'logout_all');
        return ['logged_out' => true];
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(Request $request): array
    {
        $user = Auth::requireUser();
        $userId = (int) $user['id'];
        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $wallet = Db::one('SELECT `balance_units`, `is_frozen` FROM `wallets` WHERE `user_id` = ? LIMIT 1', [$userId]);

        return [
            'user' => $user,
            'profile' => $profile,
            'wallet' => [
                'balance_units' => (int) ($wallet['balance_units'] ?? 0),
                'frozen' => (bool) ($wallet['is_frozen'] ?? false),
            ],
            'features' => Settings::permittedFeatures($userId),
            // The permission list lets the interface show a section only to
            // the roles that may actually use it. The server still checks
            // every call; this is the mirror, not the gate.
            'permissions' => \App\Domain\Rbac\RbacService::userPermissions($userId),
            'terms_version' => Terms::currentVersion(),
            'requires_terms_acceptance' => Terms::needsAcceptance($userId),
        ];
    }

    /**
     * GET /api/v1/auth/features - the client's cached permission list.
     */
    public function features(Request $request): array
    {
        $userId = $this->userId();
        return [
            'features' => Settings::permittedFeatures($userId),
            'permissions' => \App\Domain\Rbac\RbacService::userPermissions($userId),
            'settings' => self::clientSettings($userId),
            'version' => Settings::version(),
        ];
    }

    /**
     * POST /api/v1/auth/terms/accept
     */
    public function acceptTerms(Request $request): array
    {
        $userId = $this->userId();
        $version = Terms::accept($userId, $request->input('version') !== null ? (int) $request->input('version') : null);
        return ['accepted' => true, 'version' => $version];
    }

    /**
     * POST /api/v1/auth/password/forgot
     */
    public function forgotPassword(Request $request): array
    {
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
        ]);
        Accounts::startPasswordReset((string) $data['identifier'], $request->ip());
        // Always the same answer so accounts cannot be enumerated.
        return ['sent' => true];
    }

    /**
     * POST /api/v1/auth/password/reset
     */
    public function resetPassword(Request $request): array
    {
        $data = $this->validate($request, [
            'token'    => 'required|string|max:200',
            'password' => 'required|string|min:6|max:200',
        ]);
        $userId = Accounts::completePasswordReset((string) $data['token'], (string) $data['password']);
        return ['reset' => true, 'user_id' => $userId];
    }

    /**
     * POST /api/v1/auth/password/change
     */
    public function changePassword(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:200',
            'password'         => 'required|string|min:6|max:200',
        ]);

        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        if ($user === null || !\App\Core\Password::verify((string) $data['current_password'], (string) $user['password_hash'])) {
            throw HttpException::validation(['current_password' => 'That password is not correct.']);
        }

        Db::update('users', [
            'password_hash'  => \App\Core\Password::hash((string) $data['password']),
            'updated_at'      => Db::now(),
        ], '`id` = ?', [$userId]);

        // Invalidate other sessions but keep the current one working.
        Db::update('sessions', ['revoked_at' => Db::now()], '`user_id` = ? AND `id` <> ? AND `revoked_at` IS NULL', [$userId, Auth::sessionId() ?? 0]);

        return ['changed' => true];
    }

    /**
     * POST /api/v1/auth/email/verify
     */
    public function verifyEmail(Request $request): array
    {
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
            'code'       => 'required|string|max:10',
        ]);

        $identifier = strtolower(trim((string) $data['identifier']));
        Accounts::consumeCode($identifier, 'verify', (string) $data['code']);

        $user = Db::one('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1', [$identifier]);
        if ($user === null) {
            throw HttpException::notFound('No account uses that email address.');
        }
        Db::update('users', ['email_verified_at' => Db::now(), 'updated_at' => Db::now()], '`id` = ?', [(int) $user['id']]);

        return ['verified' => true];
    }

    /**
     * POST /api/v1/auth/email/resend
     */
    public function resendVerification(Request $request): array
    {
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
        ]);
        $identifier = strtolower(trim((string) $data['identifier']));
        $user = Db::one('SELECT * FROM `users` WHERE `email` = ? AND `email_verified_at` IS NULL LIMIT 1', [$identifier]);
        if ($user !== null) {
            Accounts::issueCode($identifier, 'verify', (int) $user['id'], 'email');
        }
        return ['sent' => true];
    }

    /**
     * The subset of settings the client needs to render the UI.
     */
    public static function clientSettings(int $userId): array
    {
        $keys = [
            'chat.max_message_length',
            'chat.history_page_size',
            'chat.poll_interval_ms',
            'chat.status_expire_hours',
            'media.max_image_mb',
            'media.max_video_mb',
            'media.max_audio_mb',
            'media.max_file_mb',
            'media.storage_quota_mb',
            'wallet.coin_name',
            'wallet.coin_subunits',
            'business.currency',
            'business.currency_subunits',
            'wallet.min_transfer_units',
            'wallet.max_transfer_daily_units',
            'wallet.min_withdrawal_units',
            'ads.enabled',
            'ads.provider',
            'ads.client_id',
            'ads.slot_feed',
            'ads.manual_html',
            'feed.monetization_visibility',
            'origin.similarity_threshold',
            'legal.encryption_notice',
            'app.data_saver_default',
            'app.announcement_banner',
        ];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = Settings::setting($key, $userId);
        }
        return $out;
    }
}
