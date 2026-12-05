<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\CallController;
use App\Http\Controllers\CallsController;

/**
 * Calls module: signalling and call records.
 *
 * Two layers live here:
 *
 *  1. The signalling layer (rooms). A room is addressed by an unguessable
 *     code and holds at most two participants. The server only brokers
 *     opaque blobs between them - the media itself never touches it.
 *  2. The call records (calls). The call log, the participants and the
 *     status of a call, which the history and the admin console read.
 *
 * NOTE: Static routes (/history, /active) must come before parameterized
 * routes (/{id}) so the router matches them correctly.
 */
return function (Router $router): void {
    /* ---------------------------------------------------------------- */
    /* Signalling                                                       */
    /* ---------------------------------------------------------------- */

    // --- Rooms ---------------------------------------------------------
    $router->post('/api/v1/rooms', [CallsController::class, 'create'], ['auth' => true, 'rate' => 'chat']);
    $router->post('/api/v1/rooms/{code}/join', [CallsController::class, 'join'], ['auth' => true, 'rate' => 'chat']);
    $router->post('/api/v1/rooms/{code}/leave', [CallsController::class, 'leave'], ['auth' => true, 'rate' => 'chat']);
    $router->post('/api/v1/rooms/{code}/end', [CallsController::class, 'end'], ['auth' => true, 'rate' => 'chat']);

    // --- Signalling ----------------------------------------------------
    $router->post('/api/v1/rooms/{code}/signal', [CallsController::class, 'signal'], ['auth' => true, 'rate' => 'signal']);
    $router->get('/api/v1/rooms/{code}/signals', [CallsController::class, 'signals'], ['auth' => true, 'rate' => 'poll']);

    // --- Room state ----------------------------------------------------
    $router->get('/api/v1/rooms/{code}', [CallsController::class, 'room'], ['auth' => true, 'rate' => 'api']);

    // --- ICE configuration ---------------------------------------------
    // The TURN credential is issued here and nowhere else.
    $router->get('/api/v1/ice-config', [CallsController::class, 'iceConfig'], ['auth' => true, 'rate' => 'api']);

    /* ---------------------------------------------------------------- */
    /* Call records                                                     */
    /* ---------------------------------------------------------------- */

    $router->post('/api/v1/calls', [CallController::class, 'initiate'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);

    // Static list routes (must come before /{id})
    $router->get('/api/v1/calls/history', [CallController::class, 'history'], [
        'auth' => true,
        'features' => ['calls.history'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/calls/active', [CallController::class, 'active'], [
        'auth' => true,
        'features' => ['calls.history'],
        'rate' => 'api',
    ]);
    // The calls that are ringing right now. The app polls this while it is
    // open, so the other side of a call hears the ring.
    $router->get('/api/v1/calls/incoming', [CallController::class, 'incoming'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'poll',
    ]);

    $router->post('/api/v1/calls/{id}/accept', [CallController::class, 'accept'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);
    $router->post('/api/v1/calls/{id}/decline', [CallController::class, 'decline'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);

    $router->post('/api/v1/calls/{id}/status', [CallController::class, 'updateStatus'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);
    $router->post('/api/v1/calls/{id}/end', [CallController::class, 'end'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);
    $router->get('/api/v1/calls/{id}', [CallController::class, 'show'], [
        'auth' => true,
        'features' => ['calls.history'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/calls/{id}/participant', [CallController::class, 'participant'], [
        'auth' => true,
        'features' => ['calls.initiate'],
        'rate' => 'signal',
    ]);
    $router->post('/api/v1/calls/{id}/feedback', [CallsController::class, 'feedback'], [
        'auth' => true,
        'rate' => 'api',
    ]);
};
