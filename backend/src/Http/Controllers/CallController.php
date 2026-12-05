<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Chat\CallService;

/**
 * Call endpoints: initiate, answer, reject, end, history.
 */
final class CallController extends Controller
{
    /**
     * POST /api/v1/calls - initiate a voice/video call.
     */
    public function initiate(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'type'           => 'required|string|max:10',
            'callee_id'      => 'required|integer',
            'conversation_id' => 'nullable|integer',
        ]);

        $call = CallService::initiate($userId, [
            'type'           => (string) $data['type'],
            'callee_id'      => (int) $data['callee_id'],
            'conversation_id' => isset($data['conversation_id']) ? (int) $data['conversation_id'] : null,
        ]);

        return ['call' => $call, '_status' => 201];
    }

    /**
     * POST /api/v1/calls/{id}/status - update call status (ringing, answered, missed, etc.).
     */
    public function updateStatus(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);
        $data = $this->validate($request, [
            'status' => 'required|string|max:24',
        ]);

        $result = CallService::updateStatus($callId, $userId, (string) $data['status']);

        return $result;
    }

    /**
     * POST /api/v1/calls/{id}/end - end a call.
     */
    public function end(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);
        $data = $this->validate($request, [
            'end_reason' => 'nullable|string|max:40',
        ]);

        $result = CallService::end($callId, $userId, (string) ($data['end_reason'] ?? 'caller_hangup'));

        return $result;
    }

    /**
     * GET /api/v1/calls/{id} - get a call by ID.
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);

        $call = CallService::find($callId, $userId);
        if ($call === null) {
            throw HttpException::notFound('Call not found.');
        }

        return ['call' => $call];
    }

    /**
     * GET /api/v1/calls/history - call history for the user.
     */
    public function history(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = CallService::history($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * GET /api/v1/calls/active - active (ringing/initiated) calls for the user.
     */
    public function active(Request $request): array
    {
        $userId = $this->userId();

        $calls = CallService::active($userId);

        return ['calls' => $calls];
    }

    /**
     * GET /api/v1/calls/incoming - the calls that are ringing right now.
     *
     * The app polls this endpoint while it is open, so the other side of a
     * call hears the ring and sees who is calling.
     */
    public function incoming(Request $request): array
    {
        $userId = $this->userId();

        return ['calls' => CallService::incoming($userId)];
    }

    /**
     * POST /api/v1/calls/{id}/accept - answer a call.
     */
    public function accept(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);

        return CallService::accept($callId, $userId);
    }

    /**
     * POST /api/v1/calls/{id}/decline - refuse a call.
     */
    public function decline(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);

        return CallService::decline($callId, $userId);
    }

    /**
     * POST /api/v1/calls/{id}/participant - update participant state.
     */
    public function participant(Request $request, array $params): array
    {
        $userId = $this->userId();
        $callId = (int) ($params['id'] ?? 0);
        $data = $this->validate($request, [
            'is_muted'    => 'nullable|boolean',
            'is_video_on' => 'nullable|boolean',
            'device'      => 'nullable|string|max:40',
        ]);

        $changes = [];
        if (isset($data['is_muted'])) {
            $changes['is_muted'] = $data['is_muted'];
        }
        if (isset($data['is_video_on'])) {
            $changes['is_video_on'] = $data['is_video_on'];
        }
        if (isset($data['device'])) {
            $changes['device'] = (string) $data['device'];
        }

        CallService::updateParticipant($callId, $userId, $changes);

        return ['updated' => true];
    }
}
