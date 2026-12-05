<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * The reporting and safety system.
 *
 * A report is created by a user, queued for the moderation team and closed
 * with one or more actions. Child safety always wins: the category carries
 * the priority, the queue is ordered by priority, and several reports about
 * the same target inside a short window escalate the whole target
 * automatically.
 */
final class ReportService
{
    /** @var string[] */
    public const TARGET_TYPES = ['user', 'message', 'post', 'comment', 'status', 'group', 'podcast', 'media'];

    /** @var string[] */
    public const ACTIONS = ['warn', 'mute', 'restrict', 'suspend', 'ban', 'remove_content', 'freeze_wallet', 'dismiss'];

    /** Actions a moderator (not a super administrator) may apply. */
    public const MODERATOR_ACTIONS = ['warn', 'mute', 'restrict', 'remove_content', 'dismiss'];

    /** @var string[] */
    public const STATUSES = ['open', 'in_review', 'resolved', 'dismissed'];

    /** The category that is always handled first. */
    public const CATEGORY_CHILD_SAFETY = 'child_safety';

    /** How many reports about the same target inside the window escalate it. */
    public const ESCALATION_THRESHOLD = 3;

    /** The escalation window in hours. */
    public const ESCALATION_WINDOW_HOURS = 24;

    /** The priority an escalated target gets (below child safety itself). */
    public const ESCALATED_PRIORITY = 95;

