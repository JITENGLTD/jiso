<?php
declare(strict_types=1);

namespace App\Domain\Verification;

use App\Core\Db;
use App\Core\HttpException;

/**
 * Identity Ownership Registry.
 *
 * Records which verified account owns a real-world identity fingerprint.
 * Once an identity fingerprint is reserved by an account, no other account
 * may verify with the same NIN/vNIN, phone number or email address.
 */
final class IdentityRegistry
{
    /** True when the fingerprint is already reserved by a verified account. */
    public static function isOwned(string $identityFingerprint): bool
    {
        if ($identityFingerprint === '') {
            return false;
        }
        return Db::exists(
            'identity_registry',
            '`identity_fingerprint` = ? AND `released_at` IS NULL',
            [$identityFingerprint]
        );
    }

    /** The user id that owns the fingerprint, or null when unreserved. */
    public static function ownerUserId(string $identityFingerprint): ?int
    {
        if ($identityFingerprint === '') {
            return null;
        }
        $row = Db::one(
            'SELECT `owning_user_id` FROM `identity_registry`
             WHERE `identity_fingerprint` = ? AND `released_at` IS NULL LIMIT 1',
            [$identityFingerprint]
        );
        return $row === null ? null : (int) $row['owning_user_id'];
    }

    /**
     * Reserve an identity for an account.
     *
     * @return int the registry row id
     * @throws HttpException when the identity is already owned by another account.
     */
    public static function reserve(string $identityFingerprint, int $userId, ?int $verificationId = null): int
    {
        if ($identityFingerprint === '') {
            throw HttpException::badRequest('Identity fingerprint is required.');
        }

        if (self::isOwned($identityFingerprint)) {
            $owner = self::ownerUserId($identityFingerprint);
            throw HttpException::conflict(
                'This real-world identity is already verified by another account.'
                . ($owner !== null && $owner !== $userId ? ' (owned by user id ' . $owner . ')' : '')
            );
        }

        $existing = Db::one(
            'SELECT `id` FROM `identity_registry`
             WHERE `identity_fingerprint` = ? AND `owning_user_id` = ? AND `released_at` IS NULL LIMIT 1',
            [$identityFingerprint, $userId]
        );
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        return Db::insert('identity_registry', [
            'identity_fingerprint' => $identityFingerprint,
            'owning_user_id'       => $userId,
            'verification_id'      => $verificationId,
            'reserved_at'          => Db::now(),
            'released_at'          => null,
            'created_at'           => Db::now(),
            'updated_at'           => Db::now(),
        ]);
    }

    /** Release a reserved identity (account deletion / revocation). */
    public static function release(string $identityFingerprint): bool
    {
        if ($identityFingerprint === '') {
            return false;
        }
        return Db::update(
            'identity_registry',
            ['released_at' => Db::now(), 'updated_at' => Db::now()],
            '`identity_fingerprint` = ? AND `released_at` IS NULL',
            [$identityFingerprint]
        ) > 0;
    }

    /** Release all identities owned by a user. */
    public static function releaseByUser(int $userId): int
    {
        return (int) Db::update(
            'identity_registry',
            ['released_at' => Db::now(), 'updated_at' => Db::now()],
            '`owning_user_id` = ? AND `released_at` IS NULL',
            [$userId]
        );
    }
}
