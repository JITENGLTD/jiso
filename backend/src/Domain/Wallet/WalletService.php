<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Wallet read model + the guard rails that surround spending coins.
 *
 * The double-entry ledger (App\Domain\Wallet\Ledger) is the source of truth.
 * Every balance in this class is derived from `ledger_entries`; the `wallets`
 * table is only a cache (the cached balance, the lifetime counters and the
 * freeze flag) and is never used to decide whether somebody may spend.
 *
 * All amounts crossing the API are expressed in UNITS. One coin is
 * `wallet.coin_subunits` units (100 by default); `format()` renders both.
 */
final class WalletService
{
    /** The only currency the platform issues. */
    public const CURRENCY = Ledger::CURRENCY;

    /* -- Setting keys (never inline a literal) ---------------------------- */
    public const SETTING_SUBUNITS = 'wallet.coin_subunits';
    public const SETTING_COIN_NAME = 'wallet.coin_name';
    public const SETTING_FREEZE_THRESHOLD = 'wallet.freeze_threshold';
    public const SETTING_FREEZE_WINDOW = 'wallet.freeze_window_minutes';
    public const SETTING_TRANSFER_FEE = 'wallet.transfer_fee_percent';
    public const SETTING_WITHDRAWAL_FEE = 'wallet.withdrawal_fee_percent';
    public const SETTING_MIN_TRANSFER = 'wallet.min_transfer_units';
    public const SETTING_MAX_TRANSFER_DAILY = 'wallet.max_transfer_daily_units';
    public const SETTING_MIN_WITHDRAWAL = 'wallet.min_withdrawal_units';
    public const SETTING_TRADE_MIN_AGE = 'wallet.trade_min_account_age_days';

    /* -- Ledger reference types (stable strings, never magic values) ----- */
    public const REFERENCE_PAYMENT = 'payment.credit';
    public const REFERENCE_TRANSFER = 'transfer.peer';
    public const REFERENCE_WITHDRAWAL_HOLD = 'withdrawal.hold';
    public const REFERENCE_WITHDRAWAL_REFUND = 'withdrawal.refund';

    /* -- Audit actions ---------------------------------------------------- */
    public const AUDIT_FLAG = 'wallet.flag';
    public const AUDIT_FROZEN = 'wallet.frozen';
    public const AUDIT_UNFROZEN = 'wallet.unfrozen';

    /* ------------------------------------------------------------------ */
    /* Units <-> coins                                                     */
    /* ------------------------------------------------------------------ */

    /** How many internal units make one coin. */
    public static function subunits(?int $userId = null): int
    {
        $value = Settings::settingInt(self::SETTING_SUBUNITS, $userId, 100);
        return $value > 0 ? $value : 100;
    }

    /** The display name of the coin ("Coin"). */
    public static function coinName(?int $userId = null): string
    {
        $name = Settings::settingString(self::SETTING_COIN_NAME, $userId, 'Coin');
        return $name !== '' ? $name : 'Coin';
    }

    /**
     * Render an amount in both units and coins.
     *
     * The API always speaks units; `coins` is the convenience value the client
     * shows, and `coins_text` is only produced when the amount divides evenly
     * into whole coins (a partially paid coin is shown in units instead).
     *
     * @return array{units:int,coins:int|float,coins_text:string,is_whole_coin:bool}
     */
    public static function format(int $units, ?int $userId = null): array
    {
        $subunits = self::subunits($userId);
        $whole = $units % $subunits === 0;
        $coins = $whole ? intdiv($units, $subunits) : round($units / $subunits, 4);

        return [
            'units' => $units,
            'coins' => $coins,
            'coins_text' => $whole
                ? number_format((float) intdiv($units, $subunits), 0, '.', ',')
                : number_format($units / $subunits, 2, '.', ','),
            'is_whole_coin' => $whole,
        ];
    }

    /** Convert a coin amount coming from the client into units. */
    public static function coinsToUnits(float $coins, ?int $userId = null): int
    {
        return (int) round($coins * self::subunits($userId));
    }