    /**
     * The report categories a user may pick from.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function categories(bool $activeOnly = true): array
    {
        $where = $activeOnly ? 'WHERE `is_active` = 1' : '';
        $rows = Db::all(
            'SELECT `id`, `cat_key`, `label`, `description`, `priority`, `is_active`, `sort_order`
             FROM `report_categories` ' . $where . ' ORDER BY `priority` DESC, `sort_order` ASC'
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['cat_key'],
                'label' => (string) $row['label'],
                'description' => (string) ($row['description'] ?? ''),
                'priority' => (int) ($row['priority'] ?? 50),
                'is_active' => (bool) ($row['is_active'] ?? true),
                'is_child_safety' => (string) $row['cat_key'] === self::CATEGORY_CHILD_SAFETY,
            ];
        }
        return $out;
    }

    /**
     * File a report.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function create(int $reporterId, array $input): array
    {
        $targetType = (string) ($input['target_type'] ?? '');
        if (!in_array($targetType, self::TARGET_TYPES, true)) {
            throw HttpException::validation(['target_type' => 'Unknown target type.']);
        }
        $targetId = (int) ($input['target_id'] ?? 0);
        if ($targetId <= 0) {
            throw HttpException::validation(['target_id' => 'Choose what you are reporting.']);
        }

        $categoryKey = trim((string) ($input['category'] ?? ''));
        $category = Db::one(
            'SELECT * FROM `report_categories` WHERE `cat_key` = ? AND `is_active` = 1 LIMIT 1',
            [$categoryKey]
        );
        if ($category === null) {
            throw HttpException::validation(['category' => 'Choose one of the available categories.']);
        }

        // The same person may not spam the queue with the same report.
        $duplicate = Db::one(
            'SELECT `id` FROM `reports`
             WHERE `reporter_id` = ? AND `target_type` = ? AND `target_id` = ? AND `status` IN (?, ?)
             LIMIT 1',
            [$reporterId, $targetType, $targetId, 'open', 'in_review']
        );
        if ($duplicate !== null) {
            throw HttpException::conflict('You already reported this and our team is looking into it.', [
                'report_id' => (int) $duplicate['id'],
            ]);
        }

        $reportedUserId = self::resolveReportedUser($targetType, $targetId);
        if ($reportedUserId !== null && $reportedUserId === $reporterId) {
            throw HttpException::validation(['target_id' => 'You cannot report your own content.']);
        }

        $note = trim((string) ($input['note'] ?? ''));
        if ($note !== '') {
            $note = mb_substr($note, 0, 2000);
        }

        $evidence = [];
        foreach ((array) ($input['evidence_media_ids'] ?? []) as $mediaId) {
            $mediaId = (int) $mediaId;
            if ($mediaId > 0) {
                $evidence[] = $mediaId;
            }
        }

        $now = Db::now();
        $priority = (int) ($category['priority'] ?? 50);

        $reportId = Db::insert('reports', [
            'reporter_id' => $reporterId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'category_id' => (int) $category['id'],
            'note' => $note !== '' ? $note : null,
            'evidence' => $evidence === [] ? null : json_encode($evidence),
            'priority' => $priority,
            'status' => 'open',
            'assigned_to' => null,
            'block_requester' => 0,
            'reported_user_id' => $reportedUserId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Blocking is optional and only offered when the platform allows it.
        $blocked = false;
        if (!empty($input['block']) && $reportedUserId !== null && $reportedUserId !== $reporterId) {
            if (Settings::enabled('safety.block_users', $reporterId)) {
                self::upsertRow('user_blocks', [
                    'blocker_id' => $reporterId,
                    'blocked_id' => $reportedUserId,
                    'reason' => 'reported:' . $categoryKey,
                    'created_at' => $now,
                ], ['blocker_id', 'blocked_id']);
                Db::update('reports', ['block_requester' => 1], '`id` = ?', [$reportId]);
                $blocked = true;
            }
        }

        $escalated = self::escalateIfNeeded($targetType, $targetId, $reportId);

        Audit::log('report.created', $reporterId, 'report', $reportId, [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'category' => $categoryKey,
            'priority' => $priority,
            'escalated' => $escalated,
        ]);

        return [
            'id' => $reportId,
            'status' => 'open',
            'priority' => $priority,
            'category' => [
                'key' => (string) $category['cat_key'],
                'label' => (string) $category['label'],
                'priority' => $priority,
                'is_child_safety' => (string) $category['cat_key'] === self::CATEGORY_CHILD_SAFETY,
            ],
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reported_user_id' => $reportedUserId,
            'blocked' => $blocked,
            'escalated' => $escalated,
            'created_at' => $now,
        ];
    }

    /**
     * The reports a user filed themselves.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function myReports(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::count('reports', '`reporter_id` = ?', [$userId]);

        $rows = Db::all(
            'SELECT r.`id`, r.`target_type`, r.`target_id`, r.`note`, r.`status`, r.`priority`, r.`resolution`, r.`created_at`, r.`resolved_at`,
                    c.`cat_key`, c.`label` AS `category_label`
             FROM `reports` r
             JOIN `report_categories` c ON c.`id` = r.`category_id`
             WHERE r.`reporter_id` = ?
             ORDER BY r.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'target_type' => (string) $row['target_type'],
                'target_id' => (int) $row['target_id'],
                'category' => (string) $row['cat_key'],
                'category_label' => (string) ($row['category_label'] ?? ''),
                'note' => $row['note'] ?? null,
                'status' => (string) $row['status'],
                'priority' => (int) $row['priority'],
                'resolution' => $row['resolution'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'resolved_at' => $row['resolved_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The moderation queue. Child safety first: the priority comes from the
     * category, so the highest priority row is always the child safety one.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function queue(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                throw HttpException::validation(['status' => 'Unknown report status.']);
            }
            $where[] = 'r.`status` = ?';
            $params[] = $status;
        }

        $priority = trim((string) ($filters['priority'] ?? ''));
        if ($priority !== '' && is_numeric($priority)) {
            $where[] = 'r.`priority` >= ?';
            $params[] = (int) $priority;
        }

        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '') {
            $where[] = 'c.`cat_key` = ?';
            $params[] = $category;
        }

        $targetType = trim((string) ($filters['target_type'] ?? ''));
        if ($targetType !== '') {
            $where[] = 'r.`target_type` = ?';
            $params[] = $targetType;
        }

        $assignedTo = trim((string) ($filters['assigned_to'] ?? ''));
        if ($assignedTo !== '' && is_numeric($assignedTo)) {
            $where[] = 'r.`assigned_to` = ?';
            $params[] = (int) $assignedTo;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(r.`note` LIKE ? OR reporter.`email` LIKE ? OR reporter.`username` LIKE ? OR u.`email` LIKE ? OR u.`username` LIKE ?)';
            array_push($params, $needle, $needle, $needle, $needle, $needle);
        }

        $clause = implode(' AND ', $where);

        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT r.`id` FROM `reports` r
                 JOIN `report_categories` c ON c.`id` = r.`category_id`
                 LEFT JOIN `users` reporter ON reporter.`id` = r.`reporter_id`
                 LEFT JOIN `users` u ON u.`id` = r.`reported_user_id`
                 WHERE %s LIMIT %d) t',
                $clause,
                20000
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT r.*, c.`cat_key`, c.`label` AS `category_label`, c.`priority` AS `category_priority`,
                        reporter.`username` AS `reporter_username`, reporter.`email` AS `reporter_email`,
                        u.`username` AS `reported_username`, u.`email` AS `reported_email`,
                        (SELECT COUNT(*) FROM `reports` r2 WHERE r2.`target_type` = r.`target_type` AND r2.`target_id` = r.`target_id`) AS `target_report_count`
                 FROM `reports` r
                 JOIN `report_categories` c ON c.`id` = r.`category_id`
                 LEFT JOIN `users` reporter ON reporter.`id` = r.`reporter_id`
                 LEFT JOIN `users` u ON u.`id` = r.`reported_user_id`
                 WHERE %s
                 ORDER BY r.`priority` DESC, r.`created_at` ASC, r.`id` ASC
                 LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shapeReport($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * One report with everything the moderator needs.
     *
     * @return array<string,mixed>
     */
    public static function find(int $reportId): array
    {
        $row = Db::one(
            'SELECT r.*, c.`cat_key`, c.`label` AS `category_label`, c.`priority` AS `category_priority`,
                    reporter.`username` AS `reporter_username`, reporter.`email` AS `reporter_email`,
                    u.`username` AS `reported_username`, u.`email` AS `reported_email`,
                    (SELECT COUNT(*) FROM `reports` r2 WHERE r2.`target_type` = r.`target_type` AND r2.`target_id` = r.`target_id`) AS `target_report_count`
             FROM `reports` r
             JOIN `report_categories` c ON c.`id` = r.`category_id`
             LEFT JOIN `users` reporter ON reporter.`id` = r.`reporter_id`
             LEFT JOIN `users` u ON u.`id` = r.`reported_user_id`
             WHERE r.`id` = ?
             LIMIT 1',
            [$reportId]
        );
        if ($row === null) {
            throw HttpException::notFound('No such report.');
        }

        $report = self::shapeReport($row);
        $report['evidence_media_ids'] = $row['evidence'] === null
            ? []
            : array_map('intval', (array) json_decode((string) $row['evidence'], true));
        $report['actions'] = self::actions($reportId);
        $report['target'] = self::targetPreview((string) $row['target_type'], (int) $row['target_id']);
        $report['appeals'] = self::appealsForReport($reportId);
        return $report;
    }

