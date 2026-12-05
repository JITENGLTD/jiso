<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Uniform JSON envelope for every API response.
 *
 *   success: { "ok": true,  "data": {...}, "meta": {...} }
 *   failure: { "ok": false, "error": { "code": "...", "message": "...", "details": {...} } }
 */
final class Response
{
    public static function json(mixed $data = null, int $status = 200, array $meta = [], array $headers = []): void
    {
        $payload = ['ok' => $status >= 200 && $status < 300];
        if ($data !== null) {
            $payload['data'] = $data;
        }
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        self::send($payload, $status, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /**
     * An error response.
     *
     * The envelope is always {"ok": false, "error": {"code", "message",
     * "details"}} - the details object carries whatever context helps the
     * client, for example {"fields": {"email": "..."}} for a validation
     * failure.
     *
     * @param array<string,mixed> $details
     */
    public static function error(string $code, string $message, int $status = 400, array $details = [], array $headers = []): void
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        $payload = ['ok' => false, 'error' => $error];
        self::send($payload, $status, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function html(string $html, int $status = 200, array $headers = []): void
    {
        self::send($html, $status, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200, array $headers = []): void
    {
        self::send($text, $status, $headers + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function redirect(string $location, int $status = 302): void
    {
        self::send('', $status, ['Location' => $location]);
    }

    /**
     * Stream a file from disk (media delivery). Supports HTTP range requests so
     * video/audio can be seeked in Safari and Android browsers.
     */
    public static function file(string $path, string $mime, array $headers = [], bool $download = false): void
    {
        if (!is_file($path)) {
            self::error('NOT_FOUND', 'File not found.', 404);
            return;
        }
        $size = filesize($path) ?: 0;
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            self::error('INTERNAL_ERROR', 'Unable to open file.', 500);
            return;
        }

        $headers['Content-Type'] = $mime;
        $headers['Accept-Ranges'] = 'bytes';
        $headers['Content-Length'] = (string) $size;
        if ($download) {
            $headers['Content-Disposition'] = 'attachment; filename="' . basename($path) . '"';
        }

        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range !== '' && $size > 0 && preg_match('/bytes=(\d*)-(\d*)/', $range, $m) === 1) {
            if ($m[1] !== '') {
                $start = (int) $m[1];
                if ($m[2] !== '') {
                    $end = min((int) $m[2], $size - 1);
                }
            } else {
                // suffix range: bytes=-N
                $length = (int) $m[2];
                $start = max(0, $size - $length);
            }
            if ($start > $end || $start >= $size) {
                fclose($handle);
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                return;
            }
            $status = 206;
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
            $headers['Content-Length'] = (string) ($end - $start + 1);
        }

        http_response_code($status);
        foreach ($headers as $key => $value) {
            header($key . ': ' . $value);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            fseek($handle, $start);
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($handle)) {
                $chunk = fread($handle, (int) min(262144, $remaining));
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        }
        fclose($handle);
    }

    private static function send(mixed $payload, int $status, array $headers): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            foreach ($headers as $key => $value) {
                header($key . ': ' . $value);
            }
        }
        if (is_string($payload)) {
            echo $payload;
            return;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
