<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\HealthController;

/**
 * The health of the API.
 *
 * The endpoint is public: it is the answer to "is the site up", and a
 * monitor has to be able to ask it without an account. The summary holds no
 * secret. The detailed report needs the token of HEALTHCHECK_TOKEN.
 */
return function (Router $router): void {
    $router->get('/api/v1/health', [HealthController::class, 'show'], [
        'auth' => false,
        'rate' => 'health',
    ]);
};
