<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\EmergencyController;

/**
 * Emergency SOS Network module.
 *
 * One-tap emergency activation that mobilizes trusted contacts, community
 * members, and verified volunteers during emergencies.
 *
 * NOTE: Static routes (e.g. /contacts, /volunteers, /active, /mine) must be
 * registered BEFORE parameterized routes (/{eventId}, /{contactId},
 * /{responderId}) so the router matches them correctly.
 */
return function (Router $router): void {
    // --- Static routes (must come first) -----------------------------------

    // Activation
    $router->post('/api/v1/emergency/activate', [EmergencyController::class, 'activate'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);

    // List active / own emergencies
    $router->get('/api/v1/emergency/active', [EmergencyController::class, 'active'], [
        'auth' => true,
        'features' => ['emergency.dashboard'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/emergency/mine', [EmergencyController::class, 'mine'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    // Emergency contacts
    $router->get('/api/v1/emergency/contacts', [EmergencyController::class, 'contacts'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/emergency/contacts', [EmergencyController::class, 'addContact'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'chat',
    ]);

    // The catalogue of emergencies the app may offer.
    $router->get('/api/v1/emergency/types', [EmergencyController::class, 'types'], [
        'auth' => true,
        'rate' => 'api',
    ]);

    // A request for specific items - NOT an emergency.
    $router->post('/api/v1/emergency/requests', [EmergencyController::class, 'createRequest'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/requests', [EmergencyController::class, 'listRequests'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/emergency/requests/nearby', [EmergencyController::class, 'nearbyRequests'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    // Volunteer registration
    $router->post('/api/v1/emergency/volunteers/register', [EmergencyController::class, 'registerVolunteer'], [
        'auth' => true,
        'features' => ['emergency.volunteer'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/emergency/volunteers', [EmergencyController::class, 'volunteers'], [
        'auth' => true,
        'features' => ['emergency.volunteer'],
        'rate' => 'api',
    ]);

    // The coverage of the area: how many people are on duty to answer.
    $router->get('/api/v1/emergency/coverage', [EmergencyController::class, 'coverage'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    // The directory of the working numbers of the area.
    $router->get('/api/v1/emergency/directory', [EmergencyController::class, 'directory'], [
        'auth' => true,
        'features' => ['emergency.directory'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/emergency/directory/{id}/report', [EmergencyController::class, 'reportDirectory'], [
        'auth' => true,
        'features' => ['emergency.directory'],
        'rate' => 'emergency',
    ]);

    // The responder goes on and off duty, and the responders around a place.
    $router->post('/api/v1/emergency/volunteers/duty', [EmergencyController::class, 'volunteerDuty'], [
        'auth' => true,
        'features' => ['emergency.volunteer'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/emergency/volunteers/nearby', [EmergencyController::class, 'nearbyVolunteers'], [
        'auth' => true,
        'features' => ['emergency.volunteer'],
        'rate' => 'api',
    ]);

    // The emergency that belongs to a conversation - the chat pins it to
    // the top of the rescue thread.
    $router->get('/api/v1/emergency/thread/{conversationId}', [EmergencyController::class, 'thread'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    // --- Parameterized routes ----------------------------------------------

    // Details after the SOS, the voice of the person in trouble and the
    // log of everybody who was told.
    $router->post('/api/v1/emergency/{eventId}/details', [EmergencyController::class, 'updateDetails'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/{eventId}/ladder', [EmergencyController::class, 'ladder'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/emergency/{eventId}/deliveries', [EmergencyController::class, 'deliveries'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/emergency/{eventId}/voice/start', [EmergencyController::class, 'startVoice'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/voice', [EmergencyController::class, 'voiceChunk'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/voice/stop', [EmergencyController::class, 'stopVoice'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/{eventId}/voice', [EmergencyController::class, 'voice'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/emergency/requests/{requestId}/respond', [EmergencyController::class, 'respondRequest'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/requests/{requestId}/contribute', [EmergencyController::class, 'contributeToRequest'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/requests/{requestId}/fulfil', [EmergencyController::class, 'fulfilRequest'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/requests/{requestId}', [EmergencyController::class, 'showRequest'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    $router->post('/api/v1/emergency/{eventId}/location', [EmergencyController::class, 'updateLocation'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/acknowledge', [EmergencyController::class, 'acknowledge'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/cancel', [EmergencyController::class, 'cancel'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);

    // The answer of a recipient: I am coming, I cannot help, or I am
    // calling them.
    $router->post('/api/v1/emergency/{eventId}/respond', [EmergencyController::class, 'respond'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/status', [EmergencyController::class, 'responderStatus'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/share-location', [EmergencyController::class, 'shareLocation'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/resolve', [EmergencyController::class, 'resolve'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/{eventId}/false-alarm', [EmergencyController::class, 'falseAlarm'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/{eventId}', [EmergencyController::class, 'show'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);

    // Emergency contacts - delete by ID
    $router->delete('/api/v1/emergency/contacts/{contactId}', [EmergencyController::class, 'removeContact'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'chat',
    ]);

    // Responders
    $router->post('/api/v1/emergency/{eventId}/responders/invite', [EmergencyController::class, 'inviteResponders'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->post('/api/v1/emergency/responders/{responderId}/accept', [EmergencyController::class, 'acceptResponse'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'emergency',
    ]);
    $router->get('/api/v1/emergency/{eventId}/responders', [EmergencyController::class, 'responders'], [
        'auth' => true,
        'features' => ['emergency.sos'],
        'rate' => 'api',
    ]);
};
