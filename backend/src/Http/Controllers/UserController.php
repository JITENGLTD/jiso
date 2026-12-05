<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Notifications\NotificationService;
use App\Domain\Social;

/**
 * Users, contacts, blocking, privacy and the social graph.
 */
final class UserController extends Controller
{
    /**
     * GET /api/v1/users/me
     */
    public function me(Request $request): array
    {
        $userId = $this->userId();
        $user = $this->findUser($userId);
        if ($user === null) {
            throw HttpException::notFound('Account not found.');
        }
        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $wallet = Db::one('SELECT `balance_units`, `is_frozen` FROM `wallets` WHERE `user_id` = ? LIMIT 1', [$userId]);

        return [
            'user' => Auth::hydrate($user),
            'profile' => $profile,
            'wallet' => [
                'balance_units' => (int) ($wallet['balance_units'] ?? 0),
                'frozen' => (bool) ($wallet['is_frozen'] ?? false),
            ],
            'stats' => [
                'followers' => Social::followerCount($userId),
                'following' => Social::followingCount($userId),
                'contacts' => Db::count('contacts', '`owner_id` = ? AND `status` = ?', [$userId, 'accepted']),
            ],
            'badges' => Social::badges($userId),
            'features' => Settings::permittedFeatures($userId),
        ];
    }

