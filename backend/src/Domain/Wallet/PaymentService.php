<?php
declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Core\Audit;
use App\Core\Config;
use App\Core\Db;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Str;

/**
 * Coin purchases: the payment provider abstraction and the gateway callback.
 *
 * A purchase is a two step process:
 *
 *   1. POST /wallet/payments creates a *pending* payment row and asks the
 *      configured provider for a checkout reference.
 *   2. The provider calls POST /wallet/webhooks/{provider}. The callback is
 *      only trusted when its HMAC signature matches the raw payload, and the
 *      coins are credited exactly once - a replayed callback is a no-op.
 *
 * Idempotency is enforced on two levels:
 *   - `payments.idempotency_key` is unique, so the same key can never create a
 *     second payment row.
 *   - the credit is claimed with a conditional UPDATE (status pending -> paid)
 *     inside the same transaction as the ledger entry, so neither a replayed
 *     webhook nor a second callback can mint the coins twice.
 */
final class PaymentService
{
    public const PROVIDER_MOCK = 'mock';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';

    /** Header names a gateway may use to carry the signature. */
    public const SIGNATURE_HEADERS = ['x-signature', 'x-webhook-signature', 'x-paystack-signature'];

    /** How many characters of the raw payload we keep for the audit trail. */
    private const RAW_PAYLOAD_LIMIT = 4000;

    /* ------------------------------------------------------------------ */
    /* Providers                                                            */
    /* ------------------------------------------------------------------ */

    /** The provider that is currently configured. */
    public static function provider(): string
    {
        $provider = strtolower(trim(Config::str('PAYMENT_PROVIDER', self::PROVIDER_MOCK)));
        return $provider !== '' ? $provider : self::PROVIDER_MOCK;
    }

    /** True when the given provider name is supported. */
    public static function providerExists(string $provider): bool
    {
        return array_key_exists(strtolower($provider), self::providers());
    }

    /**
     * The provider adapters.
     *
     * Every adapter knows how to (a) issue a checkout reference for a pending
     * payment and (b) verify the signature of its callback. Adding a real
     * gateway is a matter of adding one entry here.
     *
     * @return array<string,array{label:string,checkout:callable,verify:callable}>
     */
    private static function providers(): array
    {
        return [
            self::PROVIDER_MOCK => [
                'label'    => 'Mock gateway',
                'checkout' => [self::class, 'mockCheckout'],
                'verify'   => [self::class, 'verifyHmac'],
            ],
            'paystack' => [
                'label'    => 'Paystack',
                'checkout' => [self::class, 'paystackCheckout'],
                'verify'   => [self::class, 'verifyPaystack'],
            ],
            'stripe' => [
                'label'    => 'Stripe',
                'checkout' => [self::class, 'stripeCheckout'],
                'verify'   => [self::class, 'verifyStripe'],
            ],
            'bank' => [
                'label'    => 'Bank transfer',
                'checkout' => [self::class, 'bankCheckout'],
                'verify'   => [self::class, 'verifyHmac'],
            ],
            'flutterwave' => [
                'label'    => 'Flutterwave',
                'checkout' => [self::class, 'mockCheckout'],
                'verify'   => [self::class, 'verifyHmac'],
            ],
        ];
    }

    /**
     * True when the server takes real money.
     *
     * The mock provider never charges anybody, so it must never be able to
     * credit a coin on a server that takes money.
     */
    public static function isProduction(): bool
    {
        return strtolower(trim((string) Config::str('APP_ENV', 'production'))) === 'production';
    }

    /**
     * The providers a member may pay with.
     *
     * @return array<int,array{key:string,label:string,configured:bool}>
     */
    public static function availableProviders(): array
    {
        $out = [];
        foreach (self::providers() as $key => $provider) {
            if ($key === self::PROVIDER_MOCK || $key === 'flutterwave') {
                continue;
            }
            $out[] = [
                'key'        => $key,
                'label'      => (string) $provider['label'],
                'configured' => self::providerIsConfigured($key),
            ];
        }
        return $out;
    }

