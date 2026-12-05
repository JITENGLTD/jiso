<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\RbacController;

/**
 * RBAC + Jurisdiction API routes.
 *
 * All routes require authentication. Fine-grained permission checks are
 * enforced either at the route level (perms option) or inside the controller.
 */
return function (Router $router): void {
    $router->group([
        'auth' => true,
        'rate' => 'api',
    ], static function (Router $router): void {
        // --- Roles ---------------------------------------------------------
        $router->get('/api/v1/rbac/roles',    [RbacController::class, 'roles']);
        $router->post('/api/v1/rbac/roles',   [RbacController::class, 'createRole']);

        // --- Permissions ---------------------------------------------------
        $router->get('/api/v1/rbac/permissions', [RbacController::class, 'permissions']);
        $router->post('/api/v1/rbac/permissions', [RbacController::class, 'createPermission']);
        $router->post('/api/v1/rbac/roles/{roleKey}/permissions/{permKey}',
            [RbacController::class, 'assignPermission']);

        // --- Jurisdictions -------------------------------------------------
        $router->get('/api/v1/rbac/states',                    [RbacController::class, 'states']);
        $router->get('/api/v1/rbac/states/{code}/lgas',        [RbacController::class, 'lgas']);
        $router->get('/api/v1/rbac/lgas/{lgaId}/wards',        [RbacController::class, 'wards']);
        $router->post('/api/v1/rbac/states',                   [RbacController::class, 'createState']);
        $router->post('/api/v1/rbac/lgas',                     [RbacController::class, 'createLga']);
        $router->post('/api/v1/rbac/wards',                    [RbacController::class, 'createWard']);

        // --- Ward path -----------------------------------------------------
        $router->get('/api/v1/rbac/wards/{wardId}/path',       [RbacController::class, 'wardPath']);

        // --- User jurisdiction ---------------------------------------------
        $router->get('/api/v1/rbac/users/{userId}/jurisdiction',   [RbacController::class, 'userJurisdiction']);
        $router->post('/api/v1/rbac/users/{userId}/jurisdiction',  [RbacController::class, 'setUserJurisdiction']);

        // --- User roles ----------------------------------------------------
        $router->get('/api/v1/rbac/users/{userId}/roles',          [RbacController::class, 'userRoles']);
        $router->post('/api/v1/rbac/users/{userId}/roles',         [RbacController::class, 'assignUserRole']);
        $router->delete('/api/v1/rbac/users/{userId}/roles/{roleKey}', [RbacController::class, 'removeUserRole']);

        // --- Self ----------------------------------------------------------
        $router->get('/api/v1/rbac/my-permissions', [RbacController::class, 'myPermissions']);
        $router->get('/api/v1/rbac/my-jurisdiction', [RbacController::class, 'myJurisdiction']);
        $router->get('/api/v1/rbac/users-in-jurisdiction', [RbacController::class, 'usersInJurisdiction']);

        // --- Geographic Areas (recursive hierarchy) ------------------------
        $router->get('/api/v1/rbac/geographic-areas',                    [RbacController::class, 'geographicAreas']);
        $router->get('/api/v1/rbac/geographic-areas/{id}',               [RbacController::class, 'geographicArea']);
        $router->post('/api/v1/rbac/geographic-areas',                   [RbacController::class, 'createGeographicArea']);
        $router->post('/api/v1/rbac/geographic-areas/{id}/deactivate',   [RbacController::class, 'deactivateGeographicArea']);

        // --- Community Units -----------------------------------------------
        $router->get('/api/v1/rbac/community-units',                     [RbacController::class, 'communityUnits']);
        $router->get('/api/v1/rbac/community-units/{id}',                [RbacController::class, 'communityUnit']);
        $router->post('/api/v1/rbac/community-units',                    [RbacController::class, 'requestCommunityUnit']);
        $router->get('/api/v1/rbac/community-units/types',               [RbacController::class, 'communityUnitTypes']);
        $router->post('/api/v1/rbac/community-units/{id}/review',        [RbacController::class, 'reviewCommunityUnit']);

        // --- Relocations ---------------------------------------------------
        $router->post('/api/v1/rbac/relocations',                        [RbacController::class, 'requestRelocation']);
        $router->get('/api/v1/rbac/relocations',                         [RbacController::class, 'listRelocations']);
        $router->get('/api/v1/rbac/relocations/{id}',                    [RbacController::class, 'getRelocation']);
        $router->post('/api/v1/rbac/relocations/{id}/review',            [RbacController::class, 'reviewRelocation']);
        $router->post('/api/v1/rbac/relocations/{id}/cancel',            [RbacController::class, 'cancelRelocation']);
        $router->get('/api/v1/rbac/relocations/current',                 [RbacController::class, 'currentRelocation']);
        $router->get('/api/v1/rbac/relocations/history',                 [RbacController::class, 'relocationHistory']);

        // --- Disputes ------------------------------------------------------
        $router->post('/api/v1/rbac/disputes',                      [RbacController::class, 'fileDispute']);
        $router->get('/api/v1/rbac/disputes',                       [RbacController::class, 'listDisputes']);
        $router->get('/api/v1/rbac/disputes/{id}',                  [RbacController::class, 'getDispute']);
        $router->post('/api/v1/rbac/disputes/{id}/review',          [RbacController::class, 'reviewDispute']);
        $router->post('/api/v1/rbac/disputes/{id}/resolve',         [RbacController::class, 'resolveDispute']);
        $router->post('/api/v1/rbac/disputes/{id}/reject',          [RbacController::class, 'rejectDispute']);
        $router->post('/api/v1/rbac/disputes/{id}/escalate',        [RbacController::class, 'escalateDispute']);
        $router->get('/api/v1/rbac/disputes/{id}/escalations',      [RbacController::class, 'disputeEscalations']);

        // --- Sanctions -----------------------------------------------------
        $router->post('/api/v1/rbac/sanctions',                     [RbacController::class, 'applySanction']);
        $router->post('/api/v1/rbac/sanctions/{id}/lift',           [RbacController::class, 'liftSanction']);
        $router->get('/api/v1/rbac/users/{userId}/sanctions',       [RbacController::class, 'userSanctions']);

        // --- Groups / Subgroups -------------------------------------------
        $router->post('/api/v1/rbac/groups',                        [RbacController::class, 'createGroup']);
        $router->get('/api/v1/rbac/groups/{id}',                    [RbacController::class, 'getGroup']);
        $router->get('/api/v1/rbac/groups/{id}/members',            [RbacController::class, 'groupMembers']);
        $router->post('/api/v1/rbac/groups/{id}/moderators',        [RbacController::class, 'setGroupModerator']);
        $router->post('/api/v1/rbac/groups/{id}/subgroups',         [RbacController::class, 'createSubgroup']);
        $router->post('/api/v1/rbac/subgroups/{id}/members',        [RbacController::class, 'addSubgroupMember']);
        $router->delete('/api/v1/rbac/subgroups/{id}/members/{userId}', [RbacController::class, 'removeSubgroupMember']);
    });
};
