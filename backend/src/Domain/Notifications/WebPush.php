<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Config;
use App\Core\Logger;

/**
 * The sender of a browser push.
 *
 * The receiving half was already in the app: the service worker shows the
 * notification. This is the other half - the request the push service of
 * the browser expects:
 *
 *   - the request is HTTP/2 POST to the endpoint of the subscription;
 *   - it carries a VAPID signature (RFC 8292), so the push service knows
 *     who is allowed to use this subscription;
 *   - the body is encrypted with aes128gcm (RFC 8188 and RFC 8291), so
 *     nobody between the server and the phone can read the alert.
 *
 * The crypto is plain OpenSSL: an ephemeral P-256 key, an ECDH exchange
 * with the key of the browser, HKDF (as HMAC, the way RFC 8291 asks for)
 * and AES-128-GCM.
 *
 * A host whose cURL cannot speak HTTP/2 cannot push at all. The service
 * says so instead of pretending the alert was delivered.
 */
final class WebPush
{
    /** The record size of the encrypted body. */
    private const RECORD_SIZE = 4096;

    /** The curve everybody uses for VAPID and for the web push keys. */
    private const CURVE = 'prime256v1';

    /**
     * Whether this server can push to a browser at all.
     */
    public static function available(): bool
    {
        return self::vapidPublicKey() !== ''
            && self::vapidPrivateKey() !== ''
            && function_exists('curl_init')
            && self::http2();
    }

    /**
     * Whether the cURL of this host speaks HTTP/2. The push services of the
     * browsers refuse anything else.
     */
    public static function http2(): bool
    {
        if (!function_exists('curl_version')) {
            return false;
        }
        $version = curl_version();
        return (bool) ((int) ($version['features'] ?? 0) & CURL_VERSION_HTTP2);
    }

    /** The public key the browser subscribes with (base64url, 65 bytes). */
    public static function vapidPublicKey(): string
    {
        return self::credential('VAPID_PUBLIC_KEY');
    }

    /** The private key of the VAPID pair (a PEM, base64 or with \n). */
    public static function vapidPrivateKey(): string
    {
        return self::credential('VAPID_PRIVATE_KEY');
    }

    /** Who the push service tells when a subscription breaks. */
    public static function vapidSubject(): string
    {
        $subject = self::credential('VAPID_SUBJECT');
        if ($subject === '') {
            $subject = 'mailto:admin@example.com';
        }
        if (!str_starts_with($subject, 'mailto:') && !str_starts_with($subject, 'https://')) {
            $subject = 'mailto:' . $subject;
        }
        return $subject;
    }

    /**
     * Send one payload to one subscription.
     *
     * @param array{endpoint:string,p256dh:string,auth:string} $subscription
     * @param string $payload the JSON the service worker will read
     *
     * @return array{ok:bool,status:int,error:string}
     */
    public static function send(array $subscription, string $payload): array
    {
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        if ($endpoint === '' || !str_starts_with($endpoint, 'https://')) {
            return ['ok' => false, 'status' => 0, 'error' => 'The subscription has no usable endpoint.'];
        }
        if (!self::http2()) {
            return ['ok' => false, 'status' => 0, 'error' => 'This server cannot speak HTTP/2, so it cannot push.'];
        }

        try {
            $body = self::encrypt($payload, (string) $subscription['p256dh'], (string) $subscription['auth']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
        }

        $parts = parse_url($endpoint);
        $host = (string) ($parts['host'] ?? '');
        $origin = 'https://' . $host;
        $path = (string) ($parts['path'] ?? '/');
        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }
        if ($host === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'The subscription endpoint is not a URL.'];
        }

        try {
            $token = self::vapidToken($origin);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
        }

        $handle = curl_init();
        if ($handle === false) {
            return ['ok' => false, 'status' => 0, 'error' => 'cURL could not be started.'];
        }

        curl_setopt_array($handle, [
            CURLOPT_URL            => $endpoint,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body['ciphertext'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'TTL: 86400',
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'Crypto-Key: dh=' . $body['dh'] . ';p256ecdsa=' . $body['public'],
                'Authorization: vapid t=' . $token . ', k=' . self::vapidPublicKey(),
            ],
        ]);

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = (string) curl_error($handle);
        curl_close($handle);

