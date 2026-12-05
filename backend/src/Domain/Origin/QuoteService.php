<?php
declare(strict_types=1);

namespace App\Domain\Origin;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;

/**
 * The /quote command.
 *
 * "/quote something" searches the texts the caller may quote and returns
 * the matches together with the block the client inserts into the message.
 *
 * A quote is a LINK, never a new origin: the quoted content keeps the origin
 * it already had, the quote itself is stored in `quote_links` and the new
 * message is added to the origin as a "quote" link.
 */
final class QuoteService
{
    /** Feature flag: the /quote command. */
    public const FLAG_FIND_QUOTE = 'origin.find_quote';

    /** Longest quote body. */
    private const MAX_BODY = 4096;

    /**
     * Search the quotable texts.
     *
     * @return array<string,mixed>
     */
    public static function search(int $userId, string $query, ?int $limit = null): array
    {
        if ($query === '' || trim($query) === '') {
            throw HttpException::validation(['q' => 'Type something to search for.']);
        }

        if ($limit === null) {
            $limit = Settings::settingInt(OriginService::SETTING_MAX_QUOTE_RESULTS, $userId, 10);
        }
        $limit = max(1, min($limit, 50));

        $matches = OriginService::searchQuotable($query, $userId, $limit);

        $items = [];
        foreach ($matches as $match) {
            $items[] = [
                'id' => (int) $match['id'],
                'type' => (string) $match['type'],
                'author' => $match['author'],
                'text' => (string) $match['text'],
                'excerpt' => Str::excerpt((string) $match['text'], 200),
                'created_at' => (string) $match['created_at'],
                'origin_id' => $match['origin_id'] ?? null,
                'quote' => [
                    'type' => (string) $match['type'],
                    'id' => (int) $match['id'],
                    'insert' => [
                        'kind' => 'quote_block',
                        'original_type' => (string) $match['type'],
                        'original_id' => (int) $match['id'],
                        'author' => $match['author'],
                        'text' => Str::excerpt((string) $match['text'], 300),
                    ],
                ],
            ];
        }

        return [
            'items' => $items,
            '_meta' => [
                'count' => count($items),
                'limit' => $limit,
                'query' => $query,
            ],
        ];
    }

    /**
     * Publish a quote.
     *
     * The quote is sent as a message into the conversation of the quoted
     * text (or into the conversation the caller picked). The quoted content
     * keeps its origin - the quote adds a link, never a new record.
     *
     * @return array<string,mixed>
     */
    public static function create(int $userId, ?int $originalMessageId, ?int $originalPostId, string $body, ?int $conversationId = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw HttpException::validation(['body' => 'Write something before you quote.']);
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw HttpException::validation(['body' => 'The quote is too long.']);
        }
        if ($originalMessageId === null && $originalPostId === null) {
            throw HttpException::validation(['original_message_id' => 'Quote a message or a post.']);
        }

        $original = self::resolveOriginal($userId, $originalMessageId, $originalPostId);
        $conversationId = $conversationId ?? $original['conversation_id'];
        if ($conversationId === null) {
            throw HttpException::validation(['conversation_id' => 'Pick a conversation for the quote.']);
        }

        $meta = [
            'quote' => [
                'original_type' => $original['type'],
                'original_id' => $original['id'],
                'author_id' => $original['author_id'],
                'text' => Str::excerpt($original['text'], 300),
            ],
        ];

        $messageId = self::sendQuoteMessage($conversationId, $userId, $body, $meta, $original);

