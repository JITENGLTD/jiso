<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Calls\CallLogService;
use App\Domain\Calls\IceService;
use App\Domain\Calls\RoomService;
use App\Domain\Calls\SignalService;
use App\Domain\Notifications\NotificationService;

/**
 * Call signalling endpoints.
 *
 * A call is a room addressed by an unguessable code. The room holds at most
 * two participants; the signalling server only brokers opaque blobs between
 * them.
 */
final class CallsController extends Controller
{
    /**
     * POST /api/v1/rooms - start a call.
     */
    public function create(Request $request): array
    {
        $data = $this->validate($request, [
            'callee_id'       => 'nullable|int',
            'kind'            => 'nullable|string|in:audio,video',
            'conversation_id' => 'nullable|int',
        ]);

        $kind = (string) ($data['kind'] ?? RoomService::KIND_VIDEO);
        $this->requireCallFeature($kind);

        $userId = $this->userId();
        $calleeId = isset($data['callee_id']) && (int) $data['callee_id'] > 0 ? (int) $data['callee_id'] : null;
        $conversationId = isset($data['conversation_id']) && (int) $data['conversation_id'] > 0 ? (int) $data['conversation_id'] : null;

        if ($calleeId !== null && $calleeId === $userId) {
            throw HttpException::validation(['callee_id' => 'You cannot call yourself.']);
        }
        if ($calleeId !== null && $this->findUser($calleeId) === null) {
            throw HttpException::validation(['callee_id' => 'That contact does not exist.']);
        }

        // A conversation may be used instead of an explicit callee: the other
        // member of a 1-on-1 chat is the person being called.
        if ($conversationId !== null) {
            $conversation = Db::one('SELECT * FROM `conversations` WHERE `id` = ? LIMIT 1', [$conversationId]);
            if ($conversation === null) {
                throw HttpException::validation(['conversation_id' => 'That conversation does not exist.']);
            }
            if (!Db::exists('conversation_members', '`conversation_id` = ? AND `user_id` = ? AND `status` = ?', [$conversationId, $userId, 'active'])) {
                throw HttpException::forbidden('You are not part of that conversation.');
            }
            if ((string) ($conversation['type'] ?? 'direct') !== 'direct') {
                // A room holds at most two participants, so only a 1-on-1
                // chat can be turned into a call.
                throw HttpException::validation(['conversation_id' => 'Calls are 1-on-1 only.']);
            }
            if ($calleeId === null) {
                $peer = Db::val(
                    'SELECT `user_id` FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` <> ? AND `status` = ? LIMIT 1',
                    [$conversationId, $userId, 'active']
                );
                $calleeId = $peer === null ? null : (int) $peer;
            }
        }

        $room = RoomService::create($userId, $calleeId, $kind, $conversationId);

        // The callee learns about the call through the notification centre.
        if ($calleeId !== null) {
            NotificationService::notify(
                [$calleeId],
                NotificationService::TYPE_CALL,
                'Incoming ' . $kind . ' call',
                'Tap to answer.',
                [
                    'feature'         => 'calls',
                    'actor_id'        => $userId,
                    'conversation_id' => $conversationId,
                    'room_code'       => $room['room_code'],
                    'kind'            => $kind,
                ]
            );
        }

        return $room;
    }

    /**
     * POST /api/v1/rooms/{code}/join - the second participant joins.
     */
    public function join(Request $request, array $params): array
    {
        $code = (string) ($params['code'] ?? '');
        $room = RoomService::find($code);
        if ($room === null) {
            throw HttpException::notFound('That call does not exist.');
        }
        $this->requireCallFeature((string) $room['kind']);

        return RoomService::join($code, $this->userId());
    }

    /**
     * POST /api/v1/rooms/{code}/leave.
     */
    public function leave(Request $request, array $params): array
    {
        return RoomService::leave((string) ($params['code'] ?? ''), $this->userId());
    }

    /**
     * POST /api/v1/rooms/{code}/end - end the call and write the call log.
     */
    public function end(Request $request, array $params): array
    {
        $reason = (string) $request->input('reason', 'hangup');
        $room = RoomService::end((string) ($params['code'] ?? ''), $this->userId(), $reason);
        return $room;
    }

