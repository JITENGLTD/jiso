<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Encryption\KeyService;

/**
 * Encryption indicators: public keys, device keys, encrypted backups and
 * the safety number a user compares with a contact.
 */
final class EncryptionController extends Controller
{
    /**
     * GET /api/v1/encryption/keys - the keys of the caller.
     */
    public function keys(Request $request): array
    {
        $userId = $this->userId();

        return [
            'keys'        => KeyService::publicKeys($userId),
            'device_keys' => KeyService::deviceKeys($userId),
        ];
    }

    /**
     * GET /api/v1/encryption/users/{userId}/keys - the public device keys of a
     * contact, so a client can derive the shared key of a 1-on-1 chat.
     */
    public function userKeys(Request $request, array $params): array
    {
        $userId = (int) ($params['userId'] ?? 0);
        if ($userId <= 0) {
            throw HttpException::validation(['user_id' => 'Pick a user.']);
        }

        $user = Db::one(
            'SELECT u.`id`, u.`username`, p.`display_name`
               FROM `users` u
               LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
              WHERE u.`id` = ? LIMIT 1',
            [$userId]
        );
        if ($user === null) {
            throw HttpException::notFound('That user does not exist.');
        }

        return [
            'user' => [
                'id'       => (int) $user['id'],
                'name'     => ((string) ($user['display_name'] ?? '')) !== '' ? (string) $user['display_name'] : (string) $user['username'],
                'username' => (string) $user['username'],
            ],
            'device_keys' => KeyService::publicDeviceKeys($userId),
        ];
    }

    /**
     * POST /api/v1/encryption/keys - publish the public key of a device.
     */
    public function publishKey(Request $request): array
    {
        $data = $this->validate($request, [
            'device_id'  => 'required|string|max:64',
            'public_key' => 'required|string|max:512',
            'key_type'   => 'nullable|string|in:' . implode(',', KeyService::KEY_TYPES),
        ]);

        return KeyService::registerKey(
            $this->userId(),
            (string) $data['device_id'],
            (string) $data['public_key'],
            (string) ($data['key_type'] ?? KeyService::KEY_TYPE_X25519)
        );
    }

    /**
     * POST /api/v1/encryption/device-keys - publish the identity key.
     */
    public function publishDeviceKey(Request $request): array
    {
        $data = $this->validate($request, [
            'device_id'     => 'required|string|max:64',
            'device_name'   => 'nullable|string|max:120',
            'identity_key'  => 'required|string|max:512',
            'signed_prekey' => 'nullable|string|max:512',
        ]);

        return KeyService::registerDeviceKey(
            $this->userId(),
            (string) $data['device_id'],
            (string) ($data['device_name'] ?? ''),
            (string) $data['identity_key'],
            (string) ($data['signed_prekey'] ?? '')
        );
    }

    /**
     * POST /api/v1/encryption/key-backup - store the encrypted blob.
     *
     * The server stores the blob AS IS: it never sees the key that decrypts
     * it and never decrypts it.
     */
    public function storeBackup(Request $request): array
    {
        $data = $this->validate($request, [
            'device_id'       => 'nullable|string|max:64',
            'encrypted_backup'=> 'required|string|max:' . KeyService::MAX_BACKUP_BYTES,
            'salt'            => 'nullable|string|max:256',
            'iv'              => 'nullable|string|max:256',
            'kdf'             => 'nullable|string|max:32',
            'kdf_params'      => 'nullable|array',
        ]);

        $params = $data['kdf_params'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }

        return KeyService::storeBackup(
            $this->userId(),
            (string) ($data['device_id'] ?? ''),
            (string) $data['encrypted_backup'],
            isset($data['salt']) ? (string) $data['salt'] : null,
            isset($data['iv']) ? (string) $data['iv'] : null,
            (string) ($data['kdf'] ?? 'PBKDF2'),
            $params
        );
    }

    /**
     * GET /api/v1/encryption/key-backup - the encrypted blob of the caller.
     */
    public function showBackup(Request $request): array
    {
        $backup = KeyService::latestBackup($this->userId());
        if ($backup === null) {
            throw HttpException::notFound('You have no key backup yet.');
        }

        return ['backup' => $backup];
    }

    /**
     * GET /api/v1/encryption/safety-number/{userId}.
     *
     * The safety number is the fingerprint of the two public keys, shown in
     * twelve blocks of five digits.
     */
    public function safetyNumber(Request $request, array $params): array
    {
        $contactId = (int) ($params['userId'] ?? 0);
        $userId = $this->userId();

        if ($contactId <= 0) {
            throw HttpException::validation(['user_id' => 'That contact does not exist.']);
        }

        // A blocked contact must not be able to reach the caller through
        // this endpoint.
        if ($this->isBlocked($userId, $contactId)) {
            throw HttpException::forbidden('That contact is not available.');
        }

        return KeyService::safetyNumber($userId, $contactId);
    }

    /**
     * GET /api/v1/encryption/status - the truth the shield icon is driven by.
     *
     * The green shield is only reported for a 1-on-1 chat with the chat.e2e
     * flag switched on; group chats, the feed, statuses and payments always
     * report the amber state.
     */
    public function status(Request $request): array
    {
        $conversationId = $request->query('conversation_id');
        $scope = $request->query('scope');

        return KeyService::status(
            $this->userId(),
            $conversationId === null || $conversationId === '' ? null : (int) $conversationId,
            $scope === null || $scope === '' ? null : (string) $scope
        );
    }
}