    /**
     * Apply a moderation action to a report.
     *
     * @return array<string,mixed>
     */
    public static function applyAction(int $reportId, string $action, string $detail, int $actorId): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw HttpException::validation(['action' => 'Unknown moderation action.']);
        }

        $report = Db::one('SELECT * FROM `reports` WHERE `id` = ? LIMIT 1', [$reportId]);
        if ($report === null) {
            throw HttpException::notFound('No such report.');
        }
        if ((string) $report['status'] === 'resolved' && $action !== 'dismiss') {
            throw HttpException::conflict('This report has already been closed.');
        }

        $reportedUserId = $report['reported_user_id'] === null ? null : (int) $report['reported_user_id'];
        $effect = [];

        switch ($action) {
            case 'warn':
                if ($reportedUserId !== null) {
                    UserAdminService::notify(
                        $reportedUserId,
                        'A warning from the moderation team',
                        $detail !== '' ? $detail : 'Your account broke our community rules. Please read them again.'
                    );
                }
                $effect = ['notified' => $reportedUserId !== null];
                break;

            case 'mute':
                if ($reportedUserId !== null) {
                    self::upsertRow('notification_settings', [
                        'user_id' => $reportedUserId,
                        'feature' => 'all',
                        'level' => 'none',
                        'updated_at' => Db::now(),
                    ], ['user_id', 'feature']);
                }
                $effect = ['muted' => $reportedUserId !== null];
                break;

            case 'restrict':
                if ($reportedUserId !== null) {
                    foreach (UserAdminService::RESTRICTED_FLAGS as $flagKey) {
                        try {
                            Settings::setUserOverride($reportedUserId, $flagKey, 'revoke', null, $actorId);
                        } catch (\Throwable) {
                            // A missing flag must not break the restriction.
                        }
                    }
                }
                $effect = ['restricted_flags' => UserAdminService::RESTRICTED_FLAGS];
                break;

            case 'suspend':
            case 'ban':
                if ($reportedUserId !== null) {
                    $result = UserAdminService::updateStatus(
                        $reportedUserId,
                        $action === 'ban' ? UserAdminService::STATUS_BANNED : UserAdminService::STATUS_SUSPENDED,
                        $actorId,
                        $detail
                    );
                    $effect = $result;
                }
                break;

            case 'remove_content':
                $effect = self::removeContent(
                    (string) $report['target_type'],
                    (int) $report['target_id'],
                    $actorId
                );
                break;

            case 'freeze_wallet':
                if ($reportedUserId !== null) {
                    Db::update('wallets', [
                        'is_frozen' => 1,
                        'frozen_reason' => $detail !== '' ? mb_substr($detail, 0, 255) : 'Frozen by moderation',
                        'updated_at' => Db::now(),
                    ], '`user_id` = ?', [$reportedUserId]);
                }
                $effect = ['wallet_frozen' => $reportedUserId !== null];
                break;

            case 'dismiss':
                Db::update('reports', [
                    'status' => 'dismissed',
                    'resolution' => $detail !== '' ? $detail : 'Dismissed by the moderation team',
                    'assigned_to' => $actorId,
                    'resolved_at' => Db::now(),
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$reportId]);
                $effect = ['status' => 'dismissed'];
                break;
        }

        Db::insert('report_actions', [
            'report_id' => $reportId,
            'admin_id' => $actorId,
            'action' => $action,
            'detail' => $detail !== '' ? mb_substr($detail, 0, 1000) : null,
            'created_at' => Db::now(),
        ]);

        Audit::log('admin.report_action', $actorId, 'report', $reportId, [
            'actor_role' => Auth::role(),
            'action' => $action,
            'detail' => $detail,
            'target_type' => (string) $report['target_type'],
            'target_id' => (int) $report['target_id'],
            'reported_user_id' => $reportedUserId,
            'effect' => $effect,
        ]);

        // A report that is under way must not stay unassigned.
        if ((string) $report['status'] === 'open') {
            Db::update('reports', [
                'status' => 'in_review',
                'assigned_to' => $actorId,
                'updated_at' => Db::now(),
            ], '`id` = ?', [$reportId]);
        }

        return [
            'report_id' => $reportId,
            'action' => $action,
            'detail' => $detail,
            'effect' => $effect,
            'actions' => self::actions($reportId),
            'status' => (string) (Db::val('SELECT `status` FROM `reports` WHERE `id` = ?', [$reportId], 'open')),
        ];
    }

    /**
     * Close a report and tell the reporter what happened.
     *
     * @return array<string,mixed>
     */
    public static function resolve(int $reportId, string $resolution, int $actorId): array
    {
        $report = Db::one('SELECT * FROM `reports` WHERE `id` = ? LIMIT 1', [$reportId]);
        if ($report === null) {
            throw HttpException::notFound('No such report.');

        }
        $resolution = trim($resolution);
        if ($resolution === '') {
            throw HttpException::validation(['resolution' => 'Say what the outcome was.']);
        }

        $now = Db::now();
        Db::update('reports', [
            'status' => 'resolved',
            'resolution' => mb_substr($resolution, 0, 2000),
            'assigned_to' => $actorId,
            'resolved_at' => $now,
            'updated_at' => $now,
        ], '`id` = ?', [$reportId]);

        // The reporter gets a notification with the outcome.
        UserAdminService::notify(
            (int) $report['reporter_id'],
            'Your report has been reviewed',
            $resolution,
            ['report_id' => $reportId, 'status' => 'resolved']
        );

        Audit::log('admin.report_resolved', $actorId, 'report', $reportId, [
            'actor_role' => Auth::role(),
            'resolution' => $resolution,
        ]);

        return [
            'report_id' => $reportId,
            'status' => 'resolved',
            'resolution' => $resolution,
            'resolved_at' => $now,
        ];
    }

    /**
     * The actions taken on a report.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function actions(int $reportId): array
    {
        $rows = Db::all(
            'SELECT a.`id`, a.`admin_id`, a.`action`, a.`detail`, a.`created_at`, u.`username` AS `admin_username`
             FROM `report_actions` a
             LEFT JOIN `users` u ON u.`id` = a.`admin_id`
             WHERE a.`report_id` = ?
             ORDER BY a.`id` ASC',
            [$reportId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'admin_id' => (int) $row['admin_id'],
                'admin_username' => $row['admin_username'] ?? null,
                'action' => (string) $row['action'],
                'detail' => $row['detail'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Appeals                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * A user appeals a decision.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function createAppeal(int $userId, array $input): array
    {
        $subject = trim((string) ($input['subject'] ?? ''));
        if ($subject === '') {
            throw HttpException::validation(['subject' => 'Give the appeal a short title.']);
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '') {
            throw HttpException::validation(['body' => 'Explain why you are appealing.']);
        }

        $reportId = isset($input['report_id']) && is_numeric($input['report_id']) ? (int) $input['report_id'] : null;
        if ($reportId !== null) {
            $exists = Db::one('SELECT `id` FROM `reports` WHERE `id` = ? AND (`reporter_id` = ? OR `reported_user_id` = ?) LIMIT 1', [$reportId, $userId, $userId]);
            if ($exists === null) {
                throw HttpException::validation(['report_id' => 'That report is not yours.']);
            }
        }

        $appealId = Db::insert('appeals', [
            'user_id' => $userId,
            'report_id' => $reportId,
            'subject' => mb_substr($subject, 0, 200),
            'body' => mb_substr($body, 0, 4000),
            'status' => 'pending',
            'created_at' => Db::now(),
        ]);

        Audit::log('appeal.created', $userId, 'appeal', $appealId, ['report_id' => $reportId]);

        return [
            'id' => $appealId,
            'status' => 'pending',
            'subject' => $subject,
            'report_id' => $reportId,
            'created_at' => Db::now(),
        ];
    }

    /**
     * The appeal queue.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function appeals(int $limit, int $offset, string $status = ''): array
    {
        $where = '1 = 1';
        $params = [];
        if ($status !== '') {
            $where = 'a.`status` = ?';
            $params[] = $status;
        }

        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT a.`id` FROM `appeals` a WHERE %s LIMIT %d) t', $where, 20000),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT a.*, u.`username`, u.`email` FROM `appeals` a
                 LEFT JOIN `users` u ON u.`id` = a.`user_id`
                 WHERE %s ORDER BY a.`id` DESC LIMIT ? OFFSET ?',
                $where
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'email' => $row['email'] ?? null,
                'report_id' => $row['report_id'] === null ? null : (int) $row['report_id'],
                'subject' => (string) $row['subject'],
                'body' => $row['body'] ?? null,
                'status' => (string) $row['status'],
                'resolution' => $row['resolution'] ?? null,
                'reviewed_by' => $row['reviewed_by'] === null ? null : (int) $row['reviewed_by'],
                'reviewed_at' => $row['reviewed_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Review an appeal.
     *
     * @return array<string,mixed>
     */
    public static function reviewAppeal(int $appealId, string $status, string $resolution, int $actorId): array
    {
        if (!in_array($status, ['approved', 'rejected', 'pending'], true)) {
            throw HttpException::validation(['status' => 'Status must be approved, rejected or pending.']);
        }
        $appeal = Db::one('SELECT * FROM `appeals` WHERE `id` = ? LIMIT 1', [$appealId]);
        if ($appeal === null) {
            throw HttpException::notFound('No such appeal.');
        }
        if ($status !== 'pending' && trim($resolution) === '') {
            throw HttpException::validation(['resolution' => 'Say why the appeal was decided this way.']);
        }

        Db::update('appeals', [
            'status' => $status,
            'resolution' => $resolution !== '' ? mb_substr($resolution, 0, 2000) : null,
            'reviewed_by' => $actorId,
            'reviewed_at' => Db::now(),
        ], '`id` = ?', [$appealId]);

        UserAdminService::notify(
            (int) $appeal['user_id'],
            'Your appeal has been reviewed',
            $resolution !== '' ? $resolution : 'Your appeal was ' . $status . '.',
            ['appeal_id' => $appealId, 'status' => $status]
        );

        Audit::log('admin.appeal_reviewed', $actorId, 'appeal', $appealId, [
            'actor_role' => Auth::role(),
            'status' => $status,
            'resolution' => $resolution,
        ]);

        return [
            'id' => $appealId,
            'status' => $status,
            'resolution' => $resolution,
            'reviewed_at' => Db::now(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Raise the priority of every open report about a target when several
     * of them arrive inside the escalation window.
     */
    private static function escalateIfNeeded(string $targetType, int $targetId, int $reportId): bool
    {
        $windowHours = Settings::settingInt('safety.escalation_window_hours', null, self::ESCALATION_WINDOW_HOURS);
        if ($windowHours <= 0) {
            $windowHours = self::ESCALATION_WINDOW_HOURS;
        }
        $threshold = Settings::settingInt('safety.escalation_threshold', null, self::ESCALATION_THRESHOLD);
        if ($threshold <= 0) {
            $threshold = self::ESCALATION_THRESHOLD;
        }

        $since = gmdate('Y-m-d H:i:s', time() - $windowHours * 3600);
        $count = (int) Db::val(
            'SELECT COUNT(*) FROM `reports` WHERE `target_type` = ? AND `target_id` = ? AND `created_at` >= ?',
            [$targetType, $targetId, $since],
            0
        );
        if ($count < $threshold) {
            return false;
        }

        Db::run(
            'UPDATE `reports` SET `priority` = ?, `updated_at` = ? WHERE `target_type` = ? AND `target_id` = ? AND `status` IN (?, ?) AND `priority` < ?',
            [self::ESCALATED_PRIORITY, Db::now(), $targetType, $targetId, 'open', 'in_review', self::ESCALATED_PRIORITY]
        );

        Audit::log('report.escalated', null, 'report', $reportId, [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reports_in_window' => $count,
            'window_hours' => $windowHours,
            'priority' => self::ESCALATED_PRIORITY,
        ]);

        return true;
    }

    /**
     * Find the account that owns the reported thing.
     */
    private static function resolveReportedUser(string $targetType, int $targetId): ?int
    {
        $sql = match ($targetType) {
            'user' => 'SELECT `id` AS `owner` FROM `users` WHERE `id` = ? LIMIT 1',
            'message' => 'SELECT `sender_id` AS `owner` FROM `messages` WHERE `id` = ? LIMIT 1',
            'post' => 'SELECT `author_id` AS `owner` FROM `posts` WHERE `id` = ? LIMIT 1',
            'comment' => 'SELECT `author_id` AS `owner` FROM `comments` WHERE `id` = ? LIMIT 1',
            'status' => 'SELECT `user_id` AS `owner` FROM `statuses` WHERE `id` = ? LIMIT 1',
            'group' => 'SELECT `owner_id` AS `owner` FROM `groups` WHERE `id` = ? LIMIT 1',
            'podcast' => 'SELECT `created_by` AS `owner` FROM `group_podcasts` WHERE `id` = ? LIMIT 1',
            'media' => 'SELECT `owner_id` AS `owner` FROM `media` WHERE `id` = ? LIMIT 1',
            default => null,
        };
        if ($sql === null) {
            return null;
        }

        $row = Db::one($sql, [$targetId]);
        if ($row === null || $row['owner'] === null) {
            return null;
        }
        return (int) $row['owner'];
    }

    /**
     * Soft delete the reported content.
     *
     * @return array<string,mixed>
     */
    private static function removeContent(string $targetType, int $targetId, int $actorId): array
    {
        $now = Db::now();
        $removed = false;

        switch ($targetType) {
            case 'message':
                $removed = Db::update('messages', ['deleted_at' => $now, 'deleted_by' => $actorId], '`id` = ? AND `deleted_at` IS NULL', [$targetId]) > 0;
                break;
            case 'post':
                $removed = Db::update('posts', ['deleted_at' => $now, 'updated_at' => $now], '`id` = ? AND `deleted_at` IS NULL', [$targetId]) > 0;
                break;
            case 'comment':
                $removed = Db::update('comments', ['deleted_at' => $now, 'updated_at' => $now], '`id` = ? AND `deleted_at` IS NULL', [$targetId]) > 0;
                break;
            case 'status':
                $removed = Db::update('statuses', ['deleted_at' => $now], '`id` = ? AND `deleted_at` IS NULL', [$targetId]) > 0;
                break;
            case 'media':
                $removed = Db::update('media', ['deleted_at' => $now], '`id` = ? AND `deleted_at` IS NULL', [$targetId]) > 0;
                break;
            default:
                // A group is removed by the moderation service, a podcast has
                // no soft delete column - both are handled by the caller.
                $removed = false;
                break;
        }

        return ['removed' => $removed, 'target_type' => $targetType, 'target_id' => $targetId];
    }

    /**
     * A short preview of the reported thing.
     *
     * @return array<string,mixed>
     */
    private static function targetPreview(string $targetType, int $targetId): array
    {
        switch ($targetType) {
            case 'message':
                $row = Db::one('SELECT `id`, `conversation_id`, `sender_id`, `type`, `body`, `deleted_at` FROM `messages` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'post':
                $row = Db::one('SELECT `id`, `author_id`, `body`, `visibility`, `deleted_at` FROM `posts` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'comment':
                $row = Db::one('SELECT `id`, `author_id`, `post_id`, `body`, `deleted_at` FROM `comments` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'status':
                $row = Db::one('SELECT `id`, `user_id`, `body`, `caption`, `deleted_at` FROM `statuses` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'group':
                $row = Db::one('SELECT `id`, `owner_id`, `name`, `description` FROM `groups` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'user':
                $row = Db::one('SELECT `id`, `username`, `email`, `status` FROM `users` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'media':
                $row = Db::one('SELECT `id`, `owner_id`, `kind`, `original_name`, `mime_type`, `size_bytes` FROM `media` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            case 'podcast':
                $row = Db::one('SELECT `id`, `group_id`, `title`, `description`, `created_by` FROM `group_podcasts` WHERE `id` = ? LIMIT 1', [$targetId]);
                break;
            default:
                $row = null;
                break;
        }

        if ($row === null) {
            return ['type' => $targetType, 'id' => $targetId, 'found' => false];
        }

        $preview = ['type' => $targetType, 'id' => $targetId, 'found' => true];
        foreach (['body', 'caption', 'title', 'name', 'description', 'username', 'original_name', 'mime_type'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== null) {
                $preview[$field] = mb_substr((string) $row[$field], 0, 300);
            }
        }
        if (array_key_exists('deleted_at', $row)) {
            $preview['deleted'] = $row['deleted_at'] !== null;
        }
        return $preview;
    }

    /**
     * The appeals filed against one report.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function appealsForReport(int $reportId): array
    {
        $rows = Db::all(
            'SELECT `id`, `user_id`, `subject`, `status`, `resolution`, `created_at` FROM `appeals`
             WHERE `report_id` = ? ORDER BY `id` DESC LIMIT 20',
            [$reportId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'subject' => (string) $row['subject'],
                'status' => (string) $row['status'],
                'resolution' => $row['resolution'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Shape a report row for the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeReport(array $row): array
    {
        $categoryKey = (string) ($row['cat_key'] ?? '');
        return [
            'id' => (int) $row['id'],
            'target_type' => (string) $row['target_type'],
            'target_id' => (int) $row['target_id'],
            'category' => $categoryKey,
            'category_label' => (string) ($row['category_label'] ?? ''),
            'category_priority' => (int) ($row['category_priority'] ?? 50),
            'is_child_safety' => $categoryKey === self::CATEGORY_CHILD_SAFETY,
            'note' => $row['note'] ?? null,
            'priority' => (int) $row['priority'],
            'status' => (string) $row['status'],
            'resolution' => $row['resolution'] ?? null,
            'assigned_to' => $row['assigned_to'] === null ? null : (int) $row['assigned_to'],
            'block_requester' => (bool) ($row['block_requester'] ?? false),
            'reporter' => [
                'id' => (int) $row['reporter_id'],
                'username' => $row['reporter_username'] ?? null,
                'email' => $row['reporter_email'] ?? null,
            ],
            'reported_user' => $row['reported_user_id'] === null ? null : [
                'id' => (int) $row['reported_user_id'],
                'username' => $row['reported_username'] ?? null,
                'email' => $row['reported_email'] ?? null,
            ],
            'target_report_count' => (int) ($row['target_report_count'] ?? 1),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'resolved_at' => $row['resolved_at'] ?? null,
        ];
    }

    /**
     * Insert a row or update it when it already exists.
     *
     * The shared Db::upsert() helper is not used here: this method works on
     * tables whose primary key has no surrogate id as well. One lookup,
     * then an insert or an update.
     *
     * @param array<string,mixed> $data
     * @param string[]             $uniqueColumns
     */
    private static function upsertRow(string $table, array $data, array $uniqueColumns): void
    {
        $where = [];
        $params = [];
        foreach ($uniqueColumns as $column) {
            $where[] = '`' . $column . '` = ?';
            $params[] = $data[$column] ?? null;
        }
        $clause = implode(' AND ', $where);

        if (Db::exists($table, $clause, $params)) {
            Db::update($table, $data, $clause, $params);
            return;
        }

        Db::insert($table, $data);
    }
}
