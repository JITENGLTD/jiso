<?php
declare(strict_types=1);

namespace App\Domain\Verification;

use App\Core\Db;
use App\Core\HttpException;

/**
 * User flag petitions — allow users to contest admin flags and yellow badges.
 */
final class PetitionService
{
    private const VALID_TYPES = ['red_flag', 'yellow_badge'];

    /**
     * File a new petition.
     *
     * @return array<string,mixed>
     */
    public static function file(int $userId, string $type, string $body): array
    {
        if (!in_array($type, self::VALID_TYPES, true)) {
            throw HttpException::validation(['type' => 'Type must be red_flag or yellow_badge.']);
        }

        // Check for existing open petition of same type
        if (Db::exists(
            'user_flag_petitions',
            '`user_id` = ? AND `type` = ? AND `status` = ?',
            [$userId, $type, 'pending']
        )) {
            throw HttpException::conflict('You already have an open petition of this type.');
        }

        $id = Db::insert('user_flag_petitions', [
            'user_id'    => $userId,
            'type'       => $type,
            'body'       => mb_substr($body, 0, 2000),
            'status'     => 'pending',
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return Db::one('SELECT * FROM `user_flag_petitions` WHERE `id` = ? LIMIT 1', [$id]) ?? [];
    }

    /**
     * Approve a petition (admin action).
     */
    public static function approve(int $petitionId, int $reviewerId, string $note = ''): void
    {
        $row = Db::one('SELECT * FROM `user_flag_petitions` WHERE `id` = ? LIMIT 1', [$petitionId]);
        if ($row === null) {
            throw HttpException::notFound('Petition not found.');
        }

        Db::update(
            'user_flag_petitions',
            [
                'status'      => 'approved',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => Db::now(),
                'review_note' => mb_substr($note, 0, 500),
                'updated_at'  => Db::now(),
            ],
            '`id` = ?',
            [$petitionId]
        );

        $userId = (int) $row['user_id'];

        if ($row['type'] === 'red_flag') {
            Db::update(
                'users',
                ['admin_flagged' => 0, 'admin_flagged_at' => null, 'admin_flagged_by' => null, 'updated_at' => Db::now()],
                '`id` = ?',
                [$userId]
            );
            VerificationService::recomputeAndSave($userId);
        } elseif ($row['type'] === 'yellow_badge') {
            Db::update(
                'users',
                ['badge_colour' => VerificationService::BADGE_GREEN, 'badge_updated_at' => Db::now(), 'updated_at' => Db::now()],
                '`id` = ?',
                [$userId]
            );
        }
    }

    /**
     * Reject a petition (admin action).
     */
    public static function reject(int $petitionId, int $reviewerId, string $note = ''): void
    {
        $row = Db::one('SELECT * FROM `user_flag_petitions` WHERE `id` = ? LIMIT 1', [$petitionId]);
        if ($row === null) {
            throw HttpException::notFound('Petition not found.');
        }

        Db::update(
            'user_flag_petitions',
            [
                'status'      => 'rejected',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => Db::now(),
                'review_note' => mb_substr($note, 0, 500),
                'updated_at'  => Db::now(),
            ],
            '`id` = ?',
            [$petitionId]
        );
    }

    /**
     * List petitions with optional filters.
     *
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    public static function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where  = [];
        $params = [];

        if (!empty($filters['status'])) {
            $where[]  = 'p.`status` = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['type'])) {
            $where[]  = 'p.`type` = ?';
            $params[] = $filters['type'];
        }
        if (!empty($filters['user_id'])) {
            $where[]  = 'p.`user_id` = ?';
            $params[] = (int) $filters['user_id'];
        }

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $params[] = $limit;
        $params[] = $offset;

        return Db::all(
            "SELECT p.*, pr.`display_name` AS `user_name`
             FROM `user_flag_petitions` p
             LEFT JOIN `profiles` pr ON pr.`user_id` = p.`user_id`
             {$whereClause}
             ORDER BY p.`created_at` DESC
             LIMIT ? OFFSET ?",
            $params
        );
    }
}
