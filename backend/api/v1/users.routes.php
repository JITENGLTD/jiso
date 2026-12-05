<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\UserController;

return function (Router $router): void {
    // --- Current user -------------------------------------------------
    $router->get('/api/v1/users/me', [UserController::class, 'me'], ['auth' => true]);
    $router->patch('/api/v1/users/me', [UserController::class, 'updateMe'], ['auth' => true]);
    $router->put('/api/v1/users/me/privacy', [UserController::class, 'updatePrivacy'], ['auth' => true]);
    $router->post('/api/v1/users/me/presence', [UserController::class, 'presence'], ['auth' => true]);
    $router->post('/api/v1/users/me/data-export', [UserController::class, 'requestExport'], ['auth' => true]);
    $router->post('/api/v1/users/me/delete', [UserController::class, 'deleteAccount'], ['auth' => true]);

    // --- Contacts ------------------------------------------------------
    $router->get('/api/v1/contacts', [UserController::class, 'contacts'], ['auth' => true]);
    $router->post('/api/v1/users/{id}/contact', [UserController::class, 'addContact'], ['auth' => true]);
    $router->delete('/api/v1/users/{id}/contact', [UserController::class, 'removeContact'], ['auth' => true]);

    // --- Blocking --------------------------------------------------------
    $router->post('/api/v1/users/{id}/block', [UserController::class, 'block'], ['auth' => true]);
    $router->delete('/api/v1/users/{id}/block', [UserController::class, 'unblock'], ['auth' => true]);
    $router->get('/api/v1/users/blocked', [UserController::class, 'blockedUsers'], ['auth' => true]);

    // --- Social graph ------------------------------------------------------
    $router->post('/api/v1/users/{id}/follow', [UserController::class, 'follow'], ['auth' => true]);
    $router->delete('/api/v1/users/{id}/follow', [UserController::class, 'unfollow'], ['auth' => true]);
    $router->get('/api/v1/users/{id}/followers', [UserController::class, 'followers'], ['auth' => true]);
    $router->get('/api/v1/users/{id}/following', [UserController::class, 'following'], ['auth' => true]);

    // --- Discovery ---------------------------------------------------------
    $router->get('/api/v1/users', [UserController::class, 'search'], ['auth' => true, 'features' => ['auth.contact_discovery']]);
    $router->get('/api/v1/users/{id}', [UserController::class, 'show'], ['auth' => true]);
};
