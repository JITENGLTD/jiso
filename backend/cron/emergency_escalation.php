<?php
declare(strict_types=1);

/**
 * Move the emergency escalation ladder forward.
 *
 * Every active SOS climbs one layer per step when nobody has answered yet:
 *
 *   0  the emergency contacts   (when the SOS was raised)
 *   1  the friends              (after 30 seconds)
 *   2  the community coordinators (after 60 seconds)
 *   3  the LGA coordinators      (after 90 seconds)
 *   4  the state coordinators    (after 120 seconds)
 *
 * The app of the person in trouble also moves the ladder forward when it
 * polls the event, so this script is the safety net for the case where the
 * phone of the person in trouble is dead or switched off.
 *
 * Schedule every minute.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Db;
use App\Domain\Emergency\EmergencyService;

cron_guard();

$rows = Db::all(
    'SELECT `id` FROM `emergency_events` WHERE `status` = ? ORDER BY `created_at` ASC LIMIT 200',
    [EmergencyService::STATUS_ACTIVE]
);

$escalated = [];
foreach ($rows as $row) {
    $level = EmergencyService::checkEscalation((int) $row['id']);
    if ($level !== null) {
        $escalated[] = ['event_id' => (int) $row['id'], 'level' => $level];
    }
}

cron_done('emergency_escalation', [
    'active'    => count($rows),
    'escalated' => count($escalated),
    'events'    => $escalated,
]);
