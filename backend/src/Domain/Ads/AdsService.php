<?php
declare(strict_types=1);

namespace App\Domain\Ads;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Wallet\Ledger;

/**
 * The advertising engine: placements, campaigns, delivery and settlement.
 *
 * The money is the hard part. A ledger transaction per impression would be a
 * write-amplification disaster on shared hosting, so the buyer's budget is
 * taken into an escrow account once, and the value that the impressions
 * consumed is moved from escrow into platform revenue in bulk.
 *
 * Two counters describe the state of a campaign:
 *   spent_units    the total cost of the impressions that were served
 *   reserved_units the part of that cost that has not been moved into the
 *                  revenue account yet
 * The escrow holds the budget minus the cost that has already been served.
 */
final class AdsService
{
    /* -- Setting keys (never inline a literal) ---------------------------- */
    public const SETTING_DEFAULT_CPM = 'ads.default_cpm_units';
    public const SETTING_DEFAULT_CPP = 'ads.default_cpp_units';
    public const SETTING_FREQUENCY_CAP = 'ads.frequency_cap_per_day';
    public const SETTING_MIN_VIEW_SECONDS = 'ads.min_view_seconds';
    public const SETTING_SETTLEMENT_MINUTES = 'ads.settlement_interval_minutes';
    public const SETTING_MIN_BUDGET = 'ads.min_budget_units';
    public const SETTING_MAX_BUDGET = 'ads.max_budget_units';
    public const SETTING_DAILY_CAP = 'ads.daily_impression_cap';
    public const SETTING_REQUIRE_VERIFIED = 'ads.require_verified';

    /* -- The ledger accounts ------------------------------------------------ */
    public const ACCOUNT_ESCROW = 'platform:ads_escrow';
    public const ACCOUNT_REVENUE = 'platform:ads_revenue';

    /* -- Ledger reference types --------------------------------------------- */
    public const REFERENCE_ESCROW = 'ads.escrow';
    public const REFERENCE_REVENUE = 'ads.revenue';
    public const REFERENCE_REFUND = 'ads.refund';

    /* -- The pricing models -------------------------------------------------- */
    public const MODEL_CPM = 'cpm';
    public const MODEL_CPP = 'cpp';
    public const MODEL_FLAT = 'flat';

    /**
     * The placements on sale.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function placements(bool $onlyActive = true): array
    {
        $sql = 'SELECT p.*, (SELECT COUNT(*) FROM `ad_campaigns` c WHERE c.`placement_id` = p.`id` AND c.`status` IN (?, ?)) AS `live_campaigns`
                  FROM `ad_placements` p';
        if ($onlyActive) {
            $sql .= ' WHERE p.`is_active` = 1';
        }
        $sql .= ' ORDER BY p.`id` ASC';

        $rows = Db::all($sql, ['live', 'approved']);

        return array_map(static fn (array $row): array => self::shapePlacement($row), $rows);
    }

    /**
     * One placement.
     *
     * @return array<string,mixed>|null
     */
    public static function placement(int $id): ?array
    {
        $row = Db::one('SELECT * FROM `ad_placements` WHERE `id` = ? LIMIT 1', [$id]);
        return $row === null ? null : self::shapePlacement($row);
    }

