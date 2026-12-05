<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Admin\AnalyticsService;
use App\Domain\Admin\AnnouncementService;
use App\Domain\Admin\FeatureFlagService;
use App\Domain\Admin\ModerationService;
use App\Domain\Admin\ReportService;
use App\Domain\Admin\UserAdminService;
use App\Domain\Emergency\EmergencyService;
use App\Domain\Verification\PetitionService;
use App\Domain\Wallet\AccountingService;
use App\Domain\Wallet\BankPaymentService;
use App\Domain\Verification\VerificationService;

/**
 * The administration panel API.
 *
 * Every route in api/v1/admin.routes.php carries the role option
 * ['super_admin', 'moderator']. The finer grained rights are checked here:
 * a moderator may work the report queue and moderate content, but only a
 * super administrator may change settings, feature flags, roles, payouts or
 * the legal pages.
 */
final class AdminController extends Controller
{
    /**
     * The permission matrix.
     *
     * "*" means every permission. Moderators deliberately have no settings,
     * flags, role, payout or legal rights - those change the rules of the
     * whole platform.
     *
     * @var array<string,string[]>
     */
    private const PERMISSIONS = [
        'super_admin' => ['*'],
        'moderator' => [
            'dashboard.read',
            'users.read',
            'rooms.read',
            'rooms.end',
            'calls.read',
            'reports.read',
            'reports.action',
            'appeals.read',
            'appeals.review',
            'content.read',
            'content.moderate',
            'audit.read',
            'petitions.review',
        ],
    ];

