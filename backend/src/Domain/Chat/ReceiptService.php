<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;

/**
 * Delivery and read receipts.
 *
 * A receipt row is written for every other member of the conversation when a
 * message is sent; `read_at` is filled in when the receiver marks the chat as
 * read. The counters below are the "sent / delivered / read" ticks.
 */
final class ReceiptService
{
    /**
     * Write one delivery receipt per recipient.
     *
     * @param int[] $userIds
     */
    public static function createDeliveryReceipts(int $messageId, array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $now = Db::now();
        foreach ($userIds as $userId) {
            $userId = (int) $userId;
            if ($userId <= 0) {
                continue;
            }
            // Written by hand: the shared upsert helper cannot build the
            // "already delivered" update because the row may exist already.
            $existing = Db::one(
                'SELECT `id` FROM `message_receipts` WHERE `message_id` = ? AND `user_id` = ? LIMIT 1',
                [$messageId, $userId]
            );
            if ($existing === null) {
                Db::insert('message_receipts', [
                    'message_id' => $messageId,
                    'user_id' => $userId,
                    'delivered_at' => $now,
                    'created_at' => $now,
                ]);
                continue;
            }
            Db::update(
                'message_receipts',
                ['delivered_at' => $now],
                '`id` = ?',
                [(int) $existing['id']]
            );
        }
    }

    /**
     * Mark every message up to $messageId as read by the caller.
     *
     * @return array{sent:int,delivered:int,read:int} the caller's own tick counters
     */
    public static function markRead(int $conversationId, int $userId, ?int $messageId): array
    {
        $now = Db::now();
        $maxId = $messageId !== null && $messageId > 0
            ? $messageId
            : (int) Db::val('SELECT MAX(`id`) FROM `messages` WHERE `conversation_id` = ?', [$conversationId], 0);

        if ($maxId > 0) {
            Db::run(
                'UPDATE `message_receipts` SET `read_at` = ?
                 WHERE `user_id` = ? AND `read_at` IS NULL
                   AND `message_id` IN (SELECT `id` FROM `messages` WHERE `conversation_id` = ? AND `id` <= ?)',
                [$now, $userId, $conversationId, $maxId]
            );
        }

        Db::update(
            'conversation_members',
            ['last_read_message_id' => $maxId, 'updated_at' => $now],
            '`conversation_id` = ? AND `user_id` = ?',
            [$conversationId, $userId]
        );

        return self::counts($conversationId, $userId);
    }

    /**
     * Sent / delivered / read counters for the messages the caller sent.
     *
     * @return array{sent:int,delivered:int,read:int}
     */
    public static function counts(int $conversationId, int $userId): array
    {
        $row = Db::one(
            'SELECT COUNT(*) AS `sent`,
                    SUM(CASE WHEN (SELECT COUNT(*) FROM `message_receipts` r
                                    WHERE r.`message_id` = m.`id` AND r.`delivered_at` IS NOT NULL) > 0
                             THEN 1 ELSE 0 END) AS `delivered`,
                    SUM(CASE WHEN (SELECT COUNT(*) FROM `message_receipts` r
                                    WHERE r.`message_id` = m.`id` AND r.`read_at` IS NOT NULL) > 0
                             THEN 1 ELSE 0 END) AS `read`
             FROM `messages` m
             WHERE m.`conversation_id` = ? AND m.`sender_id` = ? AND m.`deleted_at` IS NULL',
            [$conversationId, $userId]
        );

        return [
            'sent' => (int) ($row['sent'] ?? 0),
            'delivered' => (int) ($row['delivered'] ?? 0),
            'read' => (int) ($row['read'] ?? 0),
        ];
    }
}
