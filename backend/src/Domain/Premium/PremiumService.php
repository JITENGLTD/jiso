<?php
declare(strict_types=1);

namespace App\Domain\Premium;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Wallet\Ledger;
use App\Domain\Wallet\WalletService;

/**
 * Paid content.
 *
 * A creator puts a price on a piece of content (a post, a status, a profile,
 * a video, a group, ...); a viewer buys it with coins. The purchase is a
 * normal ledger sale, so the commission rules of
 * App\Domain\Wallet\Commissions decide how the money is split.
 *
 * Access is enforced on the server: nothing that is locked may be delivered,
 * no matter which URL the client uses.
 */
final class PremiumService
{
    /* -- Item types -------------------------------------------------------- */
    public const TYPE_PROFILE = 'profile';
    public const TYPE_STATUS = 'status';
    public const TYPE_POST = 'post';
    public const TYPE_VIDEO = 'video';
    public const TYPE_IMAGE = 'image';
    public const TYPE_BUNDLE = 'bundle';
    public const TYPE_GROUP = 'group';
    public const TYPE_PODCAST = 'podcast';
    public const TYPE_MEDIA = 'media';

    /** The content types a creator may put a price on. */
    public const TYPES = [
        self::TYPE_PROFILE,
        self::TYPE_STATUS,
        self::TYPE_POST,
        self::TYPE_VIDEO,
        self::TYPE_IMAGE,
        self::TYPE_BUNDLE,
        self::TYPE_GROUP,
        self::TYPE_PODCAST,
        self::TYPE_MEDIA,
    ];

    /**
     * The sale type used for the commission rules and the ledger reference.
     *
     * @var array<string,string>
     */
    public const SALE_TYPES = [
        self::TYPE_PROFILE => 'premium_profile',
        self::TYPE_STATUS  => 'premium_status',
        self::TYPE_POST    => 'premium_post',
        self::TYPE_VIDEO   => 'premium_video_bundle',
        self::TYPE_IMAGE   => 'premium_media',
        self::TYPE_BUNDLE  => 'premium_video_bundle',
        self::TYPE_GROUP   => 'premium_group',
        self::TYPE_PODCAST  => 'premium_media',
        self::TYPE_MEDIA   => 'premium_media',
    ];

    /* -- Access modes ------------------------------------------------------ */
    public const ACCESS_PERMANENT = 'permanent';
    public const ACCESS_TIMED = 'timed';

    /**
     * How long a "timed" (one time) access lasts when the creator does not
     * say: one day.
     */
    public const DEFAULT_TIMED_HOURS = 24;

    /* ------------------------------------------------------------------ */
    /* Reading                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * The live price offer of one piece of content.
     *
     * @return array<string,mixed>|null
     */
    public static function itemFor(string $itemType, int $refId): ?array
    {
        if (!self::isKnownType($itemType)) {
            return null;
        }
        return Db::one(
            'SELECT * FROM `premium_items` WHERE `item_type` = ? AND `ref_id` = ? AND `is_active` = 1
             ORDER BY `id` DESC LIMIT 1',
            [$itemType, $refId]
        );
    }

    /** True when the item type is one the module understands. */
    public static function isKnownType(string $itemType): bool
    {
        return in_array(strtolower(trim($itemType)), self::TYPES, true);
    }

    /**
     * May the viewer see this content?
     *
     * Free content is always accessible, the creator always owns their own
     * content, and a paid item needs an unlock that did not expire.
     */
    public static function hasAccess(int $userId, string $itemType, int $refId): bool
    {
        $item = self::itemFor($itemType, $refId);
        if ($item === null) {
            return true; // not for sale -> free
        }
        if ((int) $item['creator_id'] === $userId) {
            return true; // the creator owns it
        }

        $unlock = self::unlockRow($userId, (int) $item['id']);
        if ($unlock === null) {
            return false;
        }
        return !self::isExpired($unlock);
    }

