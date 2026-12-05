<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Db;

/**
 * Notification preferences of one user.
 *
 * Three scopes are combined, the most restrictive one wins:
 *
 *   feature   - a global switch per kind of notification ("calls", "messages")
 *               stored in `notification_settings`.
 *   chat      - per conversation, stored in `conversation_members`.
 *   group     - per group, stored in `notification_settings` under the
 *               synthetic feature key "group:<group_id>".
 *
 * Levels
 *   all   - show in the notification centre and push.
 *   mute  - do not add to the visible centre, but a silent push is still
 *           queued so the device can refresh silently.
 *   none  - nothing at all: no centre entry, no push.
 *
 * Quiet hours work across every scope: during the window nothing is added to
 * the visible centre, the push event is merely deferred until the window
 * ends.
 */
final class Settings
{
    public const LEVEL_ALL  = 'all';
    public const LEVEL_MUTE = 'mute';
    public const LEVEL_NONE = 'none';

    public const LEVELS = [self::LEVEL_ALL, self::LEVEL_MUTE, self::LEVEL_NONE];

    /** The feature row that holds the account wide defaults. */
    public const FEATURE_ALL = 'all';

    /** Prefix of the synthetic feature key used for per group levels. */
    public const GROUP_PREFIX = 'group:';

    /**
     * The raw row of a feature setting.
     *
     * @return array<string,mixed>|null
     */
    public static function row(int $userId, string $feature): ?array
    {
        return Db::one(
            'SELECT * FROM `notification_settings` WHERE `user_id` = ? AND `feature` = ? LIMIT 1',
            [$userId, $feature]
        );
    }

    /**
     * The level of one feature (default: all).
     */
    public static function featureLevel(int $userId, string $feature): string
    {
        $row = self::row($userId, $feature);
        $level = (string) ($row['level'] ?? self::LEVEL_ALL);
        return in_array($level, self::LEVELS, true) ? $level : self::LEVEL_ALL;
    }

    /**
     * The level of one conversation (stored on the membership row).
     */
    public static function chatLevel(int $userId, int $conversationId): string
    {
        $level = Db::val(
            'SELECT `notification_level` FROM `conversation_members` WHERE `conversation_id` = ? AND `user_id` = ? LIMIT 1',
            [$conversationId, $userId]
        );
        $level = is_string($level) ? $level : self::LEVEL_ALL;
        return in_array($level, self::LEVELS, true) ? $level : self::LEVEL_ALL;
    }

    /**
     * The level of one group.
     */
    public static function groupLevel(int $userId, int $groupId): string
    {
        return self::featureLevel($userId, self::GROUP_PREFIX . $groupId);
    }

    /**
     * Combine every scope - the most restrictive level wins.
     */
    public static function resolveLevel(int $userId, string $feature, ?int $conversationId = null, ?int $groupId = null): string
    {
        $levels = [self::featureLevel($userId, $feature), self::featureLevel($userId, self::FEATURE_ALL)];

        if ($conversationId !== null) {
            $levels[] = self::chatLevel($userId, $conversationId);
        }
        if ($groupId !== null) {
            $levels[] = self::groupLevel($userId, $groupId);
        }

        if (in_array(self::LEVEL_NONE, $levels, true)) {
            return self::LEVEL_NONE;
        }
        if (in_array(self::LEVEL_MUTE, $levels, true)) {
            return self::LEVEL_MUTE;
        }
        return self::LEVEL_ALL;
    }

    /**
     * The quiet hours of a user.
     *
     * The window may be stored on the feature row or on the account wide
     * "all" row - the feature specific one wins.
     *
     * @return array{start:string,end:string}|null
     */
    public static function quietHours(int $userId, string $feature = self::FEATURE_ALL): ?array
    {
        foreach (array_unique([$feature, self::FEATURE_ALL]) as $key) {
            $row = self::row($userId, $key);
            if ($row === null) {
                continue;
            }
            $start = trim((string) ($row['quiet_start'] ?? ''));
            $end = trim((string) ($row['quiet_end'] ?? ''));
            if ($start !== '' && $end !== '' && $start !== $end) {
                return ['start' => $start, 'end' => $end];
            }
        }
        return null;
    }

