<?php
declare(strict_types=1);

namespace App\Domain\Feed;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Str;
use App\Domain\Chat\ConversationService;
use App\Domain\Chat\MessageService;
use App\Domain\Groups\GroupService;
use App\Domain\Status\StatusService;

/**
 * Sharing a post.
 *
 * A post can go into a group, into the chat with a friend, onto the own
 * profile or become a status. The person who shares never has to know the
 * id of a conversation: the group and the friend are picked from the lists
 * the server already keeps.
 *
 * Every share keeps a link back to the post it came from.
 */
final class ShareService
{
    /** Into a group chat. */
    public const TARGET_GROUP = 'group';
    /** Into the chat with a friend. */
    public const TARGET_USER = 'user';
    /** Onto the own profile. */
    public const TARGET_SELF = 'self';
    /** As a status of the caller. */
    public const TARGET_STATUS = 'status';

    public const TARGETS = [
        self::TARGET_GROUP,
        self::TARGET_USER,
        self::TARGET_SELF,
        self::TARGET_STATUS,
    ];

    /**
     * Share a post.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function share(int $postId, int $userId, array $input): array
    {
        $post = PostService::find($postId);
        if ($post === null || $post['deleted_at'] !== null) {
            throw HttpException::notFound('That post does not exist.');
        }
        if (!PostService::canView($post, $userId)) {
            throw HttpException::notFound('That post does not exist.');
        }

        $target = strtolower(trim((string) ($input['target'] ?? '')));
        if (!in_array($target, self::TARGETS, true)) {
            throw HttpException::validation(['target' => 'Choose where the post should go.']);
        }

        $caption = trim((string) ($input['caption'] ?? ''));
        if (mb_strlen($caption) > PostService::MAX_BODY_LENGTH) {
            throw HttpException::validation(['caption' => 'The caption is too long.']);
        }

        switch ($target) {
            case self::TARGET_GROUP:
                return self::toGroup($post, $postId, $userId, (int) ($input['group_id'] ?? 0), $caption);
            case self::TARGET_USER:
                return self::toUser($post, $postId, $userId, (int) ($input['user_id'] ?? 0), $caption);
            case self::TARGET_SELF:
                return self::toProfile($post, $postId, $userId, $caption, (string) ($input['visibility'] ?? ''));
            default:
                return self::toStatus($post, $postId, $userId, $caption);
        }
    }

    /**
     * The groups the caller may share into.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function groupsFor(int $userId): array
    {
        $rows = Db::all(
            'SELECT g.`id`, g.`name`, g.`description`, g.`avatar_path`, c.`id` AS `conversation_id`,
                    (SELECT COUNT(*) FROM `group_members` gm WHERE gm.`group_id` = g.`id` AND gm.`status` = ?) AS `member_count`
             FROM `groups` g
             INNER JOIN `group_members` me ON me.`group_id` = g.`id` AND me.`user_id` = ? AND me.`status` = ?
             LEFT JOIN `conversations` c ON c.`group_id` = g.`id` AND c.`type` = ?
             ORDER BY g.`name` ASC',
            ['active', $userId, 'active', 'group']
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'              => (int) $row['id'],
                'name'            => (string) $row['name'],
                'description'     => $row['description'] ?? null,
                'avatar_url'      => $row['avatar_path'] ?? null,
                'member_count'    => (int) $row['member_count'],
                'conversation_id' => $row['conversation_id'] === null ? null : (int) $row['conversation_id'],
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The targets                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Share into the chat of a group.
     *
     * @return array<string,mixed>
     */
    private static function toGroup(array $post, int $postId, int $userId, int $groupId, string $caption): array
    {
        if ($groupId <= 0) {
            throw HttpException::validation(['group_id' => 'Choose a group.']);
        }
        $group = GroupService::find($groupId);
        if ($group === null) {
            throw HttpException::notFound('That group does not exist.');
        }
        $member = Db::one(
            'SELECT 1 AS `ok` FROM `group_members` WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
            [$groupId, $userId, 'active']
        );
        if ($member === null) {
            throw HttpException::forbidden('You are not a member of that group.');
        }

        // The chat of a group is the conversation that belongs to it.
        $conversationId = (int) Db::val(
            'SELECT `id` FROM `conversations` WHERE `group_id` = ? AND `type` = ? LIMIT 1',
            [$groupId, 'group'],
            0
        );
        if ($conversationId <= 0) {
            throw HttpException::badRequest('That group has no chat yet.');
        }

        $message = self::toChat($conversationId, $userId, $post, $postId, $caption);

        return [
            'target'          => self::TARGET_GROUP,
            'group_id'        => $groupId,
            'conversation_id' => $conversationId,
            'message_id'      => (int) ($message['id'] ?? 0),
        ];
    }

