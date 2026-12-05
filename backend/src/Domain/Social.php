<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * The social graph: follows, contacts, blocks and badges.
 */
final class Social
{
    /* ------------------------------------------------------------------ */
    /* Follows                                                              */
    /* ------------------------------------------------------------------ */

    public static function follow(int $followerId, int $followeeId): bool
    {
        if ($followerId === $followeeId) {
            return false;
        }
        if (Db::exists('user_blocks', '`blocker_id` = ? AND `blocked_id` = ?', [$followeeId, $followerId])) {
            return false;
        }
        $exists = Db::exists('follows', '`follower_id` = ? AND `followee_id` = ?', [$followerId, $followeeId]);
        if ($exists) {
            return false;
        }
        Db::insert('follows', [
            'follower_id' => $followerId,
            'followee_id' => $followeeId,
            'created_at'  => Db::now(),
        ]);
        return true;
    }

    public static function unfollow(int $followerId, int $followeeId): bool
    {
        return Db::delete('follows', '`follower_id` = ? AND `followee_id` = ?', [$followerId, $followeeId]) > 0;
    }

    public static function followerCount(int $userId): int
    {
        return Db::count('follows', '`followee_id` = ?', [$userId]);
    }

    public static function followingCount(int $userId): int
    {
        return Db::count('follows', '`follower_id` = ?', [$userId]);
    }

    public static function isFollowing(int $followerId, int $followeeId): bool
    {
        return Db::exists('follows', '`follower_id` = ? AND `followee_id` = ?', [$followerId, $followeeId]);
    }

    /* ------------------------------------------------------------------ */
    /* Contacts                                                             */
    /* ------------------------------------------------------------------ */

    public static function addContact(int $ownerId, int $contactId): bool
    {
        if ($ownerId === $contactId) {
            return false;
        }
        $exists = Db::exists('contacts', '`owner_id` = ? AND `contact_id` = ?', [$ownerId, $contactId]);
        if ($exists) {
            return false;
        }
        Db::insert('contacts', [
            'owner_id'   => $ownerId,
            'contact_id' => $contactId,
            'status'     => 'accepted',
            'created_at' => Db::now(),
        ]);
        return true;
    }

    public static function removeContact(int $ownerId, int $contactId): bool
    {
        return Db::delete('contacts', '`owner_id` = ? AND `contact_id` = ?', [$ownerId, $contactId]) > 0;
    }

    public static function isContact(int $ownerId, int $contactId): bool
    {
        return Db::exists('contacts', '`owner_id` = ? AND `contact_id` = ? AND `status` = ?', [$ownerId, $contactId, 'accepted']);
    }

    /* ------------------------------------------------------------------ */
    /* Friend requests                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Send a friend request from $senderId to $recipientId.
     *
     * @return array<string,mixed>
     */
    public static function sendFriendRequest(int $senderId, int $recipientId, string $message = ''): array
    {
        if ($senderId === $recipientId) {
            throw HttpException::badRequest('You cannot send a friend request to yourself.');
        }

        if (self::isBlockedEitherWay($senderId, $recipientId)) {
            throw HttpException::forbidden('You cannot send a friend request to this user.');
        }

        $ownerId   = min($senderId, $recipientId);
        $contactId = max($senderId, $recipientId);
        $status    = ($ownerId === $senderId) ? 'pending_a_to_b' : 'pending_b_to_a';

        $existing = Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        );

