<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Logger;

/**
 * Push delivery (FCM / APNs ready).
 *
 * The service has two halves:
 *
 *   1. The device tokens - `device_tokens` rows the mobile app registers.
 *   2. The push event stream - durable rows in `job_queue` describing what
 *      WOULD be pushed. A future worker drains that queue and talks to FCM
 *      or APNs. The stream is queryable through GET /api/v1/push/events, so
 *      it can be inspected, replayed or drained by an external process.
 *
 * Without a configured provider the whole service is a NO-OP: it logs and
 * keeps the events queued. It must never throw - a push failure must not
 * break the request that produced the notification.
 */
final class PushService
{
    /** The job type used for push events inside `job_queue`. */
    public const JOB_TYPE = 'push';

    /** How many events one drain call handles. */
    public const DRAIN_LIMIT = 100;

    public const PLATFORMS = ['android', 'ios', 'ios_voip', 'web'];

    /* ------------------------------------------------------------------ */
    /* Device tokens                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Register (or refresh) the push token of one device.
     *
     * @return array<string,mixed>
     */
    public static function registerToken(int $userId, string $token, string $platform, string $deviceName = '', string $appVersion = ''): array
    {
        $now = Db::now();

        $existing = Db::one('SELECT * FROM `device_tokens` WHERE `token` = ? LIMIT 1', [$token]);

        if ($existing === null) {
            $id = Db::insert('device_tokens', [
                'user_id'      => $userId,
                'token'        => $token,
                'platform'     => $platform,
                'app_version'  => $appVersion !== '' ? $appVersion : null,
                'device_name'  => $deviceName !== '' ? $deviceName : null,
                'is_active'    => 1,
                'last_seen_at' => $now,
                'created_at'   => $now,
            ]);
        } else {
            $id = (int) $existing['id'];
            Db::update('device_tokens', [
                'user_id'      => $userId,
                'platform'     => $platform,
                'app_version'  => $appVersion !== '' ? $appVersion : null,
                'device_name'  => $deviceName !== '' ? $deviceName : null,
                'is_active'    => 1,
                'last_seen_at' => $now,
            ], '`id` = ?', [$id]);
        }

        return [
            'id'           => $id,
            'platform'     => $platform,
            'device_name'  => $deviceName,
            'app_version'  => $appVersion,
            'is_active'    => true,
            'registered_at'=> $now,
        ];
    }

    /**
     * Remove a device token - only the owner may do that.
     *
     * @return array<string,mixed>
     */
    public static function removeToken(int $tokenId, int $userId): array
    {
        $row = Db::one('SELECT * FROM `device_tokens` WHERE `id` = ? LIMIT 1', [$tokenId]);
        if ($row === null) {
            throw HttpException::notFound('That device is not registered.');
        }
        if ((int) $row['user_id'] !== $userId) {
            throw HttpException::forbidden('That device is not yours.');
        }

        Db::delete('device_tokens', '`id` = ?', [$tokenId]);

        return ['id' => $tokenId, 'removed' => true];
    }

