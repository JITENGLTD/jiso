<?php
declare(strict_types=1);

namespace App\Domain\Health;

use App\Core\Config;
use App\Core\Db;
use App\Core\Router;
use App\Core\Settings;

/**
 * The health of the API.
 *
 * The report answers one question: can the API serve a request right now,
 * and if it cannot, what is in the way.
 *
 * Two levels:
 *   - the summary is public. It says whether the database answers, whether
 *     the storage can be written, whether the schema is complete and whether
 *     the scheduled jobs still run. It holds no secret and nothing that
 *     identifies a person.
 *   - the full report needs the token of HEALTHCHECK_TOKEN. It adds the
 *     inventory of the endpoints, the state of every feature flag, the check
 *     of every module and the failures of the last day.
 *
 * Every check answers with one of three states:
 *   up     the thing works
 *   warn   the thing works, but something has to be looked at
 *   down   the thing does not work
 *
 * A check that is down and is critical brings the whole report down; a
 * warning only degrades it.
 */
final class HealthService
{
    /** The tables every module of the API needs. */
    private const CORE_TABLES = [
        'users', 'profiles', 'sessions', 'settings', 'feature_flags',
        'conversations', 'conversation_members', 'messages', 'message_receipts',
        'groups', 'group_members', 'posts', 'comments', 'notifications',
        'device_tokens', 'wallets', 'ledger_entries', 'calls', 'rooms',
        'signals', 'statuses', 'media', 'schema_migrations',
    ];

    /** The columns the code of the phone needs. */
    private const CORE_COLUMNS = [
        ['messages', 'client_msg_id'],
        ['messages', 'body_ciphertext'],
        ['messages', 'nonce'],
        ['messages', 'e2e'],
        ['conversation_members', 'last_read_message_id'],
        ['device_tokens', 'platform'],
    ];

    /**
     * The indexes the code depends on.
     *
     * A missing unique index is not a slow query, it is a wrong answer:
     * without the index of the idempotency key the same message can be
     * stored twice, and a session can be stored with the same token.
     */
    private const CORE_INDEXES = [
        ['messages', 'ux_messages_client_msg_id', true],
        ['sessions', 'uq_sessions_refresh', true],
        ['device_tokens', 'uq_device_tokens_token', true],
        ['conversation_members', 'uq_conversation_members', true],
        ['users', 'uq_users_email', true],
        ['users', 'uq_users_username', true],
        ['users', 'uq_users_referral_code', true],
        ['messages', 'ix_messages_conversation', false],
        ['messages', 'ix_messages_sender', false],
        ['messages', 'ix_messages_created', false],
        ['sessions', 'ix_sessions_expires', false],
        ['device_tokens', 'ix_device_tokens_user', false],
        ['conversation_members', 'ix_conversation_members_conv', false],
        ['ledger_entries', 'ix_ledger_txn', false],
        ['ledger_entries', 'ix_ledger_user', false],
    ];

    /**
     * The tables of every module, so that a module with a broken table is
     * named instead of being discovered by a user.
     *
     * @var array<string,array<int,string>>
     */
    private const MODULE_TABLES = [
        'auth'          => ['users', 'sessions', 'profiles', 'verification_codes'],
        'chat'          => ['conversations', 'conversation_members', 'messages', 'message_receipts'],
        'groups'        => ['groups', 'group_members', 'group_media'],
        'feed'          => ['posts', 'comments', 'reactions', 'post_media'],
        'status'        => ['statuses', 'status_media', 'status_replies'],
        'calls'         => ['calls', 'rooms', 'room_participants', 'call_logs', 'signals'],
        'wallet'        => ['wallets', 'ledger_entries', 'payments', 'withdrawals'],
        'premium'       => ['premium_items', 'premium_purchases', 'unlocks'],
        'media'         => ['media', 'message_media'],
        'notifications' => ['notifications', 'notification_settings', 'device_tokens'],
        'encryption'    => ['encryption_keys', 'device_keys'],
        'emergency'     => ['emergency_events', 'emergency_requests', 'emergency_responders'],
        'business'      => ['business_profiles', 'business_products', 'business_staff'],
        'ads'           => ['ad_networks', 'ad_placements', 'ad_campaigns'],
        'origin'        => ['origin_records', 'origin_links', 'quote_links'],
        'reports'       => ['reports', 'report_actions'],
        'presence'      => ['user_presence'],
        'friends'       => ['contacts', 'follows'],
        'settings'      => ['settings', 'feature_flags', 'setting_group_values'],
        'governance'    => ['governance_candidates', 'governance_votes'],
        'broadcast'     => ['broadcasts', 'broadcast_recipients'],
        'rbac'          => ['roles', 'permissions', 'role_permissions', 'user_roles'],
        'analytics'     => ['analytics_daily', 'host_metrics', 'slow_queries'],
        'pages'         => ['pages', 'page_versions', 'page_acceptances'],
    ];

