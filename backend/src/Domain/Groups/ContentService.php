<?php
declare(strict_types=1);

namespace App\Domain\Groups;

use App\Core\Db;
use App\Core\HttpException;

/**
 * The content library of a group: shared media, podcasts and announcements.
 *
 * All three lists are bounded and paginated - a group library may grow very
 * large and the app must never load it in one query.
 */
final class ContentService
{
    /* ------------------------------------------------------------------ */
    /* Media library                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listMedia(int $groupId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `group_media` WHERE `group_id` = ?', [$groupId], 0);
        $rows = Db::all(
            'SELECT gm.*, m.`kind`, m.`mime_type`, m.`size_bytes`, m.`storage_path`, m.`thumb_path`
             FROM `group_media` gm
             LEFT JOIN `media` m ON m.`id` = gm.`media_id`
             WHERE gm.`group_id` = ?
             ORDER BY gm.`id` DESC
             LIMIT ? OFFSET ?',
            [$groupId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Add a media item to the group library.
     *
     * @return array<string,mixed>
     */
    public static function addMedia(int $groupId, int $actorId, int $mediaId, string $title, bool $isPremium, int $priceCoins): array
    {
        self::assertMediaExists($mediaId);
        $existing = Db::one(
            'SELECT * FROM `group_media` WHERE `group_id` = ? AND `media_id` = ? LIMIT 1',
            [$groupId, $mediaId]
        );
        if ($existing !== null) {
            throw HttpException::conflict('That media item is already in the group library.');
        }
        $now = Db::now();
        $id = Db::insert('group_media', [
            'group_id' => $groupId,
            'media_id' => $mediaId,
            'uploaded_by' => $actorId,
            'title' => trim($title) !== '' ? trim($title) : null,
            'is_premium' => $isPremium ? 1 : 0,
            'price_units' => GroupService::coinsToUnits($priceCoins, $actorId),
            'created_at' => $now,
        ]);
        return Db::one('SELECT * FROM `group_media` WHERE `id` = ? LIMIT 1', [$id]) ?? [];
    }

    /**
     * Remove a media item from the library.
     *
     * The path segment may be the media id or the id of the library row.
     */
    public static function removeMedia(int $groupId, int $mediaReference): void
    {
        $row = Db::one(
            'SELECT * FROM `group_media` WHERE `group_id` = ? AND `media_id` = ? LIMIT 1',
            [$groupId, $mediaReference]
        );
        if ($row === null) {
            $row = Db::one(
                'SELECT * FROM `group_media` WHERE `group_id` = ? AND `id` = ? LIMIT 1',
                [$groupId, $mediaReference]
            );
        }
        if ($row === null) {
            throw HttpException::notFound('That media item is not in the group library.');
        }
        Db::delete('group_media', '`id` = ?', [(int) $row['id']]);
    }

    /* ------------------------------------------------------------------ */
    /* Podcasts                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listPodcasts(int $groupId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `group_podcasts` WHERE `group_id` = ?', [$groupId], 0);
        $rows = Db::all(
            'SELECT gp.*, m.`kind`, m.`mime_type`, m.`size_bytes`, m.`duration_ms`
             FROM `group_podcasts` gp
             LEFT JOIN `media` m ON m.`id` = gp.`media_id`
             WHERE gp.`group_id` = ?
             ORDER BY gp.`episode_no` DESC, gp.`id` DESC
             LIMIT ? OFFSET ?',
            [$groupId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Publish a podcast episode.
     *
     * @return array<string,mixed>
     */
    public static function addPodcast(
        int $groupId,
        int $actorId,
        string $title,
        string $description,
        ?int $mediaId,
        int $episodeNo,
        bool $isPremium,
        int $priceCoins
    ): array {
        $title = trim($title);
        if ($title === '') {
            throw HttpException::validation(['title' => 'The episode needs a title.']);
        }
        if ($mediaId !== null && $mediaId > 0) {
            self::assertMediaExists($mediaId);
        } else {
            $mediaId = null;
        }
        if ($episodeNo <= 0) {
            $episodeNo = (int) Db::val(
                'SELECT COALESCE(MAX(`episode_no`), 0) + 1 FROM `group_podcasts` WHERE `group_id` = ?',
                [$groupId],
                1
            );
        }

        $now = Db::now();
        $id = Db::insert('group_podcasts', [
            'group_id' => $groupId,
            'media_id' => $mediaId,
            'title' => $title,
            'description' => trim($description),
            'episode_no' => $episodeNo,
            'is_premium' => $isPremium ? 1 : 0,
            'price_units' => GroupService::coinsToUnits($priceCoins, $actorId),
            'created_by' => $actorId,
            'published_at' => $now,
            'created_at' => $now,
        ]);
        return Db::one('SELECT * FROM `group_podcasts` WHERE `id` = ? LIMIT 1', [$id]) ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* Announcements                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listAnnouncements(int $groupId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `group_announcements` WHERE `group_id` = ?', [$groupId], 0);
        $rows = Db::all(
            'SELECT ga.*, u.`username`
             FROM `group_announcements` ga
             LEFT JOIN `users` u ON u.`id` = ga.`created_by`
             WHERE ga.`group_id` = ?
             ORDER BY ga.`id` DESC
             LIMIT ? OFFSET ?',
            [$groupId, $limit, $offset]
        );
        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Pin an announcement to the group.
     *
     * @return array<string,mixed>
     */
    public static function addAnnouncement(int $groupId, int $actorId, string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            throw HttpException::validation(['body' => 'The announcement cannot be empty.']);
        }
        $now = Db::now();
        $id = Db::insert('group_announcements', [
            'group_id' => $groupId,
            'body' => $body,
            'created_by' => $actorId,
            'created_at' => $now,
        ]);
        return Db::one('SELECT * FROM `group_announcements` WHERE `id` = ? LIMIT 1', [$id]) ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * A media row must exist and must not be deleted.
     */
    private static function assertMediaExists(int $mediaId): void
    {
        if ($mediaId <= 0) {
            throw HttpException::validation(['media_id' => 'Choose a media item.']);
        }
        $exists = Db::exists('media', '`id` = ? AND `deleted_at` IS NULL', [$mediaId]);
        if (!$exists) {
            throw HttpException::validation(['media_id' => 'That media item does not exist.']);
        }
    }
}
