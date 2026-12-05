<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Domain\Notifications\NotificationService;

/**
 * The bank transfer: a member pays into the account of the platform and
 * sends the proof, an administrator confirms the money or refuses it.
 *
 * The flow
 *   1. The member asks for a package and gets the account to pay into.
 *   2. The member pays and sends the transaction details and a picture of
 *      the receipt (the media id of the upload).
 *   3. The request waits in the queue of the administrator.
 *   4. The administrator confirms it - the coins are credited and the money
 *      is written down in the books - or refuses it with a reason.
 *   5. A refused request can be sent again with better proof: the member
 *      adds the new details and the new receipt.
 *
 * The coins are only credited once: the request is claimed with a
 * conditional update inside the same transaction as the ledger entry.
 */
final class BankPaymentService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /** The kinds of bank a member may pay from. */
    public const BANKS = [
        'Access Bank', 'Ecobank', 'Fidelity Bank', 'First Bank', 'GT Bank',
        'Keystone Bank', 'Kuda Bank', 'PalmPay', 'Polaris Bank', 'Providus Bank',
        'Stanbic IBTC', 'Sterling Bank', 'Suntrust Bank', 'UBA', 'Union Bank',
        'Wema Bank', 'Zenith Bank', 'Other',
    ];

    /**
     * The account the members pay into.
     *
     * @return array{name:string,bank:string,number:string,instructions:string}
     */
    public static function account(): array
    {
        return PaymentService::bankAccount();
    }

    /**
     * True when the account of the platform is set.
     */
    public static function isReady(): bool
    {
        $account = self::account();
        return $account['number'] !== '';
    }

    /* ------------------------------------------------------------------ */
    /* The member                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * The member sends the proof of a bank transfer.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function create(int $userId, int $packageId, array $data, ?int $evidenceMediaId): array
    {
        if (!self::isReady()) {
            throw HttpException::serviceUnavailable('The bank account is not set on this server yet.');
        }

        $package = Db::one(
            'SELECT * FROM `coin_packages` WHERE `id` = ? AND `is_active` = 1 LIMIT 1',
            [$packageId]
        );
        if ($package === null) {
            throw HttpException::validation(['package_id' => 'That coin package is not available.']);
        }

        $coins = (int) $package['coins'] + (int) $package['bonus_coins'];
        if ($coins <= 0) {
            throw HttpException::validation(['package_id' => 'That coin package does not contain any coins.']);
        }

        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            throw HttpException::validation(['reference' => 'Write the reference of your transfer.']);
        }
        if (mb_strlen($reference) > 120) {
            throw HttpException::validation(['reference' => 'That reference is too long.']);
        }

        $bank = trim((string) ($data['bank'] ?? ''));
        if ($bank !== '' && !in_array($bank, self::BANKS, true)) {
            throw HttpException::validation(['bank' => 'Choose the bank you paid from.']);
        }

        $paidAt = trim((string) ($data['paid_at'] ?? ''));
        if ($paidAt !== '' && strtotime($paidAt) === false) {
            throw HttpException::validation(['paid_at' => 'Write the date of the transfer.']);
        }

        $amountMinor = (int) ($data['amount_minor'] ?? 0);
        if ($amountMinor <= 0) {
            $amountMinor = (int) $package['price_minor'];
        }
        if ($amountMinor !== (int) $package['price_minor']) {
            throw HttpException::validation([
                'amount_minor' => 'The amount does not match the package. The price is ' . (int) $package['price_minor'] . '.',
            ]);
        }

        if ($evidenceMediaId === null || $evidenceMediaId <= 0) {
            throw HttpException::validation(['evidence' => 'Send a picture of the receipt.']);
        }
        self::assertEvidence($evidenceMediaId, $userId);

        $now = Db::now();

        // The payment row is the record of the money; the request is what the
        // administrator reads.
        $paymentId = Db::insert('payments', [
            'user_id'         => $userId,
            'provider'        => 'bank',
            'provider_reference' => $reference,
            'idempotency_key' => null,
            'package_id'      => (int) $package['id'],
            'coins'           => $coins,
            'amount_minor'    => $amountMinor,
            'currency'        => (string) $package['currency'],
            'status'          => PaymentService::STATUS_PENDING,
            'raw_payload'     => null,
            'paid_at'         => null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        $requestId = Db::insert('payment_requests', [
            'user_id'           => $userId,
            'payment_id'        => $paymentId,
            'package_id'        => (int) $package['id'],
            'coins'             => $coins,
            'amount_minor'      => $amountMinor,
            'currency'          => (string) $package['currency'],
            'bank'              => $bank !== '' ? $bank : null,
            'account_name'      => trim((string) ($data['account_name'] ?? '')) ?: null,
            'account_number'    => trim((string) ($data['account_number'] ?? '')) ?: null,
            'reference'         => $reference,
            'paid_at'           => $paidAt !== '' ? gmdate('Y-m-d H:i:s', (int) strtotime($paidAt)) : null,
            'evidence_media_id' => $evidenceMediaId,
            'note'              => trim((string) ($data['note'] ?? '')) ?: null,
            'status'            => self::STATUS_PENDING,
            'reviewed_by'       => null,
            'reviewed_at'       => null,
            'review_note'       => null,
            'resubmissions'     => 0,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        Audit::log('wallet.bank_request.created', $userId, 'payment_request', $requestId, [
            'payment_id' => $paymentId,
            'amount_minor' => $amountMinor,
            'reference' => $reference,
        ]);

        return self::present((array) (Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]) ?? []));
    }

    /**
     * The requests of a member.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function forUser(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `payment_requests` WHERE `user_id` = ?', [$userId], 0);
        $rows = Db::all(
            'SELECT * FROM `payment_requests` WHERE `user_id` = ? ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::present($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Send the proof again after the administrator refused it.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function resubmit(int $requestId, int $userId, array $data, ?int $evidenceMediaId): array
    {
        $request = Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]);
        if ($request === null) {
            throw HttpException::notFound('That request does not exist.');
        }
        if ((int) $request['user_id'] !== $userId) {
            throw HttpException::notFound('That request does not exist.');
        }
        if ((string) $request['status'] === self::STATUS_PENDING) {
            throw HttpException::conflict('That request is still waiting for the administrator.');
        }
        if ((string) $request['status'] === self::STATUS_APPROVED) {
            throw HttpException::conflict('That payment has already been confirmed.');
        }

        $reference = trim((string) ($data['reference'] ?? '')) ?: (string) $request['reference'];
        $bank = trim((string) ($data['bank'] ?? '')) ?: ($request['bank'] ?? null);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $paidAt = trim((string) ($data['paid_at'] ?? ''));
        if ($paidAt !== '' && strtotime($paidAt) === false) {
            throw HttpException::validation(['paid_at' => 'Write the date of the transfer.']);
        }
        if ($evidenceMediaId === null || $evidenceMediaId <= 0) {
            throw HttpException::validation(['evidence' => 'Send a picture of the receipt.']);
        }
        self::assertEvidence($evidenceMediaId, $userId);

        $now = Db::now();
        Db::update('payment_requests', [
            'reference'         => mb_substr($reference, 0, 120),
            'bank'              => $bank,
            'account_name'      => trim((string) ($data['account_name'] ?? '')) ?: ($request['account_name'] ?? null),
            'account_number'    => trim((string) ($data['account_number'] ?? '')) ?: ($request['account_number'] ?? null),
            'paid_at'           => $paidAt !== '' ? gmdate('Y-m-d H:i:s', (int) strtotime($paidAt)) : ($request['paid_at'] ?? null),
            'evidence_media_id' => $evidenceMediaId,
            'note'              => $note,
            'status'            => self::STATUS_PENDING,
            'reviewed_by'       => null,
            'reviewed_at'       => null,
            'review_note'       => null,
            'resubmissions'     => (int) $request['resubmissions'] + 1,
            'updated_at'        => $now,
        ], '`id` = ?', [$requestId]);

        // The payment row follows: a new reference may have been given.
        if ($request['payment_id'] !== null) {
            Db::update('payments', [
                'provider_reference' => mb_substr($reference, 0, 120),
                'status'             => PaymentService::STATUS_PENDING,
                'updated_at'         => $now,
            ], '`id` = ?', [(int) $request['payment_id']]);
        }

        Audit::log('wallet.bank_request.resubmitted', $userId, 'payment_request', $requestId, [
            'resubmissions' => (int) $request['resubmissions'] + 1,
        ]);

        return self::present((array) (Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]) ?? []));
    }

    /* ------------------------------------------------------------------ */
    /* The administrator                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * The requests that wait for a decision.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function queue(int $limit, int $offset, string $status = self::STATUS_PENDING): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `payment_requests` WHERE `status` = ?', [$status], 0);
        $rows = Db::all(
            'SELECT r.*, u.`username` AS `member_username`, p.`display_name` AS `member_name`
               FROM `payment_requests` r
               JOIN `users` u ON u.`id` = r.`user_id`
               LEFT JOIN `profiles` p ON p.`user_id` = r.`user_id`
              WHERE r.`status` = ?
              ORDER BY r.`id` ASC
              LIMIT ? OFFSET ?',
            [$status, $limit, $offset]
        );
        $items = [];
        foreach ($rows as $row) {
            $item = self::present($row);
            $item['member_username'] = $row['member_username'] ?? null;
            $item['member_name'] = $row['member_name'] ?? null;
            $items[] = $item;
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Confirm or refuse a bank transfer.
     *
     * @return array<string,mixed>
     */
    public static function review(int $requestId, string $action, string $note, int $adminId): array
    {
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw HttpException::validation(['action' => 'Choose approve or reject.']);
        }

        $request = Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]);
        if ($request === null) {
            throw HttpException::notFound('That request does not exist.');
        }
        if ((string) $request['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('That request has already been reviewed.', [
                'status' => (string) $request['status'],
            ]);
        }

        if ($action === 'reject') {
            if (trim($note) === '') {
                throw HttpException::validation(['note' => 'Say why the payment was refused, so the member can send better proof.']);
            }
            $now = Db::now();
            Db::update('payment_requests', [
                'status'      => self::STATUS_REJECTED,
                'reviewed_by' => $adminId,
                'reviewed_at' => $now,
                'review_note' => mb_substr(trim($note), 0, 500),
                'updated_at'  => $now,
            ], '`id` = ? AND `status` = ?', [$requestId, self::STATUS_PENDING]);

            if ($request['payment_id'] !== null) {
                Db::update('payments', [
                    'status'     => PaymentService::STATUS_FAILED,
                    'updated_at' => Db::now(),
                ], '`id` = ?', [(int) $request['payment_id']]);
            }

            Audit::log('wallet.bank_request.rejected', $adminId, 'payment_request', $requestId, [
                'user_id' => (int) $request['user_id'],
                'reason'  => $note,
            ]);

            return self::present((array) (Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]) ?? []));
        }

        $userId = (int) $request['user_id'];
        $paymentId = $request['payment_id'] === null ? 0 : (int) $request['payment_id'];
        $coins = (int) $request['coins'];
        $units = $coins * WalletService::subunits($userId);
        $credited = false;

        Db::transaction(static function () use ($requestId, $paymentId, $userId, $units, $request, $adminId, $note, &$credited): void {
            $claimed = Db::update('payment_requests', [
                'status'      => self::STATUS_APPROVED,
                'reviewed_by' => $adminId,
                'reviewed_at' => Db::now(),
                'review_note' => $note !== '' ? mb_substr($note, 0, 500) : null,
                'updated_at'  => Db::now(),
            ], '`id` = ? AND `status` = ?', [$requestId, self::STATUS_PENDING]);

            if ($claimed === 0) {
                return;
            }

            if ($paymentId > 0) {
                $claimedPayment = Db::update('payments', [
                    'status'     => PaymentService::STATUS_PAID,
                    'paid_at'    => Db::now(),
                    'updated_at' => Db::now(),
                ], '`id` = ? AND `status` = ?', [$paymentId, PaymentService::STATUS_PENDING]);
                if ($claimedPayment === 0) {
                    // The money was already given: give the request back to
                    // the queue instead of paying twice.
                    throw HttpException::conflict('That payment has already been confirmed.');
                }
            }

            Ledger::credit(
                $userId,
                $units,
                WalletService::REFERENCE_PAYMENT,
                $paymentId > 0 ? $paymentId : $requestId,
                'Coin package #' . (int) $request['package_id'] . ' paid by bank transfer'
            );

            $amountMinor = (int) $request['amount_minor'];
            if ($amountMinor > 0) {
                Ledger::cashReceived(
                    $amountMinor,
                    (string) $request['currency'],
                    'payment.cash',
                    $paymentId > 0 ? $paymentId : $requestId,
                    'Coin package #' . (int) $request['package_id'] . ' paid by bank transfer'
                );
                Ledger::recordCommission(
                    '',
                    'payment.purchase',
                    WalletService::REFERENCE_PAYMENT,
                    $paymentId > 0 ? $paymentId : $requestId,
                    $amountMinor,
                    $amountMinor,
                    0,
                    0,
                    0.0,
                    (string) $request['currency'],
                    'Bank transfer confirmed by an administrator'
                );
            }

            $credited = true;
        });

        if ($credited) {
            Audit::log('wallet.bank_request.approved', $adminId, 'payment_request', $requestId, [
                'user_id' => $userId,
                'units'   => $units,
            ]);
            NotificationService::notifyOne(
                $userId,
                NotificationService::TYPE_PAYMENT,
                'Your payment was confirmed',
                'The coins are on your account now.',
                ['payment_request_id' => $requestId]
            );
        }

        return self::present((array) (Db::one('SELECT * FROM `payment_requests` WHERE `id` = ? LIMIT 1', [$requestId]) ?? []));
    }

    /* ------------------------------------------------------------------ */
    /* The shape                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The picture of the receipt has to be a file of the member.
     *
     * Without this check a member could point at the file of somebody else -
     * or at nothing at all - and the administrator would look at the wrong
     * picture.
     *
     * @throws HttpException when the file is missing or belongs to another
     */
    private static function assertEvidence(int $mediaId, int $userId): void
    {
        $media = Db::one(
            'SELECT `id`, `owner_id` FROM `media` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$mediaId]
        );
        if ($media === null) {
            throw HttpException::validation(['evidence' => 'That picture of the receipt does not exist. Send it again.']);
        }
        if ((int) $media['owner_id'] !== $userId) {
            throw HttpException::validation(['evidence' => 'That picture of the receipt is not yours. Send your own picture.']);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id'                => (int) ($row['id'] ?? 0),
            'user_id'           => (int) ($row['user_id'] ?? 0),
            'payment_id'        => $row['payment_id'] === null ? null : (int) $row['payment_id'],
            'package_id'        => $row['package_id'] === null ? null : (int) $row['package_id'],
            'coins'             => (int) ($row['coins'] ?? 0),
            'amount_minor'      => (int) ($row['amount_minor'] ?? 0),
            'currency'          => (string) ($row['currency'] ?? 'NGN'),
            'bank'              => $row['bank'] ?? null,
            'account_name'      => $row['account_name'] ?? null,
            'account_number'    => $row['account_number'] ?? null,
            'reference'         => $row['reference'] ?? null,
            'paid_at'           => $row['paid_at'] ?? null,
            'evidence_media_id' => $row['evidence_media_id'] === null ? null : (int) $row['evidence_media_id'],
            'evidence_url'      => $row['evidence_media_id'] === null ? null : '/api/v1/media/' . (int) $row['evidence_media_id'] . '/file',
            'note'              => $row['note'] ?? null,
            'status'            => (string) ($row['status'] ?? self::STATUS_PENDING),
            'reviewed_by'       => $row['reviewed_by'] === null ? null : (int) $row['reviewed_by'],
            'reviewed_at'       => $row['reviewed_at'] ?? null,
            'review_note'       => $row['review_note'] ?? null,
            'resubmissions'     => (int) ($row['resubmissions'] ?? 0),
            'created_at'        => (string) ($row['created_at'] ?? ''),
            'updated_at'        => (string) ($row['updated_at'] ?? ''),
        ];
    }
}