    /**
     * PATCH /api/v1/users/me
     */
    public function updateMe(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'name'  => 'nullable|string|max:80',
            'about' => 'nullable|string|max:255',
            'locale' => 'nullable|string|max:12',
        ]);

        $profileUpdate = ['updated_at' => Db::now()];
        if (array_key_exists('name', $data)) {
            $profileUpdate['display_name'] = (string) $data['name'];
        }
        if (array_key_exists('about', $data)) {
            $profileUpdate['about'] = (string) $data['about'];
        }
        if (array_key_exists('locale', $data)) {
            $profileUpdate['locale'] = (string) $data['locale'];
        }
        Db::update('profiles', $profileUpdate, '`user_id` = ?', [$userId]);

        $userUpdate = ['updated_at' => Db::now()];
        if (array_key_exists('name', $data)) {
            $username = \App\Core\Str::slug((string) $data['name'], 30);
            if ($username !== '' && !Db::exists('users', '`username` = ? AND `id` <> ?', [$username, $userId])) {
                $userUpdate['username'] = $username;
            }
        }
        Db::update('users', $userUpdate, '`id` = ?', [$userId]);

        return $this->me($request);
    }

    /**
     * PUT /api/v1/users/me/privacy
     */
    public function updatePrivacy(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'last_seen_visibility'     => 'nullable|in:everyone,contacts,nobody',
            'profile_photo_visibility' => 'nullable|in:everyone,contacts,nobody',
            'status_visibility'        => 'nullable|in:everyone,contacts,nobody',
            'group_add_permission'     => 'nullable|in:everyone,contacts,nobody',
            'data_saver'               => 'nullable|bool',
            'push_enabled'             => 'nullable|bool',
        ]);

        $update = ['updated_at' => Db::now()];
        foreach (['last_seen_visibility', 'profile_photo_visibility', 'status_visibility', 'group_add_permission'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $update[$key] = (string) $data[$key];
            }
        }
        foreach (['data_saver', 'push_enabled'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $update[$key] = $data[$key] ? 1 : 0;
            }
        }
        Db::update('profiles', $update, '`user_id` = ?', [$userId]);

        return ['privacy' => Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId])];
    }

    /**
     * POST /api/v1/users/me/presence - heartbeat, keeps "last seen" fresh.
     */
    public function presence(Request $request): array
    {
        $userId = $this->userId();
        Db::update('users', ['last_seen_at' => Db::now()], '`id` = ?', [$userId]);
        return ['last_seen_at' => Db::now()];
    }

    /**
     * GET /api/v1/users/{id} - public profile.
     */
    public function show(Request $request, array $params): array
    {
        $viewerId = $this->userId();
        $userId = (int) ($params['id'] ?? 0);
        $user = $this->findUser($userId);
        if ($user === null) {
            throw HttpException::notFound('That account does not exist.');
        }
        if (Social::isBlockedEitherWay($viewerId, $userId)) {
            throw HttpException::notFound('That account does not exist.');
        }

        $visibility = Social::visibility($userId, $viewerId);
        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]) ?? [];

        return [
            'id' => $userId,
            'username' => (string) ($user['username'] ?? ''),
            'name' => (string) ($profile['display_name'] ?? ''),
            'about' => (string) ($profile['about'] ?? ''),
            'avatar_url' => $visibility['can_see_photo'] ? ($profile['avatar_path'] ?? null) : null,
            'last_seen_at' => $visibility['can_see_last_seen'] ? ($user['last_seen_at'] ?? null) : null,
            'online' => $visibility['can_see_last_seen']
                && ($user['last_seen_at'] ?? null) !== null
                && (time() - strtotime((string) $user['last_seen_at'])) < 120,
            'is_contact' => Social::isContact($viewerId, $userId),
            'is_following' => Social::isFollowing($viewerId, $userId),
            'followers' => Social::followerCount($userId),
            'following' => Social::followingCount($userId),
            'badges' => Social::badges($userId),
            'can_add_to_group' => $visibility['can_add_to_group'],
        ];
    }

    /**
     * GET /api/v1/users - search for people.
     */
    public function search(Request $request): array
    {
        $viewerId = $this->userId();
        $query = trim((string) $request->query('q', ''));
        $page = $this->pagination($request, 25, 50);

        $where = ['u.`deleted_at` IS NULL'];
        $params = [];

        if ($query !== '') {
            $where[] = '(u.`username` LIKE ? OR u.`email` LIKE ? OR p.`display_name` LIKE ?)';
            $like = '%' . $query . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // The caller never appears in their own search results.
        $where[] = 'u.`id` <> ?';
        $params[] = $viewerId;

        // Blocked users are invisible in both directions.
        $where[] = 'u.`id` NOT IN (SELECT `blocked_id` FROM `user_blocks` WHERE `blocker_id` = ?)';
        $params[] = $viewerId;

        $whereSql = implode(' AND ', $where);
        $total = (int) Db::val(
            "SELECT COUNT(*) FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id` WHERE {$whereSql}",
            $params,
            0
        );

        $rows = Db::all(
            "SELECT u.`id`, u.`username`, u.`last_seen_at`, p.`display_name`, p.`avatar_path`
             FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE {$whereSql}
             ORDER BY p.`display_name` ASC, u.`id` ASC
             LIMIT ? OFFSET ?",
            array_merge($params, [$page['limit'], $page['offset']])
        );

        $items = [];
        foreach ($rows as $row) {
            $visibility = Social::visibility((int) $row['id'], $viewerId);
            $items[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'name' => (string) ($row['display_name'] ?? ''),
                'avatar_url' => $visibility['can_see_photo'] ? ($row['avatar_path'] ?? null) : null,
                'is_contact' => Social::isContact($viewerId, (int) $row['id']),
                'is_following' => Social::isFollowing($viewerId, (int) $row['id']),
            ];
        }

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * GET /api/v1/contacts
     */
    public function contacts(Request $request): array
    {
        $userId = $this->userId();
        $page = $this->pagination($request, 50, 200);

        $total = Db::count('contacts', '`owner_id` = ? AND `status` = ?', [$userId, 'accepted']);
        $rows = Db::all(
            'SELECT u.`id`, u.`username`, u.`last_seen_at`, p.`display_name`, p.`avatar_path`
             FROM `contacts` c
             JOIN `users` u ON u.`id` = c.`contact_id`
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE c.`owner_id` = ? AND c.`status` = ?
             ORDER BY p.`display_name` ASC
             LIMIT ? OFFSET ?',
            [$userId, 'accepted', $page['limit'], $page['offset']]
        );

        $items = [];
        foreach ($rows as $row) {
            $visibility = Social::visibility((int) $row['id'], $userId);
            $items[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'name' => (string) ($row['display_name'] ?? ''),
                'avatar_url' => $visibility['can_see_photo'] ? ($row['avatar_path'] ?? null) : null,
                'last_seen_at' => $visibility['can_see_last_seen'] ? ($row['last_seen_at'] ?? null) : null,
            ];
        }

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/users/{id}/contact - add a contact as a friend request.
     */
    public function addContact(Request $request, array $params): array
    {
        $this->requireFeature('contacts.friends');

        $userId = $this->userId();
        $contactId = (int) ($params['id'] ?? 0);
        if ($contactId === $userId) {
            throw HttpException::badRequest('You cannot add yourself.');
        }
        if ($this->findUser($contactId) === null) {
            throw HttpException::notFound('That account does not exist.');
        }
        if (Social::isBlockedEitherWay($userId, $contactId)) {
            throw HttpException::forbidden('You cannot add this person.');
        }

        $row = Social::sendFriendRequest($userId, $contactId);

        // Notify the recipient
        $senderProfile = Db::one('SELECT `display_name` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $senderName    = (string) ($senderProfile['display_name'] ?? 'Someone');

        NotificationService::notifyOne(
            $contactId,
            NotificationService::TYPE_FRIEND_REQUEST,
            $senderName . ' sent you a friend request',
            'Tap to view',
            ['actor_id' => $userId]
        );

        return ['added' => true, 'contact_id' => $contactId, 'request' => $row];
    }

    /**
     * DELETE /api/v1/users/{id}/contact
     */
    public function removeContact(Request $request, array $params): array
    {
        Social::removeContact($this->userId(), (int) ($params['id'] ?? 0));
        return ['removed' => true];
    }

    /**
     * POST /api/v1/users/{id}/follow / DELETE - the social graph.
     */
    public function follow(Request $request, array $params): array
    {
        $userId = $this->userId();
        $followeeId = (int) ($params['id'] ?? 0);
        if ($this->findUser($followeeId) === null) {
            throw HttpException::notFound('That account does not exist.');
        }
        Social::follow($userId, $followeeId);
        return ['following' => true, 'followers' => Social::followerCount($followeeId)];
    }

    public function unfollow(Request $request, array $params): array
    {
        $userId = $this->userId();
        $followeeId = (int) ($params['id'] ?? 0);
        Social::unfollow($userId, $followeeId);
        return ['following' => false, 'followers' => Social::followerCount($followeeId)];
    }

    /**
     * GET /api/v1/users/{id}/followers and /following
     */
    public function followers(Request $request, array $params): array
    {
        return $this->followList($request, $params, 'follower_id');
    }

    public function following(Request $request, array $params): array
    {
        return $this->followList($request, $params, 'followee_id');
    }

    private function followList(Request $request, array $params, string $column): array
    {
        $userId = (int) ($params['id'] ?? 0);
        $page = $this->pagination($request, 25, 100);

        $total = Db::count('follows', '`' . $column . '` = ?', [$userId]);
        $other = $column === 'follower_id' ? 'followee_id' : 'follower_id';
        $rows = Db::all(
            "SELECT u.`id`, u.`username`, p.`display_name`, p.`avatar_path`
             FROM `follows` f
             JOIN `users` u ON u.`id` = f.`{$other}`
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE f.`{$column}` = ?
             ORDER BY f.`id` DESC
             LIMIT ? OFFSET ?",
            [$userId, $page['limit'], $page['offset']]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'name' => (string) ($row['display_name'] ?? ''),
                'avatar_url' => $row['avatar_path'] ?? null,
            ];
        }

        return $this->collection($items, $total, $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/users/{id}/block
     */
    public function block(Request $request, array $params): array
    {
        $userId = $this->userId();
        $blockedId = (int) ($params['id'] ?? 0);
        if ($blockedId === $userId) {
            throw HttpException::badRequest('You cannot block yourself.');
        }
        if ($this->findUser($blockedId) === null) {
            throw HttpException::notFound('That account does not exist.');
        }
        Social::block($userId, $blockedId, (string) $request->input('reason', ''));
        return ['blocked' => true];
    }

    /**
     * DELETE /api/v1/users/{id}/block
     */
    public function unblock(Request $request, array $params): array
    {
        Social::unblock($this->userId(), (int) ($params['id'] ?? 0));
        return ['blocked' => false];
    }

    /**
     * GET /api/v1/users/blocked
     */
    public function blockedUsers(Request $request): array
    {
        $userId = $this->userId();
        $rows = Db::all(
            'SELECT u.`id`, u.`username`, p.`display_name`, p.`avatar_path`
             FROM `user_blocks` b
             JOIN `users` u ON u.`id` = b.`blocked_id`
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE b.`blocker_id` = ?',
            [$userId]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'name' => (string) ($row['display_name'] ?? ''),
                'avatar_url' => $row['avatar_path'] ?? null,
            ];
        }

        return ['items' => $items, '_meta' => ['count' => count($items)]];
    }

    /**
     * POST /api/v1/users/me/data-export - request an export of the caller's data.
     */
    public function requestExport(Request $request): array
    {
        $userId = $this->userId();
        $id = Db::insert('data_requests', [
            'user_id'      => $userId,
            'request_type' => 'export',
            'status'       => 'pending',
            'requested_at' => Db::now(),
        ]);
        return ['request_id' => $id, 'status' => 'pending'];
    }

    /**
     * POST /api/v1/users/me/delete - soft delete the caller's own account.
     */
    public function deleteAccount(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'password' => 'required|string|max:200',
            'confirm'  => 'required|string|max:200',
        ]);
        if ((string) $data['password'] !== (string) $data['confirm']) {
            throw HttpException::validation(['confirm' => 'The confirmation does not match.']);
        }

        $user = $this->findUser($userId);
        if ($user === null || !\App\Core\Password::verify((string) $data['password'], (string) $user['password_hash'])) {
            throw HttpException::validation(['password' => 'That password is not correct.']);
        }

        // Anonymise rather than destroy: rows stay for referential integrity but
        // the personal data is removed.
        $stamp = gmdate('Y-m-d H:i:s');
        Db::update('users', [
            'email'         => null,
            'phone'         => null,
            'username'      => 'deleted_' . $userId,
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'status'        => 'deleted',
            'deleted_at'    => $stamp,
            'updated_at'    => $stamp,
        ], '`id` = ?', [$userId]);

        Db::update('profiles', [
            'display_name' => 'Deleted account',
            'about'        => '',
            'avatar_path'  => null,
            'updated_at'   => $stamp,
        ], '`user_id` = ?', [$userId]);

        Db::delete('sessions', '`user_id` = ?', [$userId]);
        Db::insert('data_requests', [
            'user_id'      => $userId,
            'request_type' => 'deletion',
            'status'       => 'completed',
            'requested_at' => $stamp,
            'completed_at' => $stamp,
        ]);

        return ['deleted' => true];
    }
}
