<?php
declare(strict_types=1);

/**
 * The push delivery to the phones.
 *
 * The queue of push events lives in job_queue. This job hands the events
 * to the transport of the phone (FCM for Android, APNs for iOS) and marks
 * them as done.
 *
 * Schedule it every minute, or let cron/run.php call it.
 *
 * A phone that could not be reached keeps its event: the job tries again
 * later, and the phone finds the message through the delta anyway.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Logger;
use App\Domain\Notifications\PushService;

cron_guard();

$limit = 100;

try {
    $result = PushService::drain($limit);
} catch (Throwable $e) {
    Logger::error('Push delivery failed', ['error' => $e->getMessage()]);
    cron_done('push_delivery', ['delivered' => 0, 'skipped' => 0, 'error' => $e->getMessage()]);
    exit(0);
}

cron_done('push_delivery', $result);
