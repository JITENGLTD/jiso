<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Domain\Wallet\CreatorEarnings;
use App\Domain\Wallet\AccountingService;
use App\Domain\Wallet\BankPaymentService;
use App\Domain\Wallet\PaymentService;
use App\Domain\Wallet\TipService;
use App\Domain\Wallet\TransferService;
use App\Domain\Wallet\WalletService;
use App\Domain\Wallet\WithdrawalService;

/**
 * Wallet endpoints.
 *
 * Every amount that leaves this controller is expressed in units; the
 * controller adds the coin representation for the client.
 */
final class WalletController extends Controller
{
    /**
     * GET /api/v1/wallet - the balance of the caller.
     */
    public function show(Request $request): array
    {
        $userId = $this->userId();
        return WalletService::summary($userId);
    }

    /**
     * GET /api/v1/wallet/transactions - the ledger history of the caller.
     */
    public function transactions(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $page = WalletService::transactions($userId, $limit, $offset);
        return $this->collection($page['items'], $page['total'], $limit, $offset);
    }

    /**
     * GET /api/v1/wallet/packages - the coin packages on sale.
     */
    public function packages(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $page = PaymentService::packages($limit, $offset);
        return $this->collection($page['items'], $page['total'], $limit, $offset, [
            'currency' => WalletService::coinName($userId),
            'subunits' => WalletService::subunits($userId),
        ]);
    }

