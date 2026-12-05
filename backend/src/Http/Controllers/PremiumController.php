<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Premium\PremiumService;
use App\Domain\Wallet\CreatorEarnings;
use App\Domain\Wallet\WalletService;

/**
 * Premium content endpoints.
 *
 * The creator sets a price, a viewer buys the content and every delivery of
 * a paid file goes through PremiumService, so a locked item is never served.
 */
final class PremiumController extends Controller
{
    /**
     * PUT /api/v1/premium/items/{type}/{refId} - the creator sets a price.
     */
    public function setPrice(Request $request, array $params): array
    {
        $creatorId = $this->userId();

        $itemType = $this->itemType($params);
        $refId = $this->refId($params);
        $this->assertTypeFeature($itemType);

        $data = $this->validate($request, [
            'price_units'    => 'required|int|min:1',
            'access_mode'    => 'nullable|string|in:permanent,timed',
            'duration_hours' => 'nullable|int|min:1|max:8760',
            'is_bundle'      => 'nullable|bool',
            'bundle_key'     => 'nullable|string|max:64',
            'watermark'      => 'nullable|bool',
            'title'          => 'nullable|string|max:120',
        ]);

        $options = [
            'price_units'    => (int) $data['price_units'],
            'access_mode'    => (string) ($data['access_mode'] ?? PremiumService::ACCESS_PERMANENT),
            'duration_hours' => (int) ($data['duration_hours'] ?? 0),
            'is_bundle'      => (bool) ($data['is_bundle'] ?? false),
            'bundle_key'     => trim((string) ($data['bundle_key'] ?? '')),
            'watermark'      => (bool) ($data['watermark'] ?? false),
            'title'          => trim((string) ($data['title'] ?? '')),
        ];

        $result = PremiumService::setPrice($creatorId, $itemType, $refId, $options);
        return [
            'item'       => $result['item'],
            'price_info' => $result['price_info'],
        ];
    }

    /**
     * DELETE /api/v1/premium/items/{type}/{refId} - the content becomes free.
     */
    public function removePrice(Request $request, array $params): array
    {
        $creatorId = $this->userId();
        $itemType = $this->itemType($params);
        $this->assertTypeFeature($itemType);
        return PremiumService::removePrice($creatorId, $itemType, $this->refId($params));
    }

    /**
     * GET /api/v1/premium/items/{type}/{refId} - the price for the viewer.
     */
    public function priceInfo(Request $request, array $params): array
    {
        $userId = $this->userId();
        $itemType = $this->itemType($params);
        $this->assertTypeFeature($itemType);
        return PremiumService::priceInfo($userId, $itemType, $this->refId($params));
    }

    /**
     * POST /api/v1/premium/items/{type}/{refId}/unlock - buy it.
     */
    public function unlock(Request $request, array $params): array
    {
        $userId = $this->userId();
        $itemType = $this->itemType($params);
        $this->assertTypeFeature($itemType);
        $result = PremiumService::unlock($userId, $itemType, $this->refId($params));

        $result['balance'] = WalletService::summary($userId);
        return $result;
    }

    /**
     * GET /api/v1/premium/unlocks - everything the caller bought.
     */
    public function unlocks(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $total = (int) Db::val('SELECT COUNT(*) FROM `unlocks` WHERE `user_id` = ?', [$userId], 0);
        $rows = Db::all(
            'SELECT u.`id`, u.`premium_item_id`, u.`cost_units`, u.`unlocked_at`, u.`expires_at`,
                    p.`item_type`, p.`ref_id`, p.`title`, p.`creator_id`, p.`access_mode`, p.`duration_hours`
             FROM `unlocks` u
             JOIN `premium_items` p ON p.`id` = u.`premium_item_id`
             WHERE u.`user_id` = ?
             ORDER BY u.`id` DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $cost = (int) $row['cost_units'];
            $expiresAt = $row['expires_at'] === null ? null : (string) $row['expires_at'];
            $expired = $expiresAt !== null && strtotime($expiresAt) < time();
            $items[] = [
                'id' => (int) $row['id'],
                'premium_item_id' => (int) $row['premium_item_id'],
                'item_type' => (string) $row['item_type'],
                'ref_id' => (int) $row['ref_id'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'creator_id' => (int) $row['creator_id'],
                'cost_units' => $cost,
                'cost' => WalletService::format($cost, $userId),
                'access_mode' => (string) $row['access_mode'],
                'duration_hours' => (int) $row['duration_hours'],
                'unlocked_at' => (string) $row['unlocked_at'],
                'expires_at' => $expiresAt,
                'is_expired' => $expired,
            ];
        }

        return $this->collection($items, $total, $limit, $offset);
    }

    /**
     * GET /api/v1/premium/creator/analytics - unlocks and earnings of the
     * caller as a creator.
     */
    public function creatorAnalytics(Request $request): array
    {
        $creatorId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $items = CreatorEarnings::perItem($creatorId, $limit, $offset);
        $sales = CreatorEarnings::recentSales($creatorId, min($limit, 50), 0);

        return [
            'summary' => CreatorEarnings::summary($creatorId),
            'items' => $items['items'],
            'recent_sales' => $sales,
            '_meta' => [
                'total' => $items['total'],
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + count($items['items'])) < $items['total'],
            ],
        ];
    }

