<?php
declare(strict_types=1);

namespace App\Domain\Feed;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;
use App\Domain\Origin\OriginService;

/**
 * Comments on feed posts.
 *
 * The list endpoint returns a FLAT list - every comment knows its
 * `parent_id` and the client builds the tree. That keeps the pagination
 * simple: a tree that is cut in the middle would have to load every child
 * of a node to page correctly.
 *
 * Only the author may edit or delete a comment; moderators and admins may
 * delete any comment.
 */
final class CommentService
{
    /** Feature flag: commenting at all. */
    public const FLAG_COMMENTS = 'feed.comments';

    /** Longest comment body. */
    public const MAX_BODY_LENGTH = 2000;

    /** How deep a reply chain may go. */
    public const MAX_DEPTH = 6;

    /**
     * The comments of one post.
     *
     * @return array<string,mixed>
     */
    public static function listForPost(int $postId, int $viewerId, ?int $cursor, int $limit, string $order = 'asc'): array
    {
        $limit = max(1, min($limit, 100));
        $post = PostService::find($postId);
        if ($post === null || !PostService::canView($post, $viewerId)) {
            throw HttpException::notFound('That post does not exist.');
        }

        $ascending = strtolower($order) !== 'desc';

        $where = ['c.`post_id` = ?', 'c.`deleted_at` IS NULL'];
        $params = [$postId];
        if ($cursor !== null && $cursor > 0) {
            $where[] = $ascending ? 'c.`id` > ?' : 'c.`id` < ?';
            $params[] = $cursor;
        }

        $sql = 'SELECT c.* FROM `comments` c WHERE ' . implode(' AND ', $where)
            . ' ORDER BY c.`id` ' . ($ascending ? 'ASC' : 'DESC') . ' LIMIT ?';
        $params[] = $limit + 1;

        $rows = Db::all($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $mine = $viewerId > 0
            ? ReactionService::userReactions($viewerId, ReactionService::TARGET_COMMENT, $ids)
            : [];

        $items = [];
        foreach ($rows as $row) {
            $commentId = (int) $row['id'];
            $shaped = self::shape($row, $viewerId);
            $shaped['my_reaction'] = $mine[$commentId] ?? null;
            $items[] = $shaped;
        }

        $lastId = $items === [] ? ($cursor ?? 0) : (int) $rows[count($rows) - 1]['id'];

        return [
            'items' => $items,
            '_meta' => [
                'last_id' => $lastId,
                'count' => count($items),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $lastId : null,
                'order' => $ascending ? 'asc' : 'desc',
            ],
        ];
    }

    /**
     * Write a comment.
     *
     * @return array<string,mixed>
     */
    public static function create(int $postId, int $userId, string $body, ?int $parentId = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw HttpException::validation(['body' => 'Write a comment first.']);
        }
        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw HttpException::validation(['body' => 'A comment may not be longer than ' . self::MAX_BODY_LENGTH . ' characters.']);
        }

        $post = PostService::find($postId);
        if ($post === null || !PostService::canView($post, $userId)) {
            throw HttpException::notFound('That post does not exist.');
        }

        // The parent has to be a comment of the same post.
        if ($parentId !== null && $parentId > 0) {
            $parent = Db::one(
                'SELECT `id`, `post_id`, `parent_id` FROM `comments` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
                [$parentId]
            );
            if ($parent === null || (int) $parent['post_id'] !== $postId) {
                throw HttpException::validation(['parent_id' => 'That comment does not belong to this post.']);
            }
            if (self::depthOf($parentId) >= self::MAX_DEPTH) {
                throw HttpException::validation(['parent_id' => 'This thread is already too deep.']);
            }
        } else {
            $parentId = null;
        }

