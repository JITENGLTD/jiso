<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Config;
use App\Core\Logger;

/**
 * The push delivery to a phone.
 *
 * Two transports, both called straight from this file - no OneSignal, no
 * Pusher, no Firebase Admin SDK, no vendor account:
 *
 *   - FCM HTTP v1 (Android): a JWT signed with the service account key,
 *     exchanged for an access token, and a POST to the messages endpoint;
 *   - APNs HTTP/2 (iOS): a provider token minted from the .p8 key, and a
 *     POST to the device endpoint.
 *
 * Both are plain HTTPS with a body of JSON, so a host that can talk to
 * the API can talk to the push services as well.
 *
 * The service never throws. A push that fails is a missing notification,
 * not a broken request: the phone polls the delta and finds the message
 * anyway.
 */
final class NativePush
{
    /** The endpoint of the FCM messages API. */
    private const FCM_ENDPOINT = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

    /** The endpoint of APNs. */
    private const APNS_ENDPOINT = 'https://api.push.apple.com/3/device/%s';

    /** The token endpoint of Google. */
    private const GOOGLE_TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    /** The scope FCM needs. */
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * Whether this host can push to a phone at all.
     */
    public static function available(): bool
    {
        return function_exists('curl_init') && self::http2();
    }

    /**
     * Whether the cURL of this host speaks HTTP/2. APNs refuses anything
     * else, and FCM prefers it.
     */
    public static function http2(): bool
    {
        if (!function_exists('curl_version')) {
            return false;
        }
        $version = curl_version();
        return (bool) ((int) ($version['features'] ?? 0) & CURL_VERSION_HTTP2);
    }

    /**
     * Whether FCM is configured.
     */
    public static function fcmConfigured(): bool
    {
        return self::fcmProjectId() !== '' && self::fcmServiceAccount() !== [];
    }

    /**
     * Whether APNs is configured.
     */
    public static function apnsConfigured(): bool
    {
        return self::apnsKeyId() !== '' && self::apnsTeamId() !== '' && self::apnsBundleId() !== '' && self::apnsPrivateKey() !== '';
    }

    /**
     * Send one push to one device.
     *
     * @param array<string,mixed> $data the payload of the app
     * @return array{ok:bool,status:int,error:string}
     */
    public static function send(string $token, string $platform, string $title, string $body, array $data = [], bool $silent = false): array
    {
        $platform = strtolower(trim($platform));
        try {
            if ($platform === 'ios' || $platform === 'ios_voip') {
                return self::sendApns($token, $title, $body, $data, $silent, $platform === 'ios_voip');
            }
            if ($platform === 'android') {
                return self::sendFcm($token, $title, $body, $data, $silent);
            }
            return ['ok' => false, 'status' => 0, 'error' => 'Unknown platform: ' . $platform];
        } catch (\Throwable $e) {
            // A push must never break the request that produced it.
            Logger::warning('Native push failed', ['platform' => $platform, 'error' => $e->getMessage()]);
            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
        }
    }

    /* ------------------------------------------------------------------ */
    /* FCM (Android)                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Send through FCM HTTP v1.
     *
     * @param array<string,mixed> $data
     * @return array{ok:bool,status:int,error:string}
     */
    private static function sendFcm(string $token, string $title, string $body, array $data, bool $silent): array
    {
        if (!self::fcmConfigured()) {
            return ['ok' => false, 'status' => 0, 'error' => 'FCM is not configured.'];
        }

        $accessToken = self::fcmAccessToken();
        if ($accessToken === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'No FCM access token.'];
        }

        $message = [
            'token' => $token,
            'data' => self::stringData($data),
        ];

        if ($silent) {
            // A silent push carries no notification block: the phone wakes
            // up and asks for the delta itself.
            $message['android'] = ['priority' => 'HIGH'];
        } else {
            $message['notification'] = [
                'title' => $title,
                'body'  => $body,
            ];
            $message['android'] = [
                'priority'  => 'HIGH',
                'channel_id' => self::fcmChannelId(),
            ];
        }

        $result = self::post(
            sprintf(self::FCM_ENDPOINT, self::fcmProjectId()),
            ['message' => $message],
            ['Authorization: Bearer ' . $accessToken]
        );

