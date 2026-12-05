<?php
declare(strict_types=1);

namespace App\Domain\Verification;

use App\Core\Db;
use App\Core\HttpException;
use App\Domain\Verification\Providers\AbstractProvider;
use App\Domain\Verification\VerificationIdentity;
use App\Domain\Verification\VerificationResult;

/**
 * Unified identity verification service.
 *
 * Orchestrates the complete verification flow (provider-independent):
 *
 *   1. Derive privacy-preserving HMAC-SHA256 fingerprints (pepper = APP_KEY).
 *   2. Enforce identity ownership: one real-world identity per account.
 *   3. Enforce phone / email fingerprint uniqueness.
 *   4. Verify through the configured provider (adapter).
 *   5. Assign the verified badge and reserve the identity.
 *   6. Record a full audit trail.
 *
 * Raw NIN / vNIN is NEVER stored. Only fingerprints are persisted.
 */
final class VerificationService
{
    public const STATUS_PENDING  = 'pending';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    public const BADGE_GREEN  = 'green';
    public const BADGE_YELLOW = 'yellow';
    public const BADGE_BLUE   = 'blue';
    public const BADGE_RED    = 'red';

    /** Reports within this many seconds mark a verified user for review (yellow). */
    private const REPORT_WINDOW_SECONDS = 90 * 86400;        // 3 months
    /** Yellow -> blue after this many seconds with no new report. */
    private const YELLOW_TO_BLUE_SECONDS = 90 * 86400;       // 3 months
    /** Blue -> green after this many seconds with no new report. */
    private const BLUE_TO_GREEN_SECONDS = 180 * 86400;       // 6 months

    /**
     * Submit (or re-submit) an identity for verification.
     *
     * @return array<string,mixed> Safe fields only - never includes the raw
     *         NIN / vNIN or any fingerprint.
     */
    public static function submit(int $userId, VerificationIdentity $identity): array
    {
        $identityValue = $identity->nin ?? ($identity->vnin ?? '');
        if ($identityValue === '') {
            throw HttpException::validation(['nin' => 'A NIN or vNIN is required.']);
        }

        // Normalise and validate the NIN when present.
        $normalised = self::normaliseIdentity($identityValue);

        // --- Fingerprints (privacy-preserving, never reversible) ----------
        $identityFingerprint = AbstractProvider::fingerprint($normalised);
        $phoneFingerprint    = $identity->phone !== '' ? AbstractProvider::fingerprint($identity->phone) : null;
        $emailFingerprint    = $identity->email !== '' ? AbstractProvider::fingerprint($identity->email) : null;

        // --- Ownership / uniqueness enforcement ---------------------------

        // 1. Identity fingerprint: not owned by another account.
        if (IdentityRegistry::isOwned($identityFingerprint)) {
            $owner = IdentityRegistry::ownerUserId($identityFingerprint);
            if ($owner !== null && $owner !== $userId) {
                throw HttpException::conflict(
                    'This NIN is already verified by another account.'
                );
            }
        }

        // 2. Phone fingerprint: not used by another account.
        if ($phoneFingerprint !== null) {
            $conflict = Db::one(
                'SELECT `user_id` FROM `user_verifications`
                 WHERE `phone_fingerprint` = ? AND `user_id` != ? LIMIT 1',
                [$phoneFingerprint, $userId]
            );
            if ($conflict !== null) {
                throw HttpException::conflict(
                    'This phone number is already verified by another account.'
                );
            }
        }

        // 3. Email fingerprint: not used by another account.
        if ($emailFingerprint !== null) {
            $conflict = Db::one(
                'SELECT `user_id` FROM `user_verifications`
                 WHERE `email_fingerprint` = ? AND `user_id` != ? LIMIT 1',
                [$emailFingerprint, $userId]
            );
            if ($conflict !== null) {
                throw HttpException::conflict(
                    'This email address is already verified by another account.'
                );
            }
        }

        // --- Provider verification ---------------------------------------
        $provider = ProviderRegistry::resolve($identity->provider);
        $result   = $provider->verify($identity);

        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

        if ($result->isVerified()) {
            return self::grantVerification(
                $userId,
                $identity,
                $provider,
                $result,
                $identityFingerprint,
                $phoneFingerprint,
                $emailFingerprint,
                $ip,
                $ua
            );
        }

        // Rejected or provider error: record the failed attempt.
        self::recordAttempt(
            $userId,
            $provider->key(),
            $result->status,
            $result->error,
            $identityFingerprint,
            $phoneFingerprint,
            $emailFingerprint,
            $ip,
            $ua
        );

        VerificationAudit::log(
            VerificationAudit::ACTION_REJECT,
            $userId,
            null,
            $provider->key(),
            ['error' => $result->error, 'safe' => $identity->safeArray()],
            $ip,
            $ua
        );

        return [
            'status'       => $result->status,
            'submitted_at' => Db::now(),
            'verified_at'  => null,
            'provider'     => $provider->key(),
            'message'      => $result->error ?? 'Verification could not be completed.',
        ];
    }

