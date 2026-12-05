<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\FriendsController;

return function (Router $router): void {
    // Send a friend request
    $router->post('/api/v1/friends/requests', [FriendsController::class, 'sendRequest'], ['auth' => true, 'rate' => 'post', 'features' => ['contacts.friends']]);

    // Sent requests (must be registered BEFORE /{id} routes to avoid ambiguity)
    $router->get('/api/v1/friends/requests/sent', [FriendsController::class, 'sentRequests'], ['auth' => true, 'rate' => 'api', 'features' => ['contacts.friends']]);

    // Pending requests
    $router->get('/api/v1/friends/requests', [FriendsController::class, 'pendingRequests'], ['auth' => true, 'rate' => 'api', 'features' => ['contacts.friends']]);

    // Accept / decline / cancel
    $router->post('/api/v1/friends/requests/{id}/accept', [FriendsController::class, 'accept'], ['auth' => true, 'rate' => 'post', 'features' => ['contacts.friends']]);
    $router->post('/api/v1/friends/requests/{id}/decline', [FriendsController::class, 'decline'], ['auth' => true, 'rate' => 'post', 'features' => ['contacts.friends']]);
    $router->delete('/api/v1/friends/requests/{id}', [FriendsController::class, 'cancel'], ['auth' => true, 'rate' => 'post', 'features' => ['contacts.friends']]);

    // Friend list
    $router->get('/api/v1/friends', [FriendsController::class, 'listFriends'], ['auth' => true, 'rate' => 'api', 'features' => ['contacts.friends']]);

    // Unfriend
    $router->delete('/api/v1/friends/{userId}', [FriendsController::class, 'unfriend'], ['auth' => true, 'rate' => 'post', 'features' => ['contacts.friends']]);

    // Public profile
    $router->get('/api/v1/users/{id}/profile', [FriendsController::class, 'publicProfile'], ['auth' => true, 'rate' => 'api', 'features' => ['contacts.view_profile']]);
};
