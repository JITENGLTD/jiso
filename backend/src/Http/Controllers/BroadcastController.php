<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Domain\Broadcast\BroadcastService;

/**
 * Broadcast lists.
 *
 * One message is delivered to many contacts; every recipient receives it in
 * its own direct conversation so a reply stays private.
 */
final class BroadcastController extends Controller
{
    /**
     * GET /api/v1/broadcasts - the broadcasts of the caller.
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);

        $result = BroadcastService::listForUser($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/broadcasts - create a broadcast.
     */
    public function store(Request $request): array
    {
        $this->requireFeature('broadcast.create');
        $userId = $this->userId();

        $data = $this->validate($request, [
            'name' => 'nullable|string|max:120',
            'body' => 'nullable|string|max:4096',
            'type' => 'nullable|string|max:20',
            'media_id' => 'nullable|int',
            'recipient_ids' => 'nullable|array',
            'contact_ids' => 'nullable|array',
        ]);

        $broadcast = BroadcastService::create($userId, $data);

        return ['broadcast' => $broadcast];
    }

    /**
     * GET /api/v1/broadcasts/{id}
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $broadcastId = (int) ($params['id'] ?? 0);

        $broadcast = BroadcastService::require($broadcastId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $recipients = BroadcastService::recipients($broadcastId, $limit, $offset);

        return [
            'broadcast' => $broadcast,
            'recipients' => $recipients['items'],
            '_meta' => [
                'total' => $recipients['total'],
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + count($recipients['items'])) < $recipients['total'],
            ],
        ];
    }

    /**
     * POST /api/v1/broadcasts/{id}/recipients - add recipients.
     */
    public function addRecipients(Request $request, array $params): array
    {
        $this->requireFeature('broadcast.create');
        $userId = $this->userId();
        $broadcastId = (int) ($params['id'] ?? 0);

        $data = $this->validate($request, [
            'user_ids' => 'nullable|array',
            'recipient_ids' => 'nullable|array',
        ]);

        $ids = $data['user_ids'] ?? $data['recipient_ids'] ?? [];
        if (!is_array($ids) || $ids === []) {
            throw \App\Core\HttpException::validation(['user_ids' => 'Choose at least one recipient.']);
        }

        $broadcast = BroadcastService::addRecipients($broadcastId, $userId, $ids);

        return ['broadcast' => $broadcast];
    }

    /**
     * DELETE /api/v1/broadcasts/{id}/recipients/{userId}
     */
    public function removeRecipient(Request $request, array $params): array
    {
        $userId = $this->userId();
        $broadcastId = (int) ($params['id'] ?? 0);
        $recipientId = (int) ($params['userId'] ?? 0);

        $broadcast = BroadcastService::removeRecipient($broadcastId, $userId, $recipientId);

        return ['broadcast' => $broadcast, 'removed' => true, 'user_id' => $recipientId];
    }
}
