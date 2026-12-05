<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Feed\CommentService;
use App\Domain\Feed\ExploreService;
use App\Domain\Feed\PostService;
use App\Domain\Feed\ReactionService;
use App\Domain\Feed\ShareService;
use App\Domain\Social;

/**
 * Feed endpoints: posts, comments, reactions and the explore page.
 *
 * Every write is checked against the author of the content, every read
 * against the visibility of the content. The controllers stay thin - the
 * rules live in the domain services so that the web client, the mobile app
 * and the workers all behave the same.
 */
final class FeedController extends Controller
{
    /**
     * POST /api/v1/posts - publish a post.
     */
    public function create(Request $request): array
    {
        $this->requireFeature(PostService::FLAG_POSTS);

        $data = $this->validate($request, [
            'body' => 'nullable|string|max:' . PostService::MAX_BODY_LENGTH,
            'visibility' => 'nullable|string|in:' . implode(',', PostService::VISIBILITIES),
            'media_ids' => 'nullable|array|max:' . PostService::MAX_MEDIA,
            // The price of the post. Only a verified member may set it.
            'price_units' => 'nullable|integer|min:0',
            // The lifetime access ("permanent") or the one time access
            // ("timed") that expires after duration_hours.
            'access_mode' => 'nullable|string|in:permanent,timed',
            'duration_hours' => 'nullable|integer|min:0|max:8760',
            // The post this one is a share of.
            'shared_post_id' => 'nullable|integer',
        ]);

        $result = PostService::create($this->userId(), [
            'body' => (string) ($data['body'] ?? ''),
            'visibility' => (string) ($data['visibility'] ?? PostService::VISIBILITY_FRIENDS),
            'media_ids' => $data['media_ids'] ?? [],
            'price_units' => (int) ($data['price_units'] ?? 0),
            'access_mode' => (string) ($data['access_mode'] ?? ''),
            'duration_hours' => (int) ($data['duration_hours'] ?? 0),
            'shared_post_id' => (int) ($data['shared_post_id'] ?? 0),
        ]);

        // The similarity warning travels with the post so the client can
        // ask the user to rephrase or to quote the original instead.
        return $result;
    }

    /**
     * POST /api/v1/posts/{id}/share - share a post.
     *
     * The target is a group, a friend, the own profile or a status. The
     * person never has to know the id of a conversation.
     */
    public function share(Request $request, array $params): array
    {
        $this->requireFeature(PostService::FLAG_POSTS);

        $postId = (int) ($params['id'] ?? 0);
        $data = $this->validate($request, [
            'target' => 'required|string|max:20',
            'group_id' => 'nullable|integer',
            'user_id' => 'nullable|integer',
            'caption' => 'nullable|string|max:' . PostService::MAX_BODY_LENGTH,
            'visibility' => 'nullable|string|in:' . implode(',', PostService::VISIBILITIES),
        ]);

        return ShareService::share($postId, $this->userId(), [
            'target' => (string) $data['target'],
            'group_id' => (int) ($data['group_id'] ?? 0),
            'user_id' => (int) ($data['user_id'] ?? 0),
            'caption' => (string) ($data['caption'] ?? ''),
            'visibility' => (string) ($data['visibility'] ?? ''),
        ]);
    }

    /**
     * GET /api/v1/share/targets - the groups and friends a post can go to.
     */
    public function shareTargets(Request $request): array
    {
        return [
            'groups' => ShareService::groupsFor($this->userId()),
            'friends' => Social::friendList($this->userId(), 100, 0),
        ];
    }

    /**
     * GET /api/v1/feed - the home feed (cursor paginated).
     */
    public function feed(Request $request): array
    {
        $limit = max(1, min($request->intQuery('limit', 20), 50));
        $cursor = $request->query('cursor');
        $cursorId = $cursor === null || $cursor === '' ? null : (is_numeric($cursor) ? (int) $cursor : null);

        return PostService::feed($this->userId(), $cursorId, $limit);
    }

    /**
     * GET /api/v1/explore - trending creators, topics, groups, posts.
     */
    public function explore(Request $request): array
    {
        $this->requireFeature(ExploreService::FLAG_EXPLORE);

        $limit = max(1, min($request->intQuery('limit', 10), 50));
        return ExploreService::explore($this->userId(), $limit);
    }

    /**
     * GET /api/v1/users/{id}/posts - the posts of one user.
     */
    public function userPosts(Request $request, array $params): array
    {
        $limit = max(1, min($request->intQuery('limit', 20), 50));
        $cursor = $request->query('cursor');
        $cursorId = $cursor === null || $cursor === '' ? null : (is_numeric($cursor) ? (int) $cursor : null);

        $authorId = (int) ($params['id'] ?? 0);
        if ($authorId <= 0) {
            throw HttpException::notFound('That user does not exist.');
        }
        if ($this->findUser($authorId) === null) {
            throw HttpException::notFound('That user does not exist.');
        }

        $result = PostService::userPosts($authorId, $this->userId(), $cursorId, $limit);
        return ['user_id' => $authorId] + $result;
    }

    /**
     * GET /api/v1/posts/{id} - one post.
     */
    public function show(Request $request, array $params): array
    {
        return PostService::show((int) ($params['id'] ?? 0), $this->userId());
    }

