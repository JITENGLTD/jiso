<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\EncryptionController;

/**
 * Encryption indicators.
 *
 * The server stores public keys and opaque backup blobs - it never sees a
 * private key and never decrypts anything. The safety number lets two users
 * compare the keys of their devices out of band.
 */
return function (Router $router): void {
    // --- Public keys -----------------------------------------------------
    $router->get('/api/v1/encryption/keys', [EncryptionController::class, 'keys'], ['auth' => true, 'rate' => 'api']);
    $router->post('/api/v1/encryption/keys', [EncryptionController::class, 'publishKey'], ['auth' => true, 'rate' => 'api']);

    // --- Device keys ------------------------------------------------------
    $router->post('/api/v1/encryption/device-keys', [EncryptionController::class, 'publishDeviceKey'], ['auth' => true, 'rate' => 'api']);

    // The public keys of a contact - a client needs them to derive the
    // shared key of a 1-on-1 chat.
    $router->get('/api/v1/encryption/users/{userId}/keys', [EncryptionController::class, 'userKeys'], ['auth' => true, 'rate' => 'api']);

    // --- Encrypted key backups ---------------------------------------------
    $router->post('/api/v1/encryption/key-backup', [EncryptionController::class, 'storeBackup'], ['auth' => true, 'rate' => 'api']);
    $router->get('/api/v1/encryption/key-backup', [EncryptionController::class, 'showBackup'], ['auth' => true, 'rate' => 'api']);

    // --- Safety number -----------------------------------------------------
    $router->get('/api/v1/encryption/safety-number/{userId}', [EncryptionController::class, 'safetyNumber'], ['auth' => true, 'rate' => 'api']);

    // --- The state the shield icon is driven by ------------------------------
    $router->get('/api/v1/encryption/status', [EncryptionController::class, 'status'], ['auth' => true, 'rate' => 'api']);
};