        return self::interpret($result, ['UNREGISTERED']);
    }

    /**
     * The access token of FCM.
     *
     * The token lives an hour. It is kept in the cache so a burst of
     * pushes does not ask Google for a new one every time.
     */
    private static function fcmAccessToken(): string
    {
        $cached = self::cacheGet('fcm_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $account = self::fcmServiceAccount();
        if ($account === []) {
            return '';
        }

        $now = time();
        $header = self::base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::base64UrlEncode((string) json_encode([
            'iss'   => (string) ($account['client_email'] ?? ''),
            'scope' => self::FCM_SCOPE,
            'aud'   => self::GOOGLE_TOKEN_ENDPOINT,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $signature = '';
        if (!openssl_sign($header . '.' . $claims, $signature, (string) $account['private_key'], OPENSSL_ALGO_SHA256)) {
            return '';
        }

        $assertion = $header . '.' . $claims . '.' . self::base64UrlEncode($signature);

        $result = self::post(self::GOOGLE_TOKEN_ENDPOINT, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $assertion,
        ], [], false);

        if (!$result['ok']) {
            Logger::warning('FCM token request failed', ['error' => $result['body']]);
            return '';
        }

        $decoded = json_decode((string) $result['body'], true);
        $token = (string) ($decoded['access_token'] ?? '');
        if ($token !== '') {
            // Keep it a little shorter than its life, so a token that is
            // about to expire is never used.
            self::cacheSet('fcm_access_token', $token, max(60, (int) ($decoded['expires_in'] ?? 3600) - 300));
        }
        return $token;
    }

    /* ------------------------------------------------------------------ */
    /* APNs (iOS)                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Send through APNs.
     *
     * @param array<string,mixed> $data
     * @return array{ok:bool,status:int,error:string}
     */
    private static function sendApns(string $token, string $title, string $body, array $data, bool $silent, bool $voip = false): array
    {
        if (!self::apnsConfigured()) {
            return ['ok' => false, 'status' => 0, 'error' => 'APNs is not configured.'];
        }

        $payload = [
            'aps' => [
                'alert' => ['title' => $title, 'body' => $body],
                'sound' => 'default',
                'category' => 'JISO_MESSAGE',
            ],
        ];

        if ($silent) {
            // A silent push wakes the phone without showing anything.
            unset($payload['aps']['alert'], $payload['aps']['sound']);
            $payload['aps']['content-available'] = 1;
        }

        if ($data !== []) {
            $payload['aps']['data'] = self::stringData($data);
        }

        $headers = [
            'authorization: bearer ' . self::apnsProviderToken(),
            'apns-topic: ' . self::apnsBundleId(),
            'apns-priority: ' . ($silent ? '5' : '10'),
            // A push of a call needs the VoIP type, every other push the
            // alert type. APNs refuses one for the other.
            'apns-push-type: ' . ($voip ? 'voip' : 'alert'),
        ];

        $result = self::post(sprintf(self::APNS_ENDPOINT, $token), $payload, $headers);

        return self::interpret($result, ['410', 'BadDeviceToken']);
    }

    /**
     * The provider token of APNs.
     *
     * It is a JWT signed with the .p8 key in the ES256 form. APNs accepts
     * it for an hour, and a fresh one costs nothing, so it is minted per
     * call and kept in the cache for a short while.
     */
    private static function apnsProviderToken(): string
    {
        $cached = self::cacheGet('apns_provider_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $header = self::base64UrlEncode((string) json_encode(['alg' => 'ES256', 'kid' => self::apnsKeyId()]));
        $claims = self::base64UrlEncode((string) json_encode([
            'iss' => self::apnsTeamId(),
            'iat' => time(),
        ]));

        // The .p8 file holds a key in the PKCS#8 form; OpenSSL wants it as
        // a PEM, and the raw DER of the key is inside that PEM.
        $pem = self::apnsPrivateKeyPem();
        if ($pem === '') {
            return '';
        }

        $signature = '';
        if (!openssl_sign($header . '.' . $claims, $signature, $pem, OPENSSL_ALGO_SHA256)) {
            return '';
        }

        // APNs wants the raw signature (r and s), not the DER form.
        $token = $header . '.' . $claims . '.' . self::base64UrlEncode(self::derToJose($signature));

        self::cacheSet('apns_provider_token', $token, 3000);
        return $token;
    }

    /**
     * The private key of APNs as a PEM.
     */
    private static function apnsPrivateKeyPem(): string
    {
        $raw = self::apnsPrivateKey();
        if ($raw === '') {
            return '';
        }
        if (str_contains($raw, 'BEGIN PRIVATE KEY')) {
            return $raw;
        }

        $der = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($der === false || $der === '') {
            return '';
        }

        return "-----BEGIN PRIVATE KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PRIVATE KEY-----\n";
    }

    /**
     * Turn a DER signature into the raw form APNs expects.
     */
    private static function derToJose(string $der): string
    {
        $offset = 2;
        $length = strlen($der);
        if ($length < 8 || ord($der[0]) !== 0x30) {
            return $der;
        }
        // The length of the sequence may be short or long.
        if ((ord($der[1]) & 0x80) !== 0) {
            $offset = 2 + (ord($der[1]) & 0x7f);
        } else {
            $offset = 2;
        }
        if ($offset + 2 > $length || ord($der[$offset]) !== 0x02) {
            return $der;
        }
        $rLength = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLength);
        $offset += 2 + $rLength;
        if ($offset + 2 > $length || ord($der[$offset]) !== 0x02) {
            return $der;
        }
        $sLength = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLength);

        // Both parts are padded to the size of the curve.
        $size = 32;
        return str_pad($r, $size, "\0", STR_PAD_LEFT) . str_pad($s, $size, "\0", STR_PAD_LEFT);
    }

    /* ------------------------------------------------------------------ */
    /* Shared                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * A POST with a JSON body.
     *
     * @param string[] $headers
     * @return array{ok:bool,status:int,body:string,error:string}
     */
    private static function post(string $url, array $payload, array $headers = [], bool $json = true): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'cURL is not available.'];
        }

        $ch = curl_init($url);
        $headerList = array_merge(['Content-Type: application/json'], $headers);
        if (!$json) {
            $headerList[0] = 'Content-Type: application/x-www-form-urlencoded';
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json
                ? (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : http_build_query($payload),
            CURLOPT_HTTPHEADER => $headerList,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if (self::http2()) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
        }

        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);

        if ($status === 0) {
            return ['ok' => false, 'status' => 0, 'body' => $body, 'error' => $error !== '' ? $error : 'No answer.'];
        }

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => ''];
    }

    /**
     * Read the answer of a push service.
     *
     * @param string[] $deadReasons reasons that mean the token is gone
     * @return array{ok:bool,status:int,error:string}
     */
    private static function interpret(array $result, array $deadReasons): array
    {
        if ($result['ok']) {
            return ['ok' => true, 'status' => $result['status'], 'error' => ''];
        }

        $error = $result['error'];
        $decoded = json_decode((string) $result['body'], true);
        if (is_array($decoded)) {
            $error = (string) ($decoded['error']['message'] ?? $decoded['error'] ?? $error);
            $status = $decoded['error']['status'] ?? null;
            if (is_string($status) && in_array($status, $deadReasons, true)) {
                return ['ok' => false, 'status' => $result['status'], 'error' => 'TOKEN_GONE:' . $status];
            }
        }
        if (in_array((string) $result['status'], $deadReasons, true)) {
            return ['ok' => false, 'status' => $result['status'], 'error' => 'TOKEN_GONE:' . $result['status']];
        }

        return ['ok' => false, 'status' => $result['status'], 'error' => $error];
    }

    /**
     * The payload of a push must be a map of strings.
     *
     * @param array<string,mixed> $data
     * @return array<string,string>
     */
    private static function stringData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_bool($value)) {
                $out[(string) $key] = $value ? '1' : '0';
            } elseif (is_scalar($value)) {
                $out[(string) $key] = (string) $value;
            } elseif ($value === null) {
                $out[(string) $key] = '';
            } else {
                $out[(string) $key] = (string) json_encode($value);
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Configuration                                                       */
    /* ------------------------------------------------------------------ */

    private static function fcmProjectId(): string
    {
        return Config::str('FCM_PROJECT_ID', '');
    }

    private static function fcmChannelId(): string
    {
        return Config::str('FCM_CHANNEL_ID', 'jiso_messages');
    }

    /**
     * The service account of FCM.
     *
     * The key is either the whole JSON of the service account (the usual
     * way) or the two parts of it, for a host that cannot hold a JSON
     * file with a key in it.
     *
     * @return array<string,mixed>
     */
    private static function fcmServiceAccount(): array
    {
        $raw = Config::str('FCM_SERVICE_ACCOUNT_JSON', '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['private_key'] ?? '') !== '') {
                return $decoded;
            }
        }

        $clientEmail = Config::str('FCM_CLIENT_EMAIL', '');
        $privateKey = Config::str('FCM_PRIVATE_KEY', '');
        if ($clientEmail === '' || $privateKey === '') {
            return [];
        }

        return [
            'client_email' => $clientEmail,
            'private_key'  => str_replace('\\n', "\n", $privateKey),
        ];
    }

    private static function apnsKeyId(): string
    {
        return Config::str('APNS_KEY_ID', '');
    }

    private static function apnsTeamId(): string
    {
        return Config::str('APNS_TEAM_ID', '');
    }

    private static function apnsBundleId(): string
    {
        return Config::str('APNS_BUNDLE_ID', '');
    }

    private static function apnsPrivateKey(): string
    {
        return trim((string) Config::str('APNS_PRIVATE_KEY', ''));
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * A tiny cache for the tokens, so a burst of pushes does not ask the
     * provider for a new one every time.
     */
    private static function cacheGet(string $key): ?string
    {
        try {
            if (class_exists(\App\Core\Cache::class)) {
                $value = \App\Core\Cache::get($key);
                return is_string($value) ? $value : null;
            }
        } catch (\Throwable $e) {
            // The cache is a convenience, never a requirement.
        }
        return null;
    }

    private static function cacheSet(string $key, string $value, int $seconds): void
    {
        try {
            if (class_exists(\App\Core\Cache::class)) {
                \App\Core\Cache::set($key, $value, $seconds);
            }
        } catch (\Throwable $e) {
            // The cache is a convenience, never a requirement.
        }
    }
}
