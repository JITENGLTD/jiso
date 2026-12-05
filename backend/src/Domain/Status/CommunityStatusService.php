<?php
declare(strict_types=1);

namespace App\Domain\Status;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Notifications\NotificationService;
use App\Domain\Rbac\RbacService;

/**
 * Community Statuses.
 *
 * Verified Community, LGA, State Coordinators, Groups and Organizations
 * can publish official status updates visible to members within their
 * jurisdiction.
 *
 * Visibility rules:
 *   - A community-level status is visible to users whose ward matches the
 *     publisher's ward.
 *   - An LGA-level status is visible to users whose LGA matches.
 *   - A state-level status is visible to users whose state matches.
 *   - Coordinators/admins can see statuses at their level or above.
 */
final class CommunityStatusService
{
    /** Publisher types allowed to publish community statuses. */
    public const PUBLISHER_COMMUNITY = 'community';
    public const PUBLISHER_LGA       = 'lga';
    public const PUBLISHER_STATE     = 'state';
    public const PUBLISHER_GROUP     = 'group';
    public const PUBLISHER_ORG       = 'organization';

    /** @var string[] */
    public const PUBLISHER_TYPES = [
        self::PUBLISHER_COMMUNITY,
        self::PUBLISHER_LGA,
        self::PUBLISHER_STATE,
        self::PUBLISHER_GROUP,
        self::PUBLISHER_ORG,
    ];

    /** Jurisdiction levels. */
    public const JURISDICTION_COMMUNITY = 'community';
    public const JURISDICTION_LGA       = 'lga';
    public const JURISDICTION_STATE     = 'state';

    /** @var string[] */
    public const JURISDICTION_LEVELS = [
        self::JURISDICTION_COMMUNITY,
        self::JURISDICTION_LGA,
        self::JURISDICTION_STATE,
    ];

    /** Role keys that can publish community statuses. */
    public const PUBLISHER_ROLES = [
        'community_coordinator',
        'lga_coordinator',
        'state_coordinator',
    ];

    /** Default expiry: 24 hours. */
    public const DEFAULT_EXPIRY_HOURS = 24;

