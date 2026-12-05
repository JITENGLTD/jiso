<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;

/**
 * Double-entry coin ledger.
 *
 * Every movement of value is recorded as a transaction (`txn_id`) made of two
 * or more entries. The invariant that must always hold is:
 *
 *     SUM(debits) == SUM(credits)   for every transaction and currency
 *
 * Sign convention: a CREDIT increases the balance of the account it names, a
 * DEBIT decreases it. A user wallet is the account `user:{id}`, so its
 * balance is simply the sum of its credits minus its debits.
 *
 * The platform supply account `platform:coins` always carries the negative of
 * the coins in circulation, which makes "coins in circulation" directly
 * readable from the ledger and keeps the books honest.
 *
 * The `wallets.balance_units` column is only a cache of the ledger sum; the
 * ledger is the source of truth.
 */
final class Ledger
{
    public const CURRENCY = 'COIN';

    /** Account of the platform supply (negative = coins in circulation). */
    public const ACCOUNT_SUPPLY = 'platform:coins';

    /** Account holding cash received from the payment gateway. */
    public const ACCOUNT_CASH = 'platform:cash';

    /** The other side of a trade with the outside: the gateway, the bank. */
    public const ACCOUNT_EXTERNAL = 'external:gateway';

    /** Account holding the fees the platform earned. */
    public const ACCOUNT_FEES = 'platform:fees';

    /**
     * Hold coins for a payout.
     *
     * The coins leave the wallet of the member, the part that is paid out
     * leaves the circulation, and the fee stays with the platform. The
     * request can be refused, and then everything comes back.
     *
     * @return string the transaction id
     */
    public static function holdForPayout(
        int $userId,
        int $grossUnits,
        int $netUnits,
        int $feeUnits,
        string $referenceType,
        ?int $referenceId = null,
        string $note = ''
    ): string {
        $entries = [
            ['account' => self::userAccount($userId), 'user_id' => $userId, 'direction' => 'debit', 'amount_units' => $grossUnits],
            ['account' => self::ACCOUNT_SUPPLY, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $netUnits],
        ];
        if ($feeUnits > 0) {
            $entries[] = ['account' => self::ACCOUNT_FEES, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $feeUnits];
        }
        return self::post($entries, $referenceType, $referenceId, $note);
    }

    /**
     * Give the held coins back when a payout is refused.
     *
     * @return string the transaction id
     */
    public static function releasePayoutHold(
        int $userId,
        int $grossUnits,
        int $netUnits,
        int $feeUnits,
        string $referenceType,
        ?int $referenceId = null,
        string $note = ''
    ): string {
        $entries = [
            ['account' => self::userAccount($userId), 'user_id' => $userId, 'direction' => 'credit', 'amount_units' => $grossUnits],
            ['account' => self::ACCOUNT_SUPPLY, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $netUnits],
        ];
        if ($feeUnits > 0) {
            $entries[] = ['account' => self::ACCOUNT_FEES, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $feeUnits];
        }
        return self::post($entries, $referenceType, $referenceId, $note);
    }

    /**
     * Record money that left the platform: the naira that was paid out.
     *
     * @return string the transaction id
     */
    public static function cashPaid(
        int $amountMinor,
        string $currency,
        string $referenceType,
        ?int $referenceId = null,
        string $note = ''
    ): string {
        if ($amountMinor <= 0) {
            return '';
        }

        // The money leaves the platform: the cash of the platform shrinks and
        // the account of the bank or the gateway grows.
        return self::postWithCurrency([
            ['account' => self::ACCOUNT_CASH, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $amountMinor],
            ['account' => self::ACCOUNT_EXTERNAL, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $amountMinor],
        ], $referenceType, $referenceId, $note, strtoupper($currency));
    }

