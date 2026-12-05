<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Payouts: a creator asks for real money, an administrator releases it.
 *
 * A withdrawal is never paid automatically. It is created in the state
 * `pending` and only an administrator can approve it.
 *
 * The coins are *reserved* the moment the request is accepted: they are
 * debited from the wallet straight away, so the creator cannot spend the same
 * balance twice while the request waits for a reviewer. A rejected request
 * returns the coins to the wallet.
 */
final class WithdrawalService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PAID = 'paid';

    /** The payout methods a user may choose. */
    public const METHODS = ['bank', 'mobile_money', 'paypal', 'crypto'];

    private const DETAIL_KEYS = [
        'account_name', 'account_number', 'bank_name', 'routing_number',
        'iban', 'wallet_number', 'email', 'address',
    ];

    /* ------------------------------------------------------------------ */
    /* Requesting a payout                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Create a pending withdrawal request.
     *
     * @param array<string,mixed> $details
     * @return array<string,mixed>
     */
    public static function request(int $userId, int $amountUnits, string $method, array $details): array
    {
        WalletService::assertSpendable($userId);

        if ($amountUnits <= 0) {
            throw HttpException::validation(['amount_units' => 'Enter the amount you want to withdraw.']);
        }

        $min = Settings::settingInt(WalletService::SETTING_MIN_WITHDRAWAL, $userId, 10000);
        if ($min > 0 && $amountUnits < $min) {
            throw HttpException::validation(
                ['amount_units' => 'The smallest payout is ' . $min . ' units.'],
                'That amount is below the minimum payout.'
            );
        }

        $method = strtolower(trim($method));
        if (!in_array($method, self::METHODS, true)) {
            throw HttpException::validation(['method' => 'Choose a payout method.']);
        }

        $balance = Ledger::balance($userId);
        if ($balance < $amountUnits) {
            throw HttpException::badRequest('You do not have enough coins for this payout.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits,
            ]);
        }

        $feePercent = (float) Settings::setting(WalletService::SETTING_WITHDRAWAL_FEE, $userId, 5);
        $feeUnits = Commissions::percentOf($amountUnits, $feePercent);
        $netUnits = max(0, $amountUnits - $feeUnits);

        $now = Db::now();
        $withdrawalId = Db::insert('withdrawals', [
            'user_id'      => $userId,
            'amount_units' => $amountUnits,
            'fee_units'    => $feeUnits,
            'net_units'    => $netUnits,
            'status'       => self::STATUS_PENDING,
            'method'       => $method,
            'details'      => json_encode(self::sanitizeDetails($details), JSON_UNESCAPED_UNICODE),
            'note'         => null,
            'requested_at' => $now,
            'reviewed_by'  => null,
            'reviewed_at'  => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        // Reserve the coins: they leave the wallet, the part that is paid
        // out leaves the circulation, and the fee stays with the platform.
        // Everything comes back when the request is rejected.
        Ledger::holdForPayout(
            $userId,
            $amountUnits,
            $netUnits,
            $feeUnits,
            WalletService::REFERENCE_WITHDRAWAL_HOLD,
            $withdrawalId,
            'Withdrawal request #' . $withdrawalId
        );

        Audit::log('wallet.withdrawal.requested', $userId, 'withdrawal', $withdrawalId, [
            'amount_units' => $amountUnits,
            'fee_units'    => $feeUnits,
            'method'       => $method,
        ]);

        $withdrawal = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        return self::present($withdrawal ?? []);
    }

    /**
     * Keep only the fields a payout actually needs (no free-form blobs end up
     * in the database).
     *
     * @param array<string,mixed> $details
     * @return array<string,string>
     */
    private static function sanitizeDetails(array $details): array
    {
        $out = [];
        foreach (self::DETAIL_KEYS as $key) {
            $value = $details[$key] ?? null;
            if ($value === null) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $out[$key] = mb_substr($value, 0, 120);
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Reading                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * The withdrawal history of one user.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function history(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `withdrawals` WHERE `user_id` = ?', [$userId], 0);
        $rows = Db::all(
            'SELECT * FROM `withdrawals` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::present($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * A single withdrawal of the given user.
     *
     * @return array<string,mixed>
     */
    public static function find(int $userId, int $withdrawalId): array
    {
        $row = Db::one(
            'SELECT * FROM `withdrawals` WHERE `id` = ? AND `user_id` = ? LIMIT 1',
            [$withdrawalId, $userId]
        );
        if ($row === null) {
            throw HttpException::notFound('That withdrawal request does not exist.');
        }
        return self::present($row);
    }

    /**
     * Shape a withdrawal row for the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row): array
    {
        $amount = (int) ($row['amount_units'] ?? 0);
        $fee = (int) ($row['fee_units'] ?? 0);
        $net = (int) ($row['net_units'] ?? 0);
        $details = json_decode((string) ($row['details'] ?? ''), true);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'amount_units' => $amount,
            'fee_units' => $fee,
            'net_units' => $net,
            'amount' => WalletService::format($amount),
            'fee' => WalletService::format($fee),
            'net' => WalletService::format($net),
            'status' => (string) ($row['status'] ?? self::STATUS_PENDING),
            'method' => (string) ($row['method'] ?? ''),
            'details' => is_array($details) ? $details : [],
            'note' => $row['note'] ?? null,
            'requested_at' => $row['requested_at'] ?? null,
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Reviewing (administrators)                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Approve a pending withdrawal. The coins were already reserved when the
     * request was created, so nothing else moves in the ledger here - the
     * payout itself is queued for the back office.
     *
     * @return array<string,mixed>
     */
    public static function approve(int $withdrawalId, int $adminId): array
    {
        $row = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        if ($row === null) {
            throw HttpException::notFound('That withdrawal request does not exist.');
        }
        if ((string) $row['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('That withdrawal request was already reviewed.');
        }

        Db::update('withdrawals', [
            'status'      => self::STATUS_APPROVED,
            'reviewed_by' => $adminId,
            'reviewed_at' => Db::now(),
            'updated_at'  => Db::now(),
        ], '`id` = ? AND `status` = ?', [$withdrawalId, self::STATUS_PENDING]);

        // The actual money transfer is a back-office task, never automatic.
        Db::insert('job_queue', [
            'job_type'   => 'withdrawal.payout',
            'payload'    => json_encode(['withdrawal_id' => $withdrawalId, 'user_id' => (int) $row['user_id']]),
            'status'     => 'pending',
            'attempts'   => 0,
            'run_at'     => Db::now(),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        Audit::log('wallet.withdrawal.approved', $adminId, 'withdrawal', $withdrawalId, [
            'user_id' => (int) $row['user_id'],
            'net_units' => (int) $row['net_units'],
        ]);

        $fresh = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        return self::present($fresh ?? []);
    }

    /**
     * Reject a pending withdrawal and return the reserved coins.
     *
     * @return array<string,mixed>
     */
    public static function reject(int $withdrawalId, int $adminId, string $reason = ''): array
    {
        $row = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        if ($row === null) {
            throw HttpException::notFound('That withdrawal request does not exist.');
        }
        if ((string) $row['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('That withdrawal request was already reviewed.');
        }

        $userId = (int) $row['user_id'];
        $amount = (int) $row['amount_units'];

        Db::transaction(static function () use ($withdrawalId, $adminId, $reason, $userId, $amount, $row): void {
            $changed = Db::update('withdrawals', [
                'status'      => self::STATUS_REJECTED,
                'reviewed_by' => $adminId,
                'reviewed_at' => Db::now(),
                'note'        => $reason !== '' ? mb_substr($reason, 0, 255) : null,
                'updated_at'  => Db::now(),
            ], '`id` = ? AND `status` = ?', [$withdrawalId, self::STATUS_PENDING]);

            if ($changed === 0) {
                return;
            }

            Ledger::releasePayoutHold(
                $userId,
                $amount,
                (int) $row['net_units'],
                (int) $row['fee_units'],
                WalletService::REFERENCE_WITHDRAWAL_REFUND,
                $withdrawalId,
                'Withdrawal request #' . $withdrawalId . ' was rejected'
            );
        });

        Audit::log('wallet.withdrawal.rejected', $adminId, 'withdrawal', $withdrawalId, [
            'user_id' => $userId,
            'reason'  => $reason,
        ]);

        $fresh = Db::one('SELECT * FROM `withdrawals` WHERE `id` = ? LIMIT 1', [$withdrawalId]);
        return self::present($fresh ?? []);
    }
}
