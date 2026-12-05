<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Db;

/**
 * The books of the platform, in words.
 *
 * Every movement of a coin is written in the ledger. This service reads the
 * ledger back and says what happened: what the cause was, what the fee was,
 * who the other side was and what the balance was afterwards. The same
 * question can be asked about the platform as a whole.
 */
final class AccountingService
{
    /**
     * The plain words for the cause of a movement.
     *
     * @var array<string,array{label:string,kind:string}>
     */
    private const CAUSES = [
        'payment.credit'      => ['label' => 'Coins bought', 'kind' => 'purchase'],
        'sale.premium_post'   => ['label' => 'Paid post unlocked', 'kind' => 'sale'],
        'sale.premium_status' => ['label' => 'Paid status unlocked', 'kind' => 'sale'],
        'sale.premium_media'  => ['label' => 'Paid media unlocked', 'kind' => 'sale'],
        'sale.premium_profile'=> ['label' => 'Paid profile unlocked', 'kind' => 'sale'],
        'sale.premium_group'  => ['label' => 'Paid group unlocked', 'kind' => 'sale'],
        'sale.premium_video_bundle' => ['label' => 'Paid bundle unlocked', 'kind' => 'sale'],
        'sale.tip'            => ['label' => 'Tip sent', 'kind' => 'sale'],
        'transfer.peer'       => ['label' => 'Coins transferred', 'kind' => 'transfer'],
        'withdrawal.hold'     => ['label' => 'Payout requested', 'kind' => 'withdrawal'],
        'withdrawal.refund'   => ['label' => 'Payout refused', 'kind' => 'withdrawal'],
        'withdrawal.payout'   => ['label' => 'Payout paid', 'kind' => 'withdrawal'],
        'ads.escrow'          => ['label' => 'Advertising placed', 'kind' => 'advertising'],
        'ads.refund'          => ['label' => 'Advertising refunded', 'kind' => 'advertising'],
        'ads.revenue'         => ['label' => 'Advertising revenue', 'kind' => 'advertising'],
        'business.slot'       => ['label' => 'Business slot', 'kind' => 'business'],
        'welcome_bonus'       => ['label' => 'Welcome bonus', 'kind' => 'bonus'],
        'payment.cash'        => ['label' => 'Payment received', 'kind' => 'purchase'],
        'payment.fee'         => ['label' => 'Payment fee', 'kind' => 'purchase'],
    ];

