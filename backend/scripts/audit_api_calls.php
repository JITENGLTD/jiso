<?php
declare(strict_types=1);

/**
 * Cross-check: every API call the front end makes must exist on the server.
 *
 * The front end calls the API with a template like "/conversations/{id}/messages"
 * replaced by a value ("/conversations/12/messages"). This script lists every
 * route of the server, extracts every api.get/api.post/... call of the browser
 * code and reports the calls that no route answers.
 *
 *     php scripts/audit_api_calls.php
 */

$appRoot = dirname(__DIR__);

require $appRoot . '/src/bootstrap.php';

use App\Core\Router;

$router = require $appRoot . '/api/v1/routes.php';

/** @var array<int,array{method:string,path:string}> $routes */
$routes = [];
foreach ($router->routes() as $route) {
    $routes[] = [
        'method' => strtoupper((string) ($route['method'] ?? 'GET')),
        'path'   => (string) ($route['path'] ?? ''),
    ];
}

/**
 * Turns a route pattern into a matcher: "/api/v1/users/{id}" matches
 * "/api/v1/users/12".
 */
$toRegex = static function (string $pattern): string {
    $quoted = preg_quote($pattern, '#');
    $quoted = (string) preg_replace('#\\\\\{[A-Za-z_][A-Za-z0-9_]*\\\\\}#', '[^/]+', $quoted);
    $quoted = (string) preg_replace('#\\*#', '[^/]+', $quoted);
    return '#^' . $quoted . '$#';
};

$compiled = [];
foreach ($routes as $route) {
    $compiled[] = ['method' => $route['method'], 'regex' => $toRegex($route['path']), 'path' => $route['path']];
}

/* ------------------------------------------------------------------ */
/* 1. Collect the calls of the browser code                           */
/* ------------------------------------------------------------------ */

$calls = [];
$jsFiles = [];
$directory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appRoot . '/public/assets/js'));
foreach ($directory as $file) {
    if ($file->isFile() && $file->getExtension() === 'js') {
        $jsFiles[] = $file->getPathname();
    }
}
sort($jsFiles);

/**
 * Reads the first argument of an api.<method>(...) call and rebuilds the
 * path. A path can be a plain string, a concatenation ("/a/" + id + "/b") or
 * a template literal ("/a/${id}/b"). The dynamic parts become "*".
 */
