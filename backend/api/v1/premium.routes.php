<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\PremiumController;

return function (Router $router): void {
    // --- The price of a piece of content ----------------------------------
    $router->put('/api/v1/premium/items/{type}/{refId}', [PremiumController::class, 'setPrice'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'wallet',
    ]);
    $router->delete('/api/v1/premium/items/{type}/{refId}', [PremiumController::class, 'removePrice'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'wallet',
    ]);
    $router->get('/api/v1/premium/items/{type}/{refId}', [PremiumController::class, 'priceInfo'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/premium/items/{type}/{refId}/unlock', [PremiumController::class, 'unlock'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'wallet',
    ]);

    // --- What the viewer bought -------------------------------------------
    $router->get('/api/v1/premium/unlocks', [PremiumController::class, 'unlocks'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'api',
    ]);

    // --- The creator side --------------------------------------------------
    $router->get('/api/v1/premium/creator/analytics', [PremiumController::class, 'creatorAnalytics'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'api',
    ]);
    $router->get('/api/v1/premium/breakdown', [PremiumController::class, 'breakdown'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'api',
    ]);

    // --- The guarded media delivery ----------------------------------------
    // Locked content is never served by a direct URL: this endpoint asks
    // PremiumService before a single byte is streamed.
    $router->get('/api/v1/premium/media/{mediaId}', [PremiumController::class, 'media'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'premium.content'],
        'rate' => 'media',
    ]);
};
