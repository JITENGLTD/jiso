<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Domain\Legal\HelpService;
use App\Domain\Legal\PagesService;

/**
 * The legal and help module.
 *
 * The pages a user has to read are public, the version history and the
 * publishing tools are reserved for a super administrator, and every user
 * can see which version they have accepted.
 */
final class LegalController extends Controller
{
    /**
     * GET /api/v1/pages
     */
    public function pages(Request $request): array
    {
        return ['pages' => PagesService::list()];
    }

    /**
     * GET /api/v1/pages/{key}
     */
    public function page(Request $request, array $params): array
    {
        $key = (string) $params['key'];
        $page = PagesService::current($key);
        if ($page === null) {
            throw \App\Core\HttpException::notFound('No such page.');
        }

        return $page;
    }

    /**
     * GET /api/v1/pages/{key}/versions - the history of a page.
     */
    public function pageVersions(Request $request, array $params): array
    {
        $page = $this->pagination($request, 25, 100);
        $result = PagesService::versions((string) $params['key'], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/pages/{key} - publish a new version.
     */
    public function publishPage(Request $request, array $params): array
    {
        $data = $this->validate($request, [
            'title' => 'required|string|max:200',
            'body' => 'required|string|max:200000',
            'summary' => 'nullable|string|max:1000',
        ]);

        return PagesService::publish(
            (string) $params['key'],
            (string) $data['title'],
            (string) $data['body'],
            isset($data['summary']) ? (string) $data['summary'] : null,
            $this->userId()
        );
    }

    /**
     * POST /api/v1/pages/{key}/restore-default
     */
    public function restoreDefault(Request $request, array $params): array
    {
        return PagesService::restoreDefault((string) $params['key'], $this->userId());
    }

    /**
     * GET /api/v1/legal/acceptance - what I have accepted.
     */
    public function acceptance(Request $request): array
    {
        return ['acceptance' => PagesService::acceptance($this->userId())];
    }

    /**
     * GET /api/v1/help/articles
     */
    public function helpArticles(Request $request): array
    {
        $page = $this->pagination($request, 25, 100);
        $result = HelpService::articles([
            'q' => (string) $request->query('q', ''),
            'category' => (string) $request->query('category', ''),
        ], $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset'], [
            'categories' => HelpService::categories(),
        ]);
    }

    /**
     * GET /api/v1/help/articles/{slug}
     */
    public function helpArticle(Request $request, array $params): array
    {
        return HelpService::article((string) $params['slug']);
    }

    /**
     * GET /api/v1/languages
     */
    public function languages(Request $request): array
    {
        return ['languages' => HelpService::languages()];
    }
}