    /**
     * POST /api/v1/wallet/payments - start a coin purchase.
     */
    public function createPayment(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'package_id'      => 'required|int|min:1',
            'idempotency_key' => 'nullable|string|max:120',
            // How the member wants to pay: paystack, stripe or bank.
            'provider'        => 'nullable|string|max:32',
        ]);

        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey === '') {
            // A key is required for a safe retry, so we derive a stable one
            // from the request when the client does not send it.
            $idempotencyKey = 'pkg' . (int) $data['package_id'] . ':' . hash('sha256', $userId . '|' . $request->ip());
        }

        $payment = PaymentService::createPayment(
            $userId,
            (int) $data['package_id'],
            $idempotencyKey,
            trim((string) ($data['provider'] ?? ''))
        );

        return [
            'payment' => $payment,
            'balance' => WalletService::summary($userId),
        ];
    }

    /**
     * GET /api/v1/wallet/payments/{id} - the status of one payment.
     */
    public function payment(Request $request, array $params): array
    {
        $userId = $this->userId();
        $paymentId = (int) ($params['id'] ?? 0);
        if ($paymentId <= 0) {
            throw HttpException::notFound('That payment does not exist.');
        }
        return ['payment' => PaymentService::payment($userId, $paymentId)];
    }

    /**
     * POST /api/v1/wallet/webhooks/{provider} - the gateway callback.
     *
     * The raw body is signed by the gateway, so it is read verbatim and never
     * re-encoded before the signature is checked.
     */
    public function webhook(Request $request, array $params): array
    {
        $provider = (string) ($params['provider'] ?? '');
        $raw = $this->rawBody($request);
        $signature = $this->signature($request);

        return PaymentService::handleWebhook($provider, $raw, $signature);
    }

    /**
     * GET /api/v1/wallet/payment-methods - how the member can pay.
     *
     * The list holds the gateways that are set up on this server and the
     * account to pay into when the member chooses a bank transfer.
     */
    public function paymentMethods(Request $request): array
    {
        $methods = [];
        foreach (PaymentService::availableProviders() as $provider) {
            $methods[] = $provider;
        }

        return [
            'methods' => $methods,
            'bank_account' => BankPaymentService::account(),
            'bank_ready'   => BankPaymentService::isReady(),
            'paystack_public_key' => PaymentService::paystackPublicKey(),
            'stripe_public_key'   => PaymentService::stripePublicKey(),
            'currency'     => strtoupper((string) (Settings::settingString('business.currency', null, 'NGN') ?: 'NGN')),
            'subunits'     => Settings::settingInt('business.currency_subunits', null, 100),
        ];
    }

    /**
     * POST /api/v1/wallet/payment-requests - the member sends the proof of a
     * bank transfer.
     */
    public function createPaymentRequest(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'package_id'  => 'required|int|min:1',
            'reference'   => 'required|string|max:120',
            'bank'        => 'nullable|string|max:80',
            'account_name'=> 'nullable|string|max:120',
            'account_number' => 'nullable|string|max:40',
            'paid_at'     => 'nullable|string|max:40',
            'amount_minor'=> 'nullable|int|min:0',
            'note'        => 'nullable|string|max:500',
            'evidence_media_id' => 'required|int|min:1',
        ]);

        $request_ = BankPaymentService::create(
            $userId,
            (int) $data['package_id'],
            $data,
            (int) $data['evidence_media_id']
        );

        return ['payment_request' => $request_, '_status' => 201];
    }

    /**
     * GET /api/v1/wallet/payment-requests - the requests of the member.
     */
    public function paymentRequests(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 20, 100);

        $result = BankPaymentService::forUser($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/wallet/payment-requests/{id}/resubmit - send the proof
     * again after the administrator refused it.
     */
    public function resubmitPaymentRequest(Request $request, array $params): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'reference'   => 'nullable|string|max:120',
            'bank'        => 'nullable|string|max:80',
            'account_name'=> 'nullable|string|max:120',
            'account_number' => 'nullable|string|max:40',
            'paid_at'     => 'nullable|string|max:40',
            'note'        => 'nullable|string|max:500',
            'evidence_media_id' => 'required|int|min:1',
        ]);

        $result = BankPaymentService::resubmit(
            (int) ($params['id'] ?? 0),
            $userId,
            $data,
            (int) $data['evidence_media_id']
        );

        return ['payment_request' => $result];
    }

    /**
     * POST /api/v1/wallet/withdrawals - ask for a payout.
     */
    public function createWithdrawal(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'amount_units' => 'required|int|min:1',
            'method'       => 'required|string|max:32',
            'details'      => 'nullable|array',
        ]);

        $details = $data['details'] ?? [];
        if (!is_array($details)) {
            $details = [];
        }

        $withdrawal = WithdrawalService::request(
            $userId,
            (int) $data['amount_units'],
            (string) $data['method'],
            $details
        );

        return [
            'withdrawal' => $withdrawal,
            'balance' => WalletService::summary($userId),
        ];
    }

    /**
     * GET /api/v1/wallet/withdrawals - the payout history of the caller.
     */
    public function withdrawals(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $page = WithdrawalService::history($userId, $limit, $offset);
        return $this->collection($page['items'], $page['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/wallet/transfers - ask another user for a coin trade.
     */
    public function createTransfer(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'receiver_id'     => 'required|int|min:1',
            'amount_units'    => 'required|int|min:1',
            'note'            => 'nullable|string|max:255',
            'conversation_id' => 'nullable|int|min:1',
        ]);

        $transfer = TransferService::request(
            $userId,
            (int) $data['receiver_id'],
            (int) $data['amount_units'],
            trim((string) ($data['note'] ?? '')),
            isset($data['conversation_id']) && (int) $data['conversation_id'] > 0 ? (int) $data['conversation_id'] : null
        );

        return [
            'transfer' => $transfer,
            'balance' => WalletService::summary($userId),
        ];
    }

    /**
     * POST /api/v1/wallet/transfers/{id}/respond - accept or decline a trade.
     */
    public function respondTransfer(Request $request, array $params): array
    {
        $userId = $this->userId();
        $tradeId = (int) ($params['id'] ?? 0);
        if ($tradeId <= 0) {
            throw HttpException::notFound('That trade request does not exist.');
        }

        $data = $this->validate($request, [
            'action' => 'required|string|in:accept,decline',
            'pin'    => 'nullable|bool',
        ]);

        $pin = filter_var($data['pin'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $transfer = TransferService::respond($userId, $tradeId, (string) $data['action'], (bool) ($pin ?? false));

        return [
            'transfer' => $transfer,
            'balance' => WalletService::summary($userId),
        ];
    }

    /**
     * GET /api/v1/wallet/transfers - the trade requests of the caller.
     */
    public function transfers(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $page = TransferService::history($userId, $limit, $offset);
        return $this->collection($page['items'], $page['total'], $limit, $offset);
    }

    /**
     * POST /api/v1/wallet/tips - send a tip to a creator.
     */
    public function tip(Request $request): array
    {
        $userId = $this->userId();

        $data = $this->validate($request, [
            'creator_id'   => 'required|int|min:1',
            'amount_units' => 'required|int|min:1',
            'note'         => 'nullable|string|max:255',
            // What the tip is for: a message, a post, a status or a group.
            'context_type' => 'nullable|string|in:message,post,status,group',
            'context_id'   => 'nullable|int|min:1',
        ]);

        return TipService::send(
            $userId,
            (int) $data['creator_id'],
            (int) $data['amount_units'],
            trim((string) ($data['note'] ?? '')),
            [
                'type' => (string) ($data['context_type'] ?? ''),
                'id'   => (int) ($data['context_id'] ?? 0),
            ]
        );
    }

    /**
     * GET /api/v1/wallet/statement - every movement of the wallet, in words.
     *
     * The statement says what caused every movement, what the fee was, who
     * the other side was and what the balance was afterwards.
     */
    public function statement(Request $request): array
    {
        $userId = $this->userId();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);

        $result = AccountingService::statement($userId, $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    /**
     * GET /api/v1/wallet/dashboard - spending and earning of the last 30 days.
     */
    public function dashboard(Request $request): array
    {
        $userId = $this->userId();
        $days = $request->intQuery('days', 30);

        $dashboard = WalletService::dashboard($userId, $days);
        $dashboard['earnings'] = CreatorEarnings::summary($userId);
        return $dashboard;
    }

    /* ------------------------------------------------------------------ */
    /* Internals                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The raw request body.
     *
     * The gateway signs the exact bytes it sent, so the body must not be
     * re-encoded before the signature is verified.
     */
    private function rawBody(Request $request): string
    {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }
        $body = $request->all();
        return $body === [] ? '' : (string) json_encode($body);
    }

    /** The signature the gateway sent, whichever header it used. */
    private function signature(Request $request): ?string
    {
        foreach (PaymentService::SIGNATURE_HEADERS as $header) {
            $value = $request->header($header);
            if ($value !== null && trim($value) !== '') {
                return $value;
            }
        }
        return null;
    }
}
