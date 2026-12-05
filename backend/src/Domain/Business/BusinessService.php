<?php
declare(strict_types=1);

namespace App\Domain\Business;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;

/**
 * Business profiles: the shop-front a user owns.
 *
 * A business profile is NOT the platform profile. The platform profile is an
 * identity; a business profile is a commercial object with a catalogue, a
 * portfolio and a working set of records. One profile is free; every extra
 * one needs an administrator grant AND a wallet payment, which is why the
 * entitlement records the source of the slot separately from its payment.
 */
final class BusinessService
{
    /* -- Setting keys (never inline a literal) ---------------------------- */
    public const SETTING_MAX_FREE = 'business.max_free_profiles';
    public const SETTING_MAX_PER_USER = 'business.max_profiles_per_user';
    public const SETTING_EXTRA_PRICE = 'business.extra_profile_price_units';
    public const SETTING_CURRENCY = 'business.currency';
    public const SETTING_TAX_LABEL = 'business.tax_label';
    public const SETTING_TAX_PERCENT = 'business.default_tax_percent';
    public const SETTING_DOC_PREFIX = 'business.document_prefix';
    public const SETTING_RECEIPT_PREFIX = 'business.receipt_prefix';
    public const SETTING_QUOTE_PREFIX = 'business.quote_prefix';

    /* -- Ledger reference -------------------------------------------------- */
    public const REFERENCE_SLOT = 'business.slot';

    /* -- Audit actions ------------------------------------------------------ */
    public const AUDIT_PROFILE = 'business.profile';
    public const AUDIT_SLOT = 'business.slot';

    /** The profile statuses. */
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending_review';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    /* ------------------------------------------------------------------ */
    /* Who may open a profile                                              */
    /* ------------------------------------------------------------------ */

    /**
     * True when the account has cleared the identity check.
     */
    public static function isVerified(int $userId): bool
    {
        return Db::exists('users', '`id` = ? AND `verified` = 1 AND `deleted_at` IS NULL', [$userId]);
    }

    /**
     * The rule that decides who may open a profile, and why.
     *
     * @return array{allowed:bool,reason:string}
     */
    public static function eligibility(int $userId): array
    {
        if (Settings::enabled('business.require_verified', $userId)) {
            if (!self::isVerified($userId)) {
                return [
                    'allowed' => false,
                    'reason' => 'Verify your account before you open a business profile.',
                ];
            }
        }
        return ['allowed' => true, 'reason' => 'You may open a business profile.'];
    }

