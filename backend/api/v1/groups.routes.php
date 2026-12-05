<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\GroupController;

/**
 * Group chat endpoints.
 *
 * The static paths (/groups/explore) are registered before the parameterised
 * ones because the router matches the first path that fits.
 */
return function (Router $router): void {
    // --- Discovery -----------------------------------------------------
    $router->get('/api/v1/groups/explore', [GroupController::class, 'explore'], ['auth' => true]);

    // --- Group lifecycle ------------------------------------------------
    $router->get('/api/v1/groups', [GroupController::class, 'index'], ['auth' => true]);
    $router->post('/api/v1/groups', [GroupController::class, 'store'], ['auth' => true, 'features' => ['groups.create'], 'rate' => 'chat']);
    $router->get('/api/v1/groups/{id}', [GroupController::class, 'show'], ['auth' => true]);
    $router->patch('/api/v1/groups/{id}', [GroupController::class, 'update'], ['auth' => true]);
    $router->delete('/api/v1/groups/{id}', [GroupController::class, 'destroy'], ['auth' => true]);

    // --- Members ----------------------------------------------------------
    $router->get('/api/v1/groups/{id}/members', [GroupController::class, 'members'], ['auth' => true]);
    $router->post('/api/v1/groups/{id}/members', [GroupController::class, 'addMember'], ['auth' => true, 'features' => ['groups.invite'], 'rate' => 'chat']);
    $router->delete('/api/v1/groups/{id}/members/{userId}', [GroupController::class, 'removeMember'], ['auth' => true, 'features' => ['groups.remove_members']]);
    $router->post('/api/v1/groups/{id}/leave', [GroupController::class, 'leave'], ['auth' => true]);
    $router->post('/api/v1/groups/{id}/roles', [GroupController::class, 'setRole'], ['auth' => true, 'features' => ['groups.admin_roles']]);

    // --- Statistics --------------------------------------------------------
    $router->get('/api/v1/groups/{id}/stats', [GroupController::class, 'stats'], ['auth' => true]);

    // --- Posting in the group conversation ----------------------------------
    $router->post('/api/v1/groups/{id}/messages', [GroupController::class, 'postMessage'], ['auth' => true, 'features' => ['groups.who_can_post'], 'rate' => 'chat']);

    // --- Subgroups -----------------------------------------------------------
    $router->get('/api/v1/groups/{id}/subgroups', [GroupController::class, 'subgroups'], ['auth' => true]);
    $router->post('/api/v1/groups/{id}/subgroups', [GroupController::class, 'storeSubgroup'], ['auth' => true, 'features' => ['groups.subgroups']]);
    $router->get('/api/v1/groups/{id}/subgroups/{sid}/members', [GroupController::class, 'subgroupMembers'], ['auth' => true, 'features' => ['groups.subgroups']]);
    $router->post('/api/v1/groups/{id}/subgroups/{sid}/members', [GroupController::class, 'addSubgroupMember'], ['auth' => true, 'features' => ['groups.subgroups']]);
    $router->delete('/api/v1/groups/{id}/subgroups/{sid}/members', [GroupController::class, 'removeSubgroupMember'], ['auth' => true, 'features' => ['groups.subgroups']]);

    // --- Media library --------------------------------------------------------
    $router->get('/api/v1/groups/{id}/media', [GroupController::class, 'media'], ['auth' => true, 'features' => ['groups.media_library']]);
    $router->post('/api/v1/groups/{id}/media', [GroupController::class, 'storeMedia'], ['auth' => true, 'features' => ['groups.media_library'], 'rate' => 'media']);
    $router->delete('/api/v1/groups/{id}/media/{mid}', [GroupController::class, 'destroyMedia'], ['auth' => true, 'features' => ['groups.media_library']]);

    // --- Podcasts ---------------------------------------------------------------
    $router->get('/api/v1/groups/{id}/podcasts', [GroupController::class, 'podcasts'], ['auth' => true, 'features' => ['groups.podcasts']]);
    $router->post('/api/v1/groups/{id}/podcasts', [GroupController::class, 'storePodcast'], ['auth' => true, 'features' => ['groups.podcasts'], 'rate' => 'media']);

    // --- Announcements ------------------------------------------------------------
    $router->get('/api/v1/groups/{id}/announcements', [GroupController::class, 'announcements'], ['auth' => true, 'features' => ['groups.announcements']]);
    $router->post('/api/v1/groups/{id}/announcements', [GroupController::class, 'storeAnnouncement'], ['auth' => true, 'features' => ['groups.announcements'], 'rate' => 'post']);

    // --- Joining --------------------------------------------------------------------
    $router->post('/api/v1/groups/{id}/join', [GroupController::class, 'join'], ['auth' => true, 'rate' => 'chat']);
};
