<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Core\Validator;

/**
 * Shared controller helpers.
 *
 * Controllers return plain arrays. The router wraps them in the standard
 * envelope; a "_meta" key is lifted into the envelope's "meta" object.
 */
abstract class Controller
{
    /** The authenticated user id (route guarantees authentication). */
    protected function userId(): int
    {
        $id = Auth::id();
        if ($id === null) {
            throw HttpException::unauthorized();
        }
        return $id;
    }

    protected function user(): array
    {
        return Auth::requireUser();
    }

    /**
     * Resolve pagination parameters.
     *
     * @return array{limit:int,offset:int}
     */
    protected function pagination(Request $request, int $defaultLimit = 25, int $maxLimit = 100): array
    {
        $limit = $request->intQuery('limit', $defaultLimit);
        $limit = max(1, min($limit, $maxLimit));
        $offset = max(0, $request->intQuery('offset', 0));
        return ['limit' => $limit, 'offset' => $offset];
    }

    /**
     * The "since_id" cursor used by the polling endpoints.
     */
    protected function sinceId(Request $request): ?int
    {
        $value = $request->query('since_id');
        if ($value === null || $value === '') {
            return null;
        }
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * The "before_id" cursor: the page of messages that ends just before
     * this id. It is what the client needs to walk back to the last message
     * the user has seen.
     */
    protected function beforeId(Request $request): ?int
    {
        $value = $request->query('before_id');
        if ($value === null || $value === '') {
            return null;
        }
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Validate the request body against a rule set.
     *
     * @param array<string,string> $rules
     */
    protected function validate(Request $request, array $rules): array
    {
        return Validator::make($request->all(), $rules)->validate();
    }

    /** Standard paginated collection response. */
    protected function collection(array $items, int $total, int $limit, int $offset, array $extra = []): array
    {
        return $extra + [
            'items' => $items,
            '_meta' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + count($items)) < $total,
            ],
        ];
    }

    /** Standard cursor ("since_id") response used by the polling endpoints. */
    protected function cursor(array $items, int $lastId, array $extra = []): array
    {
        return $extra + [
            'items' => $items,
            '_meta' => ['last_id' => $lastId, 'count' => count($items)],
        ];
    }

    /**
     * Look up a user row by id.
     *
     * @return array<string,mixed>|null
     */
    protected function findUser(int $userId): ?array
    {
        return Db::one('SELECT * FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$userId]);
    }

    /** Public shape of another user, respecting their privacy settings. */
    protected function publicUser(int $userId, int $viewerId): ?array
    {
        $row = Db::one('SELECT * FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$userId]);
        if ($row === null) {
            return null;
        }
        $profile = Db::one('SELECT * FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$userId]);
        $profile = $profile ?? [];

        $isSelf = $viewerId === $userId;
        $isContact = $viewerId > 0 && Db::exists('contacts', '`owner_id` = ? AND `contact_id` = ? AND `status` = ?', [$viewerId, $userId, 'accepted']);

        $lastSeen = $row['last_seen_at'] ?? null;
        $lastSeenVisibility = (string) ($profile['last_seen_visibility'] ?? 'contacts');
        $showLastSeen = $isSelf
            || $lastSeenVisibility === 'everyone'
            || ($lastSeenVisibility === 'contacts' && $isContact);

        $photoVisibility = (string) ($profile['profile_photo_visibility'] ?? 'everyone');
        $showPhoto = $isSelf
            || $photoVisibility === 'everyone'
            || ($photoVisibility === 'contacts' && $isContact);

        return [
            'id' => (int) $row['id'],
            'username' => (string) ($row['username'] ?? ''),
            'name' => (string) ($profile['display_name'] ?? ''),
            'about' => (string) ($profile['about'] ?? ''),
            'avatar_url' => $showPhoto ? ($profile['avatar_path'] ?? null) : null,
            'last_seen_at' => $showLastSeen ? $lastSeen : null,
            'online' => $showLastSeen && $lastSeen !== null && (time() - strtotime((string) $lastSeen)) < 120,
            'is_contact' => $isContact,
        ];
    }

    /** True when the viewer has blocked the target (or vice versa). */
    protected function isBlocked(int $a, int $b): bool
    {
        return Db::exists('user_blocks', '(`blocker_id` = ? AND `blocked_id` = ?) OR (`blocker_id` = ? AND `blocked_id` = ?)', [$a, $b, $b, $a]);
    }

    /** Feature gate helper for controllers that check flags inside a method. */
    protected function requireFeature(string $flag): void
    {
        $resolved = Settings::resolveFlag($flag, Auth::id());
        if (!$resolved['enabled']) {
            throw HttpException::featureDisabled($flag);
        }
    }
}
