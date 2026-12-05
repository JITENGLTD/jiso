<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\CommunityStatusController;

/**
 * Community Status module.
 *
 * Verified Community, LGA, State Coordinators, Groups and Organizations
 * publish official status updates visible to members within their
 * jurisdiction.
 */
return function (Router $router): void {
    // --- Publish / list --------------------------------------------------
    $router->post('/api/v1/community-statuses', [CommunityStatusController::class, 'store'], [
        'auth' => true,
        'features' => ['community_statuses.publish'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/community-statuses', [CommunityStatusController::class, 'index'], [
        'auth' => true,
        'features' => ['community_statuses.view'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/community-statuses/publisher/{type}/{id}', [CommunityStatusController::class, 'publisher'], [
        'auth' => true,
        'features' => ['community_statuses.view'],
        'rate' => 'api',
    ]);

    // --- View ------------------------------------------------------------
    $router->get('/api/v1/community-statuses/{id}', [CommunityStatusController::class, 'show'], [
        'auth' => true,
        'features' => ['community_statuses.view'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/community-statuses/{id}/view', [CommunityStatusController::class, 'view'], [
        'auth' => true,
        'features' => ['community_statuses.view'],
        'rate' => 'chat',
    ]);

    // --- Deactivate ------------------------------------------------------
    $router->delete('/api/v1/community-statuses/{id}', [CommunityStatusController::class, 'destroy'], [
        'auth' => true,
        'features' => ['community_statuses.publish'],
        'rate' => 'chat',
    ]);
};
