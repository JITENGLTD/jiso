<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AuthController;

return function (Router $router): void {
    // --- Session -----------------------------------------------------
    $router->post('/api/v1/auth/register', [AuthController::class, 'register'], ['rate' => 'register']);
    $router->post('/api/v1/auth/login', [AuthController::class, 'login'], ['rate' => 'login']);
    $router->post('/api/v1/auth/refresh', [AuthController::class, 'refresh'], ['rate' => 'auth']);
    $router->post('/api/v1/auth/logout', [AuthController::class, 'logout'], ['auth' => true, 'rate' => 'auth']);
    $router->post('/api/v1/auth/logout-all', [AuthController::class, 'logoutAll'], ['auth' => true, 'rate' => 'auth']);

    // --- Current user ------------------------------------------------
    $router->get('/api/v1/auth/me', [AuthController::class, 'me'], ['auth' => true]);
    $router->get('/api/v1/auth/features', [AuthController::class, 'features'], ['auth' => true]);
    $router->post('/api/v1/auth/terms/accept', [AuthController::class, 'acceptTerms'], ['auth' => true]);

    // --- Passwords ----------------------------------------------------
    $router->post('/api/v1/auth/password/forgot', [AuthController::class, 'forgotPassword'], ['rate' => 'password_reset']);
    $router->post('/api/v1/auth/password/reset', [AuthController::class, 'resetPassword'], ['rate' => 'password_reset']);
    $router->post('/api/v1/auth/password/change', [AuthController::class, 'changePassword'], ['auth' => true, 'rate' => 'auth']);

    // --- Email verification --------------------------------------------
    $router->post('/api/v1/auth/email/verify', [AuthController::class, 'verifyEmail'], ['rate' => 'verification_code']);
    $router->post('/api/v1/auth/email/resend', [AuthController::class, 'resendVerification'], ['rate' => 'verification_code']);
};
