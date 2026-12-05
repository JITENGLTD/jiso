<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * User dispute management with jurisdiction-aware escalation.
 *
 * Dispute lifecycle:
 *   open        -> in_review -> resolved / rejected / escalated
 *   escalated   -> (LGA/State reviews) -> resolved / rejected
 *
 * Jurisdiction rules:
 *   Community Coordinator: disputes where both users are in their community.
 *   LGA Coordinator: disputes spanning multiple communities in the same LGA.
 *   State Coordinator: disputes spanning communities/LGAs in the same state.
 */
final class DisputeService
{
    public const STATUS_OPEN      = 'open';
    public const STATUS_IN_REVIEW = 'in_review';
    public const STATUS_RESOLVED  = 'resolved';
    public const STATUS_ESCALATED = 'escalated';
    public const STATUS_CLOSED    = 'closed';
    public const STATUS_REJECTED  = 'rejected';

    public const PRIORITY_LOW    = 25;
    public const PRIORITY_MEDIUM = 50;
    public const PRIORITY_HIGH   = 75;
    public const PRIORITY_CRITICAL = 100;

    /**
     * File a new dispute.
     */
    public static function file(
        int $complainantId,
        int $respondentId,
        string $title,
        string $description,
        int $priority = self::PRIORITY_MEDIUM
    ): array {
        if ($complainantId === $respondentId) {
            throw HttpException::validation(['respondent_id' => 'You cannot file a dispute against yourself.']);
        }

        $complainantJuris = RbacService::userJurisdiction($complainantId);
        $respondentJuris = RbacService::userJurisdiction($respondentId);

        if ($complainantJuris === null || $respondentJuris === null) {
            throw HttpException::forbidden('Both parties must be assigned to a jurisdiction.');
        }

        // Determine the originating jurisdiction (where the dispute started).
        // If both are in the same community, that's the origin. Otherwise LGA/State.
        $communityId = null;
        $lgaId = null;
        $stateId = null;

        if ($complainantJuris['community_id'] === $respondentJuris['community_id']) {
            $communityId = $complainantJuris['community_id'];
            $lgaId = $complainantJuris['lga_id'];
            $stateId = $complainantJuris['state_id'];
        } elseif ($complainantJuris['lga_id'] === $respondentJuris['lga_id']) {
            $lgaId = $complainantJuris['lga_id'];
            $stateId = $complainantJuris['state_id'];
        } else {
            $stateId = $complainantJuris['state_id'];
        }

        $now = Db::now();
        $id = Db::insert('user_disputes', [
            'complainant_id' => $complainantId,
            'respondent_id' => $respondentId,
            'community_id' => $communityId,
            'lga_id' => $lgaId,
            'state_id' => $stateId,
            'title' => trim($title),
            'description' => mb_substr(trim($description), 0, 4000),
            'status' => self::STATUS_OPEN,
            'priority' => (int) $priority,
            'resolution' => null,
            'resolved_by' => null,
            'resolved_at' => null,
            'escalated_to' => null,
            'escalated_at' => null,
            'escalation_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('dispute.file', $complainantId, 'user_dispute', $id, [
            'complainant_id' => $complainantId,
            'respondent_id' => $respondentId,
            'community_id' => $communityId,
            'lga_id' => $lgaId,
            'state_id' => $stateId,
            'priority' => (int) $priority,
        ]);

        return self::find((int) $id);
    }

