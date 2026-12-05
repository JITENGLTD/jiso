<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\LinkController;

/**
 * The files that let a link of the website open the app.
 *
 * The operating system asks for them, so they are public and they are
 * served with JSON and without a redirect.
 */
return function (Router $router): void {
    $router->get('/.well-known/assetlinks.json', [LinkController::class, 'assetLinks'], [
        'auth' => false,
        'rate' => 'api',
    ]);
    $router->get('/.well-known/apple-app-site-association', [LinkController::class, 'appleAppSiteAssociation'], [
        'auth' => false,
        'rate' => 'api',
    ]);
};
