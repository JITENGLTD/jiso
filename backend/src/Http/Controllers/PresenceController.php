<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Chat\UserPresenceService;
use App\Domain\Chat\UserPrivacySettingsService;

/**
 * User presence endpoints: online/offline/away/dnd, typing, voice recording.
 */
final class PresenceController extends Controller
{
    /**
     * POST /api/v1/presence/status - set the user's presence status.
     */
    public function setStatus(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'status' => 'required|string|max:20',
        ]);

        UserPresenceService::setStatus($userId, (string) $data['status']);

        return ['status' => (string) $data['status']];
    }

    /**
     * GET /api/v1/presence/status - get the user's presence status.
     */
    public function getStatus(Request $request): array
    {
        $userId = $this->userId();

        return ['presence' => UserPresenceService::getStatus($userId)];
    }

    /**
     * GET /api/v1/presence/statuses - get presence for multiple users.
     */
    public function getStatuses(Request $request): array
    {
        $userId = $this->userId();
        $userIdsParam = $request->query('user_ids', '');
        if ($userIdsParam === '') {
            throw HttpException::validation(['user_ids' => 'Provide a comma-separated list of user_ids.']);
        }
        $userIds = array_filter(array_map('trim', explode(',', (string) $userIdsParam)), static fn ($v): bool => $v !== '');
        $userIds = array_map('intval', $userIds);

        return ['presences' => UserPresenceService::getStatuses($userIds)];
    }

    /**
     * POST /api/v1/presence/typing - set typing in a conversation.
     */
    public function setTyping(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'conversation_id' => 'nullable|integer',
            'typing'          => 'boolean',
        ]);

        $conversationId = isset($data['conversation_id']) ? (int) $data['conversation_id'] : null;
        $typing = $this->toBool($data['typing'] ?? false);

        if ($typing && $conversationId !== null) {
            UserPresenceService::setTypingIn($userId, $conversationId);
        } else {
            UserPresenceService::clearTyping($userId);
        }

        return ['typing' => $typing, 'conversation_id' => $conversationId];
    }

    /**
     * POST /api/v1/presence/voice-recording - set voice recording state.
     */
    public function setRecordingVoice(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'recording' => 'required|boolean',
        ]);

        UserPresenceService::setRecordingVoice($userId, $this->toBool($data['recording']));

        return ['recording_voice' => $this->toBool($data['recording'])];
    }

    /* ------------------------------------------------------------------ */
    /* Privacy settings                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/privacy - get the user's privacy settings.
     */
    public function privacyGet(Request $request): array
    {
        $userId = $this->userId();

        return ['privacy' => UserPrivacySettingsService::get($userId)];
    }

    /**
     * PATCH /api/v1/privacy - update the user's privacy settings.
     */
    public function privacyUpdate(Request $request): array
    {
        $userId = $this->userId();
        $data = $this->validate($request, [
            'last_seen_visibility'           => 'nullable|string|max:20',
            'profile_photo_visibility'       => 'nullable|string|max:20',
            'status_visibility'              => 'nullable|string|max:20',
            'about_visibility'               => 'nullable|string|max:20',
            'group_add_permission'           => 'nullable|string|max:20',
            'read_receipts_enabled'          => 'nullable|boolean',
            'status_read_receipts_enabled'   => 'nullable|boolean',
            'who_can_message_me'             => 'nullable|string|max:20',
        ]);

        $updated = UserPrivacySettingsService::update($userId, $data);

        return ['privacy' => $updated];
    }

    /**
     * GET /api/v1/privacy/can/{targetUserId}/{kind} - check if the viewer may
     * see/interact with the target (kind: last_seen, profile_photo, status,
     * message, group_add).
     */
    public function privacyCan(Request $request, array $params): array
    {
        $viewerId = $this->userId();
        $targetUserId = (int) ($params['targetUserId'] ?? 0);
        $kind = (string) ($params['kind'] ?? '');

        if ($targetUserId <= 0) {
            throw HttpException::notFound('Target user not found.');
        }

        $allowed = [
            'last_seen'      => [UserPrivacySettingsService::class, 'maySeeLastSeen'],
            'profile_photo'  => [UserPrivacySettingsService::class, 'maySeeProfilePhoto'],
            'status'         => [UserPrivacySettingsService::class, 'maySeeStatus'],
            'message'        => [UserPrivacySettingsService::class, 'mayMessage'],
            'group_add'      => [UserPrivacySettingsService::class, 'mayAddToGroup'],
        ];

        if (!isset($allowed[$kind])) {
            throw HttpException::validation(['kind' => 'Invalid check kind.']);
        }

        $allowedFn = $allowed[$kind];
        $can = $allowedFn($targetUserId, $viewerId);

        return ['can' => $can, 'target_user_id' => $targetUserId, 'kind' => $kind];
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