        if ($response === false && $error !== '') {
            return ['ok' => false, 'status' => $status, 'error' => $error];
        }
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'error' => ''];
        }
        if ($status === 404 || $status === 410) {
            return ['ok' => false, 'status' => $status, 'error' => 'The subscription is gone.'];
        }
        return ['ok' => false, 'status' => $status, 'error' => 'The push service answered ' . $status . '.'];
    }

    /* ------------------------------------------------------------------ */
    /* The encryption (RFC 8188 and RFC 8291)                             */
    /* ------------------------------------------------------------------ */

    /**
     * Encrypt the payload the way a push service expects it.
     *
     * @return array{ciphertext:string,dh:string,public:string}
     */
    private static function encrypt(string $payload, string $p256dh, string $auth): array
    {
        $recipientPublic = self::base64UrlDecode($p256dh);
        $authSecret = self::base64UrlDecode($auth);

        if (strlen($recipientPublic) !== 65 || strlen($authSecret) !== 16) {
            throw new \RuntimeException('The subscription keys are not the shape a browser sends.');
        }

        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => self::CURVE,
        ]);
        if ($private === false) {
            throw new \RuntimeException('An ephemeral key for the push could not be made.');
        }

        $peer = openssl_pkey_get_public(self::spki($recipientPublic));
        if ($peer === false) {
            throw new \RuntimeException('The key of the browser could not be read.');
        }

        $shared = openssl_pkey_derive($peer, $private);
        if ($shared === false || strlen($shared) !== 32) {
            throw new \RuntimeException('The key exchange with the browser failed.');
        }

        $details = openssl_pkey_get_details($private);
        $public = self::pointFromDetails($details);
        if ($public === '') {
            throw new \RuntimeException('The public key of the push could not be read.');
        }

        $salt = random_bytes(16);
        $keyInfo = "WebPush: info\x00" . $public . $recipientPublic;

        // RFC 8291: the PRK comes from the secret of the browser, the IKM
        // from the salt and the two public keys.
        $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
        $ikm = hash_hmac('sha256', $salt . $keyInfo, $prkKey, true);
        $prk = hash_hmac('sha256', $salt, $ikm, true);

        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        $tag = '';
        $encrypted = openssl_encrypt($payload, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($encrypted === false) {
            throw new \RuntimeException('The alert could not be encrypted.');
        }

        // The header of the record: the salt, the record size, the length of
        // the sender's key and the sender's key.
        $header = $salt . pack('N', self::RECORD_SIZE) . chr(strlen($public)) . $public;

        return [
            'ciphertext' => $header . $encrypted . $tag,
            'dh'         => self::base64UrlEncode($recipientPublic),
            'public'     => self::base64UrlEncode($public),
        ];
    }

    /**
     * The DER of a public key on the P-256 curve, built from the raw point
     * the browser sends.
     */
    private static function spki(string $point): string
    {
        return hex2bin('3059301306072A8648CE3D020106082A8648CE3D030107034200') . $point;
    }

    /**
     * The raw uncompressed point (65 bytes) of an EC key.
     *
     * @param array<string,mixed>|false $details
     */
    private static function pointFromDetails($details): string
    {
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            return '';
        }
        $x = (string) $details['ec']['x'];
        $y = (string) $details['ec']['y'];
        if (strlen($x) > 32 || strlen($y) > 32) {
            return '';
        }
        return "\x04" . str_pad($x, 32, "\x00", STR_PAD_LEFT) . str_pad($y, 32, "\x00", STR_PAD_LEFT);
    }

    /* ------------------------------------------------------------------ */
    /* The VAPID token (RFC 8292)                                          */
    /* ------------------------------------------------------------------ */

    /**
     * The signed token the push service asks for.
     */
    private static function vapidToken(string $audience): string
    {
        $private = self::vapidPrivateKeyResource();
        if ($private === false) {
            throw new \RuntimeException('The VAPID private key is not configured.');
        }

        $header = self::base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = self::base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => time() + 12 * 3600,
            'sub' => self::vapidSubject(),
        ]));

        $signingInput = $header . '.' . $payload;
        $signature = '';
        if (!openssl_sign($signingInput, $signature, $private, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('The VAPID token could not be signed.');
        }

        return $signingInput . '.' . self::base64UrlEncode(self::derToRaw($signature));
    }

    /**
     * The VAPID private key as an OpenSSL key.
     *
     * @return resource|object|false
     */
    private static function vapidPrivateKeyResource()
    {
        $raw = self::vapidPrivateKey();
        if ($raw === '') {
            return false;
        }

        // The key in the .env is a PEM. A one-line file cannot hold the
        // newlines, so it may also be the PEM in base64 or with "\n".
        $pem = $raw;
        if (!str_contains($pem, '-----BEGIN')) {
            $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
            if ($decoded !== false && str_contains($decoded, '-----BEGIN')) {
                $pem = $decoded;
            }
        }
        $pem = str_replace('\\n', "\n", $pem);

        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            Logger::warning('The VAPID private key could not be read');
            return false;
        }
        return $key;
    }

    /**
     * The DER signature of OpenSSL into the raw form a JWT wants
     * (the two halves side by side, 32 bytes each).
     */
    private static function derToRaw(string $der): string
    {
        $offset = 0;
        if (ord($der[0]) !== 0x30) {
            return $der;
        }
        $offset = 1;
        if (ord($der[$offset]) >= 0x80) {
            $offset += ord($der[$offset]) - 0x80 + 1;
        } else {
            $offset += 1;
        }
        if (ord($der[$offset]) !== 0x02) {
            return $der;
        }
        $offset += 1;
        $rLength = ord($der[$offset]);
        $offset += 1;
        $r = substr($der, $offset, $rLength);
        $offset += $rLength;
        if (ord($der[$offset]) !== 0x02) {
            return $der;
        }
        $offset += 1;
        $sLength = ord($der[$offset]);
        $offset += 1;
        $s = substr($der, $offset, $sLength);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        if (strlen($r) > 32) {
            $r = substr($r, -32);
        }
        if (strlen($s) > 32) {
            $s = substr($s, -32);
        }
        return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    /* ------------------------------------------------------------------ */
    /* The little helpers                                                   */
    /* ------------------------------------------------------------------ */

    /** @param array<string,mixed> $subscription */
    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $value = strtr($value, '-_', '+/');
        $padded = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode($padded, true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * A credential of the installation.
     */
    private static function credential(string $key): string
    {
        $value = Config::get($key, '');
        return is_string($value) ? trim($value) : '';
    }
}
