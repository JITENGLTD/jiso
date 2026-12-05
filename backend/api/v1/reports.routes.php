<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\ReportController;

/**
 * The user facing reporting API.
 *
 * The write endpoints are behind the `reports.enabled` feature flag so the
 * platform can switch the report button off in an emergency without
 * deploying new code.
 */
return function (Router $router): void {
    // The categories that power the report dialog.
    $router->get('/api/v1/report-categories', [ReportController::class, 'categories'], [
        'auth' => true,
        'features' => ['reports.enabled'],
        'rate' => 'api',
    ]);

    // File a report.
    $router->post('/api/v1/reports', [ReportController::class, 'create'], [
        'auth' => true,
        'features' => ['reports.enabled'],
        'rate' => 'report',
    ]);

    // The reports I filed myself.
    $router->get('/api/v1/reports/mine', [ReportController::class, 'mine'], [
        'auth' => true,
        'rate' => 'api',
    ]);

    // Appeal a decision.
    $router->post('/api/v1/appeals', [ReportController::class, 'createAppeal'], [
        'auth' => true,
        'features' => ['reports.enabled'],
        'rate' => 'report',
    ]);
};
