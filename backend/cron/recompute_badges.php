<?php
declare(strict_types=1);

/**
 * Recompute verification badge colours for all verified users.
 *
 * Handles the automatic yellow→blue→green healing timeline.
 * Schedule daily.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Db;
use App\Domain\Verification\VerificationService;

cron_guard();

$offset    = 0;
$batchSize = 500;
$changed   = 0;
$processed = 0;

while (true) {
    $rows = Db::all(
        'SELECT `id`, `badge_colour` FROM `users`
         WHERE `verified` = 1 AND `deleted_at` IS NULL
         ORDER BY `id` ASC LIMIT ? OFFSET ?',
        [$batchSize, $offset]
    );

    if (empty($rows)) {
        break;
    }

    foreach ($rows as $row) {
        $newColour = VerificationService::recomputeAndSave((int) $row['id']);
        if ($newColour !== $row['badge_colour']) {
            $changed++;
        }
        $processed++;
    }

    $offset += $batchSize;
    if (count($rows) < $batchSize) {
        break;
    }
}

cron_done('recompute_badges', ['processed' => $processed, 'changed' => $changed]);
