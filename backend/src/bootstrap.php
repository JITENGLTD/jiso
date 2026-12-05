<?php
declare(strict_types=1);

/**
 * Application bootstrap.
 *
 * Every entry point (public/index.php, cron/*.php, scripts/install.php,
 * tests/*.php) requires this file first.
 */

use App\Core\Cache;
use App\Core\Config;
use App\Core\Db;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Support\Autoloader;

define('APP_START', microtime(true));

$appRoot = dirname(__DIR__);

require_once $appRoot . '/src/Support/Autoloader.php';
$autoloader = new Autoloader();
$autoloader->addNamespace('App', $appRoot . '/src');
$autoloader->register();

Config::load($appRoot);

date_default_timezone_set((string) Config::get('APP_TIMEZONE', 'UTC'));
mb_internal_encoding('UTF-8');

// config.php ships an empty STORAGE_PATH on purpose: the real location is
// resolved here so that uploads, caches and logs stay outside the web root.
$storagePath = Config::str('STORAGE_PATH');
if ($storagePath === '') {
    $storagePath = $appRoot . '/storage';
}
if (Config::str('APP_ROOT') === '') {
    Config::set('APP_ROOT', $appRoot);
}

// Publish the resolved paths so every module agrees on them.
Config::set('APP_ROOT', $appRoot);
Config::set('PUBLIC_PATH', $appRoot . '/public');
Config::set('SRC_PATH', $appRoot . '/src');
Config::set('CONFIG_PATH', $appRoot . '/config');
Config::set('STORAGE_PATH', $storagePath);

foreach ([
    $storagePath,
    $storagePath . '/uploads',
    $storagePath . '/media',
    $storagePath . '/cache',
    $storagePath . '/logs',
    $storagePath . '/tmp',
] as $directory) {
    if (!is_dir($directory)) {
        @mkdir($directory, 0775, true);
    }
}

Logger::configure($storagePath . '/logs', Config::str('APP_DEBUG', false) ? 'debug' : 'info');
// The warnings of PHP are written in the log of the application as well, so
// that the review of the log sees everything the host complains about.
Logger::installErrorHandler();
Cache::configure($storagePath . '/cache', 'jiso');
$rateLimitsFile = Config::str('RATE_LIMITS_PATH');
if ($rateLimitsFile === '') {
    $rateLimitsFile = $appRoot . '/config/rate_limits.php';
}
RateLimiter::configure(is_file($rateLimitsFile) ? require $rateLimitsFile : []);

if (Config::bool('APP_DEBUG', false)) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}

// The API must never render HTML errors.
if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
    ini_set('display_errors', '0');
}

try {
    Db::init([
        'driver' => Config::str('DB_DRIVER', 'mysql'),
        'host'   => Config::str('DB_HOST'),
        'port'   => Config::int('DB_PORT', 3306),
        'name'   => Config::str('DB_NAME'),
        'user'   => Config::str('DB_USER'),
        'pass'   => Config::str('DB_PASS'),
        'path'   => Config::str('DB_PATH'),
    ]);
} catch (Throwable $e) {
    Logger::error('Database connection failed', ['error' => $e->getMessage()]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
        exit(1);
    }
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'The service is temporarily unavailable. Please try again shortly.'],
    ]);
    exit;
}
