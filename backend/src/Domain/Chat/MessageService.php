<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;
use App\Domain\Media\MediaService;
use App\Domain\Origin\OriginService;
use App\Domain\Premium\PremiumService;

/**
 * Messages: sending, polling, editing, deleting, reactions and forwarding.
 *
 * Sending is one transaction so the message, the conversation pointer, the
 * delivery receipts, the inbox entries and the quote/origin links can never
 * drift apart.
 */
final class MessageService
{
    public const TYPE_TEXT = 'text';
    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';
    public const TYPE_AUDIO = 'audio';
    public const TYPE_VOICE = 'voice';
    public const TYPE_FILE = 'file';
    public const TYPE_SYSTEM = 'system';

    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_IMAGE,
        self::TYPE_VIDEO,
        self::TYPE_AUDIO,
        self::TYPE_VOICE,
        self::TYPE_FILE,
        self::TYPE_SYSTEM,
    ];

    /** Types that must carry a media_id. */
    private const MEDIA_TYPES = [
        self::TYPE_IMAGE,
        self::TYPE_VIDEO,
        self::TYPE_AUDIO,
        self::TYPE_VOICE,
        self::TYPE_FILE,
    ];

    /** Reaction payload "target" for the shared `reactions` table. */
    public const REACTION_TARGET = 'message';

    /** Maximum size of one reaction token (an emoji plus skin tone modifiers). */
    private const MAX_REACTION_LENGTH = 16;

    /**
     * The longest idempotency key a client may send.
     *
     * The key is a UUID in every client that follows the contract, so 64
     * characters is generous without letting a client stuff the column.
     */
    private const MAX_CLIENT_MSG_ID_LENGTH = 64;

    /**
     * Send a message into a conversation.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed> the stored message
     */
    public static function send(int $conversationId, int $senderId, array $input): array
    {
        // The idempotency key of the client. A phone that lost its
        // connection retries with the same key, and the retry must return
        // the message that was already stored instead of a second one.
        $clientMsgId = self::normalizeClientMsgId($input['client_msg_id'] ?? null);

        $type = strtolower(trim((string) ($input['type'] ?? self::TYPE_TEXT)));
        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::validation([
                'type' => 'Choose one of: ' . implode(', ', self::TYPES) . '.',
            ]);
        }

        $e2e = self::toBool($input['e2e'] ?? false);
        if (isset($input['body']) && $input['body'] !== null && !is_string($input['body'])) {
            throw HttpException::validation(['body' => 'The message body must be text.']);
        }
        if (isset($input['body_ciphertext']) && $input['body_ciphertext'] !== null && !is_string($input['body_ciphertext'])) {
            throw HttpException::validation(['body_ciphertext' => 'The ciphertext must be text.']);
        }
        if (isset($input['meta']) && $input['meta'] !== null && !is_array($input['meta']) && !is_string($input['meta'])) {
            throw HttpException::validation(['meta' => 'The meta field must be an object.']);
        }
        $body = isset($input['body']) && $input['body'] !== null ? (string) $input['body'] : null;
        $cipher = isset($input['body_ciphertext']) && $input['body_ciphertext'] !== null
            ? (string) $input['body_ciphertext']
            : null;
        $nonce = isset($input['nonce']) && $input['nonce'] !== null ? (string) $input['nonce'] : null;
        $maxLength = max(1, Settings::settingInt('chat.max_message_length', $senderId, 4096));

        if ($e2e) {
            // An encrypted message never reaches the server as plaintext.
            if ($cipher === null || $cipher === '') {
                throw HttpException::validation([
                    'body_ciphertext' => 'Encrypted messages must carry body_ciphertext.',
                ]);
            }
            if (mb_strlen($cipher) > $maxLength * 4) {
                throw HttpException::validation(['body_ciphertext' => 'That message is too long.']);
            }
            $body = null;
        } else {
            if ($cipher !== null && $cipher !== '') {
                throw HttpException::validation([
                    'body_ciphertext' => 'body_ciphertext is only accepted together with e2e.',
                ]);
            }
            if ($body !== null && mb_strlen($body) > $maxLength) {
                throw HttpException::validation([
                    'body' => 'That message is too long (at most ' . $maxLength . ' characters).',
                ]);
            }
            if ($type === self::TYPE_TEXT && ($body === null || trim($body) === '')) {
                throw HttpException::validation(['body' => 'Write a message first.']);
            }
        }

        $mediaId = isset($input['media_id']) && $input['media_id'] !== '' ? (int) $input['media_id'] : 0;
        if (in_array($type, self::MEDIA_TYPES, true)) {
            if ($mediaId <= 0) {
                throw HttpException::validation(['media_id' => 'Attach a file to this message.']);
            }
            $media = Db::one(
                'SELECT `id`, `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
                [$mediaId]
            );
            if ($media === null) {
                throw HttpException::notFound('That file is no longer available.');
            }
            if ((int) $media['owner_id'] !== $senderId) {
                throw HttpException::forbidden('You can only attach files that you uploaded.');
            }
        } elseif ($mediaId > 0) {
            $media = Db::one(
                'SELECT `id`, `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
                [$mediaId]
            );
            if ($media === null) {
                throw HttpException::notFound('That file is no longer available.');
            }
            if ((int) $media['owner_id'] !== $senderId) {
                throw HttpException::forbidden('You can only attach files that you uploaded.');
            }
        }

        $replyToId = (int) ($input['reply_to_id'] ?? 0);
        if ($replyToId > 0) {
            self::assertInConversation($replyToId, $conversationId, 'reply_to_id');
        }

        $quoteMessageId = (int) ($input['quote_message_id'] ?? 0);
        if ($quoteMessageId > 0) {
            self::assertInConversation($quoteMessageId, $conversationId, 'quote_message_id');
        }

        $forwardedFromId = (int) ($input['forwarded_from_message_id'] ?? 0);
        $forwardedFrom = null;
        if ($forwardedFromId > 0) {
            $forwardedFrom = Db::one(
                'SELECT `id`, `conversation_id`, `sender_id`, `type`, `body`, `e2e`, `media_id`, `origin_id`, `deleted_at`
                 FROM `messages` WHERE `id` = ? LIMIT 1',
                [$forwardedFromId]
            );
            if ($forwardedFrom === null || $forwardedFrom['deleted_at'] !== null) {
                throw HttpException::notFound('The message you want to forward no longer exists.');
            }
            if (!self::canReadMessage($senderId, (int) $forwardedFrom['conversation_id'])) {
                throw HttpException::forbidden('You cannot forward that message.');
            }
        }

        // The post this message is a share of. The reference is written by
        // the server, so a client cannot point at a post that does not
        // exist.
        $sharedPostId = (int) ($input['shared_post_id'] ?? 0);
        if ($sharedPostId > 0) {
            $sharedPost = Db::one(
                'SELECT `id`, `deleted_at` FROM `posts` WHERE `id` = ? LIMIT 1',
                [$sharedPostId]
            );
            if ($sharedPost === null || $sharedPost['deleted_at'] !== null) {
                throw HttpException::validation(['shared_post_id' => 'The post you are sharing does not exist.']);
            }
        }

        $meta = $input['meta'] ?? null;
        if (is_array($meta)) {
            if ($sharedPostId > 0) {
                $meta['shared_post_id'] = $sharedPostId;
            }
            $meta = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($meta !== null) {
            $meta = (string) $meta;
            if ($sharedPostId > 0) {
                $decoded = json_decode($meta, true);
                if (is_array($decoded)) {
                    $decoded['shared_post_id'] = $sharedPostId;
                    $meta = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
        } else {
            $meta = $sharedPostId > 0
                ? json_encode(['shared_post_id' => $sharedPostId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
        }

        $members = ConversationService::members($conversationId);
        $otherMemberIds = [];
        $otherMembers = [];
        foreach ($members as $member) {
            if ((int) $member['user_id'] === $senderId) {
                continue;
            }
            $otherMemberIds[] = (int) $member['user_id'];
            $otherMembers[] = $member;
        }

        // A blocked person cannot reach the other side through a chat.
        foreach ($otherMemberIds as $memberId) {
            if (ConversationService::blockedBetween($senderId, $memberId)) {
                throw HttpException::forbidden('You cannot message this person.');
            }
        }

        // A retry of a message that was already stored: answer with the
        // message that exists instead of writing a second one. The key is
        // unique per sender, so this can only ever be the same message.
        if ($clientMsgId !== null) {
            $existing = self::findByClientMsgId($senderId, $clientMsgId);
            if ($existing !== null) {
                $existing['duplicate'] = true;
                return $existing;
            }
        }

        $now = Db::now();
        $messageId = Db::transaction(static function () use (
            $conversationId,
            $senderId,
            $clientMsgId,
            $type,
            $body,
            $cipher,
            $nonce,
            $e2e,
            $replyToId,
            $quoteMessageId,
            $forwardedFromId,
            $mediaId,
            $meta,
            $otherMemberIds,
            $now
        ): int {
            $messageId = Db::insert('messages', [
                'conversation_id' => $conversationId,
                'sender_id' => $senderId,
                'type' => $type,
                'body' => $body,
                'body_ciphertext' => $cipher,
                'nonce' => $nonce,
                'e2e' => $e2e ? 1 : 0,
                'reply_to_id' => $replyToId > 0 ? $replyToId : null,
                'forwarded_from_message_id' => $forwardedFromId > 0 ? $forwardedFromId : null,
                'media_id' => $mediaId > 0 ? $mediaId : null,
                'meta' => $meta,
                'client_msg_id' => $clientMsgId,
                'created_at' => $now,
            ]);

            if ($mediaId > 0) {
                // The media module owns the attachment (position, visibility).
                MediaService::attachToMessage($mediaId, $messageId, $senderId);
            }

            Db::update(
                'conversations',
                ['last_message_id' => $messageId, 'last_activity_at' => $now, 'updated_at' => $now],
                '`id` = ?',
                [$conversationId]
            );

            ReceiptService::createDeliveryReceipts($messageId, $otherMemberIds);

            if ($quoteMessageId > 0) {
                self::linkQuote($messageId, $quoteMessageId);
            }
            if ($forwardedFromId > 0) {
                self::linkReshare($messageId, $forwardedFromId, $mediaId, $senderId);
            }

            return $messageId;
        });

        self::createNotifications($conversationId, $senderId, $messageId, $otherMembers, $type, $body, $e2e);

        return self::findOrFail($messageId);
    }

    /**
     * Clean up the idempotency key of a client.
     *
     * The key is optional: the browser client does not send one, because it
     * never retries a message that left the browser. A key that is too long
     * or holds strange characters is refused rather than silently cut, so a
     * client that sends rubbish hears about it.
     *
     * @return string|null
     */
    private static function normalizeClientMsgId(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw HttpException::validation(['client_msg_id' => 'The idempotency key must be text.']);
        }
        $key = trim($value);
        if ($key === '') {
            return null;
        }
        if (mb_strlen($key) > self::MAX_CLIENT_MSG_ID_LENGTH) {
            throw HttpException::validation([
                'client_msg_id' => 'That idempotency key is too long (at most ' . self::MAX_CLIENT_MSG_ID_LENGTH . ' characters).',
            ]);
        }
        if (preg_match('/^[A-Za-z0-9._:-]+$/', $key) !== 1) {
            throw HttpException::validation([
                'client_msg_id' => 'That idempotency key holds characters the server does not accept.',
            ]);
        }
        return $key;
    }

    /**
     * The message of a sender that carries an idempotency key.
     *
     * @return array<string,mixed>|null
     */
    public static function findByClientMsgId(int $senderId, string $clientMsgId): ?array
    {
        $row = Db::one(
            'SELECT * FROM `messages` WHERE `sender_id` = ? AND `client_msg_id` = ? LIMIT 1',
            [$senderId, $clientMsgId]
        );
        if ($row === null) {
            return null;
        }
        return self::findOrFail((int) $row['id']);
    }

    /**
     * Messages of a conversation in ascending id order.
     *
     * With a cursor only newer messages are returned; without one the newest
     * page is returned (still oldest first) for the initial history load.
     *
     * The "before" cursor walks backwards: it returns the page of messages
     * that ends just before that id. The client uses it to walk back to the
     * last message the user has seen.
     *
     * @return array{items:array<int,array<string,mixed>>,last_id:int}
     */
    public static function listForConversation(
        int $conversationId,
        ?int $sinceId,
        int $limit,
        int $viewerId = 0,
        ?int $beforeId = null
    ): array {
        if ($sinceId === null && $beforeId !== null && $beforeId > 0) {
            $rows = Db::all(
                'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
                 FROM `messages` m
                 LEFT JOIN `users` u ON u.`id` = m.`sender_id`
                 LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
                 WHERE m.`conversation_id` = ? AND m.`id` < ?
                 ORDER BY m.`id` DESC LIMIT ?',
                [$conversationId, $beforeId, $limit]
            );
            $rows = array_reverse($rows);
        } elseif ($sinceId === null) {
            $rows = Db::all(
                'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
                 FROM `messages` m
                 LEFT JOIN `users` u ON u.`id` = m.`sender_id`
                 LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
                 WHERE m.`conversation_id` = ?
                 ORDER BY m.`id` DESC LIMIT ?',
                [$conversationId, $limit]
            );
            $rows = array_reverse($rows);
        } else {
            $rows = Db::all(
                'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
                 FROM `messages` m
                 LEFT JOIN `users` u ON u.`id` = m.`sender_id`
                 LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
                 WHERE m.`conversation_id` = ? AND m.`id` > ?
                 ORDER BY m.`id` ASC LIMIT ?',
                [$conversationId, $sinceId, $limit]
            );
        }

        $items = self::shapeMany($rows, $viewerId);

        $maxId = (int) Db::val(
            'SELECT MAX(`id`) FROM `messages` WHERE `conversation_id` = ?',
            [$conversationId],
            0
        );
        $lastId = max($maxId, $sinceId ?? 0);

        return ['items' => $items, 'last_id' => $lastId];
    }

/**
     * Get all replies to a message (thread).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function getThread(int $messageId, int $limit = 50, int $viewerId = 0): array
    {
        $message = Db::one('SELECT * FROM `messages` WHERE `id` = ? LIMIT 1', [$messageId]);
        if ($message === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        $conversationId = (int) $message['conversation_id'];

        $rows = Db::all(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
             FROM `messages` m
             LEFT JOIN `users` u ON u.`id` = m.`sender_id`
             LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
             WHERE m.`conversation_id` = ? AND m.`reply_to_id` = ? AND m.`deleted_at` IS NULL
             ORDER BY m.`id` ASC LIMIT ?',
            [$conversationId, $messageId, $limit]
        );

        return self::shapeMany($rows, $viewerId);
    }

    /**
     * Edit the text of a message the caller sent.
     *
     * @return array<string,mixed>
     */
    public static function edit(int $messageId, int $userId, array $input): array
    {
        $message = Db::one('SELECT * FROM `messages` WHERE `id` = ? LIMIT 1', [$messageId]);
        if ($message === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        self::assertOwner($message, $userId);
        if ($message['deleted_at'] !== null) {
            throw HttpException::conflict('That message was deleted.');
        }

        $e2e = (int) $message['e2e'] === 1;
        $now = Db::now();

        if ($e2e) {
            $cipher = isset($input['body_ciphertext']) && $input['body_ciphertext'] !== null
                ? (string) $input['body_ciphertext']
                : null;
            if ($cipher === null || $cipher === '') {
                throw HttpException::validation([
                    'body_ciphertext' => 'Encrypted messages must carry body_ciphertext.',
                ]);
            }
            $maxLength = max(1, Settings::settingInt('chat.max_message_length', $userId, 4096));
            if (mb_strlen($cipher) > $maxLength * 4) {
                throw HttpException::validation(['body_ciphertext' => 'That message is too long.']);
            }
            Db::update('messages', [
                'body_ciphertext' => $cipher,
                'nonce' => isset($input['nonce']) && $input['nonce'] !== null ? (string) $input['nonce'] : $message['nonce'],
                'body' => null,
                'edited_at' => $now,
            ], '`id` = ?', [$messageId]);
        } else {
            $body = isset($input['body']) && $input['body'] !== null ? (string) $input['body'] : null;
            if ($body === null || trim($body) === '') {
                throw HttpException::validation(['body' => 'Write a message first.']);
            }
            $maxLength = max(1, Settings::settingInt('chat.max_message_length', $userId, 4096));
            if (mb_strlen($body) > $maxLength) {
                throw HttpException::validation([
                    'body' => 'That message is too long (at most ' . $maxLength . ' characters).',
                ]);
            }
            Db::update('messages', ['body' => $body, 'edited_at' => $now], '`id` = ?', [$messageId]);
        }

        return self::findOrFail($messageId);
    }

    /** Soft delete a message the caller sent. */
    public static function softDelete(int $messageId, int $userId): void
    {
        $message = Db::one('SELECT * FROM `messages` WHERE `id` = ? LIMIT 1', [$messageId]);
        if ($message === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        self::assertOwner($message, $userId);
        if ($message['deleted_at'] !== null) {
            return;
        }
        $now = Db::now();
        Db::update('messages', [
            'body' => null,
            'body_ciphertext' => null,
            'nonce' => null,
            'meta' => null,
            'deleted_at' => $now,
            'deleted_by' => $userId,
        ], '`id` = ?', [$messageId]);
        Db::delete('message_receipts', '`message_id` = ?', [$messageId]);
    }

    /**
     * Remove a message for everybody in the conversation.
     *
     * @return array<string,mixed>
     */
    public static function deleteForEveryone(int $messageId, int $userId): array
    {
        $message = Db::one('SELECT * FROM `messages` WHERE `id` = ? LIMIT 1', [$messageId]);
        if ($message === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        self::assertOwner($message, $userId);
        if ($message['deleted_at'] === null) {
            $now = Db::now();
            Db::update('messages', [
                'body' => null,
                'body_ciphertext' => null,
                'nonce' => null,
                'meta' => null,
                'deleted_at' => $now,
                'deleted_by' => $userId,
            ], '`id` = ?', [$messageId]);
            Db::delete('message_receipts', '`message_id` = ?', [$messageId]);
        }
        return self::findOrFail($messageId);
    }

    /**
     * Toggle one reaction of the caller on a message.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function toggleReaction(int $messageId, int $userId, string $reaction): array
    {
        $message = self::findOrFail($messageId);
        $reaction = trim($reaction);
        if ($reaction === '' || mb_strlen($reaction) > self::MAX_REACTION_LENGTH) {
            throw HttpException::validation(['reaction' => 'That is not a valid reaction.']);
        }

        $existing = Db::one(
            'SELECT `id`, `reaction` FROM `reactions` WHERE `target_type` = ? AND `target_id` = ? AND `user_id` = ? LIMIT 1',
            [self::REACTION_TARGET, $messageId, $userId]
        );

        if ($existing !== null && (string) $existing['reaction'] === $reaction) {
            Db::delete('reactions', '`id` = ?', [(int) $existing['id']]);
        } elseif ($existing !== null) {
            Db::update('reactions', ['reaction' => $reaction], '`id` = ?', [(int) $existing['id']]);
        } else {
            Db::insert('reactions', [
                'target_type' => self::REACTION_TARGET,
                'target_id' => $messageId,
                'user_id' => $userId,
                'reaction' => $reaction,
                'created_at' => Db::now(),
            ]);
        }

        return self::reactionsFor([$messageId])[$messageId] ?? [];
    }

    /** Remove the caller's reaction from a message. */
    public static function removeReaction(int $messageId, int $userId): array
    {
        self::findOrFail($messageId);
        Db::delete(
            'reactions',
            '`target_type` = ? AND `target_id` = ? AND `user_id` = ?',
            [self::REACTION_TARGET, $messageId, $userId]
        );
        return self::reactionsFor([$messageId])[$messageId] ?? [];
    }

    /** Star a message for the caller. */
    public static function star(int $messageId, int $userId): void
    {
        self::findOrFail($messageId);
        $existing = Db::one(
            'SELECT `id` FROM `message_stars` WHERE `message_id` = ? AND `user_id` = ? LIMIT 1',
            [$messageId, $userId]
        );
        if ($existing !== null) {
            return;
        }
        Db::insert('message_stars', [
            'message_id' => $messageId,
            'user_id' => $userId,
            'created_at' => Db::now(),
        ]);
    }

    /** Remove the star of the caller. */
    public static function unstar(int $messageId, int $userId): void
    {
        self::findOrFail($messageId);
        Db::delete('message_stars', '`message_id` = ? AND `user_id` = ?', [$messageId, $userId]);
    }

    /** Pin a message to the top of its conversation. */
    public static function pin(int $messageId, int $userId): void
    {
        $message = self::findOrFail($messageId);
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        Db::update('messages', ['is_pinned' => 1], '`id` = ?', [$messageId]);
    }

    /** Unpin a message. */
    public static function unpin(int $messageId, int $userId): void
    {
        $message = self::findOrFail($messageId);
        ConversationService::assertMember((int) $message['conversation_id'], $userId);
        Db::update('messages', ['is_pinned' => 0], '`id` = ?', [$messageId]);
    }

    /**
     * Forward a message into another conversation.
     *
     * @return array<string,mixed>
     */
    public static function forward(int $conversationId, int $senderId, int $messageId, array $input): array
    {
        $original = Db::one(
            'SELECT * FROM `messages` WHERE `id` = ? LIMIT 1',
            [$messageId]
        );
        if ($original === null || $original['deleted_at'] !== null) {
            throw HttpException::notFound('The message you want to forward no longer exists.');
        }
        if (!self::canReadMessage($senderId, (int) $original['conversation_id'])) {
            throw HttpException::forbidden('You cannot forward that message.');
        }

        $e2e = (int) $original['e2e'] === 1;
        $body = $original['body'];
        $cipher = $original['body_ciphertext'];

        if ($e2e) {
            // The ciphertext is bound to the original conversation key, so the
            // client has to encrypt again for the target conversation.
            $cipher = isset($input['body_ciphertext']) && $input['body_ciphertext'] !== null
                ? (string) $input['body_ciphertext']
                : null;
            if ($cipher === null || $cipher === '') {
                throw HttpException::validation([
                    'body_ciphertext' => 'This message is encrypted - send body_ciphertext and nonce for the target chat.',
                ]);
            }
            $body = null;
        } elseif (isset($input['body']) && $input['body'] !== null) {
            $body = (string) $input['body'];
        }

        $mediaId = (int) ($original['media_id'] ?? 0);
        if ($mediaId > 0) {
            $media = Db::one('SELECT `id`, `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$mediaId]);
            if ($media === null || (int) $media['owner_id'] !== $senderId) {
                // The original file belongs to somebody else - forward the text only.
                $mediaId = 0;
            }
        }

        return self::send($conversationId, $senderId, [
            'type' => (string) $original['type'],
            'body' => $body,
            'body_ciphertext' => $cipher,
            'nonce' => $e2e ? ($input['nonce'] ?? null) : null,
            'e2e' => $e2e,
            'media_id' => $mediaId > 0 ? $mediaId : null,
            'forwarded_from_message_id' => $messageId,
        ]);
    }

    /**
     * The whole transcript of a conversation, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function exportTranscript(int $conversationId, int $limit, int $viewerId = 0): array
    {
        $rows = Db::all(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
             FROM `messages` m
             LEFT JOIN `users` u ON u.`id` = m.`sender_id`
             LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
             WHERE m.`conversation_id` = ?
             ORDER BY m.`id` ASC LIMIT ?',
            [$conversationId, $limit]
        );

        return self::shapeMany($rows, $viewerId);
    }

    /**
     * One message with its reactions, quote and reply preview.
     *
     * @return array<string,mixed>
     */
    public static function findOrFail(int $messageId, int $viewerId = 0): array
    {
        $row = Db::one(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
             FROM `messages` m
             LEFT JOIN `users` u ON u.`id` = m.`sender_id`
             LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
             WHERE m.`id` = ? LIMIT 1',
            [$messageId]
        );
        if ($row === null) {
            throw HttpException::notFound('That message does not exist.');
        }
        $shaped = self::shapeMany([$row], $viewerId);
        return $shaped[0] ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Shape a list of message rows and attach the shared extras.
     *
     * Public because the sync endpoint shapes the messages of every
     * conversation the user is in with the very same rules.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function shapeMany(array $rows, int $viewerId = 0): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $reactions = self::reactionsFor($ids);
        $previews = self::previewMessages($rows);
        $stars = self::starredBy($ids, $viewerId);

        // A message can carry paid content. The price of the whole page is
        // resolved with two queries instead of one per message.
        $mediaIds = [];
        foreach ($rows as $row) {
            $mediaId = (int) ($row['media_id'] ?? 0);
            if ($mediaId > 0) {
                $mediaIds[$mediaId] = $mediaId;
            }
        }
        $prices = $mediaIds === []
            ? []
            : PremiumService::priceInfoMany($viewerId, PremiumService::TYPE_MEDIA, array_values($mediaIds));

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shape($row, $reactions[(int) $row['id']] ?? [], $previews, $prices, $viewerId, $stars);
        }
        return $out;
    }

    /**
     * The messages of this page that the caller has starred.
     *
     * The star has to survive a reload, so the state comes from the server
     * and not from the moment the button was pressed.
     *
     * @param array<int,int> $ids
     * @return array<int,bool>
     */
    private static function starredBy(array $ids, int $viewerId): array
    {
        if ($viewerId <= 0 || $ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            'SELECT `message_id` FROM `message_stars` WHERE `user_id` = ? AND `message_id` IN (' . $placeholders . ')',
            [$viewerId, ...$ids]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['message_id']] = true;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,array<string,mixed>> $reactions
     * @param array<int,array<string,mixed>> $previews
     * @return array<string,mixed>
     */
    private static function shape(array $row, array $reactions, array $previews, array $prices = [], int $viewerId = 0, array $stars = []): array
    {
        $id = (int) $row['id'];
        $e2e = (int) $row['e2e'] === 1;
        $deleted = $row['deleted_at'] !== null;

        $quote = null;
        $reply = null;
        $preview = $previews[$id] ?? [];

        if (isset($preview['quote_original_id'])) {
            $originalId = (int) $preview['quote_original_id'];
            $quote = self::previewBlock($originalId, $previews, $preview['quoted_text'] ?? null);
        }
        if (isset($preview['reply_to_id'])) {
            $reply = self::previewBlock((int) $preview['reply_to_id'], $previews, null);
        }

        $out = [
            'id' => $id,
            'conversation_id' => (int) $row['conversation_id'],
            'sender_id' => $row['sender_id'] === null ? null : (int) $row['sender_id'],
            'sender' => [
                'id' => $row['sender_id'] === null ? null : (int) $row['sender_id'],
                'username' => $row['sender_username'] ?? null,
                'name' => $row['sender_name'] ?? null,
                'avatar_url' => $row['sender_avatar'] ?? null,
            ],
            'type' => (string) $row['type'],
            // An encrypted message never leaves the server as plaintext and a
            // plain message never carries a ciphertext.
            'body' => ($deleted || $e2e) ? null : ($row['body'] === null ? null : (string) $row['body']),
            'e2e' => $e2e,
            'reply_to_id' => $row['reply_to_id'] === null ? null : (int) $row['reply_to_id'],
            'forwarded_from_message_id' => $row['forwarded_from_message_id'] === null
                ? null
                : (int) $row['forwarded_from_message_id'],
            'origin_id' => $row['origin_id'] === null ? null : (int) $row['origin_id'],
            'media_id' => $row['media_id'] === null ? null : (int) $row['media_id'],
            'premium' => (isset($prices[(int) $row['media_id']]) ? $prices[(int) $row['media_id']] : null),
            'locked' => (bool) ($prices[(int) $row['media_id']]['locked'] ?? false),
            'price_units' => (int) ($prices[(int) $row['media_id']]['price_units'] ?? 0),
            'meta' => self::decodeMeta($row['meta'] ?? null),
            'is_pinned' => (int) ($row['is_pinned'] ?? 0) === 1,
            // The key the sender made up. A phone needs it to recognise
            // its own message again after a restart, and the sender only
            // ever sees it.
            'client_msg_id' => ($row['sender_id'] !== null && (int) $row['sender_id'] === $viewerId)
                ? ($row['client_msg_id'] === null ? null : (string) $row['client_msg_id'])
                : null,
            'is_starred' => (bool) ($stars[$id] ?? false),
            'edited_at' => $row['edited_at'] ?? null,
            'deleted_at' => $row['deleted_at'] ?? null,
            'deleted' => $deleted,
            'created_at' => (string) $row['created_at'],
            'reactions' => $reactions,
            'quote' => $quote,
            'reply' => $reply,
        ];

        if ($e2e) {
            $out['body_ciphertext'] = $deleted ? null : ($row['body_ciphertext'] === null ? null : (string) $row['body_ciphertext']);
            $out['nonce'] = $deleted ? null : ($row['nonce'] === null ? null : (string) $row['nonce']);
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function decodeMeta(mixed $meta): ?array
    {
        if (!is_string($meta) || $meta === '') {
            return null;
        }
        $decoded = json_decode($meta, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Build the small preview block used for quotes and replies.
     *
     * @param array<int,array<string,mixed>> $previews
     * @return array<string,mixed>|null
     */
    private static function previewBlock(int $originalId, array $previews, ?string $quotedText): ?array
    {
        $original = $previews['messages'][$originalId] ?? null;
        if ($original === null) {
            return null;
        }
        $body = (string) ($original['body'] ?? '');
        $text = $quotedText !== null && $quotedText !== '' ? $quotedText : $body;
        return [
            'id' => (int) $original['id'],
            'sender_id' => $original['sender_id'] === null ? null : (int) $original['sender_id'],
            'type' => (string) $original['type'],
            'body' => $body === '' ? null : $body,
            'excerpt' => $text === '' ? null : Str::excerpt($text, 160),
            'created_at' => (string) $original['created_at'],
            'deleted' => $original['deleted_at'] !== null,
        ];
    }

    /**
     * Load the messages referenced by replies and quotes of the given rows.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private static function previewMessages(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach (['reply_to_id', 'forwarded_from_message_id'] as $key) {
                $value = (int) ($row[$key] ?? 0);
                if ($value > 0) {
                    $ids[] = $value;
                }
            }
        }

        $quoteRows = Db::all(
            'SELECT `message_id`, `original_message_id`, `quoted_text` FROM `quote_links` WHERE `message_id` IN ('
            . self::placeholders(array_map(static fn (array $row): int => (int) $row['id'], $rows)) . ')',
            array_map(static fn (array $row): int => (int) $row['id'], $rows)
        );
        $quoteMap = [];
        foreach ($quoteRows as $quoteRow) {
            $quoteMap[(int) $quoteRow['message_id']] = [
                'quote_original_id' => (int) $quoteRow['original_message_id'],
                'quoted_text' => $quoteRow['quoted_text'] === null ? null : (string) $quoteRow['quoted_text'],
            ];
            $ids[] = (int) $quoteRow['original_message_id'];
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        $messages = [];
        if ($ids !== []) {
            $rows2 = Db::all(
                'SELECT `id`, `sender_id`, `type`, `body`, `e2e`, `deleted_at`, `created_at`
                 FROM `messages` WHERE `id` IN (' . self::placeholders($ids) . ')',
                $ids
            );
            foreach ($rows2 as $message) {
                $e2e = (int) $message['e2e'] === 1;
                $deleted = $message['deleted_at'] !== null;
                $messages[(int) $message['id']] = [
                    'id' => (int) $message['id'],
                    'sender_id' => $message['sender_id'] === null ? null : (int) $message['sender_id'],
                    'type' => (string) $message['type'],
                    'body' => ($deleted || $e2e) ? '' : (string) ($message['body'] ?? ''),
                    'deleted_at' => $message['deleted_at'],
                    'created_at' => (string) $message['created_at'],
                ];
            }
        }

        $out = ['messages' => $messages];
        foreach ($quoteMap as $messageId => $quote) {
            $out[(string) $messageId] = $quote;
        }
        foreach ($rows as $row) {
            $replyTo = (int) ($row['reply_to_id'] ?? 0);
            if ($replyTo > 0) {
                $out[(string) (int) $row['id']]['reply_to_id'] = $replyTo;
            }
        }
        return $out;
    }

    /**
     * Reactions of the given messages, grouped by message id.
     *
     * @param int[] $ids
     * @return array<int,array<int,array<string,mixed>>>
     */
    private static function reactionsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = Db::all(
            'SELECT r.`target_id`, r.`user_id`, r.`reaction`, u.`username`, p.`display_name`
             FROM `reactions` r
             LEFT JOIN `users` u ON u.`id` = r.`user_id`
             LEFT JOIN `profiles` p ON p.`user_id` = r.`user_id`
             WHERE r.`target_type` = ? AND r.`target_id` IN (' . self::placeholders($ids) . ')
             ORDER BY r.`id` ASC',
            array_merge([self::REACTION_TARGET], $ids)
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['target_id']][] = [
                'user_id' => (int) $row['user_id'],
                'reaction' => (string) $row['reaction'],
                'username' => $row['username'] ?? null,
                'name' => $row['display_name'] ?? null,
            ];
        }
        return $out;
    }

    /** Record the quote link and remember the quoted text for the preview. */
    private static function linkQuote(int $messageId, int $originalMessageId): void
    {
        $original = Db::one(
            'SELECT `body`, `e2e`, `origin_id` FROM `messages` WHERE `id` = ? LIMIT 1',
            [$originalMessageId]
        );
        $quotedText = '';
        if ($original !== null && (int) $original['e2e'] !== 1) {
            $quotedText = Str::excerpt((string) ($original['body'] ?? ''), 200);
        }
        $originId = $original === null ? null : ($original['origin_id'] === null ? null : (int) $original['origin_id']);

        // The origin module owns the quote_links table.
        OriginService::recordQuote($messageId, $originalMessageId, $originId, $quotedText);
    }

    /**
     * Point a forwarded message at the origin record of the original.
     */
    private static function linkReshare(int $messageId, int $originalMessageId, int $mediaId, int $senderId): void
    {
        $originId = (int) Db::val(
            'SELECT `origin_id` FROM `messages` WHERE `id` = ?',
            [$originalMessageId],
            0
        );
        if ($originId <= 0) {
            $originId = (int) Db::val(
                'SELECT `origin_id` FROM `media` WHERE `id` = (SELECT `media_id` FROM `messages` WHERE `id` = ?)',
                [$originalMessageId],
                0
            );
        }
        if ($originId <= 0) {
            // Nothing to link against - the original never carried an origin.
            return;
        }
        OriginService::linkReshare(
            $originId,
            $messageId,
            $mediaId > 0 ? $mediaId : null,
            null,
            $senderId,
            OriginService::LINK_RESHARE
        );
    }

    /**
     * The "this looks copied" warning for a sent message.
     *
     * @return array<string,mixed>|null
     */
    public static function similarityWarning(int $userId, ?string $body, int $messageId): ?array
    {
        if ($body === null || trim($body) === '') {
            return null;
        }
        return OriginService::checkText($userId, $body, $messageId > 0 ? $messageId : null);
    }

    /**
     * Create the inbox entry for every other member.
     *
     * Muted chats, the "none" notification level and the quiet hours from
     * `notification_settings` suppress the entry entirely.
     *
     * @param array<int,array<string,mixed>> $members
     */
    private static function createNotifications(
        int $conversationId,
        int $senderId,
        int $messageId,
        array $members,
        string $type,
        ?string $body,
        bool $e2e
    ): void {
        if ($members === []) {
            return;
        }
        $senderName = self::senderName($senderId);
        $preview = self::previewText($type, $body, $e2e);
        $notificationSettings = self::notificationSettings(array_map(
            static fn (array $member): int => (int) $member['user_id'],
            $members
        ));

        foreach ($members as $member) {
            $userId = (int) $member['user_id'];
            if (!self::mayNotify($member, $notificationSettings[$userId] ?? null)) {
                continue;
            }
            Db::insert('notifications', [
                'user_id' => $userId,
                'type' => 'message',
                'title' => $senderName,
                'body' => $preview,
                'data' => json_encode([
                    'conversation_id' => $conversationId,
                    'message_id' => $messageId,
                    'type' => $type,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'actor_id' => $senderId,
                'conversation_id' => $conversationId,
                'message_id' => $messageId,
                'created_at' => Db::now(),
            ]);
        }
    }

    /**
     * Notification preferences of several users in one query.
     *
     * @param int[] $userIds
     * @return array<int,array<string,mixed>|null>
     */
    private static function notificationSettings(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = Db::all(
            'SELECT * FROM `notification_settings` WHERE `user_id` IN (' . self::placeholders($userIds) . ')',
            $userIds
        );
        $out = [];
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            $feature = (string) $row['feature'];
            if ($feature === 'chat' || !isset($out[$userId])) {
                $out[$userId] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $member
     * @param array<string,mixed>|null $settings
     */
    private static function mayNotify(array $member, ?array $settings): bool
    {
        $level = strtolower((string) ($member['notification_level'] ?? ConversationService::NOTIFY_ALL));
        if ($level === ConversationService::NOTIFY_MUTE || $level === ConversationService::NOTIFY_NONE) {
            return false;
        }
        $mutedUntil = $member['muted_until'] ?? null;
        if ($mutedUntil !== null && strtotime((string) $mutedUntil) > time()) {
            return false;
        }
        if ($settings === null) {
            return true;
        }
        $settingLevel = strtolower((string) ($settings['level'] ?? 'all'));
        if ($settingLevel === ConversationService::NOTIFY_MUTE || $settingLevel === ConversationService::NOTIFY_NONE) {
            return false;
        }
        return !self::inQuietHours($settings);
    }

    /** True when the current time falls into the configured quiet window. */
    private static function inQuietHours(array $settings): bool
    {
        $start = trim((string) ($settings['quiet_start'] ?? ''));
        $end = trim((string) ($settings['quiet_end'] ?? ''));
        if ($start === '' || $end === '') {
            return false;
        }
        $from = self::minutesOfDay($start);
        $to = self::minutesOfDay($end);
        if ($from === null || $to === null || $from === $to) {
            return false;
        }
        $now = ((int) gmdate('G')) * 60 + (int) gmdate('i');
        if ($from < $to) {
            return $now >= $from && $now < $to;
        }
        // The window wraps around midnight.
        return $now >= $from || $now < $to;
    }

    private static function minutesOfDay(string $value): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', $value, $m) !== 1) {
            return null;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    /** One-line preview used in the inbox list. */
    private static function previewText(string $type, ?string $body, bool $e2e): string
    {
        if ($e2e) {
            return 'Encrypted message';
        }
        if ($type === self::TYPE_TEXT && $body !== null && $body !== '') {
            return Str::excerpt($body, 120);
        }
        return match ($type) {
            self::TYPE_IMAGE => 'Sent a photo',
            self::TYPE_VIDEO => 'Sent a video',
            self::TYPE_AUDIO => 'Sent an audio file',
            self::TYPE_VOICE => 'Sent a voice message',
            self::TYPE_FILE => 'Sent a file',
            self::TYPE_SYSTEM => 'Conversation update',
            default => 'New message',
        };
    }

    private static function senderName(int $senderId): string
    {
        $row = Db::one(
            'SELECT p.`display_name`, u.`username`
             FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE u.`id` = ? LIMIT 1',
            [$senderId]
        );
        if ($row === null) {
            return 'Someone';
        }
        $name = trim((string) ($row['display_name'] ?? ''));
        return $name !== '' ? $name : (string) ($row['username'] ?? 'Someone');
    }

    /** @param array<string,mixed> $message */
    private static function assertOwner(array $message, int $userId): void
    {
        if ((int) ($message['sender_id'] ?? 0) !== $userId) {
            throw HttpException::forbidden('You can only change your own messages.');
        }
    }

    /** The referenced message must live in the conversation it is used in. */
    private static function assertInConversation(int $messageId, int $conversationId, string $field): void
    {
        $message = Db::one('SELECT `conversation_id` FROM `messages` WHERE `id` = ? LIMIT 1', [$messageId]);
        if ($message === null || (int) $message['conversation_id'] !== $conversationId) {
            throw HttpException::validation([$field => 'That message is not part of this conversation.']);
        }
    }

    /** True when the user is an active member of the conversation of a message. */
    private static function canReadMessage(int $userId, int $conversationId): bool
    {
        return Db::exists(
            'conversation_members',
            '`conversation_id` = ? AND `user_id` = ? AND `status` = ?',
            [$conversationId, $userId, ConversationService::MEMBER_STATUS_ACTIVE]
        );
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param int[] $ids */
    private static function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }
}