    /** The scheduled jobs of the installation and how late they may be. */
    private const CRON_JOBS = [
        'cleanup'             => 900,
        'process_jobs'        => 900,
        'push_delivery'       => 900,
        'emergency_escalation'=> 3600,
        'recompute_badges'    => 86400,
        'aggregate_analytics' => 86400,
        'ads_settlement'      => 86400,
        'verify_nins'         => 86400,
    ];

    /** The application that serves the request. */
    private const APP_NAME = 'JiSo';

    /* ------------------------------------------------------------------ */
    /* The report                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * The public summary: the answer that anyone may ask for.
     *
     * @return array<string,mixed>
     */
    public static function summary(): array
    {
        $sections = self::sections();

        $report = [
            'status'     => self::overall($sections),
            'checked_at' => gmdate('c'),
            'app'        => self::app(),
        ];

        foreach ($sections as $name => $section) {
            $report[$name] = [
                'status'  => $section['status'],
                'summary' => $section['summary'],
            ] + ($section['public'] ?? []);
        }

        $routes = self::routes();
        $report['endpoints'] = $routes['counts'];

        $log = self::logState();
        $report['last_24_hours'] = $log['counts'];

        return $report;
    }

    /**
     * The full report: everything the summary holds and the detail.
     *
     * @return array<string,mixed>
     */
    public static function full(): array
    {
        $sections = self::sections();

        $report = [
            'status'     => self::overall($sections),
            'checked_at' => gmdate('c'),
            'app'        => self::app(),
            'server'     => self::server(),
        ];

        foreach ($sections as $name => $section) {
            $report[$name] = [
                'status'  => $section['status'],
                'summary' => $section['summary'],
            ] + ($section['detail'] ?? []);
        }

        $report['modules'] = self::modules();
        $routes = self::routes();
        $report['endpoints'] = $routes + self::disabledFlagEndpoints($routes);
        $report['features'] = self::features();
        $report['last_24_hours'] = self::logState();

        return $report;
    }

    /* ------------------------------------------------------------------ */
    /* The checks                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Every check, in the order they are reported.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function sections(): array
    {
        return [
            'database' => self::database(),
            'schema'   => self::schemaState(),
            'storage'  => self::storage(),
            'cron'     => self::cron(),
            'services' => self::services(),
        ];
    }

    /**
     * The state of the whole installation.
     *
     * @param array<string,array<string,mixed>> $sections
     */
    private static function overall(array $sections): string
    {
        $worst = 'healthy';
        foreach ($sections as $section) {
            $status = (string) $section['status'];
            $severity = (string) $section['severity'];
            if ($status === 'down' && $severity === 'critical') {
                return 'down';
            }
            if ($status === 'warn') {
                $worst = 'degraded';
            } elseif ($status === 'down' && $worst === 'healthy') {
                $worst = 'degraded';
            }
        }
        return $worst;
    }

    /**
     * The application and the request.
     *
     * @return array<string,mixed>
     */
    private static function app(): array
    {
        return [
            'name'        => self::APP_NAME,
            'api_version' => 'v1',
            'environment' => Config::str('APP_ENV', 'production'),
            'debug'       => Config::bool('APP_DEBUG', false),
            'php'         => PHP_VERSION,
            'server_time' => gmdate('c'),
            'request_ms'  => round(self::requestMilliseconds(), 2),
        ];
    }

