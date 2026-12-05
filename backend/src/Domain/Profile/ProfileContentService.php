<?php
declare(strict_types=1);

namespace App\Domain\Profile;

use App\Core\Db;
use App\Core\Settings;
use App\Domain\Premium\PremiumService;
use App\Domain\Status\StatusService;

/**
 * The public creations of a person, shown on their profile.
 *
 * The profile of somebody carries three tabs: the statuses they posted, the
 * media they published and the groups they belong to. The rules are the
 * rules of the whole application:
 *
 *  - a status is only there while it has not expired, and only the person
 *    and the people they share it with may see it;
 *  - the media is the media of the posts and the statuses that the viewer
 *    is allowed to see - the public ones, and the ones for the contacts
 *    when the viewer is a friend of the person;
 *  - a group is shown when it is a public group, or when the viewer is in
 *    it as well.
 */
final class ProfileContentService
{
    /**
     * The statuses of a person that the viewer may see.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function statuses(int $userId, int $viewerId, int $limit = 30, int $offset = 0): array
    {
        return StatusService::forUser($userId, $viewerId, $limit, $offset);
    }

    /**
     * The media of a person, sorted into images, videos and sound.
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    public static function media(int $userId, int $viewerId): array
    {
        $areFriends = self::areFriends($userId, $viewerId);
        $postVisibility = $areFriends ? ['public', 'friends'] : ['public'];

        // The media of the posts of the person.
        $rows = Db::all(
            'SELECT m.`id`, m.`kind`, m.`mime_type`, m.`width`, m.`height`, m.`duration_ms`,
                    m.`original_name`, p.`id` AS `source_id`, p.`created_at` AS `created_at`
             FROM `media` m
             JOIN `post_media` pm ON pm.`media_id` = m.`id`
             JOIN `posts` p ON p.`id` = pm.`post_id`
             WHERE p.`author_id` = ?
               AND p.`deleted_at` IS NULL
               AND p.`visibility` IN (' . self::placeholders($postVisibility) . ')
               AND m.`deleted_at` IS NULL
             ORDER BY p.`id` DESC, pm.`position` ASC
             LIMIT 120',
            array_merge([$userId], $postVisibility)
        );

        // The media of the statuses of the person.
        $statusRows = Db::all(
            'SELECT m.`id`, m.`kind`, m.`mime_type`, m.`width`, m.`height`, m.`duration_ms`,
                    m.`original_name`, s.`id` AS `source_id`, s.`created_at` AS `created_at`,
                    s.`privacy_mode` AS `privacy_mode`
             FROM `media` m
             JOIN `status_media` sm ON sm.`media_id` = m.`id`
             JOIN `statuses` s ON s.`id` = sm.`status_id`
             WHERE s.`user_id` = ?
               AND s.`deleted_at` IS NULL
               AND s.`expires_at` > ?
               AND m.`deleted_at` IS NULL
             ORDER BY s.`id` DESC, sm.`position` ASC
             LIMIT 120',
            [$userId, Db::now()]
        );

        // The media of a paid post that was not bought is not listed. The
        // bytes are protected by the media endpoint as well, so a locked
        // file never leaves the server.
        $locked = self::lockedRefs(
            $viewerId,
            PremiumService::TYPE_POST,
            array_map(static fn(array $row): int => (int) $row['source_id'], $rows)
        );
        $lockedStatuses = self::lockedRefs(
            $viewerId,
            PremiumService::TYPE_STATUS,
            array_map(static fn(array $row): int => (int) $row['source_id'], $statusRows)
        );

        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => !isset($locked[(int) $row['source_id']])
        ));

        foreach ($statusRows as $row) {
            $mode = (string) ($row['privacy_mode'] ?? StatusService::PRIVACY_CONTACTS);
            if (!StatusService::isVisible($mode, $userId, $viewerId)) {
                continue;
            }
            if (isset($lockedStatuses[(int) $row['source_id']])) {
                continue;
            }
            $row['source'] = 'status';
            $rows[] = $row;
        }

        $images = [];
        $videos = [];
        $audio  = [];
        foreach ($rows as $row) {
            $item = [
                'id'            => (int) $row['id'],
                'kind'          => (string) $row['kind'],
                'mime_type'     => (string) ($row['mime_type'] ?? ''),
                'original_name' => (string) ($row['original_name'] ?? ''),
                'width'         => $row['width'] === null ? null : (int) $row['width'],
                'height'        => $row['height'] === null ? null : (int) $row['height'],
                'duration_ms'   => $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
                'source'        => (string) ($row['source'] ?? 'post'),
                'source_id'     => (int) ($row['source_id'] ?? 0),
                'created_at'    => (string) ($row['created_at'] ?? ''),
            ];
            $kind = self::kindOf($item);
            if ($kind === 'image') {
                $images[] = $item;
            } elseif ($kind === 'video') {
                $videos[] = $item;
            } elseif ($kind === 'audio') {
                $audio[] = $item;
            }
        }

        return [
            'images' => $images,
            'videos' => $videos,
            'audio'  => $audio,
        ];
    }

    /**
     * The groups of a person that the viewer may see.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function groups(int $userId, int $viewerId): array
    {
        $rows = Db::all(
            'SELECT g.`id`, g.`name`, g.`description`, g.`avatar_path` AS `avatar_url`, g.`privacy`,
                    g.`is_premium`, g.`join_price_units`,
                    (SELECT COUNT(*) FROM `group_members` gm2
                      WHERE gm2.`group_id` = g.`id` AND gm2.`status` = ?) AS `member_count`
                   ,(SELECT gm3.`status` FROM `group_members` gm3
                      WHERE gm3.`group_id` = g.`id` AND gm3.`user_id` = ? LIMIT 1) AS `my_status`
             FROM `groups` g
             JOIN `group_members` gm ON gm.`group_id` = g.`id`
              AND gm.`user_id` = ? AND gm.`status` = ?
             ORDER BY g.`name` ASC
             LIMIT 60',
            ['active', $viewerId, $userId, 'active']
        );

        $subunits = max(1, Settings::settingInt('wallet.coin_subunits', null, 100));

        $out = [];
        foreach ($rows as $row) {
            $privacy = (string) ($row['privacy'] ?? 'public');
            if ($privacy !== 'public') {
                // A group that is not public is only shown to the people who
                // are in it.
                $isMember = Db::one(
                    'SELECT 1 AS `ok` FROM `group_members` WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
                    [(int) $row['id'], $viewerId, 'active']
                );
                if ($isMember === null) {
                    continue;
                }
            }
            $priceUnits = (int) ($row['join_price_units'] ?? 0);
            $myStatus = $row['my_status'] ?? null;

            $out[] = [
                'id'           => (int) $row['id'],
                'name'         => (string) $row['name'],
                'description'  => $row['description'] ?? null,
                'avatar_url'   => $row['avatar_url'] ?? null,
                'privacy'      => $privacy,
                'member_count' => (int) $row['member_count'],
                // What the reader can do with this group: join it, pay for
                // it, or nothing at all when it is private.
                'is_premium'       => (bool) ($row['is_premium'] ?? false) || $priceUnits > 0,
                'join_price_units' => $priceUnits,
                'join_price_coins' => intdiv($priceUnits + intdiv($subunits, 2), $subunits),
                'my_status'        => $myStatus === null ? null : (string) $myStatus,
                'is_member'        => (string) $myStatus === 'active',
                'can_join'         => $privacy === 'public' && (string) $myStatus !== 'active',
            ];
        }

        return $out;
    }

    /**
     * Whether the two people are friends.
     */
    public static function areFriends(int $userId, int $viewerId): bool
    {
        if ($userId === $viewerId) {
            return true;
        }
        $row = Db::one(
            'SELECT 1 AS `ok` FROM `contacts`
              WHERE ((`owner_id` = ? AND `contact_id` = ?) OR (`owner_id` = ? AND `contact_id` = ?))
                AND `status` = ? LIMIT 1',
            [$userId, $viewerId, $viewerId, $userId, 'accepted']
        );
        return $row !== null;
    }

    /**
     * The pieces of content the viewer may not open.
     *
     * @param int[] $refIds
     * @return array<int,bool> the identifiers of the locked content
     */
    private static function lockedRefs(int $viewerId, string $itemType, array $refIds): array
    {
        $prices = PremiumService::priceInfoMany($viewerId, $itemType, $refIds);
        $locked = [];
        foreach ($prices as $refId => $info) {
            if (($info['locked'] ?? false) === true) {
                $locked[(int) $refId] = true;
            }
        }
        return $locked;
    }

    /**
     * The kind of a media file: image, video or audio.
     */
    private static function kindOf(array $item): string
    {
        $mime = strtolower((string) ($item['mime_type'] ?? ''));
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }
        $kind = strtolower((string) ($item['kind'] ?? ''));
        if (in_array($kind, ['image', 'video', 'audio', 'voice'], true)) {
            return $kind === 'voice' ? 'audio' : $kind;
        }
        return 'file';
    }

    /** @param array<int,string> $values */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
