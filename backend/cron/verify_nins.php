<?php
declare(strict_types=1);

/**
 * Retry pending NIN verifications against the external NIN API.
 *
 * Processes up to 100 pending rows per run. Rows that have failed more than
 * 5 times are skipped until the NIN_VERIFY_URL configuration is changed.
 * Schedule every 15 minutes.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Db;
use App\Domain\Verification\VerificationService;

cron_guard();

// Skip entirely if no API is configured.
if (Config::str('NIN_VERIFY_URL', '') === '') {
    cron_done('verify_nins', ['skipped' => 'NIN_VERIFY_URL not configured']);
    return;
}

$summary = ['processed' => 0, 'verified' => 0, 'rejected' => 0, 'errors' => 0];

$rows = Db::all(
    'SELECT `id`, `user_id`, `nin` FROM `user_verifications`
     WHERE `status` = ? AND `retry_count` <= 5
     ORDER BY `updated_at` ASC LIMIT 100',
    [VerificationService::STATUS_PENDING]
);

$appKey = Config::str('APP_KEY', 'change-me');

foreach ($rows as $row) {
    $summary['processed']++;
    try {
        // Decrypt: format is iv_hex:ciphertext_base64
        [$ivHex, $cipherB64] = explode(':', (string) $row['nin'], 2);
        $iv        = hex2bin($ivHex);
        $plaintext = openssl_decrypt(base64_decode($cipherB64), 'aes-256-cbc', $appKey, 0, $iv);
        if ($plaintext === false) {
            throw new \RuntimeException('Decryption failed');
        }
        $verified = VerificationService::attemptExternalVerify((int) $row['user_id'], $plaintext);
        if ($verified) {
            $summary['verified']++;
        } else {
            $summary['rejected']++;
        }
    } catch (\Throwable $e) {
        $summary['errors']++;
    }
}

cron_done('verify_nins', $summary);
