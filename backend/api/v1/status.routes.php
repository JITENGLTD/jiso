<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\StatusController;

/**
 * Status (story) endpoints.
 *
 * The static paths (/statuses/mute, /statuses/muted, /statuses/privacy,
 * /statuses/story/{userId}, /statuses/reports) are registered before
 * the parameterised ones because the router matches the first path that fits.
 */
return function (Router $router): void {
    // --- Feed ----------------------------------------------------------------
    $router->get('/api/v1/statuses', [StatusController::class, 'index'], ['auth' => true]);
    // The type of the status decides its feature flag, so the check happens
    // inside the controller (status.text | status.image | status.video).
    $router->post('/api/v1/statuses', [StatusController::class, 'store'], ['auth' => true, 'rate' => 'status']);

    // --- Story for a user ----------------------------------------------------
    $router->get('/api/v1/statuses/story/me', [StatusController::class, 'storyMe'], ['auth' => true]);
    $router->get('/api/v1/statuses/story/{userId}', [StatusController::class, 'story'], ['auth' => true]);

    // --- Mutes (before /statuses/{id}) --------------------------------------------
    $router->get('/api/v1/statuses/muted', [StatusController::class, 'muted'], ['auth' => true]);
    $router->post('/api/v1/statuses/mute', [StatusController::class, 'mute'], ['auth' => true, 'features' => ['status.mute']]);
    $router->delete('/api/v1/statuses/mute/{userId}', [StatusController::class, 'unmute'], ['auth' => true, 'features' => ['status.mute']]);

    // --- Privacy --------------------------------------------------------------
    $router->get('/api/v1/statuses/privacy', [StatusController::class, 'privacy'], ['auth' => true]);
    $router->post('/api/v1/statuses/privacy', [StatusController::class, 'setPrivacy'], ['auth' => true]);

    // --- Reports (before /statuses/{id}) -------------------------------------
    $router->get('/api/v1/statuses/reports', [StatusController::class, 'reports'], ['auth' => true]);
    $router->post('/api/v1/statuses/reports/{id}/review', [StatusController::class, 'reviewReport'], ['auth' => true]);

    // --- A single status -----------------------------------------------------------
    $router->get('/api/v1/statuses/{id}', [StatusController::class, 'show'], ['auth' => true]);
    $router->patch('/api/v1/statuses/{id}', [StatusController::class, 'update'], ['auth' => true, 'rate' => 'post']);
    $router->delete('/api/v1/statuses/{id}', [StatusController::class, 'destroy'], ['auth' => true]);

    // --- Reactions -------------------------------------------------------------
    $router->post('/api/v1/statuses/{id}/react', [StatusController::class, 'react'], ['auth' => true]);
    $router->get('/api/v1/statuses/{id}/reactions', [StatusController::class, 'reactions'], ['auth' => true]);

    // --- Replies ---------------------------------------------------------------
    $router->post('/api/v1/statuses/{id}/reply', [StatusController::class, 'reply'], ['auth' => true]);
    $router->get('/api/v1/statuses/{id}/replies', [StatusController::class, 'replies'], ['auth' => true]);

    // --- Reports on a status ---------------------------------------------------
    $router->post('/api/v1/statuses/{id}/report', [StatusController::class, 'report'], ['auth' => true]);

    // --- Views ------------------------------------------------------------------------
    $router->post('/api/v1/statuses/{id}/view', [StatusController::class, 'view'], ['auth' => true]);
    $router->get('/api/v1/statuses/{id}/views', [StatusController::class, 'views'], ['auth' => true, 'features' => ['status.view_list']]);
};
