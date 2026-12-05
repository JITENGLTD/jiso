<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\BroadcastController;

/**
 * Broadcast endpoints.
 *
 * Broadcasts are rate limited with the "chat" bucket because every broadcast
 * writes one conversation and one message per recipient.
 */
return function (Router $router): void {
    $router->get('/api/v1/broadcasts', [BroadcastController::class, 'index'], ['auth' => true]);
    $router->post('/api/v1/broadcasts', [BroadcastController::class, 'store'], ['auth' => true, 'features' => ['broadcast.create'], 'rate' => 'chat']);

    $router->get('/api/v1/broadcasts/{id}', [BroadcastController::class, 'show'], ['auth' => true]);
    $router->post('/api/v1/broadcasts/{id}/recipients', [BroadcastController::class, 'addRecipients'], ['auth' => true, 'features' => ['broadcast.create'], 'rate' => 'chat']);
    $router->delete('/api/v1/broadcasts/{id}/recipients/{userId}', [BroadcastController::class, 'removeRecipient'], ['auth' => true, 'features' => ['broadcast.create']]);
};
