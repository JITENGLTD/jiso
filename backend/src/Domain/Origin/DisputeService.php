<?php
declare(strict_types=1);

namespace App\Domain\Origin;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Str;

/**
 * Ownership disputes.
 *
 * When somebody believes that a piece of content belongs to them they may
 * file a dispute with evidence (file ids, links, timestamps). The dispute is
 * open immediately and the origin it belongs to is flagged as "disputed" so
 * every client can show that the ownership is being reviewed.
 *
 * The resolution (transferring the origin to another creator) is the job of
 * the admin team - this service only creates and lists disputes and hands
 * the moderator a readable shape.
 */
final class DisputeService
{
    /** Feature flag: filing ownership claims. */
    public const FLAG_DISPUTES = 'origin.disputes';

    /** Status of a dispute nobody looked at yet. */
    public const STATUS_OPEN = 'open';

    /** The report category the moderation queue uses for ownership claims. */
    private const REPORT_CATEGORY = 'copyright';

    /** Longest reason text. */
    private const MAX_REASON = 1000;

    /** How many evidence items one dispute may carry. */
    private const MAX_EVIDENCE = 20;

    /**
     * File an ownership claim.
     *
     * @param array<int,mixed> $evidence
     * @return array<string,mixed>
     */
    public static function create(int $userId, int $originId, string $reason, array $evidence = []): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw HttpException::validation(['reason' => 'Explain why this content belongs to you.']);
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw HttpException::validation(['reason' => 'The reason may not be longer than ' . self::MAX_REASON . ' characters.']);
        }
        if (count($evidence) > self::MAX_EVIDENCE) {
            throw HttpException::validation(['evidence' => 'Too many evidence items.']);
        }

        $origin = OriginService::find($originId);
        if ($origin === null) {
            throw HttpException::notFound('That content does not exist.');
        }

        // One open claim per person and origin - a second one would only
        // hide the first from the moderator.
        $open = Db::one(
            'SELECT `id` FROM `disputes` WHERE `origin_id` = ? AND `claimant_id` = ? AND `status` = ? LIMIT 1',
            [$originId, $userId, self::STATUS_OPEN]
        );
        if ($open !== null) {
            throw HttpException::conflict('You already filed a claim for this content.', [
                'dispute_id' => (int) $open['id'],
            ]);
        }

        $now = Db::now();
        $disputeId = Db::transaction(static function () use ($origin, $originId, $userId, $reason, $evidence, $now): int {
            $disputeId = Db::insert('disputes', [
                'origin_id' => $originId,
                'claimant_id' => $userId,
                'original_creator_id' => (int) $origin['first_sender_id'],
                'status' => self::STATUS_OPEN,
                'reason' => $reason,
                'evidence' => $evidence === [] ? null : json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'resolution_note' => null,
                'resolved_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'resolved_at' => null,
            ]);

            // The origin shows "disputed" while the claim is open.
            Db::update('origin_records', ['is_disputed' => 1, 'updated_at' => $now], '`id` = ?', [$originId]);

            return $disputeId;
        });

        self::openReport($disputeId, $origin, $userId, $reason);
        self::notifyCreator($origin, $userId, $reason);

        Audit::log('origin.dispute.created', $userId, 'origin', $originId, [
            'dispute_id' => $disputeId,
            'reason' => Str::excerpt($reason, 200),
        ]);

        $dispute = Db::one('SELECT * FROM `disputes` WHERE `id` = ? LIMIT 1', [$disputeId]);
        return ['dispute' => self::shape($dispute ?? [])];
    }

    /**
     * The disputes the caller filed.
     *
     * @return array<string,mixed>
     */
    public static function mine(int $userId, int $limit = 25, int $offset = 0): array
    {
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);

        $total = Db::count('disputes', '`claimant_id` = ?', [$userId]);
        $rows = Db::all(
            'SELECT * FROM `disputes` WHERE `claimant_id` = ? ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row);
        }

        return [
            'items' => $items,
            '_meta' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + count($items)) < $total,
            ],
        ];
    }

    /**
     * Every dispute of one origin (the moderator's view).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function forOrigin(int $originId): array
    {
        $rows = Db::all('SELECT * FROM `disputes` WHERE `origin_id` = ? ORDER BY `id` DESC', [$originId]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shape($row);
        }
        return $out;
    }

    /**
     * The readable shape of a dispute.
     *
     * @param array<string,mixed> $dispute
     * @return array<string,mixed>
     */
    public static function shape(array $dispute): array
    {
        $originId = (int) ($dispute['origin_id'] ?? 0);
        $claimantId = (int) ($dispute['claimant_id'] ?? 0);
        $creatorId = (int) ($dispute['original_creator_id'] ?? 0);

        $evidence = [];
        if (($dispute['evidence'] ?? null) !== null) {
            $decoded = json_decode((string) $dispute['evidence'], true);
            if (is_array($decoded)) {
                $evidence = $decoded;
            }
        }

        return [
            'id' => (int) ($dispute['id'] ?? 0),
            'origin_id' => $originId,
            'status' => (string) ($dispute['status'] ?? self::STATUS_OPEN),
            'reason' => (string) ($dispute['reason'] ?? ''),
            'evidence' => $evidence,
            'claimant' => OriginService::userSummary($claimantId),
            'original_creator' => $creatorId > 0 ? OriginService::userSummary($creatorId) : null,
            'resolution_note' => $dispute['resolution_note'] ?? null,
            'resolved_by' => $dispute['resolved_by'] === null ? null : (int) $dispute['resolved_by'],
            'resolved_at' => $dispute['resolved_at'] ?? null,
            'created_at' => (string) ($dispute['created_at'] ?? ''),
            'updated_at' => (string) ($dispute['updated_at'] ?? ''),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Moderation bridge                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Put the claim into the moderation queue.
     *
     * The report table is what the admin team works with, so an ownership
     * claim is filed there as well - otherwise the moderator would never
     * see it.
     *
     * @param array<string,mixed> $origin
     */
    private static function openReport(int $disputeId, array $origin, int $userId, string $reason): void
    {
        try {
            $category = Db::one(
                'SELECT `id` FROM `report_categories` WHERE `cat_key` = ? AND `is_active` = 1 LIMIT 1',
                [self::REPORT_CATEGORY]
            );
            if ($category === null) {
                return;
            }
            Db::insert('reports', [
                'reporter_id' => $userId,
                'target_type' => 'origin',
                'target_id' => (int) $origin['id'],
                'category_id' => (int) $category['id'],
                'note' => Str::excerpt($reason, 500),
                'evidence' => json_encode(['dispute_id' => $disputeId], JSON_UNESCAPED_UNICODE),
                'priority' => 60,
                'status' => 'open',
                'assigned_to' => null,
                'resolution' => null,
                'block_requester' => 0,
                'reported_user_id' => (int) $origin['first_sender_id'],
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
                'resolved_at' => null,
            ]);
        } catch (\Throwable) {
            // The moderation bridge must never break the claim itself.
        }
    }

    /**
     * Tell the first sender that somebody claims their content.
     *
     * @param array<string,mixed> $origin
     */
    private static function notifyCreator(array $origin, int $userId, string $reason): void
    {
        $creatorId = (int) ($origin['first_sender_id'] ?? 0);
        if ($creatorId <= 0 || $creatorId === $userId) {
            return;
        }
        if (!class_exists('\App\Domain\Notifications\NotificationService')) {
            return;
        }
        try {
            \App\Domain\Notifications\NotificationService::notifyOne(
                $creatorId,
                'system',
                'Someone claims your content',
                Str::excerpt($reason, 160),
                ['origin_id' => (int) $origin['id'], 'claimant_id' => $userId, 'type' => 'origin_dispute']
            );
        } catch (\Throwable) {
            // Notifications are best effort.
        }
    }
}