function readCallPath(string $source, int $start): ?array
{
    // Find the opening parenthesis of the call.
    $open = strpos($source, '(', $start);
    if ($open === false) {
        return null;
    }
    // Only the first argument is the path; the rest is the body.
    $depth = 0;
    $quote = null;
    $end = null;
    $length = strlen($source);
    for ($i = $open; $i < $length; $i++) {
        $char = $source[$i];
        if ($quote !== null) {
            if ($char === '\\' && $quote !== '`') {
                $i++;
                continue;
            }
            if ($char === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($char === '"' || $char === "'" || $char === '`') {
            $quote = $char;
            continue;
        }
        if ($char === '(' || $char === '[' || $char === '{') {
            $depth++;
            continue;
        }
        if ($char === ')' || $char === ']' || $char === '}') {
            $depth--;
            if ($depth === 0 && $char === ')') {
                $end = $i;
                break;
            }
            continue;
        }
        if ($char === ',' && $depth === 1) {
            $end = $i;
            break;
        }
    }
    if ($end === null) {
        return null;
    }
    $argument = substr($source, $open + 1, $end - $open - 1);

    // Split the argument into literal parts and dynamic gaps.
    $parts = [];
    $quote = null;
    $buffer = '';
    $length = strlen($argument);
    for ($i = 0; $i < $length; $i++) {
        $char = $argument[$i];
        if ($quote !== null) {
            if ($char === '\\' && $quote !== '`') {
                $buffer .= $char . ($argument[$i + 1] ?? '');
                $i++;
                continue;
            }
            if ($char === $quote) {
                $quote = null;
                $parts[] = ['literal', $buffer];
                $buffer = '';
                continue;
            }
            $buffer .= $char;
            continue;
        }
        if ($char === '"' || $char === "'" || $char === '`') {
            $quote = $char;
            $buffer = '';
            continue;
        }
        // Anything outside a literal is a dynamic value.
        if (trim($char) !== '' && ($parts === [] || $parts[count($parts) - 1][0] !== 'dynamic')) {
            $parts[] = ['dynamic', ''];
        }
    }

    $path = '';
    foreach ($parts as $part) {
        if ($part[0] === 'dynamic') {
            if (!str_ends_with($path, '*')) {
                $path .= '*';
            }
            continue;
        }
        $text = (string) preg_replace('#\$\{[^}]*\}#', '*', $part[1]);
        $path .= $text;
    }
    $path = (string) preg_replace('#\*+#', '*', $path);
    if ($path === '' || $path === '*' || !str_starts_with($path, '/')) {
        return null;
    }
    return ['path' => $path, 'argument' => $argument];
}

foreach ($jsFiles as $file) {
    $source = (string) file_get_contents($file);
    $relative = substr($file, strlen($appRoot) + 1);
    $pattern = '/\bapi\s*\.\s*(get|post|put|patch|del|delete|upload|request)\s*\(/i';
    if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
        continue;
    }
    foreach ($matches[1] as $index => $methodMatch) {
        $method = strtoupper((string) $methodMatch[0]);
        // api.del() and api.upload() are helpers: del is a DELETE, upload a POST.
        $method = $method === 'DEL' ? 'DELETE' : ($method === 'UPLOAD' ? 'POST' : $method);
        if ($method === 'REQUEST') {
            // api.request({method: 'POST', url: '/x'}) - the method is inside.
            $start = (int) $matches[0][$index][1];
            $window = substr($source, $start, 220);
            if (preg_match('/method\s*:\s*[`\'"]([A-Z]+)[`\'"]/', $window, $inner) !== 1) {
                continue;
            }
            $method = $inner[1];
            $url = preg_match('/url\s*:\s*[`\'"]([^`\'"]+)[`\'"]/', $window, $urlMatch) === 1 ? $urlMatch[1] : '';
            if ($url === '') {
                continue;
            }
            $calls[] = [
                'method' => $method,
                'path'   => $url,
                'file'   => $relative,
                'line'   => substr_count(substr($source, 0, $start), "\n") + 1,
            ];
            continue;
        }
        $start = (int) $matches[0][$index][1];
        $parsed = readCallPath($source, $start);
        if ($parsed === null) {
            continue;
        }
        $calls[] = [
            'method' => $method,
            'path'   => $parsed['path'],
            'file'   => $relative,
            'line'   => substr_count(substr($source, 0, $start), "\n") + 1,
        ];
    }
}

/* ------------------------------------------------------------------ */
/* 2. Match                                                             */
/* ------------------------------------------------------------------ */

$missing = [];
$matched = 0;
foreach ($calls as $call) {
    $target = '/api/v1' . $call['path'];
    $found = false;
    $pathExists = false;
    foreach ($compiled as $route) {
        if (preg_match($route['regex'], $target) !== 1) {
            continue;
        }
        $pathExists = true;
        if ($route['method'] === $call['method']) {
            $found = true;
            break;
        }
    }
    if ($found) {
        $matched++;
        continue;
    }
    $missing[] = $call + ['pathExists' => $pathExists];
}

/* ------------------------------------------------------------------ */
/* 3. Report                                                            */
/* ------------------------------------------------------------------ */

printf("Routes on the server : %d\n", count($routes));
printf("API calls in the UI  : %d\n", count($calls));
printf("Calls with a route   : %d\n", $matched);
printf("Calls without a route: %d\n\n", count($missing));

if ($missing !== []) {
    echo "The front end calls these endpoints that the server does not answer:\n\n";
    foreach ($missing as $call) {
        printf(
            "  %-6s %-52s %s:%d%s\n",
            $call['method'],
            $call['path'],
            $call['file'],
            $call['line'],
            $call['pathExists'] ? '   <- the path exists, the method does not' : ''
        );
    }
    echo "\n";
    exit(1);
}

echo "Every front end call is answered by a route.\n";
exit(0);
