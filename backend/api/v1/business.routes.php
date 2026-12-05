<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\BusinessController;

/**
 * The business module.
 *
 * A business profile is the shop-front a user owns. One profile comes free
 * with a verified account; every extra one needs an administrator grant AND
 * a wallet payment, which is why the slot routes carry their own flag.
 */
return function (Router $router): void {
    $base = ['auth' => true, 'features' => ['business.enabled']];

    /* -- the profiles of the signed-in account ---------------------------- */
    $router->get('/api/v1/business/profiles', [BusinessController::class, 'index'], $base + ['rate' => 'api']);
    $router->post('/api/v1/business/profiles', [BusinessController::class, 'store'], $base + ['rate' => 'post']);
    $router->get('/api/v1/business/profiles/{id}', [BusinessController::class, 'show'], $base + ['rate' => 'api']);
    $router->patch('/api/v1/business/profiles/{id}', [BusinessController::class, 'update'], $base + ['rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}', [BusinessController::class, 'destroy'], $base + ['rate' => 'post']);
    $router->post('/api/v1/business/profiles/{id}/submit', [BusinessController::class, 'submit'], $base + ['rate' => 'post']);

    /* -- the catalogue ----------------------------------------------------- */
    $router->get('/api/v1/business/profiles/{id}/catalogue', [BusinessController::class, 'catalogue'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/catalogue', [BusinessController::class, 'addCatalogueItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/catalogue/{productId}', [BusinessController::class, 'updateCatalogueItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/catalogue/{productId}', [BusinessController::class, 'deleteCatalogueItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);

    /* -- the portfolio ----------------------------------------------------- */
    $router->get('/api/v1/business/profiles/{id}/portfolio', [BusinessController::class, 'portfolio'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/portfolio', [BusinessController::class, 'addPortfolioItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/portfolio/{itemId}', [BusinessController::class, 'updatePortfolioItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/portfolio/{itemId}', [BusinessController::class, 'deletePortfolioItem'], $base + ['features' => ['business.enabled', 'business.catalog'], 'rate' => 'post']);

    /* -- the records ------------------------------------------------------- */
    $router->get('/api/v1/business/profiles/{id}/customers', [BusinessController::class, 'customers'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/customers', [BusinessController::class, 'addCustomer'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/customers/{customerId}', [BusinessController::class, 'updateCustomer'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/customers/{customerId}', [BusinessController::class, 'deleteCustomer'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);

    $router->get('/api/v1/business/profiles/{id}/staff', [BusinessController::class, 'staff'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/staff', [BusinessController::class, 'addStaff'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/staff/{staffId}', [BusinessController::class, 'updateStaff'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/staff/{staffId}', [BusinessController::class, 'deleteStaff'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);

    $router->get('/api/v1/business/profiles/{id}/projects', [BusinessController::class, 'projects'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/projects', [BusinessController::class, 'addProject'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/projects/{projectId}', [BusinessController::class, 'updateProject'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/projects/{projectId}', [BusinessController::class, 'deleteProject'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);

    $router->get('/api/v1/business/projects/{projectId}/tasks', [BusinessController::class, 'tasks'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'api']);
    $router->post('/api/v1/business/projects/{projectId}/tasks', [BusinessController::class, 'addTask'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->patch('/api/v1/business/projects/{projectId}/tasks/{taskId}', [BusinessController::class, 'updateTask'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->delete('/api/v1/business/projects/{projectId}/tasks/{taskId}', [BusinessController::class, 'deleteTask'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);

    $router->get('/api/v1/business/profiles/{id}/schedule', [BusinessController::class, 'schedule'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/schedule', [BusinessController::class, 'addAppointment'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->patch('/api/v1/business/profiles/{id}/schedule/{appointmentId}', [BusinessController::class, 'updateAppointment'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/schedule/{appointmentId}', [BusinessController::class, 'deleteAppointment'], $base + ['features' => ['business.enabled', 'business.records'], 'rate' => 'post']);

    /* -- the documents ----------------------------------------------------- */
    $router->get('/api/v1/business/profiles/{id}/documents', [BusinessController::class, 'documents'], $base + ['features' => ['business.enabled', 'business.documents'], 'rate' => 'api']);
    $router->post('/api/v1/business/profiles/{id}/documents', [BusinessController::class, 'addDocument'], $base + ['features' => ['business.enabled', 'business.documents'], 'rate' => 'post']);
    $router->get('/api/v1/business/profiles/{id}/documents/{documentId}', [BusinessController::class, 'showDocument'], $base + ['features' => ['business.enabled', 'business.documents'], 'rate' => 'api']);
    $router->patch('/api/v1/business/profiles/{id}/documents/{documentId}', [BusinessController::class, 'updateDocument'], $base + ['features' => ['business.enabled', 'business.documents'], 'rate' => 'post']);
    $router->delete('/api/v1/business/profiles/{id}/documents/{documentId}', [BusinessController::class, 'deleteDocument'], $base + ['features' => ['business.enabled', 'business.documents'], 'rate' => 'post']);
    $router->get('/api/v1/business/documents/{documentId}/pdf', [BusinessController::class, 'documentPdf'], $base + ['features' => ['business.enabled', 'business.pdf'], 'rate' => 'media']);

    /* -- the slots --------------------------------------------------------- */
    $router->get('/api/v1/business/slots', [BusinessController::class, 'slots'], $base + ['features' => ['business.enabled', 'business.extra_profiles'], 'rate' => 'api']);
    $router->post('/api/v1/business/slots/{id}/pay', [BusinessController::class, 'paySlot'], $base + ['features' => ['business.enabled', 'business.extra_profiles'], 'rate' => 'wallet']);

    /* -- the public page --------------------------------------------------- */
    $router->get('/api/v1/business/public/{slug}', [BusinessController::class, 'publicProfile'], [
        'auth' => false,
        'features' => ['business.enabled', 'business.public_page'],
        'rate' => 'api',
    ]);
    $router->post('/api/v1/business/profiles/{id}/message', [BusinessController::class, 'message'], $base + ['rate' => 'chat']);

    /* -- the administrator -------------------------------------------------- */
    $admin = ['auth' => true, 'features' => ['business.enabled'], 'rate' => 'admin'];

    $router->get('/api/v1/business/admin/profiles', [BusinessController::class, 'adminProfiles'], $admin + ['perms' => ['business.profiles.read']]);
    $router->post('/api/v1/business/admin/profiles/{id}/review', [BusinessController::class, 'adminReview'], $admin + ['perms' => ['business.profiles.review']]);
    $router->get('/api/v1/business/admin/slots', [BusinessController::class, 'adminSlots'], $admin + ['perms' => ['business.profiles.read']]);
    $router->post('/api/v1/business/admin/slots/grant', [BusinessController::class, 'adminGrantSlot'], $admin + ['perms' => ['business.slots.write']]);
    $router->post('/api/v1/business/admin/slots/{id}/revoke', [BusinessController::class, 'adminRevokeSlot'], $admin + ['perms' => ['business.slots.write']]);
};