        // The link between the quote and the original.
        if ($messageId > 0) {
            $existing = Db::one('SELECT `id` FROM `quote_links` WHERE `message_id` = ? LIMIT 1', [$messageId]);
            if ($existing === null) {
                OriginService::recordQuote(
                    $messageId,
                    (int) $original['id'],
                    $original['origin_id'] === null ? null : (int) $original['origin_id'],
                    $original['text']
                );
            } elseif ($original['origin_id'] !== null) {
                Db::update('quote_links', ['origin_id' => (int) $original['origin_id']], '`id` = ?', [(int) $existing['id']]);
            }

            // The origin keeps the trace of the quote as well.
            if ($original['origin_id'] !== null) {
                OriginService::linkContent(
                    (int) $original['origin_id'],
                    $messageId,
                    null,
                    null,
                    null,
                    $userId,
                    OriginService::LINK_QUOTE
                );
            }
        }

        return [
            'message' => [
                'id' => $messageId,
                'conversation_id' => $conversationId,
                'body' => $body,
                'quote' => $meta['quote'],
            ],
            'quote_link' => [
                'message_id' => $messageId,
                'original_type' => $original['type'],
                'original_id' => (int) $original['id'],
                'origin_id' => $original['origin_id'] === null ? null : (int) $original['origin_id'],
                'is_new_origin' => false,
            ],
        ];
    }

    /**
     * Load the text that is being quoted.
     *
     * @return array<string,mixed>
     */
    private static function resolveOriginal(int $userId, ?int $originalMessageId, ?int $originalPostId): array
    {
        if ($originalMessageId !== null && $originalMessageId > 0) {
            $message = Db::one(
                'SELECT `id`, `conversation_id`, `sender_id`, `body`, `origin_id`, `deleted_at`
                 FROM `messages` WHERE `id` = ? LIMIT 1',
                [$originalMessageId]
            );
            if ($message === null || $message['deleted_at'] !== null) {
                throw HttpException::notFound('That message no longer exists.');
            }
            if (!self::mayQuote($userId, 'message', (int) $message['id'])) {
                throw HttpException::forbidden('You may not quote that message.');
            }

            $originId = $message['origin_id'] === null ? null : (int) $message['origin_id'];
            if ($originId === null) {
                $originId = self::originIdOf('message_id', (int) $message['id']);
            }

            return [
                'type' => 'message',
                'id' => (int) $message['id'],
                'conversation_id' => (int) $message['conversation_id'],
                'author_id' => (int) $message['sender_id'],
                'text' => (string) ($message['body'] ?? ''),
                'origin_id' => $originId,
            ];
        }

        $post = Db::one(
            'SELECT `id`, `author_id`, `body`, `visibility`, `origin_id`, `deleted_at` FROM `posts` WHERE `id` = ? LIMIT 1',
            [(int) $originalPostId]
        );
        if ($post === null || $post['deleted_at'] !== null) {
            throw HttpException::notFound('That post no longer exists.');
        }
        if ((string) $post['visibility'] !== 'public' && (int) $post['author_id'] !== $userId) {
            throw HttpException::forbidden('You may not quote that post.');
        }
        if (!self::mayQuote($userId, 'post', (int) $post['id'])) {
            throw HttpException::forbidden('You may not quote that post.');
        }

        $originId = $post['origin_id'] === null ? null : (int) $post['origin_id'];
        if ($originId === null) {
            $originId = self::originIdOf('post_id', (int) $post['id']);
        }

        return [
            'type' => 'post',
            'id' => (int) $post['id'],
            'conversation_id' => self::ensureDirectConversation($userId, (int) $post['author_id']),
            'author_id' => (int) $post['author_id'],
            'text' => (string) ($post['body'] ?? ''),
            'origin_id' => $originId,
        ];
    }

    /**
     * The direct chat between two people.
     *
     * A quoted post has no conversation of its own, so the quote is
     * delivered in the chat with the author of the post.
     */
    private static function ensureDirectConversation(int $userId, int $otherUserId): ?int
    {
        if ($otherUserId <= 0 || $otherUserId === $userId) {
            return null;
        }

        if (class_exists('\App\Domain\Chat\ConversationService')) {
            try {
                $conversation = \App\Domain\Chat\ConversationService::findOrCreateDirect($userId, $otherUserId);
                $id = (int) ($conversation['id'] ?? 0);
                return $id > 0 ? $id : null;
            } catch (\Throwable) {
                return null;
            }
        }

        $existing = Db::one(
            'SELECT c.`id` FROM `conversations` c
             JOIN `conversation_members` m1 ON m1.`conversation_id` = c.`id` AND m1.`user_id` = ?
             JOIN `conversation_members` m2 ON m2.`conversation_id` = c.`id` AND m2.`user_id` = ?
             WHERE c.`type` = ? AND m1.`status` = ? AND m2.`status` = ? LIMIT 1',
            [$userId, $otherUserId, 'direct', 'active', 'active']
        );
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $now = Db::now();
        $conversationId = Db::insert('conversations', [
            'type' => 'direct',
            'title' => null,
            'avatar_path' => null,
            'description' => null,
            'created_by' => $userId,
            'owner_id' => $userId,
            'group_id' => null,
            'broadcast_id' => null,
            'last_message_id' => null,
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach ([$userId, $otherUserId] as $memberId) {
            Db::insert('conversation_members', [
                'conversation_id' => $conversationId,
                'user_id' => $memberId,
                'role' => 'member',
                'status' => 'active',
                'joined_at' => $now,
                'left_at' => null,
                'last_read_message_id' => null,
                'muted_until' => null,
                'archived' => 0,
                'pinned' => 0,
                'notification_level' => 'all',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $conversationId;
    }

    /**
     * Send the quote as a message.
     *
     * The chat module owns the message table, so its send method is used
     * when it is installed - that keeps the receipts, the notifications and
     * the inbox entries consistent.
     *
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $original
     */
    private static function sendQuoteMessage(int $conversationId, int $userId, string $body, array $meta, array $original): int
    {
        if (class_exists('\App\Domain\Chat\MessageService')) {
            try {
                $sent = \App\Domain\Chat\MessageService::send($conversationId, $userId, [
                    'type' => 'text',
                    'body' => $body,
                    'meta' => $meta,
                ]);
                return (int) ($sent['id'] ?? 0);
            } catch (HttpException $e) {
                // The chat module refused the message (membership, block, …).
                throw $e;
            }
        }

        // Fallback for installations without the chat module.
        $now = Db::now();
        $messageId = Db::insert('messages', [
            'conversation_id' => $conversationId,
            'sender_id' => $userId,
            'type' => 'text',
            'body' => $body,
            'body_ciphertext' => null,
            'nonce' => null,
            'e2e' => 0,
            'reply_to_id' => null,
            'forwarded_from_message_id' => null,
            'origin_id' => $original['origin_id'] === null ? null : (int) $original['origin_id'],
            'media_id' => null,
            'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_pinned' => 0,
            'edited_at' => null,
            'deleted_at' => null,
            'deleted_by' => null,
            'created_at' => $now,
        ]);

        Db::update(
            'conversations',
            ['last_message_id' => $messageId, 'last_activity_at' => $now, 'updated_at' => $now],
            '`id` = ?',
            [$conversationId]
        );

        return $messageId;
    }

    /**
     * May the caller quote this piece of content?
     *
     * Premium content needs an unlock - a paywalled text may not be quoted
     * for free.
     */
    private static function mayQuote(int $userId, string $itemType, int $refId): bool
    {
        return OriginService::hasPremiumAccess($userId, $itemType, $refId);
    }

    /**
     * The origin of a message or a post (through the link table).
     */
    private static function originIdOf(string $column, int $id): ?int
    {
        if (!in_array($column, ['message_id', 'post_id', 'comment_id', 'media_id'], true)) {
            return null;
        }
        $originId = Db::val(
            'SELECT `origin_id` FROM `origin_links` WHERE `' . $column . '` = ? ORDER BY `id` ASC LIMIT 1',
            [$id]
        );
        return $originId === null ? null : (int) $originId;
    }
}