    /**
     * Throw when the viewer may not see the content.
     *
     * @throws HttpException 403
     */
    public static function assertAccess(int $userId, string $itemType, int $refId): void
    {
        if (self::hasAccess($userId, $itemType, $refId)) {
            return;
        }
        $item = self::itemFor($itemType, $refId);
        throw HttpException::forbidden(
            'This content is locked. Unlock it to view it.',
            [
                'item_type'    => $itemType,
                'ref_id'       => $refId,
                'price_units'  => $item === null ? 0 : (int) $item['price_units'],
            ]
        );
    }

    /**
     * What a viewer needs to know about a piece of content: the price, whether
     * it is locked for them and who made it.
     *
     * @return array<string,mixed>
     */
    public static function priceInfo(int $userId, string $itemType, int $refId): array
    {
        $item = self::itemFor($itemType, $refId);
        $creatorId = $item === null
            ? (self::creatorOfRef($itemType, $refId) ?? 0)
            : (int) $item['creator_id'];

        if ($item === null) {
            return [
                'item_type'      => $itemType,
                'ref_id'         => $refId,
                'premium_item_id' => null,
                'price_units'    => 0,
                'price'          => WalletService::format(0, $userId),
                'locked'         => false,
                'unlocked'       => true,
                'expires_at'     => null,
                'creator'        => self::creatorCard($creatorId, $userId),
                'access_mode'    => null,
                'duration_hours' => 0,
                'is_bundle'      => false,
                'bundle_key'     => null,
                'watermark'      => false,
                'is_locked'      => false,
            ];
        }

        $unlock = self::unlockRow($userId, (int) $item['id']);
        // The creator owns the content and always sees it.
        $isOwner = (int) $item['creator_id'] === $userId;
        $unlocked = $isOwner || ($unlock !== null && !self::isExpired($unlock));
        $price = (int) $item['price_units'];

        return [
            'item_type'      => $itemType,
            'ref_id'         => $refId,
            'premium_item_id' => (int) $item['id'],
            'price_units'    => $price,
            'price'          => WalletService::format($price, $userId),
            'locked'         => !$unlocked,
            'unlocked'       => $unlocked,
            'expires_at'     => $unlock === null ? null : ($unlock['expires_at'] ?? null),
            'creator'        => self::creatorCard($creatorId, $userId),
            'access_mode'    => (string) $item['access_mode'],
            'duration_hours' => (int) $item['duration_hours'],
            'is_bundle'      => (int) $item['is_bundle'] === 1,
            'bundle_key'     => $item['bundle_key'] === null ? null : (string) $item['bundle_key'],
            'watermark'      => (int) $item['watermark'] === 1,
            'is_locked'      => !$unlocked,
            'title'          => $item['title'] === null ? null : (string) $item['title'],
        ];
    }

    /**
     * The price information of many pieces of content at once.
     *
     * A feed page holds up to 50 posts; one query for the items and one
     * for the unlocks keep the page cheap. The result is keyed by the
     * reference id.
     *
     * @param array<int,int> $refIds
     * @return array<int,array<string,mixed>>
     */
    public static function priceInfoMany(int $userId, string $itemType, array $refIds): array
    {
        $refIds = array_values(array_unique(array_map('intval', $refIds)));
        if ($refIds === [] || !self::isKnownType($itemType)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($refIds), '?'));
        $items = Db::all(
            'SELECT * FROM `premium_items`
              WHERE `item_type` = ? AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1
              ORDER BY `id` DESC',
            array_merge([$itemType], $refIds)
        );

        // The newest item of a reference wins.
        $byRef = [];
        foreach ($items as $item) {
            $byRef[(int) $item['ref_id']] = $item;
        }

        $itemIds = array_map(static fn(array $item): int => (int) $item['id'], $items);
        $unlocked = [];
        if ($itemIds !== [] && $userId > 0) {
            $unlockPlaceholders = implode(',', array_fill(0, count($itemIds), '?'));
            $rows = Db::all(
                'SELECT * FROM `unlocks` WHERE `user_id` = ? AND `premium_item_id` IN (' . $unlockPlaceholders . ')',
                array_merge([$userId], $itemIds)
            );
            foreach ($rows as $row) {
                $unlocked[(int) $row['premium_item_id']] = $row;
            }
        }

