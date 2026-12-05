<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Cache;
use App\Core\Db;

/**
 * Message search.
 *
 * The search only ever looks at conversations the caller is a member of.
 * The portable `LIKE` form is used everywhere; on MySQL the full-text index
 * is used when the deployment actually ships one.
 */
final class SearchService
{
    /** Maximum length of the search term. */
    private const MAX_QUERY_LENGTH = 120;

    /**
     * Search inside the messages of the caller's conversations.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function search(int $userId, string $query, ?int $conversationId, int $limit, int $offset): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $params = [$userId, ConversationService::MEMBER_STATUS_ACTIVE];
        $filters = '';

        if ($conversationId !== null && $conversationId > 0) {
            $filters .= ' AND m.`conversation_id` = ?';
            $params[] = $conversationId;
        }

        if (self::supportsFullText()) {
            if (Db::isSqlite()) {
                $filters .= ' AND messages_fts MATCH ?';
                $params[] = self::booleanMode($query);
            } else {
                $filters .= ' AND MATCH(m.`body`) AGAINST (? IN BOOLEAN MODE)';
                $params[] = self::booleanMode($query);
            }
        } else {
            $filters .= ' AND m.`body` LIKE ? ESCAPE \'!\'';
            $params[] = '%' . self::escapeLike($query) . '%';
        }

        $params[] = $limit;
        $params[] = $offset;

$from = 'FROM `messages` m
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ? AND cm.`status` = ?
             LEFT JOIN `users` u ON u.`id` = m.`sender_id`
             LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`';

        if (Db::isSqlite() && self::supportsFullText()) {
            $from .= '
             INNER JOIN `messages_fts` ON `messages_fts`.`rowid` = m.`id`';
        }

        $rows = Db::all(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
             ' . $from . '
             WHERE m.`deleted_at` IS NULL' . $filters . '
             ORDER BY m.`id` DESC
             LIMIT ? OFFSET ?',
            $params
        );

        return array_map(static fn (array $row): array => self::shapeHit($row), $rows);
    }

    /** Number of hits for the same query - used for the pagination meta. */
    public static function count(int $userId, string $query, ?int $conversationId): int
    {
        $query = trim($query);
        if ($query === '') {
            return 0;
        }
        $params = [$userId, ConversationService::MEMBER_STATUS_ACTIVE];
        $filters = '';
        if ($conversationId !== null && $conversationId > 0) {
            $filters .= ' AND m.`conversation_id` = ?';
            $params[] = $conversationId;
        }
        if (self::supportsFullText()) {
            if (Db::isSqlite()) {
                $filters .= ' AND messages_fts MATCH ?';
                $params[] = self::booleanMode($query);
            } else {
                $filters .= ' AND MATCH(m.`body`) AGAINST (? IN BOOLEAN MODE)';
                $params[] = self::booleanMode($query);
            }
        } else {
            $filters .= ' AND m.`body` LIKE ? ESCAPE \'!\'';
            $params[] = '%' . self::escapeLike($query) . '%';
        }

$from = 'FROM `messages` m
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ? AND cm.`status` = ?';

        if (Db::isSqlite() && self::supportsFullText()) {
            $from .= '
             INNER JOIN `messages_fts` ON `messages_fts`.`rowid` = m.`id`';
        }

        return (int) Db::val(
            'SELECT COUNT(*)
             ' . $from . '
             WHERE m.`deleted_at` IS NULL' . $filters,
            $params,
            0
        );
    }

    /**
     * Messages the caller starred.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function starred(int $userId, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT m.*, u.`username` AS `sender_username`, p.`display_name` AS `sender_name`, p.`avatar_path` AS `sender_avatar`
             FROM `message_stars` s
             INNER JOIN `messages` m ON m.`id` = s.`message_id`
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ? AND cm.`status` = ?
             LEFT JOIN `users` u ON u.`id` = m.`sender_id`
             LEFT JOIN `profiles` p ON p.`user_id` = m.`sender_id`
             WHERE s.`user_id` = ? AND m.`deleted_at` IS NULL
             ORDER BY s.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, ConversationService::MEMBER_STATUS_ACTIVE, $userId, $limit, $offset]
        );

        return array_map(static fn (array $row): array => self::shapeHit($row), $rows);
    }

    /** Number of starred messages of the caller. */
    public static function starredCount(int $userId): int
    {
        return (int) Db::val(
            'SELECT COUNT(*)
             FROM `message_stars` s
             INNER JOIN `messages` m ON m.`id` = s.`message_id`
             INNER JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id` AND cm.`user_id` = ? AND cm.`status` = ?
             WHERE s.`user_id` = ? AND m.`deleted_at` IS NULL',
            [$userId, ConversationService::MEMBER_STATUS_ACTIVE, $userId],
            0
        );
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeHit(array $row): array
    {
        $e2e = (int) $row['e2e'] === 1;
        return [
            'id' => (int) $row['id'],
            'conversation_id' => (int) $row['conversation_id'],
            'sender_id' => $row['sender_id'] === null ? null : (int) $row['sender_id'],
            'sender' => [
                'id' => $row['sender_id'] === null ? null : (int) $row['sender_id'],
                'username' => $row['sender_username'] ?? null,
                'name' => $row['sender_name'] ?? null,
                'avatar_url' => $row['sender_avatar'] ?? null,
            ],
            'type' => (string) $row['type'],
            'body' => $e2e ? null : ($row['body'] === null ? null : (string) $row['body']),
            'e2e' => $e2e,
            'media_id' => $row['media_id'] === null ? null : (int) $row['media_id'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * Full text search is only used when the deployment really ships the
     * index; otherwise the portable LIKE form is used.
     */
    private static function supportsFullText(): bool
    {
        if (Db::isSqlite()) {
            return Cache::remember('chat:search:fts5', 3600, static function (): bool {
                try {
                    $count = (int) Db::val(
                        'SELECT COUNT(*) FROM sqlite_master WHERE type = ? AND name = ?',
                        ['table', 'messages_fts'],
                        0
                    );
                    return $count > 0;
                } catch (\Throwable) {
                    return false;
                }
            });
        }
        return Cache::remember('chat:search:fulltext', 3600, static function (): bool {
            try {
                $count = (int) Db::val(
                    'SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
                     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ? AND `INDEX_TYPE` = ?',
                    ['messages', 'body', 'FULLTEXT'],
                    0
                );
                return $count > 0;
            } catch (\Throwable) {
                return false;
            }
        });
    }

    /** Boolean-mode term for the MySQL full text search. */
    private static function booleanMode(string $query): string
    {
        $words = preg_split('/\s+/u', $query) ?: [];
        $parts = [];
        foreach ($words as $word) {
            $word = trim($word);
            if ($word === '') {
                continue;
            }
            $parts[] = '+' . $word . '*';
        }
        return implode(' ', $parts);
    }

    /**
     * Escape the LIKE wildcards.
     *
     * "!" is used as the escape character because a backslash would need
     * different quoting on MySQL and SQLite.
     */
    private static function escapeLike(string $query): string
    {
        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            $query = mb_substr($query, 0, self::MAX_QUERY_LENGTH);
        }
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
    }
}
