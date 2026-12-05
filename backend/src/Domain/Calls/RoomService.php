<?php
declare(strict_types=1);

namespace App\Domain\Calls;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Call rooms.
 *
 * A room is the shared state of one 1-on-1 call: it owns the participant
 * list, the signalling channel and the call log row.
 *
 * Security notes
 *   - The room is addressed by an UNGUESSABLE code (ROOM_ID_BYTES of random
 *     bytes, hex encoded). The numeric primary key is never exposed, so a
 *     caller cannot enumerate other people's calls.
 *   - A room holds AT MOST two participants. A third join is rejected with
 *     409 ROOM_FULL.
 *   - Only participants may read or write the room.
 */
final class RoomService
{
    public const STATUS_WAITING = 'waiting';
    public const STATUS_ACTIVE  = 'active';
    public const STATUS_ENDED   = 'ended';

    public const ROLE_CALLER = 'caller';
    public const ROLE_CALLEE = 'callee';

    public const KIND_AUDIO = 'audio';
    public const KIND_VIDEO = 'video';

    /** A room never holds more than two participants (caller + callee). */
    public const MAX_PARTICIPANTS = 2;

    /**
     * How long a finished room may still be joined. The peer may still be
     * ringing when the other side hangs up, so the room stays joinable for a
     * short while - after that it is stale and refused.
     */
    public const JOIN_GRACE_SECONDS = 120;

    /** A room nobody joined dies after this many seconds. */
    public const ROOM_MAX_AGE_SECONDS = 900;

