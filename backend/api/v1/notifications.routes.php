<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\NotificationController;

/**
 * Notification centre, push registration and the push event stream.
 */
return function (Router $router): void {
    // --- Notification centre --------------------------------------------
    $router->get('/api/v1/notifications', [NotificationController::class, 'index'], [
        'auth' => true,
        'features' => ['notifications.in_app'],
        'rate' => 'poll',
    ]);
    $router->post('/api/v1/notifications/read-all', [NotificationController::class, 'readAll'], ['auth' => true, 'rate' => 'api']);
    $router->post('/api/v1/notifications/{id}/read', [NotificationController::class, 'read'], ['auth' => true, 'rate' => 'api']);

    // --- Preferences -----------------------------------------------------
    // The browser push subscription needs the VAPID public key.
    $router->get('/api/v1/notifications/vapid-public-key', [NotificationController::class, 'vapidPublicKey'], [
        'auth' => false,
        'rate' => 'api',
    ]);

    $router->get('/api/v1/notifications/settings', [NotificationController::class, 'settings'], ['auth' => true, 'rate' => 'api']);
    $router->put('/api/v1/notifications/settings', [NotificationController::class, 'updateSettings'], ['auth' => true, 'rate' => 'api']);

    // --- Devices (FCM / APNs tokens) -------------------------------------
    $router->post('/api/v1/device-tokens', [NotificationController::class, 'registerDevice'], [
        'auth' => true,
        'features' => ['notifications.push'],
        'rate' => 'api',
    ]);
    $router->delete('/api/v1/device-tokens/{id}', [NotificationController::class, 'removeDevice'], [
        'auth' => true,
        'features' => ['notifications.push'],
        'rate' => 'api',
    ]);

    // --- The browser push subscription -------------------------------------
    // A browser subscription is longer than a device token, so it has an
    // endpoint of its own.
    $router->post('/api/v1/push/subscribe', [NotificationController::class, 'subscribeWeb'], [
        'auth' => true,
        'features' => ['notifications.push'],
        'rate' => 'api',
    ]);
    $router->delete('/api/v1/push/subscribe', [NotificationController::class, 'unsubscribeWeb'], [
        'auth' => true,
        'features' => ['notifications.push'],
        'rate' => 'api',
    ]);

    // --- The push ready event stream --------------------------------------
    $router->get('/api/v1/push/events', [NotificationController::class, 'pushEvents'], [
        'auth' => true,
        'features' => ['notifications.push'],
        'rate' => 'poll',
    ]);
};
