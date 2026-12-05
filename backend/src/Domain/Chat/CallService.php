<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;
use App\Core\HttpException;
use App\Domain\Calls\RoomService;
use App\Domain\Notifications\NotificationService;
use App\Domain\Notifications\PushService;

/**
 * Call infrastructure: voice/video call records and participants.
 *
 * Calls are coordinated via WebRTC (offer/answer/ICE candidates) exchanged
 * through the signaling layer. This service owns the call records and
 * participant tracking; the actual media path is peer-to-peer via TURN/STUN.
 *
 * One call is one row in `calls` and one signalling room. The room code in
 * `calls.webrtc_room_id` is the only handle the other side of the call ever
 * gets, and it is unguessable.
 */
final class CallService
{
    public const TYPE_VOICE  = 'voice';
    public const TYPE_VIDEO  = 'video';

    /** @var string[] */
    public const TYPES = [self::TYPE_VOICE, self::TYPE_VIDEO];

    public const STATUS_INITIATED  = 'initiated';
    public const STATUS_RINGING    = 'ringing';
    public const STATUS_ANSWERED   = 'answered';
    public const STATUS_COMPLETED  = 'completed';
    public const STATUS_MISSED     = 'missed';
    public const STATUS_REJECTED   = 'rejected';
    public const STATUS_CANCELLED  = 'cancelled';
    public const STATUS_BUSY       = 'busy';
    public const STATUS_TIMED_OUT  = 'timed_out';

    /** @var string[] */
    public const STATUSES = [
        self::STATUS_INITIATED,
        self::STATUS_RINGING,
        self::STATUS_ANSWERED,
        self::STATUS_COMPLETED,
        self::STATUS_MISSED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
        self::STATUS_BUSY,
        self::STATUS_TIMED_OUT,
    ];

    /** Maximum call duration in seconds (24 hours). */
    public const MAX_DURATION_SECONDS = 86400;

    /** Missed call timeout in seconds (30 seconds). */
    public const MISSED_CALL_TIMEOUT_SECONDS = 30;

