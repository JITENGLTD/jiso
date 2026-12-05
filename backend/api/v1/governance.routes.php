<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\GovernanceController;

/**
 * Community governance.
 *
 * An election for the leaders of a state, an LGA or a ward. It is an
 * internal community process with no statutory status, and the code and
 * the interface say so wherever it matters.
 */
return function (Router $router): void {
    $base = ['auth' => true, 'features' => ['governance.enabled']];

    /* -- the member -------------------------------------------------------- */
    $router->get('/api/v1/governance/elections', [GovernanceController::class, 'index'], $base + ['rate' => 'api']);
    $router->get('/api/v1/governance/elections/{id}', [GovernanceController::class, 'show'], $base + ['rate' => 'api']);
    $router->get('/api/v1/governance/elections/{id}/results', [GovernanceController::class, 'results'], $base + ['rate' => 'api']);
    $router->get('/api/v1/governance/elections/{id}/integrity', [GovernanceController::class, 'integrity'], $base + ['rate' => 'api']);

    $router->post('/api/v1/governance/elections/{id}/nominations', [GovernanceController::class, 'nominate'], $base + ['features' => ['governance.enabled', 'governance.nominations'], 'rate' => 'post']);
    $router->delete('/api/v1/governance/nominations/{candidateId}', [GovernanceController::class, 'withdraw'], $base + ['features' => ['governance.enabled', 'governance.nominations'], 'rate' => 'post']);
    $router->post('/api/v1/governance/elections/{id}/vote', [GovernanceController::class, 'vote'], $base + ['features' => ['governance.enabled', 'governance.voting'], 'rate' => 'post']);

    /* -- the administrator -------------------------------------------------- */
    $admin = ['auth' => true, 'features' => ['governance.enabled'], 'rate' => 'admin'];

    $router->get('/api/v1/governance/admin/elections', [GovernanceController::class, 'adminElections'], $admin + ['perms' => ['governance.elections.read']]);
    $router->post('/api/v1/governance/admin/elections', [GovernanceController::class, 'adminStoreElection'], $admin + ['perms' => ['governance.elections.write']]);
    $router->patch('/api/v1/governance/admin/elections/{id}', [GovernanceController::class, 'adminUpdateElection'], $admin + ['perms' => ['governance.elections.write']]);
    $router->delete('/api/v1/governance/admin/elections/{id}', [GovernanceController::class, 'adminDeleteElection'], $admin + ['perms' => ['governance.elections.write']]);

    $router->post('/api/v1/governance/admin/elections/{id}/positions', [GovernanceController::class, 'adminStorePosition'], $admin + ['perms' => ['governance.elections.write']]);
    $router->patch('/api/v1/governance/admin/elections/{id}/positions/{positionId}', [GovernanceController::class, 'adminUpdatePosition'], $admin + ['perms' => ['governance.elections.write']]);
    $router->delete('/api/v1/governance/admin/elections/{id}/positions/{positionId}', [GovernanceController::class, 'adminDeletePosition'], $admin + ['perms' => ['governance.elections.write']]);

    $router->post('/api/v1/governance/admin/elections/{id}/transition', [GovernanceController::class, 'adminTransition'], $admin + ['perms' => ['governance.elections.write']]);
    $router->post('/api/v1/governance/admin/candidates/{candidateId}/disqualify', [GovernanceController::class, 'adminDisqualify'], $admin + ['perms' => ['governance.candidates.review']]);
    $router->get('/api/v1/governance/admin/elections/{id}/ballots', [GovernanceController::class, 'adminBallots'], $admin + ['perms' => ['governance.elections.read']]);
};