    /**
     * Is the given moment inside the quiet hours?
     */
    public static function inQuietHours(int $userId, string $feature = self::FEATURE_ALL, ?int $timestamp = null): bool
    {
        $hours = self::quietHours($userId, $feature);
        if ($hours === null) {
            return false;
        }

        $moment = $timestamp ?? time();
        $now = (int) date('H', $moment) * 60 + (int) date('i', $moment);
        $from = self::minutes($hours['start']);
        $to = self::minutes($hours['end']);
        if ($from < 0 || $to < 0) {
            return false;
        }

        if ($from === $to) {
            return false;
        }
        if ($from < $to) {
            return $now >= $from && $now < $to;
        }
        // The window wraps around midnight (22:00 -> 07:00).
        return $now >= $from || $now < $to;
    }

    /**
     * The next moment the quiet hours end (used to defer a push event).
     */
    public static function quietHoursEnd(int $userId, string $feature = self::FEATURE_ALL, ?int $timestamp = null): ?int
    {
        $hours = self::quietHours($userId, $feature);
        if ($hours === null) {
            return null;
        }
        $to = self::minutes($hours['end']);
        if ($to < 0) {
            return null;
        }
        $moment = $timestamp ?? time();
        $end = (int) date('Y-m-d', $moment) . ' ' . sprintf('%02d:%02d:00', intdiv($to, 60), $to % 60);
        $endAt = (int) strtotime($end);
        if ($endAt <= $moment) {
            $endAt = strtotime('+1 day', $endAt);
        }
        return $endAt;
    }

    /**
     * Store the preferences of one feature.
     *
     * @return array<string,mixed>
     */
    public static function set(int $userId, string $feature, string $level, ?string $quietStart = null, ?string $quietEnd = null): array
    {
        $now = Db::now();

        $existing = self::row($userId, $feature);
        $data = [
            'level'      => $level,
            'quiet_start' => $quietStart,
            'quiet_end'  => $quietEnd,
            'updated_at' => $now,
        ];

        if ($existing === null) {
            Db::insert('notification_settings', array_merge(['user_id' => $userId, 'feature' => $feature], $data));
        } else {
            Db::update('notification_settings', $data, '`user_id` = ? AND `feature` = ?', [$userId, $feature]);
        }

        return self::describe($userId, $feature);
    }

    /**
     * Every stored preference of a user plus the effective quiet hours.
     *
     * @return array<string,mixed>
     */
    public static function all(int $userId): array
    {
        $rows = Db::all(
            'SELECT `feature`, `level`, `quiet_start`, `quiet_end`, `updated_at` FROM `notification_settings` WHERE `user_id` = ? ORDER BY `feature` ASC',
            [$userId]
        );

        $features = [];
        foreach ($rows as $row) {
            $features[] = [
                'feature'     => (string) $row['feature'],
                'level'       => (string) $row['level'],
                'quiet_start' => $row['quiet_start'],
                'quiet_end'   => $row['quiet_end'],
                'updated_at'  => (string) $row['updated_at'],
            ];
        }

        $hours = self::quietHours($userId);

        return [
            'features'    => $features,
            'quiet_hours' => [
                'start'  => $hours['start'] ?? null,
                'end'    => $hours['end'] ?? null,
                'active' => self::inQuietHours($userId),
            ],
            'levels'      => self::LEVELS,
        ];
    }

    /**
     * The effective settings of one feature.
     *
     * @return array<string,mixed>
     */
    public static function describe(int $userId, string $feature): array
    {
        $row = self::row($userId, $feature);
        $hours = self::quietHours($userId, $feature);

        return [
            'feature'     => $feature,
            'level'       => (string) ($row['level'] ?? self::LEVEL_ALL),
            'quiet_start' => $hours['start'] ?? null,
            'quiet_end'   => $hours['end'] ?? null,
            'updated_at'  => $row['updated_at'] ?? null,
        ];
    }

    /** "HH:MM" -> minutes of the day (-1 when the value is invalid). */
    private static function minutes(string $time): int
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($time), $m) !== 1) {
            return -1;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