    /**
     * True when a provider has everything it needs to work.
     */
    public static function providerIsConfigured(string $provider): bool
    {
        $provider = strtolower(trim($provider));
        if ($provider === 'bank') {
            $account = self::bankAccount();
            return $account['number'] !== '';
        }
        if ($provider === 'paystack') {
            return self::paystackSecret() !== '';
        }
        if ($provider === 'stripe') {
            return self::stripeSecret() !== '';
        }
        return false;
    }

    /* ------------------------------------------------------------------ */
    /* The keys of the gateways                                             */
    /* ------------------------------------------------------------------ */

    /** The secret key of Paystack. */
    private static function paystackSecret(): string
    {
        return trim((string) Config::str('PAYSTACK_SECRET_KEY', ''));
    }

    /** The public key of Paystack (the client needs it to open the checkout). */
    public static function paystackPublicKey(): string
    {
        return trim((string) Config::str('PAYSTACK_PUBLIC_KEY', ''));
    }

    /** The secret key of Stripe. */
    private static function stripeSecret(): string
    {
        return trim((string) Config::str('STRIPE_SECRET_KEY', ''));
    }

    /** The publishable key of Stripe (the client needs it to open the checkout). */
    public static function stripePublicKey(): string
    {
        return trim((string) Config::str('STRIPE_PUBLISHABLE_KEY', ''));
    }

    /** The secret of the Stripe webhook, when it is set. */
    private static function stripeWebhookSecret(): string
    {
        return trim((string) Config::str('STRIPE_WEBHOOK_SECRET', ''));
    }

    /**
     * The account the members pay into.
     *
     * @return array{name:string,bank:string,number:string,instructions:string}
     */
    public static function bankAccount(): array
    {
        return [
            'name'         => trim((string) Config::str('PAYMENTS_BANK_ACCOUNT_NAME', '')),
            'bank'         => trim((string) Config::str('PAYMENTS_BANK_NAME', '')),
            'number'       => trim((string) Config::str('PAYMENTS_BANK_ACCOUNT_NUMBER', '')),
            'instructions' => trim((string) Config::str('PAYMENTS_BANK_INSTRUCTIONS', '')),
        ];
    }

    /**
     * The shared secret used to sign and verify callbacks.
     *
     * A callback is never accepted unsigned: when no secret is configured we
     * derive a stable development secret from the application key instead of
     * skipping the check.
     */
    public static function secret(string $provider): string
    {
        $specific = Config::str('PAYMENT_SECRET_' . strtoupper($provider), '');
        if ($specific !== '') {
            return $specific;
        }
        $secret = Config::str('PAYMENT_SECRET', '');
        if ($secret !== '') {
            return $secret;
        }
        if (Config::str('APP_ENV', 'production') !== 'production') {
            return hash('sha256', 'jiso.payment.secret:' . Config::str('APP_KEY', 'change-me'));
        }
        throw HttpException::internal('The payment gateway secret is not configured.');
    }

    /** Sign a raw payload with the provider secret. */
    public static function sign(string $rawPayload, string $provider): string
    {
        return hash_hmac('sha256', $rawPayload, self::secret($provider));
    }

    /**
     * Verify the HMAC of a raw payload in constant time.
     */
    public static function verifyHmac(string $rawPayload, string $signature, string $provider): bool
    {
        if ($signature === '') {
            return false;
        }
        $expected = self::sign($rawPayload, $provider);
        $provided = ltrim(trim($signature), '=');
        if (str_starts_with(strtolower($provided), 'sha256=')) {
            $provided = substr($provided, 7);
        }
        return hash_equals($expected, strtolower($provided));
    }

