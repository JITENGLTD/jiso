<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Peer to peer coin trades.
 *
 * The platform never holds cash and never mediates a trade: the coins simply
 * move from one wallet to the other once the receiver confirms. Both chat
 * messages carry the permanent warning and the "report scam" action so the
 * client can always show them.
 */
final class TransferService
{
    /** The permanent warning shown on every coin transfer message. */
    public const WARNING = 'The platform does not hold cash or mediate trades; only trade with people you trust.';

    public const MESSAGE_TYPE = 'coin_transfer';

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';

    public const ACTION_ACCEPT = 'accept';
    public const ACTION_DECLINE = 'decline';

    /* ------------------------------------------------------------------ */
    /* Requesting a trade                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Create a pending trade request and the chat message that asks for it.
     *
     * No coins move yet - the money only travels when the receiver accepts.
     *
     * @return array<string,mixed>
     */
    public static function request(int $senderId, int $receiverId, int $amountUnits, string $note, ?int $conversationId): array
    {
        WalletService::assertSpendable($senderId);

        if ($senderId === $receiverId) {
            throw HttpException::validation(['receiver_id' => 'You cannot send coins to yourself.']);
        }
        if ($amountUnits <= 0) {
            throw HttpException::validation(['amount_units' => 'Enter the amount you want to send.']);
        }

        $receiver = Db::one(
            'SELECT `id`, `username` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$receiverId]
        );
        if ($receiver === null) {
            throw HttpException::notFound('That account does not exist.');
        }

        // New accounts may not trade - this is the main anti-scam rule.
        WalletService::assertTradeAllowed($senderId);
        WalletService::assertMinTransfer($senderId, $amountUnits);

        $feeUnits = self::fee($senderId, $amountUnits);
        WalletService::assertDailyTransferCap($senderId, $amountUnits + $feeUnits);

        $balance = Ledger::balance($senderId);
        if ($balance < $amountUnits + $feeUnits) {
            throw HttpException::badRequest('You do not have enough coins for this transfer.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits + $feeUnits,
            ]);
        }

        $conversationId = self::resolveConversation($senderId, $receiverId, $conversationId);

        $now = Db::now();
        $tradeId = Db::insert('trade_requests', [
            'sender_id'      => $senderId,
            'receiver_id'    => $receiverId,
            'amount_units'   => $amountUnits,
            'fee_units'      => $feeUnits,
            'status'         => self::STATUS_PENDING,
            'note'           => $note !== '' ? mb_substr($note, 0, 255) : null,
            'conversation_id' => $conversationId,
            'message_id'     => null,
            'created_at'     => $now,
            'responded_at'   => null,
            'completed_at'   => null,
            'updated_at'     => $now,
        ]);

        $messageId = self::writeMessage(
            $conversationId,
            $senderId,
            $receiverId,
            $tradeId,
            $amountUnits,
            $feeUnits,
            $note,
            self::STATUS_PENDING
        );

        Db::update('trade_requests', ['message_id' => $messageId], '`id` = ?', [$tradeId]);

        Audit::log('wallet.transfer.requested', $senderId, 'trade_request', $tradeId, [
            'receiver_id'  => $receiverId,
            'amount_units' => $amountUnits,
            'fee_units'    => $feeUnits,
        ]);