    /**
     * Find a dispute by ID.
     */
    public static function find(int $disputeId): array
    {
        $row = Db::one(
            'SELECT d.*, u1.`username` AS complainant_name, u2.`username` AS respondent_name
             FROM `user_disputes` d
             LEFT JOIN `users` u1 ON u1.`id` = d.`complainant_id`
             LEFT JOIN `users` u2 ON u2.`id` = d.`respondent_id`
             WHERE d.`id` = ? LIMIT 1',
            [$disputeId]
        );
        if ($row === null) {
            throw HttpException::notFound('Dispute not found.');
        }
        return [
            'id' => (int) $row['id'],
            'complainant_id' => (int) $row['complainant_id'],
            'complainant_name' => $row['complainant_name'] ?? null,
            'respondent_id' => (int) $row['respondent_id'],
            'respondent_name' => $row['respondent_name'] ?? null,
            'community_id' => $row['community_id'] === null ? null : (int) $row['community_id'],
            'lga_id' => $row['lga_id'] === null ? null : (int) $row['lga_id'],
            'state_id' => $row['state_id'] === null ? null : (int) $row['state_id'],
            'title' => (string) $row['title'],
            'description' => $row['description'],
            'status' => (string) $row['status'],
            'priority' => (int) $row['priority'],
            'resolution' => $row['resolution'],
            'resolved_by' => $row['resolved_by'] === null ? null : (int) $row['resolved_by'],
            'resolved_at' => $row['resolved_at'],
            'escalated_to' => $row['escalated_to'],
            'escalated_at' => $row['escalated_at'],
            'escalation_reason' => $row['escalation_reason'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * Check whether the actor can view/manage this dispute based on jurisdiction.
     */
    public static function canManage(int $actorId, int $disputeId): bool
    {
        $dispute = self::find($disputeId);
        $actorJuris = RbacService::userJurisdiction($actorId);
        if ($actorJuris === null) {
            return false;
        }

        // Super admin can manage anything.
        if (RbacService::hasRole($actorId, 'super_admin')) {
            return true;
        }

        // Community Coordinator: both users in same community, actor is coordinator there.
        if ($dispute['community_id'] !== null
            && $dispute['community_id'] === $actorJuris['community_id']
            && RbacService::hasRole($actorId, 'community_coordinator')) {
            return true;
        }

        // LGA Coordinator: same LGA, dispute spans communities or is LGA-level.
        if ($dispute['lga_id'] !== null
            && $dispute['lga_id'] === $actorJuris['lga_id']
            && RbacService::hasRole($actorId, 'lga_coordinator')) {
            return true;
        }

        // State Coordinator: same state.
        if ($dispute['state_id'] !== null
            && $dispute['state_id'] === $actorJuris['state_id']
            && RbacService::hasRole($actorId, 'state_coordinator')) {
            return true;
        }

        return false;
    }

    /**
     * Require that the actor can manage the dispute, throw otherwise.
     */
    public static function requireManage(int $actorId, int $disputeId): void
    {
        if (!self::canManage($actorId, $disputeId)) {
            throw HttpException::forbidden('You cannot manage this dispute outside your jurisdiction.');
        }
    }

    /**
     * Take a dispute into review (set status to in_review).
     */
    public static function review(int $disputeId, int $actorId): array
    {
        self::requireManage($actorId, $disputeId);
        $dispute = self::find($disputeId);
        if ($dispute['status'] !== self::STATUS_OPEN) {
            throw HttpException::conflict('Dispute is not open.');
        }

        $now = Db::now();
        Db::update(
            'user_disputes',
            ['status' => self::STATUS_IN_REVIEW, 'updated_at' => $now],
            '`id` = ?',
            [$disputeId]
        );

        Audit::log('dispute.review', $actorId, 'user_dispute', $disputeId, [
            'from' => self::STATUS_OPEN, 'to' => self::STATUS_IN_REVIEW,
        ]);

        return self::find($disputeId);
    }

    /**
     * Resolve a dispute.
     */
    public static function resolve(int $disputeId, int $actorId, string $resolution): array
    {
        self::requireManage($actorId, $disputeId);
        $dispute = self::find($disputeId);
        if (!in_array($dispute['status'], [self::STATUS_OPEN, self::STATUS_IN_REVIEW, self::STATUS_ESCALATED], true)) {
            throw HttpException::conflict('Dispute cannot be resolved in its current state.');
        }

        $now = Db::now();
        Db::update(
            'user_disputes',
            [
                'status' => self::STATUS_RESOLVED,
                'resolution' => mb_substr(trim($resolution), 0, 2000),
                'resolved_by' => $actorId,
                'resolved_at' => $now,
                'updated_at' => $now,
            ],
            '`id` = ?',
            [$disputeId]
        );

        Audit::log('dispute.resolve', $actorId, 'user_dispute', $disputeId, [
            'resolution' => trim($resolution),
        ]);

        return self::find($disputeId);
    }

    /**
     * Reject a dispute (close without action).
     */
    public static function reject(int $disputeId, int $actorId, string $reason): array
    {
        self::requireManage($actorId, $disputeId);
        $dispute = self::find($disputeId);
        if (!in_array($dispute['status'], [self::STATUS_OPEN, self::STATUS_IN_REVIEW], true)) {
            throw HttpException::conflict('Dispute cannot be rejected in its current state.');
        }

        $now = Db::now();
        Db::update(
            'user_disputes',
            [
                'status' => self::STATUS_REJECTED,
                'resolution' => mb_substr(trim($reason), 0, 2000),
                'resolved_by' => $actorId,
                'resolved_at' => $now,
                'updated_at' => $now,
            ],
            '`id` = ?',
            [$disputeId]
        );

        Audit::log('dispute.reject', $actorId, 'user_dispute', $disputeId, [
            'reason' => trim($reason),
        ]);

        return self::find($disputeId);
    }

    /**
     * List disputes visible to the actor based on jurisdiction.
     */
    public static function list(int $actorId, array $filters = [], int $limit = 25, int $offset = 0): array
    {
        $actorJuris = RbacService::userJurisdiction($actorId);
        if ($actorJuris === null) {
            return ['items' => [], 'total' => 0];
        }

        $where = [];
        $params = [];

        // Scope filter by jurisdiction.
        if (RbacService::hasRole($actorId, 'super_admin')) {
            // no restriction
        } elseif (RbacService::hasRole($actorId, 'state_coordinator')) {
            $where[] = 'd.`state_id` = ?';
            $params[] = $actorJuris['state_id'];
        } elseif (RbacService::hasRole($actorId, 'lga_coordinator')) {
            $where[] = 'd.`lga_id` = ?';
            $params[] = $actorJuris['lga_id'];
        } elseif (RbacService::hasRole($actorId, 'community_coordinator')) {
            $where[] = 'd.`community_id` = ?';
            $params[] = $actorJuris['community_id'];
        } else {
            // Regular users only see their own disputes.
            $where[] = '(d.`complainant_id` = ? OR d.`respondent_id` = ?)';
            $params[] = $actorId;
            $params[] = $actorId;
        }

        if (!empty($filters['status'])) {
            $where[] = 'd.`status` = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['complainant_id'])) {
            $where[] = 'd.`complainant_id` = ?';
            $params[] = (int) $filters['complainant_id'];
        }

        $whereClause = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $count = (int) Db::val(
            "SELECT COUNT(*) FROM `user_disputes` d {$whereClause}",
            $params,
            0
        );

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all(
            "SELECT d.*, u1.`username` AS complainant_name, u2.`username` AS respondent_name
             FROM `user_disputes` d
             LEFT JOIN `users` u1 ON u1.`id` = d.`complainant_id`
             LEFT JOIN `users` u2 ON u2.`id` = d.`respondent_id`
             {$whereClause}
             ORDER BY d.`created_at` DESC
             LIMIT ? OFFSET ?",
            $params
        );

        $items = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'complainant_id' => (int) $row['complainant_id'],
                'complainant_name' => $row['complainant_name'] ?? null,
                'respondent_id' => (int) $row['respondent_id'],
                'respondent_name' => $row['respondent_name'] ?? null,
                'community_id' => $row['community_id'] === null ? null : (int) $row['community_id'],
                'lga_id' => $row['lga_id'] === null ? null : (int) $row['lga_id'],
                'state_id' => $row['state_id'] === null ? null : (int) $row['state_id'],
                'title' => (string) $row['title'],
                'status' => (string) $row['status'],
                'priority' => (int) $row['priority'],
                'resolved_by' => $row['resolved_by'] === null ? null : (int) $row['resolved_by'],
                'resolved_at' => $row['resolved_at'],
                'escalated_to' => $row['escalated_to'],
                'created_at' => $row['created_at'],
            ];
        }, $rows);

        return ['items' => $items, 'total' => $count];
    }
}
