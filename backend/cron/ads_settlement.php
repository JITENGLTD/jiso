<?php
declare(strict_types=1);

/**
 * Settle the advertising escrow.
 *
 * What the impressions consumed is moved out of the escrow and into the
 * platform revenue account, in one transaction per campaign rather than one
 * per impression. A busy feed therefore produces a handful of ledger rows
 * instead of thousands.
 *
 * The campaigns whose window has passed are ended here as well, and the
 * part of their budget that was never used goes back to the buyer.
 *
 * Schedule every five minutes.
 */

require_once __DIR__ . '/bootstrap.php';

use App\Domain\Ads\AdsService;

cron_guard();

$settlement = AdsService::settle();
$expired = AdsService::endExpiredCampaigns();
$report = AdsService::revenueReport();

cron_done('ads_settlement', [
    'campaigns_settled' => $settlement['campaigns'],
    'units_moved'       => $settlement['units_moved'],
    'campaigns_ended'   => $expired['ended'],
    'escrow_units'      => $report['escrow_units'],
    'revenue_units'     => $report['recognised_units'],
]);