    /**
     * The movements of the wallet of one member.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function statement(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `ledger_entries` WHERE `user_id` = ? AND `currency` = ?',
            [$userId, Ledger::CURRENCY],
            0
        );

        $rows = Db::all(
            'SELECT `id`, `txn_id`, `direction`, `amount_units`, `balance_after_units`, `currency`,
                    `reference_type`, `reference_id`, `note`, `created_at`
               FROM `ledger_entries`
              WHERE `user_id` = ? AND `currency` = ?
              ORDER BY `id` DESC
              LIMIT ? OFFSET ?',
            [$userId, Ledger::CURRENCY, $limit, $offset]
        );

        $txnIds = [];
        foreach ($rows as $row) {
            $txnIds[(string) $row['txn_id']] = true;
        }
        $commissions = self::commissionsFor(array_keys($txnIds));
        $counterparties = self::counterpartiesFor(array_keys($txnIds), $userId);

        $items = [];
        foreach ($rows as $row) {
            $txnId = (string) $row['txn_id'];
            $commission = $commissions[$txnId] ?? null;
            $cause = self::CAUSES[(string) $row['reference_type']] ?? [
                'label' => ucfirst(str_replace(['.', '_'], ' ', (string) $row['reference_type'])),
                'kind'  => 'other',
            ];

            $platformUnits = $commission === null ? 0 : (int) $commission['platform_units'];
            $gross = (int) $row['amount_units'];

            $items[] = [
                'id'                 => (int) $row['id'],
                'txn_id'             => $txnId,
                'created_at'         => (string) $row['created_at'],
                'direction'          => (string) $row['direction'],
                'amount_units'       => $gross,
                'balance_after_units'=> (int) $row['balance_after_units'],
                'currency'           => (string) $row['currency'],
                'cause'              => $cause['kind'],
                'cause_label'        => $cause['label'],
                'reference_type'     => (string) $row['reference_type'],
                'reference_id'       => $row['reference_id'] === null ? null : (int) $row['reference_id'],
                'description'        => (string) ($row['note'] ?? ''),
                // The part that went to the platform and the part that went
                // to the other side.
                'fee_units'          => $platformUnits,
                'net_units'          => $commission === null ? null : max(0, (int) $commission['gross_units'] - $platformUnits),
                'commission_percent' => $commission === null ? null : (float) $commission['commission_percent'],
                'counterparty'       => $counterparties[$txnId] ?? null,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The commissions of a set of transactions.
     *
     * @param array<int,string> $txnIds
     * @return array<string,array<string,mixed>>
     */
    private static function commissionsFor(array $txnIds): array
    {
        if ($txnIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($txnIds), '?'));
        $rows = Db::all(
            'SELECT `txn_id`, `sale_type`, `gross_units`, `platform_units`, `creator_units`,
                    `referrer_units`, `commission_percent`, `currency`
               FROM `ledger_commissions` WHERE `txn_id` IN (' . $placeholders . ')',
            array_values($txnIds)
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['txn_id']] = $row;
        }
        return $out;
    }

    /**
     * The other side of a set of transactions.
     *
     * @param array<int,string> $txnIds
     * @return array<string,array<string,mixed>|null>
     */
    private static function counterpartiesFor(array $txnIds, int $viewerId): array
    {
        if ($txnIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($txnIds), '?'));
        $rows = Db::all(
            'SELECT DISTINCT `txn_id`, `user_id` FROM `ledger_entries`
              WHERE `txn_id` IN (' . $placeholders . ') AND `user_id` IS NOT NULL AND `user_id` <> ?',
            array_merge(array_values($txnIds), [$viewerId])
        );

        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['user_id']] = true;
        }
        $cards = [];
        foreach (array_keys($ids) as $id) {
            $user = Db::one('SELECT `id`, `username` FROM `users` WHERE `id` = ? LIMIT 1', [$id]);
            if ($user === null) {
                continue;
            }
            $profile = Db::one('SELECT `display_name`, `avatar_path` FROM `profiles` WHERE `user_id` = ? LIMIT 1', [$id]);
            $cards[(int) $id] = [
                'id'         => (int) $user['id'],
                'username'   => (string) $user['username'],
                'name'       => (string) ($profile['display_name'] ?? ''),
                'avatar_url' => $profile['avatar_path'] ?? null,
            ];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['txn_id']] = $cards[(int) $row['user_id']] ?? null;
        }
        return $out;
    }

    /**
     * The books of the platform.
     *
     * @return array<string,mixed>
     */
    public static function platformReport(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $since = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

        // The cash the platform holds, in naira and in coins.
        $cash = (int) Db::val(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE -`amount_units` END), 0)
               FROM `ledger_entries` WHERE `account` = ? AND `currency` = ?',
            [Ledger::ACCOUNT_CASH, 'NGN'],
            0
        );

        // The coins that were bought, and the naira they were bought for.
        $sold = Db::one(
            'SELECT COALESCE(SUM(`coins`), 0) AS `coins`, COALESCE(SUM(`amount_minor`), 0) AS `minor`
               FROM `payments` WHERE `status` = ? AND `created_at` >= ?',
            [PaymentService::STATUS_PAID, $since]
        );

        // The commission of every sale.
        $commission = Db::one(
            'SELECT COALESCE(SUM(`platform_units`), 0) AS `units`, COALESCE(SUM(`gross_units`), 0) AS `gross`
               FROM `ledger_commissions` WHERE `currency` = ? AND `created_at` >= ?',
            [Ledger::CURRENCY, $since]
        );

        // The naira the platform kept from the payments.
        $revenue = Db::one(
            'SELECT COALESCE(SUM(`platform_units`), 0) AS `minor`
               FROM `ledger_commissions` WHERE `currency` = ? AND `sale_type` = ? AND `created_at` >= ?',
            ['NGN', 'payment.purchase', $since]
        );

        // What the members did with their coins, by cause.
        $byCause = Db::all(
            'SELECT `reference_type`, `direction`, COALESCE(SUM(`amount_units`), 0) AS `units`
               FROM `ledger_entries`
              WHERE `user_id` IS NOT NULL AND `currency` = ? AND `created_at` >= ?
              GROUP BY `reference_type`, `direction`
              ORDER BY `units` DESC',
            [Ledger::CURRENCY, $since]
        );

        $causes = [];
        foreach ($byCause as $row) {
            $type = (string) $row['reference_type'];
            $cause = self::CAUSES[$type] ?? ['label' => $type, 'kind' => 'other'];
            $key = $cause['kind'];
            if (!isset($causes[$key])) {
                $causes[$key] = [
                    'cause'  => $key,
                    'label'  => $cause['label'],
                    'credit' => 0,
                    'debit'  => 0,
                ];
            }
            if ((string) $row['direction'] === 'credit') {
                $causes[$key]['credit'] += (int) $row['units'];
            } else {
                $causes[$key]['debit'] += (int) $row['units'];
            }
        }

        // The bank transfers that still wait for a decision.
        $pendingRequests = (int) Db::val(
            'SELECT COUNT(*) FROM `payment_requests` WHERE `status` = ?',
            [BankPaymentService::STATUS_PENDING],
            0
        );

        $pendingWithdrawals = (int) Db::val(
            'SELECT COUNT(*) FROM `withdrawals` WHERE `status` = ?',
            ['pending'],
            0
        );

        return [
            'days'              => $days,
            'since'             => $since,
            'cash_minor'        => $cash,
            'currency'          => 'NGN',
            'coins_sold'        => (int) ($sold['coins'] ?? 0),
            'coins_sold_units'  => (int) ($sold['coins'] ?? 0) * WalletService::subunits(),
            'sold_minor'        => (int) ($sold['minor'] ?? 0),
            'revenue_minor'     => (int) ($revenue['minor'] ?? 0),
            'commission_units'  => (int) ($commission['units'] ?? 0),
            'commission_gross'  => (int) ($commission['gross'] ?? 0),
            'coins_in_wallet'   => Ledger::circulatingSupply(),
            'by_cause'          => array_values($causes),
            'pending_payment_requests' => $pendingRequests,
            'pending_withdrawals'      => $pendingWithdrawals,
        ];
    }
}