    /**
     * Fail when the signed-in role does not hold the permission.
     */
    private function requirePermission(string $permission): void
    {
        $allowed = self::PERMISSIONS[Auth::role()] ?? [];
        if (!in_array('*', $allowed, true) && !in_array($permission, $allowed, true)) {
            throw HttpException::forbidden('Your role does not allow this action.', [
                'permission' => $permission,
                'role' => Auth::role(),
            ]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Dashboard                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/stats
     */
    public function stats(Request $request): array
    {
        $this->requirePermission('dashboard.read');

        $headline = AnalyticsService::headline();

        return [
            'headline' => $headline,
            'open_reports' => $headline['open_reports'],
            'child_safety_reports' => (int) Db::val(
                'SELECT COUNT(*) FROM (SELECT r.`id` FROM `reports` r JOIN `report_categories` c ON c.`id` = r.`category_id`
                 WHERE c.`cat_key` = ? AND r.`status` IN (?, ?) LIMIT 1000) t',
                [ReportService::CATEGORY_CHILD_SAFETY, 'open', 'in_review'],
                0
            ),
            'pending_appeals' => (int) Db::count('appeals', '`status` = ?', ['pending']),
            'open_disputes' => (int) Db::count('disputes', '`status` = ?', ['open']),
            'pending_withdrawals' => (int) Db::count('withdrawals', '`status` = ?', ['pending']),
            'suspended_accounts' => (int) Db::count('users', '`status` = ? AND `deleted_at` IS NULL', ['suspended']),
            'banned_accounts' => (int) Db::count('users', '`status` = ? AND `deleted_at` IS NULL', ['banned']),
            'generated_at' => Db::now(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Users                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/users
     */
    public function users(Request $request): array
    {
        $this->requirePermission('users.read');
        $page = $this->pagination($request, 25, 100);

        $result = UserAdminService::search([
            'q' => (string) $request->query('q', ''),
            'status' => (string) $request->query('status', ''),
            'role' => (string) $request->query('role', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * GET /api/v1/admin/users/{id}
     *
     * Named userDetail and not user(): the base controller already has a
     * user() helper for the signed-in account.
     */
    public function userDetail(Request $request, array $params): array
    {
        $this->requirePermission('users.read');
        return UserAdminService::detail((int) $params['id']);
    }

    /**
     * PATCH /api/v1/admin/users/{id}
     */
    public function updateUser(Request $request, array $params): array
    {
        $userId = (int) $params['id'];
        $data = $this->validate($request, [
            'status' => 'nullable|string|in:active,suspended,banned',
            'role' => 'nullable|string|in:user,moderator,super_admin',
            'note' => 'nullable|string|max:1000',
        ]);

        $note = trim((string) ($data['note'] ?? ''));
        $actorId = $this->userId();
        $changes = [];

        if (isset($data['status']) && $data['status'] !== '') {
            $this->requirePermission('users.status');
            $changes['status'] = UserAdminService::updateStatus($userId, (string) $data['status'], $actorId, $note);
        }

        if (isset($data['role']) && $data['role'] !== '') {
            $this->requirePermission('users.role');
            $changes['role'] = UserAdminService::updateRole($userId, (string) $data['role'], $actorId, $note);
        }

        if ($changes === []) {
            throw HttpException::validation(['status' => 'Send a new status or a new role.']);
        }

        return ['id' => $userId, 'changes' => $changes];
    }

    /**
     * DELETE /api/v1/admin/users/{id}
     */
    public function deleteUser(Request $request, array $params): array
    {
        $this->requirePermission('users.delete');
        $note = trim((string) $request->input('note', ''));

        return UserAdminService::softDelete((int) $params['id'], $this->userId(), $note);
    }

    /* ------------------------------------------------------------------ */
    /* Rooms and calls                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/rooms
     */
    public function rooms(Request $request): array
    {
        $this->requirePermission('rooms.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::rooms([
            'status' => (string) $request->query('status', ''),
            'owner_id' => (string) $request->query('owner_id', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/rooms/{id}/end
     */
    public function endRoom(Request $request, array $params): array
    {
        $this->requirePermission('rooms.end');
        return ModerationService::endRoom((int) $params['id'], $this->userId());
    }

    /**
     * GET /api/v1/admin/calls
     */
    public function calls(Request $request): array
    {
        $this->requirePermission('calls.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::calls([
            'status' => (string) $request->query('status', ''),
            'caller_id' => (string) $request->query('caller_id', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /* ------------------------------------------------------------------ */
    /* Feature flags                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/flags
     */
    public function flags(Request $request): array
    {
        $this->requirePermission('flags.read');
        return ['flags' => FeatureFlagService::list()];
    }

    /**
     * POST /api/v1/admin/flags/{key}
     */
    public function setFlag(Request $request, array $params): array
    {
        $this->requirePermission('flags.write');

        $key = (string) $params['key'];
        $data = $this->validate($request, [
            'mode' => 'required|string|in:off,on,allowlist',
            'allow_user_ids' => 'nullable|array',
            'allow_group_ids' => 'nullable|array',
        ]);

        FeatureFlagService::setMode(
            $key,
            (string) $data['mode'],
            (array) ($data['allow_user_ids'] ?? []),
            (array) ($data['allow_group_ids'] ?? []),
            $this->userId()
        );

        return [
            'key' => $key,
            'mode' => (string) $data['mode'],
            'allow_user_ids' => array_map('intval', (array) ($data['allow_user_ids'] ?? [])),
            'allow_group_ids' => array_map('intval', (array) ($data['allow_group_ids'] ?? [])),
            'resolved' => Settings::resolveFlag($key, null),
        ];
    }

    /**
     * GET /api/v1/admin/flags/{key}/overrides
     */
    public function flagOverrides(Request $request, array $params): array
    {
        $this->requirePermission('flags.read');
        $page = $this->pagination($request, 25, 100);

        $result = FeatureFlagService::overrides((string) $params['key'], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/flags/{key}/overrides
     */
    public function addFlagOverride(Request $request, array $params): array
    {
        $this->requirePermission('flags.write');

        $key = (string) $params['key'];
        $data = $this->validate($request, [
            'user_id' => 'required|int',
            'mode' => 'required|string|in:grant,revoke,value',
            'value' => 'nullable',
        ]);

        FeatureFlagService::setOverride(
            (int) $data['user_id'],
            $key,
            (string) $data['mode'],
            $data['value'] ?? null,
            $this->userId()
        );

        return [
            'key' => $key,
            'user_id' => (int) $data['user_id'],
            'mode' => (string) $data['mode'],
            'value' => $data['value'] ?? null,
            'resolved' => Settings::resolveFlag($key, (int) $data['user_id']),
        ];
    }

    /**
     * DELETE /api/v1/admin/flags/{key}/overrides/{userId}
     */
    public function deleteFlagOverride(Request $request, array $params): array
    {
        $this->requirePermission('flags.write');

        $key = (string) $params['key'];
        $userId = (int) $params['userId'];

        FeatureFlagService::removeOverride($userId, $key, $this->userId());

        return [
            'key' => $key,
            'user_id' => $userId,
            'removed' => true,
            'resolved' => Settings::resolveFlag($key, $userId),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Settings                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/settings
     */
    public function settings(Request $request): array
    {
        $this->requirePermission('settings.read');

        $all = Settings::allSettings();
        $out = [];
        foreach ($all as $key => $setting) {
            $out[] = [
                'key' => $key,
                'label' => (string) ($setting['label'] ?? $key),
                'description' => (string) ($setting['description'] ?? ''),
                'category' => (string) ($setting['category'] ?? 'general'),
                'value_type' => (string) ($setting['value_type'] ?? 'string'),
                'value' => $setting['value'] ?? null,
                'default_value' => $setting['default_value'] ?? null,
                'scope' => (string) ($setting['scope'] ?? 'global'),
                'min_value' => $setting['min_value'] ?? null,
                'max_value' => $setting['max_value'] ?? null,
                'is_secret' => (bool) ($setting['is_secret'] ?? false),
                'version' => (int) ($setting['version'] ?? 1),
                'updated_at' => $setting['updated_at'] ?? null,
                'updated_by' => $setting['updated_by'] === null ? null : (int) $setting['updated_by'],
            ];
        }

        return ['settings' => $out, 'version' => Settings::version()];
    }

    /**
     * PUT /api/v1/admin/settings/{key}
     */
    public function setSetting(Request $request, array $params): array
    {
        $this->requirePermission('settings.write');

        $key = (string) $params['key'];
        $data = $this->validate($request, [
            'value' => 'required',
            'reason' => 'nullable|string|max:500',
        ]);

        $reason = trim((string) ($data['reason'] ?? ''));

        Settings::setSetting($key, $data['value'], null, null, $this->userId(), $reason);

        $setting = Settings::allSettings()[$key] ?? null;

        return [
            'key' => $key,
            'value' => $setting['value'] ?? null,
            'version' => (int) ($setting['version'] ?? 1),
            'reason' => $reason,
            'updated_at' => Db::now(),
        ];
    }

    /**
     * GET /api/v1/admin/settings/{key}/history
     */
    public function settingHistory(Request $request, array $params): array
    {
        $this->requirePermission('settings.read');
        $page = $this->pagination($request, 25, 100);

        $key = (string) $params['key'];
        $total = (int) Db::count('settings_history', '`setting_key` = ?', [$key]);

        $rows = Db::all(
            'SELECT h.*, u.`username` AS `changed_by_username`
             FROM `settings_history` h
             LEFT JOIN `users` u ON u.`id` = h.`changed_by`
             WHERE h.`setting_key` = ?
             ORDER BY h.`id` DESC LIMIT ? OFFSET ?',
            [$key, $page['limit'], $page['offset']]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'setting_key' => (string) $row['setting_key'],
                'old_value' => $row['old_value'],
                'new_value' => $row['new_value'],
                'reason' => $row['reason'] ?? null,
                'changed_by' => $row['changed_by'] === null ? null : (int) $row['changed_by'],
                'changed_by_username' => $row['changed_by_username'] ?? null,
                'changed_at' => $row['changed_at'] ?? null,
            ];
        }

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/settings/{key}/rollback
     */
    public function rollbackSetting(Request $request, array $params): array
    {
        $this->requirePermission('settings.write');

        $key = (string) $params['key'];
        $data = $this->validate($request, [
            'history_id' => 'required|int',
        ]);

        Settings::rollbackSetting($key, (int) $data['history_id'], $this->userId());

        $setting = Settings::allSettings()[$key] ?? null;

        return [
            'key' => $key,
            'rolled_back_to' => (int) $data['history_id'],
            'value' => $setting['value'] ?? null,
            'version' => (int) ($setting['version'] ?? 1),
            'updated_at' => Db::now(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Reports and appeals                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/reports
     */
    public function reports(Request $request): array
    {
        $this->requirePermission('reports.read');
        $page = $this->pagination($request, 25, 100);

        $result = ReportService::queue([
            'status' => (string) $request->query('status', ''),
            'priority' => (string) $request->query('priority', ''),
            'category' => (string) $request->query('category', ''),
            'target_type' => (string) $request->query('target_type', ''),
            'assigned_to' => (string) $request->query('assigned_to', ''),
            'q' => (string) $request->query('q', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * GET /api/v1/admin/reports/{id}
     */
    public function report(Request $request, array $params): array
    {
        $this->requirePermission('reports.read');
        return ReportService::find((int) $params['id']);
    }

    /**
     * POST /api/v1/admin/reports/{id}/actions
     */
    public function reportAction(Request $request, array $params): array
    {
        $this->requirePermission('reports.action');

        $data = $this->validate($request, [
            'action' => 'required|string|in:' . implode(',', ReportService::ACTIONS),
            'detail' => 'nullable|string|max:1000',
        ]);

        $action = (string) $data['action'];
        $detail = trim((string) ($data['detail'] ?? ''));

        // A moderator may warn, mute, restrict and remove content, but only
        // a super administrator may suspend, ban or freeze a wallet.
        if (Auth::role() !== 'super_admin' && !in_array($action, ReportService::MODERATOR_ACTIONS, true)) {
            throw HttpException::forbidden('Only a super administrator may apply this action.', [
                'action' => $action,
                'role' => Auth::role(),
            ]);
        }

        return ReportService::applyAction((int) $params['id'], $action, $detail, $this->userId());
    }

    /**
     * POST /api/v1/admin/reports/{id}/resolve
     */
    public function resolveReport(Request $request, array $params): array
    {
        $this->requirePermission('reports.action');

        $data = $this->validate($request, [
            'resolution' => 'required|string|max:2000',
        ]);

        return ReportService::resolve((int) $params['id'], (string) $data['resolution'], $this->userId());
    }

    /**
     * GET /api/v1/admin/appeals
     */
    public function appeals(Request $request): array
    {
        $this->requirePermission('appeals.read');
        $page = $this->pagination($request, 25, 100);

        $result = ReportService::appeals(
            $page['limit'],
            $page['offset'],
            (string) $request->query('status', '')
        );

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/appeals/{id}/review
     */
    public function reviewAppeal(Request $request, array $params): array
    {
        $this->requirePermission('appeals.review');

        $data = $this->validate($request, [
            'status' => 'required|string|in:approved,rejected,pending',
            'resolution' => 'nullable|string|max:2000',
        ]);

        return ReportService::reviewAppeal(
            (int) $params['id'],
            (string) $data['status'],
            trim((string) ($data['resolution'] ?? '')),
            $this->userId()
        );
    }

    /* ------------------------------------------------------------------ */
    /* Disputes                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/disputes
     */
    public function disputes(Request $request): array
    {
        $this->requirePermission('disputes.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::disputes([
            'status' => (string) $request->query('status', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/disputes/{id}/resolve
     */
    public function resolveDispute(Request $request, array $params): array
    {
        $this->requirePermission('disputes.resolve');

        $data = $this->validate($request, [
            'action' => 'required|string|in:transfer,reject',
            'new_owner_id' => 'nullable|int',
            'note' => 'nullable|string|max:1000',
        ]);

        $newOwnerId = isset($data['new_owner_id']) && is_numeric($data['new_owner_id'])
            ? (int) $data['new_owner_id']
            : null;

        return ModerationService::resolveDispute(
            (int) $params['id'],
            (string) $data['action'],
            $newOwnerId,
            trim((string) ($data['note'] ?? '')),
            $this->userId()
        );
    }

    /* ------------------------------------------------------------------ */
    /* Content moderation                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/posts
     */
    public function posts(Request $request): array
    {
        $this->requirePermission('content.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::posts([
            'q' => (string) $request->query('q', ''),
            'author_id' => (string) $request->query('author_id', ''),
            'visibility' => (string) $request->query('visibility', ''),
            'deleted' => (string) $request->query('deleted', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * DELETE /api/v1/admin/posts/{id}
     */
    public function deletePost(Request $request, array $params): array
    {
        $this->requirePermission('content.moderate');
        return ModerationService::deletePost((int) $params['id'], $this->userId());
    }

    /**
     * GET /api/v1/admin/comments
     */
    public function comments(Request $request): array
    {
        $this->requirePermission('content.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::comments([
            'q' => (string) $request->query('q', ''),
            'author_id' => (string) $request->query('author_id', ''),
            'post_id' => (string) $request->query('post_id', ''),
            'deleted' => (string) $request->query('deleted', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * DELETE /api/v1/admin/comments/{id}
     */
    public function deleteComment(Request $request, array $params): array
    {
        $this->requirePermission('content.moderate');
        return ModerationService::deleteComment((int) $params['id'], $this->userId());
    }

    /**
     * GET /api/v1/admin/groups
     */
    public function groups(Request $request): array
    {
        $this->requirePermission('content.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::groups([
            'q' => (string) $request->query('q', ''),
            'owner_id' => (string) $request->query('owner_id', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * DELETE /api/v1/admin/groups/{id}
     */
    public function deleteGroup(Request $request, array $params): array
    {
        $this->requirePermission('content.moderate');
        $note = trim((string) $request->input('note', ''));

        return ModerationService::deleteGroup((int) $params['id'], $this->userId(), $note);
    }

    /* ------------------------------------------------------------------ */
    /* Money                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/withdrawals
     */
    public function withdrawals(Request $request): array
    {
        $this->requirePermission('withdrawals.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::withdrawals([
            'status' => (string) $request->query('status', ''),
            'user_id' => (string) $request->query('user_id', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/withdrawals/{id}/review
     */
    public function reviewWithdrawal(Request $request, array $params): array
    {
        $this->requirePermission('withdrawals.review');

        $data = $this->validate($request, [
            'action' => 'required|string|in:approve,reject',
            'note' => 'nullable|string|max:1000',
            // How much was paid out, in the small units of the currency. The
            // administrator writes down what the bank actually sent, so the
            // books of the platform balance in both currencies.
            'paid_minor' => 'nullable|integer|min:0',
            'currency' => 'nullable|string|max:8',
        ]);

        return ModerationService::reviewWithdrawal(
            (int) $params['id'],
            (string) $data['action'],
            trim((string) ($data['note'] ?? '')),
            $this->userId(),
            (int) ($data['paid_minor'] ?? 0),
            strtoupper(trim((string) ($data['currency'] ?? 'NGN'))) ?: 'NGN'
        );
    }

    /**
     * GET /api/v1/admin/payment-requests - the bank transfers that wait for
     * a decision.
     */
    public function paymentRequests(Request $request): array
    {
        $this->requirePermission('payments.review');
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $status = strtolower(trim((string) $request->input('status', BankPaymentService::STATUS_PENDING)));
        if (!in_array($status, [BankPaymentService::STATUS_PENDING, BankPaymentService::STATUS_APPROVED, BankPaymentService::STATUS_REJECTED], true)) {
            $status = BankPaymentService::STATUS_PENDING;
        }

        $result = BankPaymentService::queue($limit, $offset, $status);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/admin/payment-requests/{id}/review - confirm or refuse a
     * bank transfer.
     */
    public function reviewPaymentRequest(Request $request, array $params): array
    {
        $this->requirePermission('payments.review');

        $data = $this->validate($request, [
            'action' => 'required|string|in:approve,reject',
            'note'   => 'nullable|string|max:500',
        ]);

        $result = BankPaymentService::review(
            (int) ($params['id'] ?? 0),
            (string) $data['action'],
            trim((string) ($data['note'] ?? '')),
            $this->userId()
        );

        return ['payment_request' => $result];
    }

    /**
     * GET /api/v1/admin/accounting - the books of the platform.
     */
    public function accounting(Request $request): array
    {
        $this->requirePermission('wallet.read');

        $days = (int) $request->input('days', 30);

        return AccountingService::platformReport($days);
    }

    /**
     * GET /api/v1/admin/wallets
     */
    public function wallets(Request $request): array
    {
        $this->requirePermission('wallet.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::wallets([
            'frozen' => (string) $request->query('frozen', ''),
            'q' => (string) $request->query('q', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/wallets/{userId}/freeze
     */
    public function freezeWallet(Request $request, array $params): array
    {
        $this->requirePermission('wallet.freeze');

        $data = $this->validate($request, [
            'frozen' => 'required|bool',
            'reason' => 'nullable|string|max:255',
        ]);

        return ModerationService::freezeWallet(
            (int) $params['userId'],
            (bool) $data['frozen'],
            trim((string) ($data['reason'] ?? '')),
            $this->userId()
        );
    }

    /* ------------------------------------------------------------------ */
    /* Audit trail                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/audit-log
     */
    public function auditLog(Request $request): array
    {
        $this->requirePermission('audit.read');
        $page = $this->pagination($request, 25, 100);

        $result = ModerationService::auditLog([
            'action' => (string) $request->query('action', ''),
            'actor_id' => (string) $request->query('actor_id', ''),
            'target_type' => (string) $request->query('target_type', ''),
            'target_id' => (string) $request->query('target_id', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /* ------------------------------------------------------------------ */
    /* Announcements                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/admin/announcements
     */
    public function createAnnouncement(Request $request): array
    {
        $this->requirePermission('announcements.write');

        $data = $this->validate($request, [
            'title' => 'required|string|max:200',
            'body' => 'nullable|string|max:4000',
            'level' => 'nullable|string|in:info,warning,critical',
            'starts_at' => 'nullable|string|max:40',
            'ends_at' => 'nullable|string|max:40',
        ]);

        return AnnouncementService::create($data, $this->userId());
    }

    /**
     * GET /api/v1/admin/announcements
     */
    public function announcements(Request $request): array
    {
        $this->requirePermission('announcements.read');
        $page = $this->pagination($request, 25, 100);

        $result = AnnouncementService::list($page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * DELETE /api/v1/admin/announcements/{id}
     */
    public function deleteAnnouncement(Request $request, array $params): array
    {
        $this->requirePermission('announcements.write');
        return AnnouncementService::delete((int) $params['id'], $this->userId());
    }

    /* ------------------------------------------------------------------ */
    /* Analytics                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/analytics
     */
    public function analytics(Request $request): array
    {
        $this->requirePermission('analytics.read');

        return AnalyticsService::dashboard(
            (string) $request->query('from', ''),
            (string) $request->query('to', ''),
            $request->boolQuery('compare', true)
        );
    }

    /**
     * GET /api/v1/admin/analytics/export
     */
    public function analyticsExport(Request $request): RawResponse
    {
        $this->requirePermission('analytics.read');

        $format = strtolower((string) $request->query('format', 'csv'));
        if ($format !== 'csv') {
            throw HttpException::validation(['format' => 'Only csv is supported right now.']);
        }

        $rows = AnalyticsService::csvRows(
            (string) $request->query('from', ''),
            (string) $request->query('to', '')
        );

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw HttpException::internal('Unable to build the export.');
        }
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return new RawResponse($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="jiso-analytics-' . gmdate('Y-m-d') . '.csv"',
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Cron                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/cron
     */
    public function cron(Request $request): array
    {
        $this->requirePermission('cron.read');
        return ModerationService::cronStatus();
    }

    /* ------------------------------------------------------------------ */
    /* User flagging                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/admin/users/{userId}/flag
     * Super admin only.
     */
    public function flagUser(Request $request, array $params): array
    {
        if (Auth::role() !== 'super_admin') {
            throw HttpException::forbidden('Only a super administrator may flag users.');
        }

        $userId = (int) $params['userId'];
        $this->validate($request, [
            'reason' => 'nullable|string|max:500',
        ]);

        Db::update(
            'users',
            ['admin_flagged' => 1, 'admin_flagged_at' => Db::now(), 'admin_flagged_by' => $this->userId(), 'updated_at' => Db::now()],
            '`id` = ?',
            [$userId]
        );

        VerificationService::recomputeAndSave($userId);

        return ['flagged' => true];
    }

    /**
     * POST /api/v1/admin/users/{userId}/unflag
     * Super admin only.
     */
    public function unflagUser(Request $request, array $params): array
    {
        if (Auth::role() !== 'super_admin') {
            throw HttpException::forbidden('Only a super administrator may unflag users.');
        }

        $userId = (int) $params['userId'];

        Db::update(
            'users',
            ['admin_flagged' => 0, 'admin_flagged_at' => null, 'admin_flagged_by' => null, 'updated_at' => Db::now()],
            '`id` = ?',
            [$userId]
        );

        VerificationService::recomputeAndSave($userId);

        return ['unflagged' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Flag petitions                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/petitions
     */
    public function listPetitions(Request $request): array
    {
        $this->requirePermission('petitions.review');

        $page    = $this->pagination($request, 25, 100);
        $filters = ['status' => (string) $request->query('status', 'pending')];

        $items = PetitionService::list($filters, $page['limit'], $page['offset']);

        return $this->collection($items, count($items), $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/admin/petitions/{id}/approve
     */
    public function approvePetition(Request $request, array $params): array
    {
        $this->requirePermission('petitions.review');

        $data = $this->validate($request, [
            'note' => 'nullable|string|max:500',
        ]);

        PetitionService::approve((int) $params['id'], $this->userId(), (string) ($data['note'] ?? ''));

        return ['approved' => true];
    }

    /**
     * POST /api/v1/admin/petitions/{id}/reject
     */
    public function rejectPetition(Request $request, array $params): array
    {
        $this->requirePermission('petitions.review');

        $data = $this->validate($request, [
            'note' => 'nullable|string|max:500',
        ]);

        PetitionService::reject((int) $params['id'], $this->userId(), (string) ($data['note'] ?? ''));

        return ['rejected' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Verification statistics                                             */
    /* ------------------------------------------------------------------ */

    /* ------------------------------------------------------------------ */
    /* The emergency service                                               */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/admin/emergency/report - how the platform answered.
     */
    public function emergencyReport(Request $request): array
    {
        $this->requirePermission('dashboard.read');

        $days = (int) $request->intQuery('days', 30);

        return EmergencyService::adminReport($days);
    }

    /**
     * POST /api/v1/admin/emergency/volunteers/{id}/verify - the
     * administrator verifies a responder.
     */
    public function verifyVolunteer(Request $request, array $params): array
    {
        $this->requirePermission('rbac.sanctions.warning');

        $id = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'verified' => 'nullable|boolean',
            'note'     => 'nullable|string|max:500',
        ]);

        return EmergencyService::verifyVolunteer(
            $id,
            $this->userId(),
            array_key_exists('verified', $data) ? (bool) $data['verified'] : true,
            (string) ($data['note'] ?? '')
        );
    }

    /**
     * POST /api/v1/admin/emergency/restrictions - the brake on one
     * member.
     */
    public function emergencyRestriction(Request $request): array
    {
        $this->requirePermission('rbac.sanctions.restrict');

        $data = $this->validate($request, [
            'user_id'  => 'required|integer|min:1',
            'is_active'=> 'nullable|boolean',
            'reason'   => 'nullable|string|max:500',
        ]);

        return EmergencyService::setRestriction(
            (int) $data['user_id'],
            array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            (string) ($data['reason'] ?? ''),
            $this->userId()
        );
    }

    /**
     * POST /api/v1/admin/emergency/directory - a number for the
     * directory.
     */
    public function createDirectoryEntry(Request $request): array
    {
        $this->requirePermission('rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'name'     => 'required|string|max:160',
            'phone'    => 'required|string|max:32',
            'kind'     => 'nullable|string|max:40',
            'whatsapp' => 'nullable|string|max:32',
            'area'     => 'nullable|string|max:120',
            'address'  => 'nullable|string|max:255',
            'notes'    => 'nullable|string|max:500',
        ]);

        return EmergencyService::createDirectoryEntry($data);
    }

    /**
     * PATCH /api/v1/admin/emergency/directory/{id} - the administrator
     * changes a number of the directory.
     */
    public function updateDirectoryEntry(Request $request, array $params): array
    {
        $this->requirePermission('rbac.jurisdiction.write');

        $data = $this->validate($request, [
            'name'     => 'nullable|string|max:160',
            'phone'    => 'nullable|string|max:32',
            'kind'     => 'nullable|string|max:40',
            'whatsapp' => 'nullable|string|max:32',
            'area'     => 'nullable|string|max:120',
            'address'  => 'nullable|string|max:255',
            'notes'    => 'nullable|string|max:500',
            'is_active'=> 'nullable|boolean',
        ]);

        return EmergencyService::updateDirectoryEntry((int) ($params['id'] ?? 0), $data);
    }

    /**
     * DELETE /api/v1/admin/emergency/directory/{id} - the administrator
     * takes a number out of the directory.
     */
    public function deleteDirectoryEntry(Request $request, array $params): array
    {
        $this->requirePermission('rbac.jurisdiction.write');

        return EmergencyService::removeDirectoryEntry((int) ($params['id'] ?? 0));
    }
    /**
     * GET /api/v1/admin/verifications/stats
     * Returns aggregate counts only — no personal data.
     */
    public function verificationStats(Request $request): array
    {
        $this->requirePermission('dashboard.read');

        return [
            'pending'  => Db::count('user_verifications', '`status` = ?', [VerificationService::STATUS_PENDING]),
            'verified' => Db::count('user_verifications', '`status` = ?', [VerificationService::STATUS_VERIFIED]),
            'rejected' => Db::count('user_verifications', '`status` = ?', [VerificationService::STATUS_REJECTED]),
        ];
    }
}
