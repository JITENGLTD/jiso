<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Domain\Wallet\Ledger;

/**
 * Trust and safety operations that are not about a single report:
 * content moderation, creator payouts, wallet freezes, ownership disputes
 * and the live operational views (rooms, calls, audit trail).
 */
final class ModerationService
{
    /** Hard ceiling for the scans the admin panel may run. */
    private const SCAN_LIMIT = 20000;

    /* ------------------------------------------------------------------ */
    /* Content                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * The posts of the platform.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function posts(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(p.`body` LIKE ? OR u.`username` LIKE ? OR u.`email` LIKE ?)';
            array_push($params, $needle, $needle, $needle);
        }
        if (($filters['author_id'] ?? '') !== '' && is_numeric($filters['author_id'])) {
            $where[] = 'p.`author_id` = ?';
            $params[] = (int) $filters['author_id'];
        }
        if (($filters['visibility'] ?? '') !== '') {
            $where[] = 'p.`visibility` = ?';
            $params[] = (string) $filters['visibility'];
        }
        if (($filters['deleted'] ?? '') !== '') {
            $where[] = $filters['deleted'] === 'only' ? 'p.`deleted_at` IS NOT NULL' : 'p.`deleted_at` IS NULL';
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT p.`id` FROM `posts` p LEFT JOIN `users` u ON u.`id` = p.`author_id` WHERE %s LIMIT %d) t',
                $clause,
                self::SCAN_LIMIT
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT p.`id`, p.`author_id`, p.`body`, p.`visibility`, p.`comment_count`, p.`like_count`, p.`share_count`,
                        p.`created_at`, p.`deleted_at`, u.`username`, u.`email`
                 FROM `posts` p LEFT JOIN `users` u ON u.`id` = p.`author_id`
                 WHERE %s ORDER BY p.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'author_id' => (int) $row['author_id'],
                'author_username' => $row['username'] ?? null,
                'author_email' => $row['email'] ?? null,
                'body' => $row['body'] === null ? null : mb_substr((string) $row['body'], 0, 500),
                'visibility' => (string) $row['visibility'],
                'comment_count' => (int) $row['comment_count'],
                'like_count' => (int) $row['like_count'],
                'share_count' => (int) $row['share_count'],
                'created_at' => $row['created_at'] ?? null,
                'deleted' => $row['deleted_at'] !== null,
                'deleted_at' => $row['deleted_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Soft delete a post.
     *
     * @return array<string,mixed>
     */
    public static function deletePost(int $postId, int $actorId): array
    {
        $post = Db::one('SELECT * FROM `posts` WHERE `id` = ? LIMIT 1', [$postId]);
        if ($post === null) {
            throw HttpException::notFound('No such post.');
        }
        if ($post['deleted_at'] !== null) {
            return ['id' => $postId, 'deleted' => true, 'already' => true];
        }

        Db::update('posts', ['deleted_at' => Db::now(), 'updated_at' => Db::now()], '`id` = ?', [$postId]);

        Audit::log('admin.post_deleted', $actorId, 'post', $postId, [
            'actor_role' => Auth::role(),
            'author_id' => (int) $post['author_id'],
        ]);

        UserAdminService::notify(
            (int) $post['author_id'],
            'Your post was removed',
            'A moderator removed one of your posts because it broke the community rules.',
            ['post_id' => $postId]
        );

        return ['id' => $postId, 'deleted' => true, 'already' => false];
    }

