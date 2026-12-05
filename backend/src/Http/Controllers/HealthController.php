<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Cache;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\Health\HealthService;

/**
 * The health of the API.
 *
 *   GET /api/v1/health                the public summary
 *   GET /api/v1/health?report=full    the full report, with the token
 *
 * The summary is public on purpose: it is the answer to "is the site up",
 * and it holds nothing that is worth hiding. The full report names the
 * tables, the flags and the endpoints, so it needs the token of
 * HEALTHCHECK_TOKEN.
 *
 * The answer is 503 when the installation cannot serve a request, so that a
 * monitor reads the failure without reading the body.
 */
final class HealthController extends Controller
{
    public function show(Request $request): array
    {
        // The report can be switched off for an installation that does not
        // want it to be asked for.
        if (!Config::bool('HEALTHCHECK_ENABLED', true)) {
            throw HttpException::notFound('There is no health report on this installation.');
        }

        $full = $request->query('report') === 'full';

        // The report is held for a few seconds, so that a monitor that asks
        // every ten seconds does not ask the database every time. The
        // parameter fresh=1 skips the hold, for the operator who wants the
        // state of this very second.
        $fresh = $request->boolQuery('fresh');

        if ($full) {
            self::guard($request);
            $report = $fresh
                ? HealthService::full()
                : Cache::remember('health:full', 5, static fn (): array => HealthService::full());
        } else {
            $report = $fresh
                ? HealthService::summary()
                : Cache::remember('health:summary', 10, static fn (): array => HealthService::summary());
        }

        if (($report['status'] ?? '') === 'down') {
            $report['_status'] = 503;
        }

        return $report;
    }

    /**
     * The full report is only for the operator of the installation.
     *
     * The token is read from the header X-Health-Token or from the query
     * string, so that a monitor can use either.
     *
     * @throws HttpException
     */
    private static function guard(Request $request): void
    {
        $expected = Config::str('HEALTHCHECK_TOKEN', '');
        if ($expected === '') {
            throw HttpException::forbidden(
                'The detailed report is switched off.',
                ['fix' => 'Set HEALTHCHECK_TOKEN in the .env file of the installation.']
            );
        }

        $given = (string) ($request->header('x-health-token') ?? $request->query('token', ''));
        if ($given === '' || !hash_equals($expected, $given)) {
            throw HttpException::forbidden('The token of the health report is wrong or missing.');
        }
    }
}
