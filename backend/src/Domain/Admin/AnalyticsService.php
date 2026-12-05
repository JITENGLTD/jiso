<?php
declare(strict_types=1);

namespace App\Domain\Admin;

use App\Core\Db;

/**
 * The business dashboard.
 *
 * PERFORMANCE CONTRACT
 * --------------------
 * A dashboard request must be fast on shared hosting, so this service NEVER
 * runs a heavy aggregate over the live tables. It reads the pre-aggregated
 * rows in `analytics_daily` (written by the nightly cron job) for the
 * requested range and for the previous period of the same length, and derives
 * the percentage change from the two.
 *
 * Only when the requested range has no aggregated data yet does the service
 * fall back to the live tables - and even then every query is wrapped in a
 * hard LIMIT so a busy database cannot stall the request. A fallback result
 * is always marked with "estimated": true.
 */
final class AnalyticsService
{
    /* ------------------------------------------------------------------ */
    /* Metric keys (the `metric_key` column of analytics_daily)             */
    /* ------------------------------------------------------------------ */

    public const M_ACTIVE_USERS = 'active_users';
    public const M_ACTIVE_USERS_WEEKLY = 'active_users_weekly';
    public const M_ACTIVE_USERS_MONTHLY = 'active_users_monthly';
    public const M_SIGNUPS = 'signups';
    public const M_PAYING_USERS = 'paying_users';
    public const M_RETENTION_D1 = 'retention_d1';
    public const M_RETENTION_D7 = 'retention_d7';
    public const M_RETENTION_D30 = 'retention_d30';
    public const M_MESSAGES = 'messages';
    public const M_CALL_MINUTES = 'call_minutes';
    public const M_CALL_COUNT = 'call_count';
    public const M_POSTS = 'posts';
    public const M_COMMENTS = 'comments';
    public const M_STATUS_VIEWS = 'status_views';
    public const M_REVENUE_MINOR = 'revenue_minor';
    public const M_COIN_SALES_UNITS = 'coin_sales_units';
    public const M_COMMISSIONS_UNITS = 'commissions_units';
    public const M_REFERRAL_PAYOUT_UNITS = 'referral_payout_units';
    public const M_CREATOR_PAYOUT_UNITS = 'creator_payout_units';
    public const M_REFUNDS_MINOR = 'refunds_minor';
    public const M_COINS_IN_CIRCULATION = 'coins_in_circulation';
    public const M_CASH_RECEIVED_MINOR = 'cash_received_minor';
    public const M_REQUESTS_PER_MINUTE = 'requests_per_minute';
    public const M_SLOW_QUERIES = 'slow_queries';
    public const M_API_RESPONSE_MS = 'api_response_ms';
    public const M_ERROR_RATE = 'error_rate';
    public const M_TURN_MINUTES = 'turn_minutes';
    public const M_COST_PER_ACTIVE_USER = 'cost_per_active_user_minor';
    public const M_REPORTS = 'reports';
    public const M_DISPUTES = 'disputes';
    public const M_FLAGGED_DUPLICATES = 'flagged_duplicates';
    public const M_BANS = 'bans';
    public const M_SUSPECTED_FRAUD = 'suspected_fraud';

    /** Metric key of the ranked creator list. */
    public const M_TOP_CREATORS = 'top_creators';
    /** Metric key of the ranked premium item list. */
    public const M_TOP_PREMIUM_ITEMS = 'top_premium_items';
    /** Metric key of the ranked group list. */
    public const M_TOP_GROUPS = 'top_groups';
    /** Metric key of the feature usage ranking. */
    public const M_FEATURE_USAGE = 'feature_usage';
    /** Metric key of the peak hours ranking. */
    public const M_PEAK_HOUR = 'peak_hour';
    /** Metric key of the storage figures. */
    public const M_STORAGE_BYTES = 'storage_bytes';

    /* Dimensioned metrics (the `dimension` column holds the grouping). */
    public const D_STORAGE = 'feature';
    public const D_STORAGE_USER = 'user';
    public const D_FEATURE_USAGE = 'feature';
    public const D_PEAK_HOUR = 'hour';
    public const D_TOP_CREATOR = 'creator';
    public const D_TOP_PREMIUM = 'premium_item';
    public const D_TOP_GROUP = 'group';

    /** The longest range the dashboard accepts (one year). */
    public const MAX_DAYS = 366;

    /** Hard ceiling for every live fallback query. */
    private const SCAN_LIMIT = 20000;

    /** Ceiling for the ranked lists (top creators, top groups, ...). */
    private const LIST_LIMIT = 10;

