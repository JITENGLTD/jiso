<?php
declare(strict_types=1);

namespace App\Domain\Ads;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;

/**
 * External ad networks and the conversion handoff.
 *
 * This is the half of the advertising module where the money flows the
 * other way: a third party fills a placement and pays the platform, and
 * the platform hands back the conversions that happened.
 *
 * Two rules shape the design.
 *
 * The publisher tag is TRUSTED CODE. A snippet can run anything in the
 * visitor's browser, so only a super administrator may set one, and every
 * change is written to the audit log. The snippet is attached to the
 * public pages only: Google's publisher policy does not allow Google ads
 * to be integrated into a software application, and the app would put the
 * publisher account at risk if it did.
 *
 * The measurement is server side. The Google Ads conversion API is closing
 * to new implementations - new work is expected to use the Data Manager API
 * and the legacy developer token is being sunset - so the conversion
 * leaves through a transport that the administrator chooses: the Google
 * Analytics 4 Measurement Protocol, a signed webhook to any endpoint, or
 * local recording only.
 */
final class NetworkService
{
    /** The transports a network can use. */
    public const TRANSPORT_GA4 = 'ga4';
    public const TRANSPORT_WEBHOOK = 'webhook';
    public const TRANSPORT_NONE = 'none';

    /** The endpoint of the Google Analytics 4 Measurement Protocol. */
    private const GA4_ENDPOINT = 'https://www.google-analytics.com/mp/collect';

    /** The timeout of an outgoing conversion call, in seconds. */
    private const TIMEOUT = 10;

    /* ------------------------------------------------------------------ */
    /* The registry                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function networks(bool $onlyActive = false): array
    {
        $sql = 'SELECT * FROM `ad_networks`';
        if ($onlyActive) {
            $sql .= ' WHERE `is_active` = 1';
        }
        $sql .= ' ORDER BY `id` ASC';

        return array_map(
            static fn (array $row): array => self::shapeNetwork($row, false),
            Db::all($sql)
        );
    }

    /**
     * One network.
     *
     * @return array<string,mixed>|null
     */
    public static function network(int $id, bool $withSecrets = false): ?array
    {
        $row = Db::one('SELECT * FROM `ad_networks` WHERE `id` = ? LIMIT 1', [$id]);
        return $row === null ? null : self::shapeNetwork($row, $withSecrets);
    }

