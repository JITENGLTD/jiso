<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Notifications\NotificationService;
use App\Domain\Notifications\PushService;
use App\Domain\Notifications\Settings;

/**
 * Notification centre, push registration and the push event stream.
 */
final class NotificationController extends Controller
{
    /**
     * GET /api/v1/notifications - the notification centre of the caller.
     *
     * Cursor based: the client sends the last id it knows and receives the
     * rows that came in since then (oldest first, newest last).
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        $since = $this->sinceId($request);
        $limit = max(1, min($request->intQuery('limit', 50), 100));

        $result = NotificationService::listForUser($userId, $since, $limit);

        return $this->cursor($result['items'], $result['last_id'], [
            'unread_count' => NotificationService::unreadCount($userId),
        ]);
    }

    /**
     * POST /api/v1/notifications/{id}/read.
     */
    public function read(Request $request, array $params): array
    {
        return NotificationService::markRead($this->userId(), (int) ($params['id'] ?? 0));
    }

    /**
     * POST /api/v1/notifications/read-all.
     */
    public function readAll(Request $request): array
    {
        $marked = NotificationService::markAllRead($this->userId());

        return [
            'marked_read' => $marked,
            'unread_count' => NotificationService::unreadCount($this->userId()),
        ];
    }

    /**
     * GET /api/v1/notifications/vapid-public-key - the key the browser
     * needs to subscribe to the push service.
     *
     * An empty key means push to the browser is not configured on this
     * server; the client then simply does not subscribe.
     */
    public function vapidPublicKey(Request $request): array
    {
        return [
            'public_key' => PushService::vapidPublicKey(),
            'configured' => PushService::vapidConfigured(),
        ];
    }

    /**
     * POST /api/v1/push/subscribe - the browser subscription of the caller.
     *
     * The subscription is kept in a table of its own: it is longer than
     * the token of the mobile app.
     */
    public function subscribeWeb(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'subscription' => 'required|array',
        ]);

        $subscription = $data['subscription'];
        if (!is_array($subscription)) {
            throw HttpException::validation(['subscription' => 'The browser sent an incomplete subscription.']);
        }

        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

        return PushService::subscribeWeb($userId, $subscription, $userAgent) + [
            'configured' => PushService::webPushConfigured(),
        ];
    }

    /**
     * DELETE /api/v1/push/subscribe - the browser gives the subscription
     * back.
     */
    public function unsubscribeWeb(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'endpoint' => 'required|string|max:500',
        ]);

        return PushService::unsubscribeWeb($userId, (string) $data['endpoint']);
    }
    /**
     * GET /api/v1/notifications/settings - the preferences of the caller.
     */
    public function settings(Request $request): array
    {
        return Settings::all($this->userId());
    }

    /**
     * PUT /api/v1/notifications/settings - change one preference.
     */
    public function updateSettings(Request $request): array
    {
        $data = $this->validate($request, [
            'feature'     => 'required|string|max:64|regex:/^[a-z0-9_.:-]+$/i',
            'level'       => 'required|string|in:' . implode(',', Settings::LEVELS),
            'quiet_start' => 'nullable|string|max:5',
            'quiet_end'   => 'nullable|string|max:5',
        ]);

        $quietStart = $this->quietTime($data['quiet_start'] ?? null);
        $quietEnd = $this->quietTime($data['quiet_end'] ?? null);

        if (($quietStart === null) !== ($quietEnd === null)) {
            throw HttpException::validation([
                'quiet_start' => 'Provide both the start and the end of the quiet hours.',
            ]);
        }
        if ($quietStart !== null && $quietStart === $quietEnd) {
            throw HttpException::validation([
                'quiet_end' => 'The quiet hours must cover a period of time.',
            ]);
        }

        $feature = (string) $data['feature'];
        $level = (string) $data['level'];

        $saved = Settings::set($this->userId(), $feature, $level, $quietStart, $quietEnd);

        return [
            'setting' => $saved,
            'settings' => Settings::all($this->userId()),
        ];
    }

    /**
     * POST /api/v1/device-tokens - register the push token of a device.
     */
    public function registerDevice(Request $request): array
    {
        $data = $this->validate($request, [
            'token'       => 'required|string|max:512',
            'platform'    => 'nullable|string|in:' . implode(',', PushService::PLATFORMS),
            'device_name' => 'nullable|string|max:120',
            'app_version' => 'nullable|string|max:32',
        ]);

        return PushService::registerToken(
            $this->userId(),
            (string) $data['token'],
            (string) ($data['platform'] ?? 'android'),
            (string) ($data['device_name'] ?? ''),
            (string) ($data['app_version'] ?? '')
        );
    }

    /**
     * DELETE /api/v1/device-tokens/{id} - forget a device.
     */
    public function removeDevice(Request $request, array $params): array
    {
        return PushService::removeToken((int) ($params['id'] ?? 0), $this->userId());
    }

    /**
     * GET /api/v1/push/events - the push ready event stream.
     *
     * Every row describes what WOULD be pushed to the caller. A future
     * worker drains the same stream to talk to FCM or APNs.
     */
    public function pushEvents(Request $request): array
    {
        $since = $this->sinceId($request);
        $limit = max(1, min($request->intQuery('limit', 50), 100));

        $events = PushService::events($this->userId(), $since, $limit);

        return $this->cursor($events['items'], $events['last_id'], [
            'provider_configured' => PushService::isConfigured(),
        ]);
    }

    /**
     * Validate a "HH:MM" quiet hours boundary.
     */
    private function quietTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = trim((string) $value);
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value) !== 1) {
            throw HttpException::validation(['quiet_start' => 'Use the HH:MM format.']);
        }
        return $value;
    }
}
