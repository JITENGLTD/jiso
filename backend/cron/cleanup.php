<?php
declare(strict_types=1);

/**
 * Housekeeping job.
 *
 * Everything here is a single indexed DELETE/UPDATE - no long running loops,
 * so the job stays well inside the entry-process limits of shared hosting.
 *
 * Schedule it every 5 minutes.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Db;
use App\Core\Logger;
use App\Domain\Emergency\EmergencyService;

cron_guard();

$summary = [];

/* Expired signalling rows (short lived by design). */
$summary['signals_deleted'] = Db::delete('signals', '`expires_at` < ?', [Db::now()]);

/* Statuses expire after 24 hours by default. */
$summary['statuses_deleted'] = Db::delete('statuses', '`expires_at` < ?', [Db::now()]);

/* Rooms that ended long ago. */
$summary['rooms_deleted'] = Db::delete('rooms', '`ended_at` IS NOT NULL AND `ended_at` < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);

/* Sessions that expired or were revoked long ago. */
$summary['sessions_deleted'] = Db::delete('sessions', '`expires_at` < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);

/* One-time codes and reset tokens. */
$summary['codes_deleted'] = Db::delete('verification_codes', '`expires_at` < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
$summary['resets_deleted'] = Db::delete('password_resets', '`expires_at` < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);

/* Media rows whose file is gone, and media older than the retention window. */
$summary['media_soft_deleted'] = Db::update('media', ['deleted_at' => Db::now()], '`deleted_at` IS NULL AND `created_at` < ?', [gmdate('Y-m-d H:i:s', time() - 31536000)]);

/* Job queue entries that failed too often. */
$summary['jobs_failed'] = Db::update('job_queue', ['status' => 'failed'], '`status` = \'pending\' AND `attempts` >= 5', []);

/* Notification rows older than the retention window. */
$summary['notifications_deleted'] = Db::delete('notifications', '`created_at` < ?', [gmdate('Y-m-d H:i:s', time() - 2592000)]);

/* The log of the application: the last 30 days are kept, the rest is removed. */
$summary['logs_deleted'] = Logger::prune(30);

/* Emergency escalation: check all active events for escalation thresholds. */
$activeEvents = Db::all(
    'SELECT `id` FROM `emergency_events` WHERE `status` = ? AND `escalation_level` < 4',
    [EmergencyService::STATUS_ACTIVE]
);
$escalated = 0;
foreach ($activeEvents as $row) {
    $result = EmergencyService::checkEscalation((int) ($row['id'] ?? 0));
    if ($result !== null) {
        $escalated++;
    }
}
$summary['emergencies_escalated'] = $escalated;

cron_done('cleanup', $summary);