    /**
     * The comments of the platform.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function comments(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(c.`body` LIKE ? OR u.`username` LIKE ?)';
            array_push($params, $needle, $needle);
        }
        if (($filters['author_id'] ?? '') !== '' && is_numeric($filters['author_id'])) {
            $where[] = 'c.`author_id` = ?';
            $params[] = (int) $filters['author_id'];
        }
        if (($filters['post_id'] ?? '') !== '' && is_numeric($filters['post_id'])) {
            $where[] = 'c.`post_id` = ?';
            $params[] = (int) $filters['post_id'];
        }
        if (($filters['deleted'] ?? '') !== '') {
            $where[] = $filters['deleted'] === 'only' ? 'c.`deleted_at` IS NOT NULL' : 'c.`deleted_at` IS NULL';
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT c.`id` FROM `comments` c LEFT JOIN `users` u ON u.`id` = c.`author_id` WHERE %s LIMIT %d) t',
                $clause,
                self::SCAN_LIMIT
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT c.`id`, c.`post_id`, c.`author_id`, c.`parent_id`, c.`body`, c.`like_count`, c.`created_at`, c.`deleted_at`,
                        u.`username`, u.`email`
                 FROM `comments` c LEFT JOIN `users` u ON u.`id` = c.`author_id`
                 WHERE %s ORDER BY c.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'post_id' => (int) $row['post_id'],
                'author_id' => (int) $row['author_id'],
                'author_username' => $row['username'] ?? null,
                'author_email' => $row['email'] ?? null,
                'parent_id' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
                'body' => $row['body'] === null ? null : mb_substr((string) $row['body'], 0, 500),
                'like_count' => (int) $row['like_count'],
                'created_at' => $row['created_at'] ?? null,
                'deleted' => $row['deleted_at'] !== null,
                'deleted_at' => $row['deleted_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Soft delete a comment.
     *
     * @return array<string,mixed>
     */
    public static function deleteComment(int $commentId, int $actorId): array
    {
        $comment = Db::one('SELECT * FROM `comments` WHERE `id` = ? LIMIT 1', [$commentId]);
        if ($comment === null) {
            throw HttpException::notFound('No such comment.');
        }
        if ($comment['deleted_at'] !== null) {
            return ['id' => $commentId, 'deleted' => true, 'already' => true];
        }

        Db::update('comments', ['deleted_at' => Db::now(), 'updated_at' => Db::now()], '`id` = ?', [$commentId]);

        Audit::log('admin.comment_deleted', $actorId, 'comment', $commentId, [
            'actor_role' => Auth::role(),
            'author_id' => (int) $comment['author_id'],
        ]);

        return ['id' => $commentId, 'deleted' => true, 'already' => false];
    }