    /* ------------------------------------------------------------------ */
    /* Publish                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Publish a community status update.
     *
     * The caller must hold a coordinator role at the appropriate level,
     * or be an admin/member of a verified group/organization.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function publish(int $userId, array $data): array
    {
        $publisherType = strtolower(trim((string) ($data['publisher_type'] ?? '')));
        if (!in_array($publisherType, self::PUBLISHER_TYPES, true)) {
            throw HttpException::validation(['publisher_type' => 'Invalid publisher type.']);
        }

        $publisherId = isset($data['publisher_id']) ? (int) $data['publisher_id'] : 0;
        if ($publisherId <= 0) {
            throw HttpException::validation(['publisher_id' => 'Publisher ID is required.']);
        }

        $jurisdictionLevel = strtolower(trim((string) ($data['jurisdiction_level'] ?? '')));
        if (!in_array($jurisdictionLevel, self::JURISDICTION_LEVELS, true)) {
            throw HttpException::validation(['jurisdiction_level' => 'Invalid jurisdiction level.']);
        }

        $jurisdictionId = isset($data['jurisdiction_id']) ? (int) $data['jurisdiction_id'] : 0;
        if ($jurisdictionId <= 0) {
            throw HttpException::validation(['jurisdiction_id' => 'Jurisdiction ID is required.']);
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::validation(['title' => 'Title is required.']);
        }
        if (mb_strlen($title) > 160) {
            throw HttpException::validation(['title' => 'Title is too long (max 160 characters).']);
        }

        $body = trim((string) ($data['body'] ?? ''));
        if (mb_strlen($body) > 2000) {
            throw HttpException::validation(['body' => 'Body is too long (max 2000 characters).']);
        }

        // Verify the caller is authorized to publish for this publisher.
        self::assertCanPublish($userId, $publisherType, $publisherId, $jurisdictionLevel, $jurisdictionId);

        $mediaId = isset($data['media_id']) && is_numeric($data['media_id']) ? (int) $data['media_id'] : null;
        if ($mediaId !== null) {
            $exists = Db::exists('media', '`id` = ? AND `deleted_at` IS NULL', [$mediaId]);
            if (!$exists) {
                throw HttpException::validation(['media_id' => 'Media not found.']);
            }
        }

        $expiresAt = self::expiry($data['expires_in_hours'] ?? null);
        $isPinned = self::toBool($data['is_pinned'] ?? false);
        $now = Db::now();

        $statusId = Db::insert('community_statuses', [
            'publisher_type'      => $publisherType,
            'publisher_id'        => $publisherId,
            'title'               => $title,
            'body'                => $body !== '' ? $body : null,
            'media_id'            => $mediaId,
            'jurisdiction_level'  => $jurisdictionLevel,
            'jurisdiction_id'     => $jurisdictionId,
            'expires_at'          => $expiresAt,
            'is_pinned'           => $isPinned ? 1 : 0,
            'is_active'           => 1,
            'created_by'          => $userId,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        Audit::log('community_status.publish', $userId, 'community_status', $statusId, [
            'publisher_type' => $publisherType,
            'publisher_id'   => $publisherId,
            'jurisdiction_level' => $jurisdictionLevel,
            'jurisdiction_id'  => $jurisdictionId,
        ]);

        // Notify users in the jurisdiction.
        self::notifyJurisdictionMembers($jurisdictionLevel, $jurisdictionId, $statusId, $title);

        return self::find($statusId, $userId);
    }

    /**
     * Check that $userId may publish for the given publisher at the given
     * jurisdiction level.
     */
    private static function assertCanPublish(
        int $userId,
        string $publisherType,
        int $publisherId,
        string $jurisdictionLevel,
        int $jurisdictionId
    ): void {
        // Admins and super admins can publish anywhere.
        if (RbacService::hasRole($userId, 'super_admin') || RbacService::hasRole($userId, 'admin')) {
            return;
        }

        $jurisdiction = RbacService::userJurisdiction($userId);
        if ($jurisdiction === null) {
            throw HttpException::forbidden('You have no assigned jurisdiction.');
        }

        switch ($publisherType) {
            case self::PUBLISHER_COMMUNITY:
                // Community coordinator: must be a member of the community unit
                // and the jurisdiction must match their ward.
                if (!RbacService::hasRole($userId, 'community_coordinator')) {
                    throw HttpException::forbidden('Only community coordinators can publish community statuses.');
                }
                if ((int) $jurisdiction['community_unit_id'] !== $publisherId) {
                    throw HttpException::forbidden('You are not a coordinator of this community unit.');
                }
                if ($jurisdictionLevel !== self::JURISDICTION_COMMUNITY || (int) $jurisdiction['ward_id'] !== $jurisdictionId) {
                    throw HttpException::forbidden('Jurisdiction does not match your ward.');
                }
                break;

            case self::PUBLISHER_LGA:
                if (!RbacService::hasRole($userId, 'lga_coordinator')) {
                    throw HttpException::forbidden('Only LGA coordinators can publish LGA statuses.');
                }
                if ((int) $jurisdiction['lga_id'] !== $publisherId) {
                    throw HttpException::forbidden('You are not a coordinator of this LGA.');
                }
                if ($jurisdictionLevel !== self::JURISDICTION_LGA || (int) $jurisdiction['lga_id'] !== $jurisdictionId) {
                    throw HttpException::forbidden('Jurisdiction does not match your LGA.');
                }
                break;

            case self::PUBLISHER_STATE:
                if (!RbacService::hasRole($userId, 'state_coordinator')) {
                    throw HttpException::forbidden('Only state coordinators can publish state statuses.');
                }
                if ((int) $jurisdiction['state_id'] !== $publisherId) {
                    throw HttpException::forbidden('You are not a coordinator of this state.');
                }
                if ($jurisdictionLevel !== self::JURISDICTION_STATE || (int) $jurisdiction['state_id'] !== $jurisdictionId) {
                    throw HttpException::forbidden('Jurisdiction does not match your state.');
                }
                break;

            case self::PUBLISHER_GROUP:
                $member = Db::one(
                    'SELECT 1 AS `ok` FROM `group_members`
                     WHERE `group_id` = ? AND `user_id` = ? AND `status` = ? LIMIT 1',
                    [$publisherId, $userId, 'active']
                );
                if ($member === null) {
                    throw HttpException::forbidden('You are not a member of this group.');
                }
                break;

            case self::PUBLISHER_ORG:
                $member = Db::one(
                    'SELECT `role` FROM `organization_members`
                     WHERE `organization_id` = ? AND `user_id` = ? AND `left_at` IS NULL LIMIT 1',
                    [$publisherId, $userId]
                );
                if ($member === null) {
                    throw HttpException::forbidden('You are not a member of this organization.');
                }
                // Only org admins can publish.
                if ((string) ($member['role'] ?? '') !== 'admin') {
                    throw HttpException::forbidden('Only organization admins can publish.');
                }
                // Verify organization is verified.
                $org = Db::one('SELECT `verified` FROM `organizations` WHERE `id` = ? LIMIT 1', [$publisherId]);
                if ($org === null || (int) $org['verified'] !== 1) {
                    throw HttpException::forbidden('Organization is not verified.');
                }
                break;

            default:
                throw HttpException::validation(['publisher_type' => 'Invalid publisher type.']);
        }
    }

