<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AdsController;

/**
 * The advertising module.
 *
 * Two products share this file and are kept apart on purpose: the direct
 * sale of a placement to a verified user, and the external network that
 * fills a placement and pays the platform. The money flows in opposite
 * directions, so they carry separate flags.
 */
return function (Router $router): void {
    $base = ['auth' => true, 'features' => ['ads.enabled']];

    /* -- what is on sale --------------------------------------------------- */
    $router->get('/api/v1/ads/placements', [AdsController::class, 'placements'], $base + ['rate' => 'api']);

    /* -- the campaigns of the buyer ---------------------------------------- */
    $router->get('/api/v1/ads/campaigns', [AdsController::class, 'campaigns'], $base + ['rate' => 'api']);
    $router->post('/api/v1/ads/campaigns', [AdsController::class, 'store'], $base + ['features' => ['ads.enabled', 'ads.self_serve'], 'rate' => 'post']);
    $router->get('/api/v1/ads/campaigns/{id}', [AdsController::class, 'show'], $base + ['rate' => 'api']);
    $router->post('/api/v1/ads/campaigns/{id}/action', [AdsController::class, 'action'], $base + ['rate' => 'post']);

    /* -- the delivery ------------------------------------------------------ */
    $router->get('/api/v1/ads/serve/{key}', [AdsController::class, 'serve'], [
        'auth' => false,
        'features' => ['ads.enabled'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/ads/serve/{key}/click', [AdsController::class, 'click'], [
        'auth' => false,
        'features' => ['ads.enabled'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/ads/conversions', [AdsController::class, 'conversion'], [
        'auth' => false,
        'features' => ['ads.enabled', 'ads.conversion_tracking'],
        'rate' => 'post',
    ]);

    /* -- the administrator -------------------------------------------------- */
    $admin = ['auth' => true, 'features' => ['ads.enabled'], 'rate' => 'admin'];

    $router->get('/api/v1/ads/admin/placements', [AdsController::class, 'adminPlacements'], $admin + ['perms' => ['ads.placements.read']]);
    $router->post('/api/v1/ads/admin/placements', [AdsController::class, 'adminStorePlacement'], $admin + ['perms' => ['ads.placements.write']]);
    $router->patch('/api/v1/ads/admin/placements/{id}', [AdsController::class, 'adminUpdatePlacement'], $admin + ['perms' => ['ads.placements.write']]);
    $router->delete('/api/v1/ads/admin/placements/{id}', [AdsController::class, 'adminDeletePlacement'], $admin + ['perms' => ['ads.placements.write']]);

    $router->get('/api/v1/ads/admin/campaigns', [AdsController::class, 'adminCampaigns'], $admin + ['perms' => ['ads.campaigns.read']]);
    $router->post('/api/v1/ads/admin/campaigns', [AdsController::class, 'adminStoreCampaign'], $admin + ['features' => ['ads.enabled', 'ads.admin_placement'], 'perms' => ['ads.campaigns.place']]);
    $router->post('/api/v1/ads/admin/campaigns/{id}/review', [AdsController::class, 'adminReviewCampaign'], $admin + ['perms' => ['ads.campaigns.review']]);

    $router->get('/api/v1/ads/admin/networks', [AdsController::class, 'adminNetworks'], $admin + ['features' => ['ads.enabled', 'ads.external_networks'], 'perms' => ['ads.networks.write']]);
    $router->post('/api/v1/ads/admin/networks', [AdsController::class, 'adminStoreNetwork'], $admin + ['features' => ['ads.enabled', 'ads.external_networks'], 'perms' => ['ads.networks.write']]);
    $router->patch('/api/v1/ads/admin/networks/{id}', [AdsController::class, 'adminUpdateNetwork'], $admin + ['features' => ['ads.enabled', 'ads.external_networks'], 'perms' => ['ads.networks.write']]);
    $router->delete('/api/v1/ads/admin/networks/{id}', [AdsController::class, 'adminDeleteNetwork'], $admin + ['features' => ['ads.enabled', 'ads.external_networks'], 'perms' => ['ads.networks.write']]);

    $router->get('/api/v1/ads/admin/revenue', [AdsController::class, 'adminRevenue'], $admin + ['perms' => ['ads.campaigns.read']]);
    $router->get('/api/v1/ads/admin/conversions', [AdsController::class, 'adminConversions'], $admin + ['perms' => ['ads.campaigns.read']]);
    $router->post('/api/v1/ads/admin/settle', [AdsController::class, 'adminSettle'], $admin + ['perms' => ['ads.campaigns.review']]);
};