    /* ------------------------------------------------------------------ */
    /* Creation                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Create a room owned by the caller.
     *
     * @param int|null $calleeId       the invited peer (may be null)
     * @param string    $kind           'audio' | 'video'
     * @param int|null $conversationId optional chat the call belongs to
     *
     * @return array<string,mixed> the public room state
     */
    public static function create(int $callerId, ?int $calleeId, string $kind, ?int $conversationId = null): array
    {
        $now = Db::now();
        $code = self::generateCode();

        $roomId = Db::insert('rooms', [
            'room_code'      => $code,
            'owner_id'       => $callerId,
            'participant_id' => $calleeId,
            'status'         => self::STATUS_WAITING,
            'kind'           => $kind,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        // The caller is participant #1 from the very beginning.
        Db::insert('room_participants', [
            'room_id'   => $roomId,
            'user_id'   => $callerId,
            'role'      => self::ROLE_CALLER,
            'joined_at' => $now,
        ]);

        CallLogService::start($roomId, $callerId, $calleeId, $kind, $now);

        return self::stateByRoomId($roomId, $callerId);
    }

    /**
     * Build an unguessable room code.
     *
     * ROOM_ID_BYTES bytes of CSPRNG output are hex encoded: 16 bytes (the
     * shipped default) produce 32 hex characters = 128 bits of entropy. A
     * sequential id would let anybody walk the room table.
     */
    public static function generateCode(): string
    {
        $bytes = max(16, (int) Config::int('ROOM_ID_BYTES', 16));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = bin2hex(random_bytes($bytes));
            if (!Db::exists('rooms', '`room_code` = ?', [$code])) {
                return $code;
            }
        }

        // 5 collisions in a row on 128 bits is impossible; fail loudly anyway.
        throw new \RuntimeException('Unable to generate a unique room code.');
    }

    /* ------------------------------------------------------------------ */
    /* Lookup                                                              */
    /* ------------------------------------------------------------------ */

    /** @return array<string,mixed>|null */
    public static function find(string $code): ?array
    {
        return Db::one('SELECT * FROM `rooms` WHERE `room_code` = ? LIMIT 1', [trim($code)]);
    }

    /**
     * Load a room and make sure the caller participates in it.
     *
     * @throws HttpException 404 when the room is unknown, 403 when the caller
     *                        is not a participant
     *
     * @return array{room:array<string,mixed>,participant:array<string,mixed>}
     */
    public static function requireParticipant(string $code, int $userId): array
    {
        $room = self::find($code);
        if ($room === null) {
            throw HttpException::notFound('That call does not exist.');
        }
        $participant = Db::one(
            'SELECT * FROM `room_participants` WHERE `room_id` = ? AND `user_id` = ? LIMIT 1',
            [(int) $room['id'], $userId]
        );
        if ($participant === null) {
            // The invited peer is the other side of the call even before they
            // join: they have to be able to refuse it. The room was created
            // for them, so the invitation itself makes them a participant.
            $invited = $room['participant_id'] === null ? null : (int) $room['participant_id'];
            if ($invited !== null && $invited === $userId) {
                return [
                    'room' => $room,
                    'participant' => [
                        'room_id'    => (int) $room['id'],
                        'user_id'    => $userId,
                        'role'       => self::ROLE_CALLEE,
                        'joined_at'  => null,
                        'left_at'    => null,
                        'invited'    => true,
                    ],
                ];
            }
            throw HttpException::forbidden('You are not part of this call.');
        }
        return ['room' => $room, 'participant' => $participant];
    }

    /**
     * The participants of a room that are still present (left_at IS NULL).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function activeParticipants(int $roomId): array
    {
        return Db::all(
            'SELECT * FROM `room_participants` WHERE `room_id` = ? AND `left_at` IS NULL ORDER BY `id` ASC',
            [$roomId]
        );
    }

    /** The other participant of a room (null when the caller is alone). */
    public static function peerId(int $roomId, int $userId): ?int
    {
        foreach (self::activeParticipants($roomId) as $participant) {
            if ((int) $participant['user_id'] !== $userId) {
                return (int) $participant['user_id'];
            }
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Join / leave / end                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * The second participant joins the room.
     *
     * @return array<string,mixed> the public room state
     */
    public static function join(string $code, int $userId): array
    {
        $room = self::find($code);
        if ($room === null) {
            throw HttpException::notFound('That call does not exist.');
        }

        $roomId = (int) $room['id'];

        // Already in? Return the state instead of failing - the client may
        // retry a join after a flaky connection.
        $existing = Db::one(
            'SELECT * FROM `room_participants` WHERE `room_id` = ? AND `user_id` = ? LIMIT 1',
            [$roomId, $userId]
        );
        if ($existing !== null) {
            return self::stateByRoomId($roomId, $userId);
        }

        self::assertJoinable($room);

        $active = self::activeParticipants($roomId);
        if (count($active) >= self::MAX_PARTICIPANTS) {
            throw new HttpException(409, 'ROOM_FULL', 'This call already has two participants.');
        }

        // A room created for a specific callee is reserved for that person.
        $invited = $room['participant_id'] === null ? null : (int) $room['participant_id'];
        if ($invited !== null && $invited !== $userId) {
            throw new HttpException(409, 'ROOM_FULL', 'This call is reserved for somebody else.');
        }

        $now = Db::now();
        Db::insert('room_participants', [
            'room_id'   => $roomId,
            'user_id'   => $userId,
            'role'      => self::ROLE_CALLEE,
            'joined_at' => $now,
        ]);

        Db::update('rooms', [
            'participant_id' => $userId,
            'status'         => self::STATUS_ACTIVE,
            'started_at'     => $room['started_at'] ?? $now,
            'updated_at'     => $now,
        ], '`id` = ?', [$roomId]);

        CallLogService::markAnswered($roomId, $now);

        return self::stateByRoomId($roomId, $userId);
    }

    /**
     * Refuse joins on rooms that are stale or finished.
     *
     * @param array<string,mixed> $room
     */
    private static function assertJoinable(array $room): void
    {
        $endedAt = $room['ended_at'] ?? null;
        if ($endedAt !== null && $endedAt !== '') {
            $age = time() - (int) strtotime((string) $endedAt);
            if ($age > self::JOIN_GRACE_SECONDS) {
                throw new HttpException(409, 'ROOM_ENDED', 'That call has already ended.');
            }
            throw new HttpException(409, 'ROOM_ENDED', 'That call has just ended.');
        }

        $createdAt = (int) strtotime((string) ($room['created_at'] ?? ''));
        if ($createdAt > 0 && time() - $createdAt > self::ROOM_MAX_AGE_SECONDS) {
            throw new HttpException(409, 'ROOM_EXPIRED', 'That call is too old to join.');
        }
    }

    /**
     * Leave the room.
     *
     * @return array<string,mixed> the public room state
     */
    public static function leave(string $code, int $userId): array
    {
        ['room' => $room] = self::requireParticipant($code, $userId);
        $roomId = (int) $room['id'];

        $now = Db::now();
        Db::update('room_participants', ['left_at' => $now], '`room_id` = ? AND `user_id` = ? AND `left_at` IS NULL', [$roomId, $userId]);

        // The caller hanging up ends the call for both sides.
        if ((int) $room['owner_id'] === $userId) {
            self::end($code, $userId, 'caller_left');
        }

        return self::stateByRoomId($roomId, $userId);
    }

    /**
     * End the room and finalise the call log.
     *
     * @return array<string,mixed> the public room state
     */
    public static function end(string $code, int $userId, string $reason = 'hangup'): array
    {
        ['room' => $room] = self::requireParticipant($code, $userId);
        $roomId = (int) $room['id'];

        if ((string) $room['status'] !== self::STATUS_ENDED) {
            $now = Db::now();
            Db::update('rooms', [
                'status'     => self::STATUS_ENDED,
                'ended_at'   => $now,
                'updated_at' => $now,
            ], '`id` = ?', [$roomId]);

            CallLogService::finish($roomId, $reason, $now);
            self::finishCallRecord((string) $room['room_code'], $reason, $now);
        }

        return self::stateByRoomId($roomId, $userId);
    }

    /**
     * Finalise the call record of a room.
     *
     * The call record (`calls`) and the call log of the room (`call_logs`)
     * tell the same story from two sides: the record is what the reader sees
     * in the call history, the log is what the administrator reads.
     *
     * @param string $reason
     */
    private static function finishCallRecord(string $roomCode, string $reason, string $now): void
    {
        $call = Db::one(
            'SELECT `id`, `answered_at`, `started_at` FROM `calls` WHERE `webrtc_room_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$roomCode]
        );
        if ($call === null) {
            return;
        }

        $answeredAt = $call['answered_at'] === null ? null : (int) strtotime((string) $call['answered_at']);
        $startedAt = $answeredAt ?? (int) strtotime((string) ($call['started_at'] ?? $now));
        $duration = max(0, (int) strtotime($now) - $startedAt);

        $status = match ($reason) {
            'declined' => 'rejected',
            'missed'   => 'missed',
            'failed'   => 'failed',
            default    => $answeredAt === null ? 'missed' : 'completed',
        };

        Db::update('calls', [
            'status'           => $status,
            'ended_at'         => $now,
            'duration_seconds' => $duration,
            'end_reason'       => substr($reason, 0, 40),
            'updated_at'       => $now,
        ], '`id` = ?', [(int) $call['id']]);
    }

    /* ------------------------------------------------------------------ */
    /* State                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The full state of a room as seen by one participant.
     *
     * @return array<string,mixed>
     */
    public static function stateByRoomId(int $roomId, int $viewerId): array
    {
        $room = Db::one('SELECT * FROM `rooms` WHERE `id` = ? LIMIT 1', [$roomId]);
        if ($room === null) {
            throw HttpException::notFound('That call does not exist.');
        }
        return self::shape($room, $viewerId);
    }

    /**
     * @param array<string,mixed> $room
     *
     * @return array<string,mixed>
     */
    public static function shape(array $room, int $viewerId): array
    {
        $roomId = (int) $room['id'];
        $participants = self::activeParticipants($roomId);

        $now = time();
        $createdAt = (int) strtotime((string) ($room['created_at'] ?? ''));
        $startedAt = $room['started_at'] === null ? null : (int) strtotime((string) $room['started_at']);
        $endedAt = $room['ended_at'] === null ? null : (int) strtotime((string) $room['ended_at']);

        $people = [];
        foreach ($participants as $participant) {
            $people[] = [
                'user_id'   => (int) $participant['user_id'],
                'role'      => (string) $participant['role'],
                'joined_at' => (string) $participant['joined_at'],
            ];
        }

        // Why the call ended: the other side refused it, it was a normal
        // hang-up or the connection failed.
        $endReason = null;
        if ((string) $room['status'] === self::STATUS_ENDED) {
            $log = Db::one(
                'SELECT `end_reason`, `status` FROM `call_logs` WHERE `room_id` = ? ORDER BY `id` DESC LIMIT 1',
                [$roomId]
            );
            $endReason = $log === null ? null : (string) ($log['end_reason'] ?? '');
        }

        return [
            'room_code'   => (string) $room['room_code'],
            'kind'        => (string) $room['kind'],
            'status'      => (string) $room['status'],
            'is_owner'    => (int) $room['owner_id'] === $viewerId,
            'owner_id'    => (int) $room['owner_id'],
            'peer_id'     => self::peerId($roomId, $viewerId),
            'participants'=> $people,
            'end_reason'  => $endReason,
            'created_at'  => (string) $room['created_at'],
            'started_at'  => $room['started_at'],
            'ended_at'    => $room['ended_at'],
            'timers'      => [
                'age_seconds'      => $createdAt > 0 ? max(0, $now - $createdAt) : 0,
                'duration_seconds' => $startedAt !== null && $endedAt !== null
                    ? max(0, $endedAt - $startedAt)
                    : ($startedAt !== null ? max(0, $now - $startedAt) : 0),
                'waited_seconds'   => $createdAt > 0 ? max(0, $now - $createdAt) : 0,
                'expires_in'       => $endedAt !== null ? 0 : self::ROOM_MAX_AGE_SECONDS,
            ],
        ];
    }
}
