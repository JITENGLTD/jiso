<?php
declare(strict_types=1);

namespace App\Core;

/**
 * A small HTTP client for the calls the app makes to other services.
 *
 * The payment gateways are reached from here: the request is sent with cURL,
 * the answer is read as JSON and nothing is thrown - the caller decides what
 * a failure means. A host without the cURL extension gets a clear error
 * instead of a fatal one.
 */
final class Http
{
    /** The default timeout of a call, in seconds. */
    public const TIMEOUT_SECONDS = 20;

    /**
     * Send a JSON request.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,status:int,body:array<string,mixed>,raw:string,error:string}
     */
    public static function json(string $method, string $url, ?array $body = null, array $headers = [], int $timeout = self::TIMEOUT_SECONDS): array
    {
        return self::send($method, $url, $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $headers, $timeout, 'application/json');
    }

    /**
     * Send a form request (Stripe speaks form encoded).
     *
     * @param array<string,string> $fields
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:array<string,mixed>,raw:string,error:string}
     */
    public static function form(string $method, string $url, array $fields, array $headers = [], int $timeout = self::TIMEOUT_SECONDS): array
    {
        return self::send($method, $url, http_build_query($fields), $headers, $timeout, 'application/x-www-form-urlencoded');
    }

    /**
     * Send a request.
     *
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:array<string,mixed>,raw:string,error:string}
     */
    private static function send(string $method, string $url, ?string $body, array $headers, int $timeout, string $contentType): array
    {
        if (!function_exists('curl_init')) {
            return [
                'ok'     => false,
                'status' => 0,
                'body'   => [],
                'raw'    => '',
                'error'  => 'The cURL extension is not available on this server.',
            ];
        }

        $headerList = ['Accept: application/json'];
        if ($body !== null) {
            $headerList[] = 'Content-Type: ' . $contentType;
        }
        foreach ($headers as $name => $value) {
            $headerList[] = $name . ': ' . $value;
        }

        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headerList,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADER         => false,
        ]);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        $raw = $raw === false ? '' : (string) $raw;
        $decoded = $raw === '' ? [] : json_decode($raw, true);

        return [
            'ok'     => $status >= 200 && $status < 300 && $error === '',
            'status' => $status,
            'body'   => is_array($decoded) ? $decoded : [],
            'raw'    => $raw,
            'error'  => $error,
        ];
    }
}