    /**
     * Grant verification: persist the row, reserve the identity, award the
     * green badge, and audit the event.
     */
    private static function grantVerification(
        int $userId,
        VerificationIdentity $identity,
        AbstractProvider $provider,
        VerificationResult $result,
        string $identityFingerprint,
        ?string $phoneFingerprint,
        ?string $emailFingerprint,
        ?string $ip,
        ?string $ua
    ): array {
        $now = Db::now();
        $reference = $result->reference ?? null;

        Db::transaction(static function () use (
            $userId, $provider, $result, $reference, $now,
            $identityFingerprint, $phoneFingerprint, $emailFingerprint
        ): void {
            // Upsert the verification row keyed by user (one row per account).
            $existing = Db::one(
                'SELECT `id` FROM `user_verifications` WHERE `user_id` = ? LIMIT 1',
                [$userId]
            );
            $rowData = [
                'provider'            => $provider->key(),
                'provider_reference'  => $reference,
                'status'              => VerificationService::STATUS_VERIFIED,
                'identity_fingerprint'=> $identityFingerprint,
                'phone_fingerprint'   => $phoneFingerprint,
                'email_fingerprint'   => $emailFingerprint,
                'submitted_at'        => $now,
                'verified_at'         => $now,
                'rejected_at'         => null,
                'retry_count'         => 0,
                'last_error'          => null,
                'updated_at'          => $now,
            ];
            if ($existing !== null) {
                Db::update('user_verifications', $rowData, '`user_id` = ?', [$userId]);
            } else {
                $rowData['user_id'] = $userId;
                $rowData['created_at'] = $now;
                Db::insert('user_verifications', $rowData);
            }

            // Reserve the real-world identity for this account.
            IdentityRegistry::reserve($identityFingerprint, $userId, (int) ($existing['id'] ?? 0));

            // Award the verified badge (green).
            Db::update(
                'users',
                [
                    'verified'         => 1,
                    'badge_colour'     => VerificationService::BADGE_GREEN,
                    'badge_updated_at' => $now,
                    'updated_at'       => $now,
                ],
                '`id` = ?',
                [$userId]
            );
        });

        VerificationAudit::log(
            VerificationAudit::ACTION_VERIFY,
            $userId,
            null,
            $provider->key(),
            [
                'reference' => $reference,
                'confirmed' => $result->confirmed,
                'safe'      => $identity->safeArray(),
            ],
            $ip,
            $ua
        );

        return [
            'status'       => VerificationService::STATUS_VERIFIED,
            'submitted_at' => $now,
            'verified_at'  => $now,
            'provider'     => $provider->key(),
            'badge_colour' => VerificationService::BADGE_GREEN,
            'message'      => 'Identity verified.',
        ];
    }

    /**
     * Record (or update) a verification attempt row without granting a badge.
     */
    private static function recordAttempt(
        int $userId,
        string $provider,
        string $status,
        ?string $error,
        string $identityFingerprint,
        ?string $phoneFingerprint,
        ?string $emailFingerprint,
        ?string $ip,
        ?string $ua
    ): void {
        $existing = Db::one(
            'SELECT `id`, `retry_count` FROM `user_verifications` WHERE `user_id` = ? LIMIT 1',
            [$userId]
        );
        $now = Db::now();
        $retry = $existing !== null ? (int) ($existing['retry_count'] ?? 0) + 1 : 0;

        $rowData = [
            'provider'            => $provider,
            'provider_reference'  => null,
            'status'              => $status,
            'identity_fingerprint'=> $identityFingerprint,
            'phone_fingerprint'   => $phoneFingerprint,
            'email_fingerprint'   => $emailFingerprint,
            'submitted_at'        => $now,
            'verified_at'         => null,
            'rejected_at'         => $status === VerificationService::STATUS_REJECTED ? $now : null,
            'retry_count'         => $retry,
            'last_error'          => $error !== null ? mb_substr((string) $error, 0, 500) : null,
            'updated_at'          => $now,
        ];

        if ($existing !== null) {
            Db::update('user_verifications', $rowData, '`user_id` = ?', [$userId]);
        } else {
            $rowData['user_id'] = $userId;
            $rowData['created_at'] = $now;
            Db::insert('user_verifications', $rowData);
        }

        VerificationAudit::log(
            VerificationAudit::ACTION_SUBMIT,
            $userId,
            null,
            $provider,
            ['status' => $status, 'error' => $error, 'safe_fingerprint_prefix' => substr($identityFingerprint, 0, 8)],
            $ip,
            $ua
        );
    }

