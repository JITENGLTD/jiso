<?php
declare(strict_types=1);

use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Http\Controllers\OriginController;

/**
 * Origin routes: provenance of a piece of content.
 *
 * The canonical prefix of the API is /api/v1 (see api/v1/routes.php); the
 * module is mounted on the short form as well so both spellings work.
 *
 * The concrete routes come first: /origin/{id}/links would otherwise
 * swallow /origin/disputes/mine.
 */
return function (Router $router): void {
    $mount = static function (string $prefix, bool $shortForm) use ($router): void {
        $handler = static function (string $method) use ($shortForm): callable {
            if (!$shortForm) {
                return static fn(Request $request, array $params): mixed => (new OriginController())->{$method}($request, $params);
            }
            return static function (Request $request, array $params) use ($method): mixed {
                try {
                    return (new OriginController())->{$method}($request, $params);
                } catch (HttpException $e) {
                    Response::error($e->errorCode(), $e->getMessage(), $e->status(), $e->details());
                    return new RawResponse('', $e->status());
                }
            };
        };

        // --- The /quote command ------------------------------------------
        $router->post($prefix . '/origin/quote/search', $handler('quoteSearch'), [
            'auth' => true,
            'features' => ['origin.find_quote'],
            'rate' => 'search',
        ]);
        $router->post($prefix . '/origin/quote', $handler('quote'), [
            'auth' => true,
            'features' => ['origin.find_quote'],
            'rate' => 'chat',
        ]);

        // --- The duplicate check (before the upload) ----------------------
        $router->post($prefix . '/origin/check', $handler('check'), [
            'auth' => true,
            'features' => ['origin.tracking'],
            'rate' => 'api',
        ]);

        // --- My disputes ---------------------------------------------------
        $router->get($prefix . '/origin/disputes/mine', $handler('myDisputes'), [
            'auth' => true,
            'features' => ['origin.disputes'],
            'rate' => 'api',
        ]);

        // --- One origin ----------------------------------------------------
        $router->get($prefix . '/origin/{id}', $handler('show'), ['auth' => true, 'rate' => 'api']);
        $router->get($prefix . '/origin/{id}/links', $handler('links'), ['auth' => true, 'rate' => 'api']);
        $router->post($prefix . '/origin/{id}/disputes', $handler('dispute'), [
            'auth' => true,
            'features' => ['origin.disputes'],
            'rate' => 'report',
        ]);
    };

    $mount('/api/v1', false);
    $mount('', true);
};
