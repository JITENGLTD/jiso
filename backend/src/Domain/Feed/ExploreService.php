<?php
declare(strict_types=1);

namespace App\Domain\Feed;

use App\Core\Db;

/**
 * The Explore page.
 *
 * Explore shows four things: the creators that are trending right now, the
 * topics people talk about, the public groups and the posts that get the
 * most attention. Every query is bounded - the page has to render fast on a
 * shared host.
 */
final class ExploreService
{
    /** Feature flag: the explore page at all. */
    public const FLAG_EXPLORE = 'feed.explore';

    /** How many posts are scanned for the topics. */
    private const TOPIC_SCAN_LIMIT = 300;

    /** How many creators are scored before the best ones are picked. */
    private const CREATOR_SCAN_LIMIT = 200;

    /** The topics shown when the platform has no hashtags yet. */
    private const FALLBACK_CATEGORIES = [
        'general' => 'General',
        'news' => 'News',
        'sports' => 'Sports',
        'music' => 'Music',
        'technology' => 'Technology',
    ];

    /**
     * Everything the explore page shows.
     *
     * @return array<string,mixed>
     */
    public static function explore(int $viewerId, int $limit = 10): array
    {
        $limit = max(1, min($limit, 50));

        return [
            'trending_creators' => self::trendingCreators($viewerId, $limit),
            'categories' => self::categories($limit),
            'groups' => self::publicGroups($limit),
            'popular_posts' => self::popularPosts($viewerId, $limit),
        ];
    }

    /**
     * The creators with the most reach - followers first, then engagement.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function trendingCreators(int $viewerId, int $limit): array
    {
        $candidates = Db::all(
            'SELECT u.`id`, u.`username`,
                    (SELECT COUNT(*) FROM `follows` f WHERE f.`followee_id` = u.`id`) AS `followers`
             FROM `users` u
             WHERE u.`deleted_at` IS NULL AND u.`status` = ? AND u.`id` <> ?
             ORDER BY `followers` DESC, u.`id` ASC LIMIT ?',
            ['active', $viewerId, self::CREATOR_SCAN_LIMIT]
        );
        if ($candidates === []) {
            return [];
        }

        $ids = array_map(static fn(array $row): int => (int) $row['id'], $candidates);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $posts = Db::all(
            'SELECT `author_id`, COUNT(*) AS `total`, COALESCE(SUM(`like_count`), 0) AS `likes`
             FROM `posts` WHERE `deleted_at` IS NULL AND `author_id` IN (' . $placeholders . ')
             GROUP BY `author_id`',
            $ids
        );
        $postStats = [];
        foreach ($posts as $row) {
            $postStats[(int) $row['author_id']] = [
                'posts' => (int) $row['total'],
                'likes' => (int) $row['likes'],
            ];
        }

        $follows = Db::all(
            'SELECT `followee_id`, COUNT(*) AS `total` FROM `follows`
             WHERE `followee_id` IN (' . $placeholders . ') GROUP BY `followee_id`',
            $ids
        );
        $followerCounts = [];
        foreach ($follows as $row) {
            $followerCounts[(int) $row['followee_id']] = (int) $row['total'];
        }

        $out = [];
        foreach ($candidates as $row) {
            $userId = (int) $row['id'];
            $stats = $postStats[$userId] ?? ['posts' => 0, 'likes' => 0];
            $followers = $followerCounts[$userId] ?? (int) $row['followers'];
            $summary = \App\Domain\Origin\OriginService::userSummary($userId);

            $out[] = [
                'id' => $userId,
                'username' => $summary['username'],
                'name' => $summary['name'],
                'followers' => $followers,
                'posts' => $stats['posts'],
                'likes' => $stats['likes'],
                'score' => ($followers * 2) + $stats['posts'] + $stats['likes'],
            ];
        }

        usort($out, static fn(array $a, array $b): int => [$b['score'], $b['followers']] <=> [$a['score'], $a['followers']]);
        return array_slice($out, 0, $limit);
    }

    /**
     * The topics that are talked about right now.
     *
     * The topics are the hashtags of the latest public posts - the data is
     * real, so the page stays useful on a fresh installation.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function categories(int $limit): array
    {
        $rows = Db::all(
            'SELECT `body` FROM `posts`
             WHERE `deleted_at` IS NULL AND `visibility` = ? AND `body` IS NOT NULL
             ORDER BY `id` DESC LIMIT ?',
            [PostService::VISIBILITY_PUBLIC, self::TOPIC_SCAN_LIMIT]
        );

        $counts = [];
        foreach ($rows as $row) {
            $body = (string) $row['body'];
            if (preg_match_all('/#([\p{L}\p{N}_]{2,30})/u', $body, $matches) === 0) {
                continue;
            }
            foreach ($matches[1] as $tag) {
                $key = mb_strtolower($tag);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            $out = [];
            foreach (self::FALLBACK_CATEGORIES as $key => $label) {
                $out[] = ['key' => $key, 'label' => $label, 'post_count' => 0];
            }
            return array_slice($out, 0, $limit);
        }

        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, $limit, true) as $key => $count) {
            $out[] = ['key' => (string) $key, 'label' => ucfirst((string) $key), 'post_count' => (int) $count];
        }
        return $out;
    }

    /**
     * The public groups with the most members.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function publicGroups(int $limit): array
    {
        $rows = Db::all(
            'SELECT g.`id`, g.`name`, g.`description`, g.`avatar_path`, g.`privacy`, g.`is_premium`, g.`owner_id`,
                    (SELECT COUNT(*) FROM `group_members` gm WHERE gm.`group_id` = g.`id` AND gm.`status` = ?) AS `members`
             FROM `groups` g
             WHERE g.`privacy` = ?
             ORDER BY `members` DESC, g.`id` DESC LIMIT ?',
            ['active', 'public', $limit]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'avatar_url' => $row['avatar_path'] ?? null,
                'members' => (int) $row['members'],
                'is_premium' => (bool) $row['is_premium'],
                'owner_id' => (int) $row['owner_id'],
            ];
        }
        return $out;
    }

    /**
     * The public posts with the most attention.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function popularPosts(int $viewerId, int $limit): array
    {
        $rows = Db::all(
            'SELECT p.* FROM `posts` p
             WHERE p.`deleted_at` IS NULL AND p.`visibility` = ?
             ORDER BY (p.`like_count` + p.`comment_count` * 2 + p.`share_count` * 3) DESC, p.`id` DESC
             LIMIT ?',
            [PostService::VISIBILITY_PUBLIC, $limit]
        );

        return PostService::shapeMany($rows, $viewerId);
    }
}