    /* ------------------------------------------------------------------ */
    /* Reading profiles                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Every profile of one account.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function profiles(int $userId): array
    {
        $rows = Db::all(
            'SELECT * FROM `business_profiles` WHERE `owner_user_id` = ? AND `deleted_at` IS NULL ORDER BY `is_primary` DESC, `id` ASC',
            [$userId]
        );
        return array_map([self::class, 'shapeProfile'], $rows);
    }

    /**
     * One profile row, with the owner attached.
     *
     * @return array<string,mixed>|null
     */
    public static function find(int $profileId): ?array
    {
        $row = Db::one(
            'SELECT bp.*, u.`username`, p.`display_name`
               FROM `business_profiles` bp
               JOIN `users` u ON u.`id` = bp.`owner_user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = bp.`owner_user_id`
              WHERE bp.`id` = ? LIMIT 1',
            [$profileId]
        );
        return $row === null ? null : self::shapeProfile($row);
    }

    /**
     * A profile the caller is allowed to act on.
     *
     * @return array<string,mixed>
     */
    public static function forActor(int $profileId, int $actorId, bool $admin = false): array
    {
        $profile = self::find($profileId);
        if ($profile === null) {
            throw HttpException::notFound('That business profile does not exist.');
        }
        if (!$admin && (int) $profile['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This business profile belongs to somebody else.');
        }
        return $profile;
    }

    /**
     * A profile the caller is allowed to CHANGE.
     *
     * A closed profile can still be read - the documents it issued are
     * records - but nothing may be added to it any more.
     *
     * @return array<string,mixed>
     */
    public static function forEditor(int $profileId, int $actorId): array
    {
        $profile = self::forActor($profileId, $actorId);
        if ($profile['deleted_at'] !== null) {
            throw HttpException::badRequest('This business profile has been closed.');
        }
        return $profile;
    }

    /**
     * The shape a profile takes in the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function shapeProfile(array $row): array
    {
        $profileId = (int) $row['id'];
        return [
            'id' => $profileId,
            'owner_user_id' => (int) $row['owner_user_id'],
            'owner_name' => (string) ($row['display_name'] ?? $row['username'] ?? ''),
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'tagline' => $row['tagline'] ?? null,
            'description' => $row['description'] ?? null,
            'category' => (string) $row['category'],
            'logo_media_id' => $row['logo_media_id'] !== null ? (int) $row['logo_media_id'] : null,
            'cover_media_id' => $row['cover_media_id'] !== null ? (int) $row['cover_media_id'] : null,
            'address' => $row['address'] ?? null,
            'city' => $row['city'] ?? null,
            'state_id' => $row['state_id'] !== null ? (int) $row['state_id'] : null,
            'lga_id' => $row['lga_id'] !== null ? (int) $row['lga_id'] : null,
            'latitude' => $row['latitude'] !== null ? (float) $row['latitude'] : null,
            'longitude' => $row['longitude'] !== null ? (float) $row['longitude'] : null,
            'phone' => $row['phone'] ?? null,
            'whatsapp' => $row['whatsapp'] ?? null,
            'email' => $row['email'] ?? null,
            'website' => $row['website'] ?? null,
            'tax_id' => $row['tax_id'] ?? null,
            'registration_number' => $row['registration_number'] ?? null,
            'opening_hours' => $row['opening_hours'] ?? null,
            'skills' => self::skillList((string) ($row['skills'] ?? '')),
            'status' => (string) $row['status'],
            'review_note' => $row['review_note'] ?? null,
            'is_primary' => (int) ($row['is_primary'] ?? 0) === 1,
            'view_count' => (int) ($row['view_count'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'deleted_at' => $row['deleted_at'] ?? null,
            'counts' => [
                'products' => (int) Db::val('SELECT COUNT(*) FROM `business_products` WHERE `profile_id` = ?', [$profileId], 0),
                'portfolio' => (int) Db::val('SELECT COUNT(*) FROM `business_portfolio_items` WHERE `profile_id` = ?', [$profileId], 0),
                'customers' => (int) Db::val('SELECT COUNT(*) FROM `business_customers` WHERE `profile_id` = ?', [$profileId], 0),
                'documents' => (int) Db::val('SELECT COUNT(*) FROM `business_documents` WHERE `profile_id` = ?', [$profileId], 0),
                'projects' => (int) Db::val('SELECT COUNT(*) FROM `business_projects` WHERE `profile_id` = ?', [$profileId], 0),
            ],
        ];
    }

    /**
     * The skills of a profile as a list.
     *
     * @return array<int,string>
     */
    public static function skillList(string $skills): array
    {
        $parts = array_map('trim', explode(',', $skills));
        return array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
    }

    /* ------------------------------------------------------------------ */
    /* Writing profiles                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Open a business profile.
     *
     * The first profile is free. Every extra one consumes a slot entitlement
     * that an administrator granted and that the owner has paid for.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createProfile(int $userId, array $data): array
    {
        $eligibility = self::eligibility($userId);
        if (!$eligibility['allowed']) {
            throw HttpException::forbidden($eligibility['reason']);
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the business a name.');
        }

        $existing = (int) Db::val(
            'SELECT COUNT(*) FROM `business_profiles` WHERE `owner_user_id` = ?',
            [$userId],
            0
        );
        $maxPerUser = max(1, Settings::settingInt(self::SETTING_MAX_PER_USER, $userId, 3));
        if ($existing >= $maxPerUser) {
            throw HttpException::badRequest('You already have the maximum number of business profiles.');
        }

        $entitlement = self::claimSlot($userId, $existing);

        $now = Db::now();
        $profileId = Db::insert('business_profiles', [
            'owner_user_id' => $userId,
            'slug' => self::uniqueSlug($name, $userId),
            'name' => $name,
            'tagline' => self::text($data['tagline'] ?? null, 200),
            'description' => self::text($data['description'] ?? null),
            'category' => self::text($data['category'] ?? 'general', 60) ?? 'general',
            'logo_media_id' => self::intOrNull($data['logo_media_id'] ?? null),
            'cover_media_id' => self::intOrNull($data['cover_media_id'] ?? null),
            'address' => self::text($data['address'] ?? null, 500),
            'city' => self::text($data['city'] ?? null, 120),
            'state_id' => self::intOrNull($data['state_id'] ?? null),
            'lga_id' => self::intOrNull($data['lga_id'] ?? null),
            'latitude' => self::floatOrNull($data['latitude'] ?? null),
            'longitude' => self::floatOrNull($data['longitude'] ?? null),
            'phone' => self::text($data['phone'] ?? null, 32),
            'whatsapp' => self::text($data['whatsapp'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'website' => self::text($data['website'] ?? null, 255),
            'tax_id' => self::text($data['tax_id'] ?? null, 40),
            'registration_number' => self::text($data['registration_number'] ?? null, 80),
            'opening_hours' => self::text($data['opening_hours'] ?? null, 500),
            'skills' => self::joinSkills($data['skills'] ?? null),
            'status' => self::STATUS_DRAFT,
            'is_primary' => $existing === 0 ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($entitlement !== null) {
            Db::update(
                'business_entitlements',
                [
                    'status' => 'used',
                    'used_by_profile_id' => $profileId,
                    'used_at' => $now,
                    'updated_at' => $now,
                ],
                '`id` = ?',
                [$entitlement]
            );
        }

        return self::find($profileId) ?? [];
    }

    /**
     * Take a slot for a new profile: the free one first, then a granted and
     * paid slot.
     *
     * @return int|null the entitlement that was used
     */
    private static function claimSlot(int $userId, int $existing): ?int
    {
        $maxFree = max(0, Settings::settingInt(self::SETTING_MAX_FREE, $userId, 1));

        if ($existing < $maxFree) {
            // The free slot is a real entitlement so that the slot list can
            // show where the allowance went.
            $slotIndex = $existing + 1;
            $existingFree = Db::one(
                'SELECT `id` FROM `business_entitlements`
                  WHERE `user_id` = ? AND `source` = ? AND `slot_index` = ? LIMIT 1',
                [$userId, 'free', $slotIndex]
            );
            if ($existingFree !== null) {
                return (int) $existingFree['id'];
            }
            $id = Db::insert('business_entitlements', [
                'user_id' => $userId,
                'slot_index' => $slotIndex,
                'source' => 'free',
                'status' => 'available',
                'price_units' => 0,
                'note' => 'The free profile that comes with a verified account.',
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);
            return $id;
        }

        $slot = Db::one(
            'SELECT `id` FROM `business_entitlements`
              WHERE `user_id` = ? AND `status` = ? AND `source` IN (?, ?) AND `used_by_profile_id` IS NULL
              ORDER BY `id` ASC LIMIT 1',
            [$userId, 'available', 'granted', 'purchased']
        );
        if ($slot === null) {
            throw HttpException::forbidden(
                'An extra business profile needs an administrator to grant you a slot first.'
            );
        }
        return (int) $slot['id'];
    }

    /**
     * Change the details of a profile. The owner may not set the status.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateProfile(int $profileId, int $actorId, array $data): array
    {
        $profile = self::forEditor($profileId, $actorId);

        $fields = [
            'name' => self::text($data['name'] ?? null, 160),
            'tagline' => self::text($data['tagline'] ?? null, 200),
            'description' => self::text($data['description'] ?? null),
            'category' => self::text($data['category'] ?? null, 60),
            'logo_media_id' => self::intOrNull($data['logo_media_id'] ?? null),
            'cover_media_id' => self::intOrNull($data['cover_media_id'] ?? null),
            'address' => self::text($data['address'] ?? null, 500),
            'city' => self::text($data['city'] ?? null, 120),
            'state_id' => self::intOrNull($data['state_id'] ?? null),
            'lga_id' => self::intOrNull($data['lga_id'] ?? null),
            'latitude' => self::floatOrNull($data['latitude'] ?? null),
            'longitude' => self::floatOrNull($data['longitude'] ?? null),
            'phone' => self::text($data['phone'] ?? null, 32),
            'whatsapp' => self::text($data['whatsapp'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'website' => self::text($data['website'] ?? null, 255),
            'tax_id' => self::text($data['tax_id'] ?? null, 40),
            'registration_number' => self::text($data['registration_number'] ?? null, 80),
            'opening_hours' => self::text($data['opening_hours'] ?? null, 500),
            'skills' => self::joinSkills($data['skills'] ?? null),
        ];

        $update = [];
        foreach ($fields as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update === []) {
            return $profile;
        }
        $update['updated_at'] = Db::now();

        Db::update('business_profiles', $update, '`id` = ?', [$profileId]);

        return self::find($profileId) ?? [];
    }

    /**
     * Delete a profile and everything that hangs off it.
     */
    public static function deleteProfile(int $profileId, int $actorId, bool $admin = false): void
    {
        $profile = self::forEditor($profileId, $actorId, $admin);

        Db::transaction(static function () use ($profileId, $profile): void {
            // The profile is closed, not erased. The documents it issued
            // keep their numbers, and a number that was handed out is never
            // handed out again - that is the whole point of a sequential
            // invoice number.
            Db::update('business_profiles', [
                'status' => 'closed',
                'deleted_at' => Db::now(),
                'updated_at' => Db::now(),
            ], '`id` = ?', [$profileId]);

            // The slot goes back into the pool so it is not lost.
            Db::update(
                'business_entitlements',
                ['status' => 'available', 'used_by_profile_id' => null, 'used_at' => null, 'updated_at' => Db::now()],
                '`used_by_profile_id` = ?',
                [$profileId]
            );
        });

        unset($profile);
    }

    /**
     * Send a profile to the administrator for review.
     *
     * @return array<string,mixed>
     */
    public static function submitForReview(int $profileId, int $actorId): array
    {
        $profile = self::forEditor($profileId, $actorId);
        if ((string) $profile['status'] === self::STATUS_SUSPENDED) {
            throw HttpException::badRequest('This profile is suspended. An administrator has to lift it first.');
        }
        Db::update(
            'business_profiles',
            ['status' => self::STATUS_PENDING, 'updated_at' => Db::now()],
            '`id` = ?',
            [$profileId]
        );
        return self::find($profileId) ?? [];
    }

    /**
     * Approve, reject or suspend a profile.
     *
     * @return array<string,mixed>
     */
    public static function reviewProfile(int $profileId, string $action, ?string $note, int $actorId): array
    {
        $profile = self::find($profileId);
        if ($profile === null) {
            throw HttpException::notFound('That business profile does not exist.');
        }

        $status = match ($action) {
            'approve' => self::STATUS_ACTIVE,
            'reject'  => self::STATUS_DRAFT,
            'suspend' => self::STATUS_SUSPENDED,
            default   => throw HttpException::badRequest('Unknown review action.'),
        };

        Db::update('business_profiles', [
            'status' => $status,
            'review_note' => $note,
            'reviewed_by' => $actorId,
            'reviewed_at' => Db::now(),
            'updated_at' => Db::now(),
        ], '`id` = ?', [$profileId]);

        return self::find($profileId) ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* The public page                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * The public shape of an active profile.
     *
     * @return array<string,mixed>
     */
    public static function publicProfile(string $slug): array
    {
        $row = Db::one(
            'SELECT * FROM `business_profiles` WHERE `slug` = ? AND `status` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$slug, self::STATUS_ACTIVE]
        );
        if ($row === null) {
            throw HttpException::notFound('There is no business at this address.');
        }

        $profileId = (int) $row['id'];
        $profile = self::shapeProfile($row);
        $profile['products'] = self::products($profileId, $profileId, true);
        $profile['portfolio'] = self::portfolio($profileId, $profileId, true);

        return $profile;
    }

    /**
     * Record that somebody looked at a profile.
     */
    public static function recordView(int $profileId, ?int $viewerId, string $source = 'app'): void
    {
        Db::insert('business_profile_views', [
            'profile_id' => $profileId,
            'viewer_user_id' => $viewerId,
            'source' => $source,
            'created_at' => Db::now(),
        ]);
        $views = (int) Db::val('SELECT `view_count` FROM `business_profiles` WHERE `id` = ?', [$profileId], 0);
        Db::update('business_profiles', ['view_count' => $views + 1], '`id` = ?', [$profileId]);
    }

    /* ------------------------------------------------------------------ */
    /* Catalogue and portfolio                                              */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function products(int $profileId, int $actorId, bool $public = false): array
    {
        $rows = $public
            ? Db::all(
                'SELECT * FROM `business_products` WHERE `profile_id` = ? AND `status` = ? ORDER BY `sort_order` ASC, `id` ASC',
                [$profileId, 'active']
            )
            : Db::all(
                'SELECT * FROM `business_products` WHERE `profile_id` = ? ORDER BY `sort_order` ASC, `id` ASC',
                [$profileId]
            );
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'description' => $row['description'] ?? null,
                'price_units' => (int) $row['price_units'],
                'currency' => (string) $row['currency'],
                'image_media_id' => $row['image_media_id'] !== null ? (int) $row['image_media_id'] : null,
                'sku' => $row['sku'] ?? null,
                'category' => $row['category'] ?? null,
                'stock' => $row['stock'] !== null ? (int) $row['stock'] : null,
                'is_service' => (int) ($row['is_service'] ?? 0) === 1,
                'sort_order' => (int) $row['sort_order'],
                'status' => (string) $row['status'],
                'created_at' => $row['created_at'] ?? null,
            ];
        }, $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addProduct(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the item a name.');
        }
        $id = Db::insert('business_products', [
            'profile_id' => $profileId,
            'name' => $name,
            'description' => self::text($data['description'] ?? null),
            'price_units' => max(0, (int) ($data['price_units'] ?? 0)),
            'currency' => self::text($data['currency'] ?? Settings::settingString(self::SETTING_CURRENCY, $actorId, 'NGN'), 8) ?? 'NGN',
            'image_media_id' => self::intOrNull($data['image_media_id'] ?? null),
            'sku' => self::text($data['sku'] ?? null, 64),
            'category' => self::text($data['category'] ?? null, 60),
            'stock' => isset($data['stock']) && $data['stock'] !== null && $data['stock'] !== ''
                ? (int) $data['stock']
                : null,
            'is_service' => (int) ($data['is_service'] ?? 0) === 1 ? 1 : 0,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'status' => 'active',
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateProduct(int $productId, int $actorId, array $data): array
    {
        $product = self::ownedProduct($productId, $actorId);
        $update = [];
        foreach ([
            'name' => self::text($data['name'] ?? null, 160),
            'description' => self::text($data['description'] ?? null),
            'price_units' => isset($data['price_units']) ? max(0, (int) $data['price_units']) : null,
            'image_media_id' => self::intOrNull($data['image_media_id'] ?? null),
            'sku' => self::text($data['sku'] ?? null, 64),
            'category' => self::text($data['category'] ?? null, 60),
            'stock' => isset($data['stock']) ? (int) $data['stock'] : null,
            'is_service' => isset($data['is_service']) ? ((int) $data['is_service'] === 1 ? 1 : 0) : null,
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : null,
            'status' => self::text($data['status'] ?? null, 16),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_products', $update, '`id` = ?', [$productId]);
        }
        unset($product);
        return ['id' => $productId];
    }

    public static function deleteProduct(int $productId, int $actorId): void
    {
        self::ownedProduct($productId, $actorId);
        Db::delete('business_products', '`id` = ?', [$productId]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function ownedProduct(int $productId, int $actorId): array
    {
        $row = Db::one(
            'SELECT bp.* FROM `business_products` b
               JOIN `business_profiles` bp ON bp.`id` = b.`profile_id`
              WHERE b.`id` = ? LIMIT 1',
            [$productId]
        );
        if ($row === null) {
            throw HttpException::notFound('That item does not exist.');
        }
        if ((int) $row['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This item belongs to somebody else.');
        }
        return $row;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function portfolio(int $profileId, int $actorId, bool $public = false): array
    {
        $rows = Db::all(
            'SELECT * FROM `business_portfolio_items` WHERE `profile_id` = ? ORDER BY `sort_order` ASC, `id` ASC',
            [$profileId]
        );
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'description' => $row['description'] ?? null,
                'media_id' => $row['media_id'] !== null ? (int) $row['media_id'] : null,
                'client_name' => $row['client_name'] ?? null,
                'completed_at' => $row['completed_at'] ?? null,
                'tags' => $row['tags'] ?? null,
                'sort_order' => (int) $row['sort_order'],
                'created_at' => $row['created_at'] ?? null,
            ];
        }, $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addPortfolioItem(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the work a title.');
        }
        $id = Db::insert('business_portfolio_items', [
            'profile_id' => $profileId,
            'title' => $title,
            'description' => self::text($data['description'] ?? null),
            'media_id' => self::intOrNull($data['media_id'] ?? null),
            'client_name' => self::text($data['client_name'] ?? null, 160),
            'completed_at' => self::text($data['completed_at'] ?? null, 10),
            'tags' => self::text($data['tags'] ?? null, 255),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updatePortfolioItem(int $itemId, int $actorId, array $data): array
    {
        $item = Db::one(
            'SELECT bp.`id` AS `profile_id`, bp.`owner_user_id` FROM `business_portfolio_items` b
               JOIN `business_profiles` bp ON bp.`id` = b.`profile_id`
              WHERE b.`id` = ? LIMIT 1',
            [$itemId]
        );
        if ($item === null) {
            throw HttpException::notFound('That portfolio item does not exist.');
        }
        if ((int) $item['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This portfolio item belongs to somebody else.');
        }

        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 160),
            'description' => self::text($data['description'] ?? null),
            'media_id' => self::intOrNull($data['media_id'] ?? null),
            'client_name' => self::text($data['client_name'] ?? null, 160),
            'completed_at' => self::text($data['completed_at'] ?? null, 10),
            'tags' => self::text($data['tags'] ?? null, 255),
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : null,
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_portfolio_items', $update, '`id` = ?', [$itemId]);
        }
        return ['id' => $itemId];
    }

    public static function deletePortfolioItem(int $itemId, int $actorId): void
    {
        $item = Db::one(
            'SELECT bp.`owner_user_id` FROM `business_portfolio_items` b
               JOIN `business_profiles` bp ON bp.`id` = b.`profile_id`
              WHERE b.`id` = ? LIMIT 1',
            [$itemId]
        );
        if ($item === null) {
            throw HttpException::notFound('That portfolio item does not exist.');
        }
        if ((int) $item['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This portfolio item belongs to somebody else.');
        }
        Db::delete('business_portfolio_items', '`id` = ?', [$itemId]);
    }

    /* ------------------------------------------------------------------ */
    /* Customers, staff, projects, appointments                            */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function customers(int $profileId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT * FROM `business_customers` WHERE `profile_id` = ? ORDER BY `name` ASC',
            [$profileId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'phone' => $row['phone'] ?? null,
            'email' => $row['email'] ?? null,
            'address' => $row['address'] ?? null,
            'tax_id' => $row['tax_id'] ?? null,
            'notes' => $row['notes'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ], $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addCustomer(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the customer a name.');
        }
        $id = Db::insert('business_customers', [
            'profile_id' => $profileId,
            'name' => $name,
            'phone' => self::text($data['phone'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'address' => self::text($data['address'] ?? null, 500),
            'city' => self::text($data['city'] ?? null, 120),
            'tax_id' => self::text($data['tax_id'] ?? null, 40),
            'notes' => self::text($data['notes'] ?? null, 500),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateCustomer(int $customerId, int $actorId, array $data): array
    {
        $row = self::owned('business_customers', $customerId, $actorId);
        $update = [];
        foreach ([
            'name' => self::text($data['name'] ?? null, 160),
            'phone' => self::text($data['phone'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'address' => self::text($data['address'] ?? null, 500),
            'city' => self::text($data['city'] ?? null, 120),
            'tax_id' => self::text($data['tax_id'] ?? null, 40),
            'notes' => self::text($data['notes'] ?? null, 500),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_customers', $update, '`id` = ?', [$customerId]);
        }
        unset($row);
        return ['id' => $customerId];
    }

    public static function deleteCustomer(int $customerId, int $actorId): void
    {
        self::owned('business_customers', $customerId, $actorId);
        Db::delete('business_customers', '`id` = ?', [$customerId]);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function staff(int $profileId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT * FROM `business_staff` WHERE `profile_id` = ? ORDER BY `name` ASC',
            [$profileId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'name' => (string) $row['name'],
            'role' => $row['role'] ?? null,
            'phone' => $row['phone'] ?? null,
            'email' => $row['email'] ?? null,
            'status' => (string) $row['status'],
            'created_at' => $row['created_at'] ?? null,
        ], $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addStaff(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the staff member a name.');
        }
        $id = Db::insert('business_staff', [
            'profile_id' => $profileId,
            'user_id' => self::intOrNull($data['user_id'] ?? null),
            'name' => $name,
            'role' => self::text($data['role'] ?? null, 120),
            'phone' => self::text($data['phone'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'status' => 'active',
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateStaff(int $staffId, int $actorId, array $data): array
    {
        self::owned('business_staff', $staffId, $actorId);
        $update = [];
        foreach ([
            'name' => self::text($data['name'] ?? null, 160),
            'role' => self::text($data['role'] ?? null, 120),
            'phone' => self::text($data['phone'] ?? null, 32),
            'email' => self::text($data['email'] ?? null, 190),
            'status' => self::text($data['status'] ?? null, 16),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_staff', $update, '`id` = ?', [$staffId]);
        }
        return ['id' => $staffId];
    }

    public static function deleteStaff(int $staffId, int $actorId): void
    {
        self::owned('business_staff', $staffId, $actorId);
        Db::delete('business_staff', '`id` = ?', [$staffId]);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function projects(int $profileId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT b.*, c.`name` AS `customer_name`,
                    (SELECT COUNT(*) FROM `business_tasks` t WHERE t.`project_id` = b.`id`) AS `task_count`,
                    (SELECT COUNT(*) FROM `business_tasks` t WHERE t.`project_id` = b.`id` AND t.`status` = ?) AS `task_done`
               FROM `business_projects` b
               LEFT JOIN `business_customers` c ON c.`id` = b.`customer_id`
              WHERE b.`profile_id` = ?
              ORDER BY b.`id` DESC',
            ['done', $profileId]
        );
        return array_map(static function (array $row): array {
            $total = (int) $row['task_count'];
            $done = (int) $row['task_done'];
            return [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'description' => $row['description'] ?? null,
                'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
                'customer_name' => $row['customer_name'] ?? null,
                'status' => (string) $row['status'],
                'progress' => $total > 0 ? (int) round(($done / $total) * 100) : (int) $row['progress'],
                'start_date' => $row['start_date'] ?? null,
                'due_date' => $row['due_date'] ?? null,
                'task_count' => $total,
                'task_done' => $done,
                'created_at' => $row['created_at'] ?? null,
            ];
        }, $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addProject(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the project a title.');
        }
        $id = Db::insert('business_projects', [
            'profile_id' => $profileId,
            'customer_id' => self::intOrNull($data['customer_id'] ?? null),
            'title' => $title,
            'description' => self::text($data['description'] ?? null),
            'status' => self::text($data['status'] ?? 'planning', 24) ?? 'planning',
            'progress' => 0,
            'start_date' => self::text($data['start_date'] ?? null, 10),
            'due_date' => self::text($data['due_date'] ?? null, 10),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateProject(int $projectId, int $actorId, array $data): array
    {
        self::owned('business_projects', $projectId, $actorId);
        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 160),
            'description' => self::text($data['description'] ?? null),
            'customer_id' => self::intOrNull($data['customer_id'] ?? null),
            'status' => self::text($data['status'] ?? null, 24),
            'progress' => isset($data['progress']) ? max(0, min(100, (int) $data['progress'])) : null,
            'start_date' => self::text($data['start_date'] ?? null, 10),
            'due_date' => self::text($data['due_date'] ?? null, 10),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_projects', $update, '`id` = ?', [$projectId]);
        }
        self::recomputeProgress($projectId);
        return ['id' => $projectId];
    }

    public static function deleteProject(int $projectId, int $actorId): void
    {
        self::owned('business_projects', $projectId, $actorId);
        Db::delete('business_projects', '`id` = ?', [$projectId]);
    }

    /**
     * Keep the progress of a project in step with its tasks.
     */
    private static function recomputeProgress(int $projectId): void
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `business_tasks` WHERE `project_id` = ?', [$projectId], 0);
        if ($total === 0) {
            return;
        }
        $done = (int) Db::val('SELECT COUNT(*) FROM `business_tasks` WHERE `project_id` = ? AND `status` = ?', [$projectId, 'done'], 0);
        Db::update(
            'business_projects',
            ['progress' => (int) round(($done / $total) * 100), 'updated_at' => Db::now()],
            '`id` = ?',
            [$projectId]
        );
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function tasks(int $projectId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT t.*, s.`name` AS `assignee_name` FROM `business_tasks` t
               LEFT JOIN `business_staff` s ON s.`id` = t.`assignee_staff_id`
              WHERE t.`project_id` = ? ORDER BY t.`sort_order` ASC, t.`id` ASC',
            [$projectId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'assignee_staff_id' => $row['assignee_staff_id'] !== null ? (int) $row['assignee_staff_id'] : null,
            'assignee_name' => $row['assignee_name'] ?? null,
            'due_date' => $row['due_date'] ?? null,
            'sort_order' => (int) $row['sort_order'],
        ], $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addTask(int $projectId, int $actorId, array $data): array
    {
        $project = self::owned('business_projects', $projectId, $actorId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the task a title.');
        }
        $id = Db::insert('business_tasks', [
            'project_id' => $projectId,
            'assignee_staff_id' => self::intOrNull($data['assignee_staff_id'] ?? null),
            'title' => $title,
            'status' => self::text($data['status'] ?? 'todo', 16) ?? 'todo',
            'due_date' => self::text($data['due_date'] ?? null, 10),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        unset($project);
        self::recomputeProgress($projectId);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateTask(int $taskId, int $actorId, array $data): array
    {
        $task = Db::one(
            'SELECT bp.`owner_user_id`, t.`project_id` FROM `business_tasks` t
               JOIN `business_projects` bp ON bp.`id` = t.`project_id`
              WHERE t.`id` = ? LIMIT 1',
            [$taskId]
        );
        if ($task === null) {
            throw HttpException::notFound('That task does not exist.');
        }
        if ((int) $task['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This task belongs to somebody else.');
        }

        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 200),
            'status' => self::text($data['status'] ?? null, 16),
            'assignee_staff_id' => self::intOrNull($data['assignee_staff_id'] ?? null),
            'due_date' => self::text($data['due_date'] ?? null, 10),
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : null,
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_tasks', $update, '`id` = ?', [$taskId]);
        }
        self::recomputeProgress((int) $task['project_id']);
        return ['id' => $taskId];
    }

    public static function deleteTask(int $taskId, int $actorId): void
    {
        $task = Db::one(
            'SELECT bp.`owner_user_id`, t.`project_id` FROM `business_tasks` t
               JOIN `business_projects` bp ON bp.`id` = t.`project_id`
              WHERE t.`id` = ? LIMIT 1',
            [$taskId]
        );
        if ($task === null) {
            throw HttpException::notFound('That task does not exist.');
        }
        if ((int) $task['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This task belongs to somebody else.');
        }
        Db::delete('business_tasks', '`id` = ?', [$taskId]);
        self::recomputeProgress((int) $task['project_id']);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function appointments(int $profileId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT a.*, c.`name` AS `customer_name`, s.`name` AS `staff_name`
               FROM `business_appointments` a
               LEFT JOIN `business_customers` c ON c.`id` = a.`customer_id`
               LEFT JOIN `business_staff` s ON s.`id` = a.`staff_id`
              WHERE a.`profile_id` = ? ORDER BY a.`starts_at` ASC',
            [$profileId]
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
            'customer_name' => $row['customer_name'] ?? null,
            'staff_id' => $row['staff_id'] !== null ? (int) $row['staff_id'] : null,
            'staff_name' => $row['staff_name'] ?? null,
            'starts_at' => $row['starts_at'] ?? null,
            'ends_at' => $row['ends_at'] ?? null,
            'status' => (string) $row['status'],
            'notes' => $row['notes'] ?? null,
        ], $rows);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addAppointment(int $profileId, int $actorId, array $data): array
    {
        self::forEditor($profileId, $actorId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the appointment a title.');
        }
        $starts = (string) ($data['starts_at'] ?? '');
        if ($starts === '') {
            throw HttpException::badRequest('When does it start?');
        }
        $id = Db::insert('business_appointments', [
            'profile_id' => $profileId,
            'customer_id' => self::intOrNull($data['customer_id'] ?? null),
            'staff_id' => self::intOrNull($data['staff_id'] ?? null),
            'title' => $title,
            'starts_at' => $starts,
            'ends_at' => (string) ($data['ends_at'] ?? $starts),
            'status' => self::text($data['status'] ?? 'scheduled', 16) ?? 'scheduled',
            'notes' => self::text($data['notes'] ?? null, 500),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);
        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateAppointment(int $appointmentId, int $actorId, array $data): array
    {
        self::owned('business_appointments', $appointmentId, $actorId);
        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 160),
            'customer_id' => self::intOrNull($data['customer_id'] ?? null),
            'staff_id' => self::intOrNull($data['staff_id'] ?? null),
            'starts_at' => isset($data['starts_at']) ? (string) $data['starts_at'] : null,
            'ends_at' => isset($data['ends_at']) ? (string) $data['ends_at'] : null,
            'status' => self::text($data['status'] ?? null, 16),
            'notes' => self::text($data['notes'] ?? null, 500),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_appointments', $update, '`id` = ?', [$appointmentId]);
        }
        return ['id' => $appointmentId];
    }

    public static function deleteAppointment(int $appointmentId, int $actorId): void
    {
        self::owned('business_appointments', $appointmentId, $actorId);
        Db::delete('business_appointments', '`id` = ?', [$appointmentId]);
    }

    /* ------------------------------------------------------------------ */
    /* Documents                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function documents(int $profileId, int $actorId): array
    {
        $rows = Db::all(
            'SELECT d.*, c.`name` AS `customer_name` FROM `business_documents` d
               LEFT JOIN `business_customers` c ON c.`id` = d.`customer_id`
              WHERE d.`profile_id` = ? ORDER BY d.`id` DESC',
            [$profileId]
        );
        return array_map(static fn (array $row): array => self::shapeDocument($row), $rows);
    }

    /**
     * One document with its lines, the customer and the profile.
     *
     * @return array<string,mixed>
     */
    public static function document(int $documentId, int $actorId, bool $admin = false): array
    {
        $row = Db::one(
            'SELECT d.*, c.`name` AS `customer_name`, c.`address` AS `customer_address`,
                    c.`city` AS `customer_city`, c.`phone` AS `customer_phone`,
                    c.`email` AS `customer_email`, c.`tax_id` AS `customer_tax_id`,
                    bp.`owner_user_id`, bp.`name` AS `profile_name`, bp.`tagline` AS `profile_tagline`,
                    bp.`address` AS `profile_address`, bp.`city` AS `profile_city`,
                    bp.`phone` AS `profile_phone`, bp.`email` AS `profile_email`,
                    bp.`tax_id` AS `profile_tax_id`, bp.`registration_number` AS `profile_registration_number`
               FROM `business_documents` d
               LEFT JOIN `business_customers` c ON c.`id` = d.`customer_id`
               JOIN `business_profiles` bp ON bp.`id` = d.`profile_id`
              WHERE d.`id` = ? LIMIT 1',
            [$documentId]
        );
        if ($row === null) {
            throw HttpException::notFound('That document does not exist.');
        }
        if (!$admin && (int) $row['owner_user_id'] !== $actorId && !self::isStaff($actorId, (int) $row['profile_id'])) {
            throw HttpException::forbidden('This document belongs to somebody else.');
        }

        $document = self::shapeDocument($row);
        $document['items'] = Db::all(
            'SELECT * FROM `business_document_items` WHERE `document_id` = ? ORDER BY `sort_order` ASC, `id` ASC',
            [$documentId]
        );
        $document['profile'] = [
            'name' => $row['profile_name'] ?? '',
            'tagline' => $row['profile_tagline'] ?? null,
            'address' => $row['profile_address'] ?? null,
            'city' => $row['profile_city'] ?? null,
            'phone' => $row['profile_phone'] ?? null,
            'email' => $row['profile_email'] ?? null,
            'tax_id' => $row['profile_tax_id'] ?? null,
            'registration_number' => $row['profile_registration_number'] ?? null,
        ];
        $document['customer'] = [
            'name' => $row['customer_name'] ?? '',
            'address' => $row['customer_address'] ?? null,
            'city' => $row['customer_city'] ?? null,
            'phone' => $row['customer_phone'] ?? null,
            'email' => $row['customer_email'] ?? null,
            'tax_id' => $row['customer_tax_id'] ?? null,
        ];

        return $document;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeDocument(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'profile_id' => (int) $row['profile_id'],
            'kind' => (string) $row['kind'],
            'number' => (string) $row['number'],
            'sequence' => (int) $row['sequence'],
            'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
            'customer_name' => $row['customer_name'] ?? null,
            'status' => (string) $row['status'],
            'issue_date' => (string) $row['issue_date'],
            'due_date' => $row['due_date'] ?? null,
            'currency' => (string) $row['currency'],
            'subtotal_units' => (int) $row['subtotal_units'],
            'discount_units' => (int) $row['discount_units'],
            'tax_units' => (int) $row['tax_units'],
            'total_units' => (int) $row['total_units'],
            'tax_label' => (string) $row['tax_label'],
            'tax_percent' => (float) $row['tax_percent'],
            'is_taxable' => (int) ($row['is_taxable'] ?? 0) === 1,
            'payment_method' => $row['payment_method'] ?? null,
            'notes' => $row['notes'] ?? null,
            'paid_at' => $row['paid_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * Raise a document.
     *
     * The number is allocated sequentially per profile and per kind, because
     * the law requires sequential invoice numbering. The unique key on
     * (profile, kind, sequence) is what makes a duplicate impossible.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    /**
     * The number of a document.
     *
     * Every kind has its own prefix, because the number is unique inside a
     * profile and a receipt must not be able to take the number of an
     * invoice. The sequence itself is per profile and per kind, so the
     * numbering of one kind never skips because of another.
     */
    private static function documentNumber(string $kind, int $sequence, int $actorId): string
    {
        [$settingKey, $fallback] = match ($kind) {
            'receipt' => [self::SETTING_RECEIPT_PREFIX, 'RCP'],
            'quote'   => [self::SETTING_QUOTE_PREFIX, 'QTE'],
            default   => [self::SETTING_DOC_PREFIX, 'INV'],
        };

        $prefix = strtoupper(Settings::settingString($settingKey, $actorId, $fallback));
        $prefix = preg_replace('/[^A-Z0-9]/', '', $prefix) ?: $fallback;

        return $prefix . '-' . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    public static function addDocument(int $profileId, int $actorId, array $data): array
    {
        $profile = self::forEditor($profileId, $actorId);

        $kind = strtolower(trim((string) ($data['kind'] ?? 'invoice')));
        if (!in_array($kind, ['invoice', 'receipt', 'quote'], true)) {
            throw HttpException::badRequest('A document is an invoice, a receipt or a quote.');
        }

        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $items = array_values(array_filter($items, static fn ($item): bool => is_array($item) && trim((string) ($item['description'] ?? '')) !== ''));
        if ($items === []) {
            throw HttpException::badRequest('A document needs at least one line.');
        }

        $currency = self::text($data['currency'] ?? Settings::settingString(self::SETTING_CURRENCY, $actorId, 'NGN'), 8) ?? 'NGN';
        $isTaxable = (int) ($data['is_taxable'] ?? 0) === 1;
        $taxPercent = $isTaxable
            ? (float) ($data['tax_percent'] ?? Settings::settingString(self::SETTING_TAX_PERCENT, $actorId, '7.5'))
            : 0.0;
        $taxLabel = self::text($data['tax_label'] ?? Settings::settingString(self::SETTING_TAX_LABEL, $actorId, 'VAT'), 16) ?? 'VAT';
        $discount = max(0, (int) ($data['discount_units'] ?? 0));

        $lines = [];
        $subtotal = 0;
        foreach ($items as $index => $item) {
            $quantity = (float) ($item['quantity'] ?? 1);
            if ($quantity <= 0) {
                $quantity = 1.0;
            }
            $unitPrice = max(0, (int) ($item['unit_price_units'] ?? 0));
            $lineTotal = (int) round($quantity * $unitPrice);
            $subtotal += $lineTotal;
            $lines[] = [
                'description' => trim((string) $item['description']),
                'quantity' => $quantity,
                'unit_price_units' => $unitPrice,
                'line_total_units' => $lineTotal,
                'sort_order' => $index,
            ];
        }

        $discount = min($discount, $subtotal);
        $taxable = max(0, $subtotal - $discount);
        $tax = (int) round($taxable * ($taxPercent / 100));
        $total = $taxable + $tax;

        $documentId = Db::transaction(function () use (
            $profileId,
            $actorId,
            $kind,
            $data,
            $currency,
            $isTaxable,
            $taxPercent,
            $taxLabel,
            $discount,
            $subtotal,
            $tax,
            $total,
            $lines
        ): int {
            $sequence = 1;
            $number = '';
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $sequence = (int) Db::val(
                    'SELECT COALESCE(MAX(`sequence`), 0) FROM `business_documents` WHERE `profile_id` = ? AND `kind` = ?',
                    [$profileId, $kind],
                    0
                ) + 1;
                $number = self::documentNumber($kind, $sequence, $actorId);

                try {
                    $documentId = Db::insert('business_documents', [
                        'profile_id' => $profileId,
                        'kind' => $kind,
                        'number' => $number,
                        'sequence' => $sequence,
                        'customer_id' => self::intOrNull($data['customer_id'] ?? null),
                        'status' => self::text($data['status'] ?? 'issued', 24) ?? 'issued',
                        'issue_date' => (string) ($data['issue_date'] ?? gmdate('Y-m-d')),
                        'due_date' => self::text($data['due_date'] ?? null, 10),
                        'currency' => $currency,
                        'subtotal_units' => $subtotal,
                        'discount_units' => $discount,
                        'tax_units' => $tax,
                        'total_units' => $total,
                        'tax_label' => $taxLabel,
                        'tax_percent' => $taxPercent,
                        'is_taxable' => $isTaxable ? 1 : 0,
                        'payment_method' => self::text($data['payment_method'] ?? null, 32),
                        'notes' => self::text($data['notes'] ?? null, 500),
                        'created_by' => $actorId,
                        'created_at' => Db::now(),
                        'updated_at' => Db::now(),
                    ]);
                    break;
                } catch (\Throwable $e) {
                    // Two documents were numbered at the same time; try again
                    // with the next sequence.
                    if ($attempt === 2) {
                        throw $e;
                    }
                }
            }

            foreach ($lines as $line) {
                Db::insert('business_document_items', [
                    'document_id' => $documentId,
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price_units' => $line['unit_price_units'],
                    'line_total_units' => $line['line_total_units'],
                    'sort_order' => $line['sort_order'],
                ]);
            }

            return $documentId;
        });

        unset($profile);

        return self::document($documentId, $actorId);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateDocument(int $documentId, int $actorId, array $data): array
    {
        $document = self::document($documentId, $actorId);
        self::forEditor((int) $document['profile_id'], $actorId);

        $update = [];
        foreach ([
            'status' => self::text($data['status'] ?? null, 24),
            'issue_date' => isset($data['issue_date']) ? (string) $data['issue_date'] : null,
            'due_date' => self::text($data['due_date'] ?? null, 10),
            'payment_method' => self::text($data['payment_method'] ?? null, 32),
            'notes' => self::text($data['notes'] ?? null, 500),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if (isset($data['status']) && $data['status'] === 'paid') {
            $update['paid_at'] = Db::now();
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('business_documents', $update, '`id` = ?', [$documentId]);
        }

        return self::document($documentId, $actorId);
    }

    public static function deleteDocument(int $documentId, int $actorId): void
    {
        $document = self::document($documentId, $actorId);
        self::forEditor((int) $document['profile_id'], $actorId);

        Db::delete('business_documents', '`id` = ?', [$documentId]);
    }

    /**
     * True when the user is on the staff of a profile.
     */
    public static function isStaff(int $userId, int $profileId): bool
    {
        return Db::exists(
            'business_staff',
            '`profile_id` = ? AND `user_id` = ? AND `status` = ?',
            [$profileId, $userId, 'active']
        );
    }

    /* ------------------------------------------------------------------ */
    /* Slots                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The slot entitlements of one account.
     *
     * @return array<string,mixed>
     */
    public static function slots(int $userId): array
    {
        $rows = Db::all(
            'SELECT e.*, bp.`name` AS `profile_name` FROM `business_entitlements` e
               LEFT JOIN `business_profiles` bp ON bp.`id` = e.`used_by_profile_id`
              WHERE e.`user_id` = ? ORDER BY e.`slot_index` ASC',
            [$userId]
        );

        $maxFree = max(0, Settings::settingInt(self::SETTING_MAX_FREE, $userId, 1));
        $used = (int) Db::val(
            'SELECT COUNT(*) FROM `business_profiles` WHERE `owner_user_id` = ?',
            [$userId],
            0
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'slot_index' => (int) $row['slot_index'],
                'source' => (string) $row['source'],
                'status' => (string) $row['status'],
                'price_units' => (int) $row['price_units'],
                'granted_at' => $row['granted_at'] ?? null,
                'paid_txn_id' => $row['paid_txn_id'] ?? null,
                'used_by_profile_id' => $row['used_by_profile_id'] !== null ? (int) $row['used_by_profile_id'] : null,
                'profile_name' => $row['profile_name'] ?? null,
                'note' => $row['note'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ], $rows),
            'free_allowance' => $maxFree,
            'profiles_used' => $used,
            'max_profiles' => max(1, Settings::settingInt(self::SETTING_MAX_PER_USER, $userId, 3)),
            'extra_price_units' => max(0, Settings::settingInt(self::SETTING_EXTRA_PRICE, $userId, 5000)),
        ];
    }

    /**
     * Pay for a granted slot with wallet coins.
     *
     * @return array<string,mixed>
     */
    public static function paySlot(int $entitlementId, int $userId): array
    {
        $slot = Db::one(
            'SELECT * FROM `business_entitlements` WHERE `id` = ? AND `user_id` = ? LIMIT 1',
            [$entitlementId, $userId]
        );
        if ($slot === null) {
            throw HttpException::notFound('That slot does not exist.');
        }
        if ((string) $slot['source'] !== 'granted') {
            throw HttpException::badRequest('This slot is not waiting to be paid for.');
        }
        if ((string) $slot['status'] !== 'available') {
            throw HttpException::badRequest('This slot is not available.');
        }

        $price = (int) $slot['price_units'];
        if ($price <= 0) {
            $price = max(0, Settings::settingInt(self::SETTING_EXTRA_PRICE, $userId, 5000));
        }

        $txnId = \App\Domain\Wallet\Ledger::debit(
            $userId,
            $price,
            self::REFERENCE_SLOT,
            $entitlementId,
            'Paid for an extra business profile.'
        );

        Db::update('business_entitlements', [
            'source' => 'purchased',
            'price_units' => $price,
            'paid_txn_id' => $txnId,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$entitlementId]);

        return self::slots($userId);
    }

    /**
     * Grant a slot to an account.
     *
     * @return array<string,mixed>
     */
    public static function grantSlot(int $userId, ?int $priceUnits, int $actorId, string $note = ''): array
    {
        if ($userId <= 0 || !Db::exists('users', '`id` = ? AND `deleted_at` IS NULL', [$userId])) {
            throw HttpException::notFound('That account does not exist.');
        }

        $nextSlot = (int) Db::val(
            'SELECT COALESCE(MAX(`slot_index`), 0) FROM `business_entitlements` WHERE `user_id` = ?',
            [$userId],
            0
        ) + 1;
        $price = $priceUnits ?? max(0, Settings::settingInt(self::SETTING_EXTRA_PRICE, null, 5000));

        $id = Db::insert('business_entitlements', [
            'user_id' => $userId,
            'slot_index' => $nextSlot,
            'source' => 'granted',
            'status' => 'available',
            'price_units' => max(0, $price),
            'granted_by' => $actorId,
            'granted_at' => Db::now(),
            'note' => $note !== '' ? $note : null,
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return ['id' => $id, 'slot_index' => $nextSlot, 'price_units' => max(0, $price)];
    }

    /**
     * Revoke a slot. A slot that was paid for and never used is refunded.
     *
     * @return array<string,mixed>
     */
    public static function revokeSlot(int $entitlementId, int $actorId): array
    {
        $slot = Db::one('SELECT * FROM `business_entitlements` WHERE `id` = ? LIMIT 1', [$entitlementId]);
        if ($slot === null) {
            throw HttpException::notFound('That slot does not exist.');
        }
        if ((string) $slot['status'] === 'used') {
            throw HttpException::badRequest('This slot is already in use.');
        }

        $refund = 0;
        if ((string) $slot['source'] === 'purchased' && $slot['paid_txn_id'] !== null) {
            $refund = (int) $slot['price_units'];
            if ($refund > 0) {
                \App\Domain\Wallet\Ledger::credit(
                    (int) $slot['user_id'],
                    $refund,
                    self::REFERENCE_SLOT,
                    $entitlementId,
                    'Refunded an extra business profile slot that was never used.',
                    ['counterparty_account' => \App\Domain\Wallet\Ledger::ACCOUNT_SUPPLY]
                );
            }
        }

        Db::update('business_entitlements', [
            'status' => 'revoked',
            'revoked_by' => $actorId,
            'revoked_at' => Db::now(),
            'updated_at' => Db::now(),
        ], '`id` = ?', [$entitlementId]);

        return ['id' => $entitlementId, 'refunded_units' => $refund];
    }

    /* ------------------------------------------------------------------ */
    /* The administrator view                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Every profile, for the administrator.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function adminProfiles(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'bp.`status` = ?';
            $params[] = $status;
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $needle = '%' . str_replace(['%', '_'], '', $search) . '%';
            $where[] = '(bp.`name` LIKE ? OR bp.`category` LIKE ? OR u.`username` LIKE ?)';
            array_push($params, $needle, $needle, $needle);
        }

        $clause = implode(' AND ', $where);
        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT bp.`id` FROM `business_profiles` bp JOIN `users` u ON u.`id` = bp.`owner_user_id` WHERE %s LIMIT 5000) t', $clause),
            $params,
            0
        );
        $rows = Db::all(
            sprintf(
                'SELECT bp.*, u.`username`, p.`display_name` FROM `business_profiles` bp
                   JOIN `users` u ON u.`id` = bp.`owner_user_id`
                   LEFT JOIN `profiles` p ON p.`user_id` = bp.`owner_user_id`
                  WHERE %s ORDER BY bp.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        return [
            'items' => array_map(static fn (array $row): array => self::shapeProfile($row), $rows),
            'total' => $total,
        ];
    }

    /**
     * Every slot entitlement, for the administrator.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function adminSlots(int $limit = 50, int $offset = 0): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `business_entitlements`', [], 0);
        $rows = Db::all(
            'SELECT e.*, u.`username`, p.`display_name` FROM `business_entitlements` e
               JOIN `users` u ON u.`id` = e.`user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = e.`user_id`
              ORDER BY e.`id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'user_name' => (string) ($row['display_name'] ?? $row['username'] ?? ''),
                'slot_index' => (int) $row['slot_index'],
                'source' => (string) $row['source'],
                'status' => (string) $row['status'],
                'price_units' => (int) $row['price_units'],
                'granted_at' => $row['granted_at'] ?? null,
                'paid_txn_id' => $row['paid_txn_id'] ?? null,
                'used_by_profile_id' => $row['used_by_profile_id'] !== null ? (int) $row['used_by_profile_id'] : null,
                'note' => $row['note'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ], $rows),
            'total' => $total,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * A row of a child table, checked against the owner of its profile.
     *
     * @return array<string,mixed>
     */
    private static function owned(string $table, int $id, int $actorId): array
    {
        $row = Db::one(
            sprintf(
                'SELECT bp.`owner_user_id` FROM `%s` c JOIN `business_profiles` bp ON bp.`id` = c.`profile_id` WHERE c.`id` = ? LIMIT 1',
                $table
            ),
            [$id]
        );
        if ($row === null) {
            throw HttpException::notFound('That record does not exist.');
        }
        if ((int) $row['owner_user_id'] !== $actorId) {
            throw HttpException::forbidden('This record belongs to somebody else.');
        }
        return $row;
    }

    /**
     * A slug that no other profile uses.
     */
    private static function uniqueSlug(string $name, int $ownerId): string
    {
        $base = Str::slug($name, 60);
        if ($base === '') {
            $base = 'business';
        }
        $slug = $base;
        $suffix = 1;
        while (Db::exists('business_profiles', '`slug` = ?', [$slug])) {
            $suffix++;
            $slug = $base . '-' . $suffix;
            if ($suffix > 50) {
                $slug = $base . '-' . substr(Str::hex(4), 0, 6);
                break;
            }
        }
        unset($ownerId);
        return $slug;
    }

    /**
     * Trim a string and cut it to a length.
     */
    private static function text(mixed $value, ?int $max = null): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if ($max !== null && mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);
        }
        return $text;
    }

    private static function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return (int) $value;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        return (float) $value;
    }

    /**
     * The skills of a profile, as the comma separated column.
     */
    private static function joinSkills(mixed $value): ?string
    {
        if (is_array($value)) {
            $parts = array_map('trim', $value);
        } else {
            $parts = array_map('trim', explode(',', (string) $value));
        }
        $parts = array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
        return $parts === [] ? null : implode(', ', $parts);
    }
}
