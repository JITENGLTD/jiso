<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Cache;

/**
 * Ephemeral presence for the chat: who is typing right now.
 *
 * Typing indicators are never written to the database - they would produce a
 * write per keystroke. They live in the cache for a few seconds and expire
 * on their own.
 */
final class PresenceService
{
    /** How long a "still typing" signal stays valid. */
    public const TYPING_TTL_SECONDS = 4;

    /** How long the cached map itself is kept around. */
    private const CACHE_TTL_SECONDS = 10;

    /**
     * Flag the caller as typing (or as no longer typing).
     */
    public static function setTyping(int $conversationId, int $userId, bool $typing, string $name = ''): void
    {
        $key = self::key($conversationId);
        $state = self::read($key);

        if (!$typing) {
            unset($state[$userId]);
        } else {
            $state[$userId] = [
                'expires' => time() + self::TYPING_TTL_SECONDS,
                'name' => $name,
            ];
        }

        Cache::set($key, $state, self::CACHE_TTL_SECONDS);
    }

    /**
     * Everybody who is typing in the conversation right now.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function typingUsers(int $conversationId, int $excludeUserId = 0): array
    {
        $state = self::read(self::key($conversationId));
        $now = time();
        $out = [];

        foreach ($state as $userId => $entry) {
            $userId = (int) $userId;
            if ($userId === $excludeUserId) {
                continue;
            }
            $expires = (int) ($entry['expires'] ?? 0);
            if ($expires <= $now) {
                continue;
            }
            $out[] = [
                'user_id' => $userId,
                'name' => (string) ($entry['name'] ?? ''),
                'expires_in' => $expires - $now,
            ];
        }

        return $out;
    }

    /** Drop every typing signal of a conversation (e.g. when the chat closes). */
    public static function clear(int $conversationId): void
    {
        Cache::forget(self::key($conversationId));
    }

    private static function key(int $conversationId): string
    {
        return 'chat:typing:' . $conversationId;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function read(string $key): array
    {
        $state = Cache::get($key, []);
        return is_array($state) ? $state : [];
    }
}