    /**
     * One placement by its key.
     *
     * @return array<string,mixed>|null
     */
    public static function placementByKey(string $key): ?array
    {
        $row = Db::one('SELECT * FROM `ad_placements` WHERE `key` = ? LIMIT 1', [$key]);
        return $row === null ? null : self::shapePlacement($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapePlacement(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => (string) $row['key'],
            'name' => (string) $row['name'],
            'description' => $row['description'] ?? null,
            'surface' => (string) $row['surface'],
            'position' => (string) $row['position'],
            'is_active' => (int) $row['is_active'] === 1,
            'cpm_units' => (int) $row['cpm_units'],
            'cpp_units' => (int) $row['cpp_units'],
            'flat_units' => (int) $row['flat_units'],
            'allow_cpm' => (int) $row['allow_cpm'] === 1,
            'allow_cpp' => (int) $row['allow_cpp'] === 1,
            'allow_flat' => (int) $row['allow_flat'] === 1,
            'max_active_campaigns' => (int) $row['max_active_campaigns'],
            'daily_impression_cap' => (int) $row['daily_impression_cap'],
            'live_campaigns' => (int) ($row['live_campaigns'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * Create a placement.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createPlacement(array $data): array
    {
        $key = strtolower(trim((string) ($data['key'] ?? '')));
        if ($key === '' || !preg_match('/^[a-z0-9_]{2,64}$/', $key)) {
            throw HttpException::badRequest('A placement key is 2 to 64 lower case letters, digits or underscores.');
        }
        if (Db::exists('ad_placements', '`key` = ?', [$key])) {
            throw HttpException::conflict('A placement with that key already exists.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw HttpException::badRequest('Give the placement a name.');
        }

        $id = Db::insert('ad_placements', [
            'key' => $key,
            'name' => $name,
            'description' => self::text($data['description'] ?? null, 255),
            'surface' => self::text($data['surface'] ?? 'feed', 40) ?? 'feed',
            'position' => self::text($data['position'] ?? 'inline', 40) ?? 'inline',
            'is_active' => (int) ($data['is_active'] ?? 0) === 1 ? 1 : 0,
            'cpm_units' => max(0, (int) ($data['cpm_units'] ?? Settings::settingInt(self::SETTING_DEFAULT_CPM, null, 100))),
            'cpp_units' => max(0, (int) ($data['cpp_units'] ?? Settings::settingInt(self::SETTING_DEFAULT_CPP, null, 50))),
            'flat_units' => max(0, (int) ($data['flat_units'] ?? 0)),
            'allow_cpm' => (int) ($data['allow_cpm'] ?? 1) === 1 ? 1 : 0,
            'allow_cpp' => (int) ($data['allow_cpp'] ?? 1) === 1 ? 1 : 0,
            'allow_flat' => (int) ($data['allow_flat'] ?? 0) === 1 ? 1 : 0,
            'max_active_campaigns' => max(1, (int) ($data['max_active_campaigns'] ?? 1)),
            'daily_impression_cap' => max(0, (int) ($data['daily_impression_cap'] ?? 0)),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return self::placement($id) ?? [];
    }

    /**
     * Change a placement.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updatePlacement(int $id, array $data): array
    {
        $placement = self::placement($id);
        if ($placement === null) {
            throw HttpException::notFound('That placement does not exist.');
        }

        $update = [];
        foreach ([
            'name' => self::text($data['name'] ?? null, 120),
            'description' => self::text($data['description'] ?? null, 255),
            'surface' => self::text($data['surface'] ?? null, 40),
            'position' => self::text($data['position'] ?? null, 40),
            'cpm_units' => isset($data['cpm_units']) ? max(0, (int) $data['cpm_units']) : null,
            'cpp_units' => isset($data['cpp_units']) ? max(0, (int) $data['cpp_units']) : null,
            'flat_units' => isset($data['flat_units']) ? max(0, (int) $data['flat_units']) : null,
            'max_active_campaigns' => isset($data['max_active_campaigns']) ? max(1, (int) $data['max_active_campaigns']) : null,
            'daily_impression_cap' => isset($data['daily_impression_cap']) ? max(0, (int) $data['daily_impression_cap']) : null,
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        foreach (['allow_cpm', 'allow_cpp', 'allow_flat', 'is_active'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $update[$flag] = (int) $data[$flag] === 1 ? 1 : 0;
            }
        }

        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('ad_placements', $update, '`id` = ?', [$id]);
        }

        return self::placement($id) ?? [];
    }

    public static function deletePlacement(int $id): void
    {
        if (!Db::exists('ad_placements', '`id` = ?', [$id])) {
            throw HttpException::notFound('That placement does not exist.');
        }
        Db::delete('ad_placements', '`id` = ?', [$id]);
    }

    /* ------------------------------------------------------------------ */
    /* Campaigns                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * The campaigns of one advertiser.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function campaigns(int $advertiserId): array
    {
        $rows = Db::all(
            'SELECT c.*, p.`name` AS `placement_name`, p.`key` AS `placement_key`
               FROM `ad_campaigns` c
               JOIN `ad_placements` p ON p.`id` = c.`placement_id`
              WHERE c.`advertiser_user_id` = ? ORDER BY c.`id` DESC',
            [$advertiserId]
        );
        return array_map(static fn (array $row): array => self::shapeCampaign($row), $rows);
    }

    /**
     * Every campaign, for the administrator.
     *
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function allCampaigns(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['1 = 1'];
        $params = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'c.`status` = ?';
            $params[] = $status;
        }
        $clause = implode(' AND ', $where);

        $total = (int) Db::val(
            sprintf('SELECT COUNT(*) FROM (SELECT c.`id` FROM `ad_campaigns` c WHERE %s LIMIT 5000) t', $clause),
            $params,
            0
        );
        $rows = Db::all(
            sprintf(
                'SELECT c.*, p.`name` AS `placement_name`, p.`key` AS `placement_key`, u.`username`
                   FROM `ad_campaigns` c
                   JOIN `ad_placements` p ON p.`id` = c.`placement_id`
                   LEFT JOIN `users` u ON u.`id` = c.`advertiser_user_id`
                  WHERE %s ORDER BY c.`id` DESC LIMIT ? OFFSET ?',
                $clause
            ),
            [...$params, $limit, $offset]
        );

        return [
            'items' => array_map(static fn (array $row): array => self::shapeCampaign($row), $rows),
            'total' => $total,
        ];
    }

    /**
     * One campaign.
     *
     * @return array<string,mixed>|null
     */
    public static function campaign(int $id): ?array
    {
        $row = Db::one(
            'SELECT c.*, p.`name` AS `placement_name`, p.`key` AS `placement_key`, u.`username`
               FROM `ad_campaigns` c
               JOIN `ad_placements` p ON p.`id` = c.`placement_id`
               LEFT JOIN `users` u ON u.`id` = c.`advertiser_user_id`
              WHERE c.`id` = ? LIMIT 1',
            [$id]
        );
        return $row === null ? null : self::shapeCampaign($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeCampaign(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'placement_id' => (int) $row['placement_id'],
            'placement_name' => $row['placement_name'] ?? null,
            'placement_key' => $row['placement_key'] ?? null,
            'advertiser_user_id' => $row['advertiser_user_id'] !== null ? (int) $row['advertiser_user_id'] : null,
            'advertiser_name' => $row['username'] ?? null,
            'source' => (string) $row['source'],
            'title' => (string) $row['title'],
            'body' => $row['body'] ?? null,
            'image_media_id' => $row['image_media_id'] !== null ? (int) $row['image_media_id'] : null,
            'target_url' => $row['target_url'] ?? null,
            'pricing_model' => (string) $row['pricing_model'],
            'rate_units' => (int) $row['rate_units'],
            'budget_units' => (int) $row['budget_units'],
            'spent_units' => (int) $row['spent_units'],
            'reserved_units' => (int) $row['reserved_units'],
            'impressions' => (int) $row['impressions'],
            'reach' => (int) $row['reach'],
            'clicks' => (int) $row['clicks'],
            'status' => (string) $row['status'],
            'starts_at' => $row['starts_at'] ?? null,
            'ends_at' => $row['ends_at'] ?? null,
            'review_note' => $row['review_note'] ?? null,
            'escrow_txn_id' => $row['escrow_txn_id'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * Create a campaign.
     *
     * The money is taken when the campaign is approved, not when it is
     * submitted, so a rejected campaign costs the buyer nothing.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createCampaign(int $advertiserId, array $data): array
    {
        if (Settings::settingBool(self::SETTING_REQUIRE_VERIFIED, $advertiserId, true)
            && !\App\Domain\Business\BusinessService::isVerified($advertiserId)) {
            throw HttpException::forbidden('Verify your account before you buy advertising.');
        }

        $placementId = (int) ($data['placement_id'] ?? 0);
        $placement = self::placement($placementId);
        if ($placement === null) {
            throw HttpException::notFound('That placement does not exist.');
        }
        if (!$placement['is_active']) {
            throw HttpException::badRequest('That placement is not on sale.');
        }

        $model = strtolower((string) ($data['pricing_model'] ?? self::MODEL_CPM));
        $allowed = [
            self::MODEL_CPM => $placement['allow_cpm'],
            self::MODEL_CPP => $placement['allow_cpp'],
            self::MODEL_FLAT => $placement['allow_flat'],
        ];
        if (!isset($allowed[$model]) || !$allowed[$model]) {
            throw HttpException::badRequest('That placement does not sell on that pricing model.');
        }
        if ($model === self::MODEL_CPM && !Settings::settingBool('ads.impression_pricing', $advertiserId, true)) {
            throw HttpException::forbidden('Selling by the thousand impressions is switched off.');
        }
        if ($model === self::MODEL_CPP && !Settings::settingBool('ads.reach_pricing', $advertiserId, true)) {
            throw HttpException::forbidden('Selling by the person reached is switched off.');
        }
        if ($model === self::MODEL_FLAT && !Settings::settingBool('ads.flat_pricing', $advertiserId, false)) {
            throw HttpException::forbidden('Selling for a fixed fee is switched off.');
        }

        $rate = (int) ($data['rate_units'] ?? 0);
        if ($rate <= 0) {
            $rate = match ($model) {
                self::MODEL_CPM => $placement['cpm_units'],
                self::MODEL_CPP => $placement['cpp_units'],
                default => $placement['flat_units'],
            };
        }
        if ($rate <= 0) {
            throw HttpException::badRequest('That placement has no rate for the pricing model you chose.');
        }

        $budget = (int) ($data['budget_units'] ?? 0);
        if ($budget <= 0) {
            $budget = $rate;
        }
        $minBudget = max(1, Settings::settingInt(self::SETTING_MIN_BUDGET, $advertiserId, 100));
        $maxBudget = max($minBudget, Settings::settingInt(self::SETTING_MAX_BUDGET, $advertiserId, 1000000));
        if ($budget < $minBudget) {
            throw HttpException::badRequest('The smallest budget is ' . $minBudget . ' units.');
        }
        if ($budget > $maxBudget) {
            throw HttpException::badRequest('The largest budget is ' . $maxBudget . ' units.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Write the title of the ad.');
        }

        $reviewRequired = Settings::settingBool('ads.review_required', $advertiserId, true);

        $id = Db::insert('ad_campaigns', [
            'placement_id' => $placementId,
            'advertiser_user_id' => $advertiserId,
            'source' => 'user',
            'title' => $title,
            'body' => self::text($data['body'] ?? null, 500),
            'image_media_id' => isset($data['image_media_id']) && $data['image_media_id'] !== ''
                ? (int) $data['image_media_id']
                : null,
            'target_url' => self::text($data['target_url'] ?? null, 500),
            'pricing_model' => $model,
            'rate_units' => $rate,
            'budget_units' => $budget,
            'status' => $reviewRequired ? 'pending_review' : 'approved',
            'starts_at' => self::text($data['starts_at'] ?? null, 19),
            'ends_at' => self::text($data['ends_at'] ?? null, 19),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return self::campaign($id) ?? [];
    }

    /**
     * Place a campaign directly, without a buyer and without payment.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createAdminCampaign(array $data): array
    {
        $placementId = (int) ($data['placement_id'] ?? 0);
        if (self::placement($placementId) === null) {
            throw HttpException::notFound('That placement does not exist.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Write the title of the ad.');
        }

        $id = Db::insert('ad_campaigns', [
            'placement_id' => $placementId,
            'advertiser_user_id' => null,
            'source' => 'admin',
            'title' => $title,
            'body' => self::text($data['body'] ?? null, 500),
            'image_media_id' => isset($data['image_media_id']) && $data['image_media_id'] !== ''
                ? (int) $data['image_media_id']
                : null,
            'target_url' => self::text($data['target_url'] ?? null, 500),
            'pricing_model' => self::MODEL_FLAT,
            'rate_units' => 0,
            'budget_units' => 0,
            'status' => 'live',
            'starts_at' => self::text($data['starts_at'] ?? null, 19),
            'ends_at' => self::text($data['ends_at'] ?? null, 19),
            'reviewed_by' => null,
            'reviewed_at' => Db::now(),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return self::campaign($id) ?? [];
    }

    /**
     * Approve, reject, pause, resume or end a campaign.
     *
     * @return array<string,mixed>
     */
    public static function reviewCampaign(int $id, string $action, ?string $note, int $actorId): array
    {
        $campaign = self::campaign($id);
        if ($campaign === null) {
            throw HttpException::notFound('That campaign does not exist.');
        }

        switch ($action) {
            case 'approve':
                if ((string) $campaign['status'] !== 'pending_review') {
                    throw HttpException::badRequest('Only a campaign that is waiting for review can be approved.');
                }
                self::takeEscrow($campaign, $actorId);
                break;

            case 'reject':
                if ((string) $campaign['status'] !== 'pending_review') {
                    throw HttpException::badRequest('Only a campaign that is waiting for review can be rejected.');
                }
                Db::update('ad_campaigns', [
                    'status' => 'rejected',
                    'review_note' => $note,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => Db::now(),
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$id]);
                break;

            case 'pause':
                Db::update('ad_campaigns', [
                    'status' => 'paused',
                    'review_note' => $note,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => Db::now(),
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$id]);
                break;

            case 'resume':
                Db::update('ad_campaigns', [
                    'status' => 'live',
                    'review_note' => $note,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => Db::now(),
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$id]);
                break;

            case 'end':
                self::endCampaign($id);
                break;

            default:
                throw HttpException::badRequest('Unknown review action.');
        }

        return self::campaign($id) ?? [];
    }

    /**
     * Move the budget of a campaign out of the buyer's wallet into escrow.
     *
     * @param array<string,mixed> $campaign
     */
    private static function takeEscrow(array $campaign, int $actorId): void
    {
        $advertiserId = (int) ($campaign['advertiser_user_id'] ?? 0);
        $budget = (int) $campaign['budget_units'];

        if ($advertiserId > 0 && $budget > 0) {
            $txnId = Ledger::debit(
                $advertiserId,
                $budget,
                self::REFERENCE_ESCROW,
                (int) $campaign['id'],
                'Budget held in escrow for the ad campaign.',
                ['counterparty_account' => self::ACCOUNT_ESCROW]
            );

            Db::update('ad_campaigns', [
                'escrow_txn_id' => $txnId,
                'reviewed_by' => $actorId,
                'reviewed_at' => Db::now(),
                'updated_at' => Db::now(),
            ], '`id` = ?', [(int) $campaign['id']]);
        }

        Db::update('ad_campaigns', [
            'status' => 'live',
            'reviewed_by' => $actorId,
            'reviewed_at' => Db::now(),
            'updated_at' => Db::now(),
        ], '`id` = ?', [(int) $campaign['id']]);
    }

    /**
     * End a campaign and hand the unused budget back to the buyer.
     */
    public static function endCampaign(int $id): array
    {
        $campaign = self::campaign($id);
        if ($campaign === null) {
            throw HttpException::notFound('That campaign does not exist.');
        }
        if ((string) $campaign['status'] === 'ended') {
            return $campaign;
        }

        $advertiserId = (int) ($campaign['advertiser_user_id'] ?? 0);
        $budget = (int) $campaign['budget_units'];
        $served = (int) $campaign['spent_units'];
        $refund = max(0, $budget - $served);

        // Anything that has not been settled yet leaves the escrow with the
        // campaign, so the refund is the budget less what was served.
        self::settleCampaign($campaign);

        if ($advertiserId > 0 && $refund > 0) {
            Ledger::credit(
                $advertiserId,
                $refund,
                self::REFERENCE_REFUND,
                $id,
                'Unused budget returned when the campaign ended.',
                ['counterparty_account' => self::ACCOUNT_ESCROW]
            );
        }

        Db::update('ad_campaigns', [
            'status' => 'ended',
            'reserved_units' => 0,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$id]);

        return self::campaign($id) ?? [];
    }

    /* ------------------------------------------------------------------ */
    /* Delivery                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * The ad that should be shown in a placement right now.
     *
     * The impression is recorded here, because the server is the only place
     * that can be trusted to count.
     *
     * @return array<string,mixed>
     */
    public static function serve(string $placementKey, ?int $viewerId): array
    {
        $placement = self::placementByKey($placementKey);
        if ($placement === null || !$placement['is_active']) {
            return ['ad' => null];
        }
        if (!Settings::settingBool('ads.enabled', $viewerId, false)) {
            return ['ad' => null];
        }

        $now = Db::now();

        $dailyCap = Settings::settingInt(self::SETTING_DAILY_CAP, null, 0);
        if ($dailyCap > 0) {
            $servedToday = (int) Db::val(
                'SELECT COUNT(*) FROM `ad_impressions` WHERE `created_at` >= ?',
                [gmdate('Y-m-d 00:00:00')],
                0
            );
            if ($servedToday >= $dailyCap) {
                return ['ad' => null];
            }
        }

        $candidates = Db::all(
            'SELECT * FROM `ad_campaigns`
              WHERE `placement_id` = ? AND `status` IN (?, ?)
                AND (`starts_at` IS NULL OR `starts_at` <= ?)
                AND (`ends_at` IS NULL OR `ends_at` >= ?)
              ORDER BY `id` ASC',
            [$placement['id'], 'live', 'approved', $now, $now]
        );

        $maxActive = max(1, $placement['max_active_campaigns']);
        $eligible = array_slice($candidates, 0, $maxActive);

        $frequencyCap = max(1, Settings::settingInt(self::SETTING_FREQUENCY_CAP, $viewerId, 3));
        $since = gmdate('Y-m-d 00:00:00');

        foreach ($eligible as $candidate) {
            $campaign = self::shapeCampaign($candidate);

            // A campaign that has spent its budget is over.
            if ($campaign['spent_units'] >= $campaign['budget_units'] && $campaign['budget_units'] > 0) {
                continue;
            }
            if ($viewerId !== null && $viewerId > 0) {
                $seenToday = (int) Db::val(
                    'SELECT COUNT(*) FROM `ad_impressions` WHERE `campaign_id` = ? AND `user_id` = ? AND `created_at` >= ?',
                    [$campaign['id'], $viewerId, $since],
                    0
                );
                if ($seenToday >= $frequencyCap) {
                    continue;
                }
            }

            return self::recordImpression($campaign, $placement, $viewerId);
        }

        return ['ad' => null];
    }

    /**
     * Record one impression and return the creative.
     *
     * @param array<string,mixed> $campaign
     * @param array<string,mixed> $placement
     * @return array<string,mixed>
     */
    private static function recordImpression(array $campaign, array $placement, ?int $viewerId): array
    {
        $campaignId = (int) $campaign['id'];
        $cost = 0;
        $isNewReach = false;

        if ((string) $campaign['source'] !== 'admin') {
            $model = (string) $campaign['pricing_model'];

            if ($model === self::MODEL_CPP) {
                // Reach pricing is charged once for every distinct person.
                $isNewReach = !Db::exists('ad_reach', '`campaign_id` = ? AND `user_id` = ?', [$campaignId, $viewerId ?? 0]);
                $cost = $isNewReach ? (int) $campaign['rate_units'] : 0;
            } elseif ($model === self::MODEL_CPM) {
                // The cost of the n-th impression is the difference between
                // the price of n and the price of n-1 impressions, so no
                // fraction is ever lost.
                $n = (int) $campaign['impressions'];
                $rate = (int) $campaign['rate_units'];
                $cost = (int) floor(($rate * ($n + 1)) / 1000) - (int) floor(($rate * $n) / 1000);
            }
            // A flat campaign is charged once, when it is approved.
        }

        Db::insert('ad_impressions', [
            'campaign_id' => $campaignId,
            'placement_id' => (int) $placement['id'],
            'user_id' => $viewerId,
            'cost_units' => $cost,
            'is_viewable' => 0,
            'created_at' => Db::now(),
        ]);

        $impressions = (int) $campaign['impressions'] + 1;
        $reach = (int) $campaign['reach'];
        $spent = (int) $campaign['spent_units'] + $cost;

        if ($isNewReach && $viewerId !== null && $viewerId > 0) {
            Db::insert('ad_reach', [
                'campaign_id' => $campaignId,
                'placement_id' => (int) $placement['id'],
                'user_id' => $viewerId,
                'cost_units' => $cost,
                'created_at' => Db::now(),
            ]);
            $reach++;
        }

        Db::update('ad_campaigns', [
            'impressions' => $impressions,
            'reach' => $reach,
            'spent_units' => $spent,
            'reserved_units' => (int) $campaign['reserved_units'] + $cost,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$campaignId]);

        return [
            'ad' => [
                'campaign_id' => $campaignId,
                'placement_key' => (string) $placement['key'],
                'title' => (string) $campaign['title'],
                'body' => $campaign['body'],
                'image_media_id' => $campaign['image_media_id'],
                'target_url' => $campaign['target_url'],
            ],
        ];
    }

    /**
     * Record a click on an ad.
     *
     * @return array<string,mixed>
     */
    public static function recordClick(string $placementKey, ?int $campaignId, ?int $viewerId): array
    {
        if (!Settings::settingBool('ads.clicks', $viewerId, true)) {
            return ['recorded' => false];
        }
        $placement = self::placementByKey($placementKey);
        if ($placement === null) {
            throw HttpException::notFound('That placement does not exist.');
        }

        $campaign = null;
        if ($campaignId !== null && $campaignId > 0) {
            $campaign = self::campaign($campaignId);
            if ($campaign === null || (int) $campaign['placement_id'] !== (int) $placement['id']) {
                $campaign = null;
            }
        }
        if ($campaign === null) {
            $served = self::serve($placementKey, $viewerId);
            $campaignId = (int) ($served['ad']['campaign_id'] ?? 0);
            if ($campaignId === 0) {
                return ['recorded' => false];
            }
        }

        Db::insert('ad_clicks', [
            'campaign_id' => $campaignId,
            'placement_id' => (int) $placement['id'],
            'user_id' => $viewerId,
            'created_at' => Db::now(),
        ]);

        $clicks = (int) Db::val('SELECT `clicks` FROM `ad_campaigns` WHERE `id` = ?', [$campaignId], 0);
        Db::update('ad_campaigns', [
            'clicks' => $clicks + 1,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$campaignId]);

        return ['recorded' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Settlement                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Move what the impressions consumed from escrow into platform revenue.
     *
     * The movement is done in one transaction per campaign, not one per
     * impression, so a busy feed does not flood the ledger.
     *
     * @return array<string,mixed>
     */
    public static function settle(): array
    {
        $campaigns = Db::all(
            'SELECT * FROM `ad_campaigns` WHERE `reserved_units` > 0 AND `status` IN (?, ?, ?)',
            ['live', 'approved', 'paused']
        );

        $moved = 0;
        $settled = 0;
        foreach ($campaigns as $row) {
            $campaign = self::shapeCampaign($row);
            $txnId = self::settleCampaign($campaign);
            if ($txnId !== null) {
                $settled++;
                $moved += (int) $campaign['reserved_units'];
            }
        }

        return ['campaigns' => $settled, 'units_moved' => $moved];
    }

    /**
     * Settle one campaign.
     *
     * @param array<string,mixed> $campaign
     * @return string|null the transaction id
     */
    private static function settleCampaign(array $campaign): ?string
    {
        $amount = (int) $campaign['reserved_units'];
        if ($amount <= 0) {
            return null;
        }

        $txnId = Ledger::moveBetweenAccounts(
            self::ACCOUNT_ESCROW,
            self::ACCOUNT_REVENUE,
            $amount,
            self::REFERENCE_REVENUE,
            (int) $campaign['id'],
            'Advertising revenue from the impressions that were served.'
        );

        Db::update('ad_campaigns', [
            'reserved_units' => 0,
            'settlement_txn_id' => $txnId,
            'updated_at' => Db::now(),
        ], '`id` = ?', [(int) $campaign['id']]);

        return $txnId;
    }

    /**
     * End the campaigns whose window has passed and refund the rest.
     *
     * @return array<string,mixed>
     */
    public static function endExpiredCampaigns(): array
    {
        $now = Db::now();
        $rows = Db::all(
            'SELECT `id` FROM `ad_campaigns`
              WHERE `status` IN (?, ?) AND `ends_at` IS NOT NULL AND `ends_at` < ?',
            ['live', 'approved', $now]
        );

        $ended = 0;
        foreach ($rows as $row) {
            self::endCampaign((int) $row['id']);
            $ended++;
        }

        return ['ended' => $ended];
    }

    /**
     * What the advertising has produced.
     *
     * @return array<string,mixed>
     */
    public static function revenueReport(): array
    {
        $paid = (int) Db::val(
            'SELECT COALESCE(SUM(`spent_units`), 0) FROM `ad_campaigns` WHERE `source` = ?',
            ['user'],
            0
        );
        $admin = (int) Db::val(
            'SELECT COALESCE(SUM(`spent_units`), 0) FROM `ad_campaigns` WHERE `source` = ?',
            ['admin'],
            0
        );

        return [
            'recognised_units' => Ledger::accountBalance(self::ACCOUNT_REVENUE),
            'escrow_units' => Ledger::accountBalance(self::ACCOUNT_ESCROW),
            'paid_campaign_units' => $paid,
            'admin_campaign_units' => $admin,
            'impressions' => (int) Db::val('SELECT COUNT(*) FROM `ad_impressions`', [], 0),
            'viewable_impressions' => (int) Db::val('SELECT COUNT(*) FROM `ad_impressions` WHERE `is_viewable` = 1', [], 0),
            'reach' => (int) Db::val('SELECT COUNT(*) FROM `ad_reach`', [], 0),
            'clicks' => (int) Db::val('SELECT COUNT(*) FROM `ad_clicks`', [], 0),
            'campaigns' => (int) Db::val('SELECT COUNT(*) FROM `ad_campaigns`', [], 0),
            'live_campaigns' => (int) Db::val('SELECT COUNT(*) FROM `ad_campaigns` WHERE `status` = ?', ['live'], 0),
            'note' => 'The viewable impressions are an approximation: the ad must have been at least half in view for the configured number of seconds.',
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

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
}
