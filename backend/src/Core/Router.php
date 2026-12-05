<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Front-controller router.
 *
 * Route options
 *   auth      true | false   require a bearer token (default: false)
 *   features  string[]       feature flags that must be enabled for the caller
 *   roles     string[]        roles allowed to call the endpoint
 *   perms     string[]        permissions required to call the endpoint
 *   rate      string         rate-limit bucket name (see config/rate_limits.php)
 *   csrf      true           verify the CSRF token (cookie-authenticated calls)
 */
final class Router
{
    /** @var array<int,array<string,mixed>> */
    private array $routes = [];
    private array $groupDefaults = [];

    /**
     * The router of this request.
     *
     * It is kept so that a controller can read the table of the endpoints
     * without building the table a second time.
     */
    private static ?self $instance = null;

    public static function setInstance(self $router): void
    {
        self::$instance = $router;
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function add(string $method, string $path, mixed $handler, array $options = []): void
    {
        $options = array_merge($this->groupDefaults, $options);
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => self::normalise($path),
            'regex' => self::compile($path),
            'handler' => $handler,
            'options' => $options,
        ];
    }

    public function get(string $path, mixed $handler, array $options = []): void
    {
        $this->add('GET', $path, $handler, $options);
    }

    public function post(string $path, mixed $handler, array $options = []): void
    {
        $this->add('POST', $path, $handler, $options);
    }

    public function put(string $path, mixed $handler, array $options = []): void
    {
        $this->add('PUT', $path, $handler, $options);
    }

    public function patch(string $path, mixed $handler, array $options = []): void
    {
        $this->add('PATCH', $path, $handler, $options);
    }

    public function delete(string $path, mixed $handler, array $options = []): void
    {
        $this->add('DELETE', $path, $handler, $options);
    }

    /** Apply shared options to every route registered inside the callback. */
    public function group(array $defaults, callable $callback): void
    {
        $previous = $this->groupDefaults;
        $this->groupDefaults = array_merge($previous, $defaults);
        $callback($this);
        $this->groupDefaults = $previous;
    }

    public static function normalise(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function compile(string $path): string
    {
        $path = self::normalise($path);
        $pattern = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $path);
        return '#^' . $pattern . '$#';
    }

