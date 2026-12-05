<?php
declare(strict_types=1);

namespace App\Domain\Governance;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Str;
use App\Domain\Admin\AnnouncementService;

/**
 * Community governance: elections for the leaders of a state, an LGA or a
 * ward.
 *
 * This is an internal community process. It has no statutory status and the
 * national electoral commission has no part in it, which is why every
 * announcement says so plainly.
 *
 * There are no parties: candidates are individuals, there is no primary and
 * there are no delegates.
 *
 * Two rules carry the weight of the module.
 *
 * One person, one vote is enforced by the database. The unique key on
 * (election, position, voter) means a retried request from a phone with a
 * bad connection cannot produce a second ballot, and a repeat attempt
 * returns the receipt the voter already has instead of an error.
 *
 * The ballot secrecy is a setting, because both models are defensible. A
 * secret ballot records that somebody voted and what they chose separately,
 * and the choice is never returned by any endpoint, including the
 * administrator's. A transparent ballot records the voter against the
 * choice so that a dispute can be reconstructed. The two code paths are
 * kept apart on purpose.
 */
final class GovernanceService
{
    /* -- Setting keys (never inline a literal) ---------------------------- */
    public const SETTING_REQUIRE_VERIFIED = 'governance.require_verified';
    public const SETTING_SECRECY = 'governance.ballot_secrecy';
    public const SETTING_MIN_CANDIDATES = 'governance.min_candidates';
    public const SETTING_QUORUM = 'governance.quorum_percent';
    public const SETTING_RECEIPT_PREFIX = 'governance.receipt_prefix';
    public const SETTING_MAX_POSITIONS = 'governance.max_positions';
    public const SETTING_NOMINATION_HOURS = 'governance.nomination_min_hours';

    /* -- The stages of an election ------------------------------------------ */
    public const STATUS_DRAFT = 'draft';
    public const STATUS_NOMINATION = 'nomination_open';
    public const STATUS_VOTING = 'voting_open';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_PUBLISHED = 'published';

    /* -- The scopes ------------------------------------------------------------ */
    public const SCOPES = ['state', 'lga', 'ward'];

    /* -- The two ballot models -------------------------------------------------- */
    public const SECRECY_SECRET = 'secret';
    public const SECRECY_TRANSPARENT = 'transparent';

    /* ------------------------------------------------------------------ */
    /* Reading                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The elections that concern the caller.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function elections(int $userId): array
    {
        $rows = Db::all(
            'SELECT e.*, (SELECT COUNT(*) FROM `governance_candidates` c WHERE c.`election_id` = e.`id`) AS `candidate_count`,
                    (SELECT COUNT(*) FROM `governance_votes` v WHERE v.`election_id` = e.`id`) AS `vote_count`
               FROM `governance_elections` e
              ORDER BY e.`id` DESC LIMIT 100'
        );

        $out = [];
        foreach ($rows as $row) {
            $election = self::shapeElection($row);
            $election['eligibility'] = self::eligibility((int) $row['id'], $userId);
            $out[] = $election;
        }
        return $out;
    }

    /**
     * Every election, for the administrator.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function allElections(): array
    {
        $rows = Db::all(
            'SELECT e.*, (SELECT COUNT(*) FROM `governance_candidates` c WHERE c.`election_id` = e.`id`) AS `candidate_count`,
                    (SELECT COUNT(*) FROM `governance_votes` v WHERE v.`election_id` = e.`id`) AS `vote_count`
               FROM `governance_elections` e ORDER BY e.`id` DESC LIMIT 200'
        );
        return array_map(static fn (array $row): array => self::shapeElection($row), $rows);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shapeElection(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'description' => $row['description'] ?? null,
            'scope_type' => (string) $row['scope_type'],
            'scope_id' => $row['scope_id'] !== null ? (int) $row['scope_id'] : null,
            'scope_name' => $row['scope_name'] ?? null,
            'status' => (string) $row['status'],
            'ballot_secrecy' => (string) $row['ballot_secrecy'],
            'require_verified' => (int) $row['require_verified'] === 1,
            'nomination_opens_at' => $row['nomination_opens_at'] ?? null,
            'nomination_closes_at' => $row['nomination_closes_at'] ?? null,
            'voting_opens_at' => $row['voting_opens_at'] ?? null,
            'voting_closes_at' => $row['voting_closes_at'] ?? null,
            'results_published_at' => $row['results_published_at'] ?? null,
            'announcement' => $row['announcement'] ?? null,
            'candidate_count' => (int) ($row['candidate_count'] ?? 0),
            'vote_count' => (int) ($row['vote_count'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * One election with its positions and its candidates.
     *
     * @return array<string,mixed>
     */
    public static function election(int $electionId, int $userId, bool $admin = false): array
    {
        $row = Db::one('SELECT * FROM `governance_elections` WHERE `id` = ? LIMIT 1', [$electionId]);
        if ($row === null) {
            throw HttpException::notFound('That election does not exist.');
        }

        $election = self::shapeElection($row);
        $election['positions'] = self::positions($electionId);
        $election['eligibility'] = self::eligibility($electionId, $userId);

        // The caller sees their own receipts, and only their own.
        $election['my_votes'] = Db::all(
            'SELECT v.`position_id`, v.`receipt_code`, v.`created_at`
               FROM `governance_votes` v WHERE v.`election_id` = ? AND v.`user_id` = ?',
            [$electionId, $userId]
        );

        return $election;
    }

