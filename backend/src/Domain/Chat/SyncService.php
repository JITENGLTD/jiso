<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;
use App\Core\Settings;

/**
 * The single delta endpoint of the mobile client.
 *
 * The web client asks for one thing at a time: the conversations, then the
 * messages of the open chat, then the notifications. A phone that is
 * backgrounded asks the same questions every few seconds, and on a shared
 * host every question costs a process of its own.
 *
 * This service answers all of them with one request:
 *
 *   GET /api/v1/sync?cursor_messages=123&cursor_notifications=45
 *
 * The cursor of a collection is the id of the newest item the client has
 * seen. The answer holds everything that happened after it and the new
 * cursors. An empty answer is smaller than a kilobyte, so the poll is
 * cheap on the server and cheap on the battery.
 *
 * The cursor is per collection and not one number for the whole account:
 * a message and a notification have their own id sequences, and mixing
 * them would make one of the two jump.
 */
final class SyncService
{
    /** How many items one collection may carry in one answer. */
    public const LIMIT = 50;

    /**
     * The delta of one user.
     *
     * @param array<string,mixed> $cursors the cursor of every collection
     * @return array<string,mixed>
     */
    public static function delta(int $userId, array $cursors): array
    {
        $out = [
            'conversations' => [],
            'messages'      => [],
            'notifications' => [],
            'calls'         => [],
            'statuses'      => [],
            'server_time'   => gmdate('c'),
        ];

        $conversationCursor = self::cursor($cursors, 'conversations');
        $messageCursor      = self::cursor($cursors, 'messages');
        $notificationCursor = self::cursor($cursors, 'notifications');
        $callCursor         = self::cursor($cursors, 'calls');
        $statusCursor       = self::cursor($cursors, 'statuses');

        // --- The conversations of the user --------------------------------
        // The list is ordered by the last activity, so a new message that
        // bumps a conversation must move it to the top. The cursor of this
        // collection is therefore the activity time of the conversation and
        // not its id.
        $conversations = ConversationService::listForUser($userId, false, self::LIMIT, 0);
        $changed = [];
        foreach ($conversations as $conversation) {
            $activity = (string) ($conversation['last_activity_at'] ?? $conversation['updated_at'] ?? '');
            if ($activity === '') {
                $changed[] = $conversation;
                continue;
            }
            // A phone without a cursor gets the whole list; a phone with a
            // cursor only gets the conversations that moved since.
            if ($conversationCursor === '' || $activity > $conversationCursor) {
                $changed[] = $conversation;
            }
        }
        $out['conversations'] = array_slice($changed, 0, self::LIMIT);
        $out['cursor_conversations'] = self::latestTimestamp($out['conversations'], 'last_activity_at', $conversationCursor);

        // --- The messages of every conversation the user is in -----------
        if (self::allowed($userId, 'chat.text')) {
            $out['messages'] = self::messages($userId, $messageCursor);
        }
        $out['cursor_messages'] = $out['messages'] === []
            ? $messageCursor
            : (int) $out['messages'][count($out['messages']) - 1]['id'];

        // --- The notifications -------------------------------------------
        if (self::allowed($userId, 'notifications.in_app')) {
            $rows = Db::all(
                'SELECT * FROM `notifications` WHERE `user_id` = ? AND `id` > ? ORDER BY `id` ASC LIMIT ?',
                [$userId, $notificationCursor, self::LIMIT]
            );
            foreach ($rows as $row) {
                $out['notifications'][] = [
                    'id'         => (int) $row['id'],
                    'type'       => (string) $row['type'],
                    'title'      => (string) $row['title'],
                    'body'       => (string) $row['body'],
                    'data'       => self::decode((string) ($row['data'] ?? '')),
                    'actor_id'   => $row['actor_id'] === null ? null : (int) $row['actor_id'],
                    'conversation_id' => $row['conversation_id'] === null ? null : (int) $row['conversation_id'],
                    'message_id' => $row['message_id'] === null ? null : (int) $row['message_id'],
                    'read_at'    => $row['read_at'],
                    'created_at' => (string) $row['created_at'],
                ];
            }
            $out['cursor_notifications'] = $out['notifications'] === []
                ? $notificationCursor
                : (int) $out['notifications'][count($out['notifications']) - 1]['id'];
        } else {
            $out['cursor_notifications'] = $notificationCursor;
        }

        // --- The calls that are new for the phone ------------------------
        if (self::allowed($userId, 'calls.history')) {
            $out['calls'] = self::calls($userId, $callCursor);
        }
        $out['cursor_calls'] = $out['calls'] === []
            ? $callCursor
            : (int) $out['calls'][count($out['calls']) - 1]['id'];

        // --- The statuses of the contacts --------------------------------
        if (self::allowed($userId, 'status.view')) {
            $out['statuses'] = self::statuses($userId, $statusCursor);
        }
        $out['cursor_statuses'] = $out['statuses'] === []
            ? $statusCursor
            : (int) $out['statuses'][count($out['statuses']) - 1]['id'];

        // The version of the settings registry, so the phone knows when it
        // has to fetch the feature flags again.
        $out['features_version'] = Settings::version();

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The cursor of one collection.
     */
    private static function cursor(array $cursors, string $name): string
    {
        $value = $cursors[$name] ?? '';
        if (is_int($value)) {
            return (string) $value;
        }
        return trim((string) $value);
    }

    /**
     * Whether the user may use a feature.
     *
     * The server decides, never the phone: a feature that is off for this
     * account is not in the answer at all.
     */
    private static function allowed(int $userId, string $feature): bool
    {
        try {
            return Settings::enabled($feature, $userId);
        } catch (\Throwable $e) {
            // A broken flag must not break the sync. The feature is simply
            // left out of the answer.
            return false;
        }
    }

    /**
     * The messages of every conversation the user is a member of.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function messages(int $userId, string $cursor): array
    {
        $since = (int) $cursor;
        $rows = Db::all(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
               FROM `messages` m
               JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ? AND cm.`status` = ?
               LEFT JOIN `users` u ON u.`id` = m.`sender_id`
               LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
               WHERE m.`id` > ? AND m.`deleted_at` IS NULL
               ORDER BY m.`id` ASC LIMIT ?',
            [$userId, 'active', $since, self::LIMIT]
        );

        if ($rows === []) {
            return [];
        }

        return MessageService::shapeMany($rows, $userId);
    }

    /**
     * The calls the user is part of that are new for it.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function calls(int $userId, string $cursor): array
    {
        $since = (int) $cursor;
        $rows = Db::all(
            'SELECT c.*, r.`room_code` AS `room_code`, r.`kind` AS `kind`
               FROM `call_logs` c
               LEFT JOIN `rooms` r ON r.`id` = c.`room_id`
               WHERE c.`id` > ? AND (c.`caller_id` = ? OR c.`callee_id` = ?)
               ORDER BY c.`id` ASC LIMIT ?',
            [$since, $userId, $userId, self::LIMIT]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'         => (int) $row['id'],
                'type'       => (string) ($row['kind'] ?? 'video'),
                'status'     => (string) ($row['status'] ?? ''),
                'room_code'  => $row['room_code'] ?? null,
                'caller_id'  => $row['caller_id'] === null ? null : (int) $row['caller_id'],
                'callee_id'  => $row['callee_id'] === null ? null : (int) $row['callee_id'],
                'started_at' => $row['started_at'] ?? null,
                'ended_at'   => $row['ended_at'] ?? null,
                'duration_seconds' => (int) ($row['duration_seconds'] ?? 0),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * The statuses of the contacts that are new for the phone.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function statuses(int $userId, string $cursor): array
    {
        $since = (int) $cursor;
        $rows = Db::all(
            'SELECT s.* FROM `statuses` s
               JOIN `contacts` c ON c.`contact_id` = s.`user_id` AND c.`owner_id` = ? AND c.`status` = ?
               WHERE s.`id` > ? AND s.`expires_at` > ?
               ORDER BY s.`id` ASC LIMIT ?',
            [$userId, $since, Db::now(), self::LIMIT]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'         => (int) $row['id'],
                'user_id'    => (int) $row['user_id'],
                'type'       => (string) ($row['type'] ?? 'text'),
                'body'       => $row['body'] ?? null,
                'media_id'   => $row['media_id'] === null ? null : (int) $row['media_id'],
                'expires_at' => $row['expires_at'] ?? null,
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * The newest timestamp of a list of rows.
     */
    private static function latestTimestamp(array $rows, string $field, string $fallback): string
    {
        $latest = $fallback;
        foreach ($rows as $row) {
            $value = (string) ($row[$field] ?? '');
            if ($value !== '' && $value > $latest) {
                $latest = $value;
            }
        }
        return $latest;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function decode(string $json): ?array
    {
        if ($json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }
}
