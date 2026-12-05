<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Status\CommunityStatusService;
use App\Domain\Status\StatusService;

/**
 * Community Status endpoints.
 *
 * Verified Community, LGA, State Coordinators, Groups and Organizations
 * publish official status updates visible to members within their
 * jurisdiction.
 */
final class CommunityStatusController extends Controller
{
    /* ------------------------------------------------------------------ */
    /* Publish                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * POST /api/v1/community-statuses - publish a community status.
     */
    public function store(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'publisher_type'     => 'required|string|max:20',
            'publisher_id'       => 'required|integer',
            'jurisdiction_level' => 'required|string|max:20',
            'jurisdiction_id'    => 'required|integer',
            'title'              => 'required|string|max:160',
            'body'               => 'nullable|string|max:2000',
            'media_id'           => 'nullable|integer',
            'expires_in_hours'   => 'nullable|integer|min:1|max:720',
            'is_pinned'          => 'nullable|boolean',
        ]);

        $status = CommunityStatusService::publish($userId, [
            'publisher_type'     => (string) $data['publisher_type'],
            'publisher_id'       => (int) $data['publisher_id'],
            'jurisdiction_level' => (string) $data['jurisdiction_level'],
            'jurisdiction_id'    => (int) $data['jurisdiction_id'],
            'title'              => (string) $data['title'],
            'body'               => $data['body'] ?? '',
            'media_id'           => isset($data['media_id']) ? (int) $data['media_id'] : null,
            'expires_in_hours'   => isset($data['expires_in_hours']) ? (int) $data['expires_in_hours'] : null,
            'is_pinned'          => isset($data['is_pinned']) ? (bool) $data['is_pinned'] : false,
        ]);

        return ['status' => $status, '_status' => 201];
    }

    /* ------------------------------------------------------------------ */
    /* List                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/community-statuses - statuses visible to the viewer.
     */
    public function index(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = CommunityStatusService::listForViewer($userId, $limit, $offset);

        // The publisher types the caller may use. The form only offers
        // these, so a member cannot pose as a coordinator.
        return $this->collection($result['items'], $result['total'], $limit, $offset, [
            'publish_types' => CommunityStatusService::allowedPublisherTypes($userId),
        ]);
    }

    /**
     * GET /api/v1/community-statuses/publisher/{type}/{id} - statuses for a publisher.
     */
    public function publisher(Request $request, array $params): array
    {
        $userId = $this->userId();
        $publisherType = (string) ($params['type'] ?? '');
        $publisherId = (int) ($params['id'] ?? 0);
        if ($publisherId <= 0) {
            throw HttpException::notFound('Publisher not found.');
        }
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = CommunityStatusService::listForPublisher($publisherType, $publisherId, $userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /* ------------------------------------------------------------------ */
    /* View                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * GET /api/v1/community-statuses/{id} - a single community status.
     */
    public function show(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $status = CommunityStatusService::find($statusId, $userId);
        if ($status === null) {
            throw HttpException::notFound('Community status not found.');
        }

        return ['status' => $status];
    }

    /**
     * POST /api/v1/community-statuses/{id}/view - record a view.
     */
    public function view(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        $result = CommunityStatusService::recordView($statusId, $userId);

        return $result;
    }

    /* ------------------------------------------------------------------ */
    /* Deactivate                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * DELETE /api/v1/community-statuses/{id} - deactivate a community status.
     */
    public function destroy(Request $request, array $params): array
    {
        $userId = $this->userId();
        $statusId = (int) ($params['id'] ?? 0);

        CommunityStatusService::deactivate($statusId, $userId);

        return ['deactivated' => true, 'status_id' => $statusId];
    }
}
