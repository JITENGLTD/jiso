<?php
declare(strict_types=1);

namespace App\Domain\Chat;

use App\Core\Db;
use App\Core\HttpException;

/**
 * User privacy settings: granular controls over who can see last seen,
 * profile photo, status, about, who can add to groups, who can message,
 * read receipts, etc.
 */
final class UserPrivacySettingsService
{
    public const VISIBILITY_EVERYONE = 'everyone';
    public const VISIBILITY_CONTACTS = 'contacts';
    public const VISIBILITY_NOBODY   = 'nobody';

    /** @var string[] */
    public const VISIBILITIES = [
        self::VISIBILITY_EVERYONE,
        self::VISIBILITY_CONTACTS,
        self::VISIBILITY_NOBODY,
    ];

    /** All setting keys. */
    public const KEY_LAST_SEEN           = 'last_seen_visibility';
    public const KEY_PROFILE_PHOTO       = 'profile_photo_visibility';
    public const KEY_STATUS              = 'status_visibility';
    public const KEY_ABOUT               = 'about_visibility';
    public const KEY_GROUP_ADD           = 'group_add_permission';
    public const KEY_READ_RECEIPTS       = 'read_receipts_enabled';
    public const KEY_STATUS_READ_RECEIPTS = 'status_read_receipts_enabled';
    public const KEY_WHO_CAN_MESSAGE     = 'who_can_message_me';

