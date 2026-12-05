<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Origin\DisputeService;
use App\Domain\Origin\OriginService;
use App\Domain\Origin\QuoteService;
use App\Domain\Origin\Similarity;

/**
 * Origin endpoints: the provenance of a piece of content.
 *
 * The check endpoint is called BEFORE a file is uploaded so the user can be
 * told "this was first shared by @someone" and can decide to share the
 * original reference instead of uploading a second copy.
 */
final class OriginController extends Controller
{
    /**
     * POST /api/v1/origin/check - is this content already known?
     */
    public function check(Request $request): array
    {
        $this->requireFeature(OriginService::FLAG_TRACKING);

        $data = $this->validate($request, [
            'sha256' => 'required|string|max:128',
            'phash' => 'nullable|string|max:64',
        ]);

        $sha256 = strtolower(trim((string) $data['sha256']));
        $origin = OriginService::findExactMatch($sha256);

        if ($origin !== null) {
            $shape = OriginService::shape($origin);
            $author = $shape['first_sender'];

            return [
                'match' => 'exact',
                'origin' => $shape,
                'original_id' => $shape['id'],
                'original_media_id' => $shape['media_id'],
                'first_shared_by' => '@' . $author['username'],
                'first_shared_at' => $shape['first_shared_at'],
                'is_disputed' => $shape['is_disputed'],
                'options' => $this->options($shape['id'], $shape['media_id'], $author['username']),
            ];
        }

        // Not an exact match - a re-encoded copy of the same picture is
        // still found through the perceptual hash.
        $phash = isset($data['phash']) ? trim((string) $data['phash']) : '';
        $similar = $phash !== '' ? OriginService::findSimilarMedia($phash) : [];

        if ($similar !== []) {
            $closest = $similar[0];
            $origin = OriginService::find((int) $closest['origin_id']);
            $shape = $origin === null ? null : OriginService::shape($origin);
            $author = $shape['first_sender'] ?? ['username' => ''];

            return [
                'match' => 'similar',
                'origin' => $shape,
                'original_id' => (int) $closest['origin_id'],
                'original_media_id' => $closest['media_id'] ?? null,
                'first_shared_by' => '@' . $author['username'],
                'first_shared_at' => $shape['first_shared_at'] ?? null,
                'is_disputed' => $shape['is_disputed'] ?? false,
                'distance' => (int) $closest['distance'],
                'similarity' => round((float) $closest['similarity'], 4),
                'max_distance' => Similarity::PHASH_MAX_DISTANCE,
                'candidates' => $similar,
                'options' => $this->options((int) $closest['origin_id'], $closest['media_id'] ?? null, $author['username']),
            ];
        }

        return [
            'match' => 'none',
            'origin' => null,
            'original_id' => null,
            'first_shared_by' => null,
            'options' => [
                ['key' => 'upload', 'label' => 'Upload the file'],
            ],
        ];
    }

    /**
     * GET /api/v1/origin/{id} - the origin record.
     */
    public function show(Request $request, array $params): array
    {
        $origin = OriginService::find((int) ($params['id'] ?? 0));
        if ($origin === null) {
            throw HttpException::notFound('That origin does not exist.');
        }

        $shape = OriginService::shape($origin);
        $shape['disputes'] = DisputeService::forOrigin((int) $origin['id']);

        return ['origin' => $shape];
    }

    /**
     * GET /api/v1/origin/{id}/links - the reshares of one origin.
     */
    public function links(Request $request, array $params): array
    {
        $originId = (int) ($params['id'] ?? 0);
        $origin = OriginService::find($originId);
        if ($origin === null) {
            throw HttpException::notFound('That origin does not exist.');
        }

        $limit = max(1, min($request->intQuery('limit', 25), 100));
        $offset = max(0, $request->intQuery('offset', 0));
        $total = \App\Core\Db::count('origin_links', '`origin_id` = ?', [$originId]);

        return [
            'origin_id' => $originId,
            'items' => OriginService::links($originId, $limit, $offset),
            '_meta' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $total,
            ],
        ];
    }

    /**
     * POST /api/v1/origin/{id}/disputes - claim the ownership of a file.
     */
    public function dispute(Request $request, array $params): array
    {
        $this->requireFeature(DisputeService::FLAG_DISPUTES);

        $data = $this->validate($request, [
            'reason' => 'required|string|max:1000',
            'evidence' => 'nullable|array|max:20',
        ]);

        $evidence = $data['evidence'] ?? [];
        if (!is_array($evidence)) {
            $evidence = [];
        }

        return DisputeService::create(
            $this->userId(),
            (int) ($params['id'] ?? 0),
            (string) $data['reason'],
            array_values($evidence)
        );
    }

    /**
     * GET /api/v1/origin/disputes/mine - my ownership claims.
     */
    public function myDisputes(Request $request): array
    {
        $this->requireFeature(DisputeService::FLAG_DISPUTES);

        $limit = max(1, min($request->intQuery('limit', 25), 100));
        $offset = max(0, $request->intQuery('offset', 0));

        return DisputeService::mine($this->userId(), $limit, $offset);
    }

    /**
     * POST /api/v1/origin/quote/search - the /quote command.
     */
    public function quoteSearch(Request $request): array
    {
        $this->requireFeature(QuoteService::FLAG_FIND_QUOTE);

        $data = $this->validate($request, [
            'q' => 'required|string|max:200',
            'limit' => 'nullable|int',
        ]);

        $limit = isset($data['limit']) && $data['limit'] !== '' ? (int) $data['limit'] : null;

        return QuoteService::search($this->userId(), (string) $data['q'], $limit);
    }

    /**
     * POST /api/v1/origin/quote - publish a quote.
     */
    public function quote(Request $request): array
    {
        $this->requireFeature(QuoteService::FLAG_FIND_QUOTE);

        $data = $this->validate($request, [
            'original_message_id' => 'nullable|int',
            'original_post_id' => 'nullable|int',
            'body' => 'required|string|max:4096',
            'conversation_id' => 'nullable|int',
        ]);

        $originalMessageId = isset($data['original_message_id']) && $data['original_message_id'] !== ''
            ? (int) $data['original_message_id']
            : null;
        $originalPostId = isset($data['original_post_id']) && $data['original_post_id'] !== ''
            ? (int) $data['original_post_id']
            : null;

        return QuoteService::create(
            $this->userId(),
            $originalMessageId,
            $originalPostId,
            (string) $data['body'],
            isset($data['conversation_id']) && $data['conversation_id'] !== '' ? (int) $data['conversation_id'] : null
        );
    }

    /**
     * The choices the client offers when a duplicate is found.
     *
     * @return array<int,array<string,mixed>>
     */
    private function options(int $originId, ?int $mediaId, string $username): array
    {
        return [
            [
                'key' => 'view_original',
                'label' => 'View the original',
                'origin_id' => $originId,
                'media_id' => $mediaId,
            ],
            [
                'key' => 'share_reference',
                'label' => 'Share a reference to the original',
                'origin_id' => $originId,
                'first_shared_by' => '@' . $username,
            ],
            [
                'key' => 'upload_anyway',
                'label' => 'Upload anyway',
                'origin_id' => $originId,
            ],
        ];
    }
}