    /* ------------------------------------------------------------------ */
    /* Coin packages                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * The active coin packages.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function packages(int $limit = 50, int $offset = 0): array
    {
        $total = (int) Db::val('SELECT COUNT(*) FROM `coin_packages` WHERE `is_active` = 1', [], 0);
        $rows = Db::all(
            'SELECT * FROM `coin_packages` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC LIMIT ? OFFSET ?',
            [$limit, $offset]
        );

        $out = [];
        foreach ($rows as $row) {
            $coins = (int) $row['coins'];
            $bonus = (int) $row['bonus_coins'];
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'coins' => $coins,
                'bonus_coins' => $bonus,
                'total_coins' => $coins + $bonus,
                'price_minor' => (int) $row['price_minor'],
                'currency' => (string) $row['currency'],
                'is_popular' => (int) $row['is_popular'] === 1,
                'total_units' => ($coins + $bonus) * WalletService::subunits(),
            ];
        }
        return ['items' => $out, 'total' => $total];
    }

    /* ------------------------------------------------------------------ */
    /* Creating a payment                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Create (or re-use) a pending payment for a coin package.
     *
     * The member chooses how they pay: a card through Paystack or Stripe, or
     * a bank transfer that an administrator confirms.
     *
     * @return array<string,mixed>
     */
    public static function createPayment(int $userId, int $packageId, string $idempotencyKey, string $provider = ''): array
    {
        $package = Db::one(
            'SELECT * FROM `coin_packages` WHERE `id` = ? AND `is_active` = 1 LIMIT 1',
            [$packageId]
        );
        if ($package === null) {
            throw HttpException::notFound('That coin package is not available.');
        }

        // The same idempotency key always returns the same payment.
        if ($idempotencyKey !== '') {
            $existing = Db::one(
                'SELECT * FROM `payments` WHERE `idempotency_key` = ? LIMIT 1',
                [$idempotencyKey]
            );
            if ($existing !== null) {
                if ((int) $existing['user_id'] !== $userId) {
                    throw HttpException::conflict('That idempotency key is already in use.');
                }
                return self::present($existing, true);
            }
        }

        $provider = strtolower(trim($provider));
        if ($provider === '') {
            $provider = self::provider();
        }
        if (!self::providerExists($provider)) {
            throw HttpException::validation(['provider' => 'Choose one of the payment methods we offer.']);
        }
        if ($provider === self::PROVIDER_MOCK && self::isProduction()) {
            // The mock provider never charges anybody, so it must never be
            // able to credit a coin on a server that takes money.
            throw HttpException::serviceUnavailable('That payment method is not set up on this server yet.');
        }
        if ($provider !== self::PROVIDER_MOCK && !self::providerIsConfigured($provider)) {
            throw HttpException::serviceUnavailable('That payment method is not set up on this server yet.');
        }

        $coins = (int) $package['coins'] + (int) $package['bonus_coins'];
        if ($coins <= 0) {
            throw HttpException::badRequest('That coin package does not contain any coins.');
        }

        $now = Db::now();
        $paymentId = Db::insert('payments', [
            'user_id'         => $userId,
            'provider'        => $provider,
            'provider_reference' => null,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            'package_id'      => (int) $package['id'],
            'coins'           => $coins,
            'amount_minor'    => (int) $package['price_minor'],
            'currency'        => (string) $package['currency'],
            'status'          => self::STATUS_PENDING,
            'raw_payload'     => null,
            'paid_at'         => null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        $payment = Db::one('SELECT * FROM `payments` WHERE `id` = ? LIMIT 1', [$paymentId]);
        if ($payment === null) {
            throw HttpException::internal('The payment could not be created.');
        }

        $checkout = self::checkout($payment, $package);
        Db::update('payments', [
            'provider_reference' => $checkout['reference'],
            'updated_at'         => $now,
        ], '`id` = ?', [$paymentId]);

        $payment['provider_reference'] = $checkout['reference'];
        return self::present($payment, true, $checkout);
    }

    /**
     * Ask the provider for a checkout.
     *
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    private static function checkout(array $payment, array $package): array
    {
        $provider = (string) $payment['provider'];
        $providers = self::providers();
        $adapter = $providers[strtolower($provider)] ?? $providers[self::PROVIDER_MOCK];

        /** @var array<string,mixed> $checkout */
        $checkout = ($adapter['checkout'])($payment, $package);
        return $checkout;
    }

    /**
     * The mock gateway: it issues a reference and describes the callback it
     * would deliver, including a valid signature so the flow can be tested
     * end to end without a real payment provider.
     *
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    private static function mockCheckout(array $payment, array $package): array
    {
        $provider = (string) $payment['provider'];

        // Re-use the reference that was issued with the payment so a replayed
        // idempotency key always points at the same checkout.
        $reference = (string) ($payment['provider_reference'] ?? '');
        if ($reference === '') {
            $reference = $provider . '_' . Str::hex(10);
        }

        $payload = [
            'event'             => 'payment.succeeded',
            'provider'          => $provider,
            'provider_reference' => $reference,
            'idempotency_key'  => $payment['idempotency_key'],
            'status'            => 'paid',
            'amount_minor'      => (int) $payment['amount_minor'],
            'currency'          => (string) $payment['currency'],
            'coins'             => (int) $payment['coins'],
            'paid_at'           => gmdate('c'),
        ];

        $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = self::sign($raw, $provider);

        $checkout = [
            'provider'     => $provider,
            'reference'    => $reference,
            'url'          => null,
            'package_id'   => (int) ($package['id'] ?? 0),
            'package_name' => (string) ($package['name'] ?? ''),
            'amount_minor' => (int) $payment['amount_minor'],
            'currency'     => (string) $payment['currency'],
            'coins'        => (int) $payment['coins'],
            'instructions' => 'Complete the payment with the gateway, then the callback is posted to /api/v1/wallet/webhooks/'
                . $provider . '.',
        ];

        // The simulation is a development helper and must never leak in
        // production, where it would allow free coins.
        if (!self::isProduction()) {
            $checkout['simulation'] = [
                'url'       => '/api/v1/wallet/webhooks/' . $provider,
                'method'    => 'POST',
                'raw'       => $raw,
                'payload'   => $payload,
                'signature' => $signature,
                'headers'   => [
                    'Content-Type'  => 'application/json',
                    'X-Signature'   => $signature,
                ],
            ];
        }

        return $checkout;
    }

    /* ------------------------------------------------------------------ */
    /* The real gateways                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Open a Paystack checkout.
     *
     * Paystack takes the amount in kobo, so the price of the package is
     * handed over untouched. The reference of the payment is the one the
     * platform already issued, so a callback can always be matched.
     *
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    private static function paystackCheckout(array $payment, array $package): array
    {
        $secret = self::paystackSecret();
        if ($secret === '') {
            throw HttpException::serviceUnavailable('Paystack is not configured on this server.');
        }

        $reference = (string) ($payment['provider_reference'] ?? '');
        if ($reference === '') {
            $reference = 'jiso_' . Str::hex(10);
        }

        $email = (string) (Db::val('SELECT `email` FROM `users` WHERE `id` = ? LIMIT 1', [(int) $payment['user_id']], '') ?? '');
        $appUrl = rtrim((string) Config::str('APP_URL', ''), '/');

        $response = Http::json('POST', 'https://api.paystack.co/transaction/initialize', [
            'email'        => $email,
            'amount'       => (int) $payment['amount_minor'],
            'currency'     => strtoupper((string) $payment['currency']) ?: 'NGN',
            'reference'    => $reference,
            'callback_url' => $appUrl . '/wallet?paid=1',
            'metadata'     => [
                'payment_id' => (int) $payment['id'],
                'user_id'    => (int) $payment['user_id'],
                'coins'      => (int) $payment['coins'],
            ],
        ], ['Authorization' => 'Bearer ' . $secret]);

        if (!$response['ok']) {
            $message = (string) ($response['body']['message'] ?? $response['error']);
            Logger::warning('Paystack checkout failed', [
                'payment_id' => (int) $payment['id'],
                'http_code'  => $response['status'],
                'message'    => $message,
            ]);
            throw HttpException::serviceUnavailable('Paystack could not be reached. Please try again in a moment.');
        }

        $data = $response['body']['data'] ?? [];
        $reference = (string) ($data['reference'] ?? $reference);

        return [
            'provider'     => 'paystack',
            'reference'    => $reference,
            'url'          => (string) ($data['authorization_url'] ?? ''),
            'public_key'   => self::paystackPublicKey(),
            'package_id'   => (int) ($package['id'] ?? 0),
            'package_name' => (string) ($package['name'] ?? ''),
            'amount_minor' => (int) $payment['amount_minor'],
            'currency'     => strtoupper((string) $payment['currency']) ?: 'NGN',
            'coins'        => (int) $payment['coins'],
            'instructions' => 'Pay with your card or your bank. The coins are on your account as soon as Paystack confirms the payment.',
        ];
    }

    /**
     * Open a Stripe checkout.
     *
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    private static function stripeCheckout(array $payment, array $package): array
    {
        $secret = self::stripeSecret();
        if ($secret === '') {
            throw HttpException::serviceUnavailable('Stripe is not configured on this server.');
        }

        $appUrl = rtrim((string) Config::str('APP_URL', ''), '/');
        $currency = strtolower((string) $payment['currency']) ?: 'ngn';

        $response = Http::form('POST', 'https://api.stripe.com/v1/checkout/sessions', [
            'mode'                                        => 'payment',
            'success_url'                                 => $appUrl . '/wallet?paid=1',
            'cancel_url'                                  => $appUrl . '/wallet?paid=0',
            'client_reference_id'                         => (string) $payment['id'],
            'line_items[0][quantity]'                     => '1',
            'line_items[0][price_data][currency]'         => $currency,
            'line_items[0][price_data][unit_amount]'      => (string) (int) $payment['amount_minor'],
            'line_items[0][price_data][product_data][name]' => 'JiSo coins - ' . (string) ($package['name'] ?? ''),
            'metadata[payment_id]'                        => (string) $payment['id'],
            'metadata[user_id]'                           => (string) $payment['user_id'],
            'metadata[coins]'                             => (string) (int) $payment['coins'],
        ], ['Authorization' => 'Bearer ' . $secret]);

        if (!$response['ok']) {
            $message = (string) ($response['body']['error']['message'] ?? $response['error']);
            Logger::warning('Stripe checkout failed', [
                'payment_id' => (int) $payment['id'],
                'http_code'  => $response['status'],
                'message'    => $message,
            ]);
            throw HttpException::serviceUnavailable('Stripe could not be reached. Please try again in a moment.');
        }

        return [
            'provider'     => 'stripe',
            'reference'    => (string) ($response['body']['id'] ?? ''),
            'url'          => (string) ($response['body']['url'] ?? ''),
            'public_key'   => self::stripePublicKey(),
            'package_id'   => (int) ($package['id'] ?? 0),
            'package_name' => (string) ($package['name'] ?? ''),
            'amount_minor' => (int) $payment['amount_minor'],
            'currency'     => strtoupper((string) $payment['currency']) ?: 'NGN',
            'coins'        => (int) $payment['coins'],
            'instructions' => 'Pay with your card. The coins are on your account as soon as Stripe confirms the payment.',
        ];
    }

    /**
     * The bank transfer: no checkout, but the account to pay into.
     *
     * @param array<string,mixed> $payment
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    private static function bankCheckout(array $payment, array $package): array
    {
        $account = self::bankAccount();
        if ($account['number'] === '') {
            throw HttpException::serviceUnavailable('The bank account is not set on this server yet.');
        }

        $reference = (string) ($payment['provider_reference'] ?? '');
        if ($reference === '') {
            $reference = 'jiso_' . Str::hex(10);
        }

        return [
            'provider'     => 'bank',
            'reference'    => $reference,
            'url'          => null,
            'package_id'   => (int) ($package['id'] ?? 0),
            'package_name' => (string) ($package['name'] ?? ''),
            'amount_minor' => (int) $payment['amount_minor'],
            'currency'     => strtoupper((string) $payment['currency']) ?: 'NGN',
            'coins'        => (int) $payment['coins'],
            'account'      => $account,
            'instructions' => $account['instructions'] !== ''
                ? $account['instructions']
                : 'Pay into the account above, then send the transaction reference and the receipt. An administrator confirms the payment.',
        ];
    }

    /**
     * Verify the signature of a Paystack callback.
     *
     * Paystack signs the raw body with HMAC-SHA512 and the secret key.
     */
    public static function verifyPaystack(string $rawPayload, string $signature, string $provider): bool
    {
        $secret = self::paystackSecret();
        if ($secret === '' || $signature === '') {
            return false;
        }
        $expected = hash_hmac('sha512', $rawPayload, $secret);
        $provided = trim($signature);
        if (str_starts_with(strtolower($provided), 'sha512=')) {
            $provided = substr($provided, 7);
        }
        return hash_equals($expected, $provided);
    }

    /**
     * Verify the signature of a Stripe callback.
     *
     * The header carries the moment the callback was signed (t) and one or
     * more signatures (v1). The signature is the HMAC-SHA256 of the moment
     * and the raw body, with the secret of the webhook.
     */
    public static function verifyStripe(string $rawPayload, string $signature, string $provider): bool
    {
        $secret = self::stripeWebhookSecret();
        if ($secret === '' || $signature === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signature) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 't=')) {
                $timestamp = substr($part, 2);
            } elseif (str_starts_with($part, 'v1=')) {
                $signatures[] = substr($part, 3);
            }
        }
        if ($timestamp === null || $signatures === []) {
            return false;
        }

        // A callback that is older than five minutes is not accepted: it is
        // a replay of an old payment.
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawPayload, $secret);
        foreach ($signatures as $provided) {
            if (hash_equals($expected, $provided)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read a callback of any provider.
     *
     * @param array<string,mixed> $data
     * @return array{status:string,provider_reference:string,idempotency_key:string,payment_id:?int,amount_minor:int,currency:string,fee_minor:int}
     */
    private static function normaliseCallback(string $provider, array $data): array
    {
        $out = [
            'status'            => '',
            'provider_reference'=> '',
            'idempotency_key'   => '',
            'payment_id'        => null,
            'amount_minor'      => 0,
            'currency'          => '',
            'fee_minor'         => 0,
        ];

        if ($provider === 'paystack') {
            $event = (string) ($data['event'] ?? '');
            $inner = is_array($data['data'] ?? null) ? $data['data'] : [];
            $out['status'] = $event === 'charge.success' ? 'paid' : $event;
            $out['provider_reference'] = (string) ($inner['reference'] ?? '');
            $out['amount_minor'] = (int) ($inner['amount'] ?? 0);
            $out['currency'] = strtoupper((string) ($inner['currency'] ?? ''));
            $out['fee_minor'] = (int) ($inner['fees'] ?? $inner['fees_vat'] ?? 0);
            $metadata = is_array($inner['metadata'] ?? null) ? $inner['metadata'] : [];
            $out['payment_id'] = isset($metadata['payment_id']) ? (int) $metadata['payment_id'] : null;
            $out['idempotency_key'] = (string) ($metadata['idempotency_key'] ?? '');
            return $out;
        }

        if ($provider === 'stripe') {
            $type = (string) ($data['type'] ?? '');
            $inner = is_array($data['data']['object'] ?? null) ? $data['data']['object'] : [];
            $paid = $type === 'checkout.session.completed' && (string) ($inner['payment_status'] ?? '') === 'paid';
            $out['status'] = $paid ? 'paid' : $type;
            $out['provider_reference'] = (string) ($inner['id'] ?? '');
            $out['amount_minor'] = (int) ($inner['amount_total'] ?? 0);
            $out['currency'] = strtoupper((string) ($inner['currency'] ?? ''));
            $metadata = is_array($inner['metadata'] ?? null) ? $inner['metadata'] : [];
            $out['payment_id'] = isset($metadata['payment_id']) ? (int) $metadata['payment_id'] : null;
            $out['idempotency_key'] = (string) ($metadata['idempotency_key'] ?? '');
            return $out;
        }

        $out['status'] = strtolower(trim((string) ($data['status'] ?? ($data['event'] ?? ''))));
        $out['provider_reference'] = (string) ($data['provider_reference'] ?? '');
        $out['idempotency_key'] = (string) ($data['idempotency_key'] ?? '');
        $out['amount_minor'] = (int) ($data['amount_minor'] ?? 0);
        $out['currency'] = strtoupper((string) ($data['currency'] ?? ''));
        $out['fee_minor'] = (int) ($data['fee_minor'] ?? 0);
        $out['payment_id'] = isset($data['payment_id']) ? (int) $data['payment_id'] : null;
        return $out;
    }

    /**
     * A single payment, owned by the caller (administrators may read any).
     *
     * @return array<string,mixed>
     */
    public static function payment(int $userId, int $paymentId, bool $isAdmin = false): array
    {
        $payment = Db::one('SELECT * FROM `payments` WHERE `id` = ? LIMIT 1', [$paymentId]);
        if ($payment === null) {
            throw HttpException::notFound('That payment does not exist.');
        }
        if (!$isAdmin && (int) $payment['user_id'] !== $userId) {
            throw HttpException::notFound('That payment does not exist.');
        }
        return self::present($payment, false);
    }

    /**
     * Shape a payment row for the API.
     *
     * @param array<string,mixed> $payment
     * @return array<string,mixed>
     */
    private static function present(array $payment, bool $withCheckout, array $checkout = []): array
    {
        $coins = (int) $payment['coins'];
        $units = $coins * WalletService::subunits((int) $payment['user_id']);

        $out = [
            'id' => (int) $payment['id'],
            'user_id' => (int) $payment['user_id'],
            'provider' => (string) $payment['provider'],
            'provider_reference' => $payment['provider_reference'] === null ? null : (string) $payment['provider_reference'],
            'idempotency_key' => $payment['idempotency_key'] === null ? null : (string) $payment['idempotency_key'],
            'package_id' => $payment['package_id'] === null ? null : (int) $payment['package_id'],
            'coins' => $coins,
            'units' => $units,
            'amount' => WalletService::format($units, (int) $payment['user_id']),
            'amount_minor' => (int) $payment['amount_minor'],
            'currency' => (string) $payment['currency'],
            'status' => (string) $payment['status'],
            'paid_at' => $payment['paid_at'],
            'created_at' => (string) $payment['created_at'],
            'updated_at' => (string) $payment['updated_at'],
        ];

        if ($withCheckout) {
            if ($checkout === []) {
                $package = $payment['package_id'] === null ? [] : (Db::one(
                    'SELECT * FROM `coin_packages` WHERE `id` = ? LIMIT 1',
                    [(int) $payment['package_id']]
                ) ?? []);
                $checkout = self::checkout($payment, $package);
            }
            $out['checkout'] = $checkout;
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The gateway callback                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Handle a gateway callback.
     *
     * The signature is verified against the *raw* payload before anything is
     * parsed, and the coins are credited at most once.
     *
     * @return array<string,mixed>
     */
    public static function handleWebhook(string $provider, string $rawPayload, ?string $signature): array
    {
        $provider = strtolower(trim($provider));
        if (!self::providerExists($provider)) {
            throw HttpException::notFound('Unknown payment provider.');
        }

        $providers = self::providers();
        $adapter = $providers[$provider];
        $valid = ($adapter['verify'])($rawPayload, (string) $signature, $provider);
        if (!$valid) {
            Audit::log('wallet.webhook.rejected', null, 'payment_provider', $provider, [
                'reason' => 'invalid_signature',
            ]);
            throw HttpException::forbidden('The webhook signature is invalid.', ['provider' => $provider]);
        }

        $data = json_decode($rawPayload, true);
        if (!is_array($data)) {
            throw HttpException::badRequest('The webhook payload is not valid JSON.');
        }

        // Every provider speaks its own language; the callback is read into
        // one shape before anything is done with it.
        $callback = self::normaliseCallback($provider, $data);
        $providerReference = $callback['provider_reference'];
        $idempotencyKey = $callback['idempotency_key'];
        $status = strtolower($callback['status']);

        $payment = null;
        if ($callback['payment_id'] !== null) {
            $payment = Db::one('SELECT * FROM `payments` WHERE `id` = ? LIMIT 1', [$callback['payment_id']]);
        }
        if ($payment === null && $providerReference !== '') {
            $payment = Db::one(
                'SELECT * FROM `payments` WHERE `provider` = ? AND `provider_reference` = ? LIMIT 1',
                [$provider, $providerReference]
            );
        }
        if ($payment === null && $idempotencyKey !== '') {
            $payment = Db::one(
                'SELECT * FROM `payments` WHERE `idempotency_key` = ? LIMIT 1',
                [$idempotencyKey]
            );
        }
        if ($payment === null) {
            Audit::log('wallet.webhook.orphan', null, 'payment_provider', $provider, [
                'provider_reference' => $providerReference,
            ]);
            throw HttpException::notFound('No payment matches that callback.');
        }

        $paymentId = (int) $payment['id'];
        $userId = (int) $payment['user_id'];

        $isPaid = in_array($status, ['paid', 'success', 'succeeded', 'payment.succeeded', 'charge.success'], true);
        if (!$isPaid) {
            Db::update('payments', [
                'status'      => self::STATUS_FAILED,
                'raw_payload' => mb_substr($rawPayload, 0, self::RAW_PAYLOAD_LIMIT),
                'updated_at'  => Db::now(),
            ], '`id` = ? AND `status` = ?', [$paymentId, self::STATUS_PENDING]);

            // A gateway that keeps failing to charge the same account is a
            // signal that something is wrong with it - the wallet is frozen
            // once too many of these pile up.
            $risk = WalletService::flagSuspicious($userId, 'payment_failed', [
                'payment_id' => $paymentId,
                'provider'   => $provider,
            ]);

            return [
                'payment_id' => $paymentId,
                'status'     => self::STATUS_FAILED,
                'credited'   => false,
                'duplicate'  => false,
                'frozen'     => $risk['frozen'],
                'balance'    => WalletService::summary($userId),
            ];
        }

        $units = (int) $payment['coins'] * WalletService::subunits($userId);
        $credited = false;

        // The claim (pending -> paid) and the credit happen in one
        // transaction: either the coins are minted and the payment is marked
        // as paid, or nothing changes at all.
        Db::transaction(static function () use ($paymentId, $userId, $units, $payment, $rawPayload, $callback, &$credited): void {
            $claimed = Db::update('payments', [
                'status'      => self::STATUS_PAID,
                'paid_at'     => Db::now(),
                'raw_payload' => mb_substr($rawPayload, 0, self::RAW_PAYLOAD_LIMIT),
                'updated_at'  => Db::now(),
            ], '`id` = ? AND `status` = ?', [$paymentId, self::STATUS_PENDING]);

            if ($claimed === 0) {
                return; // already processed - a replayed callback credits nothing
            }

            Ledger::credit(
                $userId,
                $units,
                WalletService::REFERENCE_PAYMENT,
                $paymentId,
                'Coin package #' . (int) $payment['package_id']
            );

            // The money that was paid is written down in the same books, so
            // the coins in circulation can be matched against the naira the
            // platform received.
            $amountMinor = (int) $payment['amount_minor'];
            $currency = strtoupper((string) $payment['currency']) ?: 'NGN';
            if ($amountMinor > 0) {
                Ledger::cashReceived(
                    $amountMinor,
                    $currency,
                    'payment.cash',
                    $paymentId,
                    'Coin package #' . (int) $payment['package_id'] . ' paid with ' . $payment['provider']
                );

                // What the platform kept of the payment: the amount minus the
                // fee of the gateway.
                $fee = max(0, (int) $callback['fee_minor']);
                Ledger::recordCommission(
                    '',
                    'payment.purchase',
                    WalletService::REFERENCE_PAYMENT,
                    $paymentId,
                    $amountMinor,
                    max(0, $amountMinor - $fee),
                    0,
                    0,
                    0.0,
                    $currency,
                    'Coin package #' . (int) $payment['package_id'] . ' paid with ' . $payment['provider']
                );
            }
            $credited = true;
        });

        Audit::log($credited ? 'wallet.payment.credited' : 'wallet.payment.duplicate', $userId, 'payment', $paymentId, [
            'provider' => $provider,
            'units'    => $units,
        ]);

        $fresh = Db::one('SELECT * FROM `payments` WHERE `id` = ? LIMIT 1', [$paymentId]) ?? $payment;

        return [
            'payment_id' => $paymentId,
            'status'     => (string) $fresh['status'],
            'credited'   => $credited,
            'duplicate'  => !$credited,
            'units'      => $units,
            'balance'    => WalletService::summary($userId),
        ];
    }
}
