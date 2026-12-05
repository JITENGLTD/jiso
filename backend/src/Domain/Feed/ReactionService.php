<?php
declare(strict_types=1);

namespace App\Domain\Feed;

use App\Core\Db;
use App\Core\HttpException;

/**
 * Reactions on posts and comments.
 *
 * Both content types share the `reactions` table, the only difference is
 * the `target_type` column. A user has at most ONE reaction per target -
 * changing the reaction replaces the old one - and the counters on the
 * target row are kept in sync so the feed can be rendered without extra
 * queries.
 */
final class ReactionService
{
    /** Reaction target: a feed post. */
    public const TARGET_POST = 'post';

    /** Reaction target: a comment. */
    public const TARGET_COMMENT = 'comment';

    /** The reactions a user may pick. */
    public const ALLOWED = ['like', 'love', 'haha', 'wow', 'sad', 'angry'];

    /** The reaction that is used when the client does not name one. */
    public const DEFAULT_REACTION = 'like';

    /**
     * Add (or change) the reaction of one user on one target.
     *
     * @return array<string,mixed>
     */
    public static function add(int $userId, string $targetType, int $targetId, string $reaction): array
    {
        $targetType = self::assertTargetType($targetType);
        $targetId = self::assertTargetExists($targetType, $targetId);

        $reaction = strtolower(trim($reaction));
        if ($reaction === '') {
            $reaction = self::DEFAULT_REACTION;
        }
        if (!in_array($reaction, self::ALLOWED, true)) {
            throw HttpException::validation([
                'reaction' => 'Choose one of: ' . implode(', ', self::ALLOWED) . '.',
            ]);
        }

        Db::transaction(static function () use ($userId, $targetType, $targetId, $reaction): void {
            // One reaction per user and target: the new one replaces the old.
            Db::delete(
                'reactions',
                '`target_type` = ? AND `target_id` = ? AND `user_id` = ?',
                [$targetType, $targetId, $userId]
            );
            Db::insert('reactions', [
                'target_type' => $targetType,
                'target_id' => $targetId,
                'user_id' => $userId,
                'reaction' => $reaction,
                'created_at' => Db::now(),
            ]);
            self::syncCount($targetType, $targetId);
        });

        return [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reaction' => $reaction,
            'counts' => self::counts($targetType, $targetId),
            'like_count' => self::syncCount($targetType, $targetId),
        ];
    }

    /**
     * Remove the reaction of one user on one target.
     *
     * @return array<string,mixed>
     */
    public static function remove(int $userId, string $targetType, int $targetId): array
    {
        $targetType = self::assertTargetType($targetType);
        $targetId = self::assertTargetExists($targetType, $targetId);

        Db::transaction(static function () use ($userId, $targetType, $targetId): void {
            Db::delete(
                'reactions',
                '`target_type` = ? AND `target_id` = ? AND `user_id` = ?',
                [$targetType, $targetId, $userId]
            );
            self::syncCount($targetType, $targetId);
        });

        return [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reaction' => null,
            'counts' => self::counts($targetType, $targetId),
            'like_count' => self::syncCount($targetType, $targetId),
        ];
    }

    /**
     * How many reactions of each kind a target has.
     *
     * @return array<string,int>
     */
    public static function counts(string $targetType, int $targetId): array
    {
        $rows = Db::all(
            'SELECT `reaction`, COUNT(*) AS `total` FROM `reactions`
             WHERE `target_type` = ? AND `target_id` = ? GROUP BY `reaction`',
            [$targetType, $targetId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['reaction']] = (int) $row['total'];
        }
        return $out;
    }

    /**
     * The reactions of one user on a list of targets (one query for a whole
     * page of posts).
     *
     * @param int[] $targetIds
     * @return array<int,string> target id => reaction
     */
    public static function userReactions(int $userId, string $targetType, array $targetIds): array
    {
        if ($targetIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($targetIds), '?'));
        $rows = Db::all(
            'SELECT `target_id`, `reaction` FROM `reactions`
             WHERE `user_id` = ? AND `target_type` = ? AND `target_id` IN (' . $placeholders . ')',
            array_merge([$userId, $targetType], array_map('intval', $targetIds))
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['target_id']] = (string) $row['reaction'];
        }
        return $out;
    }

    /**
     * Recount the reactions of a target and store the number on the target
     * row (posts.like_count / comments.like_count).
     */
    public static function syncCount(string $targetType, int $targetId): int
    {
        $count = Db::count(
            'reactions',
            '`target_type` = ? AND `target_id` = ?',
            [$targetType, $targetId]
        );

        if ($targetType === self::TARGET_POST) {
            Db::update('posts', ['like_count' => $count], '`id` = ?', [$targetId]);
        } elseif ($targetType === self::TARGET_COMMENT) {
            Db::update('comments', ['like_count' => $count], '`id` = ?', [$targetId]);
        }

        return $count;
    }

    /**
     * Validate the target type.
     */
    private static function assertTargetType(string $targetType): string
    {
        $targetType = strtolower(trim($targetType));
        if (!in_array($targetType, [self::TARGET_POST, self::TARGET_COMMENT], true)) {
            throw HttpException::validation(['target_type' => 'Unknown reaction target.']);
        }
        return $targetType;
    }

    /**
     * Make sure the target exists (and is not deleted).
     */
    private static function assertTargetExists(string $targetType, int $targetId): int
    {
        if ($targetId <= 0) {
            throw HttpException::notFound('That content does not exist.');
        }
        if ($targetType === self::TARGET_POST) {
            $post = Db::one('SELECT `id` FROM `posts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$targetId]);
            if ($post === null) {
                throw HttpException::notFound('That post does not exist.');
            }
            return $targetId;
        }

        $comment = Db::one('SELECT `id` FROM `comments` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$targetId]);
        if ($comment === null) {
            throw HttpException::notFound('That comment does not exist.');
        }
        return $targetId;
    }
}
