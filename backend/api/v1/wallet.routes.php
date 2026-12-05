<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\WalletController;

return function (Router $router): void {
    // --- Balance, history, dashboard -------------------------------------
    $router->get('/api/v1/wallet', [WalletController::class, 'show'], [
        'auth' => true,
        'features' => ['wallet.enabled'],
        'rate' => 'wallet',
    ]);
    $router->get('/api/v1/wallet/transactions', [WalletController::class, 'transactions'], [
        'auth' => true,
        'features' => ['wallet.enabled'],
        'rate' => 'wallet',
    ]);
    $router->get('/api/v1/wallet/dashboard', [WalletController::class, 'dashboard'], [
        'auth' => true,
        'features' => ['wallet.enabled'],
        'rate' => 'wallet',
    ]);
    // The statement of the wallet: every movement, its cause and its fee.
    $router->get('/api/v1/wallet/statement', [WalletController::class, 'statement'], [
        'auth' => true,
        'features' => ['wallet.enabled'],
        'rate' => 'wallet',
    ]);

    // --- Buying coins -----------------------------------------------------
    $router->get('/api/v1/wallet/packages', [WalletController::class, 'packages'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'wallet',
    ]);
    $router->post('/api/v1/wallet/payments', [WalletController::class, 'createPayment'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'payment',
    ]);
    $router->get('/api/v1/wallet/payments/{id}', [WalletController::class, 'payment'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'wallet',
    ]);

    // --- How to pay --------------------------------------------------------
    $router->get('/api/v1/wallet/payment-methods', [WalletController::class, 'paymentMethods'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'wallet',
    ]);

    // The bank transfer: the member sends the proof, the administrator
    // confirms or refuses it.
    $router->post('/api/v1/wallet/payment-requests', [WalletController::class, 'createPaymentRequest'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'payment',
    ]);
    $router->get('/api/v1/wallet/payment-requests', [WalletController::class, 'paymentRequests'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'wallet',
    ]);
    $router->post('/api/v1/wallet/payment-requests/{id}/resubmit', [WalletController::class, 'resubmitPaymentRequest'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.buy_coins'],
        'rate' => 'payment',
    ]);

    // The gateway callback: it is called by the provider, not by a user, so
    // it carries no session. The signature is what makes it trustworthy.
    $router->post('/api/v1/wallet/webhooks/{provider}', [WalletController::class, 'webhook'], [
        'auth' => false,
        'features' => ['wallet.enabled'],
        'rate' => 'payment',
    ]);

    // --- Payouts ----------------------------------------------------------
    $router->post('/api/v1/wallet/withdrawals', [WalletController::class, 'createWithdrawal'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.withdrawals'],
        'rate' => 'wallet',
    ]);
    $router->get('/api/v1/wallet/withdrawals', [WalletController::class, 'withdrawals'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.withdrawals'],
        'rate' => 'wallet',
    ]);

    // --- Peer to peer trades ----------------------------------------------
    $router->post('/api/v1/wallet/transfers', [WalletController::class, 'createTransfer'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.transfers'],
        'rate' => 'transfer',
    ]);
    $router->get('/api/v1/wallet/transfers', [WalletController::class, 'transfers'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.transfers'],
        'rate' => 'wallet',
    ]);
    $router->post('/api/v1/wallet/transfers/{id}/respond', [WalletController::class, 'respondTransfer'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.transfers'],
        'rate' => 'transfer',
    ]);

    // --- Tips -------------------------------------------------------------
    $router->post('/api/v1/wallet/tips', [WalletController::class, 'tip'], [
        'auth' => true,
        'features' => ['wallet.enabled', 'wallet.tips'],
        'rate' => 'transfer',
    ]);
};
