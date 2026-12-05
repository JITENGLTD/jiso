<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\PresenceController;

/**
 * Presence module: online/offline/away/dnd, typing, voice recording,
 * and privacy settings.
 */
return function (Router $router): void {
    // --- Presence --------------------------------------------------------
    $router->post('/api/v1/presence/status', [PresenceController::class, 'setStatus'], [
        'auth' => true,
        'features' => ['presence.status'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/presence/status', [PresenceController::class, 'getStatus'], [
        'auth' => true,
        'features' => ['presence.status'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/presence/statuses', [PresenceController::class, 'getStatuses'], [
        'auth' => true,
        'features' => ['presence.status'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/presence/typing', [PresenceController::class, 'setTyping'], [
        'auth' => true,
        'features' => ['presence.typing'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/presence/voice-recording', [PresenceController::class, 'setRecordingVoice'], [
        'auth' => true,
        'features' => ['presence.voice_recording'],
        'rate' => 'api',
    ]);

    // --- Privacy ---------------------------------------------------------
    $router->get('/api/v1/privacy', [PresenceController::class, 'privacyGet'], [
        'auth' => true,
        'features' => ['privacy.settings'],
        'rate' => 'api',
    ]);
    $router->patch('/api/v1/privacy', [PresenceController::class, 'privacyUpdate'], [
        'auth' => true,
        'features' => ['privacy.settings'],
        'rate' => 'chat',
    ]);
    $router->get('/api/v1/privacy/can/{targetUserId}/{kind}', [PresenceController::class, 'privacyCan'], [
        'auth' => true,
        'features' => ['privacy.settings'],
        'rate' => 'api',
    ]);
};