    /** Normalise the NIN / vNIN value and validate the NIN format. */
    private static function normaliseIdentity(string $value): string
    {
        $normalised = strtoupper(preg_replace('/[\s\-]/', '', $value));
        if ($normalised === '') {
            throw HttpException::validation(['nin' => 'A NIN or vNIN is required.']);
        }
        // An all-digit value is a NIN: it must be exactly 11 digits.
        if (ctype_digit($normalised) && strlen($normalised) !== 11) {
            throw HttpException::validation(['nin' => 'NIN must be exactly 11 digits.']);
        }
        return $normalised;
    }

    /* ------------------------------------------------------------------ */
    /* Badge colour computation (self-healing)                            */
    /* ------------------------------------------------------------------ */

    /**
     * Is the account verified?
     *
     * Only a verified member may, for example, put a price on a post.
     */
    public static function isVerified(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        return (int) Db::val(
            'SELECT `verified` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$userId],
            0
        ) === 1;
    }

    /**
     * Compute the badge colour that should apply to a user right now.
     *
     * Rules:
     *   red    - admin flagged (only an admin can lift)
     *   yellow - verified with 2+ distinct reporters in the last 90 days
     *   blue   - was yellow, 90 days since the badge last changed, no new report
     *   green  - was blue, 180 days since the badge last changed (full self-heal)
     *   green  - verified, clean
     *   null   - not verified
     */
    public static function computeBadgeColour(int $userId): ?string
    {
        $user = Db::one(
            'SELECT `verified`, `badge_colour`, `badge_updated_at`, `admin_flagged`
             FROM `users` WHERE `id` = ? LIMIT 1',
            [$userId]
        );
        if ($user === null) {
            return null;
        }

        if ((int) ($user['admin_flagged'] ?? 0) === 1) {
            return self::BADGE_RED;
        }

        if ((int) ($user['verified'] ?? 0) === 0) {
            return null;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - self::REPORT_WINDOW_SECONDS);
        $reportCount = (int) Db::val(
            'SELECT COUNT(DISTINCT `reporter_id`) FROM `reports`
             WHERE `reported_user_id` = ? AND `created_at` >= ?',
            [$userId, $cutoff],
            0
        );

        $currentColour     = (string) ($user['badge_colour'] ?? '');
        $badgeUpdatedAt    = $user['badge_updated_at'] !== null
            ? strtotime((string) $user['badge_updated_at'])
            : null;

        if ($reportCount >= 2) {
            return self::BADGE_YELLOW;
        }

        if ($currentColour === self::BADGE_YELLOW
            && $badgeUpdatedAt !== null
            && $badgeUpdatedAt < time() - self::YELLOW_TO_BLUE_SECONDS) {
            return self::BADGE_BLUE;
        }

        if ($currentColour === self::BADGE_BLUE
            && $badgeUpdatedAt !== null
            && $badgeUpdatedAt < time() - self::BLUE_TO_GREEN_SECONDS) {
            return self::BADGE_GREEN;
        }

        return $currentColour !== '' ? $currentColour : self::BADGE_GREEN;
    }

    /**
     * Recompute and persist the badge colour for a user.
     */
    public static function recomputeAndSave(int $userId): ?string
    {
        $colour = self::computeBadgeColour($userId);
        Db::update(
            'users',
            ['badge_colour' => $colour, 'badge_updated_at' => Db::now(), 'updated_at' => Db::now()],
            '`id` = ?',
            [$userId]
        );
        return $colour;
    }
}
