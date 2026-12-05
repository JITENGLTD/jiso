<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\LegalController;

/**
 * The legal pages and the help centre.
 *
 * Reading a page is public - somebody has to be able to read the Terms
 * before they sign up. Publishing a new version is reserved for a super
 * administrator.
 */
return function (Router $router): void {
    // --- Legal pages --------------------------------------------------
    $router->get('/api/v1/pages', [LegalController::class, 'pages'], ['rate' => 'api']);
    $router->get('/api/v1/pages/{key}', [LegalController::class, 'page'], ['rate' => 'api']);

    $router->get('/api/v1/pages/{key}/versions', [LegalController::class, 'pageVersions'], [
        'auth' => true,
        'roles' => ['super_admin'],
        'rate' => 'admin',
    ]);
    $router->post('/api/v1/pages/{key}', [LegalController::class, 'publishPage'], [
        'auth' => true,
        'roles' => ['super_admin'],
        'rate' => 'admin',
    ]);
    $router->post('/api/v1/pages/{key}/restore-default', [LegalController::class, 'restoreDefault'], [
        'auth' => true,
        'roles' => ['super_admin'],
        'rate' => 'admin',
    ]);

    // What I have accepted.
    $router->get('/api/v1/legal/acceptance', [LegalController::class, 'acceptance'], [
        'auth' => true,
        'rate' => 'api',
    ]);

    // --- Help centre ---------------------------------------------------
    $router->get('/api/v1/help/articles', [LegalController::class, 'helpArticles'], [
        'features' => ['help.enabled'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/help/articles/{slug}', [LegalController::class, 'helpArticle'], [
        'features' => ['help.enabled'],
        'rate' => 'api',
    ]);

    // --- Languages ------------------------------------------------------
    $router->get('/api/v1/languages', [LegalController::class, 'languages'], ['rate' => 'api']);
};
