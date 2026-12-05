<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Schema;
use App\Domain\Ads\AdsService;
use App\Domain\Ads\NetworkService;

/**
 * The advertising module: the placements on sale, the campaigns, the
 * delivery and the administrator's view of it all.
 */
final class AdsController extends Controller
{

    /**
     * The tables this module needs.
     *
     * An installation that was upgraded by copying the files but without
     * running the installer has none of them. The guard turns the "500,
     * something went wrong" into a sentence that says what to do.
     */
    private const REQUIRED_TABLES = [
        'ad_placements',
        'ad_campaigns',
        'ad_impressions',
        'ad_reach',
        'ad_clicks',
        'ad_networks',
        'ad_conversions',
    ];

    /** @var array<int,array<int,string>> */
    private const REQUIRED_COLUMNS = [

    ];

    /**
     * Stop the request when the database is older than the code.
     */
    private function requireSchema(): void
    {
        Schema::guard(self::REQUIRED_TABLES, self::REQUIRED_COLUMNS);
    }
    /* ------------------------------------------------------------------ */
    /* The buyer                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The placements that are on sale.
     */
    public function placements(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => AdsService::placements(true)];
    }

    /**
     * The campaigns of the signed-in account.
     */
    public function campaigns(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => AdsService::campaigns($this->userId())];
    }

    /**
     * Buy a placement.
     */
    public function store(Request $request, array $params): array
    {
        $this->requireSchema();
        $campaign = AdsService::createCampaign($this->userId(), $request->all());

        return ['campaign' => $campaign, '_status' => 201];
    }

    /**
     * One campaign of the signed-in account.
     */
    public function show(Request $request, array $params): array
    {
        $this->requireSchema();
        $campaign = AdsService::campaign((int) $params['id']);
        if ($campaign === null) {
            throw \App\Core\HttpException::notFound('That campaign does not exist.');
        }
        if ((int) ($campaign['advertiser_user_id'] ?? 0) !== $this->userId()) {
            throw \App\Core\HttpException::forbidden('That campaign belongs to somebody else.');
        }

        return ['campaign' => $campaign];
    }

    /**
     * Pause, resume or end one of the signed-in account's campaigns.
     */
    public function action(Request $request, array $params): array
    {
        $this->requireSchema();
        $campaign = AdsService::campaign((int) $params['id']);
        if ($campaign === null) {
            throw \App\Core\HttpException::notFound('That campaign does not exist.');
        }
        if ((int) ($campaign['advertiser_user_id'] ?? 0) !== $this->userId()) {
            throw \App\Core\HttpException::forbidden('That campaign belongs to somebody else.');
        }

        $action = strtolower((string) $request->input('action', 'pause'));
        if ($action === 'end') {
            $campaign = AdsService::endCampaign((int) $campaign['id']);
        } elseif ($action === 'pause') {
            $campaign = AdsService::reviewCampaign((int) $campaign['id'], 'pause', null, $this->userId());
        } elseif ($action === 'resume') {
            $campaign = AdsService::reviewCampaign((int) $campaign['id'], 'resume', null, $this->userId());
        } else {
            throw \App\Core\HttpException::badRequest('The action is pause, resume or end.');
        }

        return ['campaign' => $campaign];
    }

    /* ------------------------------------------------------------------ */
    /* Delivery                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * The ad that belongs in a placement.
     *
     * The endpoint is open, because a public page shows ads to people who
     * are not signed in.
     */
    public function serve(Request $request, array $params): array
    {
        $this->requireSchema();
        return AdsService::serve((string) $params['key'], Auth::id());
    }

    /**
     * Record a click on an ad.
     */
    public function click(Request $request, array $params): array
    {
        $this->requireSchema();
        $campaignId = $request->input('campaign_id');
        return AdsService::recordClick(
            (string) $params['key'],
            $campaignId === null || $campaignId === '' ? null : (int) $campaignId,
            Auth::id()
        );
    }

    /**
     * Record a conversion.
     */
    public function conversion(Request $request, array $params): array
    {
        $this->requireSchema();
        if (!NetworkService::trackingEnabled(Auth::id())) {
            throw \App\Core\HttpException::forbidden('Conversion tracking is switched off.');
        }

        $conversion = NetworkService::recordConversion(
            Auth::id(),
            $request->all(),
            NetworkService::clickIds($request->query())
        );

        return ['conversion' => $conversion, '_status' => 201];
    }

    /* ------------------------------------------------------------------ */
    /* The administrator                                                     */
    /* ------------------------------------------------------------------ */

    public function adminPlacements(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => AdsService::placements(false)];
    }

    public function adminStorePlacement(Request $request, array $params): array
    {
        $this->requireSchema();
        $placement = AdsService::createPlacement($request->all());

        return ['placement' => $placement, '_status' => 201];
    }

    public function adminUpdatePlacement(Request $request, array $params): array
    {
        $this->requireSchema();
        $placement = AdsService::updatePlacement((int) $params['id'], $request->all());

        return ['placement' => $placement];
    }

    public function adminDeletePlacement(Request $request, array $params): array
    {
        $this->requireSchema();
        AdsService::deletePlacement((int) $params['id']);

        return ['deleted' => true];
    }

    public function adminCampaigns(Request $request, array $params): array
    {
        $this->requireSchema();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $result = AdsService::allCampaigns($request->all(), $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    public function adminStoreCampaign(Request $request, array $params): array
    {
        $this->requireSchema();
        $campaign = AdsService::createAdminCampaign($request->all());

        return ['campaign' => $campaign, '_status' => 201];
    }

    public function adminReviewCampaign(Request $request, array $params): array
    {
        $this->requireSchema();
        $action = strtolower((string) $request->input('action', ''));
        $note = $request->input('note');
        $campaign = AdsService::reviewCampaign(
            (int) $params['id'],
            $action,
            $note === null ? null : (string) $note,
            $this->userId()
        );

        return ['campaign' => $campaign];
    }

    public function adminNetworks(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => NetworkService::networks(false)];
    }

    public function adminStoreNetwork(Request $request, array $params): array
    {
        $this->requireSchema();
        $network = NetworkService::createNetwork($request->all(), $this->userId(), Auth::role() === 'super_admin');

        return ['network' => $network, '_status' => 201];
    }

    public function adminUpdateNetwork(Request $request, array $params): array
    {
        $this->requireSchema();
        $network = NetworkService::updateNetwork(
            (int) $params['id'],
            $request->all(),
            $this->userId(),
            Auth::role() === 'super_admin'
        );

        return ['network' => $network];
    }

    public function adminDeleteNetwork(Request $request, array $params): array
    {
        $this->requireSchema();
        NetworkService::deleteNetwork((int) $params['id']);

        return ['deleted' => true];
    }

    public function adminRevenue(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['report' => AdsService::revenueReport()];
    }

    public function adminSettle(Request $request, array $params): array
    {
        $this->requireSchema();
        $settled = AdsService::settle();
        $expired = AdsService::endExpiredCampaigns();

        return ['settlement' => $settled, 'expired' => $expired];
    }

    public function adminConversions(Request $request, array $params): array
    {
        $this->requireSchema();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $result = NetworkService::conversions($limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }
}