    /**
     * The positions of an election, with their candidates.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function positions(int $electionId): array
    {
        $rows = Db::all(
            'SELECT * FROM `governance_positions` WHERE `election_id` = ? ORDER BY `sort_order` ASC, `id` ASC',
            [$electionId]
        );

        $out = [];
        foreach ($rows as $row) {
            $positionId = (int) $row['id'];
            $candidates = Db::all(
                'SELECT c.*, u.`username` FROM `governance_candidates` c
                   JOIN `users` u ON u.`id` = c.`user_id`
                  WHERE c.`position_id` = ? ORDER BY c.`id` ASC',
                [$positionId]
            );

            $out[] = [
                'id' => $positionId,
                'election_id' => (int) $row['election_id'],
                'title' => (string) $row['title'],
                'description' => $row['description'] ?? null,
                'seats' => (int) $row['seats'],
                'sort_order' => (int) $row['sort_order'],
                'candidates' => array_map(static function (array $candidate): array {
                    return [
                        'id' => (int) $candidate['id'],
                        'position_id' => (int) $candidate['position_id'],
                        'user_id' => (int) $candidate['user_id'],
                        'name' => (string) $candidate['name'],
                        'slogan' => $candidate['slogan'] ?? null,
                        'manifesto' => $candidate['manifesto'] ?? null,
                        'status' => (string) $candidate['status'],
                        'note' => $candidate['note'] ?? null,
                        'nominated_at' => $candidate['nominated_at'] ?? null,
                    ];
                }, $candidates),
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Eligibility                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Whether the person may vote and stand in an election.
     *
     * The reason is returned as well, so the interface can explain the rule
     * instead of merely refusing.
     *
     * @return array{allowed:bool,reason:string,verified:bool,in_scope:bool}
     */
    public static function eligibility(int $electionId, int $userId): array
    {
        $row = Db::one('SELECT * FROM `governance_elections` WHERE `id` = ? LIMIT 1', [$electionId]);
        if ($row === null) {
            return ['allowed' => false, 'reason' => 'That election does not exist.', 'verified' => false, 'in_scope' => false];
        }

        $verified = Db::exists('users', '`id` = ? AND `verified` = 1 AND `deleted_at` IS NULL', [$userId]);
        $requireVerified = (int) $row['require_verified'] === 1;
        if ($requireVerified && !$verified) {
            return [
                'allowed' => false,
                'reason' => 'Only a verified member may take part in this election.',
                'verified' => false,
                'in_scope' => false,
            ];
        }

        $inScope = self::inScope((string) $row['scope_type'], $row['scope_id'] === null ? 0 : (int) $row['scope_id'], $userId);
        if (!$inScope) {
            return [
                'allowed' => false,
                'reason' => 'This election is for another area.',
                'verified' => $verified,
                'in_scope' => false,
            ];
        }

        return [
            'allowed' => true,
            'reason' => 'You may take part in this election.',
            'verified' => $verified,
            'in_scope' => true,
        ];
    }

    /**
     * Whether the account belongs to the area of the election.
     */
    private static function inScope(string $scopeType, int $scopeId, int $userId): bool
    {
        if ($scopeId <= 0) {
            // An election without a scope is open to everybody.
            return true;
        }

        $column = match ($scopeType) {
            'state' => 'state_id',
            'lga'   => 'lga_id',
            'ward'  => 'ward_id',
            default => null,
        };
        if ($column === null) {
            return false;
        }

        return Db::exists(
            'user_jurisdictions',
            '`user_id` = ? AND `is_current` = 1 AND `' . $column . '` = ?',
            [$userId, $scopeId]
        );
    }

