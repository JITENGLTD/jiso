<?php
declare(strict_types=1);

namespace App\Domain\Calls;

use App\Core\Cache;
use App\Core\Config;
use App\Core\Logger;

/**
 * ICE server configuration (STUN + TURN).
 *
 * The browser never receives a TURN credential from the HTML or from a
 * bundled JavaScript file: it asks this service for a short lived
 * credential. Credentials are either configured statically on the server or
 * fetched from the hosted TURN provider (Metered / Twilio / Cloudflare) and
 * cached for TURN_CREDENTIAL_TTL seconds.
 *
 * The class never throws: a broken TURN provider must degrade the call to
 * "STUN only", never to a 500.
 */
final class IceService
{
    public const PROVIDER_STATIC    = 'static';
    public const PROVIDER_METERED   = 'metered';
    public const PROVIDER_TWILIO    = 'twilio';
    public const PROVIDER_CLOUDFLARE = 'cloudflare';

    /** Seconds we wait for the TURN provider before giving up. */
    private const PROVIDER_TIMEOUT = 4;

    /**
     * The ICE configuration handed to the browser.
     *
     * @return array<string,mixed>
     */
    public static function config(): array
    {
        $iceServers = [];

        foreach (self::stunUrls() as $url) {
            $iceServers[] = ['urls' => [$url]];
        }

        $turn = self::turnServer();
        $turnAvailable = false;
        if ($turn !== null) {
            $iceServers[] = $turn;
            $turnAvailable = true;
        }

        return [
            'iceServers'     => $iceServers,
            'turn_available' => $turnAvailable,
            'ttl'            => max(60, (int) Config::int('TURN_CREDENTIAL_TTL', 3600)),
        ];
    }