    /**
     * Get all privacy settings for a user, with defaults.
     *
     * @return array<string,mixed>
     */
    public static function get(int $userId): array
    {
        $row = Db::one(
            'SELECT * FROM `user_privacy_settings` WHERE `user_id` = ? LIMIT 1',
            [$userId]
        );

        if ($row === null) {
            return self::defaults($userId);
        }

        return [
            'user_id'                   => $userId,
            'last_seen_visibility'      => (string) ($row['last_seen_visibility'] ?? self::VISIBILITY_CONTACTS),
            'profile_photo_visibility'  => (string) ($row['profile_photo_visibility'] ?? self::VISIBILITY_EVERYONE),
            'status_visibility'         => (string) ($row['status_visibility'] ?? self::VISIBILITY_CONTACTS),
            'about_visibility'          => (string) ($row['about_visibility'] ?? self::VISIBILITY_CONTACTS),
            'group_add_permission'      => (string) ($row['group_add_permission'] ?? self::VISIBILITY_CONTACTS),
            'read_receipts_enabled'     => (bool) ($row['read_receipts_enabled'] ?? true),
            'status_read_receipts_enabled' => (bool) ($row['status_read_receipts_enabled'] ?? true),
            'who_can_message_me'        => (string) ($row['who_can_message_me'] ?? self::VISIBILITY_EVERYONE),
            'updated_at'                => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * Get defaults (when no row exists yet).
     */
    public static function defaults(int $userId): array
    {
        return [
            'user_id'                   => $userId,
            'last_seen_visibility'      => self::VISIBILITY_CONTACTS,
            'profile_photo_visibility'  => self::VISIBILITY_EVERYONE,
            'status_visibility'         => self::VISIBILITY_CONTACTS,
            'about_visibility'          => self::VISIBILITY_CONTACTS,
            'group_add_permission'      => self::VISIBILITY_CONTACTS,
            'read_receipts_enabled'     => true,
            'status_read_receipts_enabled' => true,
            'who_can_message_me'        => self::VISIBILITY_EVERYONE,
            'updated_at'                => '',
        ];
    }

    /**
     * Update one or more privacy settings for a user.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed> the updated settings
     */
    public static function update(int $userId, array $changes): array
    {
        $allowed = [
            self::KEY_LAST_SEEN,
            self::KEY_PROFILE_PHOTO,
            self::KEY_STATUS,
            self::KEY_ABOUT,
            self::KEY_GROUP_ADD,
            self::KEY_READ_RECEIPTS,
            self::KEY_STATUS_READ_RECEIPTS,
            self::KEY_WHO_CAN_MESSAGE,
        ];

        $data = [];
        $now = Db::now();
        foreach ($changes as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            if (in_array($key, [self::KEY_READ_RECEIPTS, self::KEY_STATUS_READ_RECEIPTS], true)) {
                $data[$key] = $this->toBool($value) ? 1 : 0;
            } else {
                $v = strtolower(trim((string) $value));
                if (!in_array($v, self::VISIBILITIES, true) && $key !== self::KEY_WHO_CAN_MESSAGE) {
                    continue;
                }
                if ($key === self::KEY_WHO_CAN_MESSAGE && !in_array($v, self::VISIBILITIES, true)) {
                    continue;
                }
                $data[$key] = $v;
            }
        }

        if ($data === []) {
            throw HttpException::validation(['body' => 'No valid privacy settings to update.']);
        }

        $data['updated_at'] = $now;

        $existing = Db::one('SELECT `user_id` FROM `user_privacy_settings` WHERE `user_id` = ? LIMIT 1', [$userId]);
        if ($existing === null) {
            $data['user_id'] = $userId;
            $data['created_at'] = $now;
            Db::insert('user_privacy_settings', $data);
        } else {
            Db::update('user_privacy_settings', $data, '`user_id` = ?', [$userId]);
        }

        return self::get($userId);
    }

    /**
     * Whether $viewer may see $target's last seen.
     */
    public static function maySeeLastSeen(int $targetUserId, int $viewerId): bool
    {
        if ($targetUserId === $viewerId) {
            return true;
        }
        $settings = self::get($targetUserId);
        $visibility = (string) ($settings['last_seen_visibility'] ?? self::VISIBILITY_CONTACTS);
        return self::checkVisibility($visibility, $targetUserId, $viewerId);
    }

    /**
     * Whether $viewer may see $target's profile photo.
     */
    public static function maySeeProfilePhoto(int $targetUserId, int $viewerId): bool
    {
        if ($targetUserId === $viewerId) {
            return true;
        }
        $settings = self::get($targetUserId);
        $visibility = (string) ($settings['profile_photo_visibility'] ?? self::VISIBILITY_EVERYONE);
        return self::checkVisibility($visibility, $targetUserId, $viewerId);
    }

    /**
     * Whether $viewer may see $target's status.
     */
    public static function maySeeStatus(int $targetUserId, int $viewerId): bool
    {
        if ($targetUserId === $viewerId) {
            return true;
        }
        $settings = self::get($targetUserId);
        $visibility = (string) ($settings['status_visibility'] ?? self::VISIBILITY_CONTACTS);
        return self::checkVisibility($visibility, $targetUserId, $viewerId);
    }

    /**
     * Whether $viewer may message $target.
     */
    public static function mayMessage(int $targetUserId, int $viewerId): bool
    {
        if ($targetUserId === $viewerId) {
            return true;
        }
        $settings = self::get($targetUserId);
        $visibility = (string) ($settings['who_can_message_me'] ?? self::VISIBILITY_EVERYONE);
        return self::checkVisibility($visibility, $targetUserId, $viewerId);
    }

    /**
     * Whether $viewer may add $target to groups.
     */
    public static function mayAddToGroup(int $targetUserId, int $viewerId): bool
    {
        if ($targetUserId === $viewerId) {
            return true;
        }
        $settings = self::get($targetUserId);
        $visibility = (string) ($settings['group_add_permission'] ?? self::VISIBILITY_CONTACTS);
        return self::checkVisibility($visibility, $targetUserId, $viewerId);
    }

    /**
     * Whether read receipts are enabled for a user.
     */
    public static function readReceiptsEnabled(int $userId): bool
    {
        $settings = self::get($userId);
        return (bool) ($settings['read_receipts_enabled'] ?? true);
    }

    /**
     * Whether status read receipts are enabled for a user.
     */
    public static function statusReadReceiptsEnabled(int $userId): bool
    {
        $settings = self::get($userId);
        return (bool) ($settings['status_read_receipts_enabled'] ?? true);
    }

    /**
     * Check visibility: everyone=yes, contacts=are they contacts, nobody=no.
     */
    private static function checkVisibility(string $visibility, int $targetUserId, int $viewerId): bool
    {
        switch ($visibility) {
            case self::VISIBILITY_EVERYONE:
                return true;
            case self::VISIBILITY_NOBODY:
                return false;
            case self::VISIBILITY_CONTACTS:
                return self::areContacts($targetUserId, $viewerId);
            default:
                return false;
        }
    }

    /**
     * Two users are contacts when an accepted contact row exists in either
     * direction.
     */
    private static function areContacts(int $a, int $b): bool
    {
        if ($a === $b) {
            return false;
        }
        return Db::exists(
            'contacts',
            '((`owner_id` = ? AND `contact_id` = ?) OR (`owner_id` = ? AND `contact_id` = ?)) AND `status` = ?',
            [$a, $b, $b, $a, 'accepted']
        );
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