    /* ------------------------------------------------------------------ */
    /* Create                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Initiate a call.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function initiate(int $callerId, array $data): array
    {
        $type = strtolower(trim((string) ($data['type'] ?? self::TYPE_VOICE)));
        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::validation(['type' => 'Must be voice or video.']);
        }

        $calleeId = isset($data['callee_id']) ? (int) $data['callee_id'] : 0;
        if ($calleeId <= 0) {
            throw HttpException::validation(['callee_id' => 'Callee is required.']);
        }
        if ($calleeId === $callerId) {
            throw HttpException::validation(['callee_id' => 'Cannot call yourself.']);
        }

        $conversationId = isset($data['conversation_id']) ? (int) $data['conversation_id'] : null;

        // The callee must exist and not be blocked.
        $callee = Db::one('SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$calleeId]);
        if ($callee === null) {
            throw HttpException::notFound('That user does not exist.');
        }

        // Privacy: can the caller message the callee?
        if (!UserPrivacySettingsService::mayMessage($calleeId, $callerId)) {
            throw HttpException::forbidden('That user does not accept messages from you.');
        }

        // Block check: caller must not be blocked by callee.
        if (Db::exists('blocked_users', '`blocker_id` = ? AND `blocked_id` = ?', [$calleeId, $callerId])) {
            throw HttpException::forbidden('That user has blocked you.');
        }

        // Check for an existing active call between these two.
        $existing = Db::one(
            'SELECT `id`, `status` FROM `calls`
             WHERE `caller_id` = ? AND `callee_id` = ?
               AND `status` IN (?, ?, ?)
             ORDER BY `id` DESC LIMIT 1',
            [$callerId, $calleeId, self::STATUS_INITIATED, self::STATUS_RINGING, self::STATUS_ANSWERED]
        );
        if ($existing !== null) {
            throw HttpException::conflict('There is already an active call between you.');
        }

        $webrtcRoomId = 'call_' . $callerId . '_' . $calleeId . '_' . Db::now();

        $now = Db::now();

        // The signalling room is the shared state of the call: the caller and
        // the callee meet there and exchange their offers. The room code is
        // the only thing the callee ever needs, and it is unguessable.
        $room = RoomService::create($callerId, $calleeId, $type === self::TYPE_VIDEO ? RoomService::KIND_VIDEO : RoomService::KIND_AUDIO, $conversationId);
        $webrtcRoomId = (string) ($room['room_code'] ?? $webrtcRoomId);

        $callId = Db::insert('calls', [
            'conversation_id' => $conversationId,
            'caller_id'       => $callerId,
            'callee_id'       => $calleeId,
            'type'            => $type,
            'status'          => self::STATUS_INITIATED,
            'started_at'      => $now,
            'ended_at'        => null,
            'duration_seconds' => 0,
            'end_reason'      => null,
            'webrtc_room_id'  => $webrtcRoomId,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        // Add caller as a participant.
        self::addParticipant($callId, $callerId);

        // Notify callee via push (the notification service handles delivery).
        $callerName = (string) (Db::one('SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1', [$callerId])['username'] ?? 'Someone');
        NotificationService::notifyOne(
            $calleeId,
            NotificationService::TYPE_CALL,
            'Incoming call',
            $callerName,
            ['call_id' => $callId, 'type' => $type, 'caller_id' => $callerId, 'webrtc_room_id' => $webrtcRoomId]
        );

        // The phone of the callee is woken up with the push of the call.
        // It travels over the VoIP token, because that is the only push
        // iOS accepts for a call that comes in while the app is closed.
        PushService::queueCall(
            $calleeId,
            'Incoming call',
            $callerName,
            ['call_id' => $callId, 'type' => $type, 'caller_id' => $callerId, 'webrtc_room_id' => $webrtcRoomId]
        );

        return self::shape(
            (array) (Db::one('SELECT * FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]) ?? []),
            $callerId
        );
    }

    /* ------------------------------------------------------------------ */
    /* Call lifecycle                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Update the call status (ringing, answered, missed, rejected, etc.).
     */
    public static function updateStatus(int $callId, int $userId, string $status): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Invalid call status.']);
        }

        $call = Db::one('SELECT * FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]);
        if ($call === null) {
            throw HttpException::notFound('Call not found.');
        }

        $now = Db::now();
        $data = ['status' => $status, 'updated_at' => $now];

        if ($status === self::STATUS_ANSWERED) {
            $data['answered_at'] = $now;
        } elseif (in_array($status, [self::STATUS_MISSED, self::STATUS_REJECTED, self::STATUS_CANCELLED, self::STATUS_BUSY, self::STATUS_TIMED_OUT], true)) {
            $data['ended_at'] = $now;
            $data['end_reason'] = $status;
        }

        Db::update('calls', $data, '`id` = ?', [$callId]);

        // If answered, update participants.
        if ($status === self::STATUS_ANSWERED) {
            $participant = Db::one(
                'SELECT `id` FROM `call_participants` WHERE `call_id` = ? AND `user_id` = ? LIMIT 1',
                [$callId, $userId]
            );
            if ($participant !== null) {
                Db::update('call_participants', ['joined_at' => $now], '`id` = ?', [(int) $participant['id']]);
            } else {
                self::addParticipant($callId, $userId, $now);
            }
        }

        return ['call_id' => $callId, 'status' => $status];
    }

    /**
     * End a call (hangup).
     */
    public static function end(int $callId, int $userId, string $endReason = 'caller_hangup'): array
    {
        $call = Db::one('SELECT * FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]);
        if ($call === null) {
            throw HttpException::notFound('Call not found.');
        }

        $now = Db::now();
        $duration = 0;
        $answered = false;
        if ((string) ($call['answered_at'] ?? '') !== '') {
            $answered = true;
            $answeredAt = strtotime((string) $call['answered_at']);
            $ended = time();
            $duration = max(0, $ended - $answeredAt);
        }

        // A call that was answered and then ended normally is a completed
        // call; one that was never answered is a missed call.
        $status = $answered ? self::STATUS_COMPLETED : self::STATUS_MISSED;

        Db::update('calls', [
            'status'        => $status,
            'ended_at'      => $now,
            'duration_seconds' => $duration,
            'end_reason'    => $endReason,
            'updated_at'    => $now,
        ], '`id` = ?', [$callId]);

        // Mark all participants as left.
        Db::update('call_participants', ['left_at' => $now], '`call_id` = ? AND `left_at` IS NULL', [$callId]);

        return [
            'call_id'          => $callId,
            'status'           => $status,
            'duration_seconds' => $duration,
            'ended_at'         => $now,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Participants                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Add a participant to a call.
     */
    public static function addParticipant(int $callId, int $userId, ?string $joinedAt = null): void
    {
        $exists = Db::exists('call_participants', '`call_id` = ? AND `user_id` = ?', [$callId, $userId]);
        if ($exists) {
            return;
        }
        Db::insert('call_participants', [
            'call_id'         => $callId,
            'user_id'         => $userId,
            'joined_at'       => $joinedAt ?? Db::now(),
            'left_at'         => null,
            'duration_seconds' => 0,
            'is_muted'        => 0,
            'is_video_on'     => 1,
            'device'          => null,
        ]);
    }

    /**
     * Update participant state (mute, video, device).
     */
    public static function updateParticipant(int $callId, int $userId, array $changes): void
    {
        $allowed = ['is_muted', 'is_video_on', 'device'];
        $data = [];
        foreach ($changes as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            if ($key === 'is_muted' || $key === 'is_video_on') {
                $data[$key] = $this->toBool($value) ? 1 : 0;
            } else {
                $data[$key] = (string) $value;
            }
        }
        if ($data !== []) {
            Db::update('call_participants', $data, '`call_id` = ? AND `user_id` = ?', [$callId, $userId]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Query                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Get a call by ID (participant only).
     */
    public static function find(int $callId, int $userId): ?array
    {
        $call = Db::one('SELECT * FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]);
        if ($call === null) {
            return null;
        }
        // Only participants may view a call.
        $isParticipant = Db::exists('call_participants', '`call_id` = ? AND `user_id` = ?', [$callId, $userId]);
        if (!$isParticipant && (int) ($call['caller_id'] ?? 0) !== $userId && (int) ($call['callee_id'] ?? 0) !== $userId) {
            return null;
        }
        return $call;
    }

    /**
     * Get call history for a user.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function history(int $userId, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT c.*, u.`username` AS `caller_username`,
                   p.`display_name` AS `caller_name`
             FROM `calls` c
             JOIN `users` u ON u.`id` = c.`caller_id`
             LEFT JOIN `profiles` p ON p.`user_id` = c.`caller_id`
             WHERE (c.`caller_id` = ? OR c.`callee_id` = ?)
             ORDER BY c.`created_at` DESC
             LIMIT ? OFFSET ?',
            [$userId, $userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $shaped = self::shape($row, $userId);
            $shaped['caller_username'] = $row['caller_username'] ?? null;
            $shaped['caller_name'] = $row['caller_name'] ?? null;
            $items[] = $shaped;
        }

        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `calls` WHERE `caller_id` = ? OR `callee_id` = ?',
            [$userId, $userId], 0
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Get active calls for a user (currently ringing or initiated).
     */
    public static function active(int $userId): array
    {
        $rows = Db::all(
            'SELECT * FROM `calls`
             WHERE (`caller_id` = ? OR `callee_id` = ?)
               AND `status` IN (?, ?)
             ORDER BY `created_at` DESC',
            [$userId, $userId, self::STATUS_INITIATED, self::STATUS_RINGING]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shape($row, $userId);
        }
        return $out;
    }

    /**
     * The calls that are ringing for the reader.
     *
     * A call nobody answered within the timeout is a missed call, so it
     * leaves the ringing list and shows up in the history instead.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function incoming(int $userId): array
    {
        $rows = Db::all(
            'SELECT * FROM `calls`
             WHERE `callee_id` = ?
               AND `status` IN (?, ?)
               AND `created_at` >= ?
             ORDER BY `created_at` DESC',
            [$userId, self::STATUS_INITIATED, self::STATUS_RINGING, self::ringingCutoff()]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shape($row, $userId);
        }
        return $out;
    }

    /**
     * The moment a call stops ringing.
     */
    private static function ringingCutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::MISSED_CALL_TIMEOUT_SECONDS);
    }

    /**
     * The other side of the call, as the reader sees them.
     *
     * @return array<string,mixed>|null
     */
    public static function peerCard(int $callId, int $viewerId): ?array
    {
        $call = Db::one('SELECT `caller_id`, `callee_id` FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]);
        if ($call === null) {
            return null;
        }
        $callerId = (int) $call['caller_id'];
        $calleeId = $call['callee_id'] === null ? 0 : (int) $call['callee_id'];
        $peerId = $callerId === $viewerId ? $calleeId : $callerId;
        if ($peerId <= 0) {
            return null;
        }

        $user = Db::one(
            'SELECT `id`, `username` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$peerId]
        );
        if ($user === null) {
            return null;
        }
        $profile = Db::one('SELECT `display_name`, `avatar_path` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$peerId]);

        return [
            'id'         => (int) $user['id'],
            'username'   => (string) $user['username'],
            'name'       => (string) ($profile['display_name'] ?? ''),
            'avatar_url' => $profile['avatar_path'] ?? null,
        ];
    }

    /**
     * Answer a call: the reader joins the room and the call is answered.
     *
     * @return array<string,mixed>
     */
    public static function accept(int $callId, int $userId): array
    {
        $call = self::find($callId, $userId);
        if ($call === null) {
            throw HttpException::notFound('Call not found.');
        }
        if ((int) $call['callee_id'] !== $userId) {
            throw HttpException::forbidden('This call is not yours to answer.');
        }
        if (!in_array((string) $call['status'], [self::STATUS_INITIATED, self::STATUS_RINGING], true)) {
            throw HttpException::badRequest('That call has already ended.');
        }

        $code = (string) ($call['webrtc_room_id'] ?? '');
        if ($code !== '') {
            // Joining the room is what makes the peer visible to the
            // signalling layer: without it the offer has nowhere to go.
            RoomService::join($code, $userId);
        }

        self::updateStatus($callId, $userId, self::STATUS_ANSWERED);

        return [
            'call' => self::shape((array) (Db::one('SELECT * FROM `calls` WHERE `id` = ? LIMIT 1', [$callId]) ?? $call), $userId),
            'room_code' => $code,
        ];
    }

    /**
     * Refuse a call: the room ends and the caller is told why.
     *
     * @return array<string,mixed>
     */
    public static function decline(int $callId, int $userId): array
    {
        $call = self::find($callId, $userId);
        if ($call === null) {
            throw HttpException::notFound('Call not found.');
        }
        if ((int) $call['callee_id'] !== $userId) {
            throw HttpException::forbidden('This call is not yours to refuse.');
        }

        $now = Db::now();
        Db::update('calls', [
            'status'     => self::STATUS_REJECTED,
            'ended_at'   => $now,
            'end_reason' => 'declined',
            'updated_at' => $now,
        ], '`id` = ?', [$callId]);
        Db::update('call_participants', ['left_at' => $now], '`call_id` = ? AND `left_at` IS NULL', [$callId]);

        $code = (string) ($call['webrtc_room_id'] ?? '');
        if ($code !== '') {
            try {
                RoomService::end($code, $userId, 'declined');
            } catch (\Throwable) {
                // The room may already be gone; the call row carries the truth.
            }
        }

        return ['call_id' => $callId, 'status' => self::STATUS_REJECTED];
    }

    /**
     * Shape a call row for the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shape(array $row, int $viewerId): array
    {
        $callerId = (int) ($row['caller_id'] ?? 0);
        $calleeId = $row['callee_id'] === null ? null : (int) $row['callee_id'];
        $peerId = $callerId === $viewerId ? (int) ($calleeId ?? 0) : $callerId;

        $peer = null;
        if ($peerId > 0) {
            $user = Db::one(
                'SELECT `id`, `username` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
                [$peerId]
            );
            if ($user !== null) {
                $profile = Db::one('SELECT `display_name`, `avatar_path` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$peerId]);
                $peer = [
                    'id'         => (int) $user['id'],
                    'username'   => (string) $user['username'],
                    'name'       => (string) ($profile['display_name'] ?? ''),
                    'avatar_url' => $profile['avatar_path'] ?? null,
                ];
            }
        }

        return [
            'id'               => (int) ($row['id'] ?? 0),
            'caller_id'        => $callerId,
            'callee_id'        => $calleeId,
            'conversation_id'  => $row['conversation_id'] === null ? null : (int) $row['conversation_id'],
            'type'             => (string) ($row['type'] ?? self::TYPE_VOICE),
            'status'           => (string) ($row['status'] ?? ''),
            'started_at'       => (string) ($row['started_at'] ?? ''),
            'answered_at'      => $row['answered_at'] ?? null,
            'ended_at'         => $row['ended_at'] ?? null,
            'duration_seconds' => (int) ($row['duration_seconds'] ?? 0),
            'end_reason'       => $row['end_reason'] ?? null,
            'webrtc_room_id'   => $row['webrtc_room_id'] ?? null,
            'room_code'        => $row['webrtc_room_id'] ?? null,
            'created_at'       => (string) ($row['created_at'] ?? ''),
            'direction'        => $callerId === $viewerId ? 'outgoing' : 'incoming',
            'is_caller'        => $callerId === $viewerId,
            'peer'             => $peer,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value !== 0;
        }
        $s = strtolower(trim((string) $value));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }
}
