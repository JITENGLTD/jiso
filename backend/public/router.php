<?php
declare(strict_types=1);

/**
 * Router script for the PHP built-in web server (development only).
 *
 *   php -S 127.0.0.1:8080 -t public public/router.php
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) {
    return false; // let the built-in server serve the static file
}
require __DIR__ . '/index.php';
