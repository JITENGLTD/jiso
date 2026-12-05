<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AdminController;

/**
 * The administration panel API.
 *
 * Every route below requires a signed-in administrator or moderator
 * ('roles'). The finer rights - who may change the settings, the feature
 * flags, the roles, the payouts or the legal pages - are checked inside
 * the controller, so a moderator can work the queue without being able to
 * change the rules of the platform.
 */
return function (Router $router): void {
    $router->group([
        'auth' => true,
        'roles' => ['super_admin', 'moderator'],
        'rate' => 'admin',
    ], static function (Router $router): void {
        // --- Dashboard -------------------------------------------------
        $router->get('/api/v1/admin/stats', [AdminController::class, 'stats']);

        // --- Users -----------------------------------------------------
        $router->get('/api/v1/admin/users', [AdminController::class, 'users']);
        $router->get('/api/v1/admin/users/{id}', [AdminController::class, 'userDetail']);
        $router->patch('/api/v1/admin/users/{id}', [AdminController::class, 'updateUser']);
        $router->delete('/api/v1/admin/users/{id}', [AdminController::class, 'deleteUser']);

        // --- Rooms and calls -------------------------------------------
        $router->get('/api/v1/admin/rooms', [AdminController::class, 'rooms']);
        $router->post('/api/v1/admin/rooms/{id}/end', [AdminController::class, 'endRoom']);
        $router->get('/api/v1/admin/calls', [AdminController::class, 'calls']);

        // --- Feature flags ---------------------------------------------
        $router->get('/api/v1/admin/flags', [AdminController::class, 'flags']);
        $router->post('/api/v1/admin/flags/{key}', [AdminController::class, 'setFlag']);
        $router->get('/api/v1/admin/flags/{key}/overrides', [AdminController::class, 'flagOverrides']);
        $router->post('/api/v1/admin/flags/{key}/overrides', [AdminController::class, 'addFlagOverride']);
        $router->delete('/api/v1/admin/flags/{key}/overrides/{userId}', [AdminController::class, 'deleteFlagOverride']);

        // --- Settings --------------------------------------------------
        $router->get('/api/v1/admin/settings', [AdminController::class, 'settings']);
        $router->put('/api/v1/admin/settings/{key}', [AdminController::class, 'setSetting']);
        $router->get('/api/v1/admin/settings/{key}/history', [AdminController::class, 'settingHistory']);
        $router->post('/api/v1/admin/settings/{key}/rollback', [AdminController::class, 'rollbackSetting']);

        // --- Reports and appeals ---------------------------------------
        $router->get('/api/v1/admin/reports', [AdminController::class, 'reports']);
        $router->get('/api/v1/admin/reports/{id}', [AdminController::class, 'report']);
        $router->post('/api/v1/admin/reports/{id}/actions', [AdminController::class, 'reportAction']);
        $router->post('/api/v1/admin/reports/{id}/resolve', [AdminController::class, 'resolveReport']);
        $router->get('/api/v1/admin/appeals', [AdminController::class, 'appeals']);
        $router->post('/api/v1/admin/appeals/{id}/review', [AdminController::class, 'reviewAppeal']);

        // --- Ownership disputes ----------------------------------------
        $router->get('/api/v1/admin/disputes', [AdminController::class, 'disputes']);
        $router->post('/api/v1/admin/disputes/{id}/resolve', [AdminController::class, 'resolveDispute']);

        // --- Content moderation ----------------------------------------
        $router->get('/api/v1/admin/posts', [AdminController::class, 'posts']);
        $router->delete('/api/v1/admin/posts/{id}', [AdminController::class, 'deletePost']);
        $router->get('/api/v1/admin/comments', [AdminController::class, 'comments']);
        $router->delete('/api/v1/admin/comments/{id}', [AdminController::class, 'deleteComment']);
        $router->get('/api/v1/admin/groups', [AdminController::class, 'groups']);
        $router->delete('/api/v1/admin/groups/{id}', [AdminController::class, 'deleteGroup']);

        // --- Payouts and wallets ---------------------------------------
        $router->get('/api/v1/admin/withdrawals', [AdminController::class, 'withdrawals']);
        $router->post('/api/v1/admin/withdrawals/{id}/review', [AdminController::class, 'reviewWithdrawal']);

        // The bank transfers that wait for a confirmation.
        $router->get('/api/v1/admin/payment-requests', [AdminController::class, 'paymentRequests']);
        $router->post('/api/v1/admin/payment-requests/{id}/review', [AdminController::class, 'reviewPaymentRequest']);

        // The books: what the platform received, what it earned and what it
        // paid out.
        $router->get('/api/v1/admin/accounting', [AdminController::class, 'accounting']);
        $router->get('/api/v1/admin/wallets', [AdminController::class, 'wallets']);
        $router->post('/api/v1/admin/wallets/{userId}/freeze', [AdminController::class, 'freezeWallet']);

        // --- Audit trail ------------------------------------------------
        $router->get('/api/v1/admin/audit-log', [AdminController::class, 'auditLog']);

        // --- Announcements ----------------------------------------------
        $router->post('/api/v1/admin/announcements', [AdminController::class, 'createAnnouncement']);
        $router->get('/api/v1/admin/announcements', [AdminController::class, 'announcements']);
        $router->delete('/api/v1/admin/announcements/{id}', [AdminController::class, 'deleteAnnouncement']);

        // --- Analytics and operations ----------------------------------
        $router->get('/api/v1/admin/analytics', [AdminController::class, 'analytics']);
        $router->get('/api/v1/admin/analytics/export', [AdminController::class, 'analyticsExport']);
        $router->get('/api/v1/admin/cron', [AdminController::class, 'cron']);

        // --- User flagging (super_admin only) --------------------------------
        $router->post('/api/v1/admin/users/{userId}/flag',    [AdminController::class, 'flagUser']);
        $router->post('/api/v1/admin/users/{userId}/unflag',  [AdminController::class, 'unflagUser']);

        // --- Flag petitions (super_admin + moderator) ------------------------
        $router->get('/api/v1/admin/petitions',               [AdminController::class, 'listPetitions']);
        $router->post('/api/v1/admin/petitions/{id}/approve', [AdminController::class, 'approvePetition']);
        $router->post('/api/v1/admin/petitions/{id}/reject',  [AdminController::class, 'rejectPetition']);

        // --- Verification statistics (read-only, no personal data) ----------
        $router->get('/api/v1/admin/verifications/stats',     [AdminController::class, 'verificationStats']);

        // --- The emergency service ------------------------------------------
        // How the platform answered, the verification of the responders, the
        // brake on one member and the directory of the working numbers.
        $router->get('/api/v1/admin/emergency/report',              [AdminController::class, 'emergencyReport']);
        $router->post('/api/v1/admin/emergency/volunteers/{id}/verify', [AdminController::class, 'verifyVolunteer']);
        $router->post('/api/v1/admin/emergency/restrictions',       [AdminController::class, 'emergencyRestriction']);
        $router->post('/api/v1/admin/emergency/directory',          [AdminController::class, 'createDirectoryEntry']);
        $router->patch('/api/v1/admin/emergency/directory/{id}',    [AdminController::class, 'updateDirectoryEntry']);
        $router->delete('/api/v1/admin/emergency/directory/{id}',   [AdminController::class, 'deleteDirectoryEntry']);
    });
};