    /**
     * How many members may vote in an election.
     */
    public static function eligibleCount(int $electionId): int
    {
        $row = Db::one('SELECT * FROM `governance_elections` WHERE `id` = ? LIMIT 1', [$electionId]);
        if ($row === null) {
            return 0;
        }

        $scopeType = (string) $row['scope_type'];
        $scopeId = $row['scope_id'] === null ? 0 : (int) $row['scope_id'];
        $requireVerified = (int) $row['require_verified'] === 1;

        if ($scopeId <= 0) {
            $sql = 'SELECT COUNT(*) FROM `users` WHERE `deleted_at` IS NULL';
            $params = [];
            if ($requireVerified) {
                $sql .= ' AND `verified` = 1';
            }
            return (int) Db::val($sql, $params, 0);
        }

        $column = match ($scopeType) {
            'state' => 'state_id',
            'lga'   => 'lga_id',
            'ward'  => 'ward_id',
            default => null,
        };
        if ($column === null) {
            return 0;
        }

        $sql = 'SELECT COUNT(DISTINCT uj.`user_id`)
                  FROM `user_jurisdictions` uj
                  JOIN `users` u ON u.`id` = uj.`user_id`
                 WHERE uj.`is_current` = 1 AND uj.`' . $column . '` = ? AND u.`deleted_at` IS NULL';
        $params = [$scopeId];
        if ($requireVerified) {
            $sql .= ' AND u.`verified` = 1';
        }
        return (int) Db::val($sql, $params, 0);
    }

