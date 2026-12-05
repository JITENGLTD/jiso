<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Db;

/**
 * What a creator earned.
 *
 * Every number is derived from the ledger: a sale credits the creator with
 * the creator share only, so the earnings of a creator are exactly the credits
 * of their account that belong to a sale.
 */
final class CreatorEarnings
{
    /** Ledger reference types that represent income for a creator. */
    private const SALE_PREFIXES = ['sale.premium', 'sale.tip'];

    /**
     * The earnings overview of one creator.
     *
     * @return array<string,mixed>
     */
    public static function summary(int $creatorId): array
    {
        $lifetime = WalletService::lifetime($creatorId);
        $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);

        $period = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE 0 END), 0) AS `earned`,
                    COALESCE(SUM(CASE WHEN `direction` = \'debit\'  THEN `amount_units` ELSE 0 END), 0) AS `spent`,
                    COUNT(*) AS `entries`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `created_at` >= ?',
            [$creatorId, WalletService::CURRENCY, $since]
        );

        $sales = Db::one(
            'SELECT COALESCE(SUM(`amount_units`), 0) AS `units`, COUNT(*) AS `entries`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `direction` = \'credit\'
               AND (`reference_type` LIKE \'sale.premium%\' OR `reference_type` = ?)',
            [$creatorId, WalletService::CURRENCY, 'sale.' . TipService::SALE_TYPE]
        );

        $pending = WalletService::pendingWithdrawals($creatorId);

        return [
            'creator_id' => $creatorId,
            'balance' => WalletService::format(Ledger::balance($creatorId), $creatorId),
            'balance_units' => Ledger::balance($creatorId),
            'lifetime_earned' => WalletService::format($lifetime['earned_units'], $creatorId),
            'lifetime_spent' => WalletService::format($lifetime['spent_units'], $creatorId),
            'period_days' => 30,
            'period_earned' => WalletService::format((int) ($period['earned'] ?? 0), $creatorId),
            'period_spent' => WalletService::format((int) ($period['spent'] ?? 0), $creatorId),
            'period_entries' => (int) ($period['entries'] ?? 0),
            'sales_units' => (int) ($sales['units'] ?? 0),
            'sales_count' => (int) ($sales['entries'] ?? 0),
            'pending_withdrawals' => $pending,
            'frozen' => WalletService::isFrozen($creatorId),
        ];
    }

    /**
     * Earnings per premium item.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function perItem(int $creatorId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `premium_items` WHERE `creator_id` = ?', [$creatorId], 0);

        $rows = Db::all(
            'SELECT p.`id`, p.`item_type`, p.`ref_id`, p.`title`, p.`price_units`, p.`access_mode`,
                    p.`duration_hours`, p.`is_bundle`, p.`is_active`, p.`created_at`,
                    (SELECT COUNT(*) FROM `unlocks` u WHERE u.`premium_item_id` = p.`id`) AS `unlocks`,
                    (SELECT COALESCE(SUM(u.`cost_units`), 0) FROM `unlocks` u WHERE u.`premium_item_id` = p.`id`) AS `gross_units`,
                    (SELECT COALESCE(SUM(e.`amount_units`), 0) FROM `ledger_entries` e
                      WHERE e.`user_id` = ? AND e.`direction` = \'credit\' AND e.`reference_id` = p.`id`
                        AND e.`reference_type` LIKE \'sale.premium%\') AS `earned_units`
             FROM `premium_items` p
             WHERE p.`creator_id` = ?
             ORDER BY `earned_units` DESC, p.`id` DESC
             LIMIT ? OFFSET ?',
            [$creatorId, $creatorId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $gross = (int) $row['gross_units'];
            $earned = (int) $row['earned_units'];
            $items[] = [
                'premium_item_id' => (int) $row['id'],
                'item_type' => (string) $row['item_type'],
                'ref_id' => (int) $row['ref_id'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'price_units' => (int) $row['price_units'],
                'price' => WalletService::format((int) $row['price_units'], $creatorId),
                'access_mode' => (string) $row['access_mode'],
                'duration_hours' => (int) $row['duration_hours'],
                'is_bundle' => (int) $row['is_bundle'] === 1,
                'is_active' => (int) $row['is_active'] === 1,
                'unlocks' => (int) $row['unlocks'],
                'gross_units' => $gross,
                'gross' => WalletService::format($gross, $creatorId),
                'earned_units' => $earned,
                'earned' => WalletService::format($earned, $creatorId),
                'created_at' => (string) $row['created_at'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The most recent sales of a creator.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function recentSales(int $creatorId, int $limit, int $offset): array
    {
        $rows = Db::all(
            'SELECT `id`, `txn_id`, `reference_type`, `reference_id`, `amount_units`, `note`, `created_at`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `direction` = \'credit\'
               AND (`reference_type` LIKE \'sale.premium%\' OR `reference_type` = ?)
             ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$creatorId, WalletService::CURRENCY, 'sale.' . TipService::SALE_TYPE, $limit, $offset]
        );

        $out = [];
        foreach ($rows as $row) {
            $units = (int) $row['amount_units'];
            $out[] = [
                'id' => (int) $row['id'],
                'txn_id' => (string) $row['txn_id'],
                'reference_type' => (string) $row['reference_type'],
                'reference_id' => $row['reference_id'] === null ? null : (int) $row['reference_id'],
                'amount_units' => $units,
                'amount' => WalletService::format($units, $creatorId),
                'note' => $row['note'] === null ? null : (string) $row['note'],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }
}