    /**
     * GET /api/v1/premium/breakdown - the split a creator would receive.
     */
    public function breakdown(Request $request): array
    {
        $creatorId = $this->userId();

        $priceUnits = $request->intQuery('price_units', 0);
        if ($priceUnits <= 0) {
            $priceUnits = $request->intQuery('price', 0);
        }
        if ($priceUnits <= 0) {
            throw HttpException::validation(['price_units' => 'Enter the price in units.']);
        }

        $type = strtolower(trim((string) $request->query('type', PremiumService::TYPE_POST)));
        if (!PremiumService::isKnownType($type)) {
            throw HttpException::validation(['type' => 'Unknown content type.']);
        }

        return PremiumService::breakdown($creatorId, $priceUnits, $type);
    }

    /**
     * GET /api/v1/premium/media/{mediaId} - the guarded media delivery.
     *
     * Every paid file is served through this endpoint, which asks
     * PremiumService whether the viewer may have it.
     */
    public function media(Request $request, array $params): array|RawResponse
    {
        $mediaId = (int) ($params['mediaId'] ?? 0);
        if ($mediaId <= 0) {
            throw HttpException::notFound('That file does not exist.');
        }

        $authorized = PremiumService::authorizeMedia($mediaId, $this->userId());
        $media = $authorized['media'];

        $path = $this->storagePath((string) $media['storage_path']);
        if ($path === null) {
            throw HttpException::notFound('The file is not available.');
        }

        $mime = (string) $media['mime_type'];
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }

        return new RawResponse('', 200, ['Content-Type' => $mime], static function () use ($path, $mime): void {
            Response::file($path, $mime);
        });
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Paid groups have their own feature flag.
     */
    private function assertTypeFeature(string $itemType): void
    {
        if ($itemType === PremiumService::TYPE_GROUP) {
            $this->requireFeature('premium.groups');
        }
    }

    /**
     * The content type of the route.
     *
     * @param array<string,mixed> $params
     */
    private function itemType(array $params): string
    {
        $type = strtolower(trim((string) ($params['type'] ?? '')));
        if (!PremiumService::isKnownType($type)) {
            throw HttpException::notFound('Unknown content type.');
        }
        return $type;
    }

    /**
     * The referenced content of the route.
     *
     * @param array<string,mixed> $params
     */
    private function refId(array $params): int
    {
        $refId = (int) ($params['refId'] ?? 0);
        if ($refId <= 0) {
            throw HttpException::notFound('That content does not exist.');
        }
        return $refId;
    }

    /**
     * Resolve the file of a media row.
     *
     * The path is never taken from the request, it always comes from the
     * database and is resolved inside the storage directory.
     */
    private function storagePath(string $stored): ?string
    {
        $stored = trim($stored);
        if ($stored === '') {
            return null;
        }

        if (str_starts_with($stored, '/')) {
            return is_file($stored) ? $stored : null;
        }

        $relative = ltrim($stored, '/');
        $roots = [];

        $storage = trim((string) Config::get('STORAGE_PATH', ''));
        if ($storage !== '') {
            $roots[] = rtrim($storage, '/');
        }
        $appRoot = trim((string) Config::get('APP_ROOT', ''));
        if ($appRoot !== '') {
            $roots[] = rtrim($appRoot, '/') . '/storage';
        }

        foreach ($roots as $root) {
            $path = $root . '/' . $relative;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