    /* ------------------------------------------------------------------ */
    /* The wallet row                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * The cached wallet row. Created on demand so a user that predates the
     * wallet feature still has one.
     *
     * @return array<string,mixed>
     */
    public static function walletRow(int $userId): array
    {
        $row = Db::one(
            'SELECT * FROM `wallets` WHERE `user_id` = ? AND `currency` = ? LIMIT 1',
            [$userId, self::CURRENCY]
        );
        if ($row !== null) {
            return $row;
        }

        $now = Db::now();
        Db::insert('wallets', [
            'user_id'    => $userId,
            'currency'   => self::CURRENCY,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return Db::one(
            'SELECT * FROM `wallets` WHERE `user_id` = ? AND `currency` = ? LIMIT 1',
            [$userId, self::CURRENCY]
        ) ?? [];
    }

    /** True when the wallet is frozen (a frozen wallet may not spend). */
    public static function isFrozen(int $userId): bool
    {
        $row = Db::one(
            'SELECT `is_frozen` FROM `wallets` WHERE `user_id` = ? AND `currency` = ? LIMIT 1',
            [$userId, self::CURRENCY]
        );
        return (int) ($row['is_frozen'] ?? 0) === 1;
    }

    /**
     * Refuse every operation that moves coins out of a wallet.
     *
     * @throws HttpException 403 when the wallet is frozen
     */
    public static function assertSpendable(int $userId): void
    {
        $wallet = self::walletRow($userId);
        if ((int) ($wallet['is_frozen'] ?? 0) !== 1) {
            return;
        }
        throw HttpException::forbidden(
            'Your wallet is frozen. Our team is reviewing your account and you cannot spend coins right now.',
            ['frozen' => true, 'reason' => $wallet['frozen_reason'] ?? null]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Reads                                                                */
    /* ------------------------------------------------------------------ */

    /** The authoritative balance, in units. */
    public static function balance(int $userId): int
    {
        return Ledger::balance($userId);
    }

    /**
     * Lifetime earned / spent, derived from the ledger (not from the cache).
     *
     * @return array{earned_units:int,spent_units:int}
     */
    public static function lifetime(int $userId): array
    {
        $row = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE 0 END), 0) AS `earned`,
                    COALESCE(SUM(CASE WHEN `direction` = \'debit\'  THEN `amount_units` ELSE 0 END), 0) AS `spent`
             FROM `ledger_entries` WHERE `user_id` = ? AND `currency` = ?',
            [$userId, self::CURRENCY]
        );
        return [
            'earned_units' => (int) ($row['earned'] ?? 0),
            'spent_units'  => (int) ($row['spent'] ?? 0),
        ];
    }

    /**
     * The pending withdrawals of a user (they are already reserved in the
     * ledger, the administrator still has to release them).
     *
     * @return array{count:int,amount_units:int,amount:array<string,mixed>}
     */
    public static function pendingWithdrawals(int $userId): array
    {
        $row = Db::one(
            'SELECT COUNT(*) AS `c`, COALESCE(SUM(`amount_units`), 0) AS `total`
             FROM `withdrawals` WHERE `user_id` = ? AND `status` = ?',
            [$userId, WithdrawalService::STATUS_PENDING]
        );
        $total = (int) ($row['total'] ?? 0);
        return [
            'count' => (int) ($row['c'] ?? 0),
            'amount_units' => $total,
            'amount' => self::format($total, $userId),
        ];
    }

    /**
     * The wallet summary shown on the wallet screen.
     *
     * @return array<string,mixed>
     */
    public static function summary(int $userId): array
    {
        $balance = Ledger::balance($userId);
        $lifetime = self::lifetime($userId);
        $wallet = self::walletRow($userId);

        return [
            'currency' => self::CURRENCY,
            'coin_name' => self::coinName($userId),
            'subunits' => self::subunits($userId),
            'balance' => self::format($balance, $userId),
            'balance_units' => $balance,
            'lifetime_earned' => self::format($lifetime['earned_units'], $userId),
            'lifetime_spent' => self::format($lifetime['spent_units'], $userId),
            'frozen' => (int) ($wallet['is_frozen'] ?? 0) === 1,
            'frozen_reason' => $wallet['frozen_reason'] ?? null,
            'pending_withdrawals' => self::pendingWithdrawals($userId),
        ];
    }

    /**
     * Paginated ledger history for one user.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function transactions(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `ledger_entries` WHERE `user_id` = ? AND `currency` = ?',
            [$userId, self::CURRENCY],
            0
        );

        $rows = Db::all(
            'SELECT `id`, `txn_id`, `direction`, `amount_units`, `balance_after_units`, `currency`,
                    `reference_type`, `reference_id`, `note`, `created_at`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ?
             ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$userId, self::CURRENCY, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $units = (int) $row['amount_units'];
            $items[] = [
                'id' => (int) $row['id'],
                'txn_id' => (string) $row['txn_id'],
                'direction' => (string) $row['direction'],
                'amount_units' => $units,
                'amount' => self::format($units, $userId),
                'balance_after_units' => (int) $row['balance_after_units'],
                'currency' => (string) $row['currency'],
                'reference_type' => $row['reference_type'] === null ? null : (string) $row['reference_type'],
                'reference_id' => $row['reference_id'] === null ? null : (int) $row['reference_id'],
                'note' => $row['note'] === null ? null : (string) $row['note'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Spending / earning summary for the last N days.
     *
     * @return array<string,mixed>
     */
    public static function dashboard(int $userId, int $days = 30): array
    {
        $days = max(1, min($days, 365));
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);

        $totals = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE 0 END), 0) AS `earned`,
                    COALESCE(SUM(CASE WHEN `direction` = \'debit\'  THEN `amount_units` ELSE 0 END), 0) AS `spent`,
                    COUNT(*) AS `entries`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `created_at` >= ?',
            [$userId, self::CURRENCY, $since]
        );

        $bySource = Db::all(
            'SELECT `reference_type`, `direction`, COALESCE(SUM(`amount_units`), 0) AS `units`, COUNT(*) AS `entries`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `created_at` >= ?
             GROUP BY `reference_type`, `direction`
             ORDER BY `units` DESC LIMIT 25',
            [$userId, self::CURRENCY, $since]
        );

        $daily = Db::all(
            'SELECT DATE(`created_at`) AS `day`,
                    COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE 0 END), 0) AS `earned`,
                    COALESCE(SUM(CASE WHEN `direction` = \'debit\'  THEN `amount_units` ELSE 0 END), 0) AS `spent`
             FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `created_at` >= ?
             GROUP BY DATE(`created_at`)
             ORDER BY `day` ASC LIMIT 400',
            [$userId, self::CURRENCY, $since]
        );

        $earned = (int) ($totals['earned'] ?? 0);
        $spent = (int) ($totals['spent'] ?? 0);

        $sources = [];
        foreach ($bySource as $row) {
            $units = (int) $row['units'];
            $sources[] = [
                'reference_type' => $row['reference_type'] === null ? null : (string) $row['reference_type'],
                'direction' => (string) $row['direction'],
                'units' => $units,
                'amount' => self::format($units, $userId),
                'entries' => (int) $row['entries'],
            ];
        }

        $series = [];
        foreach ($daily as $row) {
            $series[] = [
                'date' => (string) $row['day'],
                'earned_units' => (int) $row['earned'],
                'spent_units' => (int) $row['spent'],
                'earned' => self::format((int) $row['earned'], $userId),
                'spent' => self::format((int) $row['spent'], $userId),
            ];
        }

        return [
            'period_days' => $days,
            'since' => $since,
            'earned_units' => $earned,
            'spent_units' => $spent,
            'net_units' => $earned - $spent,
            'earned' => self::format($earned, $userId),
            'spent' => self::format($spent, $userId),
            'net' => self::format($earned - $spent, $userId),
            'entries' => (int) ($totals['entries'] ?? 0),
            'by_source' => $sources,
            'daily' => $series,
            'balance' => self::format(Ledger::balance($userId), $userId),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Risk controls                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Record a suspicious event and freeze the wallet when too many of them
     * pile up inside the configured window.
     *
     * @param array<string,mixed> $meta
     * @return array{frozen:bool,flags:int,threshold:int}
     */
    public static function flagSuspicious(int $userId, string $reason, array $meta = []): array
    {
        Audit::log(self::AUDIT_FLAG, $userId, 'user', $userId, ['reason' => $reason] + $meta);

        $threshold = Settings::settingInt(self::SETTING_FREEZE_THRESHOLD, $userId, 3);
        $threshold = max(1, $threshold);
        $window = max(1, Settings::settingInt(self::SETTING_FREEZE_WINDOW, $userId, 60));
        $since = gmdate('Y-m-d H:i:s', time() - $window * 60);

        $flags = (int) Db::val(
            'SELECT COUNT(*) FROM `audit_log` WHERE `actor_id` = ? AND `action` = ? AND `created_at` >= ?',
            [$userId, self::AUDIT_FLAG, $since],
            0
        );

        $frozen = false;
        if ($flags >= $threshold && !self::isFrozen($userId)) {
            self::freeze($userId, 'Too many suspicious wallet events');
            $frozen = true;
        }

        return ['frozen' => $frozen, 'flags' => $flags, 'threshold' => $threshold];
    }

    /** Freeze a wallet: the balance stays, but nothing may be spent. */
    public static function freeze(int $userId, string $reason): void
    {
        Db::update('wallets', [
            'is_frozen'    => 1,
            'frozen_reason' => mb_substr($reason, 0, 255),
            'updated_at'   => Db::now(),
        ], '`user_id` = ? AND `currency` = ?', [$userId, self::CURRENCY]);

        Audit::log(self::AUDIT_FROZEN, $userId, 'user', $userId, ['reason' => $reason]);
    }

    /** Release a frozen wallet. */
    public static function unfreeze(int $userId, string $reason = 'unfrozen by an administrator'): void
    {
        Db::update('wallets', [
            'is_frozen'     => 0,
            'frozen_reason' => null,
            'updated_at'    => Db::now(),
        ], '`user_id` = ? AND `currency` = ?', [$userId, self::CURRENCY]);

        Audit::log(self::AUDIT_UNFROZEN, $userId, 'user', $userId, ['reason' => $reason]);
    }

    /* ------------------------------------------------------------------ */
    /* Trading limits                                                       */
    /* ------------------------------------------------------------------ */

    /** How old the account is, in whole days. */
    public static function accountAgeDays(int $userId): int
    {
        $created = Db::val('SELECT `created_at` FROM `users` WHERE `id` = ? LIMIT 1', [$userId]);
        if ($created === null) {
            return 0;
        }
        $timestamp = strtotime((string) $created);
        return $timestamp === false ? 0 : (int) floor((time() - $timestamp) / 86400);
    }

    /**
     * The oldest allowed account age for trading.
     *
     * @throws HttpException 403 when the account is too young
     */
    public static function assertTradeAllowed(int $userId): void
    {
        $minAge = Settings::settingInt(self::SETTING_TRADE_MIN_AGE, $userId, 7);
        if ($minAge <= 0) {
            return;
        }
        $age = self::accountAgeDays($userId);
        if ($age < $minAge) {
            throw HttpException::forbidden(
                'Your account must be at least ' . $minAge . ' days old before you can trade coins.',
                ['min_account_age_days' => $minAge, 'account_age_days' => $age]
            );
        }
    }

    /**
     * How many units the user has committed to other users in the last 24h.
     *
     * The transfers that already happened and the requests that are still
     * waiting for an answer both count, otherwise a user could ask for a
     * hundred trades and have them confirmed one after the other.
     *
     * @param int $excludeTradeId the request that is being answered right now
     */
    public static function transferredLastDay(int $userId, int $excludeTradeId = 0): int
    {
        $since = gmdate('Y-m-d H:i:s', time() - 86400);

        $completed = (int) Db::val(
            'SELECT COALESCE(SUM(`amount_units`), 0) FROM `ledger_entries`
             WHERE `user_id` = ? AND `currency` = ? AND `direction` = \'debit\'
               AND `reference_type` = ? AND `created_at` >= ?',
            [
                $userId,
                self::CURRENCY,
                self::REFERENCE_TRANSFER,
                $since,
            ],
            0
        );

        $sql = 'SELECT COALESCE(SUM(`amount_units` + `fee_units`), 0) FROM `trade_requests`
                WHERE `sender_id` = ? AND `status` = ? AND `created_at` >= ?';
        $params = [$userId, TransferService::STATUS_PENDING, $since];
        if ($excludeTradeId > 0) {
            $sql .= ' AND `id` <> ?';
            $params[] = $excludeTradeId;
        }
        $reserved = (int) Db::val($sql, $params, 0);

        return $completed + $reserved;
    }

    /**
     * The smallest transfer allowed.
     *
     * @throws HttpException 422 when the amount is below the minimum
     */
    public static function assertMinTransfer(int $userId, int $amountUnits): void
    {
        $min = Settings::settingInt(self::SETTING_MIN_TRANSFER, $userId, 100);
        if ($min <= 0 || $amountUnits >= $min) {
            return;
        }
        throw HttpException::validation(
            ['amount_units' => 'The smallest transfer is ' . $min . ' units.'],
            'That amount is below the minimum transfer.'
        );
    }

    /**
     * The daily transfer cap.
     *
     * @param int $excludeTradeId the request that is being answered right now
     * @throws HttpException 422 when the cap would be exceeded
     */
    public static function assertDailyTransferCap(int $userId, int $amountUnits, int $excludeTradeId = 0): void
    {
        $cap = Settings::settingInt(self::SETTING_MAX_TRANSFER_DAILY, $userId, 1000000);
        if ($cap <= 0) {
            return;
        }
        $used = self::transferredLastDay($userId, $excludeTradeId);
        if ($used + $amountUnits > $cap) {
            throw HttpException::validation(
                ['amount_units' => 'You may transfer at most ' . $cap . ' units per day.'],
                'You reached the daily transfer limit.'
            );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Referral bookkeeping                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Store the referral share of a sale so the referrer can be paid out
     * later. The coins themselves are already credited by the ledger.
     */
    public static function recordReferralEarning(string $txnId, int $buyerId, int $referrerUnits): void
    {
        if ($referrerUnits <= 0) {
            return;
        }
        $referral = Db::one('SELECT `id` FROM `referrals` WHERE `referee_id` = ? LIMIT 1', [$buyerId]);
        if ($referral === null) {
            return;
        }
        Db::insert('referral_earnings', [
            'referral_id'   => (int) $referral['id'],
            'transaction_id' => $txnId,
            'units'         => $referrerUnits,
            'status'        => 'pending',
            'created_at'    => Db::now(),
        ]);
    }
}