    /* ------------------------------------------------------------------ */
    /* Public operations                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Mint coins into a user's wallet.
     *
     * @param array{counterparty_account?:string,reference_user_id?:int} $options
     * @return string the transaction id
     */
    public static function credit(int $userId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
    {
        if ($amountUnits <= 0) {
            throw HttpException::badRequest('The amount must be greater than zero.');
        }
        $counterparty = (string) ($options['counterparty_account'] ?? self::ACCOUNT_SUPPLY);

        return self::post([
            ['account' => self::userAccount($userId), 'user_id' => $userId, 'direction' => 'credit', 'amount_units' => $amountUnits],
            ['account' => $counterparty, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $amountUnits],
        ], $referenceType, $referenceId, $note);
    }

    /**
     * Burn coins from a user's wallet.
     *
     * @param array{counterparty_account?:string} $options
     * @return string the transaction id
     */
    public static function debit(int $userId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
    {
        if ($amountUnits <= 0) {
            throw HttpException::badRequest('The amount must be greater than zero.');
        }
        $counterparty = (string) ($options['counterparty_account'] ?? self::ACCOUNT_SUPPLY);

        $balance = self::balance($userId);
        if ($balance < $amountUnits) {
            throw HttpException::badRequest('You do not have enough coins for this.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits,
            ]);
        }

        return self::post([
            ['account' => self::userAccount($userId), 'user_id' => $userId, 'direction' => 'debit', 'amount_units' => $amountUnits],
            ['account' => $counterparty, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $amountUnits],
        ], $referenceType, $referenceId, $note);
    }

    /**
     * Move coins between two user wallets.
     *
     * @param array{fee_units?:int} $options an optional fee that stays with the platform
     * @return string the transaction id
     */
    public static function transfer(int $fromUserId, int $toUserId, int $amountUnits, string $referenceType, ?int $referenceId = null, string $note = '', array $options = []): string
    {
        if ($amountUnits <= 0) {
            throw HttpException::badRequest('The amount must be greater than zero.');
        }
        if ($fromUserId === $toUserId) {
            throw HttpException::badRequest('You cannot send coins to yourself.');
        }
        $fee = max(0, (int) ($options['fee_units'] ?? 0));

        $balance = self::balance($fromUserId);
        if ($balance < $amountUnits + $fee) {
            throw HttpException::badRequest('You do not have enough coins for this transfer.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits + $fee,
            ]);
        }

        $entries = [
            ['account' => self::userAccount($fromUserId), 'user_id' => $fromUserId, 'direction' => 'debit', 'amount_units' => $amountUnits + $fee],
            ['account' => self::userAccount($toUserId), 'user_id' => $toUserId, 'direction' => 'credit', 'amount_units' => $amountUnits],
        ];
        if ($fee > 0) {
            $entries[] = ['account' => self::ACCOUNT_SUPPLY, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $fee];
        }

        return self::post($entries, $referenceType, $referenceId, $note);
    }

