<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;

/**
 * Platform announcements - the banners the administrator publishes for the
 * whole user base.
 */
final class AnnouncementService
{
    /** @var string[] */
    public const LEVELS = ['info', 'warning', 'critical'];

    /**
     * Publish an announcement.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function create(array $data, int $actorId): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::validation(['title' => 'Give the announcement a title.']);
        }
        $body = trim((string) ($data['body'] ?? ''));
        $level = strtolower(trim((string) ($data['level'] ?? 'info')));
        if (!in_array($level, self::LEVELS, true)) {
            throw HttpException::validation(['level' => 'Level must be info, warning or critical.']);
        }

        $startsAt = self::timestamp($data['starts_at'] ?? null);
        $endsAt = self::timestamp($data['ends_at'] ?? null);
        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            throw HttpException::validation(['ends_at' => 'The end date must be after the start date.']);
        }

        $announcementId = Db::insert('announcements', [
            'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 4000),
            'level' => $level,
            'is_active' => 1,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'created_by' => $actorId,
            'created_at' => Db::now(),
        ]);

        Audit::log('admin.announcement_created', $actorId, 'announcement', $announcementId, [
            'actor_role' => Auth::role(),
            'title' => $title,
            'level' => $level,
        ]);

        return [
            'id' => $announcementId,
            'title' => $title,
            'body' => $body,
            'level' => $level,
            'is_active' => true,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'created_at' => Db::now(),
        ];
    }

    /**
     * The announcements, newest first.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function list(int $limit, int $offset): array
    {
        $total = (int) Db::count('announcements');

        $rows = Db::all(
            'SELECT a.*, u.`username` AS `created_by_username`
             FROM `announcements` a LEFT JOIN `users` u ON u.`id` = a.`created_by`
             ORDER BY a.`id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'body' => (string) $row['body'],
                'level' => (string) $row['level'],
                'is_active' => (bool) $row['is_active'],
                'starts_at' => $row['starts_at'] ?? null,
                'ends_at' => $row['ends_at'] ?? null,
                'created_by' => $row['created_by'] === null ? null : (int) $row['created_by'],
                'created_by_username' => $row['created_by_username'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'is_live' => self::isLive($row['starts_at'] ?? null, $row['ends_at'] ?? null, (bool) $row['is_active']),
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Remove an announcement.
     *
     * @return array<string,mixed>
     */
    public static function delete(int $announcementId, int $actorId): array
    {
        $announcement = Db::one('SELECT * FROM `announcements` WHERE `id` = ? LIMIT 1', [$announcementId]);
        if ($announcement === null) {
            throw HttpException::notFound('No such announcement.');
        }

        Db::delete('announcements', '`id` = ?', [$announcementId]);

        Audit::log('admin.announcement_deleted', $actorId, 'announcement', $announcementId, [
            'actor_role' => Auth::role(),
            'title' => (string) $announcement['title'],
        ]);

        return ['id' => $announcementId, 'deleted' => true];
    }

    /**
     * The announcements that are live right now (used by the app banner).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function live(int $limit = 5): array
    {
        $now = Db::now();
        $rows = Db::all(
            'SELECT `id`, `title`, `body`, `level`, `starts_at`, `ends_at`, `created_at`
             FROM `announcements`
             WHERE `is_active` = 1 AND (`starts_at` IS NULL OR `starts_at` <= ?) AND (`ends_at` IS NULL OR `ends_at` >= ?)
             ORDER BY `id` DESC LIMIT ?',
            [$now, $now, $limit]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'body' => (string) $row['body'],
                'level' => (string) $row['level'],
                'starts_at' => $row['starts_at'] ?? null,
                'ends_at' => $row['ends_at'] ?? null,
            ];
        }
        return $out;
    }

    private static function isLive(?string $startsAt, ?string $endsAt, bool $isActive): bool
    {
        if (!$isActive) {
            return false;
        }
        $now = Db::now();
        if ($startsAt !== null && $startsAt > $now) {
            return false;
        }
        if ($endsAt !== null && $endsAt < $now) {
            return false;
        }
        return true;
    }

    /**
     * Normalise a date the administrator typed in.
     */
    private static function timestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return null;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            throw HttpException::validation(['starts_at' => 'That date could not be understood.']);
        }
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