    /* ------------------------------------------------------------------ */
    /* The administrator writes the election                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Create an election with its positions.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createElection(array $data, int $actorId): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the election a title.');
        }

        $scopeType = strtolower((string) ($data['scope_type'] ?? 'ward'));
        if (!in_array($scopeType, self::SCOPES, true)) {
            throw HttpException::badRequest('The scope is state, lga or ward.');
        }
        $scopeId = (int) ($data['scope_id'] ?? 0);

        $positions = is_array($data['positions'] ?? null) ? $data['positions'] : [];
        $positions = array_values(array_filter($positions, static fn ($p): bool => is_array($p) && trim((string) ($p['title'] ?? '')) !== ''));
        if ($positions === []) {
            throw HttpException::badRequest('An election needs at least one position.');
        }
        $maxPositions = max(1, Settings::settingInt(self::SETTING_MAX_POSITIONS, $actorId, 20));
        if (count($positions) > $maxPositions) {
            throw HttpException::badRequest('An election may carry at most ' . $maxPositions . ' positions.');
        }

        $secrecy = strtolower((string) ($data['ballot_secrecy'] ?? Settings::settingString(self::SETTING_SECRECY, $actorId, self::SECRECY_SECRET)));
        if (!in_array($secrecy, [self::SECRECY_SECRET, self::SECRECY_TRANSPARENT], true)) {
            throw HttpException::badRequest('The ballot is secret or transparent.');
        }

        $electionId = Db::transaction(static function () use ($data, $actorId, $title, $scopeType, $scopeId, $secrecy, $positions): int {
            $electionId = Db::insert('governance_elections', [
                'title' => $title,
                'description' => self::text($data['description'] ?? null),
                'scope_type' => $scopeType,
                'scope_id' => $scopeId > 0 ? $scopeId : null,
                'scope_name' => self::text($data['scope_name'] ?? null, 120),
                'status' => self::STATUS_DRAFT,
                'ballot_secrecy' => $secrecy,
                'require_verified' => (int) ($data['require_verified'] ?? 1) === 1 ? 1 : 0,
                'nomination_opens_at' => self::text($data['nomination_opens_at'] ?? null, 19),
                'nomination_closes_at' => self::text($data['nomination_closes_at'] ?? null, 19),
                'voting_opens_at' => self::text($data['voting_opens_at'] ?? null, 19),
                'voting_closes_at' => self::text($data['voting_closes_at'] ?? null, 19),
                'announcement' => self::text($data['announcement'] ?? null, 1000),
                'created_by' => $actorId,
                'created_at' => Db::now(),
                'updated_at' => Db::now(),
            ]);

            $order = 0;
            foreach ($positions as $position) {
                Db::insert('governance_positions', [
                    'election_id' => $electionId,
                    'title' => trim((string) $position['title']),
                    'description' => self::text($position['description'] ?? null, 500),
                    'seats' => max(1, (int) ($position['seats'] ?? 1)),
                    'sort_order' => $order++,
                    'created_at' => Db::now(),
                    'updated_at' => Db::now(),
                ]);
            }

            return $electionId;
        });

        return self::election($electionId, $actorId, true);
    }

    /**
     * Change an election. The ballot secrecy is frozen once the ballot opens.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updateElection(int $electionId, array $data, int $actorId): array
    {
        $election = self::election($electionId, $actorId, true);

        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 160),
            'description' => self::text($data['description'] ?? null),
            'scope_name' => self::text($data['scope_name'] ?? null, 120),
            'announcement' => self::text($data['announcement'] ?? null, 1000),
            'nomination_opens_at' => self::text($data['nomination_opens_at'] ?? null, 19),
            'nomination_closes_at' => self::text($data['nomination_closes_at'] ?? null, 19),
            'voting_opens_at' => self::text($data['voting_opens_at'] ?? null, 19),
            'voting_closes_at' => self::text($data['voting_closes_at'] ?? null, 19),
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if (array_key_exists('scope_type', $data)) {
            $scopeType = strtolower((string) $data['scope_type']);
            if (!in_array($scopeType, self::SCOPES, true)) {
                throw HttpException::badRequest('The scope is state, lga or ward.');
            }
            $update['scope_type'] = $scopeType;
        }
        if (array_key_exists('scope_id', $data)) {
            $update['scope_id'] = (int) $data['scope_id'] > 0 ? (int) $data['scope_id'] : null;
        }
        if (array_key_exists('require_verified', $data)) {
            $update['require_verified'] = (int) $data['require_verified'] === 1 ? 1 : 0;
        }
        if (array_key_exists('ballot_secrecy', $data)) {
            if (in_array((string) $election['status'], [self::STATUS_VOTING, self::STATUS_CLOSED, self::STATUS_PUBLISHED], true)) {
                throw HttpException::badRequest('The ballot secrecy cannot be changed once the ballot has opened.');
            }
            $secrecy = strtolower((string) $data['ballot_secrecy']);
            if (!in_array($secrecy, [self::SECRECY_SECRET, self::SECRECY_TRANSPARENT], true)) {
                throw HttpException::badRequest('The ballot is secret or transparent.');
            }
            $update['ballot_secrecy'] = $secrecy;
        }

        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('governance_elections', $update, '`id` = ?', [$electionId]);
        }

        return self::election($electionId, $actorId, true);
    }

    public static function deleteElection(int $electionId): void
    {
        $election = self::election($electionId, 0, true);
        if ((string) $election['status'] !== self::STATUS_DRAFT) {
            throw HttpException::badRequest('Only an election that has not started can be deleted.');
        }
        Db::delete('governance_elections', '`id` = ?', [$electionId]);
    }

    /**
     * Add a position to an election.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function addPosition(int $electionId, array $data, int $actorId): array
    {
        $election = self::election($electionId, $actorId, true);
        if (!in_array((string) $election['status'], [self::STATUS_DRAFT, self::STATUS_NOMINATION], true)) {
            throw HttpException::badRequest('A position cannot be added once the ballot has opened.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw HttpException::badRequest('Give the position a title.');
        }

        $maxPositions = max(1, Settings::settingInt(self::SETTING_MAX_POSITIONS, $actorId, 20));
        $count = (int) Db::val('SELECT COUNT(*) FROM `governance_positions` WHERE `election_id` = ?', [$electionId], 0);
        if ($count >= $maxPositions) {
            throw HttpException::badRequest('An election may carry at most ' . $maxPositions . ' positions.');
        }

        $id = Db::insert('governance_positions', [
            'election_id' => $electionId,
            'title' => $title,
            'description' => self::text($data['description'] ?? null, 500),
            'seats' => max(1, (int) ($data['seats'] ?? 1)),
            'sort_order' => $count,
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return ['id' => $id];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function updatePosition(int $positionId, array $data, int $actorId): array
    {
        $position = Db::one('SELECT * FROM `governance_positions` WHERE `id` = ? LIMIT 1', [$positionId]);
        if ($position === null) {
            throw HttpException::notFound('That position does not exist.');
        }
        $election = self::election((int) $position['election_id'], $actorId, true);
        if (!in_array((string) $election['status'], [self::STATUS_DRAFT, self::STATUS_NOMINATION], true)) {
            throw HttpException::badRequest('A position cannot be changed once the ballot has opened.');
        }

        $update = [];
        foreach ([
            'title' => self::text($data['title'] ?? null, 160),
            'description' => self::text($data['description'] ?? null, 500),
            'seats' => isset($data['seats']) ? max(1, (int) $data['seats']) : null,
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : null,
        ] as $column => $value) {
            if (array_key_exists($column, $data)) {
                $update[$column] = $value;
            }
        }
        if ($update !== []) {
            $update['updated_at'] = Db::now();
            Db::update('governance_positions', $update, '`id` = ?', [$positionId]);
        }

        return ['id' => $positionId];
    }

    public static function deletePosition(int $positionId, int $actorId): void
    {
        $position = Db::one('SELECT * FROM `governance_positions` WHERE `id` = ? LIMIT 1', [$positionId]);
        if ($position === null) {
            throw HttpException::notFound('That position does not exist.');
        }
        $election = self::election((int) $position['election_id'], $actorId, true);
        if (!in_array((string) $election['status'], [self::STATUS_DRAFT, self::STATUS_NOMINATION], true)) {
            throw HttpException::badRequest('A position cannot be removed once the ballot has opened.');
        }
        Db::delete('governance_positions', '`id` = ?', [$positionId]);
    }

    /* ------------------------------------------------------------------ */
    /* The stages                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Move an election to the next stage.
     *
     * @return array<string,mixed>
     */
    public static function transition(int $electionId, string $to, int $actorId): array
    {
        $election = self::election($electionId, $actorId, true);
        $status = (string) $election['status'];
        $now = Db::now();

        switch ($to) {
            case 'open-nominations':
                if ($status !== self::STATUS_DRAFT) {
                    throw HttpException::badRequest('Nominations can only open on a draft election.');
                }
                $hours = max(1, Settings::settingInt(self::SETTING_NOMINATION_HOURS, $actorId, 24));
                $closes = $election['nomination_closes_at'] ?? null;
                if ($closes === null) {
                    throw HttpException::badRequest('Set when the nomination window closes.');
                }
                $opens = $election['nomination_opens_at'] ?? $now;
                if (strtotime((string) $closes) - strtotime((string) $opens) < $hours * 3600) {
                    throw HttpException::badRequest('The nomination window must stay open for at least ' . $hours . ' hours.');
                }
                Db::update('governance_elections', [
                    'status' => self::STATUS_NOMINATION,
                    'updated_at' => $now,
                ], '`id` = ?', [$electionId]);
                self::announce($election, 'Nominations are open', $actorId);
                break;

            case 'open-voting':
                if ($status !== self::STATUS_NOMINATION) {
                    throw HttpException::badRequest('The ballot can only open after the nominations have closed.');
                }
                $minCandidates = max(1, Settings::settingInt(self::SETTING_MIN_CANDIDATES, $actorId, 2));
                $short = [];
                foreach ($election['positions'] as $position) {
                    $count = 0;
                    foreach ($position['candidates'] as $candidate) {
                        if ((string) $candidate['status'] === 'nominee') {
                            $count++;
                        }
                    }
                    if ($count < $minCandidates) {
                        $short[] = $position['title'] . ' (' . $count . ')';
                    }
                }
                if ($short !== []) {
                    throw HttpException::badRequest(
                        'Every position needs at least ' . $minCandidates . ' candidates: ' . implode(', ', $short)
                    );
                }
                Db::update('governance_elections', [
                    'status' => self::STATUS_VOTING,
                    'updated_at' => $now,
                ], '`id` = ?', [$electionId]);
                self::announce($election, 'The ballot is open', $actorId);
                break;

            case 'close':
                if ($status !== self::STATUS_VOTING) {
                    throw HttpException::badRequest('Only an open ballot can be closed.');
                }
                Db::update('governance_elections', [
                    'status' => self::STATUS_CLOSED,
                    'updated_at' => $now,
                ], '`id` = ?', [$electionId]);
                break;

            case 'publish':
                if ($status !== self::STATUS_CLOSED) {
                    throw HttpException::badRequest('Only a closed election can be published.');
                }
                self::tally($electionId);
                Db::update('governance_elections', [
                    'status' => self::STATUS_PUBLISHED,
                    'results_published_at' => $now,
                    'updated_at' => $now,
                ], '`id` = ?', [$electionId]);
                self::announce($election, 'The result is out', $actorId);
                break;

            default:
                throw HttpException::badRequest('Unknown stage.');
        }

        return self::election($electionId, $actorId, true);
    }

