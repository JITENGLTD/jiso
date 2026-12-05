<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\VerificationController;

return function (Router $router): void {
    $router->post('/api/v1/verification/submit',   [VerificationController::class, 'submit'],    ['auth' => true, 'rate' => 'post', 'features' => ['verification.nin']]);
    $router->get('/api/v1/verification/status',    [VerificationController::class, 'status'],    ['auth' => true, 'rate' => 'api',  'features' => ['verification.nin']]);
    $router->post('/api/v1/verification/petition', [VerificationController::class, 'petition'],  ['auth' => true, 'rate' => 'post']);
    $router->get('/api/v1/verification/petition',  [VerificationController::class, 'myPetition'],['auth' => true, 'rate' => 'api']);
};