    /** @return array<int,array<string,mixed>> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request): void
    {
        $path = self::normalise($request->path());
        $method = $request->method();
        $pathMatched = false;
        $allowed = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            $allowed[] = $route['method'];
            if ($route['method'] !== $method && !($method === 'HEAD' && $route['method'] === 'GET')) {
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (!is_int($key)) {
                    $params[$key] = $value;
                }
            }
            $this->run($route, $request, $params);
            return;
        }

        if ($pathMatched) {
            header('Allow: ' . implode(', ', array_unique($allowed)));
            $this->fail($request, 405, 'METHOD_NOT_ALLOWED', 'That method is not allowed for this endpoint.');
            return;
        }
        $this->fail($request, 404, 'NOT_FOUND', 'Endpoint not found.');
    }

    private function run(array $route, Request $request, array $params): void
    {
        $options = $route['options'];

        // 1. Authentication
        $requiresAuth = (bool) ($options['auth'] ?? false);
        if ($requiresAuth && Auth::user() === null) {
            $this->fail($request, 401, 'UNAUTHENTICATED', 'Sign in to continue.');
            return;
        }

        // 2. CSRF for cookie-authenticated, state-changing browser calls.
        if (($options['csrf'] ?? false) && in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if ($request->bearerToken() === null && !Csrf::validate($request)) {
                $this->fail($request, 419, 'CSRF_FAILED', 'Your session token expired. Please refresh the page.');
                return;
            }
        }

        // 3. Role check
        $roles = (array) ($options['roles'] ?? []);
        if ($roles !== [] && Auth::user() !== null && !in_array(Auth::role(), $roles, true)) {
            $this->fail($request, 403, 'FORBIDDEN', 'Your role does not allow this action.');
            return;
        }

        // 4. Permission check (RBAC).
        $perms = (array) ($options['perms'] ?? []);
        if ($perms !== [] && Auth::id() !== null) {
            foreach ($perms as $perm) {
                if (!\App\Domain\Rbac\RbacService::can(Auth::id(), $perm)) {
                    $this->fail($request, 403, 'FORBIDDEN', 'You do not have the required permission.', [
                        'permission' => $perm,
                    ]);
                    return;
                }
            }
        }

        // 5. Feature flags - enforced server side on every call.
        $features = (array) ($options['features'] ?? []);
        if ($features !== []) {
            try {
                FeatureGate::assertAll($features, Auth::id());
            } catch (HttpException $e) {
                $this->failWithException($request, $e);
                return;
            }
        }

        // 5. Legal acceptance - the app is unusable until the current Terms
        //    have been accepted.
        if (($options['terms'] ?? false) && Auth::id() !== null) {
            if (\App\Domain\Terms::needsAcceptance(Auth::id())) {
                $this->fail($request, 403, 'TERMS_REQUIRED', 'Please accept the updated Terms and Conditions to continue.', [
                    'page_key' => \App\Domain\Terms::PAGE_TERMS,
                    'version' => \App\Domain\Terms::currentVersion(),
                ]);
                return;
            }
        }

        // 6. Rate limiting
        $bucket = $options['rate'] ?? null;
        if ($bucket !== null) {
            $identity = Auth::id() !== null ? 'u' . Auth::id() : 'ip' . $request->ip();
            if (!RateLimiter::hit((string) $bucket, $identity)) {
                $retry = RateLimiter::bucket((string) $bucket)['window'];
                $this->fail($request, 429, 'RATE_LIMITED', 'You are going a bit fast. Please try again shortly.', ['retry_after' => $retry]);
                return;
            }
        }

        // 7. Handler
        try {
            $handler = $route['handler'];
            if (is_array($handler)) {
                [$class, $method] = $handler;
                $controller = new $class();
                $result = $controller->{$method}($request, $params);
            } else {
                $result = $handler($request, $params);
            }
        } catch (HttpException $e) {
            $this->failWithException($request, $e);
            return;
        } catch (\Throwable $e) {
            Logger::error('Unhandled exception', [
                'path' => $request->path(),
                'method' => $request->method(),
                'type' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
                'trace' => Logger::trace($e),
            ]);
            $this->fail($request, 500, 'INTERNAL_ERROR', 'Something went wrong on our side. Please try again.');
            return;
        }

        // A controller may return a "_meta" key which is lifted into the
        // envelope's meta object (pagination, cursors, counters), and a
        // "_status" key to choose the HTTP status (201 for a creation).
        if (is_array($result) && (array_key_exists('_meta', $result) || array_key_exists('_status', $result))) {
            $meta = $result['_meta'] ?? [];
            $status = (int) ($result['_status'] ?? 200);
            unset($result['_meta'], $result['_status']);
            Response::json($result === [] ? null : $result, $status, is_array($meta) ? $meta : []);
            return;
        }

        if ($result instanceof RawResponse) {
            http_response_code($result->status);
            foreach ($result->headers as $key => $value) {
                header($key . ': ' . $value);
            }
            if ($result->streamer !== null) {
                ($result->streamer)();
                return;
            }
            echo $result->body;
            return;
        }
        Response::json($result);
    }

    private function isApiRequest(Request $request): bool
    {
        if (str_starts_with($request->path(), '/api/')) {
            return true;
        }
        // XHR / fetch calls sent by the JS client always include this header.
        $accept = $request->header('accept') ?? '';
        return str_contains($accept, 'application/json');
    }

    private function fail(Request $request, int $status, string $code, string $message, array $details = []): void
    {
        if ($this->isApiRequest($request)) {
            Response::error($code, $message, $status, $details);
            return;
        }
        // For browser navigations to SPA routes (e.g. a direct /feed reload),
        // serve the app shell so the JS router can handle auth and redirects.
        $shell = dirname(__DIR__, 2) . '/public/app.html';
        if (is_file($shell)) {
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
            echo file_get_contents($shell);
            return;
        }
        Response::html(
            '<!doctype html><html><head><meta charset="utf-8"><title>' . $status . '</title>'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="font-family:system-ui,sans-serif;padding:40px;text-align:center">'
            . '<h1>' . $status . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES) . '</p>'
            . '<p><a href="/">Back to the app</a></p></body></html>',
            $status
        );
    }

    private function failWithException(Request $request, HttpException $e): void
    {
        $details = $e->details();
        if ($e->status() === 401) {
            $details['code'] = $e->errorCode();
        }
        if ($this->isApiRequest($request)) {
            Response::error($e->errorCode(), $e->getMessage(), $e->status(), $details);
            return;
        }
        $this->fail($request, $e->status(), $e->errorCode(), $e->getMessage());
    }
}