        $out = [];
        foreach ($refIds as $refId) {
            $item = $byRef[$refId] ?? null;
            if ($item === null) {
                $out[$refId] = [
                    'item_type' => $itemType,
                    'ref_id' => $refId,
                    'premium_item_id' => null,
                    'price_units' => 0,
                    'locked' => false,
                    'unlocked' => true,
                    'is_locked' => false,
                    'title' => null,
                ];
                continue;
            }
            $unlock = $unlocked[(int) $item['id']] ?? null;
            // The creator owns the content and always sees it.
            $isOwner = (int) $item['creator_id'] === $userId;
            $isUnlocked = $isOwner || ($unlock !== null && !self::isExpired($unlock));
            $price = (int) $item['price_units'];
            $out[$refId] = [
                'item_type' => $itemType,
                'ref_id' => $refId,
                'premium_item_id' => (int) $item['id'],
                'price_units' => $price,
                'price' => WalletService::format($price, $userId),
                'locked' => !$isUnlocked,
                'unlocked' => $isUnlocked,
                'is_locked' => !$isUnlocked,
                'expires_at' => $unlock === null ? null : ($unlock['expires_at'] ?? null),
                'access_mode' => (string) $item['access_mode'],
                'duration_hours' => (int) $item['duration_hours'],
                'is_bundle' => (int) $item['is_bundle'] === 1,
                'bundle_key' => $item['bundle_key'] === null ? null : (string) $item['bundle_key'],
                'watermark' => (int) $item['watermark'] === 1,
                'title' => $item['title'] === null ? null : (string) $item['title'],
            ];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Buying                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Buy a piece of content.
     *
     * The coins are moved through the ledger (never around it) and an unlock
     * row records the access.
     *
     * @return array<string,mixed>
     */
    public static function unlock(int $userId, string $itemType, int $refId): array
    {
        if (!self::isKnownType($itemType)) {
            throw HttpException::notFound('Unknown content type.');
        }

        $item = self::itemFor($itemType, $refId);
        if ($item === null) {
            throw HttpException::notFound('This content is not for sale.');
        }

        $creatorId = (int) $item['creator_id'];
        if ($creatorId === $userId) {
            throw HttpException::badRequest('This is your own content.');
        }

        $existing = self::unlockRow($userId, (int) $item['id']);
        if ($existing !== null && !self::isExpired($existing)) {
            return [
                'already_unlocked' => true,
                'unlock'           => self::presentUnlock($existing),
                'sale'             => null,
                'price_info'       => self::priceInfo($userId, $itemType, $refId),
            ];
        }

        WalletService::assertSpendable($userId);

        $price = (int) $item['price_units'];
        if ($price <= 0) {
            // A free item still needs an unlock row so the access is explicit.
            $unlockId = self::writeUnlock($userId, (int) $item['id'], 0, $item, $existing);
            return [
                'already_unlocked' => false,
                'unlock'           => self::presentUnlock(Db::one('SELECT * FROM `unlocks` WHERE `id` = ? LIMIT 1', [$unlockId]) ?? []),
                'sale'             => null,
                'price_info'       => self::priceInfo($userId, $itemType, $refId),
            ];
        }

        $balance = Ledger::balance($userId);
        if ($balance < $price) {
            throw HttpException::badRequest('You do not have enough coins for this unlock.', [
                'balance_units' => $balance,
                'required_units' => $price,
            ]);
        }

        $saleType = self::SALE_TYPES[$itemType] ?? 'premium_media';
        $now = Db::now();

        // The sale and the unlock row are written together: a viewer never
        // pays without getting the access, and never gets access for free.
        $sale = Db::transaction(static function () use ($userId, $creatorId, $price, $saleType, $item, $refId, $itemType, $now, $existing, &$unlockId): array {
            $sale = Ledger::splitSale(
                $userId,
                $creatorId,
                $price,
                $saleType,
                (int) $item['id'],
                'Unlocked ' . $itemType . ' #' . $refId
            );
            $unlockId = self::writeUnlock($userId, (int) $item['id'], $price, $item, $existing);
            return $sale;
        });

        WalletService::recordReferralEarning($sale['txn_id'], $userId, (int) $sale['referrer_units']);

        Audit::log('premium.unlock', $userId, 'premium_item', (int) $item['id'], [
            'item_type' => $itemType,
            'ref_id'    => $refId,
            'creator_id' => $creatorId,
            'units'     => $price,
            'txn_id'    => $sale['txn_id'],
        ]);

        return [
            'already_unlocked' => false,
            'unlock'           => self::presentUnlock(Db::one('SELECT * FROM `unlocks` WHERE `id` = ? LIMIT 1', [$unlockId]) ?? []),
            'sale'             => $sale,
            'price_info'       => self::priceInfo($userId, $itemType, $refId),
        ];
    }

    /**
     * Write (or refresh) the unlock row of a purchase.
     *
     * @param array<string,mixed> $item
     * @param array<string,mixed>|null $existing
     */
    private static function writeUnlock(int $userId, int $premiumItemId, int $costUnits, array $item, ?array $existing): int
    {
        $now = Db::now();
        $expiresAt = null;
        if ((string) $item['access_mode'] === self::ACCESS_TIMED) {
            $hours = max(1, (int) $item['duration_hours']);
            $expiresAt = gmdate('Y-m-d H:i:s', time() + $hours * 3600);
        }

        if ($existing !== null) {
            Db::update('unlocks', [
                'cost_units'  => $costUnits,
                'unlocked_at' => $now,
                'expires_at'  => $expiresAt,
                'created_at'  => $now,
            ], '`id` = ?', [(int) $existing['id']]);
            return (int) $existing['id'];
        }

        return Db::insert('unlocks', [
            'user_id'         => $userId,
            'premium_item_id' => $premiumItemId,
            'cost_units'      => $costUnits,
            'unlocked_at'     => $now,
            'expires_at'      => $expiresAt,
            'created_at'      => $now,
        ]);
    }

    /**
     * The unlock row of a user for an item.
     *
     * @return array<string,mixed>|null
     */
    private static function unlockRow(int $userId, int $premiumItemId): ?array
    {
        return Db::one(
            'SELECT * FROM `unlocks` WHERE `user_id` = ? AND `premium_item_id` = ? LIMIT 1',
            [$userId, $premiumItemId]
        );
    }

    /** True when a timed unlock has run out. */
    private static function isExpired(array $unlock): bool
    {
        if (($unlock['expires_at'] ?? null) === null) {
            return false;
        }
        $expires = strtotime((string) $unlock['expires_at']);
        return $expires !== false && $expires < time();
    }

    /**
     * @param array<string,mixed> $unlock
     * @return array<string,mixed>
     */
    private static function presentUnlock(array $unlock): array
    {
        $cost = (int) ($unlock['cost_units'] ?? 0);
        return [
            'id' => (int) ($unlock['id'] ?? 0),
            'premium_item_id' => (int) ($unlock['premium_item_id'] ?? 0),
            'cost_units' => $cost,
            'cost' => WalletService::format($cost),
            'unlocked_at' => $unlock['unlocked_at'] ?? null,
            'expires_at' => $unlock['expires_at'] ?? null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Setting a price                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * A creator puts a price on their content.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public static function setPrice(int $creatorId, string $itemType, int $refId, array $options): array
    {
        if (!self::isKnownType($itemType)) {
            throw HttpException::validation(['type' => 'Unknown content type.']);
        }

        $owner = self::creatorOfRef($itemType, $refId);
        if ($owner === null) {
            throw HttpException::notFound('That content does not exist.');
        }
        if ($owner !== $creatorId) {
            throw HttpException::forbidden('You can only put a price on your own content.');
        }

        $price = (int) ($options['price_units'] ?? 0);
        if ($price <= 0) {
            throw HttpException::validation(['price_units' => 'Enter the price in coins.']);
        }

        $accessMode = (string) ($options['access_mode'] ?? self::ACCESS_PERMANENT);
        if (!in_array($accessMode, [self::ACCESS_PERMANENT, self::ACCESS_TIMED], true)) {
            throw HttpException::validation(['access_mode' => 'Choose "permanent" or "timed".']);
        }

        $durationHours = (int) ($options['duration_hours'] ?? 0);
        if ($accessMode === self::ACCESS_TIMED && $durationHours <= 0) {
            throw HttpException::validation(['duration_hours' => 'Enter how many hours the access lasts.']);
        }

        $isBundle = (bool) ($options['is_bundle'] ?? false);
        $bundleKey = trim((string) ($options['bundle_key'] ?? ''));
        if ($isBundle && $bundleKey === '') {
            throw HttpException::validation(['bundle_key' => 'Name the bundle so its parts can be found.']);
        }
        $watermark = (bool) ($options['watermark'] ?? false);
        $title = trim((string) ($options['title'] ?? ''));

        $now = Db::now();
        $existing = Db::one(
            'SELECT * FROM `premium_items` WHERE `item_type` = ? AND `ref_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$itemType, $refId]
        );

        $data = [
            'creator_id'     => $creatorId,
            'item_type'      => $itemType,
            'ref_id'         => $refId,
            'title'          => $title !== '' ? mb_substr($title, 0, 120) : ($existing['title'] ?? null),
            'price_units'    => $price,
            'access_mode'    => $accessMode,
            'duration_hours' => $accessMode === self::ACCESS_TIMED ? $durationHours : 0,
            'is_bundle'      => $isBundle ? 1 : 0,
            'bundle_key'     => $bundleKey !== '' ? mb_substr($bundleKey, 0, 64) : null,
            'watermark'      => $watermark ? 1 : 0,
            'currency'       => WalletService::CURRENCY,
            'is_active'      => 1,
            'updated_at'     => $now,
        ];

        if ($existing === null) {
            $data['created_at'] = $now;
            $itemId = Db::insert('premium_items', $data);
        } else {
            $itemId = (int) $existing['id'];
            Db::update('premium_items', $data, '`id` = ?', [$itemId]);
        }

        // The media of a locked item may never be served by a direct URL.
        self::lockMedia($itemType, $refId, true);

        Audit::log('premium.price_set', $creatorId, 'premium_item', $itemId, [
            'item_type'   => $itemType,
            'ref_id'      => $refId,
            'price_units' => $price,
        ]);

        $item = Db::one('SELECT * FROM `premium_items` WHERE `id` = ? LIMIT 1', [$itemId]);
        return [
            'item'      => self::presentItem($item ?? []),
            'price_info' => self::priceInfo($creatorId, $itemType, $refId),
        ];
    }

    /**
     * Remove the price of a piece of content (the content becomes free).
     *
     * @return array<string,mixed>
     */
    public static function removePrice(int $creatorId, string $itemType, int $refId): array
    {
        $item = self::itemFor($itemType, $refId);
        if ($item === null) {
            throw HttpException::notFound('This content is not for sale.');
        }
        if ((int) $item['creator_id'] !== $creatorId) {
            throw HttpException::forbidden('You can only change your own content.');
        }

        Db::update('premium_items', [
            'is_active'  => 0,
            'updated_at' => Db::now(),
        ], '`id` = ?', [(int) $item['id']]);

        self::lockMedia($itemType, $refId, false);

        Audit::log('premium.price_removed', $creatorId, 'premium_item', (int) $item['id'], [
            'item_type' => $itemType,
            'ref_id'    => $refId,
        ]);

        return ['removed' => true, 'price_info' => self::priceInfo($creatorId, $itemType, $refId)];
    }

    /**
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function presentItem(array $item): array
    {
        $price = (int) ($item['price_units'] ?? 0);
        return [
            'id' => (int) ($item['id'] ?? 0),
            'creator_id' => (int) ($item['creator_id'] ?? 0),
            'item_type' => (string) ($item['item_type'] ?? ''),
            'ref_id' => (int) ($item['ref_id'] ?? 0),
            'title' => $item['title'] ?? null,
            'price_units' => $price,
            'price' => WalletService::format($price),
            'access_mode' => (string) ($item['access_mode'] ?? self::ACCESS_PERMANENT),
            'duration_hours' => (int) ($item['duration_hours'] ?? 0),
            'is_bundle' => (int) ($item['is_bundle'] ?? 0) === 1,
            'bundle_key' => $item['bundle_key'] ?? null,
            'watermark' => (int) ($item['watermark'] ?? 0) === 1,
            'is_active' => (int) ($item['is_active'] ?? 0) === 1,
            'created_at' => $item['created_at'] ?? null,
            'updated_at' => $item['updated_at'] ?? null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* The commission preview                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The exact split a creator would receive for a given price.
     *
     * The creator sees this before setting a price, so there are no
     * surprises later.
     *
     * @return array<string,mixed>
     */
    public static function breakdown(int $creatorId, int $grossUnits, string $itemType = self::TYPE_POST): array
    {
        if ($grossUnits <= 0) {
            throw HttpException::validation(['price_units' => 'Enter the price in coins.']);
        }

        $saleType = self::SALE_TYPES[$itemType] ?? 'premium_post';
        $rules = \App\Domain\Wallet\Commissions::resolve($saleType, $creatorId, null);

        $platformUnits = \App\Domain\Wallet\Commissions::applyMinimum(
            \App\Domain\Wallet\Commissions::platformUnits($grossUnits, $rules),
            (int) $rules['platform_min_units'],
            $grossUnits
        );
        $referrerBase = max(0, $grossUnits - $platformUnits);
        $referrerUnits = \App\Domain\Wallet\Commissions::applyMinimum(
            \App\Domain\Wallet\Commissions::referrerUnits($referrerBase, $rules),
            (int) $rules['referrer_min_units'],
            $referrerBase
        );
        $creatorUnits = max(0, $grossUnits - $platformUnits - $referrerUnits);

        return [
            'sale_type' => $saleType,
            'gross_units' => $grossUnits,
            'gross' => WalletService::format($grossUnits),
            'creator' => [
                'units' => $creatorUnits,
                'amount' => WalletService::format($creatorUnits),
                'percent' => (float) $rules['creator_percent'],
            ],
            'platform' => [
                'units' => $platformUnits,
                'amount' => WalletService::format($platformUnits),
                'percent' => (float) $rules['platform_percent'],
            ],
            'referrer' => [
                'units' => $referrerUnits,
                'amount' => WalletService::format($referrerUnits),
                'percent' => (float) $rules['referrer_percent'],
            ],
            'rules' => $rules['applied'],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* The media delivery path                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Guard the delivery of a media file.
     *
     * Every delivery path of the app must call this method: a locked item is
     * never served, not even by its direct URL.
     *
     * @return array<string,mixed> the media row plus the watermark instructions
     * @throws HttpException 403 when the viewer did not unlock the content
     */
    public static function authorizeMedia(int $mediaId, int $viewerId): array
    {
        $media = Db::one('SELECT * FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$mediaId]);
        if ($media === null) {
            throw HttpException::notFound('That file does not exist.');
        }

        foreach (self::protectingItems($mediaId) as $item) {
            if (self::hasAccess($viewerId, (string) $item['item_type'], (int) $item['ref_id'])) {
                continue;
            }
            throw HttpException::forbidden(
                'This content is locked. Unlock it to view it.',
                [
                    'item_type'   => (string) $item['item_type'],
                    'ref_id'      => (int) $item['ref_id'],
                    'price_units' => (int) $item['price_units'],
                    'locked'      => true,
                ]
            );
        }

        // A media file that is flagged as locked but has no price offer
        // anymore may not be delivered either.
        if ((int) ($media['is_locked'] ?? 0) === 1 && !self::hasProtectedOffer($mediaId)) {
            throw HttpException::forbidden('This content is locked. Unlock it to view it.', [
                'media_id' => $mediaId,
                'locked'   => true,
            ]);
        }

        return [
            'media' => [
                'id' => (int) $media['id'],
                'owner_id' => (int) $media['owner_id'],
                'kind' => (string) $media['kind'],
                'mime_type' => (string) $media['mime_type'],
                'original_name' => (string) $media['original_name'],
                'size_bytes' => (int) $media['size_bytes'],
                'storage_path' => (string) $media['storage_path'],
            ],
            'watermark' => Watermark::instructions($mediaId, $viewerId, (int) $media['owner_id']),
        ];
    }

    /**
     * All price offers that protect one media file.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function protectingItems(int $mediaId): array
    {
        $items = [];

        // The file itself may be priced (media, video, image).
        foreach (Db::all(
            'SELECT * FROM `premium_items` WHERE `item_type` IN (?, ?, ?) AND `ref_id` = ? AND `is_active` = 1',
            [self::TYPE_MEDIA, self::TYPE_VIDEO, self::TYPE_IMAGE, $mediaId]
        ) as $row) {
            $items[] = $row;
        }

        // A post (or bundle) that contains the file.
        $postIds = array_map('intval', array_column(
            Db::all('SELECT `post_id` FROM `post_media` WHERE `media_id` = ? LIMIT 50', [$mediaId]),
            'post_id'
        ));
        if ($postIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($postIds), '?'));
            $params = array_merge([self::TYPE_POST, self::TYPE_BUNDLE], $postIds);
            foreach (Db::all(
                'SELECT * FROM `premium_items` WHERE `item_type` IN (?, ?) AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1',
                $params
            ) as $row) {
                $items[] = $row;
            }
        }

        // A status that shows the file.
        $statusIds = array_map('intval', array_column(
            Db::all('SELECT `id` FROM `statuses` WHERE `media_id` = ? LIMIT 50', [$mediaId]),
            'id'
        ));
        if ($statusIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($statusIds), '?'));
            $params = array_merge([self::TYPE_STATUS], $statusIds);
            foreach (Db::all(
                'SELECT * FROM `premium_items` WHERE `item_type` = ? AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1',
                $params
            ) as $row) {
                $items[] = $row;
            }
        }

        // A paid group or podcast that carries the file.
        $groupIds = array_map('intval', array_column(
            Db::all('SELECT `group_id` FROM `group_media` WHERE `media_id` = ? LIMIT 50', [$mediaId]),
            'group_id'
        ));
        if ($groupIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($groupIds), '?'));
            $params = array_merge([self::TYPE_GROUP], $groupIds);
            foreach (Db::all(
                'SELECT * FROM `premium_items` WHERE `item_type` = ? AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1',
                $params
            ) as $row) {
                $items[] = $row;
            }
        }

        $podcastIds = array_map('intval', array_column(
            Db::all('SELECT `id` FROM `group_podcasts` WHERE `media_id` = ? LIMIT 50', [$mediaId]),
            'id'
        ));
        if ($podcastIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($podcastIds), '?'));
            $params = array_merge([self::TYPE_PODCAST], $podcastIds);
            foreach (Db::all(
                'SELECT * FROM `premium_items` WHERE `item_type` = ? AND `ref_id` IN (' . $placeholders . ') AND `is_active` = 1',
                $params
            ) as $row) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /** True when at least one live offer protects the file. */
    private static function hasProtectedOffer(int $mediaId): bool
    {
        return self::protectingItems($mediaId) !== [];
    }

    /**
     * Flag (or unflag) the media of a priced item so the other delivery paths
     * refuse to serve it.
     */
    private static function lockMedia(string $itemType, int $refId, bool $locked): void
    {
        $mediaIds = [];

        if (in_array($itemType, [self::TYPE_MEDIA, self::TYPE_VIDEO, self::TYPE_IMAGE], true)) {
            $mediaIds[] = $refId;
        }
        if ($itemType === self::TYPE_POST || $itemType === self::TYPE_BUNDLE) {
            foreach (Db::all('SELECT `media_id` FROM `post_media` WHERE `post_id` = ? LIMIT 50', [$refId]) as $row) {
                $mediaIds[] = (int) $row['media_id'];
            }
        }
        if ($itemType === self::TYPE_STATUS) {
            $row = Db::one('SELECT `media_id` FROM `statuses` WHERE `id` = ? LIMIT 1', [$refId]);
            if ($row !== null && $row['media_id'] !== null) {
                $mediaIds[] = (int) $row['media_id'];
            }
        }
        if ($itemType === self::TYPE_GROUP) {
            foreach (Db::all('SELECT `media_id` FROM `group_media` WHERE `group_id` = ? LIMIT 50', [$refId]) as $row) {
                $mediaIds[] = (int) $row['media_id'];
            }
        }
        if ($itemType === self::TYPE_PODCAST) {
            $row = Db::one('SELECT `media_id` FROM `group_podcasts` WHERE `id` = ? LIMIT 1', [$refId]);
            if ($row !== null && $row['media_id'] !== null) {
                $mediaIds[] = (int) $row['media_id'];
            }
        }

        foreach (array_unique($mediaIds) as $mediaId) {
            if ($mediaId <= 0) {
                continue;
            }
            Db::update('media', ['is_locked' => $locked ? 1 : 0], '`id` = ?', [$mediaId]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Who owns the referenced content?
     */
    public static function creatorOfRef(string $itemType, int $refId): ?int
    {
        switch ($itemType) {
            case self::TYPE_PROFILE:
                return Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$refId]) ? $refId : null;

            case self::TYPE_POST:
            case self::TYPE_BUNDLE:
                $post = Db::one('SELECT `author_id` FROM `posts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$refId]);
                if ($post !== null) {
                    return (int) $post['author_id'];
                }
                $media = Db::one('SELECT `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$refId]);
                return $media === null ? null : (int) $media['owner_id'];

            case self::TYPE_STATUS:
                $status = Db::one('SELECT `user_id` FROM `statuses` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$refId]);
                return $status === null ? null : (int) $status['user_id'];

            case self::TYPE_MEDIA:
            case self::TYPE_VIDEO:
            case self::TYPE_IMAGE:
                $media = Db::one('SELECT `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1', [$refId]);
                return $media === null ? null : (int) $media['owner_id'];

            case self::TYPE_GROUP:
                $group = Db::one('SELECT `owner_id` FROM `groups` WHERE `id` = ? LIMIT 1', [$refId]);
                return $group === null ? null : (int) $group['owner_id'];

            case self::TYPE_PODCAST:
                $podcast = Db::one('SELECT `created_by` FROM `group_podcasts` WHERE `id` = ? LIMIT 1', [$refId]);
                return $podcast === null ? null : (int) $podcast['created_by'];

            default:
                return null;
        }
    }

    /**
     * The public card of a creator.
     *
     * @return array<string,mixed>|null
     */
    private static function creatorCard(int $creatorId, int $viewerId): ?array
    {
        if ($creatorId <= 0) {
            return null;
        }
        $user = Db::one(
            'SELECT `id`, `username` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$creatorId]
        );
        if ($user === null) {
            return null;
        }
        $profile = Db::one('SELECT `display_name`, `avatar_path` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$creatorId]);

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'name' => (string) ($profile['display_name'] ?? ''),
            'avatar_url' => $profile['avatar_path'] ?? null,
            'is_self' => $viewerId === $creatorId,
        ];
    }
}
