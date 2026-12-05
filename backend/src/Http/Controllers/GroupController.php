<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Groups\ContentService;
use App\Domain\Groups\GroupService;
use App\Domain\Groups\MemberService;
use App\Domain\Groups\PremiumAccess;
use App\Domain\Groups\SubgroupService;

/**
 * Group chats.
 *
 * Every endpoint checks the membership of the caller: only members may read
 * or write inside a group (the explore endpoint is the single exception).
 */
final class GroupController extends Controller
{
    /**
     * GET /api/v1/groups - the groups of the caller.
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);

        $result = GroupService::listForUser($userId, $limit, $offset);
        $items = [];
        foreach ($result['items'] as $group) {
            $items[] = GroupService::shape($group);
        }

        return $this->collection($items, $result['total'], $limit, $offset);
    }

    /**
     * GET /api/v1/groups/explore - public groups.
     */
    public function explore(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);

        $result = GroupService::explore($userId, $limit, $offset);
        $items = [];
        foreach ($result['items'] as $group) {
            $items[] = GroupService::shape($group);
        }

        return $this->collection($items, $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups - create a group (with its conversation).
     */
    public function store(Request $request): array
    {
        $this->requireFeature('groups.create');
        $userId = $this->userId();

        $data = $this->validate($request, [
            'title' => 'required|string|min:1|max:120',
            'description' => 'nullable|string|max:1000',
            'rules' => 'nullable|string|max:4000',
            'avatar_media_id' => 'nullable|int',
            'privacy' => 'nullable|string|max:20',
            'who_can_post' => 'nullable|string|max:20',
            'join_price_units' => 'nullable|int',
            'join_price_coins' => 'nullable|int',
            'member_ids' => 'nullable|array',
        ]);

        $group = GroupService::create($userId, $data);
        $skipped = $group['skipped_members'] ?? [];
        unset($group['skipped_members']);
        $group['my_role'] = MemberService::ROLE_OWNER;
        $group['my_status'] = MemberService::STATUS_ACTIVE;

        return [
            'group' => GroupService::shape($group),
            'skipped_members' => $skipped,
        ];
    }

    /**
     * GET /api/v1/groups/{id} - the group profile with a member summary.
     */
    public function show(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $group = GroupService::require($groupId);
        $membership = MemberService::requireMember($groupId, $userId);
        $group['my_role'] = (string) $membership['role'];
        $group['my_status'] = (string) $membership['status'];

        return [
            'group' => GroupService::shape($group),
            'my_role' => (string) $membership['role'],
            'members' => MemberService::summary($groupId),
        ];
    }

    /**
     * PATCH /api/v1/groups/{id} - owner and admins only.
     */
    public function update(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN]);

        $data = $this->validate($request, [
            'title' => 'nullable|string|min:1|max:120',
            'description' => 'nullable|string|max:1000',
            'rules' => 'nullable|string|max:4000',
            'avatar_media_id' => 'nullable|int',
            'privacy' => 'nullable|string|max:20',
            'who_can_post' => 'nullable|string|max:20',
            'join_price_units' => 'nullable|int',
            'join_price_coins' => 'nullable|int',
        ]);

