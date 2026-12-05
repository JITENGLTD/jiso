<?php
declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * End-to-end encryption material.
 *
 * The server NEVER sees a private key and NEVER decrypts anything:
 *   - `encryption_keys`       the public keys a device published
 *   - `device_keys`           the identity key and the signed pre key
 *   - `encrypted_key_backups` the opaque backup blob (stored as uploaded)
 *
 * The safety number is derived from the public keys of both parties: the
 * sorted keys are hashed with SHA-256 and the digest is expanded into 60
 * decimal digits, shown in twelve blocks of five digits. Both sides compute
 * the same value, so the users can compare it out of band.
 */
final class KeyService
{
    public const KEY_TYPE_X25519 = 'x25519';
    public const KEY_TYPE_P256   = 'p256';

    public const KEY_TYPES = [self::KEY_TYPE_X25519, self::KEY_TYPE_P256];

    /** The number of digits of a safety number (12 blocks of 5). */
    public const SAFETY_DIGITS = 60;

    /** The size of one block of the safety number. */
    public const SAFETY_BLOCK = 5;

    /** The backup blob may not exceed this size (1 MiB). */
    public const MAX_BACKUP_BYTES = 1048576;

    /* ------------------------------------------------------------------ */
    /* Public keys                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * The published public keys of a user.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function publicKeys(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `device_id`, `public_key`, `key_type`, `fingerprint`, `created_at`
               FROM `encryption_keys`
              WHERE `user_id` = ? AND `revoked_at` IS NULL
              ORDER BY `id` ASC',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'          => (int) $row['id'],
                'device_id'   => (string) $row['device_id'],
                'public_key'  => (string) $row['public_key'],
                'key_type'    => (string) $row['key_type'],
                'fingerprint' => $row['fingerprint'],
                'created_at'  => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /**
     * Publish (or refresh) the public key of one device.
     *
     * @return array<string,mixed>
     */
    public static function registerKey(int $userId, string $deviceId, string $publicKey, string $keyType): array
    {
        $now = Db::now();
        $fingerprint = hash('sha256', $publicKey);

        $existing = Db::one(
            'SELECT `id` FROM `encryption_keys` WHERE `user_id` = ? AND `device_id` = ? LIMIT 1',
            [$userId, $deviceId]
        );

        if ($existing === null) {
            $id = Db::insert('encryption_keys', [
                'user_id'     => $userId,
                'device_id'   => $deviceId,
                'public_key'  => $publicKey,
                'key_type'    => $keyType,
                'fingerprint' => $fingerprint,
                'created_at'  => $now,
                'revoked_at'  => null,
            ]);
        } else {
            $id = (int) $existing['id'];
            Db::update('encryption_keys', [
                'public_key'  => $publicKey,
                'key_type'    => $keyType,
                'fingerprint' => $fingerprint,
                'revoked_at'  => null,
            ], '`id` = ?', [$id]);
        }

        return [
            'id'          => $id,
            'device_id'   => $deviceId,
            'key_type'    => $keyType,
            'fingerprint' => $fingerprint,
            'created_at'  => $now,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Device keys                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * The device keys of a user.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function deviceKeys(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `device_id`, `device_name`, `identity_key`, `signed_prekey`, `verified`, `created_at`, `last_seen_at`
               FROM `device_keys` WHERE `user_id` = ? ORDER BY `id` ASC',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'            => (int) $row['id'],
                'device_id'     => (string) $row['device_id'],
                'device_name'   => $row['device_name'],
                'identity_key'  => $row['identity_key'],
                'signed_prekey' => $row['signed_prekey'],
                'verified'      => (bool) $row['verified'],
                'created_at'    => (string) $row['created_at'],
                'last_seen_at'  => $row['last_seen_at'],
            ];
        }
        return $out;
    }

    /**
     * Publish (or refresh) the identity key of one device.
     *
     * @return array<string,mixed>
     */
    public static function registerDeviceKey(int $userId, string $deviceId, string $deviceName, string $identityKey, string $signedPrekey): array
    {
        $now = Db::now();

        $existing = Db::one(
            'SELECT `id` FROM `device_keys` WHERE `user_id` = ? AND `device_id` = ? LIMIT 1',
            [$userId, $deviceId]
        );

        $data = [
            'device_name'   => $deviceName !== '' ? $deviceName : null,
            'identity_key'  => $identityKey !== '' ? $identityKey : null,
            'signed_prekey' => $signedPrekey !== '' ? $signedPrekey : null,
            'last_seen_at'  => $now,
        ];

        if ($existing === null) {
            $id = Db::insert('device_keys', array_merge($data, [
                'user_id'    => $userId,
                'device_id'  => $deviceId,
                'verified'   => 0,
                'created_at' => $now,
            ]));
        } else {
            $id = (int) $existing['id'];
            Db::update('device_keys', $data, '`id` = ?', [$id]);
        }

        return [
            'id'           => $id,
            'device_id'    => $deviceId,
            'device_name'  => $deviceName,
            'verified'     => false,
            'created_at'   => $now,
        ];
    }