    /**
     * Split a sale between the creator, the platform and (optionally) the
     * referrer of the buyer.
     *
     * @param string $saleType premium_profile | premium_post | premium_video_bundle |
     *                        premium_group | tip | premium_media | premium_status
     * @return array{txn_id:string, gross_units:int, creator_units:int, platform_units:int, referrer_units:int, breakdown:array}
     */
    public static function splitSale(
        int $buyerId,
        int $creatorId,
        int $grossUnits,
        string $saleType,
        ?int $referenceId = null,
        string $note = ''
    ): array {
        if ($grossUnits <= 0) {
            throw HttpException::badRequest('The amount must be greater than zero.');
        }
        if ($buyerId === $creatorId) {
            throw HttpException::badRequest('You cannot unlock your own content.');
        }

        $rules = Commissions::resolve($saleType, $creatorId, $buyerId);
        $platformUnits = Commissions::applyMinimum(
            Commissions::platformUnits($grossUnits, $rules),
            $rules['platform_min_units'],
            $grossUnits
        );
        $referrerBase = max(0, $grossUnits - $platformUnits);
        $referrerUnits = Commissions::applyMinimum(
            Commissions::referrerUnits($referrerBase, $rules),
            $rules['referrer_min_units'],
            $referrerBase
        );

        // The creator receives whatever is left; the split always sums to gross.
        $creatorUnits = $grossUnits - $platformUnits - $referrerUnits;
        if ($creatorUnits < 0) {
            // The commission cannot exceed the sale: give the platform the
            // remainder instead of minting a negative creator share.
            $platformUnits += $creatorUnits;
            $creatorUnits = 0;
        }

        $entries = [
            ['account' => self::userAccount($buyerId), 'user_id' => $buyerId, 'direction' => 'debit', 'amount_units' => $grossUnits],
            ['account' => self::userAccount($creatorId), 'user_id' => $creatorId, 'direction' => 'credit', 'amount_units' => $creatorUnits],
        ];
        if ($platformUnits > 0) {
            $entries[] = ['account' => self::ACCOUNT_SUPPLY, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $platformUnits];
        }
        if ($referrerUnits > 0 && $rules['referrer_id'] !== null) {
            $entries[] = [
                'account' => self::userAccount((int) $rules['referrer_id']),
                'user_id' => (int) $rules['referrer_id'],
                'direction' => 'credit',
                'amount_units' => $referrerUnits,
            ];
        }

        $txnId = self::post($entries, 'sale.' . $saleType, $referenceId, $note !== '' ? $note : ('Sale: ' . $saleType));

        // The commission is kept as a row of its own, so the platform can be
        // asked what it earned without reading the ledger.
        self::recordCommission(
            $txnId,
            $saleType,
            'sale.' . $saleType,
            $referenceId,
            $grossUnits,
            $platformUnits,
            $creatorUnits,
            $referrerUnits,
            (float) $rules['platform_percent'],
            self::CURRENCY,
            $note !== '' ? $note : ('Sale: ' . $saleType)
        );

        return [
            'txn_id' => $txnId,
            'gross_units' => $grossUnits,
            'creator_units' => $creatorUnits,
            'platform_units' => $platformUnits,
            'referrer_units' => $referrerUnits,
            'breakdown' => [
                'creator' => ['units' => $creatorUnits, 'percent' => $rules['creator_percent']],
                'platform' => ['units' => $platformUnits, 'percent' => $rules['platform_percent']],
                'referrer' => ['units' => $referrerUnits, 'percent' => $rules['referrer_percent']],
                'rules' => $rules['applied'],
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Reads                                                                */
    /* ------------------------------------------------------------------ */

    /** The authoritative balance of a user wallet, in units. */
    public static function balance(int $userId): int
    {
        $row = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE -`amount_units` END), 0) AS `balance`
             FROM `ledger_entries` WHERE `user_id` = ? AND `currency` = ?',
            [$userId, self::CURRENCY]
        );
        return (int) ($row['balance'] ?? 0);
    }