        $trade = Db::one('SELECT * FROM `trade_requests` WHERE `id` = ? LIMIT 1', [$tradeId]);
        return self::present($trade ?? [], $messageId);
    }

    /* ------------------------------------------------------------------ */
    /* Answering a trade                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Accept or decline a pending trade.
     *
     * Only the receiver may answer. Accepting moves the coins; declining
     * simply closes the request.
     *
     * @return array<string,mixed>
     */
    public static function respond(int $userId, int $tradeId, string $action, bool $pin): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, [self::ACTION_ACCEPT, self::ACTION_DECLINE], true)) {
            throw HttpException::validation(['action' => 'Answer with "accept" or "decline".']);
        }

        $trade = Db::one('SELECT * FROM `trade_requests` WHERE `id` = ? LIMIT 1', [$tradeId]);
        if ($trade === null) {
            throw HttpException::notFound('That trade request does not exist.');
        }
        if ((int) $trade['receiver_id'] !== $userId) {
            throw HttpException::forbidden('Only the person who received the request can answer it.');
        }
        if ((string) $trade['status'] !== self::STATUS_PENDING) {
            throw HttpException::conflict('That trade request was already answered.');
        }

        $senderId = (int) $trade['sender_id'];
        $amountUnits = (int) $trade['amount_units'];
        $feeUnits = (int) $trade['fee_units'];
        $conversationId = $trade['conversation_id'] === null ? null : (int) $trade['conversation_id'];
        $note = (string) ($trade['note'] ?? '');

        if ($action === self::ACTION_DECLINE) {
            Db::update('trade_requests', [
                'status'       => self::STATUS_DECLINED,
                'responded_at' => Db::now(),
                'updated_at'   => Db::now(),
            ], '`id` = ? AND `status` = ?', [$tradeId, self::STATUS_PENDING]);

            $messageId = null;
            if ($conversationId !== null) {
                $messageId = self::writeMessage(
                    $conversationId,
                    $senderId,
                    $userId,
                    $tradeId,
                    $amountUnits,
                    $feeUnits,
                    $note,
                    self::STATUS_DECLINED
                );
            }

            Audit::log('wallet.transfer.declined', $userId, 'trade_request', $tradeId, [
                'sender_id' => $senderId,
            ]);

            $fresh = Db::one('SELECT * FROM `trade_requests` WHERE `id` = ? LIMIT 1', [$tradeId]);
            return self::present($fresh ?? [], $messageId);
        }

        /* -- accept: every rule is checked again, the world may have moved -- */
        WalletService::assertSpendable($senderId);
        WalletService::assertTradeAllowed($senderId);
        WalletService::assertMinTransfer($senderId, $amountUnits);
        WalletService::assertDailyTransferCap($senderId, $amountUnits + $feeUnits, $tradeId);

        $balance = Ledger::balance($senderId);
        if ($balance < $amountUnits + $feeUnits) {
            throw HttpException::badRequest('The sender does not have enough coins for this transfer any more.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits + $feeUnits,
            ]);
        }

        $txnId = Ledger::transfer(
            $senderId,
            $userId,
            $amountUnits,
            WalletService::REFERENCE_TRANSFER,
            $tradeId,
            $note !== '' ? $note : 'Coin transfer',
            ['fee_units' => $feeUnits]
        );

        Db::update('trade_requests', [
            'status'       => self::STATUS_COMPLETED,
            'responded_at' => Db::now(),
            'completed_at' => Db::now(),
            'updated_at'   => Db::now(),
        ], '`id` = ? AND `status` = ?', [$tradeId, self::STATUS_PENDING]);

        $messageId = null;
        if ($conversationId !== null) {
            $messageId = self::writeMessage(
                $conversationId,
                $senderId,
                $userId,
                $tradeId,
                $amountUnits,
                $feeUnits,
                $note,
                self::STATUS_COMPLETED
            );
        }

        if ($pin) {
            self::pinMessages($tradeId, $messageId);
        }

        Audit::log('wallet.transfer.completed', $userId, 'trade_request', $tradeId, [
            'sender_id'  => $senderId,
            'amount_units' => $amountUnits,
            'fee_units'  => $feeUnits,
            'txn_id'     => $txnId,
        ]);

        $fresh = Db::one('SELECT * FROM `trade_requests` WHERE `id` = ? LIMIT 1', [$tradeId]);
        $presented = self::present($fresh ?? [], $messageId);
        $presented['txn_id'] = $txnId;
        return $presented;
    }

    /* ------------------------------------------------------------------ */
    /* Reading                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * The trade requests of one user (sent or received).
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function history(int $userId, int $limit, int $offset): array
    {
        $total = (int) Db::val(
            'SELECT COUNT(*) FROM `trade_requests` WHERE `sender_id` = ? OR `receiver_id` = ?',
            [$userId, $userId],
            0
        );

        $rows = Db::all(
            'SELECT * FROM `trade_requests` WHERE `sender_id` = ? OR `receiver_id` = ?
             ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$userId, $userId, $limit, $offset]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::present($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * One trade request the caller takes part in.
     *
     * @return array<string,mixed>
     */
    public static function find(int $userId, int $tradeId): array
    {
        $row = Db::one(
            'SELECT * FROM `trade_requests` WHERE `id` = ? AND (`sender_id` = ? OR `receiver_id` = ?) LIMIT 1',
            [$tradeId, $userId, $userId]
        );
        if ($row === null) {
            throw HttpException::notFound('That trade request does not exist.');
        }
        return self::present($row);
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /** The transfer fee for an amount. */
    public static function fee(int $userId, int $amountUnits): int
    {
        $percent = (float) Settings::setting(WalletService::SETTING_TRANSFER_FEE, $userId, 2);
        return Commissions::percentOf($amountUnits, $percent);
    }

    /**
     * Find (or create) the conversation the trade is discussed in.
     */
    private static function resolveConversation(int $senderId, int $receiverId, ?int $conversationId): int
    {
        if ($conversationId !== null && $conversationId > 0) {
            $isMember = Db::exists(
                'conversation_members',
                '`conversation_id` = ? AND `user_id` = ? AND `status` = ?',
                [$conversationId, $senderId, 'active']
            );
            $receiverIsMember = Db::exists(
                'conversation_members',
                '`conversation_id` = ? AND `user_id` = ? AND `status` = ?',
                [$conversationId, $receiverId, 'active']
            );
            if (!$isMember || !$receiverIsMember) {
                throw HttpException::forbidden('You can only send coins inside a conversation you share.');
            }
            return $conversationId;
        }

        $existing = Db::one(
            'SELECT c.`id` FROM `conversations` c
             JOIN `conversation_members` m1 ON m1.`conversation_id` = c.`id` AND m1.`user_id` = ? AND m1.`status` = \'active\'
             JOIN `conversation_members` m2 ON m2.`conversation_id` = c.`id` AND m2.`user_id` = ? AND m2.`status` = \'active\'
             WHERE c.`type` = \'direct\' LIMIT 1',
            [$senderId, $receiverId]
        );
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $now = Db::now();
        $conversationId = Db::insert('conversations', [
            'type'            => 'direct',
            'created_by'      => $senderId,
            'owner_id'        => $senderId,
            'last_activity_at' => $now,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        foreach ([$senderId, $receiverId] as $memberId) {
            Db::insert('conversation_members', [
                'conversation_id' => $conversationId,
                'user_id'         => $memberId,
                'role'            => 'member',
                'status'          => 'active',
                'joined_at'       => $now,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }

        return $conversationId;
    }

    /**
     * Write the chat message that accompanies a trade.
     *
     * The message always carries the permanent warning and the `report_scam`
     * flag so the client can render the "Report scam" button.
     */
    private static function writeMessage(
        int $conversationId,
        int $senderId,
        int $receiverId,
        int $tradeId,
        int $amountUnits,
        int $feeUnits,
        string $note,
        string $status
    ): int {
        $amount = WalletService::format($amountUnits, $senderId);
        $fee = WalletService::format($feeUnits, $senderId);

        $body = self::messageBody($status, $amount, $fee, $note);

        $meta = [
            'report_scam'      => true,
            'kind'             => self::MESSAGE_TYPE,
            'banner'           => self::WARNING,
            'warning'          => self::WARNING,
            'trade_request_id' => $tradeId,
            'status'           => $status,
            'sender_id'        => $senderId,
            'receiver_id'      => $receiverId,
            'amount_units'     => $amountUnits,
            'coins'            => $amount['coins'],
            'fee_units'        => $feeUnits,
        ];
        if ($note !== '') {
            $meta['note'] = mb_substr($note, 0, 255);
        }

        $now = Db::now();
        $messageId = Db::insert('messages', [
            'conversation_id' => $conversationId,
            'sender_id'       => $senderId,
            'type'            => self::MESSAGE_TYPE,
            'body'            => $body,
            'meta'            => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_pinned'       => 0,
            'created_at'      => $now,
        ]);

        Db::update('conversations', [
            'last_message_id'  => $messageId,
            'last_activity_at' => $now,
            'updated_at'       => $now,
        ], '`id` = ?', [$conversationId]);

        return $messageId;
    }

    /**
     * The text of a coin transfer message. The warning is part of every one
     * of them - it may never be removed.
     */
    private static function messageBody(string $status, array $amount, array $fee, string $note): string
    {
        $coins = $amount['coins_text'];
        $lines = [];

        if ($status === self::STATUS_PENDING) {
            $lines[] = 'Coin transfer request: ' . $amount['units'] . ' units (' . $coins . ' coins)';
        } elseif ($status === self::STATUS_COMPLETED) {
            $lines[] = 'Coin transfer completed: ' . $amount['units'] . ' units (' . $coins . ' coins) were sent';
        } else {
            $lines[] = 'Coin transfer declined: ' . $amount['units'] . ' units (' . $coins . ' coins)';
        }

        if ($fee['units'] > 0 && $status !== self::STATUS_DECLINED) {
            $lines[] = 'Transfer fee: ' . $fee['units'] . ' units (' . $fee['coins_text'] . ' coins)';
        }
        if ($note !== '') {
            $lines[] = 'Note: ' . $note;
        }
        $lines[] = self::WARNING;

        return implode("\n", $lines);
    }

    /** Pin the request message and the confirmation of one trade. */
    private static function pinMessages(int $tradeId, ?int $messageId): void
    {
        $trade = Db::one('SELECT `message_id` FROM `trade_requests` WHERE `id` = ? LIMIT 1', [$tradeId]);
        $ids = [];
        if ($trade !== null && $trade['message_id'] !== null) {
            $ids[] = (int) $trade['message_id'];
        }
        if ($messageId !== null) {
            $ids[] = $messageId;
        }
        foreach (array_unique($ids) as $id) {
            Db::update('messages', ['is_pinned' => 1], '`id` = ?', [$id]);
        }
    }

    /**
     * Shape a trade request for the API.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row, ?int $messageId = null): array
    {
        $amountUnits = (int) ($row['amount_units'] ?? 0);
        $feeUnits = (int) ($row['fee_units'] ?? 0);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'sender_id' => (int) ($row['sender_id'] ?? 0),
            'receiver_id' => (int) ($row['receiver_id'] ?? 0),
            'amount_units' => $amountUnits,
            'fee_units' => $feeUnits,
            'amount' => WalletService::format($amountUnits),
            'fee' => WalletService::format($feeUnits),
            'status' => (string) ($row['status'] ?? self::STATUS_PENDING),
            'note' => $row['note'] ?? null,
            'conversation_id' => $row['conversation_id'] === null ? null : (int) $row['conversation_id'],
            'message_id' => $messageId ?? ($row['message_id'] === null ? null : (int) $row['message_id']),
            'warning' => self::WARNING,
            'report_scam' => true,
            'created_at' => $row['created_at'] ?? null,
            'responded_at' => $row['responded_at'] ?? null,
            'completed_at' => $row['completed_at'] ?? null,
        ];
    }
}