    /**
     * The publisher types the caller may use.
     *
     * A member who is not a coordinator may not publish as one, so the
     * form only offers the kinds that really belong to the caller.
     *
     * @return array<int,string>
     */
    public static function allowedPublisherTypes(int $userId): array
    {
        $allowed = [];

        // Admins and super admins may publish for every publisher.
        if (RbacService::hasRole($userId, 'super_admin') || RbacService::hasRole($userId, 'admin')) {
            return self::PUBLISHER_TYPES;
        }

        if (RbacService::hasRole($userId, 'community_coordinator')) {
            $allowed[] = self::PUBLISHER_COMMUNITY;
        }
        if (RbacService::hasRole($userId, 'lga_coordinator')) {
            $allowed[] = self::PUBLISHER_LGA;
        }
        if (RbacService::hasRole($userId, 'state_coordinator')) {
            $allowed[] = self::PUBLISHER_STATE;
        }

        // A member of a group may publish for that group.
        $groupCount = (int) Db::val(
            'SELECT COUNT(*) FROM `group_members` WHERE `user_id` = ? AND `status` = ?',
            [$userId, 'active'],
            0
        );
        if ($groupCount > 0) {
            $allowed[] = self::PUBLISHER_GROUP;
        }

        // An administrator of a verified organisation may publish for it.
        $orgCount = (int) Db::val(
            'SELECT COUNT(*) FROM `organization_members` om
             INNER JOIN `organizations` o ON o.`id` = om.`organization_id`
             WHERE om.`user_id` = ? AND om.`left_at` IS NULL AND om.`role` = ? AND o.`verified` = 1',
            [$userId, 'admin'],
            0
        );
        if ($orgCount > 0) {
            $allowed[] = self::PUBLISHER_ORG;
        }

        return $allowed;
    }

