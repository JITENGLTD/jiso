<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Domain\Chat\SyncService;

/**
 * The delta endpoint of the mobile client.
 *
 * The web client polls one collection at a time. A phone that is
 * backgrounded polls everything at once, because on a shared host every
 * request costs a process of its own and every process of its own costs
 * the battery.
 */
final class SyncController extends Controller
{
    /**
     * GET /api/v1/sync
     *
     * The cursors arrive as query parameters, one per collection:
     *
     *   ?cursor_messages=120&cursor_notifications=45&cursor_conversations=2026-01-01 00:00:00
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();

        $cursors = [
            'conversations' => $request->query('cursor_conversations', ''),
            'messages'      => $request->query('cursor_messages', '0'),
            'notifications' => $request->query('cursor_notifications', '0'),
            'calls'         => $request->query('cursor_calls', '0'),
            'statuses'      => $request->query('cursor_statuses', '0'),
        ];

        $delta = SyncService::delta($userId, $cursors);

        // The cursors travel back in the meta block, next to the payload,
        // so the client can store them in one place.
        $meta = [];
        foreach ($delta as $key => $value) {
            if (str_starts_with($key, 'cursor_')) {
                $meta[$key] = $value;
            }
        }

        return [
            'conversations' => $delta['conversations'],
            'messages'      => $delta['messages'],
            'notifications' => $delta['notifications'],
            'calls'         => $delta['calls'],
            'statuses'      => $delta['statuses'],
            'server_time'   => $delta['server_time'],
            'features_version' => $delta['features_version'],
            '_meta'         => $meta,
        ];
    }
}
