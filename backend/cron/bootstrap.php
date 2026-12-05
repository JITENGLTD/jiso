<?php
declare(strict_types=1);

/**
 * Shared bootstrap for the scheduled jobs.
 *
 * A job may be run from the command line:
 *     php cron/cleanup.php
 * or through a web cron (cPanel "Cron jobs" can call a URL):
 *     https://example.com/cron/run?secret=YOUR_CRON_SECRET
 *
 * Set CRON_SECRET in the .env file. When it is empty, web access is refused
 * and only command-line execution is allowed.
 */

use App\Core\Config;
use App\Core\Db;
use App\Core\Logger;

require_once dirname(__DIR__) . '/src/bootstrap.php';

/** Refuse to run from the web unless the right secret was supplied. */
function cron_guard(): void
{
    $secret = Config::str('CRON_SECRET', '');
    $isCli = PHP_SAPI === 'cli';

    if ($isCli) {
        return;
    }

    $provided = (string) ($_GET['secret'] ?? $_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if ($secret === '' || $provided === '' || !hash_equals($secret, $provided)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Invalid cron secret.']]);
        exit;
    }
}

/** Print a short summary of what a job did. */
function cron_done(string $job, array $summary): void
{
    Logger::info('Cron job finished', ['job' => $job] + $summary);
    if (PHP_SAPI === 'cli') {
        echo '[' . $job . '] ';
        $parts = [];
        foreach ($summary as $key => $value) {
            $parts[] = $key . '=' . (is_scalar($value) ? (string) $value : json_encode($value));
        }
        echo implode(' ', $parts) . "\n";
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'job' => $job, 'summary' => $summary]);
}