        $now = Db::now();
        $commentId = Db::transaction(static function () use ($postId, $userId, $body, $parentId, $now): int {
            $commentId = Db::insert('comments', [
                'post_id' => $postId,
                'author_id' => $userId,
                'parent_id' => $parentId,
                'body' => $body,
                'origin_id' => null,
                'like_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ]);

            Db::update(
                'posts',
                ['comment_count' => (int) Db::val('SELECT `comment_count` FROM `posts` WHERE `id` = ?', [$postId], 0) + 1],
                '`id` = ?',
                [$postId]
            );

            return $commentId;
        });

        // A comment on a public post is public content as well: it gets an
        // origin so that "who said this first" stays answerable.
        $visibility = (string) ($post['visibility'] ?? PostService::VISIBILITY_PUBLIC);
        if (Settings::enabled(OriginService::FLAG_TRACKING, $userId)
            && ($visibility !== PostService::VISIBILITY_PRIVATE
                || Settings::enabled(OriginService::FLAG_TRACKING_PRIVATE, $userId))) {
            $origin = OriginService::registerText($userId, $body, null, null, $commentId, $visibility);
            if ($origin !== null) {
                Db::update('comments', ['origin_id' => (int) $origin['id']], '`id` = ?', [$commentId]);
            }
        }

        $comment = self::find($commentId);
        return ['comment' => self::shape($comment ?? [], $userId)];
    }

    /**
     * Edit a comment - only the author may do that.
     *
     * @return array<string,mixed>
     */
    public static function update(int $commentId, int $userId, string $body): array
    {
        $comment = self::find($commentId);
        if ($comment === null) {
            throw HttpException::notFound('That comment does not exist.');
        }
        if ((int) $comment['author_id'] !== $userId) {
            throw HttpException::forbidden('You can only edit your own comments.');
        }

        $body = trim($body);
        if ($body === '') {
            throw HttpException::validation(['body' => 'Write a comment first.']);
        }
        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw HttpException::validation(['body' => 'A comment may not be longer than ' . self::MAX_BODY_LENGTH . ' characters.']);
        }

        // The notice of the edit: the comment remembers that it was
        // corrected, so the app can say so. Saving the same text again is
        // not a correction, so it keeps the old notice.
        $changes = [
            'body'       => $body,
            'updated_at' => Db::now(),
        ];
        if ($body !== (string) ($comment['body'] ?? '')) {
            $changes['edited_at'] = Db::now();
        }
        Db::update('comments', $changes, '`id` = ?', [$commentId]);

        $comment = self::find($commentId);
        return ['comment' => self::shape($comment ?? [], $userId)];
    }

    /**
     * Remove a comment - the author, a moderator or an admin may do that.
     *
     * @return array<string,mixed>
     */
    public static function delete(int $commentId, int $userId, bool $isAdmin = false): array
    {
        $comment = self::find($commentId);
        if ($comment === null) {
            throw HttpException::notFound('That comment does not exist.');
        }
        if ((int) $comment['author_id'] !== $userId && !$isAdmin) {
            throw HttpException::forbidden('You can only delete your own comments.');
        }

        Db::transaction(static function () use ($commentId, $comment): void {
            Db::update('comments', ['deleted_at' => Db::now(), 'updated_at' => Db::now()], '`id` = ?', [$commentId]);
            Db::update(
                'posts',
                ['comment_count' => max(0, (int) Db::val('SELECT `comment_count` FROM `posts` WHERE `id` = ?', [(int) $comment['post_id']], 0) - 1)],
                '`id` = ?',
                [(int) $comment['post_id']]
            );
        });

        return ['deleted' => true, 'comment_id' => $commentId];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $commentId): ?array
    {
        if ($commentId <= 0) {
            return null;
        }
        return Db::one('SELECT * FROM `comments` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$commentId]);
    }

    /**
     * The public shape of a comment.
     *
     * @param array<string,mixed> $comment
     * @return array<string,mixed>
     */
    public static function shape(array $comment, int $viewerId): array
    {
        $commentId = (int) ($comment['id'] ?? 0);
        $authorId = (int) ($comment['author_id'] ?? 0);

        $author = Db::one('SELECT `id`, `username` FROM `users` WHERE `id` = ? LIMIT 1', [$authorId]);
        $name = '';
        try {
            $profile = Db::one('SELECT `display_name` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$authorId]);
            $name = (string) ($profile['display_name'] ?? '');
        } catch (\Throwable) {
            $name = '';
        }

        $reactions = $commentId > 0 ? ReactionService::counts(ReactionService::TARGET_COMMENT, $commentId) : [];

        return [
            'id' => $commentId,
            'post_id' => (int) ($comment['post_id'] ?? 0),
            'parent_id' => $comment['parent_id'] === null ? null : (int) $comment['parent_id'],
            'author' => [
                'id' => $authorId,
                'username' => (string) ($author['username'] ?? ''),
                'name' => $name,
            ],
            'body' => (string) ($comment['body'] ?? ''),
            'excerpt' => Str::excerpt((string) ($comment['body'] ?? ''), 160),
            'like_count' => (int) ($comment['like_count'] ?? 0),
            'reactions' => $reactions,
            'my_reaction' => null,
            'created_at' => (string) ($comment['created_at'] ?? ''),
            'updated_at' => (string) ($comment['updated_at'] ?? ''),
            // The notice of the edit.
            'edited_at' => isset($comment['edited_at']) && $comment['edited_at'] !== null
                ? (string) $comment['edited_at']
                : null,
            'edited' => !empty($comment['edited_at']),
            'can_edit' => $authorId === $viewerId,
            'can_delete' => $authorId === $viewerId,
        ];
    }

    /**
     * How deep a comment sits in the reply tree.
     */
    private static function depthOf(int $commentId): int
    {
        $depth = 0;
        $current = $commentId;
        // Bounded: a corrupt tree must not turn into an endless loop.
        while ($depth < self::MAX_DEPTH + 2) {
            $parentId = Db::val('SELECT `parent_id` FROM `comments` WHERE `id` = ? LIMIT 1', [$current]);
            if ($parentId === null || (int) $parentId <= 0) {
                break;
            }
            $depth++;
            $current = (int) $parentId;
        }
        return $depth;
    }
}
