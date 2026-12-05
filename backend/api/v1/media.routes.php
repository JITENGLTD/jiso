<?php
declare(strict_types=1);

use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Http\Controllers\MediaController;

/**
 * Media routes.
 *
 * The canonical prefix of the API is /api/v1 (see api/v1/routes.php); the
 * module is mounted on /media as well so the short form of the endpoint
 * works too.
 *
 * The file and the thumbnail may be fetched with the bearer token or with the
 * signed token of `signed_url`, therefore they are not guarded by the router -
 * the controller decides who is allowed to see the bytes.
 */
return function (Router $router): void {
    $mount = static function (string $prefix, bool $shortForm) use ($router): void {
        // The short form is not below /api/, so the router would answer with
        // an HTML page. The API contract is the JSON envelope - the wrapper
        // below keeps that promise for both forms.
        $handler = static function (string $method) use ($shortForm): callable {
            if (!$shortForm) {
                return static fn(Request $request, array $params): mixed => (new MediaController())->{$method}($request, $params);
            }
            return static function (Request $request, array $params) use ($method): mixed {
                try {
                    return (new MediaController())->{$method}($request, $params);
                } catch (HttpException $e) {
                    Response::error($e->errorCode(), $e->getMessage(), $e->status(), $e->details());
                    return new RawResponse('', $e->status());
                }
            };
        };

        // The concrete routes come first: /media/{id} would otherwise swallow
        // /media/quota and /media/voice.
        $router->post($prefix . '/media', $handler('upload'), [
            'auth' => true,
            'features' => ['chat.media'],
            'rate' => 'media',
        ]);
        $router->post($prefix . '/media/voice', $handler('voice'), [
            'auth' => true,
            'features' => ['chat.voice_notes'],
            'rate' => 'media',
        ]);
        $router->get($prefix . '/media/quota', $handler('quota'), ['auth' => true]);

        $router->get($prefix . '/media/{id}', $handler('show'), ['auth' => true]);
        $router->get($prefix . '/media/{id}/file', $handler('file'), ['auth' => false, 'rate' => 'api']);
        $router->get($prefix . '/media/{id}/thumb', $handler('thumb'), ['auth' => false, 'rate' => 'api']);
        $router->delete($prefix . '/media/{id}', $handler('destroy'), ['auth' => true]);
    };

    $mount('/api/v1', false);
    $mount('', true);
};
