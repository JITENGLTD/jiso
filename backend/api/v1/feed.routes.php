<?php
declare(strict_types=1);

use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Http\Controllers\FeedController;

/**
 * Feed routes: posts, comments, reactions and the explore page.
 *
 * The canonical prefix of the API is /api/v1 (see api/v1/routes.php); the
 * module is mounted on the short form as well so both spellings work.
 */
return function (Router $router): void {
    $mount = static function (string $prefix, bool $shortForm) use ($router): void {
        // The short form is not below /api/, so the router would answer with
        // an HTML page on an error. The wrapper keeps the JSON promise.
        $handler = static function (string $method) use ($shortForm): callable {
            if (!$shortForm) {
                return static fn(Request $request, array $params): mixed => (new FeedController())->{$method}($request, $params);
            }
            return static function (Request $request, array $params) use ($method): mixed {
                try {
                    return (new FeedController())->{$method}($request, $params);
                } catch (HttpException $e) {
                    Response::error($e->errorCode(), $e->getMessage(), $e->status(), $e->details());
                    return new RawResponse('', $e->status());
                }
            };
        };

        // --- Posts -----------------------------------------------------
        $router->post($prefix . '/posts', $handler('create'), [
            'auth' => true,
            'features' => ['feed.posts'],
            'rate' => 'post',
        ]);
        $router->get($prefix . '/feed', $handler('feed'), ['auth' => true, 'rate' => 'api']);
        $router->get($prefix . '/explore', $handler('explore'), [
            'auth' => true,
            'features' => ['feed.explore'],
            'rate' => 'api',
        ]);
        $router->get($prefix . '/users/{id}/posts', $handler('userPosts'), ['auth' => true, 'rate' => 'api']);

        $router->get($prefix . '/posts/{id}', $handler('show'), ['auth' => true, 'rate' => 'api']);
        $router->patch($prefix . '/posts/{id}', $handler('update'), [
            'auth' => true,
            'features' => ['feed.posts'],
            'rate' => 'post',
        ]);
        $router->delete($prefix . '/posts/{id}', $handler('destroy'), ['auth' => true, 'rate' => 'post']);

        // --- Sharing a post ---------------------------------------------
        // The static path comes before /posts/{id}, so it is not swallowed.
        $router->get($prefix . '/share/targets', $handler('shareTargets'), ['auth' => true, 'rate' => 'api']);
        $router->post($prefix . '/posts/{id}/share', $handler('share'), [
            'auth' => true,
            'features' => ['feed.posts'],
            'rate' => 'post',
        ]);

        // --- Reactions on posts ----------------------------------------
        $router->post($prefix . '/posts/{id}/reactions', $handler('react'), [
            'auth' => true,
            'features' => ['feed.reactions'],
            'rate' => 'reaction',
        ]);
        $router->delete($prefix . '/posts/{id}/reactions', $handler('unreact'), [
            'auth' => true,
            'features' => ['feed.reactions'],
            'rate' => 'reaction',
        ]);

        // --- Comments ---------------------------------------------------
        $router->get($prefix . '/posts/{id}/comments', $handler('comments'), ['auth' => true, 'rate' => 'api']);
        $router->post($prefix . '/posts/{id}/comments', $handler('comment'), [
            'auth' => true,
            'features' => ['feed.comments'],
            'rate' => 'comment',
        ]);
        $router->patch($prefix . '/comments/{id}', $handler('updateComment'), [
            'auth' => true,
            'features' => ['feed.comments'],
            'rate' => 'comment',
        ]);
        $router->delete($prefix . '/comments/{id}', $handler('destroyComment'), [
            'auth' => true,
            'rate' => 'comment',
        ]);

        // --- Reactions on comments ---------------------------------------
        $router->post($prefix . '/comments/{id}/reactions', $handler('reactComment'), [
            'auth' => true,
            'features' => ['feed.reactions'],
            'rate' => 'reaction',
        ]);
        $router->delete($prefix . '/comments/{id}/reactions', $handler('unreactComment'), [
            'auth' => true,
            'features' => ['feed.reactions'],
            'rate' => 'reaction',
        ]);
    };

    $mount('/api/v1', false);
    $mount('', true);
};
