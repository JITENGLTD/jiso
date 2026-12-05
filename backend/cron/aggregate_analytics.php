<?php
declare(strict_types=1);

/**
 * Pre-aggregation for the admin dashboard.
 *
 * The dashboard never runs heavy aggregates over live tables - it reads the
 * rows written here. This is what keeps the dashboard fast on shared hosting.
 *
 * Schedule it hourly.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Core\Db;

cron_guard();

$today = gmdate('Y-m-d');
$now = Db::now();

/**
 * Write one aggregate row (idempotent).
 */
function putMetric(string $date, string $key, string $dimension, string $value, float $number): void
{
    $existing = Db::one(
        'SELECT `id` FROM `analytics_daily` WHERE `metric_date` = ? AND `metric_key` = ? AND `dimension` = ? AND `dimension_value` = ? LIMIT 1',
        [$date, $key, $dimension, $value]
    );
    $payload = ['value' => $number, 'created_at' => Db::now()];
    if ($existing === null) {
        Db::insert('analytics_daily', $payload + [
            'metric_date' => $date,
            'metric_key' => $key,
            'dimension' => $dimension,
            'dimension_value' => $value,
        ]);
        return;
    }
    Db::update('analytics_daily', $payload, '`id` = ?', [(int) $existing['id']]);
}

/* --- Business ------------------------------------------------------- */
putMetric($today, 'signups', 'total', '', (float) Db::count('users', '`created_at` >= ? AND `created_at` < ?', [$today . ' 00:00:00', gmdate('Y-m-d', strtotime('+1 day')) . ' 00:00:00']));
putMetric($today, 'active_users', 'day', '', (float) Db::count('users', '`last_seen_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'messages', 'total', '', (float) Db::count('messages', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'posts', 'total', '', (float) Db::count('posts', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'comments', 'total', '', (float) Db::count('comments', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'statuses', 'total', '', (float) Db::count('statuses', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'calls', 'total', '', (float) Db::count('call_logs', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'call_minutes', 'total', '', (float) (Db::val('SELECT COALESCE(SUM(`duration_seconds`), 0) FROM `call_logs` WHERE `created_at` >= ?', [$today . ' 00:00:00'], 0) / 60));
putMetric($today, 'media_bytes', 'total', '', (float) Db::val('SELECT COALESCE(SUM(`size_bytes`), 0) FROM `media` WHERE `created_at` >= ?', [$today . ' 00:00:00'], 0));
putMetric($today, 'reports', 'total', '', (float) Db::count('reports', '`created_at` >= ?', [$today . ' 00:00:00']));
putMetric($today, 'coins_bought', 'total', '', (float) Db::val('SELECT COALESCE(SUM(`coins`), 0) FROM `payments` WHERE `status` = \'paid\' AND `paid_at` >= ?', [$today . ' 00:00:00'], 0));
putMetric($today, 'revenue_minor', 'total', '', (float) Db::val('SELECT COALESCE(SUM(`amount_minor`), 0) FROM `payments` WHERE `status` = \'paid\' AND `paid_at` >= ?', [$today . ' 00:00:00'], 0));
putMetric($today, 'coins_in_circulation', 'total', '', (float) (class_exists(\App\Domain\Wallet\Ledger::class) ? \App\Domain\Wallet\Ledger::circulatingSupply() : 0));

/* --- Peak hours ------------------------------------------------------ */
$byHour = Db::all(
    'SELECT SUBSTR(`created_at`, 12, 2) AS `hour`, COUNT(*) AS `total` FROM `messages` WHERE `created_at` >= ? GROUP BY `hour` ORDER BY `total` DESC LIMIT 24',
    [$today . ' 00:00:00']
);
foreach ($byHour as $row) {
    putMetric($today, 'messages_by_hour', 'hour', (string) $row['hour'], (float) $row['total']);
}

/* --- Storage by user ------------------------------------------------- */
$byUser = Db::all(
    'SELECT `owner_id`, COALESCE(SUM(`size_bytes`), 0) AS `bytes` FROM `media` GROUP BY `owner_id` ORDER BY `bytes` DESC LIMIT 50'
);
foreach ($byUser as $row) {
    putMetric($today, 'storage_by_user', 'user', (string) $row['owner_id'], (float) $row['bytes']);
}

/* --- Retention window ------------------------------------------------ */
$keepDays = max(30, (int) \App\Core\Settings::settingInt('analytics.retention_days', null, 400));
Db::delete('analytics_daily', '`metric_date` < ?', [gmdate('Y-m-d', time() - $keepDays * 86400)]);

cron_done('aggregate_analytics', ['date' => $today, 'rows' => (int) Db::count('analytics_daily')]);
