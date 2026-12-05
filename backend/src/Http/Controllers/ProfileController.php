<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Profile\ProfileContentService;

/**
 * The creations of a person.
 *
 * The profile of somebody carries three tabs next to the posts: the statuses
 * they published, the media they shared and the groups they are in. Each tab
 * has its own endpoint so the client only loads what the reader opens.
 *
 * The rules are the rules of the whole application and they live in
 * ProfileContentService:
 *
 *  - a status is only there while it has not expired, and only the people
 *    it was shared with may see it;
 *  - the media is the media of the posts and the statuses the viewer may
 *    see - the public ones, and the ones for the contacts when the viewer
 *    and the person are friends;
 *  - a group is shown when it is a public group, or when the viewer is in
 *    it as well.
 */
final class ProfileController extends Controller
{
    /**
     * GET /api/v1/users/{id}/statuses
     */
    public function statuses(Request $request, array $params): array
    {
        $this->requireFeature('contacts.view_profile');
        [$userId, $viewerId] = $this->pair($params);

        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 30, 60);

        // One extra row tells the client that there is a next page.
        $items = ProfileContentService::statuses($userId, $viewerId, $limit + 1, $offset);
        $hasMore = count($items) > $limit;
        if ($hasMore) {
            $items = array_slice($items, 0, $limit);
        }

        $total = $offset + count($items) + ($hasMore ? 1 : 0);

        return $this->collection($items, $total, $limit, $offset);
    }

    /**
     * GET /api/v1/users/{id}/media
     *
     * The media is sorted into images, videos and sound (the podcasts).
     */
    public function media(Request $request, array $params): array
    {
        $this->requireFeature('contacts.view_profile');
        [$userId, $viewerId] = $this->pair($params);

        $media = ProfileContentService::media($userId, $viewerId);
        $images = $media['images'] ?? [];
        $videos = $media['videos'] ?? [];
        $audio  = $media['audio'] ?? [];

        return [
            'images' => $images,
            'videos' => $videos,
            'audio'  => $audio,
            '_meta'  => [
                'total' => count($images) + count($videos) + count($audio),
                'images' => count($images),
                'videos' => count($videos),
                'audio'  => count($audio),
            ],
        ];
    }

    /**
     * GET /api/v1/users/{id}/groups
     */
    public function groups(Request $request, array $params): array
    {
        $this->requireFeature('contacts.view_profile');
        [$userId, $viewerId] = $this->pair($params);

        $items = ProfileContentService::groups($userId, $viewerId);

        return [
            'items' => $items,
            '_meta' => ['total' => count($items)],
        ];
    }

    /**
     * The person whose profile is being opened and the reader.
     *
     * @return array{0:int,1:int}
     */
    private function pair(array $params): array
    {
        $userId   = (int) ($params['id'] ?? 0);
        $viewerId = $this->userId();

        if ($userId <= 0) {
            throw HttpException::notFound('User not found.');
        }
        // A blocked person is invisible in both directions.
        if ($this->isBlocked($viewerId, $userId)) {
            throw HttpException::notFound('User not found.');
        }
        if ($this->findUser($userId) === null) {
            throw HttpException::notFound('User not found.');
        }

        return [$userId, $viewerId];
    }
}