    /**
     * PATCH /api/v1/posts/{id} - edit a post (author only).
     */
    public function update(Request $request, array $params): array
    {
        $this->requireFeature(PostService::FLAG_POSTS);

        $all = $request->all();
        $input = [];
        if (array_key_exists('body', $all)) {
            $input['body'] = (string) $all['body'];
        }
        if (array_key_exists('visibility', $all)) {
            $input['visibility'] = (string) $all['visibility'];
        }
        // The billing may be changed while the post is edited: the price in
        // coins and the lifetime or one time access.
        if (array_key_exists('price_units', $all)) {
            $input['price_units'] = (int) $all['price_units'];
            if ($input['price_units'] < 0) {
                throw HttpException::validation(['price_units' => 'The price cannot be negative.']);
            }
        }
        if (array_key_exists('access_mode', $all)) {
            $input['access_mode'] = (string) $all['access_mode'];
        }
        if (array_key_exists('duration_hours', $all)) {
            $input['duration_hours'] = (int) $all['duration_hours'];
        }
        if ($input === []) {
            throw HttpException::validation(['body' => 'Nothing to change.']);
        }

        return PostService::update((int) ($params['id'] ?? 0), $this->userId(), $input);
    }

    /**
     * DELETE /api/v1/posts/{id} - remove a post (author, moderator or admin).
     */
    public function destroy(Request $request, array $params): array
    {
        return PostService::delete(
            (int) ($params['id'] ?? 0),
            $this->userId(),
            Auth::isAdmin()
        );
    }

    /**
     * POST /api/v1/posts/{id}/reactions - react to a post.
     */
    public function react(Request $request, array $params): array
    {
        $this->requireFeature('feed.reactions');

        $data = $this->validate($request, [
            'reaction' => 'nullable|string|max:16',
        ]);

        return ReactionService::add(
            $this->userId(),
            ReactionService::TARGET_POST,
            (int) ($params['id'] ?? 0),
            (string) ($data['reaction'] ?? ReactionService::DEFAULT_REACTION)
        );
    }

    /**
     * DELETE /api/v1/posts/{id}/reactions - take the reaction back.
     */
    public function unreact(Request $request, array $params): array
    {
        $this->requireFeature('feed.reactions');

        return ReactionService::remove(
            $this->userId(),
            ReactionService::TARGET_POST,
            (int) ($params['id'] ?? 0)
        );
    }

    /**
     * GET /api/v1/posts/{id}/comments - the flat comment list.
     */
    public function comments(Request $request, array $params): array
    {
        $limit = max(1, min($request->intQuery('limit', 25), 100));
        $cursor = $request->query('cursor');
        $cursorId = $cursor === null || $cursor === '' ? null : (is_numeric($cursor) ? (int) $cursor : null);
        $order = (string) ($request->query('order', 'asc'));

        $result = CommentService::listForPost(
            (int) ($params['id'] ?? 0),
            $this->userId(),
            $cursorId,
            $limit,
            $order
        );
        return ['post_id' => (int) ($params['id'] ?? 0)] + $result;
    }

    /**
     * POST /api/v1/posts/{id}/comments - write a comment.
     */
    public function comment(Request $request, array $params): array
    {
        $this->requireFeature(CommentService::FLAG_COMMENTS);

        $data = $this->validate($request, [
            'body' => 'required|string|max:' . CommentService::MAX_BODY_LENGTH,
            'parent_id' => 'nullable|int',
        ]);

        return CommentService::create(
            (int) ($params['id'] ?? 0),
            $this->userId(),
            (string) $data['body'],
            isset($data['parent_id']) && $data['parent_id'] !== '' ? (int) $data['parent_id'] : null
        );
    }

    /**
     * PATCH /api/v1/comments/{id} - edit a comment (author only).
     */
    public function updateComment(Request $request, array $params): array
    {
        $this->requireFeature(CommentService::FLAG_COMMENTS);

        $data = $this->validate($request, [
            'body' => 'required|string|max:' . CommentService::MAX_BODY_LENGTH,
        ]);

        return CommentService::update((int) ($params['id'] ?? 0), $this->userId(), (string) $data['body']);
    }

    /**
     * DELETE /api/v1/comments/{id} - remove a comment (author, moderator, admin).
     */
    public function destroyComment(Request $request, array $params): array
    {
        return CommentService::delete(
            (int) ($params['id'] ?? 0),
            $this->userId(),
            Auth::isAdmin()
        );
    }

    /**
     * POST /api/v1/comments/{id}/reactions - react to a comment.
     */
    public function reactComment(Request $request, array $params): array
    {
        $this->requireFeature('feed.reactions');

        $data = $this->validate($request, [
            'reaction' => 'nullable|string|max:16',
        ]);

        return ReactionService::add(
            $this->userId(),
            ReactionService::TARGET_COMMENT,
            (int) ($params['id'] ?? 0),
            (string) ($data['reaction'] ?? ReactionService::DEFAULT_REACTION)
        );
    }

    /**
     * DELETE /api/v1/comments/{id}/reactions - take the reaction back.
     */
    public function unreactComment(Request $request, array $params): array
    {
        $this->requireFeature('feed.reactions');

        return ReactionService::remove(
            $this->userId(),
            ReactionService::TARGET_COMMENT,
            (int) ($params['id'] ?? 0)
        );
    }
}