    /* ------------------------------------------------------------------ */
    /* Public API                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * The whole dashboard.
     *
     * @return array<string,mixed>
     */
    public static function dashboard(string $from, string $to, bool $compare = true): array
    {
        $range = self::resolveRange($from, $to);

        $current = self::readTotals($range['from_date'], $range['to_date']);
        $previous = $compare
            ? self::readTotals($range['prev_from_date'], $range['prev_to_date'])
            : [];

        $estimated = false;
        if ($current === []) {
            // No cron job has aggregated this range yet: fall back to a
            // bounded live read and say so.
            $current = self::liveTotals($range['from_ts'], $range['to_ts']);
            $previous = $compare
                ? self::liveTotals($range['prev_from_ts'], $range['prev_to_ts'])
                : [];
            $estimated = true;
        }

        $sections = self::buildSections($current, $previous, $range, $estimated);

        return [
            'range' => [
                'from' => $range['from_date'],
                'to' => $range['to_date'],
                'days' => $range['days'],
                'previous' => [
                    'from' => $range['prev_from_date'],
                    'to' => $range['prev_to_date'],
                ],
            ],
            'compared' => $compare,
            'estimated' => $estimated,
            'source' => $estimated ? 'live_limited' : 'analytics_daily',
            'generated_at' => Db::now(),
            'sections' => $sections,
        ];
    }

    /**
     * The headline numbers shown on the admin dashboard.
     *
     * @return array<string,mixed>
     */
    public static function headline(): array
    {
        $range = self::resolveRange(gmdate('Y-m-d', strtotime('-29 days')), gmdate('Y-m-d'));

        $totals = self::readTotals($range['from_date'], $range['to_date']);
        $estimated = false;
        if ($totals === []) {
            $totals = self::liveTotals($range['from_ts'], $range['to_ts']);
            $estimated = true;
        }

        return [
            'users_total' => self::value($totals, 'users_total', self::liveUserCount()),
            'users_dau' => self::value($totals, self::M_ACTIVE_USERS),
            'users_mau' => self::value($totals, self::M_ACTIVE_USERS_MONTHLY),
            'new_signups' => self::value($totals, self::M_SIGNUPS),
            'messages' => self::value($totals, self::M_MESSAGES),
            'calls' => self::value($totals, self::M_CALL_COUNT),
            'call_minutes' => self::value($totals, self::M_CALL_MINUTES),
            'posts' => self::value($totals, self::M_POSTS),
            'revenue_minor' => self::value($totals, self::M_REVENUE_MINOR),
            'coins_in_circulation' => self::value($totals, self::M_COINS_IN_CIRCULATION, self::liveCirculatingCoins()),
            'open_reports' => self::liveOpenReports(),
            'storage_bytes' => self::value($totals, 'storage_bytes', self::liveStorageBytes()),
            'estimated' => $estimated,
            'range' => ['from' => $range['from_date'], 'to' => $range['to_date']],
        ];
    }

    /**
     * Flatten the dashboard into CSV rows (one row per metric).
     *
     * @return array<int,array<int,string>>
     */
    public static function csvRows(string $from, string $to): array
    {
        $dashboard = self::dashboard($from, $to, true);
        $rows = [['section', 'metric', 'label', 'value', 'unit', 'previous', 'change_pct', 'estimated', 'insight', 'drilldown_endpoint']];

        foreach ($dashboard['sections'] as $sectionKey => $section) {
            foreach ($section['metrics'] as $metric) {
                $rows[] = [
                    (string) $sectionKey,
                    (string) $metric['key'],
                    (string) $metric['label'],
                    self::formatNumber((float) $metric['value']),
                    (string) $metric['unit'],
                    $metric['previous'] === null ? '' : self::formatNumber((float) $metric['previous']),
                    $metric['change_pct'] === null ? '' : self::formatNumber((float) $metric['change_pct']) . '%',
                    $dashboard['estimated'] ? 'yes' : 'no',
                    (string) $metric['insight'],
                    (string) ($metric['drilldown']['endpoint'] ?? ''),
                ];
            }
        }

        return $rows;
    }