        if ($existing !== null) {
            $existingStatus = (string) ($existing['status'] ?? '');
            if ($existingStatus === 'accepted') {
                throw HttpException::conflict('Already friends.');
            }
            if (str_starts_with($existingStatus, 'pending')) {
                throw HttpException::conflict('Friend request already sent or already friends.');
            }
            if ($existingStatus === 'blocked') {
                throw HttpException::forbidden('You cannot send a friend request to this user.');
            }
            // declined row — reuse it
            Db::update(
                'contacts',
                [
                    'status'       => $status,
                    'invited_by'   => $senderId,
                    'message'      => mb_substr($message, 0, 500),
                    'responded_at' => null,
                    'updated_at'   => Db::now(),
                ],
                '`owner_id` = ? AND `contact_id` = ?',
                [$ownerId, $contactId]
            );
        } else {
            Db::insert('contacts', [
                'owner_id'   => $ownerId,
                'contact_id' => $contactId,
                'status'     => $status,
                'invited_by' => $senderId,
                'message'    => mb_substr($message, 0, 500),
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);
        }

        return Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        ) ?? [];
    }

    /**
     * Accept a pending friend request.
     */
    public static function acceptFriendRequest(int $actorId, int $otherUserId): bool
    {
        $ownerId   = min($actorId, $otherUserId);
        $contactId = max($actorId, $otherUserId);

        $row = Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        );

        if ($row === null) {
            throw HttpException::notFound('Friend request not found.');
        }

        $existingStatus = (string) ($row['status'] ?? '');
        if (!str_starts_with($existingStatus, 'pending')) {
            throw HttpException::forbidden('No pending friend request to accept.');
        }

        // Only the non-sender may accept
        if ((int) $row['invited_by'] === $actorId) {
            throw HttpException::forbidden('Only the recipient can accept a friend request.');
        }

        Db::update(
            'contacts',
            ['status' => 'accepted', 'responded_at' => Db::now(), 'updated_at' => Db::now()],
            '`owner_id` = ? AND `contact_id` = ?',
            [$ownerId, $contactId]
        );

        return true;
    }

    /**
     * Decline a pending friend request.
     */
    public static function declineFriendRequest(int $actorId, int $otherUserId): bool
    {
        $ownerId   = min($actorId, $otherUserId);
        $contactId = max($actorId, $otherUserId);

        $row = Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        );

        if ($row === null) {
            throw HttpException::notFound('Friend request not found.');
        }

        $existingStatus = (string) ($row['status'] ?? '');
        if (!str_starts_with($existingStatus, 'pending')) {
            throw HttpException::forbidden('No pending friend request to decline.');
        }

        if ((int) $row['invited_by'] === $actorId) {
            throw HttpException::forbidden('Only the recipient can decline a friend request.');
        }

        Db::update(
            'contacts',
            ['status' => 'declined', 'responded_at' => Db::now(), 'updated_at' => Db::now()],
            '`owner_id` = ? AND `contact_id` = ?',
            [$ownerId, $contactId]
        );

        return true;
    }

    /**
     * Cancel a pending friend request (sender only).
     */
    public static function cancelFriendRequest(int $actorId, int $otherUserId): bool
    {
        $ownerId   = min($actorId, $otherUserId);
        $contactId = max($actorId, $otherUserId);

        $row = Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        );

        if ($row === null) {
            throw HttpException::notFound('Friend request not found.');
        }

        $existingStatus = (string) ($row['status'] ?? '');
        if (!str_starts_with($existingStatus, 'pending')) {
            throw HttpException::forbidden('This request has already been accepted or is not pending.');
        }

        if ((int) $row['invited_by'] !== $actorId) {
            throw HttpException::forbidden('Only the sender can cancel a friend request.');
        }

        Db::delete('contacts', '`owner_id` = ? AND `contact_id` = ?', [$ownerId, $contactId]);

        return true;
    }

    /**
     * Remove an accepted friendship (either party may call this).
     */
    public static function unfriend(int $actorId, int $otherUserId): bool
    {
        $ownerId   = min($actorId, $otherUserId);
        $contactId = max($actorId, $otherUserId);

        return Db::delete(
            'contacts',
            '`owner_id` = ? AND `contact_id` = ?',
            [$ownerId, $contactId]
        ) > 0;
    }

    /**
     * Return the friendship status between two users from the viewer's perspective.
     *
     * Possible values: none | pending_sent | pending_received | friends | blocked
     */
    public static function friendshipStatus(int $viewerId, int $otherUserId): string
    {
        if (self::isBlockedEitherWay($viewerId, $otherUserId)) {
            return 'blocked';
        }

        $ownerId   = min($viewerId, $otherUserId);
        $contactId = max($viewerId, $otherUserId);

        $row = Db::one(
            'SELECT * FROM `contacts` WHERE `owner_id` = ? AND `contact_id` = ? LIMIT 1',
            [$ownerId, $contactId]
        );

        if ($row === null) {
            return 'none';
        }

        $status    = (string) ($row['status'] ?? '');
        $invitedBy = (int) ($row['invited_by'] ?? 0);

        if ($status === 'accepted') {
            return 'friends';
        }

        if ($status === 'declined' || $status === '') {
            return 'none';
        }

        if (str_starts_with($status, 'pending')) {
            return $invitedBy === $viewerId ? 'pending_sent' : 'pending_received';
        }

        return 'none';
    }

    /**
     * Return the accepted friends of a user, joined with profile data.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function friendList(int $userId, int $limit = 50, int $offset = 0): array
    {
        return Db::all(
            'SELECT
                CASE WHEN c.`owner_id` = ? THEN c.`contact_id` ELSE c.`owner_id` END AS `id`,
                p.`display_name` AS `name`,
                u.`username`,
                p.`avatar_path` AS `avatar_url`,
                u.`badge_colour`
             FROM `contacts` c
             JOIN `users` u ON u.`id` = CASE WHEN c.`owner_id` = ? THEN c.`contact_id` ELSE c.`owner_id` END
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE (c.`owner_id` = ? OR c.`contact_id` = ?)
               AND c.`status` = ?
               AND u.`deleted_at` IS NULL
             ORDER BY p.`display_name` ASC
             LIMIT ? OFFSET ?',
            [$userId, $userId, $userId, $userId, 'accepted', $limit, $offset]
        );
    }

    /**
     * Pending requests where the other person sent TO $userId.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function pendingRequests(int $userId): array
    {
        return Db::all(
            'SELECT
                c.`id` AS `request_id`,
                c.`invited_by`,
                c.`message`,
                c.`created_at`,
                u.`id`,
                p.`display_name` AS `name`,
                u.`username`,
                p.`avatar_path` AS `avatar_url`
             FROM `contacts` c
             JOIN `users` u ON u.`id` = c.`invited_by`
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE (
                 (c.`status` = ? AND c.`contact_id` = ?)
                 OR
                 (c.`status` = ? AND c.`owner_id` = ?)
             )
             AND u.`deleted_at` IS NULL
             ORDER BY c.`created_at` DESC',
            ['pending_a_to_b', $userId, 'pending_b_to_a', $userId]
        );
    }

    /**
     * Requests sent by $userId that are still pending.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function sentRequests(int $userId): array
    {
        return Db::all(
            'SELECT
                c.`id` AS `request_id`,
                c.`message`,
                c.`created_at`,
                CASE WHEN c.`owner_id` = ? THEN c.`contact_id` ELSE c.`owner_id` END AS `other_user_id`,
                p.`display_name` AS `name`,
                u.`username`,
                p.`avatar_path` AS `avatar_url`
             FROM `contacts` c
             JOIN `users` u ON u.`id` = CASE WHEN c.`owner_id` = ? THEN c.`contact_id` ELSE c.`owner_id` END
             LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
             WHERE c.`invited_by` = ?
               AND c.`status` IN (?, ?)
               AND u.`deleted_at` IS NULL
             ORDER BY c.`created_at` DESC',
            [$userId, $userId, $userId, 'pending_a_to_b', 'pending_b_to_a']
        );
    }

    /* ------------------------------------------------------------------ */
    /* Blocks                                                               */
    /* ------------------------------------------------------------------ */

    public static function block(int $blockerId, int $blockedId, string $reason = ''): bool
    {
        if ($blockerId === $blockedId) {
            return false;
        }
        $exists = Db::exists('user_blocks', '`blocker_id` = ? AND `blocked_id` = ?', [$blockerId, $blockedId]);
        if ($exists) {
            return false;
        }
        Db::insert('user_blocks', [
            'blocker_id' => $blockerId,
            'blocked_id' => $blockedId,
            'reason'     => $reason !== '' ? mb_substr($reason, 0, 255) : null,
            'created_at' => Db::now(),
        ]);
        return true;
    }

    public static function unblock(int $blockerId, int $blockedId): bool
    {
        return Db::delete('user_blocks', '`blocker_id` = ? AND `blocked_id` = ?', [$blockerId, $blockedId]) > 0;
    }

    public static function isBlockedEitherWay(int $a, int $b): bool
    {
        return Db::exists(
            'user_blocks',
            '(`blocker_id` = ? AND `blocked_id` = ?) OR (`blocker_id` = ? AND `blocked_id` = ?)',
            [$a, $b, $b, $a]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Badges                                                               */
    /* ------------------------------------------------------------------ */

    /** @return array<int,string> */
    public static function badges(int $userId): array
    {
        $rows = Db::all('SELECT `badge_key` FROM `user_badges` WHERE `user_id` = ? ORDER BY `id` ASC', [$userId]);
        return array_map(static fn(array $row): string => (string) $row['badge_key'], $rows);
    }

    /* ------------------------------------------------------------------ */
    /* Privacy                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Apply the privacy settings of a user to what another user may see.
     *
     * @return array{can_see_last_seen:bool,can_see_photo:bool,can_see_status:bool,can_add_to_group:bool}
     */
    public static function visibility(int $ownerId, int $viewerId): array
    {
        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$ownerId]);
        $profile = $profile ?? [];

        $isSelf = $ownerId === $viewerId;
        $isContact = $viewerId > 0 && self::isContact($ownerId, $viewerId);

        $lastSeen = (string) ($profile['last_seen_visibility'] ?? 'contacts');
        $photo = (string) ($profile['profile_photo_visibility'] ?? 'everyone');
        $status = (string) ($profile['status_visibility'] ?? 'contacts');
        $groupAdd = (string) ($profile['group_add_permission'] ?? 'contacts');

        return [
            'can_see_last_seen' => $isSelf || $lastSeen === 'everyone' || ($lastSeen === 'contacts' && $isContact),
            'can_see_photo'     => $isSelf || $photo === 'everyone' || ($photo === 'contacts' && $isContact),
            'can_see_status'    => $isSelf || $status === 'everyone' || ($status === 'contacts' && $isContact),
            'can_add_to_group'  => $isSelf || $groupAdd === 'everyone' || ($groupAdd === 'contacts' && $isContact),
        ];
    }
}
