<?php
declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Dispute escalation workflow.
 *
 * Escalation path: community -> lga -> state -> system(super admin).
 * Each level can escalate to the next higher level when they cannot
 * resolve the dispute within their jurisdiction.
 */
final class EscalationService
{
    public const ESCALATE_TO_LGA     = 'lga';
    public const ESCALATE_TO_STATE   = 'state';
    public const ESCALATE_TO_SYSTEM  = 'system';

    /**
     * Escalate a dispute to the next higher jurisdiction level.
     *
     * @return array{dispute: array, escalation: array}
     */
    public static function escalate(int $disputeId, int $actorId, string $toLevel, string $reason): array
    {
        $dispute = DisputeService::find($disputeId);
        DisputeService::requireManage($actorId, $disputeId);

        $valid = [self::ESCALATE_TO_LGA, self::ESCALATE_TO_STATE, self::ESCALATE_TO_SYSTEM];
        if (!in_array($toLevel, $valid, true)) {
            throw HttpException::validation(['to_level' => 'Invalid escalation target.']);
        }

        // Determine current level from dispute's jurisdiction.
        $fromLevel = self::currentDisputeLevel($dispute);

        // Validate escalation is upward.
        $ranks = ['community' => 1, 'lga' => 2, 'state' => 3, 'system' => 4];
        if (!isset($ranks[$fromLevel]) || !isset($ranks[$toLevel]) || $ranks[$toLevel] <= $ranks[$fromLevel]) {
            throw HttpException::forbidden('Can only escalate to a higher jurisdiction level.');
        }

        // Actor must be at the fromLevel or above.
        $actorJuris = RbacService::userJurisdiction($actorId);
        if ($actorJuris === null) {
            throw HttpException::forbidden('Actor has no jurisdiction.');
        }

        $canEscalate = false;
        if ($fromLevel === 'community' && RbacService::hasRole($actorId, 'community_coordinator')
            && $dispute['community_id'] === $actorJuris['community_id']) {
            $canEscalate = true;
        } elseif ($fromLevel === 'lga' && RbacService::hasRole($actorId, 'lga_coordinator')
            && $dispute['lga_id'] === $actorJuris['lga_id']) {
            $canEscalate = true;
        } elseif ($fromLevel === 'state' && RbacService::hasRole($actorId, 'state_coordinator')
            && $dispute['state_id'] === $actorJuris['state_id']) {
            $canEscalate = true;
        } elseif (RbacService::hasRole($actorId, 'super_admin')) {
            $canEscalate = true;
        }

        if (!$canEscalate) {
            throw HttpException::forbidden('You cannot escalate this dispute from your role.');
        }

        $now = Db::now();

        // Record escalation.
        $escId = Db::insert('dispute_escalations', [
            'dispute_id' => $disputeId,
            'from_level' => $fromLevel,
            'to_level' => $toLevel,
            'reason' => mb_substr(trim($reason), 0, 255),
            'escalated_by' => $actorId,
            'escalated_at' => $now,
            'created_at' => $now,
        ]);

        // Update dispute.
        Db::update(
            'user_disputes',
            [
                'status' => DisputeService::STATUS_ESCALATED,
                'escalated_to' => $toLevel,
                'escalated_at' => $now,
                'escalation_reason' => mb_substr(trim($reason), 0, 255),
                'updated_at' => $now,
            ],
            '`id` = ?',
            [$disputeId]
        );

        Audit::log('dispute.escalate', $actorId, 'user_dispute', $disputeId, [
            'from' => $fromLevel,
            'to' => $toLevel,
            'reason' => trim($reason),
        ]);

        return [
            'dispute' => DisputeService::find($disputeId),
            'escalation' => [
                'id' => (int) $escId,
                'dispute_id' => $disputeId,
                'from_level' => $fromLevel,
                'to_level' => $toLevel,
                'reason' => trim($reason),
                'escalated_by' => $actorId,
                'escalated_at' => $now,
            ],
        ];
    }

    /**
     * Determine the current jurisdiction level of a dispute.
     */
    private static function currentDisputeLevel(array $dispute): string
    {
        if ($dispute['community_id'] !== null) {
            return 'community';
        }
        if ($dispute['lga_id'] !== null) {
            return 'lga';
        }
        if ($dispute['state_id'] !== null) {
            return 'state';
        }
        return 'system';
    }

    /**
     * List all escalations for a dispute.
     */
    public static function escalationsForDispute(int $disputeId): array
    {
        return Db::all(
            'SELECT e.*, u.`username` AS escalated_by_name
             FROM `dispute_escalations` e
             LEFT JOIN `users` u ON u.`id` = e.`escalated_by`
             WHERE e.`dispute_id` = ?
             ORDER BY e.`escalated_at` ASC',
            [$disputeId]
        );
    }
}
