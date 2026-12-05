<?php
declare(strict_types=1);

namespace App\Domain\Calls;

use App\Core\Db;
use App\Core\HttpException;

/**
 * The call history of a user.
 *
 * One row per call: it is opened when the room is created, marked as answered
 * when the peer joins and finalised (end time, duration, status, reason) when
 * the call ends.
 */
final class CallLogService
{
    public const STATUS_INITIATED = 'initiated';
    public const STATUS_ANSWERED = 'answered';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_MISSED = 'missed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_FAILED = 'failed';

    public const NETWORK_TYPES = ['wifi', 'cellular', '4g', '5g', 'ethernet', 'unknown'];

    /**
     * Open the call log row of a new room.
     */
    public static function start(int $roomId, int $callerId, ?int $calleeId, string $kind, string $now): int
    {
        return Db::insert('call_logs', [
            'room_id'         => $roomId,
            'caller_id'       => $callerId,
            'callee_id'       => $calleeId,
            'status'          => self::STATUS_INITIATED,
            'network_type'    => null,
            'end_reason'      => null,
            'started_at'      => $now,
            'answered_at'     => null,
            'ended_at'        => null,
            'duration_seconds'=> 0,
            'created_at'      => $now,
        ]);
    }

    /** The peer picked up. */
    public static function markAnswered(int $roomId, string $now): void
    {
        Db::update(
            'call_logs',
            ['status' => self::STATUS_ANSWERED, 'answered_at' => $now],
            '`room_id` = ? AND `answered_at` IS NULL',
            [$roomId]
        );
    }

    /**
     * Finalise the call log row.
     *
     * The row is inserted when it is missing so that a call started before
     * this feature existed still produces a history entry.
     */
    public static function finish(int $roomId, string $reason, string $now): void
    {
        $log = Db::one('SELECT * FROM `call_logs` WHERE `room_id` = ? ORDER BY `id` DESC LIMIT 1', [$roomId]);
        if ($log === null) {
            return;
        }

        $startedAt = $log['started_at'] !== null ? (int) strtotime((string) $log['started_at']) : (int) strtotime($now);
        $answeredAt = $log['answered_at'] !== null ? (int) strtotime((string) $log['answered_at']) : null;
        $duration = max(0, (int) strtotime($now) - ($answeredAt ?? $startedAt));

        $status = match ($reason) {
            'declined' => self::STATUS_DECLINED,
            'missed'   => self::STATUS_MISSED,
            'failed'   => self::STATUS_FAILED,
            default    => $answeredAt === null ? self::STATUS_MISSED : self::STATUS_COMPLETED,
        };

        Db::update('call_logs', [
            'status'           => $status,
            'end_reason'       => substr($reason, 0, 64),
            'ended_at'         => $now,
            'duration_seconds' => $duration,
        ], '`id` = ?', [(int) $log['id']]);
    }

    /**
     * The call log of one user (as caller or as callee), newest first.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function forUser(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `call_logs` WHERE `caller_id` = ? OR `callee_id` = ?',
            [$userId, $userId],
            0
        );

        $rows = Db::all(
            'SELECT `id`, `room_id`, `caller_id`, `callee_id`, `status`, `network_type`, `end_reason`,
                    `started_at`, `answered_at`, `ended_at`, `duration_seconds`, `created_at`
               FROM `call_logs`
              WHERE `caller_id` = ? OR `callee_id` = ?
              ORDER BY `id` DESC
              LIMIT ? OFFSET ?',
            [$userId, $userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row, $userId);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Store the quality feedback of a call.
     *
     * @return array<string,mixed>
     */
    public static function addFeedback(int $logId, int $userId, string $networkType): array
    {
        $log = Db::one('SELECT * FROM `call_logs` WHERE `id` = ? LIMIT 1', [$logId]);
        if ($log === null) {
            throw HttpException::notFound('That call does not exist.');
        }
        if ((int) $log['caller_id'] !== $userId && (int) $log['callee_id'] !== $userId) {
            throw HttpException::forbidden('That call is not yours.');
        }

        Db::update('call_logs', ['network_type' => substr($networkType, 0, 32)], '`id` = ?', [$logId]);

        return [
            'id'           => $logId,
            'network_type' => substr($networkType, 0, 32),
        ];
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private static function shape(array $row, int $viewerId): array
    {
        $callerId = (int) ($row['caller_id'] ?? 0);
        $calleeId = (int) ($row['callee_id'] ?? 0);
        $peerId = $callerId === $viewerId ? $calleeId : $callerId;

        return [
            'id'               => (int) $row['id'],
            'room_code'        => $row['room_id'] === null ? null : self::roomCode((int) $row['room_id']),
            'direction'        => $callerId === $viewerId ? 'outgoing' : 'incoming',
            'peer_id'          => $peerId > 0 ? $peerId : null,
            'status'           => (string) $row['status'],
            'network_type'     => $row['network_type'],
            'end_reason'       => $row['end_reason'],
            'started_at'       => $row['started_at'],
            'answered_at'      => $row['answered_at'],
            'ended_at'         => $row['ended_at'],
            'duration_seconds' => (int) $row['duration_seconds'],
            'created_at'       => (string) $row['created_at'],
        ];
    }

    /** The (unguessable) code of a room - never the numeric id. */
    private static function roomCode(int $roomId): ?string
    {
        $code = Db::val('SELECT `room_code` FROM `rooms` WHERE `id` = ? LIMIT 1', [$roomId]);
        return $code === null ? null : (string) $code;
    }
}
