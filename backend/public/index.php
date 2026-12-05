<?php
declare(strict_types=1);

/**
 * Front controller - the only PHP file that needs to be reachable.
 *
 * Point the hosting document root at this folder (public/); everything else,
 * including the configuration and the uploaded media, stays outside the web
 * root and is not directly addressable.
 */

use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Security;
use App\Core\Settings;

require dirname(__DIR__) . '/src/bootstrap.php';

$request = Request::fromGlobals();
$path = $request->path();
$isApi = str_starts_with($path, '/api/');

Security::applyHeaders($isApi);

/* ------------------------------------------------------------------ */
/* HTTPS enforcement                                                    */
/* ------------------------------------------------------------------ */
if (!$request->isSecure() && Config::bool('FORCE_HTTPS', true) && Config::str('APP_ENV') !== 'local') {
    $target = 'https://' . ($request->header('host') ?? 'localhost') . $request->path();
    if ($request->query() !== []) {
        $target .= '?' . http_build_query($request->query());
    }
    Response::redirect($target, 301);
    exit;
}

/* ------------------------------------------------------------------ */
/* Maintenance mode (administrators keep full access)                   */
/* ------------------------------------------------------------------ */
if (!$isApi && Settings::settingBool('security.maintenance_mode', null, false)) {
    if (!Auth::isAdmin()) {
        Response::html(
            '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Maintenance</title><style>body{font-family:system-ui,sans-serif;display:grid;place-items:center;height:100vh;margin:0;background:#f5f6f8;color:#1f2328}'
            . 'main{max-width:520px;padding:32px;text-align:center}h1{font-size:20px;margin:0 0 12px}p{color:#57606a;line-height:1.6}</style></head>'
            . '<body><main><h1>We will be right back</h1><p>'
            . htmlspecialchars((string) Settings::settingString('app.maintenance_message', null, 'We are doing some maintenance and will be back shortly.'), ENT_QUOTES)
            . '</p></main></body></html>',
            503
        );
        exit;
    }
}

/* ------------------------------------------------------------------ */
/* Authentication                                                       */
/* ------------------------------------------------------------------ */
Auth::boot($request);

/* ------------------------------------------------------------------ */
/* Routing                                                              */
/* ------------------------------------------------------------------ */
$router = require dirname(__DIR__) . '/api/v1/routes.php';

try {
    $router->dispatch($request);
} catch (HttpException $e) {
    if ($isApi) {
        Response::error($e->errorCode(), $e->getMessage(), $e->status(), $e->details());
    } else {
        Response::html('<!doctype html><meta charset="utf-8"><h1>' . $e->status() . '</h1><p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</p>', $e->status());
    }
} catch (Throwable $e) {
    Logger::error('Fatal error', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine(), 'path' => $path]);
    if ($isApi) {
        Response::error('INTERNAL_ERROR', 'Something went wrong on our side. Please try again.', 500);
    } else {
        Response::html('<!doctype html><meta charset="utf-8"><h1>500</h1><p>Something went wrong.</p>', 500);
    }
}