    /* ------------------------------------------------------------------ */
    /* Section builders                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<string,float> $current
     * @param array<string,float> $previous
     * @param array<string,mixed>  $range
     * @return array<string,array<string,mixed>>
     */
    private static function buildSections(array $current, array $previous, array $range, bool $estimated): array
    {
        $sections = [];

        /* --- Audience ------------------------------------------------- */
        $signups = self::value($current, self::M_SIGNUPS);
        $paying = self::value($current, self::M_PAYING_USERS);
        $conversion = $signups > 0 ? round(($paying / $signups) * 100, 2) : 0.0;

        $sections['audience'] = [
            'key' => 'audience',
            'title' => 'Audience',
            'metrics' => [
                self::metric(self::M_ACTIVE_USERS, 'Daily active users', self::value($current, self::M_ACTIVE_USERS), self::previous($previous, self::M_ACTIVE_USERS), 'users', $range),
                self::metric(self::M_ACTIVE_USERS_WEEKLY, 'Weekly active users', self::value($current, self::M_ACTIVE_USERS_WEEKLY), self::previous($previous, self::M_ACTIVE_USERS_WEEKLY), 'users', $range),
                self::metric(self::M_ACTIVE_USERS_MONTHLY, 'Monthly active users', self::value($current, self::M_ACTIVE_USERS_MONTHLY), self::previous($previous, self::M_ACTIVE_USERS_MONTHLY), 'users', $range),
                self::metric(self::M_SIGNUPS, 'New signups', $signups, self::previous($previous, self::M_SIGNUPS), 'users', $range),
                self::metric(self::M_PAYING_USERS, 'Paying users', $paying, self::previous($previous, self::M_PAYING_USERS), 'users', $range),
                self::metric('conversion_to_paying', 'Signups that became paying users', $conversion, null, 'percent', $range, 'The share of new accounts that bought coins at least once.'),
                self::metric(self::M_RETENTION_D1, 'Day 1 retention', self::value($current, self::M_RETENTION_D1), self::previous($previous, self::M_RETENTION_D1), 'percent', $range),
                self::metric(self::M_RETENTION_D7, 'Day 7 retention', self::value($current, self::M_RETENTION_D7), self::previous($previous, self::M_RETENTION_D7), 'percent', $range),
                self::metric(self::M_RETENTION_D30, 'Day 30 retention', self::value($current, self::M_RETENTION_D30), self::previous($previous, self::M_RETENTION_D30), 'percent', $range),
            ],
            'insight' => self::sectionInsight('audience', $current, $previous),
            'lists' => [],
        ];

        /* --- Revenue -------------------------------------------------- */
        $revenue = self::value($current, self::M_REVENUE_MINOR);
        $circulation = self::value($current, self::M_COINS_IN_CIRCULATION);
        $cash = self::value($current, self::M_CASH_RECEIVED_MINOR);
        $sold = self::value($current, self::M_COIN_SALES_UNITS);
        $unitPrice = $sold > 0 ? $cash / $sold : 0.0;
        $liability = $circulation * $unitPrice;
        $arpu = self::value($current, self::M_ACTIVE_USERS) > 0
            ? round($revenue / self::value($current, self::M_ACTIVE_USERS), 2)
            : 0.0;

        $sections['revenue'] = [
            'key' => 'revenue',
            'title' => 'Revenue and coins',
            'metrics' => [
                self::metric(self::M_REVENUE_MINOR, 'Revenue received', $revenue, self::previous($previous, self::M_REVENUE_MINOR), 'minor', $range),
                self::metric(self::M_COIN_SALES_UNITS, 'Coins sold', $sold, self::previous($previous, self::M_COIN_SALES_UNITS), 'units', $range),
                self::metric(self::M_COMMISSIONS_UNITS, 'Commissions earned', self::value($current, self::M_COMMISSIONS_UNITS), self::previous($previous, self::M_COMMISSIONS_UNITS), 'units', $range),
                self::metric(self::M_REFERRAL_PAYOUT_UNITS, 'Referral payouts', self::value($current, self::M_REFERRAL_PAYOUT_UNITS), self::previous($previous, self::M_REFERRAL_PAYOUT_UNITS), 'units', $range),
                self::metric(self::M_CREATOR_PAYOUT_UNITS, 'Creator payouts', self::value($current, self::M_CREATOR_PAYOUT_UNITS), self::previous($previous, self::M_CREATOR_PAYOUT_UNITS), 'units', $range),
                self::metric(self::M_REFUNDS_MINOR, 'Refunds', self::value($current, self::M_REFUNDS_MINOR), self::previous($previous, self::M_REFUNDS_MINOR), 'minor', $range),
                self::metric(self::M_COINS_IN_CIRCULATION, 'Coins in circulation', $circulation, self::previous($previous, self::M_COINS_IN_CIRCULATION), 'units', $range),
                self::metric(self::M_CASH_RECEIVED_MINOR, 'Cash received', $cash, self::previous($previous, self::M_CASH_RECEIVED_MINOR), 'minor', $range),
                self::metric('coin_liability_minor', 'Coin liability (circulation valued at the average sale price)', $liability, null, 'minor', $range, 'What the platform would owe back if every coin in circulation were refunded at the average sale price.'),
                self::metric('arpu_minor', 'Average revenue per active user', $arpu, null, 'minor', $range, 'Revenue divided by daily active users.'),
            ],
            'insight' => self::liabilityInsight($liability, $cash),
            'lists' => [],
        ];

        /* --- Engagement ------------------------------------------------ */
        $sections['engagement'] = [
            'key' => 'engagement',
            'title' => 'Engagement',
            'metrics' => [
                self::metric(self::M_MESSAGES, 'Messages sent', self::value($current, self::M_MESSAGES), self::previous($previous, self::M_MESSAGES), 'messages', $range),
                self::metric(self::M_CALL_MINUTES, 'Call minutes', self::value($current, self::M_CALL_MINUTES), self::previous($previous, self::M_CALL_MINUTES), 'minutes', $range),
                self::metric(self::M_CALL_COUNT, 'Calls', self::value($current, self::M_CALL_COUNT), self::previous($previous, self::M_CALL_COUNT), 'calls', $range),
                self::metric(self::M_POSTS, 'Posts published', self::value($current, self::M_POSTS), self::previous($previous, self::M_POSTS), 'posts', $range),
                self::metric(self::M_COMMENTS, 'Comments written', self::value($current, self::M_COMMENTS), self::previous($previous, self::M_COMMENTS), 'comments', $range),
                self::metric(self::M_STATUS_VIEWS, 'Status views', self::value($current, self::M_STATUS_VIEWS), self::previous($previous, self::M_STATUS_VIEWS), 'views', $range),
            ],
            'insight' => self::sectionInsight('engagement', $current, $previous),
            'lists' => [
                'feature_usage' => self::rankedList(self::M_FEATURE_USAGE, self::D_FEATURE_USAGE, $range),
                'peak_hours' => self::rankedList(self::M_PEAK_HOUR, self::D_PEAK_HOUR, $range),
            ],
        ];

        /* --- Creators -------------------------------------------------- */
        $sections['creators'] = [
            'key' => 'creators',
            'title' => 'Creators and groups',
            'metrics' => [],
            'insight' => 'Who earns the most on the platform right now.',
            'lists' => [
                'top_creators' => self::rankedList(self::M_TOP_CREATORS, self::D_TOP_CREATOR, $range),
                'top_premium_items' => self::rankedList(self::M_TOP_PREMIUM_ITEMS, self::D_TOP_PREMIUM, $range),
                'top_groups' => self::rankedList(self::M_TOP_GROUPS, self::D_TOP_GROUP, $range),
            ],
        ];

        /* --- Resources ------------------------------------------------- */
        $storageTotal = self::value($current, 'storage_bytes');
        $storagePrev = self::previous($previous, 'storage_bytes');

        $sections['resources'] = [
            'key' => 'resources',
            'title' => 'Host and cost',
            'metrics' => [
                self::metric(self::M_STORAGE_BYTES, 'Storage used', $storageTotal, $storagePrev, 'bytes', $range),
                self::metric(self::M_REQUESTS_PER_MINUTE, 'Requests per minute', self::value($current, self::M_REQUESTS_PER_MINUTE), self::previous($previous, self::M_REQUESTS_PER_MINUTE), 'requests', $range),
                self::metric(self::M_SLOW_QUERIES, 'Slow queries', self::value($current, self::M_SLOW_QUERIES), self::previous($previous, self::M_SLOW_QUERIES), 'queries', $range),
                self::metric(self::M_API_RESPONSE_MS, 'Average API response time', self::value($current, self::M_API_RESPONSE_MS), self::previous($previous, self::M_API_RESPONSE_MS), 'ms', $range),
                self::metric(self::M_ERROR_RATE, 'Error rate', self::value($current, self::M_ERROR_RATE), self::previous($previous, self::M_ERROR_RATE), 'percent', $range),
                self::metric(self::M_TURN_MINUTES, 'TURN relay minutes', self::value($current, self::M_TURN_MINUTES), self::previous($previous, self::M_TURN_MINUTES), 'minutes', $range, 'Minutes relayed through the TURN servers - this is the biggest controllable call cost.'),
                self::metric(self::M_COST_PER_ACTIVE_USER, 'Cost per active user', self::value($current, self::M_COST_PER_ACTIVE_USER), self::previous($previous, self::M_COST_PER_ACTIVE_USER), 'minor', $range),
            ],
            'insight' => self::storageInsight($storageTotal, $storagePrev),
            'lists' => [
                'storage_by_feature' => self::rankedList(self::M_STORAGE_BYTES, self::D_STORAGE, $range),
                'storage_by_user' => self::rankedList(self::M_STORAGE_BYTES, self::D_STORAGE_USER, $range),
            ],
        ];

        /* --- Trust and safety ------------------------------------------ */
        $sections['trust_safety'] = [
            'key' => 'trust_safety',
            'title' => 'Trust and safety',
            'metrics' => [
                self::metric(self::M_REPORTS, 'Reports filed', self::value($current, self::M_REPORTS), self::previous($previous, self::M_REPORTS), 'reports', $range),
                self::metric(self::M_DISPUTES, 'Ownership disputes', self::value($current, self::M_DISPUTES), self::previous($previous, self::M_DISPUTES), 'disputes', $range),
                self::metric(self::M_FLAGGED_DUPLICATES, 'Flagged duplicate content', self::value($current, self::M_FLAGGED_DUPLICATES), self::previous($previous, self::M_FLAGGED_DUPLICATES), 'items', $range),
                self::metric(self::M_BANS, 'Accounts banned', self::value($current, self::M_BANS), self::previous($previous, self::M_BANS), 'accounts', $range),
                self::metric(self::M_SUSPECTED_FRAUD, 'Suspected fraud cases', self::value($current, self::M_SUSPECTED_FRAUD), self::previous($previous, self::M_SUSPECTED_FRAUD), 'cases', $range),
            ],
            'insight' => self::sectionInsight('trust_safety', $current, $previous),
            'lists' => [],
        ];

        return $sections;
    }