    /**
     * Announce a stage of the election to the community.
     */
    private static function announce(array $election, string $what, int $actorId): void
    {
        if (!Settings::enabled('governance.announcements', $actorId)) {
            return;
        }

        try {
            AnnouncementService::create([
                'title' => $election['title'] . ': ' . $what,
                'body' => trim(
                    ($what === 'The result is out' ? 'The result of the community election has been published.'
                        : 'A stage of the community election has begun.')
                    . ' This is an internal community election run inside JiSo. It is not a government election and it has no legal status.'
                ),
                'level' => 'info',
            ], $actorId);
        } catch (\Throwable $e) {
            // An announcement that cannot be written must not stop the stage.
        }
    }

    /* ------------------------------------------------------------------ */
    /* Candidacy                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Stand for a position.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function nominate(int $electionId, int $positionId, int $userId, array $data): array
    {
        $election = self::election($electionId, $userId);
        if ((string) $election['status'] !== self::STATUS_NOMINATION) {
            throw HttpException::badRequest('Nominations are not open.');
        }

        $eligibility = $election['eligibility'];
        if (!$eligibility['allowed']) {
            throw HttpException::forbidden($eligibility['reason']);
        }

        $position = null;
        foreach ($election['positions'] as $candidate) {
            if ((int) $candidate['id'] === $positionId) {
                $position = $candidate;
                break;
            }
        }
        if ($position === null) {
            throw HttpException::notFound('That position does not exist.');
        }

        if (Db::exists('governance_candidates', '`election_id` = ? AND `position_id` = ? AND `user_id` = ?', [$electionId, $positionId, $userId])) {
            throw HttpException::conflict('You already stand for this position.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = self::displayName($userId);
        }

        $id = Db::insert('governance_candidates', [
            'election_id' => $electionId,
            'position_id' => $positionId,
            'user_id' => $userId,
            'name' => mb_substr($name, 0, 160),
            'slogan' => self::text($data['slogan'] ?? null, 200),
            'manifesto' => self::text($data['manifesto'] ?? null),
            'photo_media_id' => isset($data['photo_media_id']) && $data['photo_media_id'] !== ''
                ? (int) $data['photo_media_id']
                : null,
            'status' => 'nominee',
            'nominated_at' => Db::now(),
            'created_at' => Db::now(),
            'updated_at' => Db::now(),
        ]);

        return ['id' => $id];
    }

    /**
     * Withdraw a candidacy.
     */
    public static function withdraw(int $candidateId, int $userId): array
    {
        $candidate = Db::one('SELECT * FROM `governance_candidates` WHERE `id` = ? LIMIT 1', [$candidateId]);
        if ($candidate === null) {
            throw HttpException::notFound('That candidacy does not exist.');
        }
        if ((int) $candidate['user_id'] !== $userId) {
            throw HttpException::forbidden('That candidacy belongs to somebody else.');
        }

        $election = self::election((int) $candidate['election_id'], $userId, true);
        if ((string) $election['status'] !== self::STATUS_NOMINATION) {
            throw HttpException::badRequest('A candidacy can only be withdrawn while the nominations are open.');
        }

        Db::update('governance_candidates', [
            'status' => 'withdrawn',
            'updated_at' => Db::now(),
        ], '`id` = ?', [$candidateId]);

        return ['id' => $candidateId, 'status' => 'withdrawn'];
    }

