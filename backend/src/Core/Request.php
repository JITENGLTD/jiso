<?php
declare(strict_types=1);

namespace App\Core;

/** Normalised HTTP request (works for both the CLI test harness and real SAPI). */
final class Request
{
    private array $query;
    private array $body;
    private array $headers;
    private array $server;

    public function __construct(
        private string $method,
        private string $path,
        array $query = [],
        array $body = [],
        array $headers = [],
        array $server = []
    ) {
        $this->method = strtoupper($method);
        $this->path = '/' . trim($path, '/');
        $this->query = $query;
        $this->body = $body;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->server = $server;
    }

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string) $key, 5)));
                $headers[$name] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $body = $_POST;
        $contentType = $headers['content-type'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            }
        } elseif (str_contains($contentType, 'multipart/form-data')) {
            $body = $_POST;
        }

        return new self($method, $path, $_GET, $body, $headers, $_SERVER);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->body)) {
            return $this->body[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        return $default;
    }

    public function query(string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }
        return $this->query[$key] ?? $default;
    }

    public function intQuery(string $key, int $default = 0): int
    {
        $value = $this->query($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function boolQuery(string $key, bool $default = false): bool
    {
        $value = $this->query($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->body + $this->query;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        return null;
    }

    public function cookie(string $name): ?string
    {
        return $_COOKIE[$name] ?? null;
    }

    public function ip(): string
    {
        // Only trust forwarded headers when explicitly enabled in the config.
        if (Config::bool('TRUST_PROXY', false)) {
            $forwarded = $this->header('x-forwarded-for');
            if ($forwarded !== null && $forwarded !== '') {
                $first = trim(explode(',', $forwarded)[0]);
                if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                    return $first;
                }
            }
        }
        $remote = $this->server['REMOTE_ADDR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        return is_string($remote) ? $remote : '0.0.0.0';
    }

    public function userAgent(): string
    {
        return substr((string) ($this->header('user-agent') ?? ''), 0, 255);
    }

    public function isSecure(): bool
    {
        $https = $this->server['HTTPS'] ?? ($_SERVER['HTTPS'] ?? '');
        if ($https !== '' && strtolower((string) $https) !== 'off') {
            return true;
        }
        if ((int) ($this->server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        if (Config::bool('TRUST_PROXY', false)) {
            $proto = $this->header('x-forwarded-proto');
            if ($proto !== null && strtolower($proto) === 'https') {
                return true;
            }
        }
        return false;
    }

    public function origin(): ?string
    {
        return $this->header('origin');
    }

    public function userAgentParsed(): array
    {
        $ua = strtolower($this->userAgent());
        return [
            'is_mobile' => (bool) preg_match('/(android|iphone|ipad|ipod|mobile)/i', $ua),
            'is_desktop' => (bool) preg_match('/(windows|macintosh|x11|linux)/i', $ua),
            'is_safari' => (bool) preg_match('/safari/i', $ua) && !preg_match('/chrome|chromium|android/i', $ua),
        ];
    }

    public function files(): array
    {
        return $_FILES;
    }

    public function ipKey(): string
    {
        return $this->ip();
    }
}