    /* ------------------------------------------------------------------ */
    /* List                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Get community statuses visible to a viewer within their jurisdiction.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function listForViewer(int $viewerId, int $limit, int $offset): array
    {
        $jurisdiction = RbacService::userJurisdiction($viewerId);
        $now = Db::now();

        $where = [
            'cs.`is_active` = 1',
            'cs.`deleted_at` IS NULL',
            '(cs.`expires_at` IS NULL OR cs.`expires_at` > ?)',
        ];
        $params = [$now];

        if ($jurisdiction !== null) {
            // Viewer sees statuses at their jurisdiction level or above.
            $where[] = '(' .
                '(cs.`jurisdiction_level` = ? AND cs.`jurisdiction_id` = ?)' .   // community: their ward
                ' OR (cs.`jurisdiction_level` = ? AND cs.`jurisdiction_id` = ?)' . // lga: their lga
                ' OR (cs.`jurisdiction_level` = ? AND cs.`jurisdiction_id` = ?)' . // state: their state
                ')';
            $params = array_merge($params, [
                self::JURISDICTION_COMMUNITY, (int) $jurisdiction['ward_id'],
                self::JURISDICTION_LGA,       (int) $jurisdiction['lga_id'],
                self::JURISDICTION_STATE,     (int) $jurisdiction['state_id'],
            ]);
        }

        $sql = 'SELECT cs.*, u2.`username` AS `creator_username`,
                       p.`display_name` AS `creator_name`,
                       m.`storage_path` AS `media_path`, m.`thumb_path` AS `media_thumb`, m.`mime_type` AS `media_mime`
                FROM `community_statuses` cs
                JOIN `users` u2 ON u2.`id` = cs.`created_by`
                LEFT JOIN `profiles` p ON p.`user_id` = cs.`created_by`
                LEFT JOIN `media` m ON m.`id` = cs.`media_id`
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY cs.`is_pinned` DESC, cs.`created_at` DESC
                LIMIT ? OFFSET ?';

        $params[] = $limit;
        $params[] = $offset;

        $rows = Db::all($sql, $params);

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row, $viewerId);
        }

        $total = count($items);

        return ['items' => array_slice($items, $offset, $limit), 'total' => $total];
    }

    /**
     * Get community statuses for a specific publisher (e.g. a community unit's
     * own statuses, an org's statuses).
     */
    public static function listForPublisher(string $publisherType, int $publisherId, int $viewerId, int $limit, int $offset): array
    {
        if (!in_array($publisherType, self::PUBLISHER_TYPES, true)) {
            throw HttpException::validation(['publisher_type' => 'Invalid publisher type.']);
        }

        $now = Db::now();
        $rows = Db::all(
            'SELECT cs.*, u.`username` AS `creator_username`,
                       p.`display_name` AS `creator_name`,
                       m.`storage_path` AS `media_path`, m.`thumb_path` AS `media_thumb`, m.`mime_type` AS `media_mime`
             FROM `community_statuses` cs
             JOIN `users` u ON u.`id` = cs.`created_by`
             LEFT JOIN `profiles` p ON p.`user_id` = cs.`created_by`
             LEFT JOIN `media` m ON m.`id` = cs.`media_id`
             WHERE cs.`publisher_type` = ?
               AND cs.`publisher_id` = ?
               AND cs.`is_active` = 1
               AND cs.`deleted_at` IS NULL
               AND (cs.`expires_at` IS NULL OR cs.`expires_at` > ?)
             ORDER BY cs.`is_pinned` DESC, cs.`created_at` DESC
             LIMIT ? OFFSET ?',
            [$publisherType, $publisherId, $now, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::shape($row, $viewerId);
        }

        return ['items' => $items, 'total' => count($items)];
    }

    /* ------------------------------------------------------------------ */
    /* Find / View                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Find a single community status by ID (with visibility check).
     */
    public static function find(int $statusId, int $viewerId): ?array
    {
        $row = Db::one(
            'SELECT cs.*, u.`username` AS `creator_username`,
                   p.`display_name` AS `creator_name`,
                   m.`storage_path` AS `media_path`, m.`thumb_path` AS `media_thumb`, m.`mime_type` AS `media_mime`
            FROM `community_statuses` cs
            JOIN `users` u ON u.`id` = cs.`created_by`
            LEFT JOIN `profiles` p ON p.`user_id` = cs.`created_by`
            LEFT JOIN `media` m ON m.`id` = cs.`media_id`
            WHERE cs.`id` = ? AND cs.`deleted_at` IS NULL LIMIT 1',
            [$statusId]
        );

        if ($row === null) {
            return null;
        }

        $now = Db::now();
        if ((string) ($row['expires_at'] ?? '') !== '' && strtotime((string) $row['expires_at']) <= time()) {
            return null;
        }
        if ((int) ($row['is_active'] ?? 0) !== 1) {
            return null;
        }

        // Visibility check.
        $jurisdiction = RbacService::userJurisdiction($viewerId);
        if (!self::isVisible((array) $row, $jurisdiction, $viewerId)) {
            return null;
        }

        return self::shape($row, $viewerId);
    }

    /**
     * Record that a viewer saw a community status.
     */
    public static function recordView(int $statusId, int $viewerId): array
    {
        $status = Db::one('SELECT `id` FROM `community_statuses` WHERE `id` = ? LIMIT 1', [$statusId]);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $exists = Db::exists('community_status_views', '`status_id` = ? AND `viewer_id` = ?', [$statusId, $viewerId]);
        if (!$exists) {
            Db::insert('community_status_views', [
                'status_id'  => $statusId,
                'viewer_id'  => $viewerId,
                'viewed_at'  => Db::now(),
            ]);
        }

        $viewCount = (int) Db::val('SELECT COUNT(*) FROM `community_status_views` WHERE `status_id` = ?', [$statusId], 0);

        return ['viewed' => true, 'view_count' => $viewCount];
    }

    /**
     * Get the view count of a community status.
     */
    public static function viewCount(int $statusId): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM `community_status_views` WHERE `status_id` = ?', [$statusId], 0);
    }

