<?php
declare(strict_types=1);

/**
 * API v1 route table.
 *
 * Each module lives in its own file so the table stays readable and modules
 * can be enabled or disabled independently. Every module file returns a
 * closure that receives the router.
 *
 * Route options
 *   auth      require a bearer token
 *   features  feature flags that must be enabled for the caller
 *   roles     roles allowed to call the endpoint
 *   rate      rate-limit bucket name (see config/rate_limits.php)
 */

use App\Core\RawResponse;
use App\Core\Router;

$router = new Router();
// The router is kept, so that the health report can read the table of the
// endpoints without building it a second time.
Router::setInstance($router);

$modules = [
    'auth',
    'users',
    'chat',
    'media',
    'groups',
    'friends',
    'profile',
    'broadcast',
    'status',
    'feed',
    'calls',
    'wallet',
    'premium',
    'origin',
    'reports',
    'notifications',
    'verification',
    'rbac',
    'community_status',
    'presence',
    'emergency',
    'encryption',
    'business',
    'ads',
    'governance',
    'pages',
    'legal',
    'admin',
    'links',
    'health',
];

foreach ($modules as $module) {
    $file = __DIR__ . '/' . $module . '.routes.php';
    if (!is_file($file)) {
        continue;
    }
    $register = require $file;
    if (is_callable($register)) {
        $register($router);
    }
}

/* ------------------------------------------------------------------ */
/* Web (non-API) routes                                                 */
/* ------------------------------------------------------------------ */
$router->get('/api', static fn() => [
    'name' => 'JiSo API',
    'version' => 'v1',
    'documentation' => '/docs/openapi.yaml',
]);
// The health of the installation. The same report is served under
// /api/v1/health, where the mobile client and the monitors expect it.
$router->get('/health', [\App\Http\Controllers\HealthController::class, 'show'], [
    'auth' => false,
    'rate' => 'health',
]);

/* ------------------------------------------------------------------ */
/* Single page application                                             */
/* ------------------------------------------------------------------ */
/**
 * The web client is a single page application: every path that is not an API
 * endpoint serves the app shell and the client router takes over.
 *
 * The catch-all is registered last so every API route above keeps priority.
 * The path pattern is written as a regular expression because the router
 * compiles the path into `#^<path>$#`.
 */
$appShell = static function (): RawResponse {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    // Unknown API endpoints must answer with JSON, never with HTML.
    if (str_starts_with($path, '/api/')) {
        return RawResponse::json([
            'ok' => false,
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'Endpoint not found.',
            ],
        ], 404);
    }

    // A missing file (css, js, image) must not return the HTML shell.
    if (preg_match('/\.[a-zA-Z0-9]{1,12}$/', $path) === 1) {
        return RawResponse::json([
            'ok' => false,
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'File not found.',
            ],
        ], 404);
    }

    $file = dirname(__DIR__, 2) . '/public/app.html';
    if (!is_file($file)) {
        return RawResponse::json([
            'ok' => false,
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The web client is not installed.',
            ],
        ], 404);
    }

    return RawResponse::html((string) file_get_contents($file));
};

$router->get('/(.*)', $appShell);

return $router;
