<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\PageController;

/**
 * The public pages.
 *
 * These are rendered on the server and not by the single page application,
 * because a search engine and a link preview service must be able to read
 * them without running any JavaScript.
 */
return function (Router $router): void {
    $router->get('/b/{slug}', [PageController::class, 'business'], [
        'auth' => false,
        'features' => ['business.enabled', 'business.public_page'],
        'rate' => 'api',
    ]);
};