    /**
     * The STUN servers configured for this deployment.
     *
     * @return array<int,string>
     */
    public static function stunUrls(): array
    {
        $raw = Config::str('STUN_URLS', 'stun:stun.l.google.com:19302');
        $urls = [];
        foreach (explode(',', $raw) as $url) {
            $url = trim($url);
            if ($url !== '') {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    /**
     * The TURN server with its short lived credentials (null when none).
     *
     * @return array<string,mixed>|null
     */
    public static function turnServer(): ?array
    {
        $provider = strtolower(trim(Config::str('TURN_PROVIDER', self::PROVIDER_STATIC)));

        if ($provider === self::PROVIDER_STATIC) {
            $static = self::staticTurnServer();
            if ($static !== null) {
                return $static;
            }
            // Fall through: an administrator may have configured the hosted
            // provider keys but left TURN_PROVIDER on its default.
            $provider = self::detectHostedProvider();
            if ($provider === null) {
                return null;
            }
        }

        return self::hostedTurnServer($provider);
    }

    /**
     * A statically configured TURN server (no provider round trip).
     *
     * @return array<string,mixed>|null
     */
    private static function staticTurnServer(): ?array
    {
        $urls = [];
        foreach (explode(',', Config::str('TURN_URLS', '')) as $url) {
            $url = trim($url);
            if ($url !== '') {
                $urls[] = $url;
            }
        }
        if ($urls === []) {
            return null;
        }

        $server = ['urls' => $urls];
        $user = Config::str('TURN_STATIC_USER', '');
        $credential = Config::str('TURN_STATIC_CRED', '');
        if ($user !== '') {
            $server['username'] = $user;
            $server['credential'] = $credential;
        }
        return $server;
    }

    /** Guess the hosted provider from the configured keys. */
    private static function detectHostedProvider(): ?string
    {
        foreach ([self::PROVIDER_METERED, self::PROVIDER_TWILIO, self::PROVIDER_CLOUDFLARE] as $provider) {
            if (Config::str('TURN_API_URL', '') !== '' && Config::str('TURN_API_KEY', '') !== '') {
                return $provider;
            }
        }
        return null;
    }

    /**
     * Fetch (and cache) the credentials of a hosted TURN provider.
     *
     * @return array<string,mixed>|null
     */
    private static function hostedTurnServer(string $provider): ?array
    {
        $ttl = max(60, (int) Config::int('TURN_CREDENTIAL_TTL', 3600));

        // The credentials are cached so we do not hammer the provider API on
        // every single call setup.
        $cached = Cache::remember('ice:turn:credentials', $ttl, static function () use ($provider): ?array {
            return self::requestProvider($provider);
        });

        return is_array($cached) ? $cached : null;
    }

    /**
     * Ask the hosted provider for a TURN credential.
     *
     * @return array<string,mixed>|null
     */
    private static function requestProvider(string $provider): ?array
    {
        try {
            $apiUrl = trim(Config::str('TURN_API_URL', ''));
            $apiKey = trim(Config::str('TURN_API_KEY', ''));
            $apiSecret = trim(Config::str('TURN_API_SECRET', ''));
            if ($apiUrl === '' || $apiKey === '') {
                return null;
            }

            $ttl = max(60, (int) Config::int('TURN_CREDENTIAL_TTL', 3600));

            [$url, $method, $headers, $body] = match ($provider) {
                self::PROVIDER_METERED => [
                    $apiUrl . (str_contains($apiUrl, '?') ? '&' : '?') . http_build_query(['api_key' => $apiKey, 'api_secret' => $apiSecret]),
                    'GET',
                    ['Accept: application/json'],
                    null,
                ],
                self::PROVIDER_TWILIO => [
                    $apiUrl !== '' ? $apiUrl : 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($apiKey) . '/Tokens.json',
                    'POST',
                    [
                        'Accept: application/json',
                        'Authorization: Basic ' . base64_encode($apiKey . ':' . $apiSecret),
                    ],
                    http_build_query(['TokenType' => 'turn', 'Ttl' => (string) $ttl]),
                ],
                self::PROVIDER_CLOUDFLARE => [
                    $apiUrl !== '' ? $apiUrl : 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode($apiKey) . '/calls/turn_credentials',
                    'POST',
                    [
                        'Accept: application/json',
                        'Authorization: Bearer ' . $apiSecret,
                        'Content-Type: application/json',
                    ],
                    json_encode(['ttl' => $ttl]),
                ],
                default => ['', '', [], null],
            };

            if ($url === '') {
                return null;
            }

            $raw = self::http($url, $method, $headers, $body);
            if ($raw === null || $raw === '') {
                Logger::warning('TURN provider returned no credentials', ['provider' => $provider]);
                return null;
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                Logger::warning('TURN provider returned invalid JSON', ['provider' => $provider]);
                return null;
            }

            $server = self::parseProviderResponse($decoded);
            if ($server === null) {
                Logger::warning('TURN provider response contained no ice server', ['provider' => $provider]);
            }
            return $server;
        } catch (\Throwable $e) {
            // A TURN outage must never break the call setup.
            Logger::warning('TURN provider request failed', ['provider' => $provider, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Normalise the different provider payloads into one ICE server entry.
     *
     * @param array<string,mixed> $decoded
     *
     * @return array<string,mixed>|null
     */
    private static function parseProviderResponse(array $decoded): ?array
    {
        $servers = $decoded['ice_servers'] ?? $decoded['iceServers'] ?? null;

        if (is_array($servers) && isset($servers[0]) && is_array($servers[0])) {
            $first = $servers[0];
            $urls = $first['urls'] ?? $first['url'] ?? null;
            $urls = is_array($urls) ? $urls : ($urls === null ? [] : [$urls]);
            if ($urls === []) {
                return null;
            }
            $server = ['urls' => array_values($urls)];
            if (isset($first['username'])) {
                $server['username'] = (string) $first['username'];
            }
            if (isset($first['credential'])) {
                $server['credential'] = (string) $first['credential'];
            }
            return $server;
        }

        // Twilio returns {ice_servers: {turn: url, stun: url}, username, password}
        if (is_array($servers) && isset($servers['turn'])) {
            $urls = [];
            foreach (['turn', 'stun'] as $scheme) {
                if (isset($servers[$scheme])) {
                    $urls[] = (string) $servers[$scheme];
                }
            }
            if ($urls === []) {
                return null;
            }
            $server = ['urls' => $urls];
            if (isset($decoded['username'])) {
                $server['username'] = (string) $decoded['username'];
            }
            if (isset($decoded['password'])) {
                $server['credential'] = (string) $decoded['password'];
            } elseif (isset($decoded['credential'])) {
                $server['credential'] = (string) $decoded['credential'];
            }
            return $server;
        }

        return null;
    }

    /**
     * Minimal HTTP client (cURL when available, streams otherwise).
     *
     * @param array<int,string> $headers
     */
    private static function http(string $url, string $method, array $headers, ?string $body): ?string
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) {
                return null;
            }
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::PROVIDER_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::PROVIDER_TIMEOUT,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CUSTOMREQUEST => $method,
            ]);
            if ($body !== null && $body !== '') {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
            }
            $response = curl_exec($handle);
            $error = curl_error($handle);
            curl_close($handle);
            if ($response === false) {
                Logger::warning('TURN provider request error', ['error' => $error]);
                return null;
            }
            return (string) $response;
        }

        $context = stream_context_create([
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers),
                'content'       => $body ?? '',
                'timeout'       => self::PROVIDER_TIMEOUT,
                'ignore_errors' => true,
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        return $response === false ? null : $response;
    }
}