    /**
     * The active device tokens of a user.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function tokens(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `platform`, `device_name`, `app_version`, `is_active`, `last_seen_at`, `created_at`
               FROM `device_tokens` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT 100',
            [$userId, 'android', 'ios']
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'           => (int) $row['id'],
                'platform'     => (string) $row['platform'],
                'device_name'  => $row['device_name'],
                'app_version'  => $row['app_version'],
                'is_active'    => (bool) $row['is_active'],
                'last_seen_at' => $row['last_seen_at'],
                'created_at'   => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The push event stream                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Queue a push event.
     *
     * The row is written to `job_queue`, which a worker drains. `run_at`
     * carries the delivery moment so a notification that was produced during
     * the quiet hours is delivered when the window ends.
     *
     * @param array<string,mixed> $data
     */
    public static function queue(int $userId, string $type, string $title, string $body, array $data = [], bool $silent = false, ?int $runAt = null, ?int $notificationId = null): int
    {
        try {
            $payload = [
                'uid'             => $userId,
                'type'            => $type,
                'title'           => $title,
                'body'            => $body,
                'silent'          => $silent,
                'notification_id' => $notificationId,
                'data'            => $data,
            ];

            return Db::insert('job_queue', [
                'job_type'   => self::JOB_TYPE,
                'payload'    => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'status'     => 'pending',
                'attempts'   => 0,
                'run_at'     => gmdate('Y-m-d H:i:s', $runAt ?? time()),
                'locked_at'  => null,
                'last_error' => null,
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);
        } catch (\Throwable $e) {
            // A broken push queue must never break the notification itself.
            Logger::warning('Unable to queue push event', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * The push events addressed to one user (the drainable stream).
     *
     * @return array{items:array<int,array<string,mixed>>,last_id:int}
     */
    public static function events(int $userId, ?int $sinceId = null, int $limit = 50): array
    {
        $since = $sinceId ?? 0;

        // The payload starts with the user id, so it can be filtered with a
        // single indexed scan over the (small) pending queue.
        $rows = Db::all(
            'SELECT `id`, `payload`, `status`, `attempts`, `run_at`, `created_at`
               FROM `job_queue`
              WHERE `job_type` = ?
                AND `status` = ?
                AND `id` > ?
                AND `payload` LIKE ?
              ORDER BY `id` ASC
              LIMIT ?',
            [self::JOB_TYPE, 'pending', $since, '%"uid":' . $userId . ',%', $limit]
        );

        $items = [];
        $lastId = $since;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $lastId = $id;
            $decoded = json_decode((string) $row['payload'], true);
            $items[] = [
                'id'         => $id,
                'type'       => is_array($decoded) ? (string) ($decoded['type'] ?? '') : '',
                'title'      => is_array($decoded) ? (string) ($decoded['title'] ?? '') : '',
                'body'       => is_array($decoded) ? (string) ($decoded['body'] ?? '') : '',
                'silent'     => is_array($decoded) ? (bool) ($decoded['silent'] ?? false) : false,
                'data'       => is_array($decoded) ? ($decoded['data'] ?? []) : [],
                'run_at'     => (string) $row['run_at'],
                'created_at' => (string) $row['created_at'],
                'attempts'   => (int) $row['attempts'],
            ];
        }

        return ['items' => $items, 'last_id' => $lastId];
    }

    /**
     * Drain the queue - the entry point of a future FCM/APNs worker.
     *
     * Without a configured provider nothing is delivered and the events stay
     * queued, so they can be delivered later.
     *
     * @return array<string,mixed>
     */
    public static function drain(int $limit = self::DRAIN_LIMIT): array
    {
        $delivered = 0;
        $skipped = 0;

        try {
            $rows = Db::all(
                'SELECT `id`, `payload` FROM `job_queue` WHERE `job_type` = ? AND `status` = ? AND `run_at` <= ? ORDER BY `id` ASC LIMIT ?',
                [self::JOB_TYPE, 'pending', Db::now(), $limit]
            );
        } catch (\Throwable $e) {
            Logger::warning('Unable to read the push queue', ['error' => $e->getMessage()]);
            return ['delivered' => 0, 'skipped' => 0, 'provider' => self::provider()];
        }

        $provider = self::provider();

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($provider === null) {
                $skipped++;
                continue;
            }
            try {
                self::deliver((string) $row['payload'], $provider);
                Db::update('job_queue', ['status' => 'done', 'updated_at' => Db::now()], '`id` = ?', [$id]);
                $delivered++;
            } catch (\Throwable $e) {
                Db::update('job_queue', [
                    'status'     => 'failed',
                    'last_error' => substr($e->getMessage(), 0, 500),
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$id]);
                Logger::warning('Push delivery failed', ['event_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        if ($provider === null && $skipped > 0) {
            Logger::info('Push events kept queued - no provider configured', ['events' => $skipped]);
        }

        return ['delivered' => $delivered, 'skipped' => $skipped, 'provider' => $provider];
    }

    /**
     * Hand one event to the provider (stub - the real call goes here).
     */
    private static function deliver(string $payload, string $provider): void
    {
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new \RuntimeException('The push event is not readable.');
        }

        $userId = (int) ($event['uid'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('The push event names no user.');
        }

        $title = (string) ($event['title'] ?? '');
        $body = (string) ($event['body'] ?? '');
        $silent = (bool) ($event['silent'] ?? false);
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];

        // The push of a call travels over the VoIP token of the phone,
        // every other push over the ordinary one.
        $transport = (string) ($event['transport'] ?? 'message');
        $tokens = $transport === 'voip'
            ? self::voipTokens($userId)
            : self::deliverableTokens($userId);
        if ($tokens === []) {
            return;
        }

        foreach ($tokens as $device) {
            $result = NativePush::send(
                (string) $device['token'],
                (string) $device['platform'],
                $title,
                $body,
                $data,
                $silent
            );

            if ($result['ok']) {
                continue;
            }

            // A token the provider does not know any more is dead: the
            // phone was reinstalled or the app was removed. The row is
            // removed so the queue does not try it again.
            if (str_starts_with((string) $result['error'], 'TOKEN_GONE:')) {
                Db::delete('device_tokens', '`id` = ?', [(int) $device['id']]);
                continue;
            }

            // Everything else is a temporary problem (no network, the
            // provider is busy). The event stays in the queue.
            throw new \RuntimeException('The push to ' . $device['platform'] . ' failed: ' . $result['error']);
        }
    }

    /**
     * The tokens of a user that a push may be sent to.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function deliverableTokens(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `token`, `platform` FROM `device_tokens`
               WHERE `user_id` = ? AND `is_active` = 1
                 AND `platform` IN (?, ?)
               ORDER BY `id` ASC LIMIT 100',
            [$userId, 'android', 'ios']
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'       => (int) $row['id'],
                'token'    => (string) $row['token'],
                'platform' => (string) $row['platform'],
            ];
        }
        return $out;
    }

    /**
     * The tokens of a user that carry the push of the calls.
     *
     * On iOS the call comes in over PushKit, and that needs a token of
     * its own: the ordinary token cannot carry a VoIP push.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function voipTokens(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `token`, `platform` FROM `device_tokens`
               WHERE `user_id` = ? AND `is_active` = 1
                 AND `platform` = ?
               ORDER BY `id` ASC LIMIT 20',
            [$userId, 'ios_voip']
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'       => (int) $row['id'],
                'token'    => (string) $row['token'],
                'platform' => (string) $row['platform'],
            ];
        }
        return $out;
    }

    /**
     * Queue the push of a call.
     *
     * The push of a call goes over the VoIP token of the phone, so that
     * the call comes in even when the app is closed. It is queued like
     * every other push, so that a host that is busy does not lose it.
     *
     * @param array<string,mixed> $data
     */
    public static function queueCall(int $userId, string $title, string $body, array $data = []): int
    {
        try {
            $payload = [
                'uid'             => $userId,
                'type'            => 'call',
                'title'           => $title,
                'body'            => $body,
                'silent'          => false,
                'transport'       => 'voip',
                'notification_id' => null,
                'data'            => $data,
            ];

            return Db::insert('job_queue', [
                'job_type'   => self::JOB_TYPE,
                'payload'    => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'status'     => 'pending',
                'attempts'   => 0,
                'run_at'     => gmdate('Y-m-d H:i:s', time()),
                'locked_at'  => null,
                'last_error' => null,
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);
        } catch (\Throwable $e) {
            Logger::warning('Unable to queue call push', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * The configured push provider (null when none is set up).
     */
    public static function provider(): ?string
    {
        if (self::credential('FCM_SERVER_KEY') !== '' || self::credential('FCM_PROJECT_ID') !== '') {
            return 'fcm';
        }
        if (self::credential('APNS_KEY_ID') !== '' || self::credential('APNS_TEAM_ID') !== '') {
            return 'apns';
        }
        return null;
    }

    /** True when a provider is configured (the service is a no-op otherwise). */
    public static function isConfigured(): bool
    {
        return self::provider() !== null;
    }

    /**
     * The VAPID public key of the browser push subscription.
     *
     * The browser needs it to subscribe to the push service; an empty
     * string means "push to the browser is not configured on this server".
     */
    public static function vapidPublicKey(): string
    {
        return self::credential('VAPID_PUBLIC_KEY');
    }

    /**
     * Whether the VAPID keys are there.
     */
    public static function vapidConfigured(): bool
    {
        return WebPush::vapidPublicKey() !== '' && WebPush::vapidPrivateKey() !== '';
    }

    /* ------------------------------------------------------------------ */
    /* The browser push                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Whether this server can reach a browser with a push.
     *
     * The VAPID keys and an HTTP/2 client are both needed. Without them
     * the app must not pretend that an alert was pushed.
     */
    public static function webPushConfigured(): bool
    {
        return WebPush::available();
    }

    /**
     * Remember the browser subscription of a member.
     *
     * The endpoint and the two keys are kept in a table of their own: a
     * subscription is much longer than the token of the mobile app.
     *
     * @param array<string,mixed> $subscription
     * @return array<string,mixed>
     */
    public static function subscribeWeb(int $userId, array $subscription, string $userAgent = ''): array
    {
        $endpoint = trim((string) ($subscription['endpoint'] ?? ''));
        $p256dh = trim((string) ($subscription['keys']['p256dh'] ?? ($subscription['p256dh'] ?? '')));
        $auth = trim((string) ($subscription['keys']['auth'] ?? ($subscription['auth'] ?? '')));

        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            throw HttpException::validation(['subscription' => 'The browser sent an incomplete subscription.']);
        }
        if (strlen($endpoint) > 500) {
            throw HttpException::validation(['endpoint' => 'That subscription endpoint is too long.']);
        }

        $now = Db::now();
        $existing = Db::one('SELECT `id` FROM `push_subscriptions` WHERE `endpoint` = ? LIMIT 1', [$endpoint]);
        if ($existing !== null) {
            Db::update('push_subscriptions', [
                'user_id'       => $userId,
                'p256dh'        => $p256dh,
                'auth'          => $auth,
                'is_active'     => 1,
                'failure_count' => 0,
                'last_seen_at'  => $now,
                'updated_at'    => $now,
            ], '`id` = ?', [(int) $existing['id']]);
            return ['id' => (int) $existing['id'], 'endpoint' => $endpoint, 'registered' => true];
        }

        $id = Db::insert('push_subscriptions', [
            'user_id'       => $userId,
            'endpoint'      => $endpoint,
            'p256dh'        => $p256dh,
            'auth'          => $auth,
            'platform'      => 'web',
            'user_agent'    => mb_substr($userAgent, 0, 160),
            'is_active'     => 1,
            'failure_count' => 0,
            'last_seen_at'  => $now,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return ['id' => $id, 'endpoint' => $endpoint, 'registered' => true];
    }

    /**
     * Forget a browser subscription.
     */
    public static function unsubscribeWeb(int $userId, string $endpoint): array
    {
        $removed = Db::update('push_subscriptions', [
            'is_active'  => 0,
            'updated_at' => Db::now(),
        ], '`user_id` = ? AND `endpoint` = ?', [$userId, $endpoint]);

        return ['removed' => $removed > 0];
    }

    /**
     * The live browser subscriptions of a member.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function webSubscriptions(int $userId): array
    {
        $rows = Db::all(
            'SELECT `id`, `endpoint`, `p256dh`, `auth` FROM `push_subscriptions`
              WHERE `user_id` = ? AND `is_active` = 1 ORDER BY `id` ASC LIMIT 10',
            [$userId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'       => (int) $row['id'],
                'endpoint' => (string) $row['endpoint'],
                'p256dh'   => (string) $row['p256dh'],
                'auth'     => (string) $row['auth'],
            ];
        }
        return $out;
    }

    /**
     * Push a message to every browser of a member, right now.
     *
     * This is the path an emergency takes: the alert cannot wait for a
     * cron job. A subscription that the push service no longer knows is
     * switched off, so the list does not grow with dead addresses.
     *
     * @param array<string,mixed> $data
     *
     * @return int the number of browsers that took the message
     */
    public static function sendWebPush(int $userId, string $title, string $body, array $data = []): int
    {
        if (!self::webPushConfigured()) {
            return 0;
        }

        $subscriptions = self::webSubscriptions($userId);
        if ($subscriptions === []) {
            return 0;
        }

        $payload = (string) json_encode([
            'title' => mb_substr($title, 0, 120),
            'body'  => mb_substr($body, 0, 240),
            'tag'   => 'jiso-push',
            'data'  => $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $delivered = 0;
        foreach ($subscriptions as $subscription) {
            $result = WebPush::send($subscription, $payload);
            if ($result['ok']) {
                $delivered++;
                Db::update('push_subscriptions', [
                    'failure_count' => 0,
                    'last_seen_at'  => Db::now(),
                    'updated_at'    => Db::now(),
                ], '`id` = ?', [$subscription['id']]);
                continue;
            }

            // 404 and 410 mean the browser threw the subscription away.
            if (in_array((int) $result['status'], [404, 410], true)) {
                Db::update('push_subscriptions', [
                    'is_active'  => 0,
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$subscription['id']]);
            }
        }

        return $delivered;
    }


    /**
     * Read an optional provider credential from the config or the environment.
     */
    private static function credential(string $key): string
    {
        $value = Config::get($key);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        $env = getenv($key);
        return is_string($env) ? $env : '';
    }
}