    /**
     * The public device keys of a user.
     *
     * A contact needs these to derive the shared key of a 1-on-1 chat. The
     * public half is not a secret - the private half never leaves the
     * device that generated it.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function publicDeviceKeys(int $userId): array
    {
        $rows = Db::all(
            'SELECT `device_id`, `device_name`, `identity_key`, `signed_prekey`, `verified`, `last_seen_at`
               FROM `device_keys` WHERE `user_id` = ? AND `identity_key` IS NOT NULL
               ORDER BY `last_seen_at` DESC',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'device_id'     => (string) $row['device_id'],
                'device_name'   => $row['device_name'],
                'identity_key'  => (string) $row['identity_key'],
                'signed_prekey' => $row['signed_prekey'],
                'verified'      => (bool) $row['verified'],
                'last_seen_at'  => (string) $row['last_seen_at'],
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Encrypted key backups                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Store the encrypted backup blob of a user.
     *
     * The server stores the blob AS IS - it has no key and never decrypts it.
     *
     * @param array<string,mixed> $kdfParams
     *
     * @return array<string,mixed>
     */
    public static function storeBackup(int $userId, string $deviceId, string $encryptedBackup, ?string $salt, ?string $iv, string $kdf, array $kdfParams): array
    {
        if (strlen($encryptedBackup) > self::MAX_BACKUP_BYTES) {
            throw HttpException::validation(['encrypted_backup' => 'That backup is too large.']);
        }

        $now = Db::now();
        $id = Db::insert('encrypted_key_backups', [
            'user_id'         => $userId,
            'device_id'       => $deviceId,
            'encrypted_backup'=> $encryptedBackup,
            'salt'            => $salt,
            'iv'              => $iv,
            'kdf'             => $kdf,
            'kdf_params'      => (string) json_encode($kdfParams, JSON_UNESCAPED_SLASHES),
            'created_at'      => $now,
        ]);

        return [
            'id'           => $id,
            'device_id'    => $deviceId,
            'kdf'          => $kdf,
            'bytes'        => strlen($encryptedBackup),
            'created_at'   => $now,
        ];
    }

    /**
     * The newest encrypted backup of a user (never decrypted).
     *
     * @return array<string,mixed>|null
     */
    public static function latestBackup(int $userId): ?array
    {
        $row = Db::one(
            'SELECT `id`, `device_id`, `encrypted_backup`, `salt`, `iv`, `kdf`, `kdf_params`, `created_at`
               FROM `encrypted_key_backups` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$userId]
        );
        if ($row === null) {
            return null;
        }

        $params = json_decode((string) ($row['kdf_params'] ?? ''), true);

