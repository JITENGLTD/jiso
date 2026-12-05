<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Db;
use App\Core\Settings;

/**
 * Commission rules.
 *
 * Rules live in the `commission_rules` table and are never hard-coded:
 *
 *   scope = 'global'  - the default for every sale
 *   scope = 'type'    - a specific sale type (premium_post, tip, …)
 *   scope = 'creator' - a specific creator
 *
 * Precedence is creator > type > global. A rule may define a percentage, a
 * fixed amount, and a minimum amount that may be charged.
 *
 * Rounding rule (documented once, applied everywhere):
 *   a percentage share is rounded HALF UP to the nearest whole unit.
 */
final class Commissions
{
    /** Basis points per percent, used for exact integer arithmetic. */
    private const BPS = 100;

    /**
     * Resolve the split for one sale.
     *
     * @return array{
     *   platform_units:int, platform_percent:float, platform_min_units:int,
     *   referrer_units:int, referrer_percent:float, referrer_min_units:int,
     *   referrer_id:?int, creator_percent:float, applied:array
     * }
     */
    public static function resolve(string $saleType, ?int $creatorId = null, ?int $buyerId = null): array
    {
        $platformRule = self::pickRule($saleType, 'creator', $creatorId)
            ?? self::pickRule($saleType, 'type')
            ?? self::pickRule($saleType, 'global');

        $defaultPercent = (float) Settings::setting('wallet.platform_commission_percent', null, 20);
        $defaultMin = Settings::settingInt('wallet.commission_min_units', null, 0);

        $percent = $platformRule !== null ? (float) $platformRule['percent'] : $defaultPercent;
        $fixed = $platformRule !== null ? (int) $platformRule['fixed_units'] : 0;
        $min = $platformRule !== null ? (int) $platformRule['min_units'] : $defaultMin;

        // The referral share is configured separately and applies to the part
        // of the sale that is left after the platform commission.
        $referralPercent = (float) Settings::setting('wallet.referral_percent', null, 5);
        $referralMin = 0;
        $referrerId = self::activeReferrer($buyerId);

        $applied = [
            'platform_rule' => $platformRule === null ? 'settings_default' : 'rule#' . $platformRule['id'],
            'platform_percent' => $percent,
            'platform_fixed_units' => $fixed,
            'platform_min_units' => $min,
            'referral_percent' => $referralPercent,
        ];

        return [
            'platform_units'      => $fixed,   // filled in by applyPercent when the gross amount is known
            'platform_percent'    => $percent,
            'platform_min_units'  => $min,
            'referrer_units'      => 0,
            'referrer_percent'    => $referralPercent,
            'referrer_min_units'  => $referralMin,
            'referrer_id'         => $referrerId,
            'creator_percent'     => max(0, 100 - $percent),
            'applied'             => $applied,
        ];
    }

    /**
     * Compute the platform commission for a gross amount.
     */
    public static function platformUnits(int $grossUnits, array $rules): int
    {
        $units = self::percentOf($grossUnits, (float) $rules['platform_percent']) + (int) ($rules['applied']['platform_fixed_units'] ?? 0);
        return max(0, $units);
    }

    /**
     * Compute the referral share for a gross amount.
     */
    public static function referrerUnits(int $grossUnits, array $rules): int
    {
        if (($rules['referrer_id'] ?? null) === null) {
            return 0;
        }
        return self::percentOf($grossUnits, (float) $rules['referrer_percent']);
    }

    /**
     * Clamp a commission to the configured minimum, never above the sale.
     */
    public static function applyMinimum(int $units, int $minimum, int $grossUnits): int
    {
        if ($minimum > 0 && $units < $minimum) {
            $units = $minimum;
        }
        return max(0, min($units, $grossUnits));
    }

    /**
     * Percentage of an amount, rounded half up.
     */
    public static function percentOf(int $amount, float $percent): int
    {
        if ($amount <= 0 || $percent <= 0) {
            return 0;
        }
        $bps = (int) round($percent * self::BPS);
        return intdiv($amount * $bps + 5000, 10000);
    }

    /* ------------------------------------------------------------------ */
    /* Rule lookup                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Find the winning rule for a scope.
     *
     * @return array<string,mixed>|null
     */
    private static function pickRule(string $saleType, string $scope, ?int $creatorId = null): ?array
    {
        $sql = 'SELECT * FROM `commission_rules` WHERE `is_active` = 1 AND `scope` = ?';
        $params = [$scope];

        if ($scope === 'global') {
            $sql .= ' AND (`sale_type` = ? OR `sale_type` = \'all\')';
            $params[] = $saleType;
        } elseif ($scope === 'type') {
            $sql .= ' AND `sale_type` = ?';
            $params[] = $saleType;
        } elseif ($scope === 'creator' && $creatorId !== null) {
            $sql .= ' AND (`creator_id` = ? OR `creator_id` IS NULL)';
            $params[] = $creatorId;
        } else {
            return null;
        }

        $sql .= ' ORDER BY `priority` ASC, `id` ASC LIMIT 1';
        return Db::one($sql, $params);
    }

    /**
     * The referrer of the buyer, when the referral is still earning.
     */
    private static function activeReferrer(?int $buyerId): ?int
    {
        if ($buyerId === null) {
            return null;
        }
        $buyer = Db::one('SELECT `id`, `referrer_id`, `created_at` FROM `users` WHERE `id` = ? LIMIT 1', [$buyerId]);
        if ($buyer === null || $buyer['referrer_id'] === null) {
            return null;
        }
        $referrerId = (int) $buyer['referrer_id'];
        if ($referrerId === (int) $buyer['id']) {
            return null; // self referral
        }

        $referral = Db::one('SELECT * FROM `referrals` WHERE `referee_id` = ? LIMIT 1', [$buyerId]);
        if ($referral === null || (string) $referral['status'] !== 'active') {
            return null;
        }

        $durationDays = Settings::settingInt('wallet.referral_duration_days', $buyerId, 365);
        if ($durationDays > 0) {
            $signedUp = strtotime((string) $buyer['created_at']);
            if ($signedUp !== false && $signedUp + $durationDays * 86400 < time()) {
                return null;
            }
        }

        $maxPurchases = Settings::settingInt('wallet.referral_max_purchases', $buyerId, 0);
        if ($maxPurchases > 0) {
            $earned = (int) Db::val(
                'SELECT COUNT(*) FROM `referral_earnings` WHERE `referral_id` = ? AND `status` <> \'rejected\'',
                [(int) $referral['id']],
                0
            );
            if ($earned >= $maxPurchases) {
                return null;
            }
        }

        return $referrerId;
    }
}