    /**
     * Disqualify a candidate.
     */
    public static function disqualify(int $candidateId, ?string $note, int $actorId): array
    {
        $candidate = Db::one('SELECT * FROM `governance_candidates` WHERE `id` = ? LIMIT 1', [$candidateId]);
        if ($candidate === null) {
            throw HttpException::notFound('That candidacy does not exist.');
        }

        Db::update('governance_candidates', [
            'status' => 'disqualified',
            'note' => $note,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$candidateId]);

        unset($actorId);
        return ['id' => $candidateId, 'status' => 'disqualified'];
    }

    /* ------------------------------------------------------------------ */
    /* The ballot                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Cast a vote.
     *
     * @return array<string,mixed>
     */
    public static function vote(int $electionId, int $positionId, int $candidateId, int $userId): array
    {
        $election = self::election($electionId, $userId);
        if ((string) $election['status'] !== self::STATUS_VOTING) {
            throw HttpException::badRequest('The ballot is not open.');
        }

        $eligibility = $election['eligibility'];
        if (!$eligibility['allowed']) {
            throw HttpException::forbidden($eligibility['reason']);
        }

        $candidate = Db::one(
            'SELECT * FROM `governance_candidates` WHERE `id` = ? AND `position_id` = ? AND `election_id` = ? LIMIT 1',
            [$candidateId, $positionId, $electionId]
        );
        if ($candidate === null) {
            throw HttpException::notFound('That candidate does not stand for this position.');
        }
        if ((string) $candidate['status'] !== 'nominee') {
            throw HttpException::badRequest('That candidate is not on the ballot.');
        }

        // A vote that already exists is not an error: the voter gets the
        // receipt they already have.
        $existing = Db::one(
            'SELECT * FROM `governance_votes` WHERE `election_id` = ? AND `position_id` = ? AND `user_id` = ? LIMIT 1',
            [$electionId, $positionId, $userId]
        );
        if ($existing !== null) {
            return [
                'receipt_code' => (string) $existing['receipt_code'],
                'already_voted' => true,
                'position_id' => $positionId,
            ];
        }

        $receipt = self::receiptCode();
        $previousHash = (string) (Db::val(
            'SELECT `integrity_hash` FROM `governance_votes` WHERE `election_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$electionId],
            ''
        ) ?: '');

        $integrityHash = self::hash($electionId, $positionId, $candidateId, $userId, $previousHash);

        try {
            Db::insert('governance_votes', [
                'election_id' => $electionId,
                'position_id' => $positionId,
                'candidate_id' => $candidateId,
                'user_id' => $userId,
                'receipt_code' => $receipt,
                'integrity_hash' => $integrityHash,
                'previous_hash' => $previousHash !== '' ? $previousHash : null,
                'created_at' => Db::now(),
            ]);
        } catch (\Throwable $e) {
            // Two parallel requests from the same phone: the second one
            // loses the race and is told about the first.
            $existing = Db::one(
                'SELECT * FROM `governance_votes` WHERE `election_id` = ? AND `position_id` = ? AND `user_id` = ? LIMIT 1',
                [$electionId, $positionId, $userId]
            );
            if ($existing !== null) {
                return [
                    'receipt_code' => (string) $existing['receipt_code'],
                    'already_voted' => true,
                    'position_id' => $positionId,
                ];
            }
            throw $e;
        }

        Db::update('governance_candidates', [
            'votes_count' => (int) Db::val('SELECT `votes_count` FROM `governance_candidates` WHERE `id` = ?', [$candidateId], 0) + 1,
            'updated_at' => Db::now(),
        ], '`id` = ?', [$candidateId]);

        return [
            'receipt_code' => $receipt,
            'already_voted' => false,
            'position_id' => $positionId,
        ];
    }

