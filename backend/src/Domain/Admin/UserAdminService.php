<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Administrative account management.
 *
 * Everything an administrator may do to an account that is not content
 * moderation lives here: searching, reading the full detail, changing the
 * status or the role and soft deleting an account.
 *
 * Moderators may look at accounts and warn their owners, but only a
 * super administrator may suspend, ban, delete or re-role an account - the
 * controller enforces that with its permission map.
 */
final class UserAdminService
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_BANNED = 'banned';

    public const ROLE_USER = 'user';
    public const ROLE_MODERATOR = 'moderator';
    public const ROLE_SUPER_ADMIN = 'super_admin';

    /** @var string[] */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_BANNED];

    /** @var string[] */
    public const ROLES = [self::ROLE_USER, self::ROLE_MODERATOR, self::ROLE_SUPER_ADMIN];

    /**
     * Flags revoked by the "restrict" moderation action. They are cleared
     * again when the account is reinstated so a restriction never becomes a
     * silent permanent penalty.
     */
    public const RESTRICTED_FLAGS = ['feed.posts', 'feed.comments', 'broadcast.create'];

    /**
     * Hard ceiling on the rows an administrative scan may look at. Shared
     * hosting has small databases and the admin panel must never lock it up.
     */
    private const SCAN_LIMIT = 20000;

    /**
     * Paginated user search.
     *
     * @param array{q?:string,status?:string,role?:string} $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function search(array $filters, int $limit, int $offset): array
    {
        $where = ['u.`deleted_at` IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            // Strip the SQL wildcards so a search term can never become a
            // table scan on the user's behalf.
            $needle = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(u.`email` LIKE ? OR u.`username` LIKE ? OR u.`phone` LIKE ? OR p.`display_name` LIKE ?)';
            array_push($params, $needle, $needle, $needle, $needle);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                throw HttpException::validation(['status' => 'Unknown account status.']);
            }
            $where[] = 'u.`status` = ?';
            $params[] = $status;
        }

        $role = trim((string) ($filters['role'] ?? ''));
        if ($role !== '') {
            if (!in_array($role, self::ROLES, true)) {
                throw HttpException::validation(['role' => 'Unknown role.']);
            }
            $where[] = 'u.`role` = ?';
            $params[] = $role;
        }

        $clause = implode(' AND ', $where);

        $total = (int) Db::val(
            sprintf(
                'SELECT COUNT(*) FROM (SELECT u.`id` FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id` WHERE %s LIMIT %d) t',
                $clause,
                self::SCAN_LIMIT
            ),
            $params,
            0
        );

        $rows = Db::all(
            sprintf(
                'SELECT u.`id`, u.`email`, u.`phone`, u.`username`, u.`role`, u.`status`, u.`created_at`, u.`last_seen_at`,
                        u.`deleted_at`, u.`token_version`, u.`referrer_id`, u.`referral_code`,
                        p.`display_name`, p.`avatar_path`, p.`locale`,
                        (SELECT w.`balance_units` FROM `wallets` w WHERE w.`user_id` = u.`id` LIMIT 1) AS `balance_units`
                 FROM `users` u
                 LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
                 WHERE %s
                 ORDER BY u.`id` DESC
                 LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The full administrator view of one account.
     *
     * @return array<string,mixed>
     */
    public static function detail(int $userId): array
    {
        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        if ($user === null) {
            throw HttpException::notFound('No such account.');
        }

        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $wallet = Db::one('SELECT * FROM `wallets` WHERE `user_id` = ? LIMIT 1', [$userId]);

        return [
            'user' => self::shape($user, true),
            'profile' => $profile === null ? null : [
                'display_name' => (string) ($profile['display_name'] ?? ''),
                'about' => (string) ($profile['about'] ?? ''),
                'avatar_path' => $profile['avatar_path'] ?? null,
                'locale' => (string) ($profile['locale'] ?? 'en'),
                'data_saver' => (bool) ($profile['data_saver'] ?? false),
                'push_enabled' => (bool) ($profile['push_enabled'] ?? true),
                'last_seen_visibility' => (string) ($profile['last_seen_visibility'] ?? 'contacts'),
                'profile_photo_visibility' => (string) ($profile['profile_photo_visibility'] ?? 'everyone'),
                'status_visibility' => (string) ($profile['status_visibility'] ?? 'contacts'),
                'group_add_permission' => (string) ($profile['group_add_permission'] ?? 'contacts'),
                'created_at' => $profile['created_at'] ?? null,
            ],
            'wallet' => $wallet === null ? null : [
                'balance_units' => (int) ($wallet['balance_units'] ?? 0),
                'lifetime_earned_units' => (int) ($wallet['lifetime_earned_units'] ?? 0),
                'lifetime_spent_units' => (int) ($wallet['lifetime_spent_units'] ?? 0),
                'is_frozen' => (bool) ($wallet['is_frozen'] ?? false),
                'frozen_reason' => $wallet['frozen_reason'] ?? null,
            ],
            'feature_overrides' => self::overrides($userId),
            'flag_resolutions' => self::resolvedFlags($userId),
            'recent_activity' => self::recentActivity($userId),
            'sessions' => self::sessions($userId),
            'reports_against' => (int) Db::val(
                'SELECT COUNT(*) FROM `reports` WHERE `reported_user_id` = ? AND `status` IN (?, ?)',
                [$userId, 'open', 'in_review'],
                0
            ),
            'reports_made' => (int) Db::val('SELECT COUNT(*) FROM `reports` WHERE `reporter_id` = ?', [$userId], 0),
        ];
    }

    /**
     * The per-user feature overrides of one account.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function overrides(int $userId): array
    {
        $rows = Db::all(
            'SELECT o.`id`, o.`mode`, o.`value`, o.`updated_at`, f.`flag_key`, f.`label`
             FROM `user_feature_overrides` o
             JOIN `feature_flags` f ON f.`id` = o.`flag_id`
             WHERE o.`user_id` = ?
             ORDER BY f.`flag_key` ASC',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'flag_key' => (string) $row['flag_key'],
                'label' => (string) ($row['label'] ?? ''),
                'mode' => (string) $row['mode'],
                'value' => $row['value'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * The effective feature flags of one account (global mode + overrides).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function resolvedFlags(int $userId): array
    {
        $out = [];
        foreach (Settings::allFlags() as $key => $flag) {
            $resolved = Settings::resolveFlag($key, $userId);
            $out[] = [
                'key' => $key,
                'label' => (string) ($flag['label'] ?? $key),
                'mode' => $resolved['mode'],
                'enabled' => $resolved['enabled'],
                'source' => $resolved['source'],
                'value' => $resolved['value'],
            ];
        }
        return $out;
    }

    /**
     * Suspend, ban or reinstate an account and revoke its sessions.
     *
     * @return array<string,mixed>
     */
    public static function updateStatus(int $userId, string $status, int $actorId, string $note = ''): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Status must be active, suspended or banned.']);
        }

        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        if ($user === null) {
            throw HttpException::notFound('No such account.');
        }
        if ((int) $user['id'] === $actorId && $status !== self::STATUS_ACTIVE) {
            throw HttpException::badRequest('You cannot suspend or ban your own account.');
        }
        if ((string) ($user['role'] ?? '') === self::ROLE_SUPER_ADMIN && $actorId !== $userId) {
            // A super administrator may only be demoted by another one.
            if ($status !== self::STATUS_ACTIVE) {
                throw HttpException::forbidden('Another super administrator has to do that.');
            }
        }

        $previous = (string) ($user['status'] ?? self::STATUS_ACTIVE);
        if ($previous === $status) {
            return ['id' => $userId, 'status' => $status, 'changed' => false];
        }

        $data = [
            'status' => $status,
            'updated_at' => Db::now(),
        ];
        if ($status === self::STATUS_ACTIVE) {
            // Reinstating clears the lockout counters.
            $data['failed_attempts'] = 0;
            $data['locked_until'] = null;
        }

        Db::update('users', $data, '`id` = ?', [$userId]);

        $revoked = 0;
        if ($status !== self::STATUS_ACTIVE) {
            $revoked = self::revokeSessions($userId, 'admin_' . $status);
        } else {
            // A reinstated account gets its restricted features back.
            foreach (self::RESTRICTED_FLAGS as $flagKey) {
                try {
                    Settings::clearUserOverride($userId, $flagKey, $actorId);
                } catch (\Throwable) {
                    // The flag may not exist - that is not an error.
                }
            }
        }

        Audit::log(
            'admin.user_status_changed',
            $actorId,
            'user',
            $userId,
            [
                'actor_role' => Auth::role(),
                'from' => $previous,
                'to' => $status,
                'note' => $note,
                'sessions_revoked' => $revoked,
            ]
        );

        self::notify(
            $userId,
            $status === self::STATUS_ACTIVE ? 'Account reinstated' : 'Account ' . $status,
            $note !== '' ? $note : self::statusMessage($status),
            ['status' => $status]
        );

        return ['id' => $userId, 'status' => $status, 'previous_status' => $previous, 'changed' => true, 'sessions_revoked' => $revoked];
    }

    /**
     * Change the role of an account.
     *
     * @return array<string,mixed>
     */
    public static function updateRole(int $userId, string $role, int $actorId, string $note = ''): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw HttpException::validation(['role' => 'Role must be user, moderator or super_admin.']);
        }
        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        if ($user === null) {
            throw HttpException::notFound('No such account.');
        }
        if ((int) $user['id'] === $actorId) {
            throw HttpException::badRequest('You cannot change your own role.');
        }
        $previous = (string) ($user['role'] ?? self::ROLE_USER);
        if ($previous === $role) {
            return ['id' => $userId, 'role' => $role, 'changed' => false];
        }

        Db::update('users', ['role' => $role, 'updated_at' => Db::now()], '`id` = ?', [$userId]);
        // A role change must not leave an old session with the old powers.
        self::revokeSessions($userId, 'role_changed');

        Audit::log('admin.user_role_changed', $actorId, 'user', $userId, [
            'actor_role' => Auth::role(),
            'from' => $previous,
            'to' => $role,
            'note' => $note,
        ]);

        self::notify($userId, 'Your account role changed', $note !== '' ? $note : 'Your role is now ' . $role . '.', ['role' => $role]);

        return ['id' => $userId, 'role' => $role, 'previous_role' => $previous, 'changed' => true];
    }

    /**
     * Soft delete an account: the rows stay for the audit trail but the
     * account can no longer sign in.
     *
     * @return array<string,mixed>
     */
    public static function softDelete(int $userId, int $actorId, string $note = ''): array
    {
        $user = Db::one('SELECT * FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$userId]);
        if ($user === null) {
            throw HttpException::notFound('No such account.');
        }
        if ((int) $user['id'] === $actorId) {
            throw HttpException::badRequest('You cannot delete your own account.');
        }

        $now = Db::now();
        Db::update('users', [
            'deleted_at' => $now,
            'status' => self::STATUS_BANNED,
            'updated_at' => $now,
        ], '`id` = ?', [$userId]);
        self::revokeSessions($userId, 'account_deleted');

        Audit::log('admin.user_deleted', $actorId, 'user', $userId, [
            'actor_role' => Auth::role(),
            'note' => $note,
            'email' => $user['email'] ?? null,
        ]);

        return ['id' => $userId, 'deleted' => true, 'deleted_at' => $now];
    }

    /**
     * Revoke every session of an account.
     *
     * Only the sessions are revoked on purpose: the access tokens carry the
     * session id and every request checks it, so a revoked session kills the
     * token as well. The token version column is deliberately left alone -
     * the framework issues new tokens with the version of the account it
     * just read, so bumping it would lock the account out for good instead
     * of for the length of the suspension.
     */
    public static function revokeSessions(int $userId, string $reason = 'admin_revoked'): int
    {
        return Db::update(
            'sessions',
            ['revoked_at' => Db::now(), 'revoked_reason' => substr($reason, 0, 64)],
            '`user_id` = ? AND `revoked_at` IS NULL',
            [$userId]
        );
    }

    /**
     * The sessions of an account (newest first).
     *
     * @return array<int,array<string,mixed>>
     */
    private static function sessions(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `device_id`, `device_name`, `ip`, `created_at`, `last_used_at`, `expires_at`, `revoked_at`, `revoked_reason`
             FROM `sessions` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT 20',
            [$userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'device_id' => (string) ($row['device_id'] ?? ''),
                'device_name' => (string) ($row['device_name'] ?? ''),
                'ip' => $row['ip'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'last_used_at' => $row['last_used_at'] ?? null,
                'expires_at' => $row['expires_at'] ?? null,
                'revoked_at' => $row['revoked_at'] ?? null,
                'revoked_reason' => $row['revoked_reason'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * A small activity trail for the account detail screen.
     *
     * @return array<string,mixed>
     */
    private static function recentActivity(int $userId): array
    {
        $messages = Db::all(
            'SELECT `id`, `conversation_id`, `type`, `created_at` FROM `messages`
             WHERE `sender_id` = ? ORDER BY `id` DESC LIMIT 10',
            [$userId]
        );
        $posts = Db::all(
            'SELECT `id`, `visibility`, `created_at`, `deleted_at` FROM `posts`
             WHERE `author_id` = ? ORDER BY `id` DESC LIMIT 10',
            [$userId]
        );
        $reports = Db::all(
            'SELECT `id`, `target_type`, `target_id`, `status`, `created_at` FROM `reports`
             WHERE `reporter_id` = ? OR `reported_user_id` = ? ORDER BY `id` DESC LIMIT 10',
            [$userId, $userId]
        );
        $payments = Db::all(
            'SELECT `id`, `coins`, `amount_minor`, `currency`, `status`, `created_at` FROM `payments`
             WHERE `user_id` = ? ORDER BY `id` DESC LIMIT 10',
            [$userId]
        );

        return [
            'messages' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'],
                'conversation_id' => (int) $r['conversation_id'],
                'type' => (string) $r['type'],
                'created_at' => $r['created_at'] ?? null,
            ], $messages),
            'posts' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'],
                'visibility' => (string) $r['visibility'],
                'created_at' => $r['created_at'] ?? null,
                'deleted' => $r['deleted_at'] !== null,
            ], $posts),
            'reports' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'],
                'target_type' => (string) $r['target_type'],
                'target_id' => (int) $r['target_id'],
                'status' => (string) $r['status'],
                'created_at' => $r['created_at'] ?? null,
            ], $reports),
            'payments' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'],
                'coins' => (int) $r['coins'],
                'amount_minor' => (int) $r['amount_minor'],
                'currency' => (string) $r['currency'],
                'status' => (string) $r['status'],
                'created_at' => $r['created_at'] ?? null,
            ], $payments),
        ];
    }

    /**
     * Write an in-app notification (used to tell an account owner what an
     * administrator did to their account).
     */
    public static function notify(int $userId, string $title, string $body, array $data = []): int
    {
        return Db::insert('notifications', [
            'user_id' => $userId,
            'type' => 'account',
            'title' => mb_substr($title, 0, 120),
            'body' => mb_substr($body, 0, 1000),
            'data' => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => Db::now(),
        ]);
    }

    private static function statusMessage(string $status): string
    {
        return match ($status) {
            self::STATUS_SUSPENDED => 'Your account has been suspended. You can still read your data but you cannot post, message or spend coins.',
            self::STATUS_BANNED => 'Your account has been banned. Contact support if you think this is a mistake.',
            default => 'Your account is active again.',
        };
    }

    /**
     * Shape a user row for the admin panel (never leaks the password hash).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shape(array $row, bool $full = false): array
    {
        $out = [
            'id' => (int) ($row['id'] ?? 0),
            'email' => $row['email'] ?? null,
            'phone' => $row['phone'] ?? null,
            'username' => $row['username'] ?? null,
            'display_name' => $row['display_name'] ?? null,
            'role' => (string) ($row['role'] ?? self::ROLE_USER),
            'status' => (string) ($row['status'] ?? self::STATUS_ACTIVE),
            'avatar_path' => $row['avatar_path'] ?? null,
            'locale' => $row['locale'] ?? null,
            'balance_units' => (int) ($row['balance_units'] ?? 0),
            'referrer_id' => $row['referrer_id'] === null ? null : (int) $row['referrer_id'],
            'referral_code' => $row['referral_code'] ?? null,
            'email_verified' => ($row['email_verified_at'] ?? null) !== null,
            'phone_verified' => ($row['phone_verified_at'] ?? null) !== null,
            'created_at' => $row['created_at'] ?? null,
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'deleted_at' => $row['deleted_at'] ?? null,
        ];

        if ($full) {
            $out['token_version'] = (int) ($row['token_version'] ?? 1);
            $out['failed_attempts'] = (int) ($row['failed_attempts'] ?? 0);
            $out['locked_until'] = $row['locked_until'] ?? null;
            $out['updated_at'] = $row['updated_at'] ?? null;
        }

        return $out;
    }
}