    /**
     * Share into the chat with a friend.
     *
     * @return array<string,mixed>
     */
    private static function toUser(array $post, int $postId, int $userId, int $targetUserId, string $caption): array
    {
        if ($targetUserId <= 0 || $targetUserId === $userId) {
            throw HttpException::validation(['user_id' => 'Choose a friend.']);
        }
        $friend = Db::one(
            'SELECT 1 AS `ok` FROM `contacts`
             WHERE ((`owner_id` = ? AND `contact_id` = ?) OR (`owner_id` = ? AND `contact_id` = ?))
               AND `status` = ? LIMIT 1',
            [$userId, $targetUserId, $targetUserId, $userId, 'accepted']
        );
        if ($friend === null) {
            throw HttpException::forbidden('You can only share with a friend.');
        }

        $conversation = ConversationService::findOrCreateDirect($userId, $targetUserId);
        $conversationId = (int) ($conversation['id'] ?? 0);
        $message = self::toChat($conversationId, $userId, $post, $postId, $caption);

        return [
            'target'          => self::TARGET_USER,
            'user_id'         => $targetUserId,
            'conversation_id' => $conversationId,
            'message_id'      => (int) ($message['id'] ?? 0),
        ];
    }

    /**
     * Share onto the own profile.
     *
     * @return array<string,mixed>
     */
    private static function toProfile(array $post, int $postId, int $userId, string $caption, string $visibility): array
    {
        $body = $caption !== '' ? $caption : self::excerpt($post);
        $created = PostService::create($userId, [
            'body' => $body,
            'visibility' => $visibility !== '' ? $visibility : PostService::VISIBILITY_FRIENDS,
            'shared_post_id' => $postId,
        ]);

        return [
            'target'  => self::TARGET_SELF,
            'post_id' => (int) ($created['post']['id'] ?? 0),
            'post'    => $created['post'] ?? null,
        ];
    }

    /**
     * Share as a status of the caller.
     *
     * @return array<string,mixed>
     */
    private static function toStatus(array $post, int $postId, int $userId, string $caption): array
    {
        $body = $caption !== '' ? $caption : self::excerpt($post);
        $created = StatusService::create($userId, [
            'type' => 'text',
            'body' => $body,
            'shared_post_id' => $postId,
            'privacy_mode' => StatusService::PRIVACY_CONTACTS,
        ]);

        return [
            'target'    => self::TARGET_STATUS,
            'status_id' => (int) ($created['id'] ?? 0),
            'status'    => $created,
        ];
    }

    /**
     * Put the post into a chat. The message carries the reference to the
     * post, so the reader can go back to the source.
     *
     * @return array<string,mixed>
     */
    private static function toChat(int $conversationId, int $userId, array $post, int $postId, string $caption): array
    {
        $body = $caption !== '' ? $caption : self::excerpt($post);
        $message = MessageService::send($conversationId, $userId, [
            'type' => 'text',
            'body' => $body,
            'shared_post_id' => $postId,
        ]);

        Db::update(
            'posts',
            ['share_count' => (int) Db::val('SELECT `share_count` FROM `posts` WHERE `id` = ?', [$postId], 0) + 1],
            '`id` = ?',
            [$postId]
        );

        return is_array($message) ? $message : [];
    }

    /**
     * The short text that goes with the share when the writer has nothing
     * of their own to say.
     */
    private static function excerpt(array $post): string
    {
        $body = trim((string) ($post['body'] ?? ''));
        if ($body !== '') {
            return Str::excerpt($body, 200);
        }
        return 'Shared a post.';
    }
}