    /**
     * The server itself: the limits the host gives and the extensions the
     * code needs.
     *
     * @return array<string,mixed>
     */
    private static function server(): array
    {
        $extensions = [];
        foreach (['pdo', 'pdo_mysql', 'pdo_sqlite', 'curl', 'openssl', 'gd', 'mbstring', 'fileinfo', 'json'] as $extension) {
            $extensions[$extension] = extension_loaded($extension);
        }

        $storage = self::storagePath();

        return [
            'php_version'        => PHP_VERSION,
            'php_sapi'           => PHP_SAPI,
            'timezone'           => date_default_timezone_get(),
            'memory_limit'       => (string) ini_get('memory_limit'),
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'upload_max_filesize'=> (string) ini_get('upload_max_filesize'),
            'post_max_size'      => (string) ini_get('post_max_size'),
            'extensions'         => $extensions,
            'disk_free_bytes'    => is_dir($storage) ? (int) @disk_free_space($storage) : null,
            'disk_total_bytes'   => is_dir($storage) ? (int) @disk_total_space($storage) : null,
            'running_since'      => self::runningSince(),
        ];
    }

    /**
     * The database: does it answer, how fast, and is it complete.
     *
     * @return array<string,mixed>
     */
    private static function database(): array
    {
        $driver = Db::driver();
        $started = microtime(true);

        try {
            Db::one('SELECT 1');
            $latency = (microtime(true) - $started) * 1000;
            $version = $driver === 'sqlite'
                ? (string) Db::val('SELECT sqlite_version()', [], 'unknown')
                : (string) Db::val('SELECT VERSION()', [], 'unknown');
            $tables = self::tableCount();
            $pending = self::pendingMigrations();

            $status = 'up';
            $summary = 'the database answers in ' . round($latency, 1) . ' ms';
            if ($pending !== []) {
                $status = 'warn';
                $summary = 'the database answers, but ' . count($pending) . ' migration(s) are waiting';
            }

            return [
                'status'   => $status,
                'severity' => 'critical',
                'summary'  => $summary,
                'public'   => [
                    'driver'             => $driver,
                    'latency_ms'         => round($latency, 2),
                    'pending_migrations' => count($pending),
                ],
                'detail'   => [
                    'driver'             => $driver,
                    'server_version'     => $version,
                    'latency_ms'         => round($latency, 2),
                    'tables'             => $tables,
                    'pending_migrations' => $pending,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'status'   => 'down',
                'severity' => 'critical',
                'summary'  => 'the database does not answer',
                'public'   => ['driver' => $driver, 'latency_ms' => null],
                'detail'   => [
                    'driver'         => $driver,
                    'error'          => self::safeError($e),
                    'pending_migrations' => [],
                ],
            ];
        }
    }

    /**
     * The schema: are the tables and the columns the code needs there.
     *
     * @return array<string,mixed>
     */
    private static function schemaState(): array
    {
        $known = self::tableNames();
        $missingTables = [];
        foreach (self::CORE_TABLES as $table) {
            if ($known !== null && !isset($known[$table])) {
                $missingTables[] = $table;
            }
        }

        $columns = self::columnsOf(array_values(array_unique(array_column(self::CORE_COLUMNS, 0))));

        $missingColumns = [];
        foreach (self::CORE_COLUMNS as $pair) {
            [$table, $column] = $pair;
            if ($missingTables !== [] && in_array($table, $missingTables, true)) {
                continue;
            }
            if (!isset($columns[$table][$column])) {
                $missingColumns[] = $table . '.' . $column;
            }
        }

        $indexes = self::indexesOf(array_values(array_unique(array_column(self::CORE_INDEXES, 0))));

        $missingIndexes = [];
        foreach (self::CORE_INDEXES as $index) {
            [$table, $name, $unique] = $index;
            if (!isset($indexes[$table][$name])) {
                $missingIndexes[] = $table . '.' . $name;
            } elseif ($unique && !$indexes[$table][$name]) {
                $missingIndexes[] = $table . '.' . $name . ' (not unique)';
            }
        }

        $pending = self::pendingMigrations();

        if ($missingTables !== []) {
            $status = 'down';
            $summary = count($missingTables) . ' table(s) of the schema are missing';
        } elseif ($missingColumns !== [] || $missingIndexes !== [] || $pending !== []) {
            $status = 'warn';
            $summary = 'the schema is behind the code';
        } else {
            $status = 'up';
            $summary = 'the schema is complete';
        }

        return [
            'status'   => $status,
            'severity' => 'critical',
            'summary'  => $summary,
            'public'   => [
                'missing_tables'  => count($missingTables),
                'missing_columns' => count($missingColumns),
                'missing_indexes' => count($missingIndexes),
            ],
            'detail'   => [
                'missing_tables'  => $missingTables,
                'missing_columns' => $missingColumns,
                'missing_indexes' => $missingIndexes,
                'pending_migrations' => $pending,
                'fix' => ($missingTables !== [] || $missingColumns !== [] || $missingIndexes !== [] || $pending !== [])
                    ? 'php scripts/install.php'
                    : null,
            ],
        ];
    }

    /**
     * The storage: can the application write what it has to write.
     *
     * @return array<string,mixed>
     */
    private static function storage(): array
    {
        $root = self::storagePath();
        $folders = [];
        $writable = true;

        foreach (['logs', 'cache', 'tmp', 'uploads', 'media'] as $folder) {
            $path = $root . '/' . $folder;
            $exists = is_dir($path);
            $canWrite = $exists ? is_writable($path) : false;
            if (!$canWrite) {
                $writable = false;
            }
            $folders[$folder] = [
                'exists'   => $exists,
                'writable' => $canWrite,
            ];
        }

        $free = is_dir($root) ? (int) @disk_free_space($root) : 0;

        $status = $writable ? 'up' : 'down';
        $summary = $writable
            ? 'the storage can be written'
            : 'the storage cannot be written';

        return [
            'status'   => $status,
            'severity' => 'critical',
            'summary'  => $summary,
            'public'   => [
                'writable'    => $writable,
                'free_bytes'  => $free,
            ],
            'detail'   => [
                'writable'    => $writable,
                'folders'     => $folders,
                'free_bytes'  => $free,
                'total_bytes' => is_dir($root) ? (int) @disk_total_space($root) : 0,
            ],
        ];
    }

    /**
     * The scheduled jobs: when did they run for the last time.
     *
     * The heartbeat is the line the job writes in the log when it finishes.
     *
     * @return array<string,mixed>
     */
    private static function cron(): array
    {
        $beats = self::cronBeats();
        $jobs = [];
        $stale = [];

        foreach (self::CRON_JOBS as $job => $maxAge) {
            $last = $beats[$job] ?? null;
            $age = null;
            if ($last !== null) {
                $stamp = strtotime($last);
                $age = $stamp === false ? null : max(0, time() - $stamp);
            }
            $jobs[$job] = [
                'last_run'  => $last,
                'age_seconds' => $age,
                'expected_every' => $maxAge,
                'status'    => ($age === null ? 'never' : ($age <= $maxAge ? 'up' : 'late')),
            ];
            if ($age === null || $age > $maxAge) {
                $stale[] = $job;
            }
        }

        $status = $stale === [] ? 'up' : 'warn';
        $summary = $stale === []
            ? 'the scheduled jobs are running'
            : count($stale) . ' scheduled job(s) have not run in time';

        return [
            'status'   => $status,
            'severity' => 'warning',
            'summary'  => $summary,
            'public'   => [
                'jobs_running' => count($jobs) - count($stale),
                'jobs_total'   => count($jobs),
            ],
            'detail'   => [
                'jobs' => $jobs,
                'late' => $stale,
            ],
        ];
    }

    /**
     * The outside services: the mail, the push to the phones.
     *
     * @return array<string,mixed>
     */
    private static function services(): array
    {
        $mail = Config::str('MAIL_TRANSPORT', 'mail');
        $mailFrom = Config::str('MAIL_FROM_ADDRESS', '');

        $fcmReady = Config::str('FCM_PROJECT_ID', '') !== ''
            && (Config::str('FCM_SERVICE_ACCOUNT_JSON', '') !== ''
                || (Config::str('FCM_CLIENT_EMAIL', '') !== '' && Config::str('FCM_PRIVATE_KEY', '') !== ''));

        $apnsReady = Config::str('APNS_KEY_ID', '') !== ''
            && Config::str('APNS_TEAM_ID', '') !== ''
            && Config::str('APNS_BUNDLE_ID', '') !== ''
            && Config::str('APNS_PRIVATE_KEY', '') !== '';

        $cacheOk = self::cacheProbe();

        $problems = [];
        if ($mail === 'none') {
            $problems[] = 'the mail is switched off';
        }
        if ($mailFrom === '') {
            $problems[] = 'the sender address of the mail is not set';
        }
        if (!$fcmReady) {
            $problems[] = 'the push to Android is not configured';
        }
        if (!$apnsReady) {
            $problems[] = 'the push to iOS is not configured';
        }
        if (!$cacheOk) {
            $problems[] = 'the cache cannot be written';
        }

        $status = $problems === [] ? 'up' : 'warn';
        $summary = $problems === []
            ? 'the outside services are configured'
            : count($problems) . ' service(s) need attention';

        return [
            'status'   => $status,
            'severity' => 'warning',
            'summary'  => $summary,
            'public'   => [
                'mail' => $mail,
                'push_fcm' => $fcmReady ? 'ready' : 'not configured',
                'push_apns' => $apnsReady ? 'ready' : 'not configured',
            ],
            'detail'   => [
                'mail' => [
                    'transport'     => $mail,
                    'from_address'  => $mailFrom !== '',
                ],
                'push' => [
                    'fcm' => $fcmReady ? 'ready' : 'not configured',
                    'apns' => $apnsReady ? 'ready' : 'not configured',
                    'channel' => Config::str('FCM_CHANNEL_ID', ''),
                ],
                'cache' => $cacheOk ? 'writable' : 'not writable',
                'problems' => $problems,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* The detail                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Every module of the API, with the tables it needs and how long the
     * check took.
     *
     * @return array<string,mixed>
     */
    private static function modules(): array
    {
        $known = self::tableNames();
        $out = [];
        foreach (self::MODULE_TABLES as $module => $tables) {
            $missing = [];
            $started = microtime(true);
            $failed = null;

            foreach ($tables as $table) {
                if ($known !== null && !isset($known[$table])) {
                    $missing[] = $table;
                    continue;
                }
                try {
                    Db::one('SELECT 1 FROM ' . Db::quoteIdentifier($table) . ' LIMIT 1');
                } catch (\Throwable $e) {
                    $failed = $table . ': ' . self::safeError($e);
                }
            }

            $latency = (microtime(true) - $started) * 1000;
            $status = 'up';
            if ($failed !== null) {
                $status = 'down';
            } elseif ($missing !== []) {
                $status = 'down';
            }

            $out[$module] = [
                'status'      => $status,
                'tables'      => count($tables),
                'missing'     => $missing,
                'latency_ms'  => round($latency, 2),
                'error'       => $failed,
            ];
        }
        return $out;
    }

    /**
     * The inventory of the endpoints.
     *
     * @return array<string,mixed>
     */
    private static function routes(): array
    {
        $router = self::router();
        $routes = $router->routes();

        $public = [];
        $protected = 0;
        $byModule = [];
        $byFlag = [];

        foreach ($routes as $route) {
            $options = $route['options'];
            $method = (string) $route['method'];
            $path = (string) $route['path'];

            if ((bool) ($options['auth'] ?? false)) {
                $protected++;
            } else {
                $public[] = $method . ' ' . $path;
            }

            $module = self::moduleOf($path);
            $byModule[$module] = ($byModule[$module] ?? 0) + 1;

            foreach ((array) ($options['features'] ?? []) as $flag) {
                $byFlag[$flag] = ($byFlag[$flag] ?? 0) + 1;
            }
        }

        return [
            'counts' => [
                'total'    => count($routes),
                'public'   => count($public),
                'protected'=> $protected,
                'modules'  => count($byModule),
                'flags'    => count($byFlag),
            ],
            'by_module' => $byModule,
            'by_flag'   => $byFlag,
            'public_endpoints' => $public,
        ];
    }

    /**
     * The endpoints that sit behind a feature flag which is switched off.
     *
     * @param array<string,mixed> $routes
     * @return array<string,mixed>
     */
    private static function disabledFlagEndpoints(array $routes): array
    {
        $flags = self::features();
        $disabled = [];
        foreach ((array) ($routes['by_flag'] ?? []) as $flag => $count) {
            if (!($flags['flags'][$flag]['enabled'] ?? false)) {
                $disabled[$flag] = $count;
            }
        }

        return [
            'endpoints_behind_a_disabled_flag' => $disabled,
            'flags_disabled' => count($disabled),
        ];
    }

    /**
     * Every feature flag and the state it is in.
     *
     * @return array<string,mixed>
     */
    private static function features(): array
    {
        $out = [];
        $on = 0;
        $off = 0;

        foreach (Settings::allFlags() as $key => $flag) {
            $mode = (string) ($flag['mode'] ?? 'on');
            $enabled = $mode === 'on';
            if ($enabled) {
                $on++;
            } else {
                $off++;
            }
            $out[$key] = [
                'enabled' => $enabled,
                'mode'    => $mode,
                'label'   => (string) ($flag['label'] ?? $key),
            ];
        }

        return [
            'total'   => count($out),
            'enabled' => $on,
            'disabled'=> $off,
            'flags'   => $out,
        ];
    }

    /**
     * The failures of the last day, read from the log of the application.
     *
     * @return array<string,mixed>
     */
    private static function logState(): array
    {
        $cutoff = time() - 86400;
        $counts = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
        $groups = [];

        foreach (self::logLines() as $line) {
            if (!preg_match('/^\[(?<time>[^\]]+)\]\s+(?<level>[A-Z]+):\s*(?<message>.*)$/', $line, $match)) {
                continue;
            }
            $stamp = strtotime($match['time']);
            if ($stamp !== false && $stamp < $cutoff) {
                continue;
            }

            $level = strtolower($match['level']);
            if ($level === 'error') {
                $counts['errors']++;
            } elseif ($level === 'warning') {
                $counts['warnings']++;
            } elseif ($level === 'notice') {
                $counts['notices']++;
            } else {
                continue;
            }

            $message = trim($match['message']);
            $message = (string) preg_replace('/\s+/', ' ', $message);
            $key = self::redact((string) preg_replace('/\b\d{2,}\b/', 'N', $message));
            $groups[$key] = ($groups[$key] ?? 0) + 1;
        }

        arsort($groups);

        return [
            'counts' => $counts,
            'top'    => array_slice($groups, 0, 5, true),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* The helpers                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * The router of the application: the one that is serving this request.
     */
    private static function router(): Router
    {
        return Router::instance();
    }

    /**
     * The tables of the installation, asked in one question.
     *
     * @return array<string,bool>|null null when the database cannot be asked
     */
    private static function tableNames(): ?array
    {
        try {
            if (Db::isSqlite()) {
                $rows = Db::all('SELECT name FROM sqlite_master WHERE type = ?', ['table']);
            } else {
                $rows = Db::all('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
            }
        } catch (\Throwable) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? $row['table_name'] ?? '');
            if ($name !== '') {
                $out[$name] = true;
            }
        }
        return $out;
    }

    /**
     * The columns of some tables, asked in one question per driver.
     *
     * @param array<int,string> $tables
     * @return array<string,array<string,bool>>
     */
    private static function columnsOf(array $tables): array
    {
        $out = [];

        if (Db::isSqlite()) {
            foreach ($tables as $table) {
                $out[$table] = [];
                try {
                    $rows = Db::all('PRAGMA table_info(' . Db::quoteIdentifier($table) . ')');
                } catch (\Throwable) {
                    continue;
                }
                foreach ($rows as $row) {
                    $out[$table][(string) ($row['name'] ?? '')] = true;
                }
            }
            return $out;
        }

        $placeholders = implode(', ', array_fill(0, max(1, count($tables)), '?'));
        try {
            $rows = Db::all(
                'SELECT table_name, column_name FROM information_schema.columns
                  WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')',
                array_values($tables)
            );
        } catch (\Throwable) {
            return $out;
        }

        foreach ($rows as $row) {
            $table = (string) ($row['table_name'] ?? '');
            $out[$table][(string) ($row['column_name'] ?? '')] = true;
        }
        return $out;
    }

    /**
     * The module a path belongs to, taken from the name of the file that
     * registered it.
     */
    private static function moduleOf(string $path): string
    {
        if (preg_match('#/api/v1/([a-z_]+)#', $path, $match) === 1) {
            return $match[1];
        }
        return 'other';
    }

    /**
     * The tables of the installation.
     */
    private static function tableCount(): int
    {
        if (Db::isSqlite()) {
            return (int) Db::val(
                'SELECT COUNT(*) FROM sqlite_master WHERE type = ? AND name NOT LIKE ?',
                ['table', 'sqlite_%'],
                0
            );
        }
        return (int) Db::val(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()',
            [],
            0
        );
    }

    /**
     * The migrations that are on the disk but not in the database.
     *
     * This is the check that catches the mistake of uploading the files
     * without running the installer.
     *
     * @return array<int,string>
     */
    private static function pendingMigrations(): array
    {
        $directory = Config::str('APP_ROOT', '') . '/sql/migrations';
        if ($directory === '' || !is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (Db::isSqlite()) {
                if (!str_ends_with($entry, '.sqlite.sql')) {
                    continue;
                }
            } elseif (!str_ends_with($entry, '.sql') || str_ends_with($entry, '.sqlite.sql')) {
                continue;
            }
            $files[] = $entry;
        }
        sort($files);

        try {
            $rows = Db::all('SELECT name FROM schema_migrations', []);
        } catch (\Throwable) {
            return $files;
        }

        $applied = [];
        foreach ($rows as $row) {
            $applied[(string) ($row['name'] ?? '')] = true;
        }

        return array_values(array_filter($files, static fn (string $file): bool => !isset($applied[$file])));
    }

    /**
     * The indexes of some tables, asked in one question per driver.
     *
     * @param array<int,string> $tables
     * @return array<string,array<string,bool>> {table: {index: is unique}}
     */
    private static function indexesOf(array $tables): array
    {
        $out = [];

        if (Db::isSqlite()) {
            foreach ($tables as $table) {
                $out[$table] = [];
                try {
                    $rows = Db::all('PRAGMA index_list(' . Db::quoteIdentifier($table) . ')');
                } catch (\Throwable) {
                    continue;
                }
                foreach ($rows as $row) {
                    $name = (string) ($row['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $out[$table][$name] = (int) ($row['unique'] ?? 0) === 1;
                }
            }
            return $out;
        }

        $placeholders = implode(', ', array_fill(0, max(1, count($tables)), '?'));
        try {
            $rows = Db::all(
                'SELECT table_name, index_name, non_unique FROM information_schema.statistics
                  WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')',
                array_values($tables)
            );
        } catch (\Throwable) {
            return $out;
        }

        foreach ($rows as $row) {
            $table = (string) ($row['table_name'] ?? '');
            $name = (string) ($row['index_name'] ?? '');
            if ($name === '') {
                continue;
            }
            $unique = (int) ($row['non_unique'] ?? 1) === 0;
            if (!isset($out[$table][$name])) {
                $out[$table][$name] = $unique;
            } else {
                $out[$table][$name] = $out[$table][$name] || $unique;
            }
        }
        return $out;
    }

    /**
     * The last run of every scheduled job, read from the log.
     *
     * @return array<string,string>
     */
    private static function cronBeats(): array
    {
        $beats = [];

        foreach (self::logLines() as $line) {
            if (!str_contains($line, 'Cron job finished')) {
                continue;
            }
            if (preg_match('/^\[(?<time>[^\]]+)\]/', $line, $match) !== 1) {
                continue;
            }
            $brace = strpos($line, '{');
            if ($brace === false) {
                continue;
            }
            $context = json_decode(substr($line, $brace), true);
            if (!is_array($context) || !isset($context['job'])) {
                continue;
            }
            $job = (string) $context['job'];
            $time = $match['time'];
            if (!isset($beats[$job]) || $beats[$job] < $time) {
                $beats[$job] = $time;
            }
        }

        return $beats;
    }

    /**
     * The tail of the log of the application: the last two days.
     *
     * @return array<int,string>
     */
    private static function logLines(): array
    {
        $directory = self::storagePath() . '/logs';
        $files = glob($directory . '/app-*.log') ?: [];
        sort($files);
        $files = array_slice($files, -2);

        $out = [];
        foreach ($files as $file) {
            $size = (int) @filesize($file);
            if ($size === 0) {
                continue;
            }
            $handle = @fopen($file, 'r');
            if ($handle === false) {
                continue;
            }
            $bytes = 131072;
            if ($size > $bytes) {
                fseek($handle, -$bytes, SEEK_END);
            }
            $data = (string) stream_get_contents($handle);
            fclose($handle);

            // The first line of the tail may be cut in half.
            $firstBreak = strpos($data, "\n");
            if ($firstBreak !== false && $size > $bytes) {
                $data = substr($data, $firstBreak + 1);
            }

            foreach (explode("\n", $data) as $line) {
                $line = rtrim($line, "\r");
                if ($line !== '') {
                    $out[] = $line;
                }
            }
        }

        return $out;
    }

    /**
     * The path of the storage of this installation.
     */
    private static function storagePath(): string
    {
        $path = Config::str('STORAGE_PATH', '');
        if ($path === '') {
            $path = Config::str('APP_ROOT', '') . '/storage';
        }
        return rtrim($path, '/');
    }

    /**
     * Whether the cache can be written.
     */
    private static function cacheProbe(): bool
    {
        $directory = self::storagePath() . '/cache';
        if (!is_dir($directory) || !is_writable($directory)) {
            return false;
        }
        $file = $directory . '/health-probe.tmp';
        $written = @file_put_contents($file, 'ok');
        $read = $written === false ? '' : (string) @file_get_contents($file);
        @unlink($file);
        return $written !== false && $read === 'ok';
    }

    /**
     * The first day of the log: how long the installation has been running.
     */
    private static function runningSince(): ?string
    {
        $files = glob(self::storagePath() . '/logs/app-*.log') ?: [];
        if ($files === []) {
            return null;
        }
        sort($files);
        $name = basename((string) $files[0]);
        $date = substr($name, 4, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /**
     * How long the request has been running.
     */
    private static function requestMilliseconds(): float
    {
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (!is_numeric($start)) {
            return 0.0;
        }
        return (microtime(true) - (float) $start) * 1000;
    }

    /**
     * The message of an exception, without the parts that hold a secret.
     */
    private static function safeError(\Throwable $e): string
    {
        $message = self::redact($e->getMessage());
        if (mb_strlen($message) > 200) {
            $message = mb_substr($message, 0, 200) . '...';
        }
        return $message;
    }

    /**
     * Take the secrets out of a text.
     */
    private static function redact(string $text): string
    {
        $patterns = [
            '/("(?:password|secret|token|access_token|refresh_token|api_key|private_key|authorization)"\s*:\s*")[^"]*(")/i' => '$1***$2',
            '/Bearer\s+[A-Za-z0-9._\-]{12,}/' => 'Bearer ***',
            '/\beyJ[A-Za-z0-9._\-]{20,}\b/' => '***',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        return $text;
    }
}