    /**
     * Build one metric entry with its plain-language insight and its
     * drill-down reference.
     *
     * @param array<string,mixed> $range
     * @return array<string,mixed>
     */
    private static function metric(string $key, string $label, float $value, ?float $previous, string $unit, array $range, ?string $explanation = null): array
    {
        $change = null;
        if ($previous !== null && $previous != 0.0) {
            $change = round((($value - $previous) / abs($previous)) * 100, 1);
        }

        $insight = $explanation ?? self::trendInsight($label, $value, $previous, $change, $unit);

        return [
            'key' => $key,
            'label' => $label,
            'value' => round($value, 4),
            'previous' => $previous === null ? null : round($previous, 4),
            'change_pct' => $change,
            'unit' => $unit,
            'insight' => $insight,
            'drilldown' => [
                'endpoint' => '/api/v1/admin/analytics',
                'params' => [
                    'from' => $range['from_date'],
                    'to' => $range['to_date'],
                    'metric' => $key,
                ],
            ],
        ];
    }

    /**
     * A plain-language sentence describing a trend.
     */
    private static function trendInsight(string $label, float $value, ?float $previous, ?float $change, string $unit): string
    {
        $formatted = self::formatNumber($value);
        if ($previous === null) {
            return sprintf('%s: %s in this period (no comparable data for the previous period).', $label, $formatted);
        }
        if ($change === null) {
            return sprintf('%s: %s in this period; the previous period was empty, so there is nothing to compare against.', $label, $formatted);
        }
        $direction = $change > 0 ? 'grew' : ($change < 0 ? 'fell' : 'stayed flat');
        if ($change == 0.0) {
            return sprintf('%s stayed flat at %s compared with the previous period.', $label, $formatted);
        }
        return sprintf(
            '%s %s by %s%% (%s to %s) compared with the previous period.',
            $label,
            $direction,
            self::formatNumber(abs($change)),
            self::formatNumber($previous),
            $formatted
        );
    }