        $group = GroupService::update($groupId, $data, $userId);
        return ['group' => GroupService::shape($group)];
    }

    /**
     * DELETE /api/v1/groups/{id} - the owner ends the group.
     */
    public function destroy(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $group = GroupService::require($groupId);
        if ((int) $group['owner_id'] !== $userId) {
            throw HttpException::forbidden('Only the group owner can delete the group.');
        }

        GroupService::delete($groupId);
        return ['deleted' => true, 'group_id' => $groupId];
    }

    /* ------------------------------------------------------------------ */
    /* Members                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/members
     */
    public function members(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $status = (string) $request->query('status', MemberService::STATUS_ACTIVE);
        if (!in_array($status, [MemberService::STATUS_ACTIVE, MemberService::STATUS_REMOVED, MemberService::STATUS_BANNED], true)) {
            $status = MemberService::STATUS_ACTIVE;
        }

        $rows = MemberService::listMembers($groupId, $limit, $offset, $status);
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `group_members` WHERE `group_id` = ? AND `status` = ?',
            [$groupId, $status],
            0
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'name' => $row['display_name'] ?? null,
                'avatar_path' => $row['avatar_path'] ?? null,
                'role' => (string) $row['role'],
                'status' => (string) $row['status'],
                'premium_paid' => (bool) $row['premium_paid'],
                'joined_at' => (string) $row['joined_at'],
            ];
        }

        return $this->collection($items, $total, $limit, $offset, ['summary' => MemberService::summary($groupId)]);
    }

    /**
     * POST /api/v1/groups/{id}/members - add a member.
     */
    public function addMember(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.invite');
        MemberService::requireMember($groupId, $userId);

        $data = $this->validate($request, ['user_id' => 'required|int']);
        $targetUserId = (int) $data['user_id'];

        $membership = MemberService::add($groupId, $targetUserId, $userId);

        return [
            'member' => [
                'user_id' => (int) $membership['user_id'],
                'role' => (string) $membership['role'],
                'status' => (string) $membership['status'],
                'joined_at' => (string) $membership['joined_at'],
            ],
        ];
    }

    /**
     * DELETE /api/v1/groups/{id}/members/{userId} - remove or ban a member.
     */
    public function removeMember(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $targetUserId = (int) ($params['userId'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.remove_members');
        $actor = MemberService::requireMember($groupId, $userId);

        $ban = self::wantsBan($request);

        // Moderators may remove members, only admins may ban them.
        if ($ban && !in_array((string) $actor['role'], [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN], true)) {
            throw HttpException::forbidden('Only the owner and admins may ban members.');
        }
        if (!$ban && !in_array((string) $actor['role'], [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR], true)) {
            throw HttpException::forbidden('Only admins and moderators may remove members.');
        }

        $membership = MemberService::remove($groupId, $targetUserId, $userId, $ban);

        return [
            'member' => [
                'user_id' => (int) $membership['user_id'],
                'status' => (string) $membership['status'],
            ],
        ];
    }

    /**
     * Does the caller want to ban the member instead of removing them?
     *
     * Both `?ban=1` and `?action=ban` are understood.
     */
    private static function wantsBan(Request $request): bool
    {
        $action = strtolower(trim((string) $request->query('action', '')));
        if ($action === 'ban') {
            return true;
        }
        if ($action === 'remove') {
            return false;
        }
        $value = $request->input('ban', null);
        if ($value === null) {
            return false;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * POST /api/v1/groups/{id}/leave
     */
    public function leave(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $membership = MemberService::leave($groupId, $userId);

        return [
            'left' => true,
            'group_id' => $groupId,
            'status' => (string) $membership['status'],
        ];
    }

    /**
     * POST /api/v1/groups/{id}/roles - change the role of a member.
     */
    public function setRole(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.admin_roles');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN]);

        $data = $this->validate($request, [
            'user_id' => 'required|int',
            'role' => 'required|string|in:' . implode(',', MemberService::ROLES),
        ]);

        $membership = MemberService::setRole($groupId, (int) $data['user_id'], (string) $data['role'], $userId);

        return [
            'member' => [
                'user_id' => (int) $membership['user_id'],
                'role' => (string) $membership['role'],
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Statistics                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/stats
     */
    public function stats(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        return GroupService::stats($groupId);
    }

    /* ------------------------------------------------------------------ */
    /* Subgroups                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/subgroups
     */
    public function subgroups(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = SubgroupService::list($groupId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups/{id}/subgroups
     */
    public function storeSubgroup(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.subgroups');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $data = $this->validate($request, [
            'name' => 'required|string|min:1|max:120',
            'description' => 'nullable|string|max:1000',
            'is_private' => 'nullable|bool',
        ]);

        $subgroup = SubgroupService::create(
            $groupId,
            $userId,
            (string) $data['name'],
            (string) ($data['description'] ?? ''),
            (bool) ($data['is_private'] ?? false)
        );

        return ['subgroup' => $subgroup];
    }

    /**
     * GET /api/v1/groups/{id}/subgroups/{sid}/members
     */
    public function subgroupMembers(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $subgroupId = (int) ($params['sid'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = SubgroupService::listMembers($groupId, $subgroupId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups/{id}/subgroups/{sid}/members
     */
    public function addSubgroupMember(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $subgroupId = (int) ($params['sid'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.subgroups');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $data = $this->validate($request, ['user_id' => 'required|int']);

        $member = SubgroupService::addMember($groupId, $subgroupId, (int) $data['user_id'], $userId);

        return ['member' => $member];
    }

    /**
     * DELETE /api/v1/groups/{id}/subgroups/{sid}/members
     */
    public function removeSubgroupMember(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $subgroupId = (int) ($params['sid'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.subgroups');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $targetUserId = $request->input('user_id');
        if (!is_numeric($targetUserId)) {
            $targetUserId = $request->intQuery('user_id', 0);
        }
        if ((int) $targetUserId <= 0) {
            throw HttpException::validation(['user_id' => 'Tell me which member to remove.']);
        }

        SubgroupService::removeMember($groupId, $subgroupId, (int) $targetUserId);

        return ['removed' => true, 'user_id' => (int) $targetUserId];
    }

    /* ------------------------------------------------------------------ */
    /* Media library                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/media
     */
    public function media(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = ContentService::listMedia($groupId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups/{id}/media
     */
    public function storeMedia(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.media_library');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $data = $this->validate($request, [
            'media_id' => 'required|int',
            'title' => 'nullable|string|max:200',
            'is_premium' => 'nullable|bool',
            'price_units' => 'nullable|int',
            'price_coins' => 'nullable|int',
        ]);

        $priceCoins = isset($data['price_coins']) && is_numeric($data['price_coins'])
            ? (int) $data['price_coins']
            : (int) ($data['price_units'] ?? 0);

        $item = ContentService::addMedia(
            $groupId,
            $userId,
            (int) $data['media_id'],
            (string) ($data['title'] ?? ''),
            (bool) ($data['is_premium'] ?? false),
            $priceCoins
        );

        return ['media' => $item];
    }

    /**
     * DELETE /api/v1/groups/{id}/media/{mid}
     */
    public function destroyMedia(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $mediaReference = (int) ($params['mid'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.media_library');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        ContentService::removeMedia($groupId, $mediaReference);

        return ['deleted' => true, 'media_id' => $mediaReference];
    }

    /* ------------------------------------------------------------------ */
    /* Podcasts                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/podcasts
     */
    public function podcasts(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = ContentService::listPodcasts($groupId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups/{id}/podcasts
     */
    public function storePodcast(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.podcasts');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $data = $this->validate($request, [
            'title' => 'required|string|min:1|max:200',
            'description' => 'nullable|string|max:2000',
            'media_id' => 'nullable|int',
            'episode_no' => 'nullable|int',
            'is_premium' => 'nullable|bool',
            'price_units' => 'nullable|int',
            'price_coins' => 'nullable|int',
        ]);

        $priceCoins = isset($data['price_coins']) && is_numeric($data['price_coins'])
            ? (int) $data['price_coins']
            : (int) ($data['price_units'] ?? 0);

        $episode = ContentService::addPodcast(
            $groupId,
            $userId,
            (string) $data['title'],
            (string) ($data['description'] ?? ''),
            isset($data['media_id']) && is_numeric($data['media_id']) ? (int) $data['media_id'] : null,
            (int) ($data['episode_no'] ?? 0),
            (bool) ($data['is_premium'] ?? false),
            $priceCoins
        );

        return ['podcast' => $episode];
    }

    /* ------------------------------------------------------------------ */
    /* Announcements                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/groups/{id}/announcements
     */
    public function announcements(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();
        MemberService::requireMember($groupId, $userId);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request);
        $result = ContentService::listAnnouncements($groupId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/groups/{id}/announcements
     */
    public function storeAnnouncement(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.announcements');
        MemberService::requireRole($groupId, $userId, [MemberService::ROLE_OWNER, MemberService::ROLE_ADMIN, MemberService::ROLE_MODERATOR]);

        $data = $this->validate($request, ['body' => 'required|string|min:1|max:4000']);

        $announcement = ContentService::addAnnouncement($groupId, $userId, (string) $data['body']);

        return ['announcement' => $announcement];
    }

    /* ------------------------------------------------------------------ */
    /* Joining                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/groups/{id}/join - join a group, paying when it is
     * premium.
     */
    public function join(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $group = GroupService::require($groupId);
        $priceUnits = (int) ($group['join_price_units'] ?? 0);

        // A paid group may only be entered when the feature is switched on.
        if ($priceUnits > 0) {
            $this->requireFeature(PremiumAccess::FEATURE);
        }

        $result = PremiumAccess::join($groupId, $userId);

        $membership = $result['membership'] ?? $result;
        $payload = [
            'joined' => true,
            'group_id' => $groupId,
            'member' => [
                'user_id' => (int) ($membership['user_id'] ?? $userId),
                'role' => (string) ($membership['role'] ?? MemberService::ROLE_MEMBER),
                'status' => (string) ($membership['status'] ?? MemberService::STATUS_ACTIVE),
                'premium_paid' => (bool) ($membership['premium_paid'] ?? false),
            ],
        ];

        if (isset($result['sale'])) {
            $sale = $result['sale'];
            $payload['payment'] = [
                'txn_id' => (string) ($sale['txn_id'] ?? ''),
                'gross_units' => (int) ($sale['gross_units'] ?? 0),
                'creator_units' => (int) ($sale['creator_units'] ?? 0),
                'platform_units' => (int) ($sale['platform_units'] ?? 0),
                'referrer_units' => (int) ($sale['referrer_units'] ?? 0),
            ];
        }

        return $payload;
    }

    /* ------------------------------------------------------------------ */
    /* Posting in the group conversation                                     */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/groups/{id}/messages - post in the group conversation.
     *
     * The `who_can_post` policy of the group decides who may post.
     */
    public function postMessage(Request $request, array $params): array
    {
        $groupId = (int) ($params['id'] ?? 0);
        $userId = $this->userId();

        $this->requireFeature('groups.who_can_post');
        MemberService::assertCanPost($groupId, $userId);

        $maxLength = max(1, Settings::settingInt('chat.max_message_length', $userId, 4096));
        $data = $this->validate($request, [
            'body' => 'required|string|min:1|max:' . $maxLength,
            'type' => 'nullable|string|max:20',
        ]);

        $conversationId = MemberService::conversationId($groupId);
        if ($conversationId === null) {
            throw HttpException::notFound('The group conversation does not exist.');
        }

        $now = Db::now();
        $type = strtolower(trim((string) ($data['type'] ?? 'text')));
        if (!in_array($type, ['text', 'image', 'video', 'audio', 'file'], true)) {
            $type = 'text';
        }

        $messageId = Db::insert('messages', [
            'conversation_id' => $conversationId,
            'sender_id' => $userId,
            'type' => $type,
            'body' => (string) $data['body'],
            'e2e' => 0,
            'created_at' => $now,
        ]);

        Db::update('conversations', [
            'last_message_id' => $messageId,
            'last_activity_at' => $now,
            'updated_at' => $now,
        ], '`id` = ?', [$conversationId]);

        return [
            'message' => [
                'id' => $messageId,
                'conversation_id' => $conversationId,
                'group_id' => $groupId,
                'sender_id' => $userId,
                'type' => $type,
                'body' => (string) $data['body'],
                'created_at' => $now,
            ],
        ];
    }
}
