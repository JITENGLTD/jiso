<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Notifications\NotificationService;
use App\Domain\Rbac\RbacService;
use App\Domain\Status\StatusService;

/**
 * Statuses (stories).
 *
 * A status expires after `chat.status_expire_hours`. Expired statuses are
 * hidden by the API immediately - the cron job only deletes the rows later.
 */
final class StatusController extends Controller
{
    /**
     * GET /api/v1/statuses - the statuses of the contacts of the caller.
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);

        $result = StatusService::listForViewer($userId, $limit, $offset);
        // The service already shapes every status of the list, with its
        // media. Shaping them a second time here would throw the name of
        // the author and the picture of the status away.
        $items = $result['items'];

        return $this->collection($items, $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/statuses - publish a status.
     */
    public function store(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'type' => 'nullable|string|max:20',
            'body' => 'nullable|string|max:700',
            'caption' => 'nullable|string|max:700',
            'media_id' => 'nullable|int',
            'media_ids' => 'nullable|array',
            'media_durations' => 'nullable|array',
            'background' => 'nullable|string|max:120',
            'privacy_mode' => 'nullable|string|max:32',
            'privacy_lists' => 'nullable|array',
            'story_group_id' => 'nullable|string|max:64',
            'mentions' => 'nullable|array',
        ]);

        $status = StatusService::create($userId, $data);

        return ['status' => $status];
    }

    /**
     * GET /api/v1/statuses/{id} - get a single status.
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $status = StatusService::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $media = StatusService::media($statusId);
        $reactions = StatusService::reactions($statusId);
        $mentions = StatusService::mentions($statusId);

        return [
            'status' => StatusService::shape($status, $userId, StatusService::mediaFor([$statusId])[$statusId] ?? []),
            'media' => $media,
            'reactions' => $reactions,
            'mentions' => $mentions,
            'view_count' => StatusService::viewCount($statusId),
        ];
    }

    /**
     * PATCH /api/v1/statuses/{id} - correct a status (author only).
     */
    public function update(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $all = $request->all();
        $data = [];
        if (array_key_exists('body', $all)) {
            $data['body'] = (string) $all['body'];
        }
        if (array_key_exists('caption', $all)) {
            $data['caption'] = (string) $all['caption'];
        }
        if (array_key_exists('privacy_mode', $all)) {
            $data['privacy_mode'] = (string) $all['privacy_mode'];
        }
        if ($data === []) {
            throw HttpException::validation(['body' => 'Nothing to change.']);
        }

        return ['status' => StatusService::update($statusId, $userId, $data)];
    }

    /**
     * GET /api/v1/statuses/story/me - the full story for the caller.
     */
    public function storyMe(Request $request): array
    {
        $viewerId = $this->userId();

        $story = StatusService::storyForUser($viewerId, $viewerId);

        return ['story' => $story];
    }

    /**
     * GET /api/v1/statuses/story/{userId} - the full story for a user.
     */
    public function story(Request $request, array $params): array
    {
        $viewerId = $this->userId();
        $authorId = (int) ($params['userId'] ?? 0);

        $story = StatusService::storyForUser($authorId, $viewerId);

        return ['story' => $story];
    }

    /**
     * POST /api/v1/statuses/{id}/view - record that the status was watched.
     */
    public function view(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);
        $durationMs = (int) $request->intQuery('duration_ms', 0);

        $status = StatusService::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $result = StatusService::recordView($statusId, $userId, $durationMs);

        return [
            'status_id' => $statusId,
            'viewed' => (bool) $result['viewed'],
            'view_count' => (int) $result['view_count'],
        ];
    }

    /**
     * GET /api/v1/statuses/{id}/views - who watched the status (owner only).
     */
    public function views(Request $request, array $params): array
    {
        $this->requireFeature('status.view_list');
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $status = StatusService::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }
        if ((int) $status['user_id'] !== $userId) {
            throw HttpException::forbidden('Only the owner of a status can see who watched it.');
        }

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = StatusService::views($statusId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset, [
            'status_id' => $statusId,
            'view_count' => $result['total'],
        ]);
    }

    /**
     * DELETE /api/v1/statuses/{id} - the owner removes the status.
     */
    public function destroy(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        StatusService::delete($statusId, $userId);

        return ['deleted' => true, 'status_id' => $statusId];
    }

    /**
     * GET /api/v1/statuses/muted - the users whose statuses are hidden.
     */
    public function muted(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);

        $result = StatusService::muted($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/statuses/mute - hide the statuses of a user.
     */
    public function mute(Request $request): array
    {
        $this->requireFeature('status.mute');
        $userId = $this->userId();

        $data = $this->validate($request, ['user_id' => 'required|int']);

        return StatusService::mute($userId, (int) $data['user_id']);
    }

    /**
     * DELETE /api/v1/statuses/mute/{userId} - show the statuses again.
     */
    public function unmute(Request $request, array $params): array
    {
        $this->requireFeature('status.mute');
        $userId = $this->userId();
        $targetUserId = (int) ($params['userId'] ?? 0);

        return StatusService::unmute($userId, $targetUserId);
    }

    /* ------------------------------------------------------------------ */
    /* Reactions                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/statuses/{id}/react - add/remove an emoji reaction.
     */
    public function react(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'emoji' => 'required|string|max:10',
        ]);

        return StatusService::react($statusId, $userId, (string) $data['emoji']);
    }

    /**
     * GET /api/v1/statuses/{id}/reactions - list emoji reactions.
     */
    public function reactions(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $status = StatusService::viewable($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        return ['reactions' => StatusService::reactions($statusId)];
    }

    /* ------------------------------------------------------------------ */
    /* Replies                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/statuses/{id}/reply - reply to a status.
     */
    public function reply(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'body' => 'nullable|string|max:700',
            'media_id' => 'nullable|int',
        ]);

        return StatusService::reply(
            $statusId,
            $userId,
            (string) ($data['body'] ?? ''),
            $data['media_id'] ?? null
        );
    }

    /**
     * GET /api/v1/statuses/{id}/replies - list replies (author only).
     */
    public function replies(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = StatusService::replies($statusId, $userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset, [
            'status_id' => $statusId,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Privacy                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/statuses/privacy - current privacy settings.
     */
    public function privacy(Request $request): array
    {
        $userId = $this->userId();
        $mode = StatusService::resolvePrivacyMode($userId);

        $lists = Db::all(
            'SELECT `list_type`, `target_user_id`
             FROM `status_privacy_lists`
             WHERE `user_id` = ?
             ORDER BY `id` ASC',
            [$userId]
        );

        return [
            'privacy_mode' => $mode,
            'lists' => array_map(static function (array $r): array {
                return [
                    'list_type' => (string) $r['list_type'],
                    'target_user_id' => (int) $r['target_user_id'],
                ];
            }, $lists),
        ];
    }

    /**
     * POST /api/v1/statuses/privacy - update privacy settings.
     */
    public function setPrivacy(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'privacy_mode' => 'required|string|max:32',
            'privacy_lists' => 'nullable|array',
        ]);

        $mode = strtolower(trim((string) $data['privacy_mode']));
        if (!in_array($mode, StatusService::PRIVACY_MODES, true)) {
            throw HttpException::validation(['privacy_mode' => 'Invalid privacy mode.']);
        }

        StatusService::setPrivacyMode($userId, $mode);

        $lists = $data['privacy_lists'] ?? null;
        if ($lists !== null && is_array($lists)) {
            StatusService::setPrivacyLists($userId, $mode, $lists);
        }

        return ['privacy_mode' => $mode, 'updated' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Reports                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/statuses/{id}/report - report a status.
     */
    public function report(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'reason' => 'required|string|max:60',
            'note' => 'nullable|string|max:1000',
        ]);

        $status = StatusService::find($statusId);
        if ($status === null || $status['deleted_at'] !== null) {
            throw HttpException::notFound('Status not found.');
        }

        // Prevent duplicate open reports from the same user.
        $existing = Db::one(
            'SELECT `id` FROM `status_reports` WHERE `status_id` = ? AND `reporter_id` = ? AND `status` = ? LIMIT 1',
            [$statusId, $userId, 'open']
        );
        if ($existing !== null) {
            throw HttpException::conflict('You have already reported this status.');
        }

        $reason = strtolower(trim((string) $data['reason']));
        if (!in_array($reason, StatusService::REPORT_REASONS, true)) {
            throw HttpException::validation(['reason' => 'Invalid reason.']);
        }

        $now = Db::now();
        $reportId = Db::insert('status_reports', [
            'status_id' => $statusId,
            'reporter_id' => $userId,
            'reason' => $reason,
            'note' => trim((string) ($data['note'] ?? '')),
            'status' => 'open',
            'created_at' => $now,
        ]);

        // Route to jurisdiction coordinators.
        self::routeReportToJurisdiction((int) $reportId, (int) $status['user_id']);

        Audit::log('status.report', $userId, 'status_report', $reportId, [
            'status_id' => $statusId, 'reason' => $reason,
        ]);

        return ['id' => $reportId, 'status' => 'open'];
    }

    /**
     * GET /api/v1/statuses/reports - list reports (moderators only).
     */
    public function reports(Request $request): array
    {
        $userId = $this->userId();
        if (!RbacService::hasRole($userId, 'super_admin') && !RbacService::hasRole($userId, 'admin')
            && !RbacService::hasRole($userId, 'state_coordinator')
            && !RbacService::hasRole($userId, 'lga_coordinator')
            && !RbacService::hasRole($userId, 'community_coordinator')) {
            throw HttpException::forbidden('Only moderators can view status reports.');
        }

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $statusFilter = $request->query('status');
        $statusFilter = $statusFilter === null || $statusFilter === '' ? null : (string) $statusFilter;

        $where = [];
        $params = [];
        if ($statusFilter !== null) {
            $where[] = 'sr.`status` = ?';
            $params[] = $statusFilter;
        }

        // Jurisdiction filtering for non-super admins.
        if (!RbacService::hasRole($userId, 'super_admin') && !RbacService::hasRole($userId, 'admin')) {
            $jur = RbacService::userJurisdiction($userId);
            if ($jur !== null) {
                $where[] = 'EXISTS (SELECT 1 FROM `user_jurisdictions` uj
                              WHERE uj.`user_id` = s.`user_id`
                                AND uj.`state_id` = ?)';
                $params[] = $jur['state_id'];
            }
        }

        $whereClause = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $total = (int) Db::val(
            "SELECT COUNT(*) FROM `status_reports` sr
             JOIN `statuses` s ON s.`id` = sr.`status_id`
             {$whereClause}",
            $params,
            0
        );

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all(
            "SELECT sr.*, u.`username` AS reporter_name, au.`username` AS author_name
             FROM `status_reports` sr
             JOIN `users` u ON u.`id` = sr.`reporter_id`
             JOIN `statuses` s ON s.`id` = sr.`status_id`
             JOIN `users` au ON au.`id` = s.`user_id`
             {$whereClause}
             ORDER BY sr.`created_at` DESC
             LIMIT ? OFFSET ?",
            $params
        );

        return $this->collection($rows, $total, $limit, $offset);
    }

    /**
     * POST /api/v1/statuses/reports/{id}/review - review a report (moderators only).
     */
    public function reviewReport(Request $request, array $params): array
    {
        $userId = $this->userId();
        $reportId = (int) ($params['id'] ?? 0);

        if (!RbacService::hasRole($userId, 'super_admin') && !RbacService::hasRole($userId, 'admin')
            && !RbacService::hasRole($userId, 'state_coordinator')
            && !RbacService::hasRole($userId, 'lga_coordinator')
            && !RbacService::hasRole($userId, 'community_coordinator')) {
            throw HttpException::forbidden('Only moderators can review status reports.');
        }

        $data = $this->validate($request, [
            'action' => 'required|string|in:dismiss,resolve,remove_status',
            'note' => 'nullable|string|max:1000',
        ]);

        $report = Db::one('SELECT * FROM `status_reports` WHERE `id` = ? LIMIT 1', [$reportId]);
        if ($report === null) {
            throw HttpException::notFound('Report not found.');
        }
        if ((string) $report['status'] !== 'open') {
            throw HttpException::conflict('This report has already been reviewed.');
        }

        $now = Db::now();
        $action = (string) $data['action'];
        $newStatus = $action === 'remove_status' ? 'removed' : 'resolved';

        Db::update('status_reports', [
            'status' => $newStatus,
            'reviewed_by' => $userId,
            'reviewed_at' => $now,
            'review_note' => trim((string) ($data['note'] ?? '')),
        ], '`id` = ?', [$reportId]);

        if ($action === 'remove_status') {
            StatusService::delete((int) $report['status_id'], $userId);
        }

        Audit::log('status.report.review', $userId, 'status_report', $reportId, [
            'action' => $action, 'new_status' => $newStatus,
        ]);

        return ['id' => $reportId, 'status' => $newStatus];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Route a report to the appropriate jurisdiction coordinators.
     */
    private static function routeReportToJurisdiction(int $reportId, int $authorId): void
    {
        $jur = RbacService::userJurisdiction($authorId);
        if ($jur === null) {
            return;
        }

        // Notify state coordinator first, then LGA, then community.
        $notified = [];

        // State coordinator.
        $stateCoords = RbacService::usersInJurisdiction(0, RbacService::SCOPE_STATE, $jur['state_id']);
        foreach ($stateCoords as $c) {
            if (RbacService::hasRole($c['id'], 'state_coordinator') && !in_array($c['id'], $notified, true)) {
                $notified[] = $c['id'];
                NotificationService::notifyOne(
                    $c['id'],
                    NotificationService::TYPE_SYSTEM,
                    'New status report in your state',
                    'A status has been reported and needs review.',
                    ['report_id' => $reportId, 'type' => 'status_report']
                );
            }
        }

        // LGA coordinator.
        $lgaCoords = RbacService::usersInJurisdiction(0, RbacService::SCOPE_LGA, $jur['lga_id']);
        foreach ($lgaCoords as $c) {
            if (RbacService::hasRole($c['id'], 'lga_coordinator') && !in_array($c['id'], $notified, true)) {
                $notified[] = $c['id'];
                NotificationService::notifyOne(
                    $c['id'],
                    NotificationService::TYPE_SYSTEM,
                    'New status report in your LGA',
                    'A status has been reported and needs review.',
                    ['report_id' => $reportId, 'type' => 'status_report']
                );
            }
        }
    }
}