    /**
     * The section summary line.
     *
     * @param array<string,float> $current
     * @param array<string,float> $previous
     */
    private static function sectionInsight(string $section, array $current, array $previous): string
    {
        return match ($section) {
            'audience' => sprintf(
                '%s new accounts signed up in this period and %s people were active today.',
                self::formatNumber(self::value($current, self::M_SIGNUPS)),
                self::formatNumber(self::value($current, self::M_ACTIVE_USERS))
            ),
            'engagement' => sprintf(
                '%s messages and %s call minutes were produced in this period.',
                self::formatNumber(self::value($current, self::M_MESSAGES)),
                self::formatNumber(self::value($current, self::M_CALL_MINUTES))
            ),
            'trust_safety' => sprintf(
                '%s reports were filed, %s ownership disputes are open and %s accounts were banned.',
                self::formatNumber(self::value($current, self::M_REPORTS)),
                self::formatNumber(self::value($current, self::M_DISPUTES)),
                self::formatNumber(self::value($current, self::M_BANS))
            ),
            default => 'Figures for this period compared with the previous one.',
        };
    }

    /**
     * The coin liability line: circulation versus the cash behind it.
     */
    private static function liabilityInsight(float $liability, float $cash): string
    {
        if ($liability <= 0.0) {
            return 'No coins are in circulation, so there is no coin liability to cover.';
        }
        $covered = $cash >= $liability;
        $gap = abs($cash - $liability);
        return $covered
            ? sprintf('The cash received (%s) covers the coin liability (%s) with %s to spare.', self::formatNumber($cash), self::formatNumber($liability), self::formatNumber($gap))
            : sprintf('The cash received (%s) does not cover the coin liability (%s) - %s short.', self::formatNumber($cash), self::formatNumber($liability), self::formatNumber($gap));
    }

