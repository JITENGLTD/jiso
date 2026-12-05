<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Logger;

/**
 * The in-app notification centre.
 *
 * `NotificationService::notify()` is the ONE entry point every other module
 * uses to reach a user. It applies the preferences of the recipient (per
 * feature, per chat, per group and the quiet hours) before anything is
 * written, so a notification that must not be shown is never inserted into
 * the visible list.
 *
 * The method never throws: a broken notification must not break the action
 * that produced it (sending a message, ending a call, ...).
 */
final class NotificationService
{
    /** The kinds of notification the centre understands. */
    public const TYPE_MESSAGE    = 'message';
    public const TYPE_CALL       = 'call';
    public const TYPE_MISSED_CALL = 'missed_call';
    public const TYPE_REACTION   = 'reaction';
    public const TYPE_GROUP      = 'group';
    public const TYPE_PAYMENT    = 'payment';
    public const TYPE_FOLLOW     = 'follow';
    public const TYPE_SYSTEM     = 'system';
    public const TYPE_FRIEND_REQUEST = 'friend_request';
    public const TYPE_STATUS_REACTION = 'status_reaction';
    public const TYPE_STATUS_REPLY = 'status_reply';
    public const TYPE_NEW_STATUS = 'new_status';
    public const TYPE_EMERGENCY = 'emergency';

    /**
     * Notification type -> preference feature.
     *
     * @var array<string,string>
     */
    private const FEATURE_MAP = [
        self::TYPE_MESSAGE     => 'messages',
        self::TYPE_CALL        => 'calls',
        self::TYPE_MISSED_CALL => 'calls',
        self::TYPE_REACTION    => 'reactions',
        self::TYPE_GROUP       => 'groups',
        self::TYPE_PAYMENT     => 'payments',
        self::TYPE_FOLLOW      => 'social',
        self::TYPE_SYSTEM      => 'system',
        self::TYPE_FRIEND_REQUEST => 'social',
        self::TYPE_STATUS_REACTION => 'status',
        self::TYPE_STATUS_REPLY => 'status',
        self::TYPE_NEW_STATUS => 'status',
        self::TYPE_EMERGENCY => 'emergency',
    ];

