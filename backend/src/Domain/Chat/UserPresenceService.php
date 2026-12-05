<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Cache;
use App\Core\Db;
use App\Core\HttpException;

/**
 * User presence: online/offline/away/do_not_disturb, last seen, typing and
 * voice-recording indicators persisted to the database (not just cache).
 *
 * The existing PresenceService handles ephemeral typing signals in cache.
 * This service owns the durable presence row that survives reconnects.
 */
final class UserPresenceService
{
    public const STATUS_ONLINE       = 'online';
    public const STATUS_OFFLINE      = 'offline';
    public const STATUS_AWAY         = 'away';
    public const STATUS_DO_NOT_DISTURB = 'do_not_disturb';

    /** @var string[] */
    public const STATUSES = [
        self::STATUS_ONLINE,
        self::STATUS_OFFLINE,
        self::STATUS_AWAY,
        self::STATUS_DO_NOT_DISTURB,
    ];

    /** How long before an offline user is considered "away" instead. */
    private const AWAY_AFTER_SECONDS = 300;

    /**
     * Set the user's presence status.
     */
    public static function setStatus(int $userId, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Invalid presence status.']);
        }

        $now = Db::now();
        $existing = Db::one('SELECT `user_id` FROM `user_presence` WHERE `user_id` = ? LIMIT 1', [$userId]);

        if ($existing === null) {
            Db::insert('user_presence', [
                'user_id'              => $userId,
                'status'               => $status,
                'last_seen_at'         => $status === self::STATUS_OFFLINE ? $now : null,
                'last_seen_visibility' => 'contacts',
                'updated_at'           => $now,
            ]);
        } else {
            $data = ['status' => $status, 'updated_at' => $now];
            if ($status === self::STATUS_OFFLINE) {
                $data['last_seen_at'] = $now;
            }
            Db::update('user_presence', $data, '`user_id` = ?', [$userId]);
        }

        // Also update the users.last_seen_at column for compatibility.
        if ($status === self::STATUS_OFFLINE) {
            Db::update('users', ['last_seen_at' => $now, 'updated_at' => $now], '`id` = ?', [$userId]);
        }

        Cache::set('user:presence:' . $userId, $status, 300);
    }

    /**
     * Mark the user as online (e.g. on connection, on activity).
     */
    public static function setOnline(int $userId): void
    {
        self::setStatus($userId, self::STATUS_ONLINE);
    }

    /**
     * Mark the user as offline (e.g. on disconnect, explicit logout).
     */
    public static function setOffline(int $userId): void
    {
        self::setStatus($userId, self::STATUS_OFFLINE);
    }

    /**
     * Mark the user as away (idle for a while).
     */
    public static function setAway(int $userId): void
    {
        self::setStatus($userId, self::STATUS_AWAY);
    }

    /**
     * Get the user's presence status.
     */
    public static function getStatus(int $userId): array
    {
        $cached = Cache::get('user:presence:' . $userId);
        if ($cached !== null && is_string($cached)) {
            return ['user_id' => $userId, 'status' => $cached];
        }

        $row = Db::one(
            'SELECT `status`, `last_seen_at`, `last_seen_visibility`, `is_typing_in`,
                    `typing_expires_at`, `is_recording_voice`, `voice_recording_expires_at`, `updated_at`
             FROM `user_presence` WHERE `user_id` = ? LIMIT 1',
            [$userId]
        );

        if ($row === null) {
            return ['user_id' => $userId, 'status' => self::STATUS_OFFLINE];
        }

        $status = (string) ($row['status'] ?? self::STATUS_OFFLINE);
        // Downgrade "online" to "away" if the user hasn't been active recently.
        if ($status === self::STATUS_ONLINE) {
            $updated = strtotime((string) ($row['updated_at'] ?? ''));
            if ($updated !== false && time() - $updated > self::AWAY_AFTER_SECONDS) {
                $status = self::STATUS_AWAY;
            }
        }

        return [
            'user_id'                 => $userId,
            'status'                  => $status,
            'last_seen_at'            => $row['last_seen_at'] ?? null,
            'last_seen_visibility'    => $row['last_seen_visibility'] ?? 'contacts',
            'is_typing_in'            => $row['is_typing_in'] !== null ? (int) $row['is_typing_in'] : null,
            'typing_expires_at'       => $row['typing_expires_at'] ?? null,
            'is_recording_voice'      => (bool) ($row['is_recording_voice'] ?? false),
            'voice_recording_expires_at' => $row['voice_recording_expires_at'] ?? null,
            'updated_at'              => $row['updated_at'] ?? null,
        ];
    }

    /**
     * Get presence for multiple users.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function getStatuses(array $userIds): array
    {
        $out = [];
        foreach ($userIds as $userId) {
            $out[(int) $userId] = self::getStatus((int) $userId);
        }
        return $out;
    }

    /**
     * Set typing in a conversation (persisted, for cross-device sync).
     */
    public static function setTypingIn(int $userId, ?int $conversationId, int $ttlSeconds = 5): void
    {
        $now = Db::now();
        $expires = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);
        Db::update('user_presence', [
            'is_typing_in'       => $conversationId,
            'typing_expires_at'  => $expires,
            'updated_at'         => $now,
        ], '`user_id` = ?', [$userId]);
    }

    /**
     * Clear typing for a user.
     */
    public static function clearTyping(int $userId): void
    {
        Db::update('user_presence', [
            'is_typing_in'       => null,
            'typing_expires_at'  => null,
            'updated_at'         => Db::now(),
        ], '`user_id` = ?', [$userId]);
    }

    /**
     * Set voice recording state.
     */
    public static function setRecordingVoice(int $userId, bool $recording, int $ttlSeconds = 300): void
    {
        $now = Db::now();
        $expires = $recording ? gmdate('Y-m-d H:i:s', time() + $ttlSeconds) : null;
        Db::update('user_presence', [
            'is_recording_voice'       => $recording ? 1 : 0,
            'voice_recording_expires_at' => $expires,
            'updated_at'               => $now,
        ], '`user_id` = ?', [$userId]);
    }

    /**
     * Upsert a presence row (called on login/connect).
     */
    public static function upsert(int $userId, string $status = self::STATUS_ONLINE): void
    {
        self::setStatus($userId, $status);
    }
}