    /**
     * The network that serves a public page.
     *
     * @return array<string,mixed>|null
     */
    public static function networkForPage(string $pageKey): ?array
    {
        $rows = Db::all('SELECT * FROM `ad_networks` WHERE `is_active` = 1 ORDER BY `id` ASC');
        foreach ($rows as $row) {
            $scope = trim((string) ($row['page_scope'] ?? ''));
            if ($scope === '') {
                continue;
            }
            foreach (explode(',', $scope) as $key) {
                if (trim($key) === $pageKey) {
                    return self::shapeNetwork($row, true);
                }
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeNetwork(array $row, bool $withSecrets): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => (string) $row['key'],
            'name' => (string) $row['name'],
            'provider' => (string) $row['provider'],
            'publisher_id' => $row['publisher_id'] ?? null,
            'snippet' => (string) ($row['snippet'] ?? ''),
            'is_trusted' => (int) $row['is_trusted'] === 1,
            'page_scope' => $row['page_scope'] ?? null,
            'transport' => (string) $row['transport'],
            'measurement_id' => $row['measurement_id'] ?? null,
            'webhook_url' => $row['webhook_url'] ?? null,
            'webhook_secret' => $withSecrets ? ($row['webhook_secret'] ?? null) : null,
            'api_secret' => $withSecrets ? ($row['api_secret'] ?? null) : null,
            'has_api_secret' => !empty($row['api_secret']),
            'is_active' => (int) $row['is_active'] === 1,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * Register a network.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createNetwork(array $data, int $actorId, bool $isSuperAdmin): array
    {
        $key = strtolower(trim((string) ($data['key'] ?? '')));
        if ($key === '' || !preg_match('/^[a-z0-9_]{2,64}$/', $key)) {
            throw HttpException::badRequest('A network key is 2 to 64 lower case letters, digits or underscores.');
        }
        if (Db::exists('ad_networks', '`key` = ?', [$key])) {
            throw HttpException::conflict('A network with that key already exists.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the network a name.');
        }

        $snippet = trim((string) ($data['snippet'] ?? ''));
        if ($snippet !== '' && !$isSuperAdmin) {
            throw HttpException::forbidden('Only a super administrator may add the code of an ad network.');
        }

        $transport = strtolower((string) ($data['transport'] ?? self::TRANSPORT_NONE));
        if (!in_array($transport, [self::TRANSPORT_GA4, self::TRANSPORT_WEBHOOK, self::TRANSPORT_NONE], true)) {
            throw HttpException::badRequest('The transport is ga4, webhook or none.');
        }
        if ($transport === self::TRANSPORT_WEBHOOK) {
            $url = (string) ($data['webhook_url'] ?? '');
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                throw HttpException::badRequest('A webhook needs an http or https address.');
            }
        }

        $id = Db::insert('ad_networks', [
            'key' => $key,
            'name' => $name,
            'provider' => self::text($data['provider'] ?? 'custom', 40) ?? 'custom',
            'publisher_id' => self::text($data['publisher_id'] ?? null, 120),
            'snippet' => $snippet !== '' ? $snippet : null,
            'is_trusted' => $snippet !== '' ? 1 : 0,
            'page_scope' => self::text($data['page_scope'] ?? null, 255),
            'transport' => $transport,
            'measurement_id' => self::text($data['measurement_id'] ?? null, 64),
            'api_secret' => self::text($data['api_secret'] ?? null, 190),
            'webhook_url' => self::text($data['webhook_url'] ?? null, 500),
            'webhook_secret' => self::text($data['webhook_secret'] ?? null, 190),
            'is_active' => (int) ($data['is_active'] ?? 0) === 1 ? 1 : 0,
            'created_by' => $actorId,
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return self::network($id, $isSuperAdmin) ?? [];
    }

    /**
     * Change a network.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateNetwork(int $id, array $data, int $actorId, bool $isSuperAdmin): array
    {
        $network = self::network($id, $isSuperAdmin);
        if ($network === null) {
            throw HttpException::notFound('That network does not exist.');
        }

        $update = [];
        foreach ([
            'name' => self::text($data['name'] ?? null, 120),
            'provider' => self::text($data['provider'] ?? null, 40),
            'publisher_id' => self::text($data['publisher_id'] ?? null, 120),
            'page_scope' => self::text($data['page_scope'] ?? null, 255),
            'measurement_id' => self::text($data['measurement_id'] ?? null, 64),
            'api_secret' => self::text($data['api_secret'] ?? null, 190),
            'webhook_url' => self::text($data['webhook_url'] ?? null, 500),
            'webhook_secret' => self::text($data['webhook_secret'] ?? null, 190),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if (array_key_exists('snippet', $data)) {
            $snippet = trim((string) $data['snippet']);
            if ($snippet !== '' && !$isSuperAdmin) {
                throw HttpException::forbidden('Only a super administrator may change the code of an ad network.');
            }
            $update['snippet'] = $snippet !== '' ? $snippet : null;
            $update['is_trusted'] = $snippet !== '' ? 1 : 0;
        }
        if (array_key_exists('transport', $data)) {
            $transport = strtolower((string) $data['transport']);
            if (!in_array($transport, [self::TRANSPORT_GA4, self::TRANSPORT_WEBHOOK, self::TRANSPORT_NONE], true)) {
                throw HttpException::badRequest('The transport is ga4, webhook or none.');
            }
            $update['transport'] = $transport;
        }
        if (array_key_exists('is_active', $data)) {
            $update['is_active'] = (int) $data['is_active'] === 1 ? 1 : 0;
        }

        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('ad_networks', $update, '`id` = ?', [$id]);
        }

        return self::network($id, $isSuperAdmin) ?? [];
    }

    public static function deleteNetwork(int $id): void
    {
        if (!Db::exists('ad_networks', '`id` = ?', [$id])) {
            throw HttpException::notFound('That network does not exist.');
        }
        Db::delete('ad_networks', '`id` = ?', [$id]);
    }

    /* ------------------------------------------------------------------ */
    /* Conversions                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Record a conversion and hand it back to the network.
     *
     * The click identifiers are stored with it so the conversion can be
     * attributed to the click that caused it. The precedence when several
     * are present is gclid, then wbraid, then gbraid.
     *
     * @param array<string,mixed> $data
     * @param array<string,string|null> $clickIds
     * @return array<string,mixed>
     */
    public static function recordConversion(?int $userId, array $data, array $clickIds = []): array
    {
        $eventName = trim((string) ($data['event_name'] ?? ''));
        if ($eventName === '') {
            throw HttpException::badRequest('A conversion needs an event name.');
        }
        if (mb_strlen($eventName) > 40) {
            throw HttpException::badRequest('The event name is 40 characters at most.');
        }

        $gclid = $clickIds['gclid'] ?? null;
        $wbraid = $clickIds['wbraid'] ?? null;
        $gbraid = $clickIds['gbraid'] ?? null;

        $network = null;
        if (isset($data['network_id']) && (int) $data['network_id'] > 0) {
            $network = self::network((int) $data['network_id'], true);
        }
        if ($network === null) {
            $active = self::networks(true);
            $network = $active[0] ?? null;
        }

        $transactionId = trim((string) ($data['transaction_id'] ?? ''));
        if ($transactionId !== '') {
            // A retry must not create a second conversion.
            $existing = Db::one(
                'SELECT * FROM `ad_conversions` WHERE `transaction_id` = ? AND `network_id` = ? LIMIT 1',
                [$transactionId, $network['id'] ?? 0]
            );
            if ($existing !== null) {
                return self::shapeConversion($existing);
            }
        }

        $id = Db::insert('ad_conversions', [
            'network_id' => $network['id'] ?? null,
            'campaign_id' => isset($data['campaign_id']) && (int) $data['campaign_id'] > 0
                ? (int) $data['campaign_id']
                : null,
            'user_id' => $userId,
            'event_name' => $eventName,
            'value_units' => max(0, (int) ($data['value_units'] ?? 0)),
            'currency' => self::text($data['currency'] ?? 'COIN', 8) ?? 'COIN',
            'transaction_id' => $transactionId !== '' ? $transactionId : null,
            'gclid' => $gclid,
            'gbraid' => $gbraid,
            'wbraid' => $wbraid,
            'transport' => (string) ($network['transport'] ?? self::TRANSPORT_NONE),
            'status' => 'recorded',
            'created_at' => Db::now(),
        ]);

        $result = self::shapeConversion(Db::one('SELECT * FROM `ad_conversions` WHERE `id` = ?', [$id]) ?? []);

        if ($network !== null && $network['transport'] !== self::TRANSPORT_NONE) {
            $sent = self::send($network, $result);
            Db::update('ad_conversions', [
                'status' => $sent['ok'] ? 'sent' : 'failed',
                'detail' => $sent['detail'],
                'updated_at' => Db::now(),
            ], '`id` = ?', [$id]);
            $result['status'] = $sent['ok'] ? 'sent' : 'failed';
            $result['detail'] = $sent['detail'];
        } else {
            $result['status'] = 'recorded';
            $result['detail'] = 'No transport is configured, so the conversion was only recorded.';
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeConversion(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'network_id' => $row['network_id'] !== null ? (int) $row['network_id'] : null,
            'event_name' => (string) ($row['event_name'] ?? ''),
            'value_units' => (int) ($row['value_units'] ?? 0),
            'currency' => (string) ($row['currency'] ?? 'COIN'),
            'transaction_id' => $row['transaction_id'] ?? null,
            'gclid' => $row['gclid'] ?? null,
            'gbraid' => $row['gbraid'] ?? null,
            'wbraid' => $row['wbraid'] ?? null,
            'transport' => (string) ($row['transport'] ?? 'none'),
            'status' => (string) ($row['status'] ?? 'recorded'),
            'detail' => $row['detail'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * Send a conversion through the transport of the network.
     *
     * A failed conversion never breaks the call that produced it: the
     * outcome is recorded and the user carries on.
     *
     * @param array<string,mixed> $network
     * @param array<string,mixed> $conversion
     * @return array{ok:bool,detail:string}
     */
    private static function send(array $network, array $conversion): array
    {
        $transport = (string) $network['transport'];

        try {
            if ($transport === self::TRANSPORT_GA4) {
                return self::sendGa4($network, $conversion);
            }
            if ($transport === self::TRANSPORT_WEBHOOK) {
                return self::sendWebhook($network, $conversion);
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'The conversion could not be sent: ' . $e->getMessage()];
        }

        return ['ok' => false, 'detail' => 'The transport ' . $transport . ' is not configured.'];
    }

    /**
     * The Google Analytics 4 Measurement Protocol.
     *
     * @param array<string,mixed> $network
     * @param array<string,mixed> $conversion
     * @return array{ok:bool,detail:string}
     */
    private static function sendGa4(array $network, array $conversion): array
    {
        $measurementId = (string) ($network['measurement_id'] ?? '');
        if ($measurementId === '') {
            return ['ok' => false, 'detail' => 'The network has no measurement id.'];
        }

        // The environment wins over the stored value, so a secret can be
        // kept out of the database entirely.
        $apiSecret = (string) (Config::str('GA4_API_SECRET', '') ?: '');
        if ($apiSecret === '') {
            $apiSecret = (string) ($network['api_secret'] ?? '');
        }
        if ($apiSecret === '') {
            return ['ok' => false, 'detail' => 'The network has no API secret.'];
        }

        $clientId = 'jiso.' . ($conversion['id'] ?? 0) . '.' . (int) round(microtime(true));
        $params = [
            'value' => (float) ($conversion['value_units'] ?? 0),
            'currency' => (string) ($conversion['currency'] ?? 'COIN'),
            'transaction_id' => (string) ($conversion['transaction_id'] ?? ''),
            'engagement_time_msec' => 1,
        ];
        if (!empty($conversion['gclid'])) {
            $params['gclid'] = (string) $conversion['gclid'];
        }
        if (!empty($conversion['wbraid'])) {
            $params['wbraid'] = (string) $conversion['wbraid'];
        }
        if (!empty($conversion['gbraid'])) {
            $params['gbraid'] = (string) $conversion['gbraid'];
        }

        $payload = json_encode([
            'client_id' => $clientId,
            'events' => [[
                'name' => (string) ($conversion['event_name'] ?? 'conversion'),
                'params' => $params,
            ]],
        ], JSON_UNESCAPED_SLASHES);

        $url = self::GA4_ENDPOINT . '?measurement_id=' . rawurlencode($measurementId)
            . '&api_secret=' . rawurlencode($apiSecret);

        $response = self::post($url, (string) $payload, ['Content-Type: application/json']);

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'detail' => 'Sent to Google Analytics 4.'];
        }

        return ['ok' => false, 'detail' => 'Google Analytics 4 answered with ' . $response['status'] . '.'];
    }

    /**
     * A signed webhook to an endpoint the administrator chose.
     *
     * @param array<string,mixed> $network
     * @param array<string,mixed> $conversion
     * @return array{ok:bool,detail:string}
     */
    private static function sendWebhook(array $network, array $conversion): array
    {
        $url = (string) ($network['webhook_url'] ?? '');
        if ($url === '') {
            return ['ok' => false, 'detail' => 'The network has no webhook address.'];
        }
        $secret = (string) ($network['webhook_secret'] ?? '');

        $payload = json_encode([
            'event' => (string) ($conversion['event_name'] ?? 'conversion'),
            'value' => (int) ($conversion['value_units'] ?? 0),
            'currency' => (string) ($conversion['currency'] ?? 'COIN'),
            'transaction_id' => $conversion['transaction_id'] ?? null,
            'gclid' => $conversion['gclid'] ?? null,
            'wbraid' => $conversion['wbraid'] ?? null,
            'gbraid' => $conversion['gbraid'] ?? null,
            'occurred_at' => $conversion['created_at'] ?? Db::now(),
        ], JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type: application/json'];
        if ($secret !== '') {
            $headers['X-JiSo-Signature'] = hash_hmac('sha256', (string) $payload, $secret);
        }

        $response = self::post($url, (string) $payload, $headers);

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'detail' => 'Sent to the webhook.'];
        }

        return ['ok' => false, 'detail' => 'The webhook answered with ' . $response['status'] . '.'];
    }

    /**
     * A short cURL POST that never hangs.
     *
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    private static function post(string $url, string $body, array $headers = []): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'body' => 'The request could not be prepared.'];
        }

        $responseHeaders = [];
        foreach ($headers as $name => $value) {
            $responseHeaders[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $responseHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $result = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($result === false) {
            return ['status' => 0, 'body' => $error !== '' ? $error : 'The request failed.'];
        }

        return ['status' => $status, 'body' => (string) $result];
    }

    /**
     * The click identifiers of a landing request.
     *
     * @param array<string,mixed> $query
     * @return array<string,string|null>
     */
    public static function clickIds(array $query): array
    {
        $read = static function (string $key) use ($query): ?string {
            $value = $query[$key] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            $value = substr((string) $value, 0, 120);
            return $value === '' ? null : $value;
        };

        return [
            'gclid' => $read('gclid'),
            'gbraid' => $read('gbraid'),
            'wbraid' => $read('wbraid'),
        ];
    }

    /**
     * The conversions of the platform, for the administrator.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function conversions(int $limit = 50, int $offset = 0): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `ad_conversions`', [], 0);
        $rows = Db::all(
            'SELECT * FROM `ad_conversions` ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        );

        return [
            'items' => array_map(static fn (array $row): array => self::shapeConversion($row), $rows),
            'total' => $total,
        ];
    }

    /**
     * True when the conversion tracking is switched on.
     */
    public static function trackingEnabled(?int $userId): bool
    {
        return Settings::settingBool('ads.conversion_tracking', $userId, true);
    }

    private static function text(mixed $value, ?int $max = null): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if ($max !== null && mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);
        }
        return $text;
    }
}