    /**
     * Notify a list of users.
     *
     * @param int[]              $userIds the recipients
     * @param string             $type    one of the TYPE_* constants
     * @param string             $title   short headline
     * @param string             $body    one line of detail
     * @param array<string,mixed> $data   payload (conversation_id, actor_id, ...)
     *
     * @return int the number of notifications added to the visible centre
     */
    public static function notify(array $userIds, string $type, string $title, string $body, array $data = []): int
    {
        $created = 0;

        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            if ($userId <= 0) {
                continue;
            }
            try {
                if (self::deliver($userId, $type, $title, $body, $data)) {
                    $created++;
                }
            } catch (\Throwable $e) {
                Logger::warning('Notification could not be created', [
                    'user_id' => $userId,
                    'type'    => $type,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        return $created;
    }

    /**
     * Notify a single user.
     *
     * @param array<string,mixed> $data
     */
    public static function notifyOne(int $userId, string $type, string $title, string $body, array $data = []): int
    {
        return self::notify([$userId], $type, $title, $body, $data);
    }

    /**
     * Apply the preferences of one user and deliver the notification.
     *
     * @param array<string,mixed> $data
     *
     * @return bool true when the notification entered the visible centre
     */
    private static function deliver(int $userId, string $type, string $title, string $body, array $data): bool
    {
        $feature = (string) ($data['feature'] ?? self::featureFor($type));
        $conversationId = isset($data['conversation_id']) ? (int) $data['conversation_id'] : null;
        $groupId = isset($data['group_id']) ? (int) $data['group_id'] : null;

        $level = Settings::resolveLevel($userId, $feature, $conversationId, $groupId);

        // "none" means the user does not want this kind of notification at
        // all: nothing is written and nothing is pushed.
        if ($level === Settings::LEVEL_NONE) {
            return false;
        }

        if (Settings::inQuietHours($userId, $feature)) {
            // The centre stays clean, the push is deferred until the quiet
            // hours end so the user still receives it.
            PushService::queue(
                $userId,
                $type,
                $title,
                $body,
                $data,
                true,
                Settings::quietHoursEnd($userId, $feature)
            );
            return false;
        }

        if ($level === Settings::LEVEL_MUTE) {
            // Muted: no entry in the visible centre, but a silent push keeps
            // the device in sync.
            PushService::queue($userId, $type, $title, $body, $data, true);
            return false;
        }

        $notificationId = Db::insert('notifications', [
            'user_id'         => $userId,
            'type'            => substr($type, 0, 32),
            'title'           => substr($title, 0, 255),
            'body'            => substr($body, 0, 1000),
            'data'            => (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'actor_id'        => isset($data['actor_id']) ? (int) $data['actor_id'] : null,
            'conversation_id' => $conversationId,
            'message_id'      => isset($data['message_id']) ? (int) $data['message_id'] : null,
            'read_at'         => null,
            'created_at'      => Db::now(),
        ]);

        PushService::queue($userId, $type, $title, $body, $data, false, null, $notificationId);

        return true;
    }

    /**
     * The notification centre of one user.
     *
     * The rows are returned oldest first (newest last) so the client can
     * append them to the list it already shows.
     *
     * @return array{items:array<int,array<string,mixed>>,last_id:int}
     */
    public static function listForUser(int $userId, ?int $sinceId = null, int $limit = 50): array
    {
        $limit = max(1, min($limit, 100));

        if ($sinceId === null) {
            // Without a cursor the newest page is returned (still ordered
            // oldest first). The join keeps the query portable.
            $rows = Db::all(
                'SELECT n.`id`, n.`type`, n.`title`, n.`body`, n.`data`, n.`actor_id`,
                        n.`conversation_id`, n.`message_id`, n.`read_at`, n.`created_at`
                   FROM `notifications` n
                   INNER JOIN (
                       SELECT `id` FROM `notifications` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT ?
                   ) recent ON recent.`id` = n.`id`
                  ORDER BY n.`id` ASC',
                [$userId, $limit]
            );
        } else {
            $rows = Db::all(
                'SELECT `id`, `type`, `title`, `body`, `data`, `actor_id`, `conversation_id`, `message_id`, `read_at`, `created_at`
                   FROM `notifications`
                  WHERE `user_id` = ? AND `id` > ?
                  ORDER BY `id` ASC
                  LIMIT ?',
                [$userId, $sinceId, $limit]
            );
        }

        $items = [];
        $lastId = $sinceId ?? 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $lastId = $id;
            $decoded = json_decode((string) ($row['data'] ?? ''), true);
            $items[] = [
                'id'              => $id,
                'type'            => (string) $row['type'],
                'title'           => (string) $row['title'],
                'body'            => (string) $row['body'],
                'data'            => is_array($decoded) ? $decoded : [],
                'actor_id'        => $row['actor_id'] === null ? null : (int) $row['actor_id'],
                'conversation_id' => $row['conversation_id'] === null ? null : (int) $row['conversation_id'],
                'message_id'      => $row['message_id'] === null ? null : (int) $row['message_id'],
                'read_at'         => $row['read_at'],
                'created_at'      => (string) $row['created_at'],
            ];
        }

        return ['items' => $items, 'last_id' => $lastId];
    }

    /**
     * Mark one notification as read.
     *
     * @return array<string,mixed>
     */
    public static function markRead(int $userId, int $notificationId): array
    {
        $row = Db::one('SELECT * FROM `notifications` WHERE `id` = ? LIMIT 1', [$notificationId]);
        if ($row === null) {
            throw HttpException::notFound('That notification does not exist.');
        }
        if ((int) $row['user_id'] !== $userId) {
            throw HttpException::forbidden('That notification is not yours.');
        }

        if ($row['read_at'] === null) {
            Db::update('notifications', ['read_at' => Db::now()], '`id` = ?', [$notificationId]);
        }

        return ['id' => $notificationId, 'read' => true, 'read_at' => $row['read_at'] ?? Db::now()];
    }

    /**
     * Mark every unread notification of a user as read.
     */
    public static function markAllRead(int $userId): int
    {
        return Db::update('notifications', ['read_at' => Db::now()], '`user_id` = ? AND `read_at` IS NULL', [$userId]);
    }

    /** The number of unread notifications of a user. */
    public static function unreadCount(int $userId): int
    {
        return (int) Db::val(
            'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = ? AND `read_at` IS NULL',
            [$userId],
            0
        );
    }

    /**
     * The preference feature a notification type belongs to.
     */
    public static function featureFor(string $type): string
    {
        return self::FEATURE_MAP[$type] ?? 'system';
    }
}