        return [
            'id'               => (int) $row['id'],
            'device_id'        => (string) $row['device_id'],
            'encrypted_backup' => (string) $row['encrypted_backup'],
            'salt'             => $row['salt'],
            'iv'               => $row['iv'],
            'kdf'              => (string) $row['kdf'],
            'kdf_params'       => is_array($params) ? $params : [],
            'created_at'       => (string) $row['created_at'],
            'decrypted'        => false,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Safety number                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * The safety number of a contact.
     *
     * Both parties compute the same value from the same public keys, so the
     * users can compare the numbers in person or over another channel.
     *
     * @return array<string,mixed>
     */
    public static function safetyNumber(int $userId, int $contactId): array
    {
        if ($userId === $contactId) {
            throw HttpException::validation(['user_id' => 'That is your own account.']);
        }

        $contact = Db::one('SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$contactId]);
        if ($contact === null) {
            throw HttpException::notFound('That contact does not exist.');
        }

        $keys = self::sortedKeys($userId, $contactId);
        if ($keys === []) {
            throw HttpException::notFound('No encryption key has been published yet.');
        }

        $digest = hash('sha256', implode('', $keys));
        $digits = self::decimalDigits($digest, self::SAFETY_DIGITS);
        $blocks = str_split($digits, self::SAFETY_BLOCK);

        return [
            'user_id'       => $contactId,
            'safety_number' => implode(' ', $blocks),
            'digits'        => $digits,
            'blocks'        => $blocks,
            'fingerprint'   => $digest,
            'key_count'     => count($keys),
        ];
    }

    /**
     * The sorted public keys of two parties.
     *
     * @return array<int,string>
     */
    private static function sortedKeys(int $userId, int $contactId): array
    {
        $rows = Db::all(
            'SELECT `public_key` FROM `encryption_keys`
              WHERE `user_id` IN (?, ?) AND `revoked_at` IS NULL',
            [$userId, $contactId]
        );

        $keys = [];
        foreach ($rows as $row) {
            $key = (string) $row['public_key'];
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Expand a hex digest into decimal digits.
     *
     * The digest is expanded to 512 bits and then repeatedly multiplied by
     * ten; the overflow digit is the next digit of the decimal expansion.
     * That yields a uniform digit sequence without needing bcmath (which is
     * not available on every shared host).
     */
    private static function decimalDigits(string $hexDigest, int $count): string
    {
        $bytes = '';
        for ($i = 0; strlen($bytes) < 64; $i++) {
            $bytes .= hash('sha256', $hexDigest . ':' . $i, true);
        }

        $digits = '';
        for ($i = 0; $i < $count; $i++) {
            $carry = 0;
            for ($j = strlen($bytes) - 1; $j >= 0; $j--) {
                $value = (ord($bytes[$j]) * 10) + $carry;
                $bytes[$j] = chr($value & 0xFF);
                $carry = $value >> 8;
            }
            $digits .= (string) $carry;
        }

        return $digits;
    }

    /* ------------------------------------------------------------------ */
    /* Status                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The truth the shield icon is driven by.
     *
     * The GREEN shield may only be reported when the chat.e2e flag is on AND
     * the conversation is a 1-on-1 chat. Group chats, the feed, statuses and
     * payments always report the AMBER state.
     *
     * @param int|null    $conversationId the chat the shield belongs to
     * @param string|null $scope          'direct' | 'group' | 'feed' | ...
     *
     * @return array<string,mixed>
     */
    public static function status(int $userId, ?int $conversationId = null, ?string $scope = null): array
    {
        $e2eEnabled = Settings::enabled('chat.e2e', $userId);

        $conversationType = null;
        $memberCount = 0;
        $resolvedScope = $scope !== null ? strtolower(trim($scope)) : 'direct';

        if ($conversationId !== null) {
            $conversation = Db::one('SELECT * FROM `conversations` WHERE `id` = ? LIMIT 1', [$conversationId]);
            if ($conversation === null) {
                throw HttpException::notFound('That conversation does not exist.');
            }
            $isMember = Db::exists(
                'conversation_members',
                '`conversation_id` = ? AND `user_id` = ? AND `status` = ?',
                [$conversationId, $userId, 'active']
            );
            if (!$isMember) {
                throw HttpException::forbidden('You are not part of that conversation.');
            }

            $conversationType = (string) ($conversation['type'] ?? 'direct');
            $memberCount = (int) Db::val(
                'SELECT COUNT(*) FROM `conversation_members` WHERE `conversation_id` = ? AND `status` = ?',
                [$conversationId, 'active'],
                0
            );

            $resolvedScope = match ($conversationType) {
                'direct'    => 'direct',
                'group'     => 'group',
                'broadcast' => 'broadcast',
                default     => $conversationType,
            };
        }

        $isOneOnOne = $resolvedScope === 'direct'
            && ($conversationId === null || ($conversationType === 'direct' && $memberCount === 2));

        // The green shield: E2E is switched on AND this really is a 1-on-1.
        $chatsEncrypted = $e2eEnabled && $isOneOnOne;

        // Calls travel over WebRTC, which always encrypts the media with
        // DTLS-SRTP - the server only brokers the (encrypted) SDP.
        $callsEncrypted = Settings::enabled('calls.audio', $userId) || Settings::enabled('calls.video', $userId);

        $notice = Settings::settingString('legal.encryption_notice', $userId, '');

        return [
            'e2e_enabled'     => $e2eEnabled,
            'chats_encrypted' => $chatsEncrypted,
            'calls_encrypted' => $callsEncrypted,
            'notice'          => $notice,
            'level'           => $chatsEncrypted ? 'green' : 'amber',
            'scope'           => $resolvedScope,
            'conversation_id' => $conversationId,
            'conversation_type' => $conversationType,
            'member_count'    => $memberCount,
        ];
    }
}
