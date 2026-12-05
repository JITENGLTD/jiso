<?php
declare(strict_types=1);

/**
 * Runs every scheduled job in sequence.
 *
 * Handy for hosts that allow only ONE cron entry. Point it at
 * https://example.com/cron/run?secret=YOUR_CRON_SECRET
 */

require_once __DIR__ . '/cleanup.php';
require_once __DIR__ . '/process_jobs.php';
require_once __DIR__ . '/push_delivery.php';
require_once __DIR__ . '/aggregate_analytics.php';
require_once __DIR__ . '/verify_nins.php';
require_once __DIR__ . '/recompute_badges.php';
require_once __DIR__ . '/emergency_escalation.php';
require_once __DIR__ . '/ads_settlement.php';
