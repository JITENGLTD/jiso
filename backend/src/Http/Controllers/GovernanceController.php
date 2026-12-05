<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\FeatureGate;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Schema;
use App\Domain\Governance\GovernanceService;

/**
 * Community governance: the elections, the nominations, the ballot and the
 * result.
 */
final class GovernanceController extends Controller
{

    /**
     * The tables this module needs.
     *
     * An installation that was upgraded by copying the files but without
     * running the installer has none of them. The guard turns the "500,
     * something went wrong" into a sentence that says what to do.
     */
    private const REQUIRED_TABLES = [
        'governance_elections',
        'governance_positions',
        'governance_candidates',
        'governance_votes',
        'governance_results',
    ];

    /** @var array<int,array<int,string>> */
    private const REQUIRED_COLUMNS = [
        ['governance_votes', 'integrity_hash'],
        ['governance_votes', 'receipt_code'],
    ];

    /**
     * Stop the request when the database is older than the code.
     */
    private function requireSchema(): void
    {
        Schema::guard(self::REQUIRED_TABLES, self::REQUIRED_COLUMNS);
    }
    /* ------------------------------------------------------------------ */
    /* The member                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The elections that concern the caller.
     */
    public function index(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => GovernanceService::elections($this->userId())];
    }

    /**
     * One election with its positions and candidates.
     */
    public function show(Request $request, array $params): array
    {
        $this->requireSchema();
        $election = GovernanceService::election((int) $params['id'], $this->userId());

        return ['election' => $election];
    }

    /**
     * Stand for a position.
     */
    public function nominate(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = GovernanceService::nominate(
            (int) $params['id'],
            (int) $request->input('position_id', 0),
            $this->userId(),
            $request->all()
        );

        return ['candidate' => $result, '_status' => 201];
    }

    /**
     * Withdraw a candidacy.
     */
    public function withdraw(Request $request, array $params): array
    {
        $this->requireSchema();
        return GovernanceService::withdraw((int) $params['candidateId'], $this->userId());
    }

    /**
     * Cast a vote.
     */
    public function vote(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = GovernanceService::vote(
            (int) $params['id'],
            (int) $request->input('position_id', 0),
            (int) $request->input('candidate_id', 0),
            $this->userId()
        );

        return ['vote' => $result];
    }

    /**
     * The result of an election.
     */
    public function results(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['result' => GovernanceService::results((int) $params['id'], $this->userId())];
    }

    /**
     * The integrity of the ballot chain.
     */
    public function integrity(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['integrity' => GovernanceService::verifyChain((int) $params['id'])];
    }

    /* ------------------------------------------------------------------ */
    /* The administrator                                                     */
    /* ------------------------------------------------------------------ */

    public function adminElections(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => GovernanceService::allElections()];
    }

    public function adminStoreElection(Request $request, array $params): array
    {
        $this->requireSchema();
        $election = GovernanceService::createElection($request->all(), $this->userId());

        return ['election' => $election, '_status' => 201];
    }

    public function adminUpdateElection(Request $request, array $params): array
    {
        $this->requireSchema();
        $election = GovernanceService::updateElection((int) $params['id'], $request->all(), $this->userId());

        return ['election' => $election];
    }

    public function adminDeleteElection(Request $request, array $params): array
    {
        $this->requireSchema();
        GovernanceService::deleteElection((int) $params['id']);

        return ['deleted' => true];
    }

    public function adminStorePosition(Request $request, array $params): array
    {
        $this->requireSchema();
        $position = GovernanceService::addPosition((int) $params['id'], $request->all(), $this->userId());

        return ['position' => $position, '_status' => 201];
    }

    public function adminUpdatePosition(Request $request, array $params): array
    {
        $this->requireSchema();
        $position = GovernanceService::updatePosition((int) $params['positionId'], $request->all(), $this->userId());

        return ['position' => $position];
    }

    public function adminDeletePosition(Request $request, array $params): array
    {
        $this->requireSchema();
        GovernanceService::deletePosition((int) $params['positionId'], $this->userId());

        return ['deleted' => true];
    }

    /**
     * Move an election to the next stage.
     */
    public function adminTransition(Request $request, array $params): array
    {
        $this->requireSchema();
        $action = strtolower((string) $request->input('action', ''));
        if ($action === '') {
            throw HttpException::badRequest('Name the stage you are moving to.');
        }

        // Each stage has its own switch, so an administrator can let people
        // nominate while keeping the ballot shut.
        $flag = match ($action) {
            'open-nominations' => 'governance.nominations',
            'open-voting'      => 'governance.voting',
            'publish'          => 'governance.publish_results',
            default            => null,
        };
        if ($flag !== null) {
            FeatureGate::assert($flag, $this->userId());
        }

        $election = GovernanceService::transition((int) $params['id'], $action, $this->userId());

        return ['election' => $election];
    }

    public function adminDisqualify(Request $request, array $params): array
    {
        $this->requireSchema();
        $note = $request->input('note');

        return GovernanceService::disqualify(
            (int) $params['candidateId'],
            $note === null ? null : (string) $note,
            $this->userId()
        );
    }

    /**
     * The ballot list of a transparent election.
     */
    public function adminBallots(Request $request, array $params): array
    {
        $this->requireSchema();
        return ['items' => GovernanceService::ballots((int) $params['id'], $this->userId())];
    }
}