    /** Total coins in circulation (the absolute value of the supply account). */
    public static function circulatingSupply(): int
    {
        $row = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE -`amount_units` END), 0) AS `balance`
             FROM `ledger_entries` WHERE `account` = ? AND `currency` = ?',
            [self::ACCOUNT_SUPPLY, self::CURRENCY]
        );
        return abs((int) ($row['balance'] ?? 0));
    }

    /**
     * The balance of a platform account, in units.
     *
     * A credit increases the balance, a debit decreases it, exactly like a
     * user wallet. An escrow account therefore holds what is still owed.
     */
    public static function accountBalance(string $account): int
    {
        $row = Db::one(
            'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE -`amount_units` END), 0) AS `balance`
             FROM `ledger_entries` WHERE `account` = ? AND `currency` = ?',
            [$account, self::CURRENCY]
        );
        return (int) ($row['balance'] ?? 0);
    }

    /**
     * Move value between two platform accounts.
     *
     * This is how an escrow account hands money over to a revenue account
     * once the advertising it was holding has been delivered. The user
     * wallets are not involved, so no balance_after_units is written for
     * them.
     *
     * @return string the transaction id
     */
    public static function moveBetweenAccounts(
        string $fromAccount,
        string $toAccount,
        int $amountUnits,
        string $referenceType,
        ?int $referenceId = null,
        string $note = ''
    ): string {
        if ($amountUnits <= 0) {
            throw HttpException::badRequest('The amount must be greater than zero.');
        }
        if ($fromAccount === $toAccount) {
            throw HttpException::badRequest('The two accounts must be different.');
        }

        return self::post([
            ['account' => $fromAccount, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $amountUnits],
            ['account' => $toAccount, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $amountUnits],
        ], $referenceType, $referenceId, $note);
    }

    /**
     * Transaction history for a user.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function history(int $userId, int $limit = 25, int $offset = 0): array
    {
        $rows = Db::all(
            'SELECT e.*, e2.`account` AS `counterparty`
             FROM `ledger_entries` e
             LEFT JOIN `ledger_entries` e2 ON e2.`txn_id` = e.`txn_id` AND e2.`id` <> e.`id`
             WHERE e.`user_id` = ?
             ORDER BY e.`id` DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'txn_id' => (string) $row['txn_id'],
                'direction' => (string) $row['direction'],
                'amount_units' => (int) $row['amount_units'],
                'balance_after_units' => (int) $row['balance_after_units'],
                'currency' => (string) $row['currency'],
                'reference_type' => $row['reference_type'],
                'reference_id' => $row['reference_id'] === null ? null : (int) $row['reference_id'],
                'note' => $row['note'],
                'counterparty' => $row['counterparty'] ?? null,
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /**
     * Verify that every transaction balances. Used by the test-suite and by
     * the admin integrity check.
     *
     * @return array{ok:bool,checked:int,broken:array<int,string>}
     */
    public static function verify(int $limit = 10000): array
    {
        $rows = Db::all(
            'SELECT `txn_id`, `currency`,
                    SUM(CASE WHEN `direction` = \'debit\' THEN `amount_units` ELSE 0 END) AS `debits`,
                    SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE 0 END) AS `credits`
             FROM `ledger_entries`
             GROUP BY `txn_id`, `currency`
             HAVING `debits` <> `credits`
             LIMIT ?',
            [$limit]
        );
        $broken = [];
        foreach ($rows as $row) {
            $broken[] = (string) $row['txn_id'];
        }
        return ['ok' => $broken === [], 'checked' => (int) Db::val('SELECT COUNT(DISTINCT `txn_id`) FROM `ledger_entries`', [], 0), 'broken' => $broken];
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    public static function userAccount(int $userId): string
    {
        return 'user:' . $userId;
    }

    /**
     * Write one balanced transaction.
     *
     * @param array<int,array{account:string,user_id:?int,direction:string,amount_units:int}> $entries
     */
    private static function post(array $entries, string $referenceType, ?int $referenceId, string $note): string
    {
        return self::postWithCurrency($entries, $referenceType, $referenceId, $note, self::CURRENCY);
    }

    /**
     * Write one balanced transaction in a currency of its own.
     *
     * The coins live in their own ledger (COIN), the naira the platform
     * receives from a gateway lives in the same book but with its own
     * currency, so the two can be read side by side.
     *
     * @param array<int,array{account:string,user_id:?int,direction:string,amount_units:int}> $entries
     */
    private static function postWithCurrency(
        array $entries,
        string $referenceType,
        ?int $referenceId,
        string $note,
        string $currency
    ): string {
        $txnId = 'txn_' . Str::hex(12);
        $now = Db::now();

        $debits = 0;
        $credits = 0;
        foreach ($entries as $entry) {
            if ($entry['direction'] === 'credit') {
                $credits += $entry['amount_units'];
            } else {
                $debits += $entry['amount_units'];
            }
        }
        if ($debits !== $credits) {
            // Never write an unbalanced transaction.
            throw HttpException::internal('Refusing to write an unbalanced ledger transaction.');
        }

        Db::transaction(static function () use ($entries, $txnId, $referenceType, $referenceId, $note, $now, $currency): void {
            foreach ($entries as $entry) {
                $balanceAfter = 0;
                if ($entry['user_id'] !== null) {
                    $balanceAfter = self::balance((int) $entry['user_id']);
                    $balanceAfter += $entry['direction'] === 'credit'
                        ? $entry['amount_units']
                        : -$entry['amount_units'];
                }

                Db::insert('ledger_entries', [
                    'txn_id'         => $txnId,
                    'account'        => $entry['account'],
                    'user_id'        => $entry['user_id'],
                    'direction'      => $entry['direction'],
                    'amount_units'   => $entry['amount_units'],
                    'balance_after_units' => $balanceAfter,
                    'currency'       => $currency,
                    'reference_type' => $referenceType,
                    'reference_id'   => $referenceId,
                    'note'           => $note !== '' ? mb_substr($note, 0, 255) : null,
                    'created_at'     => $now,
                ]);

                if ($entry['user_id'] !== null) {
                    self::refreshWallet((int) $entry['user_id'], $entry['direction'], $entry['amount_units'], $now);
                }
            }
        });

        return $txnId;
    }

    /**
     * Record money that arrived from outside: the naira a member paid for a
     * package of coins.
     *
     * The money is an asset of the platform (`platform:cash`), the gateway is
     * the account on the other side of the trade (`external:gateway`), so the
     * books balance and the cash that was received can be read from the
     * ledger instead of from a guess.
     *
     * @return string the transaction id
     */
    public static function cashReceived(
        int $amountMinor,
        string $currency,
        string $referenceType,
        ?int $referenceId = null,
        string $note = ''
    ): string {
        if ($amountMinor <= 0) {
            return '';
        }

        // The money comes in from the outside: the cash of the platform grows
        // and the account of the gateway or the bank shrinks.
        return self::postWithCurrency([
            ['account' => self::ACCOUNT_CASH, 'user_id' => null, 'direction' => 'credit', 'amount_units' => $amountMinor],
            ['account' => self::ACCOUNT_EXTERNAL, 'user_id' => null, 'direction' => 'debit', 'amount_units' => $amountMinor],
        ], $referenceType, $referenceId, $note, strtoupper($currency));
    }

    /**
     * Keep the commission of a sale as a row of its own.
     *
     * The split itself is written in the ledger; this table answers the
     * question "what did the platform earn on this sale" without having to
     * read the ledger and guess.
     *
     * @return int the id of the commission row
     */
    public static function recordCommission(
        string $txnId,
        string $saleType,
        string $referenceType,
        ?int $referenceId,
        int $grossUnits,
        int $platformUnits,
        int $creatorUnits,
        int $referrerUnits,
        float $commissionPercent,
        string $currency = self::CURRENCY,
        string $note = ''
    ): int {
        return Db::insert('ledger_commissions', [
            'txn_id'             => $txnId,
            'sale_type'          => $saleType,
            'reference_type'     => $referenceType,
            'reference_id'       => $referenceId,
            'gross_units'        => $grossUnits,
            'platform_units'     => $platformUnits,
            'creator_units'      => $creatorUnits,
            'referrer_units'     => $referrerUnits,
            'commission_percent' => max(0.0, $commissionPercent),
            'currency'           => $currency,
            'note'               => $note !== '' ? mb_substr($note, 0, 255) : null,
            'created_at'         => Db::now(),
        ]);
    }

    /** Keep the cached wallet row in step with the ledger. */
    private static function refreshWallet(int $userId, string $direction, int $amountUnits, string $now): void
    {
        $wallet = Db::one('SELECT * FROM `wallets` WHERE `user_id` = ? AND `currency` = ? LIMIT 1', [$userId, self::CURRENCY]);
        if ($wallet === null) {
            Db::insert('wallets', [
                'user_id'    => $userId,
                'currency'   => self::CURRENCY,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $wallet = Db::one('SELECT * FROM `wallets` WHERE `user_id` = ? AND `currency` = ? LIMIT 1', [$userId, self::CURRENCY]);
            if ($wallet === null) {
                return;
            }
        }

        $delta = $direction === 'credit' ? $amountUnits : -$amountUnits;
        $earned = $direction === 'credit' ? $amountUnits : 0;
        $spent = $direction === 'debit' ? $amountUnits : 0;

        Db::update('wallets', [
            'balance_units'  => (int) $wallet['balance_units'] + $delta,
            'lifetime_earned_units' => (int) $wallet['lifetime_earned_units'] + $earned,
            'lifetime_spent_units'  => (int) $wallet['lifetime_spent_units'] + $spent,
            'updated_at' => $now,
        ], '`id` = ?', [(int) $wallet['id']]);
    }
}