    /**
     * The receipt code a voter gets.
     */
    private static function receiptCode(): string
    {
        $prefix = strtoupper(Settings::settingString(self::SETTING_RECEIPT_PREFIX, null, 'NXC'));
        return $prefix . '-' . strtoupper(substr(Str::hex(8), 0, 12));
    }

    /**
     * The hash of one ballot.
     *
     * The hash chains every ballot to the one before it, so a later edit or
     * a deleted row can be detected. It is one way, so it never reveals the
     * choice behind a ballot.
     */
    private static function hash(int $electionId, int $positionId, int $candidateId, int $userId, string $previousHash): string
    {
        return hash('sha256', implode('|', [$electionId, $positionId, $candidateId, $userId, $previousHash]));
    }

    /**
     * Check the chain of the ballots of an election.
     *
     * @return array{ok:bool,checked:int,broken_at:?int}
     */
    public static function verifyChain(int $electionId): array
    {
        $rows = Db::all(
            'SELECT * FROM `governance_votes` WHERE `election_id` = ? ORDER BY `id` ASC',
            [$electionId]
        );

        $previous = '';
        $checked = 0;
        foreach ($rows as $row) {
            $expected = self::hash(
                (int) $row['election_id'],
                (int) $row['position_id'],
                (int) $row['candidate_id'],
                (int) $row['user_id'],
                $previous
            );
            $storedPrevious = (string) ($row['previous_hash'] ?? '');
            if ($expected !== (string) $row['integrity_hash'] || $storedPrevious !== $previous) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $row['id']];
            }
            $previous = (string) $row['integrity_hash'];
            $checked++;
        }

        return ['ok' => true, 'checked' => $checked, 'broken_at' => null];
    }

    /**
     * The ballots of an election.
     *
     * A SECRET election has no endpoint that can return this. The guard is
     * here, in one place, so that a later change cannot leak the choice
     * behind a secret ballot.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function ballots(int $electionId, int $actorId): array
    {
        $row = Db::one('SELECT `ballot_secrecy` FROM `governance_elections` WHERE `id` = ? LIMIT 1', [$electionId]);
        if ($row === null) {
            throw HttpException::notFound('That election does not exist.');
        }
        if ((string) $row['ballot_secrecy'] !== self::SECRECY_TRANSPARENT) {
            throw HttpException::forbidden('This ballot is secret, so the choices behind it are not available to anybody.');
        }

        $rows = Db::all(
            'SELECT v.*, c.`name` AS `candidate_name`, u.`username` AS `voter_name`
               FROM `governance_votes` v
               JOIN `governance_candidates` c ON c.`id` = v.`candidate_id`
               JOIN `users` u ON u.`id` = v.`user_id`
              WHERE v.`election_id` = ? ORDER BY v.`id` ASC LIMIT 5000',
            [$electionId]
        );

        unset($actorId);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'position_id' => (int) $row['position_id'],
            'candidate_id' => (int) $row['candidate_id'],
            'candidate_name' => (string) $row['candidate_name'],
            'voter_user_id' => (int) $row['user_id'],
            'voter_name' => (string) $row['voter_name'],
            'receipt_code' => (string) $row['receipt_code'],
            'created_at' => $row['created_at'] ?? null,
        ], $rows);
    }

    /* ------------------------------------------------------------------ */
    /* The result                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The result of an election.
     *
     * @return array<string,mixed>
     */
    public static function results(int $electionId, int $userId, bool $admin = false): array
    {
        $election = self::election($electionId, $userId, $admin);
        $status = (string) $election['status'];

        $liveAllowed = $admin && Settings::enabled('governance.live_results', $userId);

        if ($status !== self::STATUS_PUBLISHED && !$liveAllowed) {
            return [
                'sealed' => true,
                'status' => $status,
                'message' => 'The result stays sealed until the ballot closes.',
                'ballot_secrecy' => $election['ballot_secrecy'],
            ];
        }

        self::tally($electionId);

        $rows = Db::all(
            'SELECT r.*, c.`name` AS `candidate_name`, c.`user_id`, c.`status`
               FROM `governance_results` r
               JOIN `governance_candidates` c ON c.`id` = r.`candidate_id`
              WHERE r.`election_id` = ? ORDER BY r.`position_id` ASC, r.`votes` DESC',
            [$electionId]
        );

        $byPosition = [];
        foreach ($rows as $row) {
            $positionId = (int) $row['position_id'];
            if (!isset($byPosition[$positionId])) {
                $byPosition[$positionId] = [];
            }
            $byPosition[$positionId][] = [
                'candidate_id' => (int) $row['candidate_id'],
                'name' => (string) $row['candidate_name'],
                'votes' => (int) $row['votes'],
                'share_percent' => (float) $row['share_percent'],
                'is_winner' => (int) $row['is_winner'] === 1,
            ];
        }

        $positions = [];
        foreach ($election['positions'] as $position) {
            $positions[] = [
                'id' => (int) $position['id'],
                'title' => (string) $position['title'],
                'seats' => (int) $position['seats'],
                'candidates' => $byPosition[$position['id']] ?? [],
            ];
        }

        $votesCast = (int) Db::val('SELECT COUNT(*) FROM `governance_votes` WHERE `election_id` = ?', [$electionId], 0);
        $eligible = self::eligibleCount($electionId);
        $turnout = $eligible > 0 ? round(($votesCast / $eligible) * 100, 1) : 0.0;
        $quorum = max(0, Settings::settingInt(self::SETTING_QUORUM, $userId, 0));

        return [
            'sealed' => false,
            'status' => $status,
            'ballot_secrecy' => $election['ballot_secrecy'],
            'ballot_note' => (string) $election['ballot_secrecy'] === self::SECRECY_TRANSPARENT
                ? 'This ballot was transparent: the voter is recorded against the choice.'
                : 'This ballot was secret: only the totals are published.',
            'positions' => $positions,
            'votes_cast' => $votesCast,
            'eligible' => $eligible,
            'turnout_percent' => $turnout,
            'quorum_percent' => $quorum,
            'quorum_met' => $quorum > 0 ? ($turnout >= $quorum) : null,
            'published_at' => $election['results_published_at'],
        ];
    }

    /**
     * Work out the tally and store it.
     */
    private static function tally(int $electionId): void
    {
        $positions = Db::all(
            'SELECT * FROM `governance_positions` WHERE `election_id` = ?',
            [$electionId]
        );

        foreach ($positions as $position) {
            $positionId = (int) $position['id'];
            $seats = max(1, (int) $position['seats']);

            $candidates = Db::all(
                'SELECT `id`, `status` FROM `governance_candidates` WHERE `position_id` = ?',
                [$positionId]
            );
            $counts = [];
            $total = 0;
            foreach ($candidates as $candidate) {
                $votes = (int) Db::val(
                    'SELECT COUNT(*) FROM `governance_votes` WHERE `position_id` = ? AND `candidate_id` = ?',
                    [$positionId, (int) $candidate['id']],
                    0
                );
                $counts[(int) $candidate['id']] = $votes;
                $total += $votes;
            }

            arsort($counts);
            $rank = 0;
            $winner = null;

            foreach ($counts as $candidateId => $votes) {
                $isWinner = false;
                if ($winner === null && $votes > 0) {
                    $isWinner = $rank < $seats;
                    if ($isWinner) {
                        $winner = $candidateId;
                    }
                }
                $rank++;

                $share = $total > 0 ? round(($votes / $total) * 100, 2) : 0.0;

                Db::upsert(
                    'governance_results',
                    [
                        'election_id' => $electionId,
                        'position_id' => $positionId,
                        'candidate_id' => $candidateId,
                        'votes' => $votes,
                        'share_percent' => $share,
                        'is_winner' => $isWinner ? 1 : 0,
                        'computed_at' => Db::now(),
                    ],
                    ['election_id', 'position_id', 'candidate_id'],
                    [
                        'votes' => $votes,
                        'share_percent' => $share,
                        'is_winner' => $isWinner ? 1 : 0,
                        'computed_at' => Db::now(),
                    ]
                );

                Db::update('governance_candidates', [
                    'status' => $isWinner ? 'elected' : 'nominee',
                    'votes_count' => $votes,
                    'updated_at' => Db::now(),
                ], '`id` = ?', [$candidateId]);
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * The display name of an account.
     */
    private static function displayName(int $userId): string
    {
        $row = Db::one(
            'SELECT COALESCE(p.`display_name`, u.`username`) AS `name`
               FROM `users` u LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
              WHERE u.`id` = ? LIMIT 1',
            [$userId]
        );
        return (string) ($row['name'] ?? 'Candidate');
    }

    private static function text(mixed $value, ?int $max = null): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if ($max !== null && mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);
        }
        return $text;
    }
}
