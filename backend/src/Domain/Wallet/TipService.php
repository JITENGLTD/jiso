<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * Tips: a voluntary payment to a creator.
 *
 * A tip is a normal sale, so it uses the same commission rules as a premium
 * unlock (App\Domain\Wallet\Commissions) and the same ledger split.
 */
final class TipService
{
    /** The sale type used for the commission rules and the ledger reference. */
    public const SALE_TYPE = 'tip';

    /** The smallest tip anybody may send. */
    public const SETTING_MIN_TIP = 'wallet.min_tip_units';

    /**
     * Send a tip.
     *
     * @return array<string,mixed>
     */
    public static function send(int $senderId, int $creatorId, int $amountUnits, string $note = '', array $context = []): array
    {
        WalletService::assertSpendable($senderId);

        if ($senderId === $creatorId) {
            throw HttpException::validation(['creator_id' => 'You cannot tip yourself.']);
        }
        if ($amountUnits <= 0) {
            throw HttpException::validation(['amount_units' => 'Enter the amount you want to tip.']);
        }

        $min = Settings::settingInt(self::SETTING_MIN_TIP, $senderId, 0);
        if ($min > 0 && $amountUnits < $min) {
            throw HttpException::validation(
                ['amount_units' => 'The smallest tip is ' . $min . ' units.'],
                'That amount is below the minimum tip.'
            );
        }

        $creator = Db::one(
            'SELECT `id` FROM `users` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$creatorId]
        );
        if ($creator === null) {
            throw HttpException::notFound('That account does not exist.');
        }

        $balance = Ledger::balance($senderId);
        if ($balance < $amountUnits) {
            throw HttpException::badRequest('You do not have enough coins for this tip.', [
                'balance_units' => $balance,
                'required_units' => $amountUnits,
            ]);
        }

        // The tip says what it was for: the message or the post it belongs
        // to. Without it the money would float free of every cause.
        $contextType = strtolower(trim((string) ($context['type'] ?? '')));
        $contextId = (int) ($context['id'] ?? 0);
        $for = '';
        if ($contextId > 0 && in_array($contextType, ['message', 'post', 'status', 'group'], true)) {
            $for = ucfirst($contextType) . ' #' . $contextId;
        }

        $sale = Ledger::splitSale(
            $senderId,
            $creatorId,
            $amountUnits,
            self::SALE_TYPE,
            $contextId > 0 ? $contextId : null,
            trim(($note !== '' ? $note . ' - ' : '') . ($for !== '' ? $for : 'Tip'))
        );

        WalletService::recordReferralEarning($sale['txn_id'], $senderId, (int) $sale['referrer_units']);

        Audit::log('wallet.tip.sent', $senderId, 'user', $creatorId, [
            'units' => $amountUnits,
            'txn_id' => $sale['txn_id'],
        ]);

        return [
            'tip' => [
                'creator_id' => $creatorId,
                'amount_units' => $amountUnits,
                'amount' => WalletService::format($amountUnits, $senderId),
                'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'context_type' => $contextType !== '' ? $contextType : null,
                'context_id' => $contextId > 0 ? $contextId : null,
                'txn_id' => $sale['txn_id'],
            ],
            'sale' => $sale,
            'balance' => WalletService::summary($senderId),
            'creator_balance' => WalletService::summary($creatorId),
        ];
    }
}
