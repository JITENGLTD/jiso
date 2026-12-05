<?php
declare(strict_types=1);

namespace App\Domain\Broadcast;

use App\Core\Db;
use App\Core\FeatureGate;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Broadcast lists.
 *
 * A broadcast sends ONE message to many contacts. Every recipient gets its
 * OWN direct conversation so a reply comes back privately and never leaks to
 * the other recipients.
 *
 * The recipient list is limited by the `chat.max_broadcast_recipients`
 * setting; above 100 recipients the `broadcast.large_lists` feature flag
 * has to be enabled as well.
 */
final class BroadcastService
{
    public const TYPE_TEXT = 'text';
    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';

    /** @var string[] */
    public const TYPES = [self::TYPE_TEXT, self::TYPE_IMAGE, self::TYPE_VIDEO];

    /** Recipients above this number need the large-lists feature flag. */
    public const LARGE_LIST_THRESHOLD = 100;

    /** Feature flag that allows broadcasts above the threshold. */
    public const LARGE_LISTS_FEATURE = 'broadcast.large_lists';

    /* ------------------------------------------------------------------ */
    /* Create                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Create a broadcast and deliver it to every recipient.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function create(int $senderId, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $body = trim((string) ($data['body'] ?? ''));
        $type = strtolower(trim((string) ($data['type'] ?? self::TYPE_TEXT)));
        $mediaId = isset($data['media_id']) && is_numeric($data['media_id']) ? (int) $data['media_id'] : null;

        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::validation(['type' => 'Choose one of: ' . implode(', ', self::TYPES) . '.']);
        }
        if ($type === self::TYPE_TEXT && $body === '') {
            throw HttpException::validation(['body' => 'The message cannot be empty.']);
        }
        if ($type !== self::TYPE_TEXT && ($mediaId === null || $mediaId <= 0)) {
            throw HttpException::validation(['media_id' => 'Choose the media file to send.']);
        }
        if ($mediaId !== null && $mediaId > 0) {
            $exists = Db::exists('media', '`id` = ? AND `deleted_at` IS NULL', [$mediaId]);
            if (!$exists) {
                throw HttpException::validation(['media_id' => 'That media item does not exist.']);
            }
        }

        $recipientIds = self::resolveRecipients(
            $senderId,
            self::idList($data['recipient_ids'] ?? []),
            self::idList($data['contact_ids'] ?? [])
        );
        $recipientIds = self::assertRecipients($senderId, $recipientIds);
        if ($recipientIds === []) {
            throw HttpException::validation(['recipient_ids' => 'Choose at least one recipient.']);
        }

        self::assertWithinLimits($senderId, count($recipientIds));

        $now = Db::now();

        return Db::transaction(static function () use ($senderId, $name, $body, $type, $mediaId, $recipientIds, $now): array {
            $broadcastId = Db::insert('broadcasts', [
                'sender_id' => $senderId,
                'name' => $name,
                'recipient_count' => count($recipientIds),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($recipientIds as $recipientId) {
                $conversationId = self::deliver($senderId, $recipientId, $body, $type, $mediaId, $now);
                Db::insert('broadcast_recipients', [
                    'broadcast_id' => $broadcastId,
                    'user_id' => $recipientId,
                    'conversation_id' => $conversationId,
                    'created_at' => $now,
                ]);
            }

            $broadcast = Db::one('SELECT * FROM `broadcasts` WHERE `id` = ? LIMIT 1', [$broadcastId]);
            return $broadcast === null ? [] : $broadcast;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Reads                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $broadcastId, int $senderId): ?array
    {
        return Db::one(
            'SELECT * FROM `broadcasts` WHERE `id` = ? AND `sender_id` = ? LIMIT 1',
            [$broadcastId, $senderId]
        );
    }

    /**
     * @return array<string,mixed>
     */
    public static function require(int $broadcastId, int $senderId): array
    {
        $broadcast = self::find($broadcastId, $senderId);
        if ($broadcast === null) {
            throw HttpException::notFound('Broadcast not found.');
        }
        return $broadcast;
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listForUser(int $senderId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `broadcasts` WHERE `sender_id` = ?', [$senderId], 0);
        $rows = Db::all(
            'SELECT * FROM `broadcasts` WHERE `sender_id` = ? ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$senderId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * The recipients of a broadcast.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function recipients(int $broadcastId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `broadcast_recipients` WHERE `broadcast_id` = ?', [$broadcastId], 0);
        $rows = Db::all(
            'SELECT br.*, u.`username`, p.`display_name`
             FROM `broadcast_recipients` br
             JOIN `users` u ON u.`id` = br.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = br.`user_id`
             WHERE br.`broadcast_id` = ?
             ORDER BY br.`id` ASC
             LIMIT ? OFFSET ?',
            [$broadcastId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /* ------------------------------------------------------------------ */
    /* Recipients                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Add recipients to an existing broadcast and deliver the message.
     *
     * @param array<int,mixed> $userIds
     * @return array<string,mixed>
     */
    public static function addRecipients(int $broadcastId, int $senderId, array $userIds): array
    {
        $broadcast = self::require($broadcastId, $senderId);

        $ids = [];
        foreach ($userIds as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids === []) {
            throw HttpException::validation(['user_ids' => 'Choose at least one recipient.']);
        }

        // A recipient that is already on the list is simply skipped.
        $existing = Db::all(
            'SELECT `user_id` FROM `broadcast_recipients` WHERE `broadcast_id` = ?',
            [$broadcastId]
        );
        foreach ($existing as $row) {
            unset($ids[(int) $row['user_id']]);
        }
        $ids = array_values(array_map('intval', array_keys($ids)));
        if ($ids === []) {
            throw HttpException::conflict('Those recipients are already on the list.');
        }

        $ids = self::assertRecipients($senderId, $ids);

        $current = (int) ($broadcast['recipient_count'] ?? 0);
        self::assertWithinLimits($senderId, $current + count($ids));

        $now = Db::now();
        return Db::transaction(static function () use ($broadcastId, $senderId, $ids, $now, $current): array {
            $body = '';
            $type = self::TYPE_TEXT;
            $mediaId = null;

            // The original message is taken from the first delivered
            // conversation so newly added recipients get the same content.
            $first = Db::one(
                'SELECT m.`body`, m.`type`, m.`media_id`
                 FROM `broadcast_recipients` br
                 JOIN `messages` m ON m.`conversation_id` = br.`conversation_id`
                 WHERE br.`broadcast_id` = ? ORDER BY br.`id` ASC LIMIT 1',
                [$broadcastId]
            );
            if ($first !== null) {
                $body = (string) ($first['body'] ?? '');
                $type = (string) ($first['type'] ?? self::TYPE_TEXT);
                $mediaId = $first['media_id'] === null ? null : (int) $first['media_id'];
            }

            foreach ($ids as $recipientId) {
                $conversationId = self::deliver($senderId, $recipientId, $body, $type, $mediaId, $now);
                Db::insert('broadcast_recipients', [
                    'broadcast_id' => $broadcastId,
                    'user_id' => $recipientId,
                    'conversation_id' => $conversationId,
                    'created_at' => $now,
                ]);
            }

            Db::update('broadcasts', [
                'recipient_count' => $current + count($ids),
                'updated_at' => $now,
            ], '`id` = ?', [$broadcastId]);

            $updated = Db::one('SELECT * FROM `broadcasts` WHERE `id` = ? LIMIT 1', [$broadcastId]);
            return $updated === null ? [] : $updated;
        });
    }

    /**
     * Remove a recipient from a broadcast.
     *
     * @return array<string,mixed>
     */
    public static function removeRecipient(int $broadcastId, int $senderId, int $userId): array
    {
        $broadcast = self::require($broadcastId, $senderId);
        $row = Db::one(
            'SELECT * FROM `broadcast_recipients` WHERE `broadcast_id` = ? AND `user_id` = ? LIMIT 1',
            [$broadcastId, $userId]
        );
        if ($row === null) {
            throw HttpException::notFound('That user is not on this broadcast list.');
        }

        $now = Db::now();
        Db::transaction(static function () use ($row, $broadcastId, $now): void {
            Db::delete('broadcast_recipients', '`id` = ?', [(int) $row['id']]);
            $remaining = (int) Db::val('SELECT COUNT(*) FROM `broadcast_recipients` WHERE `broadcast_id` = ?', [$broadcastId], 0);
            Db::update('broadcasts', ['recipient_count' => $remaining, 'updated_at' => $now], '`id` = ?', [$broadcastId]);
        });

        $updated = Db::one('SELECT * FROM `broadcasts` WHERE `id` = ? LIMIT 1', [$broadcastId]);
        return $updated ?? $broadcast;
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Normalise a list of ids coming from the request body.
     *
     * @return array<int,mixed>
     */
    private static function idList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        if (is_numeric($value)) {
            return [$value];
        }
        return [];
    }

    /**
     * Merge the recipient and contact lists into one set of user ids.
     *
     * `contact_ids` may hold the id of a `contacts` row or the user id.
     *
     * @param array<int,mixed> $recipientIds
     * @param array<int,mixed> $contactIds
     * @return int[]
     */
    private static function resolveRecipients(int $senderId, array $recipientIds, array $contactIds): array
    {
        $ids = [];

        foreach ($recipientIds as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }

        foreach ($contactIds as $id) {
            if (!is_numeric($id) || (int) $id <= 0) {
                continue;
            }
            $id = (int) $id;
            $contact = Db::one(
                'SELECT `contact_id` FROM `contacts` WHERE `id` = ? AND `owner_id` = ? LIMIT 1',
                [$id, $senderId]
            );
            if ($contact !== null) {
                $ids[(int) $contact['contact_id']] = true;
                continue;
            }
            $ids[$id] = true;
        }

        // The sender can never be a recipient of their own broadcast.
        unset($ids[$senderId]);

        return array_values(array_map('intval', array_keys($ids)));
    }

    /**
     * Every recipient must exist and must be a contact of the sender.
     *
     * @param int[] $recipientIds
     * @return int[]
     */
    private static function assertRecipients(int $senderId, array $recipientIds): array
    {
        $invalid = [];
        foreach ($recipientIds as $recipientId) {
            if ($recipientId === $senderId) {
                continue;
            }
            $exists = Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$recipientId]);
            if (!$exists) {
                $invalid[] = $recipientId;
                continue;
            }
            if (!self::isContact($senderId, $recipientId)) {
                $invalid[] = $recipientId;
            }
        }
        if ($invalid !== []) {
            throw HttpException::validation([
                'recipient_ids' => 'These users are not in your contact list: ' . implode(', ', $invalid) . '.',
            ]);
        }
        return array_values($recipientIds);
    }

    /**
     * Contact rows are stored one direction per row; an accepted link in
     * either direction means the two users are contacts.
     */
    private static function isContact(int $senderId, int $recipientId): bool
    {
        return Db::exists(
            'contacts',
            '((`owner_id` = ? AND `contact_id` = ?) OR (`owner_id` = ? AND `contact_id` = ?)) AND `status` = ?',
            [$senderId, $recipientId, $recipientId, $senderId, 'accepted']
        );
    }

    /**
     * Enforce the recipient cap and the large-list feature flag.
     */
    private static function assertWithinLimits(int $senderId, int $count): void
    {
        if ($count > self::LARGE_LIST_THRESHOLD) {
            FeatureGate::assert(self::LARGE_LISTS_FEATURE, $senderId);
        }
        $max = max(1, Settings::settingInt('chat.max_broadcast_recipients', $senderId, 500));
        if ($count > $max) {
            throw HttpException::validation([
                'recipient_ids' => 'A broadcast can go to at most ' . $max . ' recipients.',
            ]);
        }
    }

    /**
     * Deliver the message to one recipient: a private conversation with one
     * message in it.
     */
    private static function deliver(
        int $senderId,
        int $recipientId,
        string $body,
        string $type,
        ?int $mediaId,
        string $now
    ): int {
        $conversationId = Db::insert('conversations', [
            'type' => 'direct',
            'title' => null,
            'created_by' => $senderId,
            'owner_id' => $senderId,
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([$senderId, $recipientId] as $memberId) {
            Db::insert('conversation_members', [
                'conversation_id' => $conversationId,
                'user_id' => $memberId,
                'role' => 'member',
                'status' => 'active',
                'joined_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $messageId = Db::insert('messages', [
            'conversation_id' => $conversationId,
            'sender_id' => $senderId,
            'type' => $type,
            'body' => $body,
            'media_id' => $mediaId,
            'e2e' => 0,
            'created_at' => $now,
        ]);

        Db::update('conversations', [
            'last_message_id' => $messageId,
            'last_activity_at' => $now,
            'updated_at' => $now,
        ], '`id` = ?', [$conversationId]);

        return $conversationId;
    }
}