    /**
     * The storage line: growth compared with what storage earns.
     *
     * @param array<string,mixed> $range
     */
    private static function storageInsight(float $total, ?float $previous): string
    {
        if ($previous === null || $previous <= 0.0) {
            return sprintf('Storage used is %s bytes; there is no comparable figure for the previous period.', self::formatNumber($total));
        }
        $growth = round((($total - $previous) / $previous) * 100, 1);
        if ($growth > 0) {
            return sprintf('Storage grew %s%% since the previous period (%s to %s bytes) - check the storage breakdown to see which feature is responsible.', self::formatNumber($growth), self::formatNumber($previous), self::formatNumber($total));
        }
        return sprintf('Storage changed by %s%% since the previous period (%s bytes now).', self::formatNumber($growth), self::formatNumber($total));
    }

    /**
     * A ranked list (top creators, top groups, peak hours, ...).
     *
     * @param array<string,mixed> $range
     * @return array<string,mixed>
     */
    private static function rankedList(string $metricKey, string $dimension, array $range): array
    {
        $rows = self::readDimension($range['from_date'], $range['to_date'], $metricKey, $dimension, self::LIST_LIMIT);

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'dimension_value' => (string) $row['dimension_value'],
                'value' => (float) $row['value'],
            ];
        }

        return [
            'metric_key' => $metricKey,
            'dimension' => $dimension,
            'items' => $items,
            'insight' => $items === []
                ? 'No data has been aggregated for this list yet.'
                : sprintf('%s leads this list with %s.', (string) $items[0]['dimension_value'], self::formatNumber((float) $items[0]['value'])),
            'drilldown' => [
                'endpoint' => '/api/v1/admin/analytics',
                'params' => [
                    'from' => $range['from_date'],
                    'to' => $range['to_date'],
                    'metric' => $metricKey,
                    'dimension' => $dimension,
                ],
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Reading the aggregated rows                                          */
    /* ------------------------------------------------------------------ */

    /**
     * The summed totals of every metric in a range.
     *
     * @return array<string,float>
     */
    private static function readTotals(string $fromDate, string $toDate): array
    {
        try {
            $rows = Db::all(
                'SELECT `metric_key`, COALESCE(SUM(`value`), 0) AS `total`
                 FROM `analytics_daily`
                 WHERE `metric_date` >= ? AND `metric_date` <= ? AND `dimension` = ?
                 GROUP BY `metric_key`',
                [$fromDate, $toDate, 'total']
            );
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['metric_key']] = (float) $row['total'];
        }
        return $out;
    }

    /**
     * One ranked dimension of one metric.
     *
     * @return array<int,array{dimension_value:string,value:float}>
     */
    private static function readDimension(string $fromDate, string $toDate, string $metricKey, string $dimension, int $limit): array
    {
        try {
            $rows = Db::all(
                'SELECT `dimension_value`, COALESCE(SUM(`value`), 0) AS `total`
                 FROM `analytics_daily`
                 WHERE `metric_date` >= ? AND `metric_date` <= ? AND `metric_key` = ? AND `dimension` = ?
                 GROUP BY `dimension_value`
                 ORDER BY `total` DESC
                 LIMIT ?',
                [$fromDate, $toDate, $metricKey, $dimension, $limit]
            );
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = ['dimension_value' => (string) $row['dimension_value'], 'value' => (float) $row['total']];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The bounded live fallback                                            */
    /* ------------------------------------------------------------------ */

    /**
     * A light, LIMIT-bounded read of the live tables.
     *
     * @return array<string,float>
     */
    private static function liveTotals(string $fromTs, string $toTs): array
    {
        $totals = [];

        $totals[self::M_SIGNUPS] = (float) self::boundedCount(
            'SELECT `id` FROM `users` WHERE `created_at` >= ? AND `created_at` <= ? AND `deleted_at` IS NULL',
            [$fromTs, $toTs]
        );
        $totals['users_total'] = (float) self::liveUserCount();

        $totals[self::M_ACTIVE_USERS] = (float) self::boundedCount(
            'SELECT DISTINCT `sender_id` FROM `messages` WHERE `created_at` >= ? AND `created_at` <= ? AND `sender_id` IS NOT NULL',
            [$fromTs, $toTs]
        );
        $totals[self::M_MESSAGES] = (float) self::boundedCount(
            'SELECT `id` FROM `messages` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_POSTS] = (float) self::boundedCount(
            'SELECT `id` FROM `posts` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_COMMENTS] = (float) self::boundedCount(
            'SELECT `id` FROM `comments` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_STATUS_VIEWS] = (float) self::boundedCount(
            'SELECT `id` FROM `status_views` WHERE `viewed_at` >= ? AND `viewed_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_CALL_COUNT] = (float) self::boundedCount(
            'SELECT `id` FROM `call_logs` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_CALL_MINUTES] = (float) (self::boundedSum(
            'SELECT `duration_seconds` FROM `call_logs` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        ) / 60);

        $totals[self::M_REVENUE_MINOR] = (float) self::boundedSum(
            'SELECT `amount_minor` FROM `payments` WHERE `status` = ? AND `paid_at` >= ? AND `paid_at` <= ?',
            ['paid', $fromTs, $toTs]
        );
        $totals[self::M_CASH_RECEIVED_MINOR] = $totals[self::M_REVENUE_MINOR];
        $totals[self::M_COIN_SALES_UNITS] = (float) self::boundedSum(
            'SELECT `coins` FROM `payments` WHERE `status` = ? AND `paid_at` >= ? AND `paid_at` <= ?',
            ['paid', $fromTs, $toTs]
        );
        $totals[self::M_PAYING_USERS] = (float) self::boundedCount(
            'SELECT DISTINCT `user_id` FROM `payments` WHERE `status` = ? AND `paid_at` >= ? AND `paid_at` <= ?',
            ['paid', $fromTs, $toTs]
        );

        $totals[self::M_REPORTS] = (float) self::boundedCount(
            'SELECT `id` FROM `reports` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_DISPUTES] = (float) self::boundedCount(
            'SELECT `id` FROM `disputes` WHERE `created_at` >= ? AND `created_at` <= ?',
            [$fromTs, $toTs]
        );
        $totals[self::M_BANS] = (float) self::boundedCount(
            'SELECT `id` FROM `users` WHERE `status` = ? AND `updated_at` >= ? AND `updated_at` <= ?',
            ['banned', $fromTs, $toTs]
        );

        $totals['storage_bytes'] = (float) self::liveStorageBytes();
        $totals[self::M_COINS_IN_CIRCULATION] = (float) self::liveCirculatingCoins();
        $totals[self::M_SLOW_QUERIES] = (float) self::boundedCount(
            'SELECT `id` FROM `slow_queries` WHERE `captured_at` >= ? AND `captured_at` <= ?',
            [$fromTs, $toTs]
        );

        return $totals;
    }

    /**
     * Count the rows of a query without ever scanning more than the limit.
     *
     * @param array<int,mixed> $params
     */
    private static function boundedCount(string $innerSql, array $params, int $limit = self::SCAN_LIMIT): int
    {
        try {
            return (int) Db::val(
                sprintf('SELECT COUNT(*) FROM (%s LIMIT %d) t', $innerSql, $limit),
                $params,
                0
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Sum a column without ever scanning more than the limit rows.
     *
     * @param array<int,mixed> $params
     */
    private static function boundedSum(string $innerSql, array $params, int $limit = self::SCAN_LIMIT): float
    {
        try {
            return (float) Db::val(
                sprintf('SELECT COALESCE(SUM(`v`), 0) FROM (%s LIMIT %d) t', $innerSql, $limit),
                $params,
                0
            );
        } catch (\Throwable) {
            return 0.0;
        }
    }

    private static function liveUserCount(): int
    {
        try {
            return (int) Db::val(
                sprintf('SELECT COUNT(*) FROM (SELECT `id` FROM `users` WHERE `deleted_at` IS NULL LIMIT %d) t', self::SCAN_LIMIT),
                [],
                0
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function liveOpenReports(): int
    {
        try {
            return (int) Db::val(
                sprintf('SELECT COUNT(*) FROM (SELECT `id` FROM `reports` WHERE `status` IN (?, ?) LIMIT %d) t', 'open', 'in_review', self::SCAN_LIMIT),
                [],
                0
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function liveStorageBytes(): float
    {
        try {
            return (float) Db::val(
                sprintf('SELECT COALESCE(SUM(`size_bytes`), 0) FROM (SELECT `size_bytes` FROM `media` WHERE `deleted_at` IS NULL LIMIT %d) t', self::SCAN_LIMIT),
                [],
                0
            );
        } catch (\Throwable) {
            return 0.0;
        }
    }

    private static function liveCirculatingCoins(): float
    {
        try {
            return (float) Db::val(
                sprintf(
                    'SELECT COALESCE(SUM(CASE WHEN `direction` = \'credit\' THEN `amount_units` ELSE -`amount_units` END), 0)
                     FROM (SELECT `direction`, `amount_units` FROM `ledger_entries` WHERE `account` = ? AND `currency` = ? LIMIT %d) t',
                    self::SCAN_LIMIT
                ),
                ['platform:coins', 'COIN'],
                0
            );
        } catch (\Throwable) {
            return 0.0;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Normalise the requested range and work out the previous period.
     *
     * @return array<string,mixed>
     */
    private static function resolveRange(string $from, string $to): array
    {
        $from = self::normaliseDate($from, gmdate('Y-m-d', strtotime('-29 days')));
        $to = self::normaliseDate($to, gmdate('Y-m-d'));

        $fromDate = new \DateTimeImmutable($from . ' 00:00:00', new \DateTimeZone('UTC'));
        $toDate = new \DateTimeImmutable($to . ' 23:59:59', new \DateTimeZone('UTC'));

        if ($fromDate > $toDate) {
            $fromDate = $toDate;
            $from = $fromDate->format('Y-m-d');
        }

        $days = (int) $fromDate->diff($toDate)->days + 1;
        $clamped = false;
        if ($days > self::MAX_DAYS) {
            $fromDate = $toDate->modify('-' . (self::MAX_DAYS - 1) . ' days');
            $from = $fromDate->format('Y-m-d');
            $days = self::MAX_DAYS;
            $clamped = true;
        }

        $prevTo = $fromDate->modify('-1 day');
        $prevFrom = $prevTo->modify('-' . ($days - 1) . ' days');

        return [
            'from_date' => $from,
            'to_date' => $to,
            'from_ts' => $fromDate->format('Y-m-d H:i:s'),
            'to_ts' => $toDate->format('Y-m-d H:i:s'),
            'days' => $days,
            'prev_from_date' => $prevFrom->format('Y-m-d'),
            'prev_to_date' => $prevTo->format('Y-m-d'),
            'prev_from_ts' => $prevFrom->format('Y-m-d 00:00:00'),
            'prev_to_ts' => $prevTo->format('Y-m-d 23:59:59'),
            'clamped' => $clamped,
        ];
    }

    private static function normaliseDate(string $value, string $fallback): string
    {
        $value = trim($value);
        if ($value === '') {
            return $fallback;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? $fallback : gmdate('Y-m-d', $timestamp);
    }

    /**
     * A metric value, 0.0 when the metric was not recorded.
     *
     * @param array<string,float> $totals
     */
    private static function value(array $totals, string $key, float $default = 0.0): float
    {
        if (!array_key_exists($key, $totals)) {
            return $default;
        }
        return (float) $totals[$key];
    }

    /**
     * The same metric for the previous period - null when it was not
     * recorded, so the dashboard can say "no comparable data".
     *
     * @param array<string,float> $totals
     */
    private static function previous(array $totals, string $key): ?float
    {
        if (!array_key_exists($key, $totals)) {
            return null;
        }
        return (float) $totals[$key];
    }

    /**
     * A readable number for the insight lines.
     */
    private static function formatNumber(float $value): string
    {
        $abs = abs($value);
        if ($abs >= 1000000000) {
            return rtrim(rtrim(number_format($value / 1000000000, 2), '0'), '.') . 'bn';
        }
        if ($abs >= 1000000) {
            return rtrim(rtrim(number_format($value / 1000000, 2), '0'), '.') . 'm';
        }
        if ($abs >= 10000) {
            return rtrim(rtrim(number_format($value / 1000, 1), '0'), '.') . 'k';
        }
        if (floor($value) === $value) {
            return number_format($value, 0, '.', ',');
        }
        return number_format($value, 2, '.', ',');
    }
}
