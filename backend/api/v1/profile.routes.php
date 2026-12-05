<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\ProfileController;

/**
 * The creations of a person: the statuses, the media and the groups.
 *
 * These endpoints back the three tabs of the public profile next to the
 * posts. Every path sits below /api/v1/users/{id}, so they never collide
 * with the profile itself in friends.routes.php.
 */
return function (Router $router): void {
    $router->get('/api/v1/users/{id}/statuses', [ProfileController::class, 'statuses'], [
        'auth' => true,
        'rate' => 'api',
        'features' => ['contacts.view_profile'],
    ]);
    $router->get('/api/v1/users/{id}/media', [ProfileController::class, 'media'], [
        'auth' => true,
        'rate' => 'api',
        'features' => ['contacts.view_profile'],
    ]);
    $router->get('/api/v1/users/{id}/groups', [ProfileController::class, 'groups'], [
        'auth' => true,
        'rate' => 'api',
        'features' => ['contacts.view_profile'],
    ]);
};