    /* ------------------------------------------------------------------ */
    /* Delete / Deactivate                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Deactivate a community status (publisher or admin only).
     */
    public static function deactivate(int $statusId, int $actorId): void
    {
        $status = Db::one('SELECT * FROM `community_statuses` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$statusId]);
        if ($status === null) {
            throw HttpException::notFound('Status not found.');
        }

        $can = (int) ($status['created_by'] ?? 0) === $actorId
            || RbacService::hasRole($actorId, 'super_admin')
            || RbacService::hasRole($actorId, 'admin');
        if (!$can) {
            throw HttpException::forbidden('You can only deactivate statuses you created.');
        }

        Db::update('community_statuses', ['is_active' => 0, 'updated_at' => Db::now()], '`id` = ?', [$statusId]);

        Audit::log('community_status.deactivate', $actorId, 'community_status', $statusId);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Whether a status is visible to a viewer given their jurisdiction.
     */
    private static function isVisible(array $status, ?array $jurisdiction, int $viewerId): bool
    {
        // The creator can always see their own status.
        if ((int) ($status['created_by'] ?? 0) === $viewerId) {
            return true;
        }

        // Admins see everything.
        if ($jurisdiction !== null && (RbacService::hasRole($viewerId, 'super_admin') || RbacService::hasRole($viewerId, 'admin'))) {
            return true;
        }

        if ($jurisdiction === null) {
            return false;
        }

        $level = (string) ($status['jurisdiction_level'] ?? '');
        $id = (int) ($status['jurisdiction_id'] ?? 0);

        switch ($level) {
            case self::JURISDICTION_COMMUNITY:
                // Community status: visible if viewer's ward matches.
                return (int) $jurisdiction['ward_id'] === $id;
            case self::JURISDICTION_LGA:
                // LGA status: visible if viewer's LGA matches.
                return (int) $jurisdiction['lga_id'] === $id;
            case self::JURISDICTION_STATE:
                // State status: visible if viewer's state matches.
                return (int) $jurisdiction['state_id'] === $id;
            default:
                return false;
        }
    }

    /**
     * Expiry timestamp.
     */
    public static function expiry(?int $hours = null): string
    {
        $h = max(1, $hours ?? self::DEFAULT_EXPIRY_HOURS);
        return gmdate('Y-m-d H:i:s', time() + $h * 3600);
    }

    /**
     * Notify members of a jurisdiction about a new community status.
     */
    private static function notifyJurisdictionMembers(string $level, int $id, int $statusId, string $title): void
    {
        $userIds = [];

        switch ($level) {
            case self::JURISDICTION_COMMUNITY:
                $rows = Db::all(
                    'SELECT uj.`user_id` FROM `user_jurisdictions` uj
                     WHERE uj.`ward_id` = ? AND uj.`is_current` = 1',
                    [$id]
                );
                break;
            case self::JURISDICTION_LGA:
                $rows = Db::all(
                    'SELECT uj.`user_id` FROM `user_jurisdictions` uj
                     WHERE uj.`lga_id` = ? AND uj.`is_current` = 1',
                    [$id]
                );
                break;
            case self::JURISDICTION_STATE:
                $rows = Db::all(
                    'SELECT uj.`user_id` FROM `user_jurisdictions` uj
                     WHERE uj.`state_id` = ? AND uj.`is_current` = 1',
                    [$id]
                );
                break;
            default:
                $rows = [];
        }

        foreach ($rows as $row) {
            $userIds[] = (int) $row['user_id'];
        }

        if ($userIds === []) {
            return;
        }

        NotificationService::notify(
            $userIds,
            NotificationService::TYPE_NEW_STATUS,
            'New community status',
            $title,
            ['status_id' => $statusId, 'type' => 'community_status']
        );
    }

    /**
     * The public shape of a community status row.
     */
    public static function shape(array $row, int $viewerId): array
    {
        $isOwner = (int) ($row['created_by'] ?? 0) === $viewerId;
        return [
            'id'                 => (int) ($row['id'] ?? 0),
            'publisher_type'     => (string) ($row['publisher_type'] ?? ''),
            'publisher_id'       => (int) ($row['publisher_id'] ?? 0),
            'title'              => (string) ($row['title'] ?? ''),
            'body'               => $row['body'] ?? null,
            'media_id'           => isset($row['media_id']) && $row['media_id'] !== null ? (int) $row['media_id'] : null,
            'media_path'         => $row['media_path'] ?? null,
            'media_thumb'        => $row['media_thumb'] ?? null,
            'media_mime'         => $row['media_mime'] ?? null,
            'jurisdiction_level' => (string) ($row['jurisdiction_level'] ?? ''),
            'jurisdiction_id'    => (int) ($row['jurisdiction_id'] ?? 0),
            'expires_at'         => (string) ($row['expires_at'] ?? ''),
            'is_pinned'          => (bool) ($row['is_pinned'] ?? false),
            'is_active'          => (bool) ($row['is_active'] ?? false),
            'created_by'         => (int) ($row['created_by'] ?? 0),
            'creator_username'   => $row['creator_username'] ?? null,
            'creator_name'       => $row['creator_name'] ?? null,
            'created_at'         => (string) ($row['created_at'] ?? ''),
            'updated_at'         => (string) ($row['updated_at'] ?? ''),
            'view_count'         => isset($row['view_count']) ? (int) $row['view_count'] : null,
            'is_owner'           => $isOwner,
        ];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value !== 0;
        }
        $s = strtolower(trim((string) $value));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }
}
