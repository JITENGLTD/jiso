<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Notifications\NotificationService;
use App\Domain\Social;

/**
 * Friend / Contact System.
 *
 * All endpoints require auth=true (enforced in the route file).
 * Feature 'contacts.friends' is checked at the top of every public method.
 */
final class FriendsController extends Controller
{
    /**
     * POST /api/v1/friends/requests
     */
    public function sendRequest(Request $request): array
    {
        $this->requireFeature('contacts.friends');

        $data = $this->validate($request, [
            'user_id' => 'required|int',
            'message' => 'nullable|string|max:500',
        ]);

        $recipientId = (int) $data['user_id'];
        $message     = trim((string) ($data['message'] ?? ''));

        $recipient = $this->findUser($recipientId);
        if ($recipient === null) {
            throw HttpException::notFound('User not found.');
        }

        $row = Social::sendFriendRequest($this->userId(), $recipientId, $message);

        // Notify the recipient
        $senderProfile = Db::one('SELECT `display_name` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$this->userId()]);
        $senderName    = (string) ($senderProfile['display_name'] ?? 'Someone');

        NotificationService::notifyOne(
            $recipientId,
            NotificationService::TYPE_FRIEND_REQUEST,
            $senderName . ' sent you a friend request',
            $message !== '' ? $message : 'Tap to view',
            ['actor_id' => $this->userId()]
        );

        return $row;
    }

    /**
     * GET /api/v1/friends/requests
     */
    public function pendingRequests(Request $request): array
    {
        $this->requireFeature('contacts.friends');

        $page  = $this->pagination($request, 50, 100);
        $items = Social::pendingRequests($this->userId());
        $total = count($items);
        $items = array_slice($items, $page['offset'], $page['limit']);

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * GET /api/v1/friends/requests/sent
     */
    public function sentRequests(Request $request): array
    {
        $this->requireFeature('contacts.friends');

        $page  = $this->pagination($request, 50, 100);
        $items = Social::sentRequests($this->userId());
        $total = count($items);
        $items = array_slice($items, $page['offset'], $page['limit']);

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/friends/requests/{id}/accept
     */
    public function accept(Request $request, array $params): array
    {
        $this->requireFeature('contacts.friends');

        Social::acceptFriendRequest($this->userId(), (int) $params['id']);

        return ['accepted' => true];
    }

    /**
     * POST /api/v1/friends/requests/{id}/decline
     */
    public function decline(Request $request, array $params): array
    {
        $this->requireFeature('contacts.friends');

        Social::declineFriendRequest($this->userId(), (int) $params['id']);

        return ['declined' => true];
    }

    /**
     * DELETE /api/v1/friends/requests/{id}
     */
    public function cancel(Request $request, array $params): array
    {
        $this->requireFeature('contacts.friends');

        Social::cancelFriendRequest($this->userId(), (int) $params['id']);

        return ['cancelled' => true];
    }

    /**
     * GET /api/v1/friends
     */
    public function listFriends(Request $request): array
    {
        $this->requireFeature('contacts.friends');

        $page  = $this->pagination($request, 50, 100);
        $items = Social::friendList($this->userId(), $page['limit'], $page['offset']);

        return $this->collection($items, count($items), $page['limit'], $page['offset']);
    }

    /**
     * DELETE /api/v1/friends/{userId}
     */
    public function unfriend(Request $request, array $params): array
    {
        $this->requireFeature('contacts.friends');

        Social::unfriend($this->userId(), (int) $params['userId']);

        return ['unfriended' => true];
    }

    /**
     * GET /api/v1/users/{id}/profile
     */
    public function publicProfile(Request $request, array $params): array
    {
        $this->requireFeature('contacts.view_profile');

        $userId   = (int) $params['id'];
        $viewerId = $this->userId();

        $user = $this->findUser($userId);
        if ($user === null) {
            throw HttpException::notFound('User not found.');
        }

        if ($this->isBlocked($viewerId, $userId)) {
            throw HttpException::notFound('User not found.');
        }

        $profile          = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]) ?? [];
        $friendshipStatus = Social::friendshipStatus($viewerId, $userId);

        // Mutual friends count
        $mutualCount = (int) Db::val(
            'SELECT COUNT(*) FROM (
                SELECT CASE WHEN c1.`owner_id` = ? THEN c1.`contact_id` ELSE c1.`owner_id` END AS fid
                FROM `contacts` c1
                WHERE (c1.`owner_id` = ? OR c1.`contact_id` = ?) AND c1.`status` = ?
            ) v1
            WHERE v1.fid IN (
                SELECT CASE WHEN c2.`owner_id` = ? THEN c2.`contact_id` ELSE c2.`owner_id` END
                FROM `contacts` c2
                WHERE (c2.`owner_id` = ? OR c2.`contact_id` = ?) AND c2.`status` = ?
            )',
            [$viewerId, $viewerId, $viewerId, 'accepted', $userId, $userId, $userId, 'accepted'],
            0
        );

        // Shared groups (up to 10)
        $sharedGroups = Db::all(
            'SELECT g.`id`, g.`name`, g.`avatar_path` AS `avatar_url`
             FROM `group_members` gm1
             JOIN `group_members` gm2 ON gm1.`group_id` = gm2.`group_id`
             JOIN `groups` g ON g.`id` = gm1.`group_id`
             WHERE gm1.`user_id` = ?
               AND gm2.`user_id` = ?
               AND gm1.`status` = ?
               AND gm2.`status` = ?
             LIMIT 10',
            [$viewerId, $userId, 'active', 'active']
        );

        // Public posts (paginated)
        $postLimit  = max(1, min(10, (int) $request->intQuery('post_limit', 10)));
        $postOffset = max(0, $request->intQuery('post_offset', 0));
        $posts      = Db::all(
            'SELECT `id`, `body`, `visibility`, `created_at`
             FROM `posts`
             WHERE `author_id` = ? AND `deleted_at` IS NULL AND `visibility` IN (?, ?)
             ORDER BY `created_at` DESC
             LIMIT ? OFFSET ?',
            [$userId, 'public', 'friends', $postLimit, $postOffset]
        );

        return [
            'id'                => (int) $user['id'],
            'name'              => (string) ($profile['display_name'] ?? ''),
            'username'          => (string) ($user['username'] ?? ''),
            'about'             => (string) ($profile['about'] ?? ''),
            'avatar_url'        => $profile['avatar_path'] ?? null,
            'badge_colour'      => $user['badge_colour'] ?? null,
            'mutual_friends_count' => $mutualCount,
            'friendship_status' => $friendshipStatus,
            'shared_groups'     => $sharedGroups,
            'posts'             => [
                'items'    => $posts,
                'limit'    => $postLimit,
                'offset'   => $postOffset,
                'has_more' => count($posts) === $postLimit,
            ],
        ];
    }
}