    /**
     * POST /api/v1/rooms/{code}/signal - send one signal to the peer.
     */
    public function signal(Request $request, array $params): array
    {
        $userId = $this->userId();
        ['room' => $room] = RoomService::requireParticipant((string) ($params['code'] ?? ''), $userId);
        $roomId = (int) $room['id'];

        if ((string) $room['status'] === RoomService::STATUS_ENDED) {
            throw new HttpException(409, 'ROOM_ENDED', 'That call has already ended.');
        }

        $type = SignalService::normaliseType((string) $request->input('type', ''));
        if (!in_array($type, SignalService::TYPES, true)) {
            throw HttpException::validation([
                'type' => 'Choose one of: ' . implode(', ', SignalService::TYPES) . '.',
            ]);
        }

        $payload = $request->input('payload', []);
        if (is_string($payload)) {
            $payload = ['sdp' => $payload];
        }
        if (!is_array($payload)) {
            throw HttpException::validation(['payload' => 'The signal payload must be an object.']);
        }
        // A session description may arrive wrapped in an "sdp" object. It is
        // unwrapped here so the peer always gets {type, sdp}.
        if (isset($payload['sdp']) && is_array($payload['sdp'])) {
            $inner = $payload['sdp'];
            if (isset($inner['type'], $inner['sdp'])) {
                $payload = [
                    'type' => (string) $inner['type'],
                    'sdp'  => (string) $inner['sdp'],
                ];
            }
        }

        // The target is the other participant of the room.
        $peerId = RoomService::peerId($roomId, $userId);
        $requested = $request->input('to_user_id');
        $target = $requested === null ? $peerId : (int) $requested;

        if ($target === null || $target === $userId) {
            throw new HttpException(409, 'ROOM_NO_PEER', 'Nobody has joined this call yet.');
        }
        if (!Db::exists('room_participants', '`room_id` = ? AND `user_id` = ? AND `left_at` IS NULL', [$roomId, $target])) {
            throw HttpException::validation(['to_user_id' => 'That person is not in this call.']);
        }

        $stored = SignalService::send($roomId, $userId, $target, $type, $payload);

        return [
            'signal_id' => $stored['id'],
            'type'      => $stored['type'],
            'to_user_id'=> $target,
            'expires_at'=> $stored['expires_at'],
        ];
    }

    /**
     * GET /api/v1/rooms/{code}/signals - poll for new signals.
     *
     * The response is deliberately tiny: an empty poll is a few dozen bytes.
     */
    public function signals(Request $request, array $params): array
    {
        $userId = $this->userId();
        ['room' => $room] = RoomService::requireParticipant((string) ($params['code'] ?? ''), $userId);
        $roomId = (int) $room['id'];

        $since = $this->sinceId($request);
        $poll = SignalService::poll($roomId, $userId, $since);

        return $this->cursor($poll['items'], $poll['last_id']);
    }

    /**
     * GET /api/v1/rooms/{code} - the state of a call.
     */
    public function room(Request $request, array $params): array
    {
        $userId = $this->userId();
        ['room' => $room] = RoomService::requireParticipant((string) ($params['code'] ?? ''), $userId);

        return RoomService::shape($room, $userId);
    }

    /**
     * GET /api/v1/ice-config - the ICE servers with short lived credentials.
     *
     * The TURN credential is issued here and nowhere else - it is never
     * written into a JavaScript file.
     */
    public function iceConfig(Request $request): array
    {
        return IceService::config();
    }

    /**
     * GET /api/v1/calls - the call history of the caller.
     */
    public function calls(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $log = CallLogService::forUser($userId, $limit, $offset);

        return $this->collection($log['items'], $log['total'], $limit, $offset, [
            'unread_count' => NotificationService::unreadCount($userId),
        ]);
    }

    /**
     * POST /api/v1/calls/{id}/feedback - optional quality feedback.
     */
    public function feedback(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'network_type' => 'required|string|in:' . implode(',', CallLogService::NETWORK_TYPES),
        ]);

        return CallLogService::addFeedback(
            (int) ($params['id'] ?? 0),
            $this->userId(),
            (string) $data['network_type']
        );
    }

    /**
     * The feature flag that guards a call kind.
     */
    private function requireCallFeature(string $kind): void
    {
        $flag = $kind === RoomService::KIND_AUDIO ? 'calls.audio' : 'calls.video';
        if (!Settings::enabled($flag, $this->userId())) {
            throw HttpException::featureDisabled($flag);
        }
    }
}