    /**
     * The groups of the platform.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function groups(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(g.`name` LIKE ? OR g.`description` LIKE ? OR u.`username` LIKE ?)';
            array_push($params, $needle, $needle, $needle);
        }
        if (($filters['owner_id'] ?? '') !== '' && is_numeric($filters['owner_id'])) {
            $where[] = 'g.`owner_id` = ?';
            $params[] = (int) $filters['owner_id'];
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT g.`id` FROM `groups` g LEFT JOIN `users` u ON u.`id` = g.`owner_id` WHERE %s LIMIT %d) t',
                $clause,
                self::SCAN_LIMIT
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT g.*, u.`username` AS `owner_username`, u.`email` AS `owner_email`,
                        (SELECT COUNT(*) FROM `group_members` gm WHERE gm.`group_id` = g.`id` AND gm.`status` = ?) AS `member_count`
                 FROM `groups` g LEFT JOIN `users` u ON u.`id` = g.`owner_id`
                 WHERE %s ORDER BY g.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            ['active', ...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'description' => $row['description'] === null ? null : mb_substr((string) $row['description'], 0, 300),
                'owner_id' => (int) $row['owner_id'],
                'owner_username' => $row['owner_username'] ?? null,
                'owner_email' => $row['owner_email'] ?? null,
                'privacy' => (string) $row['privacy'],
                'who_can_post' => (string) $row['who_can_post'],
                'is_premium' => (bool) $row['is_premium'],
                'join_price_units' => (int) $row['join_price_units'],
                'member_count' => (int) ($row['member_count'] ?? 0),
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Remove a group: the members are released and the group is hidden.
     *
     * @return array<string,mixed>
     */
    public static function deleteGroup(int $groupId, int $actorId, string $note = ''): array
    {
        $group = Db::one('SELECT * FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId]);
        if ($group === null) {
            throw HttpException::notFound('No such group.');
        }

        $now = Db::now();
        Db::transaction(static function () use ($groupId, $now): void {
            // Members are marked as left so the history stays intact.
            Db::update('group_members', [
                'status' => 'removed',
                'left_at' => $now,
                'updated_at' => $now,
            ], '`group_id` = ? AND `status` = ?', [$groupId, 'active']);
            Db::update('groups', [
                'name' => 'Removed group',
                'description' => 'This group was removed by the moderation team.',
                'privacy' => 'private',
                'updated_at' => $now,
            ], '`id` = ?', [$groupId]);
        });

        Audit::log('admin.group_deleted', $actorId, 'group', $groupId, [
            'actor_role' => Auth::role(),
            'owner_id' => (int) $group['owner_id'],
            'name' => (string) $group['name'],
            'note' => $note,
        ]);

        UserAdminService::notify(
            (int) $group['owner_id'],
            'Your group was removed',
            $note !== '' ? $note : 'Your group was removed by the moderation team.',
            ['group_id' => $groupId]
        );

        return ['id' => $groupId, 'removed' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Money                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The pending payouts.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function withdrawals(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'w.`status` = ?';
            $params[] = $status;
        }
        if (($filters['user_id'] ?? '') !== '' && is_numeric($filters['user_id'])) {
            $where[] = 'w.`user_id` = ?';
            $params[] = (int) $filters['user_id'];
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT w.`id` FROM `withdrawals` w WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT w.*, u.`username`, u.`email` FROM `withdrawals` w
                 LEFT JOIN `users` u ON u.`id` = w.`user_id`
                 WHERE %s ORDER BY w.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'email' => $row['email'] ?? null,
                'amount_units' => (int) $row['amount_units'],
                'fee_units' => (int) $row['fee_units'],
                'net_units' => (int) $row['net_units'],
                'status' => (string) $row['status'],
                'method' => (string) $row['method'],
                'details' => $row['details'] ?? null,
                'note' => $row['note'] ?? null,
                'requested_at' => $row['requested_at'] ?? null,
                'reviewed_by' => $row['reviewed_by'] === null ? null : (int) $row['reviewed_by'],
                'reviewed_at' => $row['reviewed_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Approve or reject a payout.
     *
     * The coins left the wallet of the member when the request was made, so
     * approving does not move them a second time: it books the payout and
     * records the money that was paid out. The naira that was sent is
     * optional - when the administrator states it, the books balance in
     * both currencies.
     *
     * @return array<string,mixed>
     */
    public static function reviewWithdrawal(
        int $withdrawalId,
        string $action,
        string $note,
        int $actorId,
        int $paidMinor = 0,
        string $currency = 'NGN'
    ): array {
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw HttpException::validation(['action' => 'Action must be approve or reject.']);
        }

        $withdrawal = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        if ($withdrawal === null) {
            throw HttpException::notFound('No such payout request.');
        }
        if ((string) $withdrawal['status'] !== 'pending') {
            throw HttpException::conflict('This payout has already been reviewed.', ['status' => (string) $withdrawal['status']]);
        }

        $userId = (int) $withdrawal['user_id'];
        $netUnits = (int) $withdrawal['net_units'];

        if ($action === 'approve') {
            // The coins were held when the request was made. The payout is
            // booked, and the money that left the platform is written down
            // when the administrator says how much was sent.
            $txnId = $paidMinor > 0
                ? Ledger::cashPaid(
                    $paidMinor,
                    $currency,
                    'withdrawal.payout',
                    $withdrawalId,
                    $note !== '' ? $note : 'Withdrawal paid'
                )
                : '';

            Db::update('withdrawals', [
                'status' => 'paid',
                'note' => $note !== '' ? mb_substr($note, 0, 1000) : null,
                'reviewed_by' => $actorId,
                'reviewed_at' => Db::now(),
                'updated_at' => Db::now(),
            ], '`id` = ?', [$withdrawalId]);

            Audit::log('admin.withdrawal_approved', $actorId, 'withdrawal', $withdrawalId, [
                'actor_role' => Auth::role(),
                'user_id' => $userId,
                'net_units' => $netUnits,
                'paid_minor' => $paidMinor,
                'currency' => $currency,
                'txn_id' => $txnId,
                'note' => $note,
            ]);

            UserAdminService::notify(
                $userId,
                'Your payout was approved',
                $netUnits . ' units are on their way to you.',
                ['withdrawal_id' => $withdrawalId, 'net_units' => $netUnits]
            );

            return [
                'id' => $withdrawalId,
                'status' => 'paid',
                'txn_id' => $txnId,
                'net_units' => $netUnits,
                'paid_minor' => $paidMinor,
                'currency' => $currency,
            ];
        }

        Db::update('withdrawals', [
            'status' => 'rejected',
            'note' => $note !== '' ? mb_substr($note, 0, 1000) : null,
            'reviewed_by' => $actorId,
            'reviewed_at' => Db::now(),
            'updated_at' => Db::now(),
        ], '`id` = ?', [$withdrawalId]);

        Audit::log('admin.withdrawal_rejected', $actorId, 'withdrawal', $withdrawalId, [
            'actor_role' => Auth::role(),
            'user_id' => $userId,
            'note' => $note,
        ]);

        UserAdminService::notify(
            $userId,
            'Your payout request was declined',
            $note !== '' ? $note : 'Please contact support if you think this is a mistake.',
            ['withdrawal_id' => $withdrawalId]
        );

        return ['id' => $withdrawalId, 'status' => 'rejected'];
    }

    /**
     * The wallets of the platform.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function wallets(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (($filters['frozen'] ?? '') !== '') {
            $where[] = $filters['frozen'] === '1' ? 'w.`is_frozen` = 1' : 'w.`is_frozen` = 0';
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(u.`username` LIKE ? OR u.`email` LIKE ?)';
            array_push($params, $needle, $needle);
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT w.`id` FROM `wallets` w LEFT JOIN `users` u ON u.`id` = w.`user_id` WHERE %s LIMIT %d) t',
                $clause,
                self::SCAN_LIMIT
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT w.*, u.`username`, u.`email` FROM `wallets` w
                 LEFT JOIN `users` u ON u.`id` = w.`user_id`
                 WHERE %s ORDER BY w.`balance_units` DESC, w.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'email' => $row['email'] ?? null,
                'currency' => (string) $row['currency'],
                'balance_units' => (int) $row['balance_units'],
                'lifetime_earned_units' => (int) $row['lifetime_earned_units'],
                'lifetime_spent_units' => (int) $row['lifetime_spent_units'],
                'is_frozen' => (bool) $row['is_frozen'],
                'frozen_reason' => $row['frozen_reason'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Freeze or unfreeze a wallet.
     *
     * @return array<string,mixed>
     */
    public static function freezeWallet(int $userId, bool $frozen, string $reason, int $actorId): array
    {
        if (!Db::exists('users', '`id` = ?', [$userId])) {
            throw HttpException::notFound('No such account.');
        }

        $wallet = Db::one('SELECT * FROM `wallets` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($wallet === null) {
            Db::insert('wallets', [
                'user_id' => $userId,
                'currency' => 'COIN',
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);
            $wallet = Db::one('SELECT * FROM `wallets` WHERE `user_id` = ? LIMIT 1', [$userId]);
        }

        Db::update('wallets', [
            'is_frozen' => $frozen ? 1 : 0,
            'frozen_reason' => $frozen ? mb_substr($reason !== '' ? $reason : 'Frozen by an administrator', 0, 255) : null,
            'updated_at' => Db::now(),
        ], '`user_id` = ?', [$userId]);

        Audit::log($frozen ? 'admin.wallet_frozen' : 'admin.wallet_unfrozen', $actorId, 'user', $userId, [
            'actor_role' => Auth::role(),
            'reason' => $reason,
        ]);

        UserAdminService::notify(
            $userId,
            $frozen ? 'Your wallet has been frozen' : 'Your wallet has been unfrozen',
            $reason !== '' ? $reason : ($frozen ? 'Contact support for more information.' : 'You can use your coins again.'),
            ['frozen' => $frozen]
        );

        return ['user_id' => $userId, 'frozen' => $frozen];
    }

    /* ------------------------------------------------------------------ */
    /* Disputes                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * The ownership disputes.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function disputes(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'd.`status` = ?';
            $params[] = $status;
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT d.`id` FROM `disputes` d WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT d.*, o.`content_hash`, o.`first_sender_id` AS `origin_owner`, o.`media_id`,
                        claimant.`username` AS `claimant_username`, claimant.`email` AS `claimant_email`,
                        creator.`username` AS `creator_username`, creator.`email` AS `creator_email`
                 FROM `disputes` d
                 LEFT JOIN `origin_records` o ON o.`id` = d.`origin_id`
                 LEFT JOIN `users` claimant ON claimant.`id` = d.`claimant_id`
                 LEFT JOIN `users` creator ON creator.`id` = d.`original_creator_id`
                 WHERE %s ORDER BY d.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'origin_id' => (int) $row['origin_id'],
                'content_hash' => $row['content_hash'] ?? null,
                'claimant' => [
                    'id' => (int) $row['claimant_id'],
                    'username' => $row['claimant_username'] ?? null,
                    'email' => $row['claimant_email'] ?? null,
                ],
                'original_creator' => $row['original_creator_id'] === null ? null : [
                    'id' => (int) $row['original_creator_id'],
                    'username' => $row['creator_username'] ?? null,
                    'email' => $row['creator_email'] ?? null,
                ],
                'current_origin_owner_id' => $row['origin_owner'] === null ? null : (int) $row['origin_owner'],
                'status' => (string) $row['status'],
                'reason' => (string) $row['reason'],
                'evidence' => $row['evidence'] ?? null,
                'resolution_note' => $row['resolution_note'] ?? null,
                'resolved_by' => $row['resolved_by'] === null ? null : (int) $row['resolved_by'],
                'created_at' => $row['created_at'] ?? null,
                'resolved_at' => $row['resolved_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Resolve an ownership dispute: either the origin record is transferred
     * to a new owner or the claim is rejected.
     *
     * @return array<string,mixed>
     */
    public static function resolveDispute(int $disputeId, string $action, ?int $newOwnerId, string $note, int $actorId): array
    {
        if (!in_array($action, ['transfer', 'reject'], true)) {
            throw HttpException::validation(['action' => 'Action must be transfer or reject.']);
        }

        $dispute = Db::one('SELECT * FROM `disputes` WHERE `id` = ? LIMIT 1', [$disputeId]);
        if ($dispute === null) {
            throw HttpException::notFound('No such dispute.');
        }
        if ((string) $dispute['status'] !== 'open') {
            throw HttpException::conflict('This dispute has already been resolved.', ['status' => (string) $dispute['status']]);
        }

        $now = Db::now();
        $originId = (int) $dispute['origin_id'];

        if ($action === 'transfer') {
            if ($newOwnerId === null || $newOwnerId <= 0) {
                throw HttpException::validation(['new_owner_id' => 'Choose the account that owns the content now.']);
            }
            if (!Db::exists('users', '`id` = ?', [$newOwnerId])) {
                throw HttpException::validation(['new_owner_id' => 'No such account.']);
            }
            $origin = Db::one('SELECT * FROM `origin_records` WHERE `id` = ? LIMIT 1', [$originId]);
            if ($origin === null) {
                throw HttpException::notFound('The origin record of this dispute no longer exists.');
            }

            $previousOwner = (int) $origin['first_sender_id'];
            Db::transaction(static function () use ($originId, $newOwnerId, $now): void {
                Db::update('origin_records', [
                    'first_sender_id' => $newOwnerId,
                    'updated_at' => $now,
                ], '`id` = ?', [$originId]);
                // The media that belongs to the origin record follows it.
                Db::update('media', [
                    'owner_id' => $newOwnerId,
                ], '`origin_id` = ?', [$originId]);
            });

            Db::update('disputes', [
                'status' => 'resolved',
                'resolution_note' => $note !== '' ? mb_substr($note, 0, 1000) : ('Ownership transferred to account ' . $newOwnerId),
                'resolved_by' => $actorId,
                'resolved_at' => $now,
                'updated_at' => $now,
            ], '`id` = ?', [$disputeId]);

            Audit::log('admin.dispute_transferred', $actorId, 'dispute', $disputeId, [
                'actor_role' => Auth::role(),
                'origin_id' => $originId,
                'from_owner_id' => $previousOwner,
                'to_owner_id' => $newOwnerId,
                'note' => $note,
            ]);

            UserAdminService::notify(
                (int) $dispute['claimant_id'],
                'Your ownership claim was approved',
                $note !== '' ? $note : 'The content is now registered under your account.',
                ['dispute_id' => $disputeId]
            );

            return [
                'id' => $disputeId,
                'status' => 'resolved',
                'action' => 'transfer',
                'origin_id' => $originId,
                'previous_owner_id' => $previousOwner,
                'new_owner_id' => $newOwnerId,
            ];
        }

        Db::update('disputes', [
            'status' => 'rejected',
            'resolution_note' => $note !== '' ? mb_substr($note, 0, 1000) : 'The claim was rejected',
            'resolved_by' => $actorId,
            'resolved_at' => $now,
            'updated_at' => $now,
        ], '`id` = ?', [$disputeId]);

        Audit::log('admin.dispute_rejected', $actorId, 'dispute', $disputeId, [
            'actor_role' => Auth::role(),
            'origin_id' => $originId,
            'note' => $note,
        ]);

        UserAdminService::notify(
            (int) $dispute['claimant_id'],
            'Your ownership claim was declined',
            $note !== '' ? $note : 'We could not verify the claim.',
            ['dispute_id' => $disputeId]
        );

        return ['id' => $disputeId, 'status' => 'rejected', 'action' => 'reject', 'origin_id' => $originId];
    }

    /* ------------------------------------------------------------------ */
    /* Live operations                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * The live rooms.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function rooms(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'r.`status` = ?';
            $params[] = $status;
        }
        if (($filters['owner_id'] ?? '') !== '' && is_numeric($filters['owner_id'])) {
            $where[] = 'r.`owner_id` = ?';
            $params[] = (int) $filters['owner_id'];
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT r.`id` FROM `rooms` r WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT r.*, u.`username` AS `owner_username`,
                        (SELECT COUNT(*) FROM `room_participants` rp WHERE rp.`room_id` = r.`id` AND rp.`left_at` IS NULL) AS `participant_count`
                 FROM `rooms` r LEFT JOIN `users` u ON u.`id` = r.`owner_id`
                 WHERE %s ORDER BY r.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'room_code' => (string) $row['room_code'],
                'owner_id' => (int) $row['owner_id'],
                'owner_username' => $row['owner_username'] ?? null,
                'status' => (string) $row['status'],
                'kind' => (string) $row['kind'],
                'participant_count' => (int) ($row['participant_count'] ?? 0),
                'participants' => self::roomParticipants((int) $row['id']),
                'started_at' => $row['started_at'] ?? null,
                'ended_at' => $row['ended_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The participants of one room.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function roomParticipants(int $roomId): array
    {
        $rows = Db::all(
            'SELECT rp.`id`, rp.`user_id`, rp.`role`, rp.`joined_at`, rp.`left_at`, u.`username`
             FROM `room_participants` rp
             LEFT JOIN `users` u ON u.`id` = rp.`user_id`
             WHERE rp.`room_id` = ? ORDER BY rp.`id` ASC LIMIT 50',
            [$roomId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'username' => $row['username'] ?? null,
                'role' => (string) $row['role'],
                'joined_at' => $row['joined_at'] ?? null,
                'left_at' => $row['left_at'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Force a room to end.
     *
     * @return array<string,mixed>
     */
    public static function endRoom(int $roomId, int $actorId): array
    {
        $room = Db::one('SELECT * FROM `rooms` WHERE `id` = ? LIMIT 1', [$roomId]);
        if ($room === null) {
            throw HttpException::notFound('No such room.');
        }
        if ((string) $room['status'] === 'ended') {
            return ['id' => $roomId, 'status' => 'ended', 'already' => true];
        }

        $now = Db::now();
        Db::transaction(static function () use ($roomId, $now): void {
            Db::update('rooms', [
                'status' => 'ended',
                'ended_at' => $now,
                'updated_at' => $now,
            ], '`id` = ?', [$roomId]);
            Db::update('room_participants', ['left_at' => $now], '`room_id` = ? AND `left_at` IS NULL', [$roomId]);
        });

        Audit::log('admin.room_ended', $actorId, 'room', $roomId, [
            'actor_role' => Auth::role(),
            'previous_status' => (string) $room['status'],
        ]);

        return ['id' => $roomId, 'status' => 'ended', 'already' => false, 'ended_at' => $now];
    }

    /**
     * The call log. It holds the metadata only - never any media.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function calls(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'c.`status` = ?';
            $params[] = $status;
        }
        if (($filters['caller_id'] ?? '') !== '' && is_numeric($filters['caller_id'])) {
            $where[] = 'c.`caller_id` = ?';
            $params[] = (int) $filters['caller_id'];
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT c.`id` FROM `call_logs` c WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT c.`id`, c.`room_id`, c.`caller_id`, c.`callee_id`, c.`status`, c.`network_type`, c.`end_reason`,
                        c.`started_at`, c.`answered_at`, c.`ended_at`, c.`duration_seconds`, c.`created_at`,
                        caller.`username` AS `caller_username`, callee.`username` AS `callee_username`
                 FROM `call_logs` c
                 LEFT JOIN `users` caller ON caller.`id` = c.`caller_id`
                 LEFT JOIN `users` callee ON callee.`id` = c.`callee_id`
                 WHERE %s ORDER BY c.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'room_id' => $row['room_id'] === null ? null : (int) $row['room_id'],
                'caller_id' => $row['caller_id'] === null ? null : (int) $row['caller_id'],
                'caller_username' => $row['caller_username'] ?? null,
                'callee_id' => $row['callee_id'] === null ? null : (int) $row['callee_id'],
                'callee_username' => $row['callee_username'] ?? null,
                'status' => (string) $row['status'],
                'network_type' => $row['network_type'] ?? null,
                'end_reason' => $row['end_reason'] ?? null,
                'started_at' => $row['started_at'] ?? null,
                'answered_at' => $row['answered_at'] ?? null,
                'ended_at' => $row['ended_at'] ?? null,
                'duration_seconds' => (int) $row['duration_seconds'],
                'duration_minutes' => round((int) $row['duration_seconds'] / 60, 2),
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The administrator audit trail.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function auditLog(array $filters, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $where[] = 'a.`action` LIKE ?';
            $params[] = $action . '%';
        }
        if (($filters['actor_id'] ?? '') !== '' && is_numeric($filters['actor_id'])) {
            $where[] = 'a.`actor_id` = ?';
            $params[] = (int) $filters['actor_id'];
        }
        if (($filters['target_type'] ?? '') !== '') {
            $where[] = 'a.`target_type` = ?';
            $params[] = (string) $filters['target_type'];
        }
        if (($filters['target_id'] ?? '') !== '' && is_numeric($filters['target_id'])) {
            $where[] = 'a.`target_id` = ?';
            $params[] = (string) $filters['target_id'];
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT a.`id` FROM `audit_log` a WHERE %s LIMIT %d) t', $clause, self::SCAN_LIMIT),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT a.*, u.`username` AS `actor_username`
                 FROM `audit_log` a LEFT JOIN `users` u ON u.`id` = a.`actor_id`
                 WHERE %s ORDER BY a.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $meta = $row['meta'] === null ? null : json_decode((string) $row['meta'], true);
            $items[] = [
                'id' => (int) $row['id'],
                'action' => (string) $row['action'],
                'actor_id' => $row['actor_id'] === null ? null : (int) $row['actor_id'],
                'actor_username' => $row['actor_username'] ?? null,
                'actor_role' => $row['actor_role'] ?? null,
                'target_type' => $row['target_type'] ?? null,
                'target_id' => $row['target_id'] ?? null,
                'meta' => is_array($meta) ? $meta : null,
                'ip' => $row['ip'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The state of the cron jobs and the depth of the job queue.
     *
     * @return array<string,mixed>
     */
    public static function cronStatus(): array
    {
        $byStatus = Db::all('SELECT `status`, COUNT(*) AS `total` FROM `job_queue` GROUP BY `status`');
        $statuses = [];
        foreach ($byStatus as $row) {
            $statuses[(string) $row['status']] = (int) $row['total'];
        }

        $byType = Db::all(
            'SELECT `job_type`,
                    COUNT(*) AS `total`,
                    SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS `pending`,
                    SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS `running`,
                    SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS `failed`,
                    MAX(CASE WHEN `status` = ? THEN `updated_at` END) AS `last_run_at`,
                    MAX(CASE WHEN `status` = ? THEN `last_error` END) AS `last_error`
             FROM `job_queue` GROUP BY `job_type` ORDER BY `job_type` ASC LIMIT 50',
            ['pending', 'running', 'failed', 'done', 'failed']
        );

        $jobs = [];
        foreach ($byType as $row) {
            $jobs[] = [
                'job_type' => (string) $row['job_type'],
                'total' => (int) $row['total'],
                'pending' => (int) ($row['pending'] ?? 0),
                'running' => (int) ($row['running'] ?? 0),
                'failed' => (int) ($row['failed'] ?? 0),
                'last_run_at' => $row['last_run_at'] ?? null,
                'last_error' => $row['last_error'] ?? null,
                'status' => (int) ($row['failed'] ?? 0) > 0 ? 'failing' : ((int) ($row['pending'] ?? 0) > 0 ? 'pending' : 'idle'),
            ];
        }

        $oldestPending = Db::val(
            'SELECT MIN(`run_at`) FROM `job_queue` WHERE `status` = ?',
            ['pending'],
            null
        );
        $slowQueries = (int) Db::val(
            'SELECT COUNT(*) FROM (SELECT `id` FROM `slow_queries` WHERE `captured_at` >= ? LIMIT 1000) t',
            [gmdate('Y-m-d H:i:s', time() - 86400)],
            0
        );

        $hostMetrics = Db::all(
            'SELECT `metric`, `value`, `recorded_at` FROM `host_metrics`
             WHERE `id` IN (SELECT MAX(`id`) FROM `host_metrics` GROUP BY `metric`) LIMIT 20'
        );

        return [
            'jobs' => $jobs,
            'queue' => [
                'depth' => (int) array_sum($statuses),
                'by_status' => $statuses,
                'oldest_pending_at' => $oldestPending,
            ],
            'slow_queries_24h' => $slowQueries,
            'host_metrics' => $hostMetrics,
            'checked_at' => Db::now(),
        ];
    }
}
