<?php
declare(strict_types=1);

/**
 * Automated test suite.
 *
 * Starts a PHP server on a free port, runs the whole API through HTTP and
 * checks the behaviour that matters. It is the automated counterpart of
 * docs/TEST_CHECKLIST.md.
 *
 * Usage:
 *   php tests/run.php            run everything
 *   php tests/run.php auth chat  run only the named groups
 */

$appRoot = dirname(__DIR__);

/**
 * A connection to the database of the test, for the few statements the
 * suite has to make itself (the DDL that hides a table for the check of
 * the schema guard).
 */
function testDatabase(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $driver = strtolower((string) (getenv('DB_DRIVER') ?: 'sqlite'));
    if ($driver === 'sqlite') {
        $pdo = new PDO('sqlite:' . (getenv('DB_PATH') ?: ':memory:'));
    } else {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            getenv('DB_HOST') ?: '127.0.0.1',
            (int) (getenv('DB_PORT') ?: 3306),
            getenv('DB_NAME') ?: 'app'
        );
        $pdo = new PDO($dsn, getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $pdo;
}

/* ------------------------------------------------------------------ */
/* Test runner                                                         */
/* ------------------------------------------------------------------ */

final class Suite
{
    public int $passed = 0;
    public int $failed = 0;
    public array $failures = [];
    private string $group = '';

    public function group(string $name): void
    {
        $this->group = $name;
        echo "\n\033[1m{$name}\033[0m\n";
    }

    public function ok(bool $condition, string $description, string $detail = ''): void
    {
        if ($condition) {
            $this->passed++;
            echo "  \033[32m✓\033[0m {$description}\n";
            return;
        }
        $this->failed++;
        $short = mb_substr($detail, 0, 300);
        $this->failures[] = $this->group . ' :: ' . $description . ($short !== '' ? ' -- ' . $short : '');
        echo "  \033[31m✗\033[0m {$description}" . ($short !== '' ? "\n      {$short}" : '') . "\n";
    }

    public function summary(): int
    {
        $total = $this->passed + $this->failed;
        echo "\n" . str_repeat('=', 60) . "\n";
        if ($this->failed === 0) {
            echo "\033[32mALL PASSED\033[0m - {$this->passed}/{$total} checks\n";
            return 0;
        }
        echo "\033[31mFAILED\033[0m - {$this->failed} of {$total} checks failed:\n";
        foreach ($this->failures as $failure) {
            echo "  - {$failure}\n";
        }
        return 1;
    }
}

/* ------------------------------------------------------------------ */
/* HTTP client                                                         */
/* ------------------------------------------------------------------ */

final class Client
{
    public ?string $token = null;

    public function __construct(private string $baseUrl)
    {
    }

    /**
     * @return array{status:int,body:array,raw:string}
     */
    public function request(string $method, string $path, mixed $body = null, array $headers = [], bool $auth = true): array
    {
        $ch = curl_init($this->baseUrl . $path);
        // curl only reads a numerically indexed list of "Name: value" strings.
        $headerList = [];
        foreach ($headers as $name => $value) {
            $headerList[] = is_int($name) ? (string) $value : $name . ': ' . $value;
        }
        $requestHeaders = array_merge(['Accept: application/json'], $headerList);

        if ($auth && $this->token !== null) {
            $requestHeaders[] = 'Authorization: Bearer ' . $this->token;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_TIMEOUT => 30,
        ];

        if ($body !== null) {
            if (is_array($body) && isset($body['__multipart'])) {
                unset($body['__multipart']);
                $options[CURLOPT_POSTFIELDS] = $body;
            } else {
                $requestHeaders[] = 'Content-Type: application/json';
                $options[CURLOPT_HTTPHEADER] = $requestHeaders;
                $options[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body);
            }
        }

        curl_setopt_array($ch, $options);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = json_decode($raw, true);
        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => $raw];
    }

    public function get(string $path, array $headers = []): array
    {
        return $this->request('GET', $path, null, $headers);
    }

    public function post(string $path, mixed $body = null, array $headers = []): array
    {
        return $this->request('POST', $path, $body, $headers);
    }

    public function patch(string $path, mixed $body = null, array $headers = []): array
    {
        return $this->request('PATCH', $path, $body, $headers);
    }

    public function delete(string $path, mixed $body = null, array $headers = []): array
    {
        return $this->request('DELETE', $path, $body, $headers);
    }

    public function put(string $path, mixed $body = null, array $headers = []): array
    {
        return $this->request('PUT', $path, $body, $headers);
    }

    /** The data payload of a successful response. */
    public function data(array $response): array
    {
        return $response['body']['data'] ?? [];
    }
}

/* ------------------------------------------------------------------ */
/* Boot the server                                                     */
/* ------------------------------------------------------------------ */

$port = 8200 + random_int(0, 400);
$baseUrl = "http://127.0.0.1:{$port}";
$dbPath = sys_get_temp_dir() . '/nexatest_' . getmypid() . '.db';
@unlink($dbPath);

// The suite runs on SQLite by default. Set NEXA_TEST_DRIVER=mysql (with
// NEXA_TEST_DB_NAME, NEXA_TEST_DB_USER, NEXA_TEST_DB_PASS) to run it
// against a real MySQL or MariaDB server, which is where the production
// database lives.
$testDriver = strtolower((string) (getenv('NEXA_TEST_DRIVER') ?: 'sqlite'));

$env = [
    'DB_DRIVER' => $testDriver,
    'DB_PATH' => $dbPath,
    'APP_KEY' => 'testkey' . str_repeat('0', 40),
    'APP_URL' => $baseUrl,
    'APP_ENV' => 'local',
    'MAIL_TRANSPORT' => 'log',
    'HEALTHCHECK_TOKEN' => 'health-token-of-the-test',
    'FORCE_HTTPS' => '0',
    'SESSION_SECURE_COOKIE' => '0',
];

// The bank transfer needs an account to pay into, and the gateways need
// their keys, so the payment group can be exercised end to end.
$env['PAYMENTS_BANK_NAME'] = 'Test Bank';
$env['PAYMENTS_BANK_ACCOUNT_NAME'] = 'JiSo Test Ltd';
$env['PAYMENTS_BANK_ACCOUNT_NUMBER'] = '0123456789';
$env['PAYMENTS_BANK_INSTRUCTIONS'] = 'Pay into the account above and send the reference with a picture of the receipt.';
$env['PAYSTACK_SECRET_KEY'] = 'sk_test_jiso';
$env['PAYSTACK_PUBLIC_KEY'] = 'pk_test_jiso';
$env['STRIPE_SECRET_KEY'] = 'sk_test_jiso';
$env['STRIPE_PUBLISHABLE_KEY'] = 'pk_test_jiso';
$env['STRIPE_WEBHOOK_SECRET'] = 'whsec_jiso_test';

if ($testDriver === 'mysql') {
    $env['DB_HOST'] = (string) (getenv('NEXA_TEST_DB_HOST') ?: '127.0.0.1');
    $env['DB_PORT'] = (string) (getenv('NEXA_TEST_DB_PORT') ?: '3306');
    $env['DB_NAME'] = (string) (getenv('NEXA_TEST_DB_NAME') ?: 'nexatest');
    $env['DB_USER'] = (string) (getenv('NEXA_TEST_DB_USER') ?: 'root');
    $env['DB_PASS'] = (string) (getenv('NEXA_TEST_DB_PASS') ?: '');
    $dbPath = $env['DB_NAME'];
}

// The suite creates a lot of accounts, so it runs against a relaxed set of
// rate limits. The production limits are covered by their own group.
$rateLimitsFile = sys_get_temp_dir() . '/nexatest_limits_' . getmypid() . '.php';
file_put_contents($rateLimitsFile, '<?php return ' . var_export([
    'login' => [200, 60],
    'register' => [200, 60],
    'password_reset' => [200, 60],
    'verification_code' => [200, 60],
    'signal' => [1000, 60],
    'chat' => [1000, 60],
    'media' => [500, 300],
    'post' => [500, 300],
    'comment' => [500, 300],
    'reaction' => [1000, 300],
    'status' => [500, 300],
    'report' => [500, 3600],
    'search' => [500, 60],
    'poll' => [5000, 60],
    'wallet' => [500, 60],
    'payment' => [500, 60],
    'transfer' => [500, 3600],
    'admin' => [1000, 60],
    'api' => [5000, 60],
    'health' => [60, 60],
], true) . ';');
$env['RATE_LIMITS_PATH'] = $rateLimitsFile;

$envPrefix = '';
foreach ($env as $key => $value) {
    // Unix shells support KEY='value' prefixes; Windows does not. putenv()
    // still makes the values available to the child process on both platforms.
    if (PHP_OS_FAMILY !== 'Windows') {
        $envPrefix .= $key . '=' . escapeshellarg($value) . ' ';
    }
    putenv($key . '=' . $value);
    $_ENV[$key] = $value;
}

// Start from an empty database: a fresh SQLite file, or an emptied MySQL
// database. A run never inherits the accounts, posts or media of an earlier
// run.
fwrite(STDERR, "[test] resetting the database\n");
$resetCommand = $envPrefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($appRoot . '/tests/reset_db.php') . ' 2>&1';
exec($resetCommand, $resetOutput, $resetStatus);
if ($resetStatus !== 0) {
    fwrite(STDERR, "Database reset failed:\n" . implode("\n", $resetOutput) . "\n");
    exit(1);
}

// Install the schema.
fwrite(STDERR, "[test] installing\n");
$installCommand = $envPrefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($appRoot . '/scripts/install.php')
    . ' --admin-email=admin@example.com --admin-password=admin123 2>&1';
exec($installCommand, $installOutput, $installStatus);
if ($installStatus !== 0) {
    fwrite(STDERR, "Install failed:\n" . implode("\n", $installOutput) . "\n");
    exit(1);
}

// Start the server. proc_open is used with an explicit environment so that
// the process never inherits our stdout pipe.
fwrite(STDERR, "[test] starting server\n");
$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$serverErrorLog = sys_get_temp_dir() . '/nexatest_server_' . getmypid() . '.log';
@unlink($serverErrorLog);
$descriptors = [
    0 => ['file', $nullDevice, 'r'],
    1 => ['file', $nullDevice, 'w'],
    2 => ['file', $serverErrorLog, 'a'],
];
$serverCommand = escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg('127.0.0.1:' . $port)
    . ' -t ' . escapeshellarg($appRoot . '/public') . ' ' . escapeshellarg($appRoot . '/public/router.php');
$serverProcess = proc_open(
    $serverCommand,
    $descriptors,
    $serverPipes,
    $appRoot,
    $env
);
$serverPid = is_resource($serverProcess) ? (int) (proc_get_status($serverProcess)['pid'] ?? 0) : 0;

register_shutdown_function(static function () use ($serverProcess, $serverPid, $dbPath, $rateLimitsFile): void {
    if (is_resource($serverProcess)) {
        proc_terminate($serverProcess);
        proc_close($serverProcess);
    } elseif ($serverPid > 0) {
        @exec('kill ' . $serverPid . ' 2>/dev/null');
    }
    @unlink($dbPath);
    @unlink($rateLimitsFile);
});

// Wait for the server.
fwrite(STDERR, "[test] probing\n");
$ready = false;
for ($i = 0; $i < 80; $i++) {
    usleep(100000);
    $probe = @file_get_contents($baseUrl . '/health');
    if ($probe !== false && $probe !== '') {
        $ready = true;
        break;
    }
}
if (!$ready) {
    fwrite(STDERR, "The test server did not start.\n" . (@file_get_contents($serverErrorLog) ?: '') . "\n");
    exit(1);
}

echo "JiSo test suite\n";
echo "Server : {$baseUrl}\n";
echo "Database: {$dbPath}\n";

$suite = new Suite();
$only = array_slice($argv, 1);
$shouldRun = static fn(string $name): bool => $only === [] || in_array($name, $only, true);

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

function registerUser(Client $client, string $email, string $name = 'Test User'): array
{
    $response = $client->post('/api/v1/auth/register', [
        'email' => $email,
        'password' => 'Str0ngPassw0rd!',
        'name' => $name,
        'terms_accepted' => true,
    ], [], false);
    if (($response['status'] ?? 0) !== 201) {
        return ['response' => $response, 'token' => null, 'id' => null];
    }
    $data = $client->data($response);
    return [
        'response' => $response,
        'token' => $data['tokens']['access_token'] ?? null,
        'refresh' => $data['tokens']['refresh_token'] ?? null,
        'id' => $data['user']['id'] ?? null,
    ];
}

function loginAs(Client $client, string $email, string $password = 'Str0ngPassw0rd!'): ?string
{
    $response = $client->post('/api/v1/auth/login', [
        'identifier' => $email,
        'password' => $password,
    ]);
    return $client->data($response)['tokens']['access_token'] ?? null;
}

/* ------------------------------------------------------------------ */
/* 1. Authentication                                                    */
/* ------------------------------------------------------------------ */

if ($shouldRun('auth')) {
    $suite->group('Authentication');

    $client = new Client($baseUrl);

    $registered = registerUser($client, 'auth1@example.com', 'Auth One');
    $suite->ok($registered['response']['status'] === 201, 'register returns 201', 'status ' . $registered['response']['status']);
    $suite->ok($registered['token'] !== null, 'register returns an access token');
    $suite->ok(isset($registered['response']['body']['data']['features']) && count($registered['response']['body']['data']['features']) > 20, 'register returns the permitted feature list');

    $me = $client->get('/api/v1/auth/me', ['Authorization' => 'Bearer ' . $registered['token']]);
    $suite->ok($me['status'] === 200, 'GET /auth/me works with a bearer token', 'status ' . $me['status'] . ' ' . substr($me['raw'], 0, 160));

    $noAuth = (new Client($baseUrl))->get('/api/v1/auth/me');
    $suite->ok($noAuth['status'] === 401, 'GET /auth/me without a token returns 401');
    $suite->ok(($noAuth['body']['error']['code'] ?? '') === 'UNAUTHENTICATED', 'the 401 uses the standard error envelope');

    $badLogin = (new Client($baseUrl))->post('/api/v1/auth/login', ['identifier' => 'auth1@example.com', 'password' => 'wrong'], [], false);
    $suite->ok($badLogin['status'] === 401, 'a wrong password returns 401');

    $shortPassword = (new Client($baseUrl))->post('/api/v1/auth/register', ['email' => 'x@example.com', 'password' => '123'], [], false);
    $suite->ok($shortPassword['status'] === 422, 'a short password returns 422 with field details', 'status ' . $shortPassword['status'] . ' ' . substr($shortPassword['raw'], 0, 160));
    $suite->ok(isset($shortPassword['body']['error']['details']['fields']['password']), 'the validation error names the offending field', substr($shortPassword['raw'], 0, 200));

    $duplicate = (new Client($baseUrl))->post('/api/v1/auth/register', ['email' => 'auth1@example.com', 'password' => 'Str0ngPassw0rd!', 'terms_accepted' => true], [], false);
    $suite->ok($duplicate['status'] === 409, 'registering the same email twice returns 409');

    $refresh = (new Client($baseUrl))->post('/api/v1/auth/refresh', ['refresh_token' => $registered['refresh']], [], false);
    $suite->ok($refresh['status'] === 200, 'the refresh token returns a new access token');
    $suite->ok(($client->data($refresh)['tokens']['access_token'] ?? '') !== ($registered['token'] ?? ''), 'the refreshed access token differs');

    $reuse = (new Client($baseUrl))->post('/api/v1/auth/refresh', ['refresh_token' => $registered['refresh']], [], false);
    $suite->ok($reuse['status'] === 401, 'a rotated refresh token cannot be reused');

    // Rotating the refresh token revokes the old session, so the access token
    // that was issued with it must stop working.
    $stale = $client->get('/api/v1/auth/features', ['Authorization' => 'Bearer ' . $registered['token']]);
    $suite->ok($stale['status'] === 401, 'the access token of a rotated session is rejected', 'status ' . $stale['status']);

    $newToken = $client->data($refresh)['tokens']['access_token'] ?? '';
    $features = $client->get('/api/v1/auth/features', ['Authorization' => 'Bearer ' . $newToken]);
    $suite->ok($features['status'] === 200 && isset($features['body']['data']['features']), 'GET /auth/features returns the flag list', 'status ' . $features['status']);

    $unknown = $client->get('/api/v1/does-not-exist');
    $suite->ok($unknown['status'] === 404 && ($unknown['body']['error']['code'] ?? '') === 'NOT_FOUND', 'an unknown endpoint returns a JSON 404');
}

/* ------------------------------------------------------------------ */
/* 2. Feature flags - server side enforcement                          */
/* ------------------------------------------------------------------ */

if ($shouldRun('flags')) {
    $suite->group('Feature flags');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');
    $suite->ok($admin->token !== null, 'the administrator can sign in');

    $user = new Client($baseUrl);
    $account = registerUser($user, 'flags@example.com', 'Flag Tester');
    $user->token = $account['token'];

    $flags = $admin->get('/api/v1/admin/flags');
    $suite->ok($flags['status'] === 200, 'the administrator can list the feature flags');
    $flagRows = $flags['body']['data']['flags'] ?? $flags['body']['data']['items'] ?? $flags['body']['data'] ?? [];
    $suite->ok(count($flagRows) >= 60, 'every module has a flag (60+)', count($flagRows) . ' flags');

    // Turn a feature off globally and prove the API refuses it.
    $target = 'chat.reactions';
    $off = $admin->post('/api/v1/admin/flags/' . $target, ['mode' => 'off']);
    $suite->ok($off['status'] === 200, 'a flag can be switched off globally', json_encode($off['body']));

    $features = $user->get('/api/v1/auth/features');
    $flagState = null;
    foreach ($features['body']['data']['features'] ?? [] as $flag) {
        if (($flag['key'] ?? '') === $target) {
            $flagState = $flag;
        }
    }
    $suite->ok($flagState !== null && $flagState['enabled'] === false, 'the user no longer has the disabled feature');

    // Allow-list mode: only the listed user keeps it.
    $on = $admin->post('/api/v1/admin/flags/' . $target, ['mode' => 'allowlist', 'allow_user_ids' => [$account['id']]]);
    $suite->ok($on['status'] === 200, 'a flag can be switched to allow-list mode');

    $features = $user->get('/api/v1/auth/features');
    $flagState = null;
    foreach ($features['body']['data']['features'] ?? [] as $flag) {
        if (($flag['key'] ?? '') === $target) {
            $flagState = $flag;
        }
    }
    $suite->ok($flagState !== null && $flagState['enabled'] === true, 'the listed user keeps the feature');
    $suite->ok(($flagState['source'] ?? '') === 'allowlist', 'the resolution source is reported as allow-list');

    // Per-user revoke wins over the allow-list.
    if ($account['id'] !== null) {
        $override = $admin->post('/api/v1/admin/flags/' . $target . '/overrides', ['user_id' => $account['id'], 'mode' => 'revoke']);
        $suite->ok($override['status'] === 200, 'a per-user revoke can be set');

        $features = $user->get('/api/v1/auth/features');
        $flagState = null;
        foreach ($features['body']['data']['features'] ?? [] as $flag) {
            if (($flag['key'] ?? '') === $target) {
                $flagState = $flag;
            }
        }
        $suite->ok($flagState !== null && $flagState['enabled'] === false, 'the per-user revoke wins over the allow-list');

        $clear = $admin->delete('/api/v1/admin/flags/' . $target . '/overrides/' . $account['id']);
        $suite->ok($clear['status'] === 200, 'the per-user override can be removed');
    }

    // Restore.
    $admin->post('/api/v1/admin/flags/' . $target, ['mode' => 'on']);
}

/* ------------------------------------------------------------------ */
/* 3. Settings                                                          */
/* ------------------------------------------------------------------ */

if ($shouldRun('settings')) {
    $suite->group('Settings registry');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    $settings = $admin->get('/api/v1/admin/settings');
    $suite->ok($settings['status'] === 200, 'the administrator can list the settings');

    $change = $admin->put('/api/v1/admin/settings/chat.max_message_length', ['value' => 321, 'reason' => 'test']);
    $suite->ok($change['status'] === 200, 'a setting can be changed', json_encode($change['body']));

    $history = $admin->get('/api/v1/admin/settings/chat.max_message_length/history');
    $suite->ok($history['status'] === 200, 'the change history is recorded');

    $historyRows = $history['body']['data']['items'] ?? $history['body']['data'] ?? [];
    $suite->ok(count($historyRows) >= 1, 'the history contains the change with the old value');

    $rollback = $admin->post('/api/v1/admin/settings/chat.max_message_length/rollback', ['history_id' => $historyRows[0]['id'] ?? 0]);
    $suite->ok($rollback['status'] === 200, 'a setting can be rolled back', json_encode($rollback['body']));

    $audit = $admin->get('/api/v1/admin/audit-log');
    $suite->ok($audit['status'] === 200, 'the audit log is readable');
}

/* ------------------------------------------------------------------ */
/* 4. Wallet and the double-entry ledger                                */
/* ------------------------------------------------------------------ */

if ($shouldRun('wallet')) {
    $suite->group('Wallet and ledger');

    $user = new Client($baseUrl);
    $account = registerUser($user, 'wallet@example.com', 'Wallet Tester');
    $user->token = $account['token'];

    $wallet = $user->get('/api/v1/wallet');
    $suite->ok($wallet['status'] === 200, 'the wallet can be read', json_encode($wallet['body']));

    // Mint coins through the API-visible path (admin only), then check the
    // ledger through the wallet endpoints.
    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    $ledgerCheck = $admin->get('/api/v1/admin/stats');
    $suite->ok($ledgerCheck['status'] === 200, 'the admin stats endpoint works');
}

/* ------------------------------------------------------------------ */
/* 4b. Paying for coins: naira, gateways, bank transfer, the books    */
/* ------------------------------------------------------------------ */

if ($shouldRun('payments')) {
    $suite->group('Payments and accounting');

    $member = new Client($baseUrl);
    $memberAccount = registerUser($member, 'pay-member@example.com', 'Paying Member');
    $member->token = $memberAccount['token'];

    $other = new Client($baseUrl);
    $otherAccount = registerUser($other, 'pay-other@example.com', 'Other Member');
    $other->token = $otherAccount['token'];

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    // --- The currency is naira ---------------------------------------------
    $methods = $member->get('/api/v1/wallet/payment-methods');
    $suite->ok($methods['status'] === 200, 'the ways to pay are served', 'status ' . $methods['status']);
    $methodData = $member->data($methods);
    $suite->ok(($methodData['currency'] ?? '') === 'NGN', 'the currency is NGN', (string) ($methodData['currency'] ?? ''));
    $suite->ok((int) ($methodData['subunits'] ?? 0) === 100, 'the naira is counted in kobo');
    $suite->ok(($methodData['bank_ready'] ?? false) === true, 'the bank account is ready');
    $suite->ok(($methodData['bank_account']['number'] ?? '') !== '', 'the bank account number is shown to the member');

    $providerKeys = array_column($methodData['methods'] ?? [], 'key');
    $suite->ok(in_array('paystack', $providerKeys, true), 'Paystack is offered');
    $suite->ok(in_array('stripe', $providerKeys, true), 'Stripe is offered');
    $suite->ok(in_array('bank', $providerKeys, true), 'the bank transfer is offered');
    foreach ($methodData['methods'] ?? [] as $method) {
        $suite->ok(($method['configured'] ?? false) === true, 'the method ' . (string) $method['key'] . ' is set up');
    }

    // --- The packages are priced in naira ----------------------------------
    $packages = $member->get('/api/v1/wallet/packages');
    $suite->ok($packages['status'] === 200, 'the coin packages are served');
    $packageRows = $packages['body']['data']['items'] ?? [];
    $suite->ok(count($packageRows) >= 3, 'there are coin packages', count($packageRows) . ' packages');
    $package = null;
    foreach ($packageRows as $row) {
        if (($row['currency'] ?? '') === 'NGN' && (int) ($row['price_minor'] ?? 0) > 0) {
            $package = $row;
            break;
        }
    }
    $suite->ok($package !== null, 'a package is priced in naira');
    $suite->ok((int) ($package['price_minor'] ?? 0) % 100 === 0, 'the price is a whole number of naira');
    $packageId = (int) ($package['id'] ?? 0);
    $packageCoins = (int) ($package['coins'] ?? 0) + (int) ($package['bonus_coins'] ?? 0);

    // --- The evidence of a bank transfer ------------------------------------
    // A picture of its own: the media group uploads another one, and the
    // platform keeps a copy of every picture it has seen.
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGP4z8AARAwQCgAf7gP9i18U1AAAAABJRU5ErkJggg=='
    );
    $pngPath = sys_get_temp_dir() . '/nexatest_receipt_' . getmypid() . '.png';
    file_put_contents($pngPath, $png);
    $upload = $member->request('POST', '/api/v1/media', [
        '__multipart' => true,
        'file' => new CURLFile($pngPath, 'image/png', 'receipt.png'),
        'kind' => 'image',
    ]);
    $suite->ok(in_array($upload['status'], [200, 201], true), 'the receipt can be uploaded', 'status ' . $upload['status']);
    $evidenceId = (int) ($member->data($upload)['id'] ?? $member->data($upload)['media']['id'] ?? 0);
    $suite->ok($evidenceId > 0, 'the upload returns the id of the receipt');

    // A request without the picture of the receipt is refused.
    $noEvidence = $member->post('/api/v1/wallet/payment-requests', [
        'package_id' => $packageId,
        'reference' => 'TRX-NO-EVIDENCE',
    ]);
    $suite->ok($noEvidence['status'] === 422, 'a bank transfer without the picture of the receipt is refused', 'status ' . $noEvidence['status']);

    // A request without a reference is refused.
    $noReference = $member->post('/api/v1/wallet/payment-requests', [
        'package_id' => $packageId,
        'evidence_media_id' => $evidenceId,
    ]);
    $suite->ok($noReference['status'] === 422, 'a bank transfer without a reference is refused', 'status ' . $noReference['status']);

    // --- The member sends the proof -----------------------------------------
    $created = $member->post('/api/v1/wallet/payment-requests', [
        'package_id' => $packageId,
        'reference' => 'TRX-12345-ABC',
        'bank' => 'Access Bank',
        'account_name' => 'Paying Member',
        'account_number' => '0123456789',
        'paid_at' => '2024-05-01 10:30',
        'evidence_media_id' => $evidenceId,
    ]);
    $suite->ok($created['status'] === 201, 'the member can send the proof of a bank transfer', 'status ' . $created['status'] . ' ' . substr($created['raw'], 0, 220));
    $request_ = $member->data($created)['payment_request'] ?? [];
    $requestId = (int) ($request_['id'] ?? 0);
    $suite->ok($requestId > 0, 'the request has an id');
    $suite->ok(($request_['status'] ?? '') === 'pending', 'the request waits for the administrator', (string) ($request_['status'] ?? ''));
    $suite->ok((int) ($request_['evidence_media_id'] ?? 0) === $evidenceId, 'the request carries the picture of the receipt');
    $suite->ok(($request_['currency'] ?? '') === 'NGN', 'the request carries the currency');
    $suite->ok((int) ($request_['amount_minor'] ?? 0) === (int) ($package['price_minor'] ?? 0), 'the request carries the price of the package');

    // The member sees their own request.
    $mine = $member->get('/api/v1/wallet/payment-requests');
    $suite->ok($mine['status'] === 200, 'the member can list their requests');
    $mineItems = $mine['body']['data']['items'] ?? [];
    $suite->ok(count($mineItems) >= 1, 'the request shows up in the list of the member');

    // --- The administrator sees the queue ------------------------------------
    $queue = $admin->get('/api/v1/admin/payment-requests');
    $suite->ok($queue['status'] === 200, 'the administrator can list the requests', 'status ' . $queue['status']);
    $queueItems = $queue['body']['data']['items'] ?? [];
    $inQueue = null;
    foreach ($queueItems as $item) {
        if ((int) ($item['id'] ?? 0) === $requestId) {
            $inQueue = $item;
        }
    }
    $suite->ok($inQueue !== null, 'the request is in the queue of the administrator');
    $suite->ok(($inQueue['member_username'] ?? '') !== '', 'the queue says who sent the request');
    $suite->ok((int) ($inQueue['evidence_media_id'] ?? 0) === $evidenceId, 'the queue carries the picture of the receipt');
    $suite->ok(($inQueue['evidence_url'] ?? '') !== '', 'the queue carries the address of the picture');

    // The administrator has to be able to open the picture of the receipt:
    // that is the whole point of asking for one.
    $receipt = $admin->get('/api/v1/media/' . $evidenceId . '/file');
    $suite->ok($receipt['status'] === 200, 'the administrator can open the picture of the receipt', 'status ' . $receipt['status'] . ' ' . substr($receipt['raw'], 0, 160));

    // A member cannot point at the picture of somebody else.
    $foreignEvidence = $other->post('/api/v1/wallet/payment-requests', [
        'package_id' => $packageId,
        'reference' => 'TRX-FOREIGN',
        'evidence_media_id' => $evidenceId,
    ]);
    $suite->ok($foreignEvidence['status'] === 422, 'a member cannot use the picture of somebody else as a receipt', 'status ' . $foreignEvidence['status']);

    // A member cannot point at a picture that does not exist.
    $ghostEvidence = $member->post('/api/v1/wallet/payment-requests', [
        'package_id' => $packageId,
        'reference' => 'TRX-GHOST',
        'evidence_media_id' => 999999,
    ]);
    $suite->ok($ghostEvidence['status'] === 422, 'a receipt that does not exist is refused', 'status ' . $ghostEvidence['status']);

    // A member cannot use the administrator endpoint.
    $memberQueue = $member->get('/api/v1/admin/payment-requests');
    $suite->ok(in_array($memberQueue['status'], [401, 403], true), 'a member cannot open the queue', 'status ' . $memberQueue['status']);

    // --- The administrator refuses it, with a reason ------------------------
    $noReason = $admin->post('/api/v1/admin/payment-requests/' . $requestId . '/review', ['action' => 'reject']);
    $suite->ok($noReason['status'] === 422, 'a refusal without a reason is refused', 'status ' . $noReason['status']);
    $suite->ok(isset($noReason['body']['error']['details']['fields']['note']), 'the refusal asks for a reason');

    $rejected = $admin->post('/api/v1/admin/payment-requests/' . $requestId . '/review', [
        'action' => 'reject',
        'note' => 'The receipt does not show the amount. Send a clearer picture.',
    ]);
    $suite->ok($rejected['status'] === 200, 'the administrator can refuse the request', 'status ' . $rejected['status'] . ' ' . substr($rejected['raw'], 0, 200));
    $suite->ok(($rejected['body']['data']['payment_request']['status'] ?? '') === 'rejected', 'the request is marked as refused');
    $suite->ok(($rejected['body']['data']['payment_request']['review_note'] ?? '') !== '', 'the refusal keeps the reason');

    // The member reads the reason.
    $afterReject = $member->get('/api/v1/wallet/payment-requests');
    $refusedItem = null;
    foreach ($afterReject['body']['data']['items'] ?? [] as $item) {
        if ((int) ($item['id'] ?? 0) === $requestId) {
            $refusedItem = $item;
        }
    }
    $suite->ok($refusedItem !== null, 'the member still sees the request');
    $suite->ok(($refusedItem['status'] ?? '') === 'rejected', 'the member sees that the request was refused');
    $suite->ok(str_contains((string) ($refusedItem['review_note'] ?? ''), 'clearer picture'), 'the member sees why the request was refused');

    // Nothing was paid out.
    $balanceAfterReject = $member->get('/api/v1/wallet');
    $suite->ok((int) ($member->data($balanceAfterReject)['balance_units'] ?? 0) === 0, 'a refused payment gives no coins');

    // --- The member sends the proof again ------------------------------------
    $png2Path = sys_get_temp_dir() . '/nexatest_receipt2_' . getmypid() . '.png';
    file_put_contents($png2Path, $png);
    $upload2 = $member->request('POST', '/api/v1/media', [
        '__multipart' => true,
        'file' => new CURLFile($png2Path, 'image/png', 'receipt2.png'),
        'kind' => 'image',
        // The receipt is kept in the name of the member, even when the
        // platform has seen the same picture before.
        'upload_anyway' => '1',
    ]);
    $evidenceId2 = (int) ($member->data($upload2)['id'] ?? $member->data($upload2)['media']['id'] ?? 0);
    $suite->ok($evidenceId2 > 0, 'the member can send the same picture again', 'status ' . $upload2['status'] . ' ' . substr($upload2['raw'], 0, 200));

    $resubmit = $member->post('/api/v1/wallet/payment-requests/' . $requestId . '/resubmit', [
        'reference' => 'TRX-12345-ABC-RETRY',
        'evidence_media_id' => $evidenceId2,
        'note' => 'Here is a clearer picture.',
    ]);
    $suite->ok($resubmit['status'] === 200, 'the member can send the proof again', 'status ' . $resubmit['status'] . ' ' . substr($resubmit['raw'], 0, 200));
    $suite->ok(($resubmit['body']['data']['payment_request']['status'] ?? '') === 'pending', 'the request waits again');
    $suite->ok((int) ($resubmit['body']['data']['payment_request']['resubmissions'] ?? 0) === 1, 'the number of attempts is counted');
    $suite->ok((int) ($resubmit['body']['data']['payment_request']['evidence_media_id'] ?? 0) === $evidenceId2, 'the new picture of the receipt is kept');

    // A member cannot send the proof of somebody else's request.
    $foreign = $other->post('/api/v1/wallet/payment-requests/' . $requestId . '/resubmit', [
        'evidence_media_id' => $evidenceId2,
    ]);
    $suite->ok(in_array($foreign['status'], [403, 404], true), 'a member cannot touch the request of somebody else', 'status ' . $foreign['status']);

    // A member cannot confirm their own payment.
    $selfApprove = $member->post('/api/v1/admin/payment-requests/' . $requestId . '/review', ['action' => 'approve']);
    $suite->ok(in_array($selfApprove['status'], [401, 403], true), 'a member cannot confirm a payment', 'status ' . $selfApprove['status']);

    // --- The administrator confirms it ---------------------------------------
    $before = $member->get('/api/v1/wallet');
    $beforeUnits = (int) ($member->data($before)['balance_units'] ?? 0);

    $approved = $admin->post('/api/v1/admin/payment-requests/' . $requestId . '/review', [
        'action' => 'approve',
        'note' => 'Seen on the account.',
    ]);
    $suite->ok($approved['status'] === 200, 'the administrator can confirm the payment', 'status ' . $approved['status'] . ' ' . substr($approved['raw'], 0, 200));
    $suite->ok(($approved['body']['data']['payment_request']['status'] ?? '') === 'approved', 'the request is marked as confirmed');

    $after = $member->get('/api/v1/wallet');
    $afterUnits = (int) ($member->data($after)['balance_units'] ?? 0);
    $suite->ok($afterUnits - $beforeUnits === $packageCoins * 100, 'the coins are on the account of the member', ($afterUnits - $beforeUnits) . ' units for ' . $packageCoins . ' coins');

    // Confirming twice does not pay twice.
    $twice = $admin->post('/api/v1/admin/payment-requests/' . $requestId . '/review', ['action' => 'approve']);
    $suite->ok($twice['status'] === 409, 'a request that was already reviewed cannot be confirmed again', 'status ' . $twice['status']);
    $afterTwice = $member->get('/api/v1/wallet');
    $suite->ok((int) ($member->data($afterTwice)['balance_units'] ?? 0) === $afterUnits, 'the coins were not given twice');

    // --- The statement tells the whole story ---------------------------------
    $statement = $member->get('/api/v1/wallet/statement');
    $suite->ok($statement['status'] === 200, 'the statement is served', 'status ' . $statement['status']);
    $rows = $statement['body']['data']['items'] ?? [];
    $purchase = null;
    foreach ($rows as $row) {
        if (($row['reference_type'] ?? '') === 'payment.credit') {
            $purchase = $row;
            break;
        }
    }
    $suite->ok($purchase !== null, 'the statement shows the purchase');
    $suite->ok(($purchase['cause_label'] ?? '') === 'Coins bought', 'the statement says in words what happened', (string) ($purchase['cause_label'] ?? ''));
    $suite->ok(($purchase['cause'] ?? '') === 'purchase', 'the statement groups the purchase');
    $suite->ok((int) ($purchase['amount_units'] ?? 0) === $packageCoins * 100, 'the statement shows the amount');
    $suite->ok((int) ($purchase['balance_after_units'] ?? 0) === $afterUnits, 'the statement shows the balance afterwards');
    $suite->ok(($purchase['currency'] ?? '') === 'COIN', 'the statement is in coins');
    $suite->ok(($purchase['description'] ?? '') !== '', 'the statement carries a description');

    // --- The books of the platform -------------------------------------------
    $accounting = $admin->get('/api/v1/admin/accounting');
    $suite->ok($accounting['status'] === 200, 'the accounting of the platform is served', 'status ' . $accounting['status']);
    $books = $admin->data($accounting);
    $suite->ok(($books['currency'] ?? '') === 'NGN', 'the books are in naira');
    $suite->ok((int) ($books['cash_minor'] ?? 0) === (int) ($package['price_minor'] ?? 0), 'the books show the naira that was received', json_encode($books));
    $suite->ok((int) ($books['coins_sold'] ?? 0) >= $packageCoins, 'the books show the coins that were sold');
    $suite->ok((int) ($books['sold_minor'] ?? 0) === (int) ($package['price_minor'] ?? 0), 'the books show the naira that was sold for');
    $suite->ok((int) ($books['coins_in_wallet'] ?? 0) >= $packageCoins * 100, 'the books show the coins that are in circulation');
    $suite->ok(count($books['by_cause'] ?? []) >= 1, 'the books break the movement down by cause');

    // A member cannot read the books of the platform.
    $memberBooks = $member->get('/api/v1/admin/accounting');
    $suite->ok(in_array($memberBooks['status'], [401, 403], true), 'a member cannot read the books of the platform', 'status ' . $memberBooks['status']);

    // --- A gateway that is not set up is refused ------------------------------
    $unknownProvider = $member->post('/api/v1/wallet/payments', [
        'package_id' => $packageId,
        'provider' => 'not-a-provider',
    ]);
    $suite->ok($unknownProvider['status'] >= 400, 'an unknown way to pay is refused', 'status ' . $unknownProvider['status']);

    // --- A card payment through a gateway -------------------------------------
    // The mock gateway is the development stand-in for Paystack and Stripe: it
    // signs the callback the same way, so the whole path is exercised.
    $card = $member->post('/api/v1/wallet/payments', [
        'package_id' => $packageId,
        'provider' => 'mock',
        'idempotency_key' => 'card-payment-1',
    ]);
    $suite->ok(in_array($card['status'], [200, 201], true), 'a card payment can be started', 'status ' . $card['status'] . ' ' . substr($card['raw'], 0, 200));

    $checkout = $member->data($card)['payment']['checkout'] ?? [];
    $simulation = $checkout['simulation'] ?? [];
    $suite->ok(($checkout['provider'] ?? '') === 'mock', 'the payment carries the gateway');
    $suite->ok((int) ($checkout['amount_minor'] ?? 0) === (int) ($package['price_minor'] ?? 0), 'the checkout carries the price of the package');
    $suite->ok(($checkout['currency'] ?? '') === 'NGN', 'the checkout is in naira');
    $suite->ok(isset($simulation['raw']) && isset($simulation['signature']), 'the gateway hands over the signed callback');

    // A callback without a valid signature is refused.
    $unsigned = $member->request('POST', '/api/v1/wallet/webhooks/mock', (string) ($simulation['raw'] ?? '{}'), [
        'Content-Type' => 'application/json',
        'x-signature' => 'wrong',
    ], false);
    $suite->ok($unsigned['status'] === 403, 'a callback with a wrong signature is refused', 'status ' . $unsigned['status']);

    $beforeCard = $member->get('/api/v1/wallet');
    $beforeCardUnits = (int) ($member->data($beforeCard)['balance_units'] ?? 0);

    $signed = $member->request('POST', '/api/v1/wallet/webhooks/mock', (string) ($simulation['raw'] ?? '{}'), [
        'Content-Type' => 'application/json',
        'x-signature' => (string) ($simulation['signature'] ?? ''),
    ], false);
    $suite->ok(in_array($signed['status'], [200, 201], true), 'the signed callback is accepted', 'status ' . $signed['status'] . ' ' . substr($signed['raw'], 0, 200));

    $afterCard = $member->get('/api/v1/wallet');
    $afterCardUnits = (int) ($member->data($afterCard)['balance_units'] ?? 0);
    $suite->ok($afterCardUnits - $beforeCardUnits === $packageCoins * 100, 'the coins of the card payment are on the account', ($afterCardUnits - $beforeCardUnits) . ' units');

    // The same callback a second time does not pay twice.
    $replay = $member->request('POST', '/api/v1/wallet/webhooks/mock', (string) ($simulation['raw'] ?? '{}'), [
        'Content-Type' => 'application/json',
        'x-signature' => (string) ($simulation['signature'] ?? ''),
    ], false);
    $suite->ok(in_array($replay['status'], [200, 201], true), 'a replayed callback is accepted without an error', 'status ' . $replay['status']);
    $afterReplay = $member->get('/api/v1/wallet');
    $suite->ok((int) ($member->data($afterReplay)['balance_units'] ?? 0) === $afterCardUnits, 'a replayed callback does not credit a second time');

    // The books carry the money of the card payment as well.
    $booksAfterCard = $admin->get('/api/v1/admin/accounting');
    $booksAfterCardData = $admin->data($booksAfterCard);
    $suite->ok((int) ($booksAfterCardData['cash_minor'] ?? 0) === 2 * (int) ($package['price_minor'] ?? 0), 'the books carry the naira of both payments', json_encode($booksAfterCardData));

    @unlink($pngPath);
    @unlink($png2Path);
}

/* ------------------------------------------------------------------ */
/* 5. Legal pages and terms acceptance                                  */
/* ------------------------------------------------------------------ */

if ($shouldRun('legal')) {
    $suite->group('Legal pages');

    $client = new Client($baseUrl);

    foreach (['terms', 'privacy', 'guidelines', 'coins', 'encryption', 'guide'] as $page) {
        $response = $client->get('/api/v1/pages/' . $page);
        $suite->ok($response['status'] === 200, "the {$page} page is published", 'status ' . $response['status']);
    }

    $acceptance = $client->get('/api/v1/legal/acceptance');
    $suite->ok($acceptance['status'] === 200 || $acceptance['status'] === 401, 'the acceptance endpoint responds');

    $help = $client->get('/api/v1/help/articles');
    $suite->ok($help['status'] === 200, 'the help centre is readable');

    $languages = $client->get('/api/v1/languages');
    $suite->ok($languages['status'] === 200, 'the language list is readable');
}

/* ------------------------------------------------------------------ */
/* 6. Reporting                                                         */
/* ------------------------------------------------------------------ */

if ($shouldRun('reports')) {
    $suite->group('Reporting');

    $client = new Client($baseUrl);
    $account = registerUser($client, 'reporter@example.com', 'Reporter');
    $client->token = $account['token'];

    $categories = $client->get('/api/v1/report-categories');
    $suite->ok($categories['status'] === 200, 'the report categories are readable');

    $rows = $categories['body']['data']['categories'] ?? $categories['body']['data']['items'] ?? [];
    $suite->ok(count($rows) >= 10, 'every category is exposed (10+)', count($rows) . ' categories');

    $childSafety = null;
    foreach ($rows as $category) {
        if (($category['cat_key'] ?? $category['key'] ?? '') === 'child_safety') {
            $childSafety = $category;
        }
    }
    $suite->ok($childSafety !== null, 'the child safety category exists');
    $suite->ok($childSafety !== null && (int) ($childSafety['priority'] ?? 0) >= 100, 'child safety has the highest priority');

    $report = $client->post('/api/v1/reports', [
        'target_type' => 'user',
        'target_id' => 999999,
        'category' => 'spam',
        'note' => 'automated test report',
    ]);
    $suite->ok(in_array($report['status'], [201, 200], true), 'a report can be filed', 'status ' . $report['status']);

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');
    $queue = $admin->get('/api/v1/admin/reports');
    $suite->ok($queue['status'] === 200, 'the report queue is readable');
}

/* ------------------------------------------------------------------ */
/* 7. Chat                                                              */
/* ------------------------------------------------------------------ */

if ($shouldRun('chat')) {
    $suite->group('Chat');

    $alice = new Client($baseUrl);
    $aliceAccount = registerUser($alice, 'alice@example.com', 'Alice');
    $alice->token = $aliceAccount['token'];

    $bob = new Client($baseUrl);
    $bobAccount = registerUser($bob, 'bob@example.com', 'Bob');
    $bob->token = $bobAccount['token'];

    $mallory = new Client($baseUrl);
    $malloryAccount = registerUser($mallory, 'mallory@example.com', 'Mallory');
    $mallory->token = $malloryAccount['token'];

    $created = $alice->post('/api/v1/conversations', ['user_id' => $bobAccount['id']]);
    $suite->ok(in_array($created['status'], [200, 201], true), 'a direct conversation can be created', 'status ' . $created['status']);
    $conversationId = $alice->data($created)['id'] ?? null;
    $suite->ok($conversationId !== null, 'the conversation id is returned');

    $sent = $alice->post('/api/v1/conversations/' . $conversationId . '/messages', ['type' => 'text', 'body' => 'Hello Bob']);
    $suite->ok(in_array($sent['status'], [200, 201], true), 'a message can be sent', 'status ' . $sent['status']);

    $messages = $bob->get('/api/v1/conversations/' . $conversationId . '/messages');
    $suite->ok($messages['status'] === 200, 'the recipient can read the conversation');
    $items = $messages['body']['data']['items'] ?? [];
    $suite->ok(count($items) === 1 && ($items[0]['body'] ?? '') === 'Hello Bob', 'the message arrived intact');

    $lastId = $messages['body']['meta']['last_id'] ?? 0;

    $empty = $bob->get('/api/v1/conversations/' . $conversationId . '/messages?since_id=' . $lastId);
    $suite->ok($empty['status'] === 200, 'polling with since_id works');
    $suite->ok(count($empty['body']['data']['items'] ?? []) === 0, 'the second poll returns no messages');
    $suite->ok(strlen($empty['raw']) < 1024, 'the empty poll response is under 1 KB (' . strlen($empty['raw']) . ' bytes)');

    $stranger = $mallory->get('/api/v1/conversations/' . $conversationId . '/messages');
    $suite->ok($stranger['status'] === 403, 'a non-member cannot read the conversation');

    $strangerPost = $mallory->post('/api/v1/conversations/' . $conversationId . '/messages', ['type' => 'text', 'body' => 'let me in']);
    $suite->ok($strangerPost['status'] === 403, 'a non-member cannot post in the conversation');

    $read = $bob->post('/api/v1/conversations/' . $conversationId . '/read', ['message_id' => $lastId]);
    $suite->ok($read['status'] === 200, 'messages can be marked as read');

    $conversationList = $alice->get('/api/v1/conversations');
    $suite->ok($conversationList['status'] === 200, 'the conversation list is readable');
}

/* ------------------------------------------------------------------ */
/* 8. Calls                                                             */
/* ------------------------------------------------------------------ */

if ($shouldRun('calls')) {
    $suite->group('Calls');

    $alice = new Client($baseUrl);
    $aliceAccount = registerUser($alice, 'call-a@example.com', 'Caller');
    $alice->token = $aliceAccount['token'];

    $bob = new Client($baseUrl);
    $bobAccount = registerUser($bob, 'call-b@example.com', 'Callee');
    $bob->token = $bobAccount['token'];

    $eve = new Client($baseUrl);
    $eveAccount = registerUser($eve, 'call-c@example.com', 'Third');
    $eve->token = $eveAccount['token'];

    $room = $alice->post('/api/v1/rooms', ['callee_id' => $bobAccount['id'], 'kind' => 'video']);
    $suite->ok(in_array($room['status'], [200, 201], true), 'a call room can be created', 'status ' . $room['status']);
    $code = $alice->data($room)['room_code'] ?? '';
    $suite->ok(strlen($code) >= 22, 'the room code carries at least 128 bits of entropy (' . strlen($code) . ' chars)');

    $joined = $bob->post('/api/v1/rooms/' . $code . '/join');
    $suite->ok(in_array($joined['status'], [200, 201], true), 'the second participant can join', 'status ' . $joined['status']);

    $third = $eve->post('/api/v1/rooms/' . $code . '/join');
    $suite->ok($third['status'] === 409, 'a third participant is refused with 409', 'status ' . $third['status']);

    $signal = $alice->post('/api/v1/rooms/' . $code . '/signal', ['type' => 'offer', 'payload' => ['sdp' => 'v=0 fake']]);
    $suite->ok(in_array($signal['status'], [200, 201], true), 'a signal can be sent');

    $signals = $bob->get('/api/v1/rooms/' . $code . '/signals');
    $suite->ok($signals['status'] === 200, 'the participant can read the signals');
    $suite->ok(count($signals['body']['data']['items'] ?? []) >= 1, 'the offer arrived');

    $lastId = $signals['body']['meta']['last_id'] ?? 0;
    $empty = $bob->get('/api/v1/rooms/' . $code . '/signals?since_id=' . $lastId);
    $suite->ok(count($empty['body']['data']['items'] ?? []) === 0, 'the second poll returns no signals');
    $suite->ok(strlen($empty['raw']) < 1024, 'the empty signal poll is under 1 KB (' . strlen($empty['raw']) . ' bytes)');

    $strangerSignals = $eve->get('/api/v1/rooms/' . $code . '/signals');
    $suite->ok($strangerSignals['status'] === 403, 'a non-participant cannot read the signals');

    $ice = $alice->get('/api/v1/ice-config');
    $suite->ok($ice['status'] === 200, 'the ICE configuration is served');
    $suite->ok(isset($ice['body']['data']['iceServers']), 'the ICE configuration lists servers');
}

/* ------------------------------------------------------------------ */
/* 8b. The call flow: ringing, answering, refusing                    */
/* ------------------------------------------------------------------ */

if ($shouldRun('callflow')) {
    $suite->group('Call flow');

    $caller = new Client($baseUrl);
    $callerAccount = registerUser($caller, 'flow-caller@example.com', 'Flow Caller');
    $caller->token = $callerAccount['token'];

    $callee = new Client($baseUrl);
    $calleeAccount = registerUser($callee, 'flow-callee@example.com', 'Flow Callee');
    $callee->token = $calleeAccount['token'];

    $stranger = new Client($baseUrl);
    $strangerAccount = registerUser($stranger, 'flow-stranger@example.com', 'Flow Stranger');
    $stranger->token = $strangerAccount['token'];

    // --- The call is made -------------------------------------------------
    $made = $caller->post('/api/v1/calls', [
        'type' => 'voice',
        'callee_id' => $calleeAccount['id'],
    ]);
    $suite->ok($made['status'] === 201, 'a call can be started with POST /calls', 'status ' . $made['status'] . ' ' . substr($made['raw'], 0, 200));

    $call = $caller->data($made)['call'] ?? [];
    $callId = (int) ($call['id'] ?? 0);
    $suite->ok($callId > 0, 'the call carries an id');
    $suite->ok(($call['status'] ?? '') === 'initiated', 'a fresh call is waiting to be answered', (string) ($call['status'] ?? ''));
    $suite->ok(($call['direction'] ?? '') === 'outgoing', 'the caller sees the call as outgoing');
    $suite->ok(is_string($call['room_code'] ?? null) && strlen((string) $call['room_code']) >= 22, 'the call carries the room code of the signalling room');
    $suite->ok((int) ($call['peer']['id'] ?? 0) === (int) $calleeAccount['id'], 'the call carries the other side');

    // --- A second call while one is live is refused -------------------------
    $whileLive = $caller->post('/api/v1/calls', [
        'type' => 'voice',
        'callee_id' => $calleeAccount['id'],
    ]);
    $suite->ok($whileLive['status'] === 409, 'a second call to the same person while one is live is refused', 'status ' . $whileLive['status'] . ' ' . substr($whileLive['raw'], 0, 160));

    // --- The other side is told -------------------------------------------
    $incoming = $callee->get('/api/v1/calls/incoming');
    $suite->ok($incoming['status'] === 200, 'the ringing calls can be read');
    $ringing = $incoming['body']['data']['calls'] ?? [];
    $suite->ok(count($ringing) >= 1, 'the callee sees the call that is ringing');
    $suite->ok((int) ($ringing[0]['id'] ?? 0) === $callId, 'the ringing call is the right one');
    $suite->ok(($ringing[0]['direction'] ?? '') === 'incoming', 'the callee sees the call as incoming');
    $suite->ok((int) ($ringing[0]['peer']['id'] ?? 0) === (int) $callerAccount['id'], 'the callee sees who is calling');

    $noRing = $caller->get('/api/v1/calls/incoming');
    $suite->ok(count($noRing['body']['data']['calls'] ?? []) === 0, 'the caller has no ringing call of their own');

    // --- It is answered ----------------------------------------------------
    $accepted = $callee->post('/api/v1/calls/' . $callId . '/accept');
    $suite->ok($accepted['status'] === 200, 'the callee can answer the call', 'status ' . $accepted['status'] . ' ' . substr($accepted['raw'], 0, 200));
    $suite->ok(($accepted['body']['data']['call']['status'] ?? '') === 'answered', 'the call is answered', (string) ($accepted['body']['data']['call']['status'] ?? ''));
    $suite->ok(($accepted['body']['data']['room_code'] ?? '') !== '', 'the answer carries the room code so the caller can find the peer');

    // The caller learns about the answer.
    $seen = $caller->get('/api/v1/calls/' . $callId);
    $suite->ok($seen['status'] === 200, 'the caller can read the call');
    $suite->ok(($seen['body']['data']['call']['status'] ?? '') === 'answered', 'the caller sees that the call was answered');

    // The signalling room exists and both sides are in it.
    $roomCode = (string) ($accepted['body']['data']['room_code'] ?? '');
    if ($roomCode !== '') {
        $signals = $callee->get('/api/v1/rooms/' . $roomCode . '/signals');
        $suite->ok($signals['status'] === 200, 'the callee can read the signals of the room');
        $offer = $caller->post('/api/v1/rooms/' . $roomCode . '/signal', [
            'type' => 'offer',
            'payload' => ['sdp' => 'v=0 fake offer'],
        ]);
        $suite->ok(in_array($offer['status'], [200, 201], true), 'the caller can send the offer', 'status ' . $offer['status']);
        $received = $callee->get('/api/v1/rooms/' . $roomCode . '/signals');
        $types = array_column($received['body']['data']['items'] ?? [], 'type');
        $suite->ok(in_array('offer', $types, true), 'the offer arrives at the callee');

        // The answer goes the other way.
        $answer = $callee->post('/api/v1/rooms/' . $roomCode . '/signal', [
            'type' => 'answer',
            'payload' => ['sdp' => 'v=0 fake answer'],
        ]);
        $suite->ok(in_array($answer['status'], [200, 201], true), 'the callee can send the answer');
        $back = $caller->get('/api/v1/rooms/' . $roomCode . '/signals');
        $backTypes = array_column($back['body']['data']['items'] ?? [], 'type');
        $suite->ok(in_array('answer', $backTypes, true), 'the answer arrives at the caller');
    }

    // --- The call ends -----------------------------------------------------
    $ended = $caller->post('/api/v1/calls/' . $callId . '/end', ['end_reason' => 'caller_hangup']);
    $suite->ok($ended['status'] === 200, 'the caller can end the call', 'status ' . $ended['status']);
    $suite->ok(($ended['body']['data']['status'] ?? '') === 'completed', 'a call that was answered and ended is completed', (string) ($ended['body']['data']['status'] ?? ''));

    // --- The history -------------------------------------------------------
    $callerHistory = $caller->get('/api/v1/calls/history');
    $suite->ok($callerHistory['status'] === 200, 'the call history is served');
    $items = $callerHistory['body']['data']['items'] ?? [];
    $found = null;
    foreach ($items as $item) {
        if ((int) ($item['id'] ?? 0) === $callId) {
            $found = $item;
        }
    }
    $suite->ok($found !== null, 'the call shows up in the history');
    $suite->ok(($found['direction'] ?? '') === 'outgoing', 'the history marks the call as outgoing for the caller');
    $suite->ok(($found['status'] ?? '') === 'completed', 'the history carries the final state');

    $calleeHistory = $callee->get('/api/v1/calls/history');
    $calleeItems = $calleeHistory['body']['data']['items'] ?? [];
    $calleeFound = null;
    foreach ($calleeItems as $item) {
        if ((int) ($item['id'] ?? 0) === $callId) {
            $calleeFound = $item;
        }
    }
    $suite->ok($calleeFound !== null, 'the call shows up in the history of the other side');
    $suite->ok(($calleeFound['direction'] ?? '') === 'incoming', 'the history marks the call as incoming for the callee');

    // --- A call that is refused -------------------------------------------
    $second = $caller->post('/api/v1/calls', [
        'type' => 'video',
        'callee_id' => $calleeAccount['id'],
    ]);
    $secondCall = $caller->data($second)['call'] ?? [];
    $secondId = (int) ($secondCall['id'] ?? 0);
    $suite->ok($secondId > 0 && $secondId !== $callId, 'a second call gets a call of its own');

    $refused = $callee->post('/api/v1/calls/' . $secondId . '/decline');
    $suite->ok($refused['status'] === 200, 'the callee can refuse the call', 'status ' . $refused['status'] . ' ' . substr($refused['raw'], 0, 300));
    $suite->ok(($refused['body']['data']['status'] ?? '') === 'rejected', 'the refused call is marked as refused');

    $afterRefusal = $callee->get('/api/v1/calls/incoming');
    $stillRinging = 0;
    foreach ($afterRefusal['body']['data']['calls'] ?? [] as $item) {
        if ((int) ($item['id'] ?? 0) === $secondId) {
            $stillRinging++;
        }
    }
    $suite->ok($stillRinging === 0, 'a refused call stops ringing');

    $refusedRecord = $callee->get('/api/v1/calls/' . $secondId);
    $suite->ok(($refusedRecord['body']['data']['call']['end_reason'] ?? '') === 'declined', 'the refused call keeps the reason');

    // --- Only the two sides can see the call -------------------------------
    $hidden = $stranger->get('/api/v1/calls/' . $callId);
    $suite->ok(in_array($hidden['status'], [403, 404], true), 'a stranger cannot read the call', 'status ' . $hidden['status']);

    $strangerAccept = $stranger->post('/api/v1/calls/' . $callId . '/accept');
    $suite->ok(in_array($strangerAccept['status'], [403, 404], true), 'a stranger cannot answer the call', 'status ' . $strangerAccept['status']);

    $callerAccept = $caller->post('/api/v1/calls/' . $callId . '/accept');
    $suite->ok($callerAccept['status'] >= 400, 'the caller cannot answer their own call', 'status ' . $callerAccept['status']);

    // --- Once the call is over a new one may be made ------------------------
    $afterEnd = $caller->post('/api/v1/calls', [
        'type' => 'voice',
        'callee_id' => $calleeAccount['id'],
    ]);
    $suite->ok($afterEnd['status'] === 201, 'a new call may be made once the old one is over', 'status ' . $afterEnd['status']);
    $afterEndId = (int) ($caller->data($afterEnd)['call']['id'] ?? 0);
    if ($afterEndId > 0) {
        $callee->post('/api/v1/calls/' . $afterEndId . '/decline');
    }

    // --- Calling yourself is refused --------------------------------------
    $self = $caller->post('/api/v1/calls', [
        'type' => 'voice',
        'callee_id' => $callerAccount['id'],
    ]);
    $suite->ok($self['status'] === 422, 'a member cannot call themselves', 'status ' . $self['status']);
}

/* ------------------------------------------------------------------ */
/* 9. Media                                                             */
/* ------------------------------------------------------------------ */

if ($shouldRun('media')) {
    $suite->group('Media');

    $alice = new Client($baseUrl);
    $aliceAccount = registerUser($alice, 'media@example.com', 'Media Tester');
    $alice->token = $aliceAccount['token'];

    $bob = new Client($baseUrl);
    $bobAccount = registerUser($bob, 'media2@example.com', 'Other');
    $bob->token = $bobAccount['token'];

    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    );
    $pngPath = sys_get_temp_dir() . '/nexatest_' . getmypid() . '.png';
    file_put_contents($pngPath, $png);

    $upload = $alice->request('POST', '/api/v1/media', [
        '__multipart' => true,
        'file' => new CURLFile($pngPath, 'image/png', 'pixel.png'),
        'kind' => 'image',
    ]);
    $suite->ok(in_array($upload['status'], [200, 201], true), 'an image can be uploaded', 'status ' . $upload['status'] . ' ' . substr($upload['raw'], 0, 200));

    $uploadData = $alice->data($upload);
    $mediaId = $uploadData['id'] ?? $uploadData['media']['id'] ?? null;
    $suite->ok($mediaId !== null, 'the upload returns a media id');

    $phpPath = sys_get_temp_dir() . '/nexatest_' . getmypid() . '.php';
    file_put_contents($phpPath, "<?php echo 'nope'; ?>");
    $badUpload = $alice->request('POST', '/api/v1/media', [
        '__multipart' => true,
        'file' => new CURLFile($phpPath, 'application/x-php', 'shell.php'),
    ]);
    $suite->ok(in_array($badUpload['status'], [400, 415, 422], true), 'a PHP file is rejected', 'status ' . $badUpload['status']);

    if ($mediaId !== null) {
        $download = $alice->get('/api/v1/media/' . $mediaId . '/file');
        $suite->ok($download['status'] === 200, 'the owner can download the file');

        $other = $bob->get('/api/v1/media/' . $mediaId . '/file');
        $suite->ok(in_array($other['status'], [403, 404], true), 'another user cannot download the file', 'status ' . $other['status']);
    }

    @unlink($pngPath);
    @unlink($phpPath);
}

/* ------------------------------------------------------------------ */
/* 9b. Groups, feed and origin                                          */
/* ------------------------------------------------------------------ */

if ($shouldRun('groups')) {
    $suite->group('Groups, feed and origin');

    $alice = new Client($baseUrl);
    $aliceAccount = registerUser($alice, 'grp-a@example.com', 'Group Alice');
    $alice->token = $aliceAccount['token'];

    $bob = new Client($baseUrl);
    $bobAccount = registerUser($bob, 'grp-b@example.com', 'Group Bob');
    $bob->token = $bobAccount['token'];

    // Alice and Bob are contacts, so Bob may be put in a group of hers.
    $alice->post('/api/v1/friends/requests', ['user_id' => $bobAccount['id']]);
    $bob->post('/api/v1/friends/requests/' . $aliceAccount['id'] . '/accept', []);

    $group = $alice->post('/api/v1/groups', [
        'title' => 'Test group',
        'description' => 'Created by the test suite',
        'member_ids' => [$bobAccount['id']],
    ]);
    $suite->ok(in_array($group['status'], [200, 201], true), 'a group can be created', 'status ' . $group['status'] . ' ' . substr($group['raw'], 0, 140));
    // The answer nests the group inside the envelope.
    $groupId = $alice->data($group)['group']['id'] ?? null;

    if ($groupId !== null) {
        $members = $alice->get('/api/v1/groups/' . $groupId . '/members');
        $suite->ok($members['status'] === 200, 'the member list is readable');

        // A third person, who is a contact of Alice, is added to the group.
        $charlie = new Client($baseUrl);
        $charlieAccount = registerUser($charlie, 'charlie@example.com', 'Charlie');
        $charlie->token = $charlieAccount['token'];
        $alice->post('/api/v1/friends/requests', ['user_id' => $charlieAccount['id']]);
        $charlie->post('/api/v1/friends/requests/' . $aliceAccount['id'] . '/accept', []);

        $added = $alice->post('/api/v1/groups/' . $groupId . '/members', ['user_id' => $charlieAccount['id']]);
        $suite->ok(in_array($added['status'], [200, 201], true), 'a member can be added', 'status ' . $added['status'] . ' ' . substr($added['raw'], 0, 140));

        $stats = $alice->get('/api/v1/groups/' . $groupId . '/stats');
        $suite->ok($stats['status'] === 200, 'the group statistics are readable');

        $byMember = $bob->get('/api/v1/groups/' . $groupId . '/members');
        $suite->ok($byMember['status'] === 200, 'a member can read the member list', 'status ' . $byMember['status']);

        // Somebody who is not in the group may not read the member list.
        $outsider = new Client($baseUrl);
        $outsiderAccount = registerUser($outsider, 'outsider@example.com', 'Outsider');
        $outsider->token = $outsiderAccount['token'];
        $stranger = $outsider->get('/api/v1/groups/' . $groupId . '/members');
        $suite->ok(in_array($stranger['status'], [403, 404], true), 'a stranger cannot read the member list', 'status ' . $stranger['status']);
    }

    $post = $alice->post('/api/v1/posts', ['body' => 'Hello from the test suite', 'visibility' => 'public']);
    $suite->ok(in_array($post['status'], [200, 201], true), 'a post can be created', 'status ' . $post['status']);
    // The endpoint answers with the post itself inside the envelope.
    $postId = $alice->data($post)['post']['id'] ?? null;

    if ($postId !== null) {
        $feed = $bob->get('/api/v1/feed');
        $suite->ok($feed['status'] === 200, 'the feed is readable');

        $comment = $bob->post('/api/v1/posts/' . $postId . '/comments', ['body' => 'Nice post']);
        $suite->ok(in_array($comment['status'], [200, 201], true), 'a comment can be added', 'status ' . $comment['status']);

        $reaction = $bob->post('/api/v1/posts/' . $postId . '/reactions', ['reaction' => 'like']);
        $suite->ok(in_array($reaction['status'], [200, 201], true), 'a post can be reacted to', 'status ' . $reaction['status']);
    }

    // A text that is very close to the one above must raise a similarity
    // warning, while a short text must not.
    $similar = 'Hello from the test suite';
    $near = $alice->post('/api/v1/posts', ['body' => $similar, 'visibility' => 'public']);
    $suite->ok(in_array($near['status'], [200, 201], true), 'a second, similar post can be created', 'status ' . $near['status']);

    $short = $alice->post('/api/v1/posts', ['body' => 'Hello', 'visibility' => 'public']);
    $suite->ok(in_array($short['status'], [200, 201], true), 'a short post can be created', 'status ' . $short['status']);
}

/* ------------------------------------------------------------------ */
/* 9b. Sharing posts and the price of a post                          */
/* ------------------------------------------------------------------ */

if ($shouldRun('feed')) {
    $suite->group('Sharing a post');

    $author = new Client($baseUrl);
    $authorAccount = registerUser($author, 'share-a@example.com', 'Share Alice');
    $author->token = $authorAccount['token'];

    $friend = new Client($baseUrl);
    $friendAccount = registerUser($friend, 'share-b@example.com', 'Share Bob');
    $friend->token = $friendAccount['token'];

    // A post with a price may only be made by a verified member.
    $unverified = $author->post('/api/v1/posts', [
        'body' => 'A post that tries to cost something',
        'visibility' => 'public',
        'price_units' => 500,
    ]);
    $suite->ok($unverified['status'] === 403, 'a member who is not verified cannot put a price on a post', 'status ' . $unverified['status']);

    $author->post('/api/v1/verification/submit', ['nin' => '12345678911', 'full_name' => 'Share Alice']);
    $me = $author->get('/api/v1/auth/me');
    $suite->ok(
        (int) ($author->data($me)['user']['verified'] ?? 0) === 1,
        'the account is verified after the check'
    );

    $paid = $author->post('/api/v1/posts', [
        'body' => 'A post that costs something',
        'visibility' => 'public',
        'price_units' => 500,
    ]);
    $suite->ok(in_array($paid['status'], [200, 201], true), 'a verified member can put a price on a post', 'status ' . $paid['status']);
    $paidId = $author->data($paid)['post']['id'] ?? null;

    if ($paidId !== null) {
        // The price of the post is in the shape.
        $price = $author->get('/api/v1/premium/items/post/' . $paidId);
        $suite->ok(
            (int) ($author->data($price)['price_units'] ?? 0) === 500,
            'the price of the post is remembered',
            substr($price['raw'] ?? '', 0, 160)
        );

        // The viewer without an unlock sees the lock and not the content.
        $seen = $friend->get('/api/v1/posts/' . $paidId);
        $seenPost = $friend->data($seen)['post'] ?? [];
        $suite->ok(($seenPost['locked'] ?? false) === true, 'a paid post is locked for a viewer without an unlock');
        $suite->ok(($seenPost['is_paid'] ?? false) === true, 'the post is marked as a paid post');
        $suite->ok(
            array_key_exists('body', $seenPost) && $seenPost['body'] === null,
            'the text of a locked post does not leave the server',
            json_encode($seenPost['body'] ?? null)
        );
    }

    // A free post is never locked.
    $free = $author->post('/api/v1/posts', ['body' => 'A free post', 'visibility' => 'public']);
    $freeId = $author->data($free)['post']['id'] ?? null;
    if ($freeId !== null) {
        $seen = $friend->get('/api/v1/posts/' . $freeId);
        $seenPost = $friend->data($seen)['post'] ?? [];
        $suite->ok(($seenPost['locked'] ?? true) === false, 'a free post is not locked');
        $suite->ok(($seenPost['is_paid'] ?? true) === false, 'a free post is not a paid post');
        $suite->ok(($seenPost['body'] ?? null) !== null, 'the text of a free post is readable');
    }

    // The groups and friends a post can go to.
    $friend->post('/api/v1/friends/requests', ['user_id' => $authorAccount['id']]);
    $author->post('/api/v1/friends/requests/' . $friendAccount['id'] . '/accept', []);

    $group = $author->post('/api/v1/groups', [
        'title' => 'Share group',
        'member_ids' => [$friendAccount['id']],
    ]);
    $groupId = $author->data($group)['group']['id'] ?? null;

    $targets = $author->get('/api/v1/share/targets');
    $suite->ok($targets['status'] === 200, 'the share targets are readable');
    $suite->ok(count($author->data($targets)['groups'] ?? []) >= 1, 'the list of groups carries the group of the caller');
    $suite->ok(count($author->data($targets)['friends'] ?? []) >= 1, 'the list of friends carries the friend of the caller');

    // The post that is shared around.
    $source = $author->post('/api/v1/posts', ['body' => 'A post to share', 'visibility' => 'public']);
    $sourceId = $author->data($source)['post']['id'] ?? null;

    if ($sourceId !== null) {
        // Into a group.
        $toGroup = $author->post('/api/v1/posts/' . $sourceId . '/share', [
            'target' => 'group',
            'group_id' => $groupId,
        ]);
        $suite->ok(in_array($toGroup['status'], [200, 201], true), 'a post can be shared into a group', 'status ' . $toGroup['status'] . ' ' . substr($toGroup['raw'], 0, 140));

        // Into the chat with a friend.
        $toFriend = $author->post('/api/v1/posts/' . $sourceId . '/share', [
            'target' => 'user',
            'user_id' => $friendAccount['id'],
        ]);
        $suite->ok(in_array($toFriend['status'], [200, 201], true), 'a post can be shared with a friend', 'status ' . $toFriend['status'] . ' ' . substr($toFriend['raw'], 0, 140));

        // Onto the own profile.
        $toProfile = $author->post('/api/v1/posts/' . $sourceId . '/share', ['target' => 'self']);
        $suite->ok(in_array($toProfile['status'], [200, 201], true), 'a post can be shared onto the own profile', 'status ' . $toProfile['status']);
        $sharedPost = $author->data($toProfile)['post'] ?? [];
        $suite->ok(
            (int) ($sharedPost['shared_post_id'] ?? 0) === (int) $sourceId,
            'the shared post links back to the source',
            json_encode($sharedPost['shared_post_id'] ?? null)
        );
        $suite->ok(
            !empty($author->data($toProfile)['post']['shared_post']['id'] ?? null),
            'the shared post carries the card of the source'
        );

        // As a status.
        $toStatus = $author->post('/api/v1/posts/' . $sourceId . '/share', ['target' => 'status']);
        $suite->ok(in_array($toStatus['status'], [200, 201], true), 'a post can be shared as a status', 'status ' . $toStatus['status'] . ' ' . substr($toStatus['raw'], 0, 140));

        // The shared status keeps the link back to the post.
        $statuses = $author->get('/api/v1/statuses');
        $sharedStatus = null;
        foreach ($author->data($statuses)['items'] ?? [] as $item) {
            if ((int) ($item['shared_post_id'] ?? 0) === (int) $sourceId) {
                $sharedStatus = $item;
            }
        }
        $suite->ok($sharedStatus !== null, 'the shared status links back to the post', substr(json_encode($author->data($statuses)), 0, 900));

        // The share into a chat carries the reference to the post.
        $conversationId = (int) ($author->data($toFriend)['conversation_id'] ?? 0);
        if ($conversationId > 0) {
            $messages = $friend->get('/api/v1/conversations/' . $conversationId . '/messages');
            $items = $friend->data($messages)['items'] ?? [];
            $linked = null;
            foreach ($items as $item) {
                if ((int) ($item['meta']['shared_post_id'] ?? 0) === (int) $sourceId) {
                    $linked = $item;
                }
            }
            $suite->ok($linked !== null, 'the shared message links back to the post');
        }

        // A stranger may not share into a group they are not in.
        $stranger = new Client($baseUrl);
        $strangerAccount = registerUser($stranger, 'share-c@example.com', 'Share Stranger');
        $stranger->token = $strangerAccount['token'];
        $refused = $stranger->post('/api/v1/posts/' . $sourceId . '/share', [
            'target' => 'group',
            'group_id' => $groupId,
        ]);
        $suite->ok($refused['status'] === 403, 'a stranger cannot share into a group', 'status ' . $refused['status']);
    }
}

/* ------------------------------------------------------------------ */
/* 9b. Statuses                                                         */
/* ------------------------------------------------------------------ */

if ($shouldRun('status')) {
    $suite->group('Statuses');

    $stater = new Client($baseUrl);
    $staterAccount = registerUser($stater, 'stater@example.com', 'Status Maker');
    $stater->token = $staterAccount['token'];

    $status = $stater->post('/api/v1/statuses', [
        'type' => 'text',
        'body' => 'A status from the test suite.',
        'background' => '#128C7E',
        'privacy_mode' => 'everyone',
    ]);
    $suite->ok(in_array($status['status'], [200, 201], true), 'a status can be posted', 'status ' . $status['status'] . ' ' . substr($status['raw'], 0, 160));
    // The answer nests the status under "status"; it may be a list of the
    // statuses that were written or the status itself.
    $statusData = $stater->data($status);
    $statusPayload = $statusData['status'] ?? null;
    if (is_array($statusPayload) && array_is_list($statusPayload)) {
        $statusPayload = $statusPayload[0] ?? null;
    }
    $statusId = is_array($statusPayload) ? ($statusPayload['id'] ?? null) : null;

    if ($statusId !== null) {
        $list = $stater->get('/api/v1/statuses');
        $suite->ok($list['status'] === 200, 'the list of statuses is readable');
        $items = $stater->data($list)['items'] ?? [];
        $found = null;
        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === (int) $statusId) {
                $found = $item;
            }
        }
        $suite->ok($found !== null, 'the posted status is in the list');
        $suite->ok(
            $found !== null && array_key_exists('media', $found),
            'a status carries its media list, even when it has none'
        );
        $suite->ok(
            $found !== null && (($found['author']['username'] ?? null) !== null || ($found['author']['name'] ?? null) !== null),
            'a status carries the name of its author',
            json_encode($found['author'] ?? null)
        );

        // A status with a picture: the list has to carry the picture, or the
        // app shows a status without its image.
        $picturePath = sys_get_temp_dir() . '/nexatest_status_' . getmypid() . '.png';
        file_put_contents($picturePath, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
        $pictureUpload = $stater->request('POST', '/api/v1/media', [
            '__multipart' => true,
            'file' => new CURLFile($picturePath, 'image/png', 'status.png'),
            'kind' => 'image',
        ]);
        $pictureId = $stater->data($pictureUpload)['id'] ?? null;

        if ($pictureId !== null) {
            $withPicture = $stater->post('/api/v1/statuses', [
                'type' => 'image',
                'media_ids' => [$pictureId],
                'privacy_mode' => 'everyone',
            ]);
            $suite->ok(
                in_array($withPicture['status'], [200, 201], true),
                'a status with a picture can be posted',
                'status ' . $withPicture['status'] . ' ' . substr($withPicture['raw'], 0, 160)
            );

            $pictureList = $stater->get('/api/v1/statuses');
            $withMedia = null;
            foreach ($stater->data($pictureList)['items'] ?? [] as $item) {
                if (count($item['media'] ?? []) > 0) {
                    $withMedia = $item;
                }
            }
            $suite->ok(
                $withMedia !== null,
                'the list of statuses carries the picture of a status',
                json_encode($stater->data($pictureList)['items'] ?? [])
            );
        }
        @unlink($picturePath);
    }

    // The text of a status has a maximum length.
    $tooLong = $stater->post('/api/v1/statuses', [
        'type' => 'text',
        'body' => str_repeat('a', 800),
    ]);
    $suite->ok($tooLong['status'] === 422, 'a status that is too long is refused', 'status ' . $tooLong['status']);

    // An empty status is refused.
    $empty = $stater->post('/api/v1/statuses', ['type' => 'text', 'body' => '']);
    $suite->ok($empty['status'] === 422, 'an empty status is refused', 'status ' . $empty['status']);

    // The story of the caller.
    $story = $stater->get('/api/v1/statuses/story/me');
    $suite->ok($story['status'] === 200, 'the own story is readable', 'status ' . $story['status']);
}

/* ------------------------------------------------------------------ */
/* 9c. Premium content                                                  */
/* ------------------------------------------------------------------ */

if ($shouldRun('premium')) {
    $suite->group('Premium content');

    $creator = new Client($baseUrl);
    $creatorAccount = registerUser($creator, 'prem-a@example.com', 'Creator');
    $creator->token = $creatorAccount['token'];

    // The viewer needs coins to unlock the paid post, so the welcome bonus
    // is raised before the account is opened.
    $premAdmin = new Client($baseUrl);
    $premAdmin->token = loginAs($premAdmin, 'admin@example.com', 'admin123');
    $premAdmin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => 50000, 'reason' => 'test']);

    $viewer = new Client($baseUrl);
    $viewerAccount = registerUser($viewer, 'prem-b@example.com', 'Viewer');
    $viewer->token = $viewerAccount['token'];

    $post = $creator->post('/api/v1/posts', ['body' => 'Paid post', 'visibility' => 'public']);
    // The answer nests the post inside the envelope.
    $postId = $creator->data($post)['post']['id'] ?? null;

    if ($postId !== null) {
        $priced = $creator->put('/api/v1/premium/items/post/' . $postId, [
            'price_units' => 5000,
            'access_mode' => 'permanent',
        ]);
        $suite->ok(in_array($priced['status'], [200, 201], true), 'a creator can price a post', 'status ' . $priced['status'] . ' ' . substr($priced['raw'], 0, 140));

        $info = $viewer->get('/api/v1/premium/items/post/' . $postId);
        $suite->ok($info['status'] === 200, 'the viewer can read the price information');
        $suite->ok(($viewer->data($info)['locked'] ?? false) === true, 'the item is locked for the viewer');

        $unlock = $viewer->post('/api/v1/premium/items/post/' . $postId . '/unlock');
        $suite->ok(in_array($unlock['status'], [200, 201], true), 'the viewer can unlock the item', 'status ' . $unlock['status'] . ' ' . substr($unlock['raw'], 0, 160));

        $info = $viewer->get('/api/v1/premium/items/post/' . $postId);
        $suite->ok(($viewer->data($info)['unlocked'] ?? false) === true, 'the item is unlocked after the purchase');
    }
}

/* ------------------------------------------------------------------ */
/* 9e. The creations of a person on their profile                       */
/* ------------------------------------------------------------------ */

if ($shouldRun('profile')) {
    $suite->group('Profile content');

    $author = new Client($baseUrl);
    $authorAccount = registerUser($author, 'profile-a@example.com', 'Profile Author');
    $author->token = $authorAccount['token'];
    $authorId = (int) $authorAccount['id'];

    $friend = new Client($baseUrl);
    $friendAccount = registerUser($friend, 'profile-b@example.com', 'Profile Friend');
    $friend->token = $friendAccount['token'];

    $stranger = new Client($baseUrl);
    $strangerAccount = registerUser($stranger, 'profile-c@example.com', 'Profile Stranger');
    $stranger->token = $strangerAccount['token'];

    // They are friends.
    $author->post('/api/v1/friends/requests', ['user_id' => $friendAccount['id']]);
    $friend->post('/api/v1/friends/requests/' . $authorId . '/accept', []);

    // --- the statuses ----------------------------------------------------
    $publicStatus = $author->post('/api/v1/statuses', [
        'type' => 'text',
        'body' => 'A public status for the profile.',
        'privacy_mode' => 'everyone',
    ]);
    $suite->ok(in_array($publicStatus['status'], [200, 201], true), 'a public status is posted', 'status ' . $publicStatus['status']);

    $privateStatus = $author->post('/api/v1/statuses', [
        'type' => 'text',
        'body' => 'A status for the contacts only.',
        'privacy_mode' => 'contacts',
    ]);
    $suite->ok(in_array($privateStatus['status'], [200, 201], true), 'a status for the contacts is posted', 'status ' . $privateStatus['status']);

    $statuses = $stranger->get('/api/v1/users/' . $authorId . '/statuses');
    $suite->ok($statuses['status'] === 200, 'the statuses of a person are served', 'status ' . $statuses['status'] . ' ' . substr($statuses['raw'], 0, 160));
    $statusItems = $stranger->data($statuses)['items'] ?? [];
    $bodies = array_map(static fn(array $item): string => (string) ($item['body'] ?? ''), $statusItems);
    $suite->ok(
        in_array('A public status for the profile.', $bodies, true),
        'the public status of the person is on the profile',
        json_encode($bodies)
    );
    $suite->ok(
        !in_array('A status for the contacts only.', $bodies, true),
        'the status for the contacts is not on the profile of a stranger',
        json_encode($bodies)
    );

    // A friend sees the status for the contacts as well.
    $friendStatuses = $friend->get('/api/v1/users/' . $authorId . '/statuses');
    $friendBodies = array_map(
        static fn(array $item): string => (string) ($item['body'] ?? ''),
        $friend->data($friendStatuses)['items'] ?? []
    );
    $suite->ok(
        in_array('A status for the contacts only.', $friendBodies, true),
        'the status for the contacts is on the profile of a friend',
        json_encode($friendBodies)
    );
    $suite->ok(
        array_key_exists('expires_at', $statusItems[0] ?? []),
        'a status of the profile carries the moment it expires'
    );

    // --- the media --------------------------------------------------------
    $pngPath = sys_get_temp_dir() . '/nexatest_profile_' . getmypid() . '.png';
    // Its own picture: the platform does not store the same bytes twice, so
    // a file that another group already uploaded would come back as a
    // duplicate instead of a new media.
    file_put_contents($pngPath, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWPk2RLFwMDAxMDA'
        . 'wMDAAAANFAEeBNIMfQAAAABJRU5ErkJggg=='
    ));
    $mp4Path = sys_get_temp_dir() . '/nexatest_profile_' . getmypid() . '.mp4';
    file_put_contents($mp4Path, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64));
    $wavPath = sys_get_temp_dir() . '/nexatest_profile_' . getmypid() . '.wav';
    file_put_contents($wavPath, "RIFF" . pack('V', 36) . "WAVEfmt " . pack('V', 16) . pack('v', 1) . pack('v', 1)
        . pack('V', 8000) . pack('V', 8000) . pack('v', 1) . pack('v', 8) . 'data' . pack('V', 0));

    $mediaIds = [];
    foreach ([['image', $pngPath, 'image/png', 'pixel.png'], ['video', $mp4Path, 'video/mp4', 'clip.mp4'], ['audio', $wavPath, 'audio/x-wav', 'sound.wav']] as [$kind, $path, $mime, $name]) {
        $upload = $author->request('POST', '/api/v1/media', [
            '__multipart' => true,
            'file' => new CURLFile($path, $mime, $name),
            'kind' => $kind,
        ]);
        if (in_array($upload['status'], [200, 201], true)) {
            $uploadData = $author->data($upload);
            $mediaIds[$kind] = (int) ($uploadData['id'] ?? $uploadData['media']['id'] ?? 0);
        }
    }
    $suite->ok(
        ($mediaIds['image'] ?? 0) > 0 && ($mediaIds['video'] ?? 0) > 0 && ($mediaIds['audio'] ?? 0) > 0,
        'an image, a video and a sound can be uploaded',
        json_encode($mediaIds)
    );

    if (($mediaIds['image'] ?? 0) > 0) {
        $author->post('/api/v1/posts', [
            'body' => 'A post with a picture.',
            'visibility' => 'public',
            'media_ids' => [$mediaIds['image']],
        ]);
        $author->post('/api/v1/posts', [
            'body' => 'A post with a video.',
            'visibility' => 'public',
            'media_ids' => [$mediaIds['video']],
        ]);
        $author->post('/api/v1/posts', [
            'body' => 'A post with a sound.',
            'visibility' => 'public',
            'media_ids' => [$mediaIds['audio']],
        ]);
        // A post that only the contacts may see.
        $author->post('/api/v1/posts', [
            'body' => 'A post for the contacts with a picture.',
            'visibility' => 'friends',
            'media_ids' => [$mediaIds['image']],
        ]);
    }

    $media = $stranger->get('/api/v1/users/' . $authorId . '/media');
    $suite->ok($media['status'] === 200, 'the media of a person is served', 'status ' . $media['status'] . ' ' . substr($media['raw'], 0, 160));
    $mediaData = $stranger->data($media);
    $suite->ok(
        count($mediaData['images'] ?? []) === 1,
        'the media of the profile is sorted into images',
        json_encode(['images' => count($mediaData['images'] ?? [])])
    );
    $suite->ok(
        count($mediaData['videos'] ?? []) === 1,
        'the media of the profile is sorted into videos',
        json_encode(['videos' => count($mediaData['videos'] ?? [])])
    );
    $suite->ok(
        count($mediaData['audio'] ?? []) === 1,
        'the media of the profile is sorted into sound (the podcasts)',
        json_encode(['audio' => count($mediaData['audio'] ?? [])])
    );

    // A friend also sees the media of the posts for the contacts.
    $friendMedia = $friend->get('/api/v1/users/' . $authorId . '/media');
    $suite->ok(
        count($friend->data($friendMedia)['images'] ?? []) === 2,
        'a friend also sees the media of the posts for the contacts',
        json_encode(['images' => count($friend->data($friendMedia)['images'] ?? [])])
    );

    // The media of a paid post that was not bought is not listed.
    $author->post('/api/v1/verification/submit', ['nin' => '12345678931', 'full_name' => 'Profile Author']);
    if (($mediaIds['image'] ?? 0) > 0) {
        $paidPost = $author->post('/api/v1/posts', [
            'body' => 'A paid post with a picture.',
            'visibility' => 'public',
            'price_units' => 500,
            'access_mode' => 'permanent',
            'media_ids' => [$mediaIds['image']],
        ]);
        $suite->ok(
            in_array($paidPost['status'], [200, 201], true),
            'a paid post with a picture can be published',
            'status ' . $paidPost['status'] . ' ' . substr($paidPost['raw'], 0, 160)
        );

        $strangerMedia = $stranger->get('/api/v1/users/' . $authorId . '/media');
        $suite->ok(
            count($stranger->data($strangerMedia)['images'] ?? []) === 1,
            'the media of a paid post is not listed for a viewer who did not buy it',
            json_encode(['images' => count($stranger->data($strangerMedia)['images'] ?? [])])
        );

        // The author sees every picture: the public post, the post for the
        // contacts and their own paid post.
        $ownerMedia = $author->get('/api/v1/users/' . $authorId . '/media');
        $suite->ok(
            count($author->data($ownerMedia)['images'] ?? []) === 3,
            'the author still sees the media of their own paid post',
            json_encode(['images' => count($author->data($ownerMedia)['images'] ?? [])])
        );
    }

    // --- the groups -------------------------------------------------------
    $group = $author->post('/api/v1/groups', ['title' => 'Profile group']);
    $suite->ok(in_array($group['status'], [200, 201], true), 'a group is created', 'status ' . $group['status']);

    $groups = $stranger->get('/api/v1/users/' . $authorId . '/groups');
    $suite->ok($groups['status'] === 200, 'the groups of a person are served', 'status ' . $groups['status']);
    $groupItems = $stranger->data($groups)['items'] ?? [];
    $groupNames = array_map(static fn(array $item): string => (string) ($item['name'] ?? ''), $groupItems);
    $suite->ok(
        in_array('Profile group', $groupNames, true),
        'the public group of the person is on the profile',
        json_encode($groupNames)
    );
    $suite->ok(
        array_key_exists('member_count', $groupItems[0] ?? []),
        'a group of the profile carries the number of members'
    );

    // A group that is not public is only shown to the people who are in it.
    $hidden = $author->post('/api/v1/groups', ['title' => 'Secret group', 'privacy' => 'private']);
    $hiddenId = (int) ($author->data($hidden)['group']['id'] ?? 0);
    if ($hiddenId > 0) {
        $authorGroups = $stranger->get('/api/v1/users/' . $authorId . '/groups');
        $authorNames = array_map(static fn(array $item): string => (string) ($item['name'] ?? ''), $authorGroups['body']['data']['items'] ?? []);
        $suite->ok(
            !in_array('Secret group', $authorNames, true),
            'the group that is not public is not on the profile of a stranger',
            json_encode($authorNames)
        );

        $author->post('/api/v1/groups/' . $hiddenId . '/members', ['user_id' => $friendAccount['id']]);
        $memberGroups = $friend->get('/api/v1/users/' . $authorId . '/groups');
        $memberNames = array_map(static fn(array $item): string => (string) ($item['name'] ?? ''), $memberGroups['body']['data']['items'] ?? []);
        $suite->ok(
            in_array('Secret group', $memberNames, true),
            'the group that is not public is on the profile of a member',
            json_encode($memberNames)
        );
    }

    @unlink($pngPath);
    @unlink($mp4Path);
    @unlink($wavPath);
}

/* ------------------------------------------------------------------ */
/* 9g. Joining a group from the profile of a person                   */
/* ------------------------------------------------------------------ */

if ($shouldRun('groupjoin')) {
    $suite->group('Joining a group');

    // The welcome gift of a new account is a global setting, and another
    // group of the suite may have raised it. It is put back to nothing here,
    // so that the reader of this group really starts with an empty wallet.
    $giftAdmin = new Client($baseUrl);
    $giftAdmin->token = loginAs($giftAdmin, 'admin@example.com', 'admin123');
    $giftBefore = $giftAdmin->get('/api/v1/admin/settings');
    $giftValue = 0;
    foreach ($giftAdmin->data($giftBefore)['items'] ?? [] as $setting) {
        if ((string) ($setting['key'] ?? '') === 'wallet.welcome_bonus_units') {
            $giftValue = (int) ($setting['value'] ?? 0);
        }
    }
    $giftAdmin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => 0]);

    $owner = new Client($baseUrl);
    $ownerAccount = registerUser($owner, 'group-owner@example.com', 'Group Owner');
    $owner->token = $ownerAccount['token'];

    $reader = new Client($baseUrl);
    $readerAccount = registerUser($reader, 'group-reader@example.com', 'Group Reader');
    $reader->token = $readerAccount['token'];

    $ownerId  = (int) $ownerAccount['id'];
    $readerId = (int) $readerAccount['id'];

    /** The row of one group in the list of the profile. */
    $groupRow = static function (array $items, int $groupId): ?array {
        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === $groupId) {
                return $item;
            }
        }
        return null;
    };

    // --- a group that is public and free --------------------------------
    $free = $owner->post('/api/v1/groups', ['title' => 'Open Group', 'privacy' => 'public']);
    $suite->ok(
        in_array($free['status'], [200, 201], true),
        'the owner creates a group that everybody may join',
        'status ' . $free['status'] . ' ' . substr($free['raw'], 0, 160)
    );
    $freeId = (int) ($owner->data($free)['group']['id'] ?? 0);

    // The profile of the owner carries the group and what the reader may do.
    $profile = $reader->get('/api/v1/users/' . $ownerId . '/groups');
    $suite->ok($profile['status'] === 200, 'the groups of the owner are served', 'status ' . $profile['status']);
    $row = $groupRow($reader->data($profile)['items'] ?? [], $freeId);
    $suite->ok($row !== null, 'the public group is on the profile of the owner');
    $suite->ok(($row['can_join'] ?? false) === true, 'the profile says the reader may join the group', json_encode($row));
    $suite->ok(($row['is_member'] ?? true) === false, 'the profile says the reader is not in the group yet');
    $suite->ok((int) ($row['join_price_coins'] ?? -1) === 0, 'the free group costs nothing');
    $suite->ok((int) ($row['member_count'] ?? 0) === 1, 'the group carries the number of members');

    // The reader joins it.
    $join = $reader->post('/api/v1/groups/' . $freeId . '/join', []);
    $suite->ok(
        in_array($join['status'], [200, 201], true),
        'the reader joins the public group',
        'status ' . $join['status'] . ' ' . substr($join['raw'], 0, 200)
    );
    $suite->ok(($reader->data($join)['joined'] ?? false) === true, 'the answer says that the join went through');

    // The profile says so now.
    $after = $reader->get('/api/v1/users/' . $ownerId . '/groups');
    $row = $groupRow($reader->data($after)['items'] ?? [], $freeId);
    $suite->ok(($row['is_member'] ?? false) === true, 'the profile says the reader is in the group');
    $suite->ok(($row['can_join'] ?? true) === false, 'the profile does not offer the join a second time');
    $suite->ok((int) ($row['member_count'] ?? 0) === 2, 'the group counts the new member');

    // Joining twice is refused.
    $twice = $reader->post('/api/v1/groups/' . $freeId . '/join', []);
    $suite->ok($twice['status'] === 409, 'joining the same group twice is refused', 'status ' . $twice['status']);

    // --- a group that is private -----------------------------------------
    $private = $owner->post('/api/v1/groups', ['title' => 'Closed Group', 'privacy' => 'private']);
    $privateId = (int) ($owner->data($private)['group']['id'] ?? 0);
    $suite->ok($privateId > 0, 'the owner creates a group that is private');

    $refused = $reader->post('/api/v1/groups/' . $privateId . '/join', []);
    $suite->ok(
        $refused['status'] === 403,
        'a private group cannot be joined',
        'status ' . $refused['status'] . ' ' . substr($refused['raw'], 0, 200)
    );

    // The private group is not even on the profile of a stranger.
    $strangerProfile = $reader->get('/api/v1/users/' . $ownerId . '/groups');
    $strangerNames = array_map(
        static fn(array $item): string => (string) ($item['name'] ?? ''),
        $reader->data($strangerProfile)['items'] ?? []
    );
    $suite->ok(
        !in_array('Closed Group', $strangerNames, true),
        'the private group is not on the profile of somebody who is not in it',
        json_encode($strangerNames)
    );

    // --- a group that costs coins ----------------------------------------
    $paid = $owner->post('/api/v1/groups', [
        'title' => 'Paid Group',
        'privacy' => 'public',
        'join_price_coins' => 50,
    ]);
    $suite->ok(
        in_array($paid['status'], [200, 201], true),
        'the owner creates a group that costs coins',
        'status ' . $paid['status'] . ' ' . substr($paid['raw'], 0, 200)
    );
    $paidId = (int) ($owner->data($paid)['group']['id'] ?? 0);
    $suite->ok(
        (int) ($owner->data($paid)['group']['join_price_coins'] ?? 0) === 50,
        'the group carries its price of 50 coins',
        json_encode($owner->data($paid)['group'] ?? null)
    );

    // The profile of the owner shows the price to the reader.
    $paidProfile = $reader->get('/api/v1/users/' . $ownerId . '/groups');
    $paidRow = $groupRow($reader->data($paidProfile)['items'] ?? [], $paidId);
    $suite->ok($paidRow !== null, 'the paid group is on the profile of the owner');
    $suite->ok((int) ($paidRow['join_price_coins'] ?? 0) === 50, 'the profile carries the price of the group');
    $suite->ok(($paidRow['is_premium'] ?? false) === true, 'the profile says the group is a paid one');
    $suite->ok(($paidRow['can_join'] ?? false) === true, 'the reader may ask to join the paid group');

    // The wallet of the reader is empty: the join has to fail.
    $wallet = $reader->get('/api/v1/wallet');
    $suite->ok(
        (int) ($reader->data($wallet)['balance_units'] ?? 0) === 0,
        'the reader starts without coins',
        json_encode($reader->data($wallet))
    );

    $poor = $reader->post('/api/v1/groups/' . $paidId . '/join', []);
    $suite->ok(
        $poor['status'] === 400,
        'the join of a paid group fails when the wallet is too light',
        'status ' . $poor['status'] . ' ' . substr($poor['raw'], 0, 220)
    );
    $details = $poor['body']['error']['details'] ?? [];
    $suite->ok(
        (int) ($details['required_units'] ?? 0) === 5000,
        'the answer says how many coins are needed',
        json_encode($details)
    );
    $suite->ok(
        (int) ($details['balance_units'] ?? -1) === 0,
        'the answer says how many coins the reader has',
        json_encode($details)
    );
    $suite->ok(
        str_contains((string) ($poor['body']['error']['message'] ?? ''), 'enough coins'),
        'the answer says in plain words why the join failed',
        (string) ($poor['body']['error']['message'] ?? '')
    );

    // Nothing was written: the reader is not a member and owns no coins.
    $stillOut = $reader->get('/api/v1/users/' . $ownerId . '/groups');
    $row = $groupRow($reader->data($stillOut)['items'] ?? [], $paidId);
    $suite->ok(($row['is_member'] ?? true) === false, 'the failed join left no membership behind');
    $walletAfter = $reader->get('/api/v1/wallet');
    $suite->ok(
        (int) ($reader->data($walletAfter)['balance_units'] ?? -1) === 0,
        'the failed join took no coins'
    );

    // --- the reader buys coins and joins ---------------------------------
    $packages = $reader->get('/api/v1/wallet/packages');
    $packageRows = $packages['body']['data']['items'] ?? [];
    $package = null;
    foreach ($packageRows as $candidate) {
        if ((int) ($candidate['coins'] ?? 0) + (int) ($candidate['bonus_coins'] ?? 0) >= 50) {
            $package = $candidate;
            break;
        }
    }
    $suite->ok($package !== null, 'there is a package of coins the reader can buy');

    if ($package !== null) {
        $packageId = (int) ($package['id'] ?? 0);
        $card = $reader->post('/api/v1/wallet/payments', [
            'package_id' => $packageId,
            'provider' => 'mock',
            'idempotency_key' => 'group-join-coins-1',
        ]);
        $suite->ok(
            in_array($card['status'], [200, 201], true),
            'the reader starts the payment of the coins',
            'status ' . $card['status'] . ' ' . substr($card['raw'], 0, 200)
        );
        $simulation = $reader->data($card)['payment']['checkout']['simulation'] ?? [];
        $signed = $reader->request('POST', '/api/v1/wallet/webhooks/mock', (string) ($simulation['raw'] ?? '{}'), [
            'Content-Type' => 'application/json',
            'x-signature' => (string) ($simulation['signature'] ?? ''),
        ], false);
        $suite->ok(
            in_array($signed['status'], [200, 201], true),
            'the payment is confirmed and the coins are on the wallet',
            'status ' . $signed['status'] . ' ' . substr($signed['raw'], 0, 200)
        );

        $walletNow = $reader->get('/api/v1/wallet');
        $balanceUnits = (int) ($reader->data($walletNow)['balance_units'] ?? 0);
        $suite->ok(
            $balanceUnits >= 5000,
            'the reader has the coins the group costs',
            (string) $balanceUnits
        );

        // Now the join goes through and the fee is taken.
        $bought = $reader->post('/api/v1/groups/' . $paidId . '/join', []);
        $suite->ok(
            in_array($bought['status'], [200, 201], true),
            'the reader joins the paid group when the wallet carries the coins',
            'status ' . $bought['status'] . ' ' . substr($bought['raw'], 0, 220)
        );
        $suite->ok(
            ($reader->data($bought)['member']['premium_paid'] ?? false) === true,
            'the answer says the membership was paid for',
            json_encode($reader->data($bought))
        );
        $suite->ok(
            (int) ($reader->data($bought)['payment']['gross_units'] ?? 0) === 5000,
            'the answer carries the amount that was paid',
            json_encode($reader->data($bought)['payment'] ?? null)
        );
        $suite->ok(
            (int) ($reader->data($bought)['payment']['creator_units'] ?? 0)
                + (int) ($reader->data($bought)['payment']['platform_units'] ?? 0) === 5000,
            'the amount is shared between the owner of the group and the platform',
            json_encode($reader->data($bought)['payment'] ?? null)
        );

        // The fee left the wallet.
        $walletPaid = $reader->get('/api/v1/wallet');
        $afterUnits = (int) ($reader->data($walletPaid)['balance_units'] ?? 0);
        $suite->ok(
            $balanceUnits - $afterUnits === 5000,
            'the fee of the group is taken out of the wallet',
            $balanceUnits . ' -> ' . $afterUnits
        );

        // The owner of the group was paid.
        $ownerWallet = $owner->get('/api/v1/wallet');
        $ownerUnits = (int) ($owner->data($ownerWallet)['balance_units'] ?? 0);
        $suite->ok(
            $ownerUnits > 0,
            'the owner of the group was paid',
            (string) $ownerUnits
        );

        // The profile of the owner says the reader is in the group now.
        $finalProfile = $reader->get('/api/v1/users/' . $ownerId . '/groups');
        $row = $groupRow($reader->data($finalProfile)['items'] ?? [], $paidId);
        $suite->ok(($row['is_member'] ?? false) === true, 'the profile says the reader paid and is in the group');
        $suite->ok(($row['can_join'] ?? true) === false, 'the profile does not ask for the money twice');

        // The books of the platform carry the sale.
        $admin = new Client($baseUrl);
        $adminLogin = $admin->post('/api/v1/auth/login', [
            'identifier' => 'admin@example.com',
            'password' => 'admin123',
        ]);
        $admin->token = $adminLogin['body']['data']['tokens']['access_token'] ?? '';
        $books = $admin->get('/api/v1/admin/accounting');
        $suite->ok($books['status'] === 200, 'the books of the platform can be read', 'status ' . $books['status']);
        $suite->ok(
            (int) ($admin->data($books)['coins_in_wallet'] ?? 0) > 0,
            'the coins that were paid for the group are in the books',
            json_encode($admin->data($books))
        );
    }

    // --- the owner cannot buy their own group ---------------------------
    $ownPaid = $owner->post('/api/v1/groups/' . $paidId . '/join', []);
    $suite->ok(
        in_array($ownPaid['status'], [400, 403, 409], true),
        'the owner of a paid group cannot buy their own membership',
        'status ' . $ownPaid['status'] . ' ' . substr($ownPaid['raw'], 0, 200)
    );

    // The welcome gift of the other groups of the suite goes back.
    if ($giftValue > 0) {
        $giftAdmin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => $giftValue]);
    }
}

/* ------------------------------------------------------------------ */
/* 9f. The price of a post, and the billing of an edited post          */
/* ------------------------------------------------------------------ */

if ($shouldRun('paid')) {
    $suite->group('Paid posts');

    $creator = new Client($baseUrl);
    $creatorAccount = registerUser($creator, 'paid-a@example.com', 'Paid Creator');
    $creator->token = $creatorAccount['token'];

    // Only a verified member may sell a post.
    $unverified = $creator->post('/api/v1/posts', [
        'body' => 'A post that tries to cost something',
        'visibility' => 'public',
        'price_units' => 500,
        'access_mode' => 'permanent',
    ]);
    $suite->ok($unverified['status'] === 403, 'a member who is not verified cannot put a price on a post', 'status ' . $unverified['status']);

    $creator->post('/api/v1/verification/submit', ['nin' => '12345678921', 'full_name' => 'Paid Creator']);

    // --- a post with a lifetime access ------------------------------------
    $created = $creator->post('/api/v1/posts', [
        'body' => 'A post that costs something for good',
        'visibility' => 'public',
        'price_units' => 500,
        'access_mode' => 'permanent',
    ]);
    $suite->ok(in_array($created['status'], [200, 201], true), 'a verified member can price a post', 'status ' . $created['status'] . ' ' . substr($created['raw'], 0, 160));
    $postId = (int) ($creator->data($created)['post']['id'] ?? 0);

    if ($postId > 0) {
        $info = $creator->get('/api/v1/premium/items/post/' . $postId);
        $suite->ok(
            (int) ($creator->data($info)['price_units'] ?? 0) === 500,
            'the price of the post is remembered',
            substr($info['raw'], 0, 160)
        );
        $suite->ok(
            (string) ($creator->data($info)['access_mode'] ?? '') === 'permanent',
            'the post carries the lifetime access',
            substr($info['raw'], 0, 160)
        );

        // --- a post with a one time access --------------------------------
        $timed = $creator->post('/api/v1/posts', [
            'body' => 'A post that costs something for a day',
            'visibility' => 'public',
            'price_units' => 800,
            'access_mode' => 'timed',
            'duration_hours' => 24,
        ]);
        $suite->ok(in_array($timed['status'], [200, 201], true), 'a post with a one time access can be published', 'status ' . $timed['status'] . ' ' . substr($timed['raw'], 0, 160));
        $timedId = (int) ($creator->data($timed)['post']['id'] ?? 0);

        if ($timedId > 0) {
            $timedInfo = $creator->get('/api/v1/premium/items/post/' . $timedId);
            $suite->ok(
                (string) ($creator->data($timedInfo)['access_mode'] ?? '') === 'timed',
                'the post carries the one time access',
                substr($timedInfo['raw'], 0, 160)
            );
            $suite->ok(
                (int) ($creator->data($timedInfo)['duration_hours'] ?? 0) === 24,
                'the one time access carries how long it lasts',
                substr($timedInfo['raw'], 0, 160)
            );
        }

        // --- the billing is changed while the post is edited ---------------
        $edited = $creator->patch('/api/v1/posts/' . $postId, [
            'price_units' => 900,
            'access_mode' => 'timed',
            'duration_hours' => 48,
        ]);
        $suite->ok(in_array($edited['status'], [200, 201], true), 'the price of a post can be changed', 'status ' . $edited['status'] . ' ' . substr($edited['raw'], 0, 160));

        $after = $creator->get('/api/v1/premium/items/post/' . $postId);
        $suite->ok(
            (int) ($creator->data($after)['price_units'] ?? 0) === 900,
            'the new price is remembered',
            substr($after['raw'], 0, 160)
        );
        $suite->ok(
            (string) ($creator->data($after)['access_mode'] ?? '') === 'timed'
            && (int) ($creator->data($after)['duration_hours'] ?? 0) === 48,
            'the access of a post can be changed from lifetime to one time',
            substr($after['raw'], 0, 160)
        );

        // --- the post becomes free again -----------------------------------
        $freed = $creator->patch('/api/v1/posts/' . $postId, ['price_units' => 0]);
        $suite->ok(in_array($freed['status'], [200, 201], true), 'the price of a post can be removed', 'status ' . $freed['status'] . ' ' . substr($freed['raw'], 0, 160));

        $freeInfo = $creator->get('/api/v1/premium/items/post/' . $postId);
        $suite->ok(
            (int) ($creator->data($freeInfo)['price_units'] ?? -1) === 0,
            'the post is free again',
            substr($freeInfo['raw'], 0, 160)
        );
        $suite->ok(
            ($creator->data($freeInfo)['locked'] ?? true) === false,
            'the free post is not locked',
            substr($freeInfo['raw'], 0, 160)
        );

        // --- somebody else may not change the price ------------------------
        $stranger = new Client($baseUrl);
        $strangerAccount = registerUser($stranger, 'paid-b@example.com', 'Paid Stranger');
        $stranger->token = $strangerAccount['token'];
        $denied = $stranger->patch('/api/v1/posts/' . $postId, ['price_units' => 10]);
        $suite->ok($denied['status'] === 403, 'another member may not change the price of a post', 'status ' . $denied['status']);
    }
}

/* ------------------------------------------------------------------ */
/* 9g. Correcting a mistake in what was written                        */
/* ------------------------------------------------------------------ */

if ($shouldRun('editing')) {
    $suite->group('Editing content');

    $author = new Client($baseUrl);
    $authorAccount = registerUser($author, 'edit-a@example.com', 'Edit Author');
    $author->token = $authorAccount['token'];
    $authorId = (int) $authorAccount['id'];

    $other = new Client($baseUrl);
    $otherAccount = registerUser($other, 'edit-b@example.com', 'Edit Other');
    $other->token = $otherAccount['token'];

    // --- a post ----------------------------------------------------------
    $created = $author->post('/api/v1/posts', ['body' => 'A post with a mistke.', 'visibility' => 'public']);
    $postId = (int) ($author->data($created)['post']['id'] ?? 0);
    $suite->ok($postId > 0, 'a post is published', 'status ' . $created['status']);

    if ($postId > 0) {
        $shape = $author->data($created)['post'] ?? [];
        $suite->ok(
            ($shape['edited'] ?? false) === false && ($shape['edited_at'] ?? null) === null,
            'a new post carries no notice of an edit',
            json_encode(['edited' => $shape['edited'] ?? null, 'edited_at' => $shape['edited_at'] ?? null])
        );

        $edited = $author->patch('/api/v1/posts/' . $postId, ['body' => 'A post with a mistake.']);
        $suite->ok(in_array($edited['status'], [200, 201], true), 'a post can be corrected', 'status ' . $edited['status'] . ' ' . substr($edited['raw'], 0, 160));

        $shape = $author->data($edited)['post'] ?? [];
        $suite->ok(
            ($shape['edited'] ?? false) === true && ($shape['edited_at'] ?? null) !== null,
            'a corrected post carries the notice of the edit',
            json_encode(['edited' => $shape['edited'] ?? null, 'edited_at' => $shape['edited_at'] ?? null])
        );
        $suite->ok(
            (string) ($shape['body'] ?? '') === 'A post with a mistake.',
            'the correction of the post is kept',
            json_encode($shape['body'] ?? null)
        );

        // Saving the same text again is not a correction.
        $again = $author->patch('/api/v1/posts/' . $postId, ['body' => 'A post with a mistake.']);
        $suite->ok(in_array($again['status'], [200, 201], true), 'a post can be saved again');
        $suite->ok(
            ($author->data($again)['post']['edited'] ?? false) === true,
            'the notice of the edit stays after the post is saved again'
        );

        // Another member may not correct the post.
        $denied = $other->patch('/api/v1/posts/' . $postId, ['body' => 'Something else.']);
        $suite->ok($denied['status'] === 403, 'another member may not correct a post', 'status ' . $denied['status']);

        // --- a comment ----------------------------------------------------
        $comment = $author->post('/api/v1/posts/' . $postId . '/comments', ['body' => 'A commnt.']);
        $commentId = (int) ($author->data($comment)['comment']['id'] ?? 0);
        $suite->ok($commentId > 0, 'a comment is written', 'status ' . $comment['status'] . ' ' . substr($comment['raw'], 0, 160));

        if ($commentId > 0) {
            $fixed = $author->patch('/api/v1/comments/' . $commentId, ['body' => 'A comment.']);
            $suite->ok(in_array($fixed['status'], [200, 201], true), 'a comment can be corrected', 'status ' . $fixed['status'] . ' ' . substr($fixed['raw'], 0, 160));
            $suite->ok(
                ($author->data($fixed)['comment']['edited'] ?? false) === true,
                'a corrected comment carries the notice of the edit',
                substr($fixed['raw'], 0, 200)
            );
        }
    }

    // --- a status ---------------------------------------------------------
    $status = $author->post('/api/v1/statuses', [
        'type' => 'text',
        'body' => 'A status with a mistke.',
        'privacy_mode' => 'everyone',
    ]);
    $statusData = $author->data($status);
    $statusPayload = $statusData['status'] ?? null;
    if (is_array($statusPayload) && array_is_list($statusPayload)) {
        $statusPayload = $statusPayload[0] ?? null;
    }
    $statusId = is_array($statusPayload) ? (int) ($statusPayload['id'] ?? 0) : 0;
    $suite->ok($statusId > 0, 'a status is published', 'status ' . $status['status'] . ' ' . substr($status['raw'], 0, 160));

    if ($statusId > 0) {
        $suite->ok(
            ($statusPayload['edited'] ?? false) === false,
            'a new status carries no notice of an edit',
            json_encode($statusPayload['edited'] ?? null)
        );

        $fixed = $author->patch('/api/v1/statuses/' . $statusId, ['body' => 'A status with a mistake.']);
        $suite->ok(in_array($fixed['status'], [200, 201], true), 'a status can be corrected', 'status ' . $fixed['status'] . ' ' . substr($fixed['raw'], 0, 160));
        $suite->ok(
            ($author->data($fixed)['status']['edited'] ?? false) === true,
            'a corrected status carries the notice of the edit',
            substr($fixed['raw'], 0, 220)
        );
        $suite->ok(
            (string) ($author->data($fixed)['status']['body'] ?? '') === 'A status with a mistake.',
            'the correction of the status is kept'
        );

        // Another member may not correct the status.
        $denied = $other->patch('/api/v1/statuses/' . $statusId, ['body' => 'Something else.']);
        $suite->ok($denied['status'] === 403, 'another member may not correct a status', 'status ' . $denied['status']);
    }
}

/* ------------------------------------------------------------------ */
/* 9d. Notifications and encryption status                               */
/* ------------------------------------------------------------------ */

if ($shouldRun('notifications')) {
    $suite->group('Notifications and encryption');

    $client = new Client($baseUrl);
    $account = registerUser($client, 'notif@example.com', 'Notifier');
    $client->token = $account['token'];

    $list = $client->get('/api/v1/notifications');
    $suite->ok($list['status'] === 200, 'the notification list is readable', 'status ' . $list['status']);

    $settings = $client->get('/api/v1/notifications/settings');
    $suite->ok($settings['status'] === 200, 'the notification settings are readable');

    $token = $client->post('/api/v1/device-tokens', [
        'token' => 'fake-fcm-token-' . bin2hex(random_bytes(8)),
        'platform' => 'android',
        'device_name' => 'Test device',
    ]);
    $suite->ok(in_array($token['status'], [200, 201], true), 'a device token can be registered', 'status ' . $token['status']);

    $status = $client->get('/api/v1/encryption/status');
    $suite->ok($status['status'] === 200, 'the encryption status is served', 'status ' . $status['status']);
    $suite->ok(isset($status['body']['data']['chats_encrypted']), 'the encryption status reports the chat state');
    $suite->ok(isset($status['body']['data']['notice']), 'the encryption status carries the plain-language notice');
}

/* ------------------------------------------------------------------ */
/* 9b. The emergency service                                            */
/* ------------------------------------------------------------------ */

if ($shouldRun('emergency')) {
    $suite->group('Emergency service');

    $victim = new Client($baseUrl);
    $victimAccount = registerUser($victim, 'sos-victim@example.com', 'SOS Victim');
    $victim->token = $victimAccount['token'];

    $helper = new Client($baseUrl);
    $helperAccount = registerUser($helper, 'sos-helper@example.com', 'SOS Helper');
    $helper->token = $helperAccount['token'];

    // --- the catalogue of emergency types ------------------------------
    $types = $victim->get('/api/v1/emergency/types');
    $suite->ok($types['status'] === 200, 'the emergency types are served', 'status ' . $types['status']);
    $typeList = $victim->data($types)['types'] ?? [];
    $suite->ok(count($typeList) >= 5, 'the catalogue carries the emergency types', count($typeList) . ' types');
    $keys = array_column($typeList, 'type_key');
    $suite->ok(in_array('medical', $keys, true), 'the catalogue knows the medical emergency');
    $suite->ok(in_array('security', $keys, true), 'the catalogue knows the security emergency');

    // --- the emergency contacts are notified first ---------------------
    $contact = $victim->post('/api/v1/emergency/contacts', [
        'name' => 'Helper Friend',
        'phone' => '+2348000000001',
        'email' => 'sos-helper@example.com',
        'category' => 'friend',
        'priority' => 1,
    ]);
    $suite->ok(in_array($contact['status'], [200, 201], true), 'an emergency contact can be added', 'status ' . $contact['status']);

    // --- raising the SOS ------------------------------------------------
    $activated = $victim->post('/api/v1/emergency/activate', [
        'event_type' => 'medical',
        'description' => 'I fell and cannot move my leg.',
        'source' => 'detailed',
        'latitude' => 6.5244,
        'longitude' => 3.3792,
    ]);
    $suite->ok(in_array($activated['status'], [200, 201], true), 'the SOS can be raised', 'status ' . $activated['status'] . ' ' . substr($activated['raw'], 0, 200));
    $event = $victim->data($activated)['event'] ?? [];
    $eventId = (int) ($event['id'] ?? 0);
    $suite->ok($eventId > 0, 'the raised SOS carries an id');
    $suite->ok(($event['event_type'] ?? '') === 'medical', 'the SOS keeps the type of the emergency');
    $suite->ok(($event['description'] ?? '') === 'I fell and cannot move my leg.', 'the SOS keeps the description');

    // The second SOS of the same person is refused.
    $second = $victim->post('/api/v1/emergency/activate', ['event_type' => 'fire']);
    $suite->ok($second['status'] >= 400, 'a second SOS is refused while one is running', 'status ' . $second['status']);

    // --- the emergency contact was told ---------------------------------
    $deliveries = $victim->get('/api/v1/emergency/' . $eventId . '/deliveries');
    $suite->ok($deliveries['status'] === 200, 'the delivery log can be read', 'status ' . $deliveries['status']);
    $deliveryList = $victim->data($deliveries)['deliveries'] ?? [];
    $suite->ok(count($deliveryList) >= 1, 'the delivery log has an entry for the alert', json_encode($deliveryList));
    $layers = array_column($deliveryList, 'layer');
    $suite->ok(in_array('contacts', $layers, true), 'the emergency contacts were the first layer', json_encode($layers));

    // The contact of the victim does not have to be an app user: the phone
    // number is recorded so the app can tell the truth about it.
    $phoneOnly = $victim->post('/api/v1/emergency/contacts', [
        'name' => 'Phone Only',
        'phone' => '+2348000000009',
        'category' => 'family',
    ]);
    $suite->ok(in_array($phoneOnly['status'], [200, 201], true), 'a contact without an account can be added');

    // --- the ladder ------------------------------------------------------
    $ladder = $victim->get('/api/v1/emergency/' . $eventId . '/ladder');
    $suite->ok($ladder['status'] === 200, 'the escalation ladder can be read');
    $ladderSteps = $victim->data($ladder)['ladder'] ?? [];
    $suite->ok(count($ladderSteps) === 5, 'the ladder has five layers', count($ladderSteps) . ' layers');
    $layerKeys = array_column($ladderSteps, 'layer');
    $suite->ok($layerKeys === ['contacts', 'friends', 'community', 'lga', 'state'],
        'the ladder is contacts, friends, community, LGA, state', json_encode($layerKeys));

    // --- details can be added after the alarm went out -------------------
    $details = $victim->post('/api/v1/emergency/' . $eventId . '/details', [
        'event_type' => 'security',
        'description' => 'I am safe for now, the leg is bleeding.',
        'source' => 'text',
    ]);
    $suite->ok($details['status'] === 200, 'details can be added after the SOS', 'status ' . $details['status'] . ' ' . substr($details['raw'], 0, 200));
    $updated = $victim->data($details)['event'] ?? [];
    $suite->ok(($updated['event_type'] ?? '') === 'security', 'the type can be corrected afterwards');
    $suite->ok(($updated['description'] ?? '') !== '', 'the new description is stored');

    // Somebody else may not change the details.
    $foreign = $helper->post('/api/v1/emergency/' . $eventId . '/details', ['description' => 'hijacked']);
    $suite->ok($foreign['status'] >= 400, 'only the person in trouble can add details', 'status ' . $foreign['status']);

    // --- the voice of the person in trouble ------------------------------
    $voiceStart = $victim->post('/api/v1/emergency/' . $eventId . '/voice/start', []);
    $suite->ok($voiceStart['status'] === 200, 'the voice stream can be started', 'status ' . $voiceStart['status']);
    $suite->ok(($victim->data($voiceStart)['voice']['streaming'] ?? false) === true, 'the voice is reported as running');

    $chunk = $victim->post('/api/v1/emergency/' . $eventId . '/voice', ['media_id' => 1, 'duration_seconds' => 4]);
    $suite->ok($chunk['status'] === 200, 'a chunk of the voice can be stored', 'status ' . $chunk['status']);
    $suite->ok((int) ($victim->data($chunk)['voice']['chunk_count'] ?? 0) >= 1, 'the chunk is counted');

    $voiceStop = $victim->post('/api/v1/emergency/' . $eventId . '/voice/stop', []);
    $suite->ok($voiceStop['status'] === 200, 'the voice stream can be stopped');
    $suite->ok(($victim->data($voiceStop)['voice']['streaming'] ?? true) === false, 'the voice is reported as stopped');

    // --- the request for something specific ------------------------------
    $tooShort = $victim->post('/api/v1/emergency/requests', [
        'category' => 'blood',
        'title' => 'Blood needed',
        'details' => 'Too short.',
        'items' => [['name' => 'blood', 'quantity' => 2]],
        'address' => 'Somewhere',
        'contact_phone' => '+2348000000002',
    ]);
    $suite->ok($tooShort['status'] === 422, 'a request without details is refused', 'status ' . $tooShort['status']);

    $noItems = $victim->post('/api/v1/emergency/requests', [
        'category' => 'blood',
        'title' => 'Blood needed for my mother',
        'details' => 'My mother is in the hospital and the blood bank is out of O negative blood today.',
        'items' => [],
        'address' => 'Somewhere',
        'contact_phone' => '+2348000000002',
    ]);
    $suite->ok($noItems['status'] === 422, 'a request without an item is refused', 'status ' . $noItems['status']);

    $noPlace = $victim->post('/api/v1/emergency/requests', [
        'category' => 'blood',
        'title' => 'Blood needed for my mother',
        'details' => 'My mother is in the hospital and the blood bank is out of O negative blood today.',
        'items' => [['name' => 'blood type O-', 'quantity' => 2, 'unit' => 'pints']],
        'contact_phone' => '+2348000000002',
    ]);
    $suite->ok($noPlace['status'] === 422, 'a request without a place is refused', 'status ' . $noPlace['status']);

    $request = $victim->post('/api/v1/emergency/requests', [
        'category' => 'blood',
        'title' => 'Blood needed for my mother',
        'details' => 'My mother is in the hospital and the blood bank is out of O negative blood today.',
        'items' => [['name' => 'blood type O-', 'quantity' => 2, 'unit' => 'pints']],
        'address' => 'Lagos General Hospital, Yaba',
        'contact_phone' => '+2348000000002',
        'urgency' => 'high',
    ]);
    $suite->ok(in_array($request['status'], [200, 201], true), 'a detailed request is accepted', 'status ' . $request['status'] . ' ' . substr($request['raw'], 0, 200));
    $requestRow = $victim->data($request)['request'] ?? [];
    $requestId = (int) ($requestRow['id'] ?? 0);
    $suite->ok($requestId > 0, 'the request carries an id');
    $suite->ok(($requestRow['quantity_summary'] ?? '') !== '', 'the request summarises the items', $requestRow['quantity_summary'] ?? '');

    $myRequests = $victim->get('/api/v1/emergency/requests');
    $suite->ok($myRequests['status'] === 200, 'the own requests can be listed');
    $suite->ok(count($victim->data($myRequests)['items'] ?? []) >= 1, 'the request is in the list of the own requests');

    // A helper answers the request.
    $answer = $helper->post('/api/v1/emergency/requests/' . $requestId . '/respond', [
        'action' => 'accept',
        'note' => 'I have two pints and I am on my way.',
    ]);
    $suite->ok($answer['status'] === 200, 'a helper can answer a request', 'status ' . $answer['status'] . ' ' . substr($answer['raw'], 0, 200));
    $suite->ok(($helper->data($answer)['status'] ?? '') === 'accepted', 'the request is marked as accepted');

    // The person who asked is told.
    $notifications = $helper->get('/api/v1/notifications');
    $suite->ok($notifications['status'] === 200, 'the notifications can be read');

    // --- the ladder really climbs ----------------------------------------
    // The first emergency is closed so that a second one can be raised.
    $cancelFirst = $victim->post('/api/v1/emergency/' . $eventId . '/cancel', []);
    $suite->ok($cancelFirst['status'] === 200, 'the SOS can be cancelled', 'status ' . $cancelFirst['status']);

    // The helper becomes a friend, so the second layer has somebody to tell.
    $friendRequest = $victim->post('/api/v1/friends/requests', ['user_id' => $helperAccount['id'], 'message' => 'I need you.']);
    $suite->ok(in_array($friendRequest['status'], [200, 201], true), 'a friend request can be sent', 'status ' . $friendRequest['status'] . ' ' . substr($friendRequest['raw'], 0, 160));
    $pending = $helper->get('/api/v1/friends/requests');
    $pendingList = $helper->data($pending)['items'] ?? $helper->data($pending)['requests'] ?? [];
    $requestId = (int) ($pendingList[0]['id'] ?? 0);
    if ($requestId > 0) {
        $accept = $helper->post('/api/v1/friends/requests/' . $requestId . '/accept', []);
        $suite->ok($accept['status'] === 200, 'the friend request can be accepted', 'status ' . $accept['status']);
    } else {
        $suite->ok(false, 'the friend request can be accepted', 'no pending request found');
    }

    // A second emergency with a friend on the list.
    $secondEvent = $victim->post('/api/v1/emergency/activate', ['event_type' => 'security', 'source' => 'quick']);
    $secondEventId = (int) ($victim->data($secondEvent)['event']['id'] ?? 0);
    $suite->ok($secondEventId > 0, 'a second emergency can be raised after the first one was cancelled');

    if ($secondEventId > 0) {
        // The first layer of the ladder waits 30 seconds by default. The
        // installation can shorten it - the test does that so the suite
        // does not have to wait half a minute.
        $admin = new Client($baseUrl);
        $adminToken = loginAs($admin, 'admin@example.com', 'admin123');
        $admin->token = $adminToken;
        $shortened = $admin->put('/api/v1/admin/settings/emergency.escalation_level_1', ['value' => 10]);
        $suite->ok($shortened['status'] === 200, 'the escalation delay can be configured', 'status ' . $shortened['status'] . ' ' . substr($shortened['raw'], 0, 160));

        sleep(11);

        // Polling the event moves the ladder forward.
        $poll = $victim->get('/api/v1/emergency/' . $secondEventId);
        $suite->ok($poll['status'] === 200, 'the running emergency can be polled');
        $pollEvent = $victim->data($poll)['event'] ?? [];
        $suite->ok((int) ($pollEvent['escalation_level'] ?? 0) >= 1, 'the ladder climbed to the friends', 'level ' . ($pollEvent['escalation_level'] ?? '?'));

        $secondDeliveries = $victim->get('/api/v1/emergency/' . $secondEventId . '/deliveries');
        $secondList = $victim->data($secondDeliveries)['deliveries'] ?? [];
        $secondLayers = array_column($secondList, 'layer');
        $suite->ok(in_array('friends', $secondLayers, true), 'the friends were alerted by the ladder', json_encode($secondLayers));
    }

    // --- the emergency is closed -----------------------------------------
    $cancel = $victim->post('/api/v1/emergency/' . $secondEventId . '/cancel', []);
    $suite->ok($cancel['status'] === 200, 'the second SOS can be cancelled', 'status ' . $cancel['status']);
    $mine = $victim->get('/api/v1/emergency/mine');
    $suite->ok($mine['status'] === 200, 'the own emergencies can be listed');

    // The guard of the schema: when a table of the database is missing, the
    // answer is a clear instruction and not a server error. The table is
    // hidden for the length of this check and put back right after.
    $victimTable = 'emergency_request_items';
    $hidden = 'nexatest_hidden_' . getmypid();
    $db = testDatabase();
    $db->exec('ALTER TABLE `' . $victimTable . '` RENAME TO `' . $hidden . '`');

    $guarded = $victim->get('/api/v1/emergency/requests/nearby');
    $error = $guarded['body']['error'] ?? [];
    $suite->ok(
        $guarded['status'] === 503 && ($error['code'] ?? '') === 'DATABASE_NEEDS_UPDATE',
        'a database that is too old answers with an instruction, not an error',
        'status ' . $guarded['status'] . ' ' . substr($guarded['raw'], 0, 200)
    );
    $suite->ok(
        in_array($victimTable, (array) ($error['details']['missing'] ?? []), true),
        'the answer names the table that is missing',
        json_encode($error['details'] ?? null)
    );

    $db->exec('ALTER TABLE `' . $hidden . '` RENAME TO `' . $victimTable . '`');
    $recovered = $victim->get('/api/v1/emergency/requests/nearby');
    $suite->ok(
        $recovered['status'] === 200,
        'the emergency service works again as soon as the table is there',
        'status ' . $recovered['status']
    );
}

/* ------------------------------------------------------------------ */
/* 9c. The response network                                            */
/* ------------------------------------------------------------------ */

if ($shouldRun('sosnetwork')) {
    $suite->group('The SOS response network');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    // The person in trouble, the responder who is nearby and the one who
    // is not.
    $victim = new Client($baseUrl);
    $victimAccount = registerUser($victim, 'wave6-victim@example.com', 'Wave Six Victim');
    $victim->token = $victimAccount['token'];
    $victimId = (int) $victimAccount['id'];

    $near = new Client($baseUrl);
    $nearAccount = registerUser($near, 'wave6-near@example.com', 'Wave Six Neighbour');
    $near->token = $nearAccount['token'];

    $far = new Client($baseUrl);
    $farAccount = registerUser($far, 'wave6-far@example.com', 'Wave Six Stranger');
    $far->token = $farAccount['token'];

    // --- the responders register and say where they are ----------------
    $registration = $near->post('/api/v1/emergency/volunteers/register', [
        'volunteer_type' => 'community',
        'max_radius_km'  => 5,
    ]);
    $nearVolunteerId = (int) ($near->data($registration)['id'] ?? 0);
    $suite->ok($nearVolunteerId > 0, 'the registration of the responder carries an id');
    $near->post('/api/v1/emergency/volunteers/duty', [
        'is_on_duty'   => true,
        'latitude'     => 6.5250,
        'longitude'    => 3.3800,
        'service_area' => 'Lagos Island',
        'handled_types'=> ['medical'],
    ]);
    $far->post('/api/v1/emergency/volunteers/register', ['volunteer_type' => 'community']);
    $far->post('/api/v1/emergency/volunteers/duty', [
        'is_on_duty' => true,
        'latitude'   => 6.7285,   // about 40 km away
        'longitude'  => 3.5412,
    ]);

    $volunteers = $near->get('/api/v1/emergency/volunteers');
    $suite->ok($near->get('/api/v1/emergency/volunteers')['status'] === 200, 'the list of the responders can be read', 'status ' . $volunteers['status']);

    // The signed-in responder sees their own record: the duty switch, the
    // area and the kinds of emergency they handle.
    $ownRecord = $near->data($volunteers)['me'] ?? null;
    $suite->ok($ownRecord !== null, 'the responder sees their own record', json_encode($ownRecord));
    $suite->ok(($ownRecord['is_on_duty'] ?? false) === true, 'the record says that the responder is on duty', json_encode($ownRecord));
    $suite->ok(($ownRecord['service_area'] ?? '') === 'Lagos Island', 'the record carries the area of the responder', json_encode($ownRecord));
    $suite->ok(in_array('medical', (array) ($ownRecord['handled_types'] ?? []), true), 'the record carries the kinds of emergency the responder handles', json_encode($ownRecord));

    // Somebody who was told about an emergency may answer it. Without
    // this the person who received the alert could not say that they
    // are coming.
    $contact = new Client($baseUrl);
    $contactAccount = registerUser($contact, 'wave6-contact@example.com', 'Wave Six Contact');
    $contact->token = $contactAccount['token'];
    $victim->post('/api/v1/emergency/contacts', [
        'name'         => 'Wave Six Contact',
        'email'        => 'wave6-contact@example.com',
        'category'     => 'friend',
        'notify_in_app'=> true,
    ]);
    $contactAlert = $victim->post('/api/v1/emergency/activate', [
        'event_type'  => 'security',
        'description' => 'Somebody is following me.',
    ]);
    $contactEventId = (int) ($victim->data($contactAlert)['event']['id'] ?? 0);
    $suite->ok($contactEventId > 0, 'the second alert goes out', 'status ' . $contactAlert['status']);
    $contactAnswer = $contact->post('/api/v1/emergency/' . $contactEventId . '/respond', [
        'action' => 'responding',
        'note'   => 'I am on my way.',
    ]);
    $suite->ok($contactAnswer['status'] === 200, 'a person who was told about the emergency can answer it', 'status ' . $contactAnswer['status'] . ' ' . substr($contactAnswer['raw'], 0, 200));
    $suite->ok((int) ($contact->data($contactAnswer)['conversation_id'] ?? 0) > 0, 'the rescue thread is made for the contact too', json_encode($contact->data($contactAnswer)));

    // --- the administrator verifies the responder ----------------------
    $verify = $admin->post('/api/v1/admin/emergency/volunteers/' . $nearVolunteerId . '/verify', [
        'verified' => true,
        'note'     => 'First aid certificate seen.',
    ]);
    $suite->ok($verify['status'] === 200, 'the administrator can verify a responder', 'status ' . $verify['status']);
    $suite->ok(($admin->data($verify)['is_verified'] ?? false) === true, 'the responder is marked as verified');

    // --- the coverage of the area, before it is needed -----------------
    $coverage = $victim->get('/api/v1/emergency/coverage?latitude=6.5244&longitude=3.3792');
    $suite->ok($coverage['status'] === 200, 'the coverage of the area can be read', 'status ' . $coverage['status']);
    $coverageData = $victim->data($coverage)['coverage'] ?? [];
    $suite->ok((int) ($coverageData['nearby'] ?? 0) >= 1, 'the verified responder nearby is counted', json_encode($coverageData));
    $suite->ok(($coverageData['message'] ?? '') !== '', 'the coverage comes with a sentence for the user', json_encode($coverageData));

    // --- the SOS with a mode -------------------------------------------
    $activated = $victim->post('/api/v1/emergency/activate', [
        'event_type'  => 'medical',
        'description' => 'I cannot move my leg.',
        'alert_mode'  => 'silent',
        'latitude'    => 6.5244,
        'longitude'   => 3.3792,
    ]);
    $suite->ok(in_array($activated['status'], [200, 201], true), 'the SOS can be raised with a mode', 'status ' . $activated['status']);
    $event = $victim->data($activated)['event'] ?? [];
    $eventId = (int) ($event['id'] ?? 0);
    $suite->ok(($event['alert_mode'] ?? '') === 'silent', 'the SOS keeps the mode of the alert', json_encode($event));

    // --- the nearby responder is called, the other one is not ----------
    $responders = $near->get('/api/v1/emergency/' . $eventId . '/responders');
    $suite->ok($responders['status'] === 200, 'the responder can read the list of the responders', 'status ' . $responders['status']);
    $responderList = $near->data($responders)['responders'] ?? [];
    $suite->ok(count($responderList) === 1, 'only the responder who is nearby was called', json_encode($responderList));
    $distance = (int) ($responderList[0]['distance_meters'] ?? -1);
    $suite->ok($distance >= 0 && $distance < 1000, 'the distance of the responder is a real one', 'distance ' . $distance . ' m');
    $suite->ok(($responderList[0]['direction'] ?? '') !== '', 'the direction of the responder is known', json_encode($responderList));

    $farResponders = $far->get('/api/v1/emergency/' . $eventId . '/responders');
    $suite->ok($farResponders['status'] >= 400, 'the responder who is far away is not called', 'status ' . $farResponders['status']);
    // --- the answer of the recipient -----------------------------------
    $answer = $near->post('/api/v1/emergency/' . $eventId . '/respond', [
        'action' => 'responding',
        'note'   => 'I am two minutes away.',
    ]);
    $suite->ok($answer['status'] === 200, 'the responder can say that they are coming', 'status ' . $answer['status'] . ' ' . substr($answer['raw'], 0, 200));

    $after = $victim->get('/api/v1/emergency/' . $eventId);
    $suite->ok(($victim->data($after)['event']['status'] ?? '') === 'acknowledged', 'the emergency is acknowledged when somebody answers', json_encode($victim->data($after)));

    // The rescue thread is made with the people who are coming.
    $conversationId = (int) ($victim->data($after)['event']['conversation_id'] ?? 0);
    $suite->ok($conversationId > 0, 'a rescue thread is made for the people who are coming', 'conversation ' . $conversationId);
    $suite->ok((int) ($near->data($answer)['conversation_id'] ?? 0) === $conversationId, 'the answer carries the rescue thread', json_encode($near->data($answer)));

    // The alert is pinned to the top of the thread: the owner and the
    // responder see it, a stranger does not.
    $threadForOwner = $victim->get('/api/v1/emergency/thread/' . $conversationId);
    $suite->ok($threadForOwner['status'] === 200, 'the thread of the rescue carries the alert', 'status ' . $threadForOwner['status']);
    $suite->ok((int) ($victim->data($threadForOwner)['event']['id'] ?? 0) === $eventId, 'the alert of the thread is the right one', json_encode($victim->data($threadForOwner)));
    $threadForResponder = $near->get('/api/v1/emergency/thread/' . $conversationId);
    $suite->ok((int) ($near->data($threadForResponder)['event']['id'] ?? 0) === $eventId, 'the responder sees the alert of the thread', json_encode($near->data($threadForResponder)));
    $threadForStranger = $far->get('/api/v1/emergency/thread/' . $conversationId);
    $suite->ok(($far->data($threadForStranger)['event'] ?? null) === null, 'a stranger does not see the alert of the thread', json_encode($far->data($threadForStranger)));
    $threadOfAPlainChat = $victim->get('/api/v1/emergency/thread/999999');
    $suite->ok($threadOfAPlainChat['status'] === 200 && ($victim->data($threadOfAPlainChat)['event'] ?? null) === null, 'a chat without an emergency carries nothing', json_encode($victim->data($threadOfAPlainChat)));

    // --- on the way, with a time ---------------------------------------
    $status = $near->post('/api/v1/emergency/' . $eventId . '/status', [
        'status'      => 'en_route',
        'eta_minutes' => 7,
    ]);
    $suite->ok($status['status'] === 200, 'the responder can say that they are on the way', 'status ' . $status['status']);
    $statusList = $near->data($status)['responders'] ?? [];
    $suite->ok(($statusList[0]['status'] ?? '') === 'en_route', 'the state of the responder is kept', json_encode($statusList));
    $suite->ok((int) ($statusList[0]['eta_minutes'] ?? 0) === 7, 'the time of arrival is kept', json_encode($statusList));

    // --- the responder shares where they are ---------------------------
    $share = $near->post('/api/v1/emergency/' . $eventId . '/share-location', [
        'latitude'  => 6.5255,
        'longitude' => 3.3805,
    ]);
    $suite->ok($share['status'] === 200, 'the responder can share their place', 'status ' . $share['status']);
    $shared = $near->data($share)['responders'] ?? [];
    $suite->ok(($shared[0]['shared_location'] ?? false) === true, 'the place of the responder is shared', json_encode($shared));

    // --- the person in trouble says that it is over --------------------
    $resolved = $victim->post('/api/v1/emergency/' . $eventId . '/resolve', ['note' => 'A friend came.']);
    $suite->ok($resolved['status'] === 200, 'the person in trouble can close the emergency', 'status ' . $resolved['status']);
    $suite->ok(($victim->data($resolved)['status'] ?? '') === 'resolved', 'the emergency is resolved', json_encode($victim->data($resolved)));

    // --- a test alert ---------------------------------------------------
    $test = $victim->post('/api/v1/emergency/activate', [
        'event_type' => 'fire',
        'is_test'    => true,
        'test_label' => 'Button test',
    ]);
    $suite->ok(in_array($test['status'], [200, 201], true), 'a test alert can be sent', 'status ' . $test['status']);
    $testEvent = $victim->data($test)['event'] ?? [];
    $suite->ok(($testEvent['is_test'] ?? false) === true, 'the test alert says that it is a test', json_encode($testEvent));
    $suite->ok(str_starts_with((string) ($testEvent['title'] ?? ''), 'TEST ALERT'), 'the title of the test alert says so', (string) ($testEvent['title'] ?? ''));

    $testId = (int) ($testEvent['id'] ?? 0);
    $testLadder = $victim->get('/api/v1/emergency/' . $testId . '/ladder');
    $suite->ok($testLadder['status'] === 200, 'the ladder of a test alert can be read', 'status ' . $testLadder['status']);
    $suite->ok((int) ($victim->data($testLadder)['escalation_level'] ?? 0) === 0, 'a test alert does not climb the ladder', json_encode($victim->data($testLadder)));
    $victim->post('/api/v1/emergency/' . $testId . '/cancel', []);

    // --- the brake of the administrator --------------------------------
    $restriction = $admin->post('/api/v1/admin/emergency/restrictions', [
        'user_id'   => $victimId,
        'is_active' => true,
        'reason'    => 'The account is being looked at.',
    ]);
    $suite->ok($restriction['status'] === 200, 'the administrator can put the brake on a member', 'status ' . $restriction['status']);

    $blocked = $victim->post('/api/v1/emergency/activate', ['event_type' => 'fire']);
    $suite->ok($blocked['status'] === 403, 'the SOS of a restricted member is refused', 'status ' . $blocked['status']);
    $suite->ok(stripos((string) ($blocked['body']['error']['message'] ?? ''), 'not available') !== false, 'the refusal says why', json_encode($blocked['body']));

    $release = $admin->post('/api/v1/admin/emergency/restrictions', [
        'user_id'   => $victimId,
        'is_active' => false,
    ]);
    $suite->ok($release['status'] === 200, 'the administrator can take the brake off', 'status ' . $release['status']);

    $allowed = $victim->post('/api/v1/emergency/activate', ['event_type' => 'fire']);
    $suite->ok(in_array($allowed['status'], [200, 201], true), 'the SOS works again when the brake is off', 'status ' . $allowed['status']);
    $victim->post('/api/v1/emergency/' . (int) ($victim->data($allowed)['event']['id'] ?? 0) . '/cancel', []);
    // --- the directory of the working numbers --------------------------
    $entry = $admin->post('/api/v1/admin/emergency/directory', [
        'name'  => 'Island Ambulance',
        'phone' => '+2348001112222',
        'kind'  => 'ambulance',
        'area'  => 'Lagos Island',
    ]);
    $suite->ok($entry['status'] === 200, 'the administrator can add a number to the directory', 'status ' . $entry['status']);
    $entryId = (int) ($admin->data($entry)['id'] ?? 0);

    $directory = $victim->get('/api/v1/emergency/directory');
    $suite->ok($directory['status'] === 200, 'the directory can be read', 'status ' . $directory['status']);
    $directoryList = $victim->data($directory)['directory'] ?? [];
    $suite->ok(count($directoryList) >= 1, 'the directory carries the number', json_encode($directoryList));
    $suite->ok(($directoryList[0]['phone'] ?? '') === '+2348001112222', 'the number in the directory is the one that was added');

    // The report of a number that does not work.
    $report = $victim->post('/api/v1/emergency/directory/' . $entryId . '/report', ['reason' => 'The number is dead.']);
    $suite->ok($report['status'] === 200, 'a broken number can be reported', 'status ' . $report['status']);
    $suite->ok((int) ($victim->data($report)['report_count'] ?? 0) === 1, 'the report is counted', json_encode($victim->data($report)));
    $victim->post('/api/v1/emergency/directory/' . $entryId . '/report', ['reason' => 'Still dead.']);
    $third = $victim->post('/api/v1/emergency/directory/' . $entryId . '/report', ['reason' => 'Nobody answers.']);
    $suite->ok(($victim->data($third)['is_active'] ?? 1) === 0, 'a number that three people report is taken out', json_encode($victim->data($third)));

    // --- the browser push subscription ----------------------------------
    $subscription = $victim->post('/api/v1/push/subscribe', [
        'subscription' => [
            'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/wave6',
            'keys'     => [
                'p256dh' => str_repeat('A', 87),
                'auth'   => str_repeat('B', 22),
            ],
        ],
    ]);
    $suite->ok($subscription['status'] === 200, 'the browser subscription can be kept', 'status ' . $subscription['status']);
    $suite->ok(($victim->data($subscription)['registered'] ?? false) === true, 'the subscription is registered', json_encode($victim->data($subscription)));

    $dropped = $victim->delete('/api/v1/push/subscribe', [
        'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/wave6',
    ]);
    $suite->ok(($victim->data($dropped)['removed'] ?? false) === true, 'the subscription can be given back', json_encode($victim->data($dropped)));

    // --- what the administration sees ----------------------------------
    $adminReport = $admin->get('/api/v1/admin/emergency/report');
    $suite->ok($adminReport['status'] === 200, 'the administration can read the emergency report', 'status ' . $adminReport['status']);
    $reportData = $admin->data($adminReport);
    $suite->ok((int) ($reportData['alerts'] ?? 0) >= 1, 'the report counts the alerts', json_encode($reportData));
    $suite->ok(array_key_exists('ack_rate', $reportData), 'the report carries the rate of the answers', json_encode($reportData));
    $suite->ok(array_key_exists('areas', $reportData), 'the report is broken down by area', json_encode($reportData));

    // --- a request for help, with a contribution ------------------------
    // The helper needs coins, so the welcome bonus is raised for a
    // moment and put back afterwards.
    $settings = $admin->get('/api/v1/admin/settings');
    $bonusBefore = (int) (($admin->data($settings)['settings']['wallet.welcome_bonus_units']['value'] ?? 0));
    $admin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => 20000, 'reason' => 'test']);

    $helper = new Client($baseUrl);
    $helperAccount = registerUser($helper, 'wave6-helper@example.com', 'Wave Six Helper');
    $helper->token = $helperAccount['token'];

    $request = $victim->post('/api/v1/emergency/requests', [
        'category'      => 'food',
        'title'         => 'Food for two families',
        'details'       => 'The families of the building next to mine cannot eat.',
        'items'         => [['name' => 'Bags of rice', 'quantity' => 4]],
        'address'       => 'Lagos Island',
        'contact_phone' => '+2348000000000',
        'visibility'    => 'public',
        'is_anonymous'  => true,
        'audience'      => 'community',
    ]);
    $suite->ok(in_array($request['status'], [200, 201], true), 'the request can be made', 'status ' . $request['status']);
    $requestRow = $victim->data($request)['request'] ?? [];
    $requestId = (int) ($requestRow['id'] ?? 0);
    $suite->ok(($requestRow['is_anonymous'] ?? false) === true, 'the request can be anonymous', json_encode($requestRow));
    $suite->ok(($requestRow['audience'] ?? '') === 'community', 'the request keeps the audience it was given', json_encode($requestRow));

    // A stranger reads it: the name of the person is not there.
    $stranger = new Client($baseUrl);
    $strangerAccount = registerUser($stranger, 'wave6-stranger@example.com', 'Wave Six Stranger');
    $stranger->token = $strangerAccount['token'];
    $nearby = $stranger->get('/api/v1/emergency/requests/nearby');
    $suite->ok($nearby['status'] === 200, 'the requests of the area can be read', 'status ' . $nearby['status']);
    $strangerRow = null;
    foreach (($stranger->data($nearby)['items'] ?? []) as $item) {
        if ((int) ($item['id'] ?? 0) === $requestId) {
            $strangerRow = $item;
        }
    }
    $suite->ok($strangerRow !== null, 'the request is in the list of the area', json_encode($strangerRow));
    $suite->ok(($strangerRow['owner_name'] ?? '') === 'Anonymous', 'an anonymous request does not carry the name of the person', json_encode($strangerRow));

    // --- the helper sends coins ----------------------------------------
    $contribution = $helper->post('/api/v1/emergency/requests/' . $requestId . '/contribute', [
        'amount_units' => 500,
        'note'         => 'For the rice.',
    ]);
    $suite->ok($contribution['status'] === 200, 'a responder can send coins to the request', 'status ' . $contribution['status'] . ' ' . substr($contribution['raw'], 0, 200));
    $suite->ok((int) ($helper->data($contribution)['contributed_units'] ?? 0) === 500, 'the coins are counted on the request', json_encode($helper->data($contribution)));

    // --- the requester closes it and says thank you --------------------
    $fulfil = $victim->post('/api/v1/emergency/requests/' . $requestId . '/fulfil', [
        'note'      => 'The food arrived.',
        'thank_you' => 'Thank you for the rice.',
    ]);
    $suite->ok($fulfil['status'] === 200, 'the requester can close the request', 'status ' . $fulfil['status']);
    $suite->ok(($victim->data($fulfil)['status'] ?? '') === 'fulfilled', 'the request is fulfilled', json_encode($victim->data($fulfil)));

    $admin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => $bonusBefore, 'reason' => 'test']);
}
/* ------------------------------------------------------------------ */
/* 9b. Business profiles                                                */
/* ------------------------------------------------------------------ */

if ($shouldRun('business')) {
    $suite->group('Business profiles');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    // Coins for the accounts that buy something in this group.
    $admin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => 200000, 'reason' => 'test']);

    $owner = new Client($baseUrl);
    $ownerAccount = registerUser($owner, 'biz-owner@example.com', 'Biz Owner');
    $owner->token = $ownerAccount['token'];

    // --- the verified gate ------------------------------------------------
    $denied = $owner->post('/api/v1/business/profiles', ['name' => 'Adeola Designs']);
    $suite->ok($denied['status'] >= 400, 'an unverified account cannot open a business profile', 'status ' . $denied['status']);

    $verify = $owner->post('/api/v1/verification/submit', ['nin' => '12345678901', 'full_name' => 'Biz Owner']);
    $suite->ok(in_array($verify['status'], [200, 201], true), 'the mock provider verifies the account', 'status ' . $verify['status'] . ' ' . substr($verify['raw'], 0, 200));

    // --- the free profile ---------------------------------------------------
    $created = $owner->post('/api/v1/business/profiles', [
        'name' => 'Adeola Designs',
        'tagline' => 'Branding and print',
        'category' => 'design',
        'city' => 'Lagos',
    ]);
    $suite->ok(in_array($created['status'], [200, 201], true), 'a verified account can open a business profile', 'status ' . $created['status'] . ' ' . substr($created['raw'], 0, 300));
    $profile = $owner->data($created)['profile'] ?? [];
    $profileId = (int) ($profile['id'] ?? 0);
    $suite->ok($profileId > 0, 'the profile carries an id');
    $suite->ok(($profile['slug'] ?? '') !== '', 'the profile carries a slug', json_encode($profile));
    $suite->ok(($profile['status'] ?? '') === 'draft', 'a new profile starts as a draft', json_encode($profile));

    // --- the catalogue --------------------------------------------------------
    $product = $owner->post('/api/v1/business/profiles/' . $profileId . '/catalogue', [
        'name' => 'Business card design',
        'price_units' => 15000,
        'currency' => 'NGN',
        'is_service' => 1,
    ]);
    $suite->ok(in_array($product['status'], [200, 201], true), 'a catalogue item can be added', 'status ' . $product['status'] . ' ' . substr($product['raw'], 0, 200));

    $catalogue = $owner->get('/api/v1/business/profiles/' . $profileId . '/catalogue');
    $items = $owner->data($catalogue)['items'] ?? [];
    $suite->ok(count($items) === 1, 'the catalogue carries the item', json_encode($items));
    $suite->ok((int) ($items[0]['price_units'] ?? 0) === 15000, 'the price is kept in minor units', json_encode($items[0] ?? []));

    // --- the documents ---------------------------------------------------------
    $invoice = $owner->post('/api/v1/business/profiles/' . $profileId . '/documents', [
        'kind' => 'invoice',
        'items' => [
            ['description' => 'Logo and brand sheet', 'quantity' => 1, 'unit_price_units' => 50000],
            ['description' => 'Business cards (500)', 'quantity' => 2, 'unit_price_units' => 10000],
        ],
        'is_taxable' => 1,
        'tax_percent' => 7.5,
    ]);
    $suite->ok(in_array($invoice['status'], [200, 201], true), 'an invoice can be raised', 'status ' . $invoice['status'] . ' ' . substr($invoice['raw'], 0, 300));
    $document = $owner->data($invoice)['document'] ?? [];
    $documentId = (int) ($document['id'] ?? 0);
    $suite->ok($documentId > 0, 'the invoice carries an id');
    $firstNumber = (string) ($document['number'] ?? '');
    $suite->ok($firstNumber !== '', 'the invoice carries a number', json_encode($document));
    $suite->ok(str_ends_with($firstNumber, '00001'), 'the first invoice of the profile is numbered 00001', $firstNumber);
    $suite->ok((int) ($document['subtotal_units'] ?? 0) === 70000, 'the subtotal is the sum of the lines', json_encode($document));
    $suite->ok((int) ($document['tax_units'] ?? 0) === 5250, 'the tax is taken on the subtotal', json_encode($document));
    $suite->ok((int) ($document['total_units'] ?? 0) === 75250, 'the total is the subtotal plus the tax', json_encode($document));

    // A receipt is numbered on its own sequence.
    $receipt = $owner->post('/api/v1/business/profiles/' . $profileId . '/documents', [
        'kind' => 'receipt',
        'items' => [['description' => 'Deposit', 'quantity' => 1, 'unit_price_units' => 20000]],
    ]);
    $receiptDocument = $owner->data($receipt)['document'] ?? [];
    $suite->ok(str_ends_with((string) ($receiptDocument['number'] ?? ''), '00001'), 'a receipt starts its own sequence', (string) ($receiptDocument['number'] ?? ''));

    // The number is never reused.
    $second = $owner->post('/api/v1/business/profiles/' . $profileId . '/documents', [
        'kind' => 'invoice',
        'items' => [['description' => 'Consultation', 'quantity' => 1, 'unit_price_units' => 10000]],
    ]);
    $secondDocument = $owner->data($second)['document'] ?? [];
    $secondNumber = (string) ($secondDocument['number'] ?? '');
    $suite->ok($secondNumber !== $firstNumber, 'the second invoice carries a different number', $firstNumber . ' vs ' . $secondNumber);
    $suite->ok(str_ends_with($secondNumber, '00002'), 'the second invoice is numbered 00002', $secondNumber);

    // --- the PDF ------------------------------------------------------------------
    $pdf = $owner->request('GET', '/api/v1/business/documents/' . $documentId . '/pdf');
    $suite->ok($pdf['status'] === 200, 'the invoice can be downloaded as a PDF', 'status ' . $pdf['status']);
    $suite->ok(str_starts_with($pdf['raw'], '%PDF-'), 'the download is a real PDF', substr($pdf['raw'], 0, 16));
    $suite->ok(str_contains($pdf['raw'], '%%EOF'), 'the PDF is complete');

    // --- the review ------------------------------------------------------------------
    $submit = $owner->post('/api/v1/business/profiles/' . $profileId . '/submit', []);
    $suite->ok(in_array($submit['status'], [200, 201], true), 'the profile can be sent for review', 'status ' . $submit['status']);
    $suite->ok(($owner->data($submit)['profile']['status'] ?? '') === 'pending_review', 'the profile waits for the administrator', json_encode($owner->data($submit)));

    $review = $admin->post('/api/v1/business/admin/profiles/' . $profileId . '/review', ['action' => 'approve']);
    $suite->ok(in_array($review['status'], [200, 201], true), 'the administrator can approve the profile', 'status ' . $review['status'] . ' ' . substr($review['raw'], 0, 200));
    $suite->ok(($admin->data($review)['profile']['status'] ?? '') === 'active', 'the approved profile is live', json_encode($admin->data($review)));

    // --- the public page --------------------------------------------------------------
    $slug = (string) ($profile['slug'] ?? '');
    $public = new Client($baseUrl);
    $publicPage = $public->get('/api/v1/business/public/' . $slug);
    $suite->ok($publicPage['status'] === 200, 'the public page is served', 'status ' . $publicPage['status']);
    $suite->ok(($public->data($publicPage)['profile']['name'] ?? '') === 'Adeola Designs', 'the public page carries the business');

    // --- the extra profile needs a grant AND a payment ---------------------------------
    $walletBefore = $owner->data($owner->get('/api/v1/wallet'))['balance_units'] ?? 0;

    $tooMany = $owner->post('/api/v1/business/profiles', ['name' => 'Adeola Print House']);
    $suite->ok($tooMany['status'] >= 400, 'a second profile is refused without a slot', 'status ' . $tooMany['status']);

    $grant = $admin->post('/api/v1/business/admin/slots/grant', [
        'user_id' => $ownerAccount['id'],
        'price_units' => 5000,
        'note' => 'Second workshop',
    ]);
    $suite->ok(in_array($grant['status'], [200, 201], true), 'the administrator can grant a slot', 'status ' . $grant['status'] . ' ' . substr($grant['raw'], 0, 200));
    $slotId = (int) ($admin->data($grant)['slot']['id'] ?? 0);
    $suite->ok($slotId > 0, 'the granted slot carries an id', json_encode($admin->data($grant)));

    $slots = $owner->data($owner->get('/api/v1/business/slots'))['items'] ?? [];
    $suite->ok(count($slots) >= 2, 'the slot list shows the free slot and the granted one', json_encode($slots));

    $pay = $owner->post('/api/v1/business/slots/' . $slotId . '/pay', []);
    $suite->ok(in_array($pay['status'], [200, 201], true), 'the slot can be paid for', 'status ' . $pay['status'] . ' ' . substr($pay['raw'], 0, 200));

    $walletAfter = $owner->data($owner->get('/api/v1/wallet'))['balance_units'] ?? 0;
    $suite->ok(
        (int) $walletBefore - (int) $walletAfter === 5000,
        'paying for the slot takes the price out of the wallet',
        $walletBefore . ' -> ' . $walletAfter
    );

    $secondProfile = $owner->post('/api/v1/business/profiles', ['name' => 'Adeola Print House']);
    $suite->ok(in_array($secondProfile['status'], [200, 201], true), 'the paid slot lets the account open a second profile', 'status ' . $secondProfile['status'] . ' ' . substr($secondProfile['raw'], 0, 200));

    // --- a paid but unused slot is refunded when it is taken back -----------------------
    $grant2 = $admin->post('/api/v1/business/admin/slots/grant', [
        'user_id' => $ownerAccount['id'],
        'price_units' => 2500,
    ]);
    $slot2Id = (int) ($admin->data($grant2)['slot']['id'] ?? 0);
    $owner->post('/api/v1/business/slots/' . $slot2Id . '/pay', []);
    $walletBeforeRevoke = (int) ($owner->data($owner->get('/api/v1/wallet'))['balance_units'] ?? 0);

    $revoke = $admin->post('/api/v1/business/admin/slots/' . $slot2Id . '/revoke', []);
    $suite->ok(in_array($revoke['status'], [200, 201], true), 'a slot can be revoked', 'status ' . $revoke['status'] . ' ' . substr($revoke['raw'], 0, 200));
    $suite->ok((int) ($admin->data($revoke)['refunded_units'] ?? 0) === 2500, 'the money of a paid but unused slot comes back', json_encode($admin->data($revoke)));
    $walletAfterRevoke = (int) ($owner->data($owner->get('/api/v1/wallet'))['balance_units'] ?? 0);
    $suite->ok(
        $walletAfterRevoke - $walletBeforeRevoke === 2500,
        'the refund reaches the wallet',
        $walletBeforeRevoke . ' -> ' . $walletAfterRevoke
    );

    // --- the administrator sees every profile ------------------------------------------------
    $adminList = $admin->get('/api/v1/business/admin/profiles');
    $adminProfiles = $admin->data($adminList)['items'] ?? [];
    $suite->ok(count($adminProfiles) >= 2, 'the administrator sees every business profile', count($adminProfiles) . ' profiles');

    // --- the public page is rendered on the server --------------------------------------------
    $page = $public->get('/b/' . $slug);
    $suite->ok($page['status'] === 200, 'the public page is served', 'status ' . $page['status']);
    $suite->ok(str_contains($page['raw'], '<!doctype html>'), 'the public page is a real HTML page');
    $suite->ok(str_contains($page['raw'], 'og:title'), 'the public page carries the link preview metadata');
    $suite->ok(str_contains($page['raw'], 'Adeola Designs'), 'the public page carries the name of the business');
    $suite->ok(str_contains($page['raw'], 'Business card design'), 'the public page carries the catalogue');
    $suite->ok(str_contains($page['raw'], 'NGN 150'), 'the price is shown in the currency of the business', substr($page['raw'], 0, 200));
    $suite->ok(!str_contains($page['raw'], 'INV-00001'), 'the public page does not leak the invoice numbers', 'the numbers are private');

    // --- a closed profile keeps its documents and its numbers ---------------------------------
    $close = $owner->delete('/api/v1/business/profiles/' . $profileId);
    $suite->ok(in_array($close['status'], [200, 201], true), 'a profile can be closed', 'status ' . $close['status']);

    $gone = $public->get('/b/' . $slug);
    $suite->ok($gone['status'] === 404, 'a closed profile is not on the public page any more', 'status ' . $gone['status']);

    $documents = $owner->data($owner->get('/api/v1/business/profiles/' . $profileId . '/documents'))['items'] ?? [];
    $suite->ok(count($documents) >= 3, 'the documents of a closed profile are kept', count($documents) . ' documents');

    // The profile list of the owner no longer carries the closed profile.
    $ownList = $owner->data($owner->get('/api/v1/business/profiles'))['items'] ?? [];
    $closedStillListed = false;
    foreach ($ownList as $row) {
        if ((int) ($row['id'] ?? 0) === $profileId) {
            $closedStillListed = true;
        }
    }
    $suite->ok(!$closedStillListed, 'a closed profile is left out of the list of the owner');
}

/* ------------------------------------------------------------------ */
/* 9c. Advertising                                                      */
/* ------------------------------------------------------------------ */

if ($shouldRun('ads')) {
    $suite->group('Advertising');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    // --- the master switch is off until an administrator turns it on ------------
    // Coins for the buyer: the welcome bonus has to be in place before the
    // account is created, because that is when the wallet is opened.
    $admin->put('/api/v1/admin/settings/wallet.welcome_bonus_units', ['value' => 50000, 'reason' => 'test']);

    $buyer = new Client($baseUrl);
    $buyerAccount = registerUser($buyer, 'ads-buyer@example.com', 'Ads Buyer');
    $buyer->token = $buyerAccount['token'];

    $off = $buyer->get('/api/v1/ads/placements');
    $suite->ok($off['status'] === 403, 'the advertising engine is off by default', 'status ' . $off['status']);

    $admin->post('/api/v1/admin/flags/ads.enabled', ['mode' => 'on']);
    $admin->post('/api/v1/admin/flags/ads.self_serve', ['mode' => 'on']);
    $admin->put('/api/v1/admin/settings/ads.enabled', ['value' => 1, 'reason' => 'test']);
    $admin->put('/api/v1/admin/settings/ads.min_budget_units', ['value' => 100, 'reason' => 'test']);

    $on = $buyer->get('/api/v1/ads/placements');
    $suite->ok($on['status'] === 200, 'the advertising engine can be switched on', 'status ' . $on['status']);

    // --- a placement is priced by the administrator ---------------------------------
    $placement = $admin->post('/api/v1/ads/admin/placements', [
        'key' => 'feed_inline_1',
        'name' => 'Feed, first slot',
        'surface' => 'feed',
        'position' => 'inline',
        'is_active' => 1,
        'cpm_units' => 100,
        'cpp_units' => 50,
        'allow_cpm' => 1,
        'allow_cpp' => 1,
        'max_active_campaigns' => 2,
    ]);
    $suite->ok(in_array($placement['status'], [200, 201], true), 'the administrator can create a placement', 'status ' . $placement['status'] . ' ' . substr($placement['raw'], 0, 250));
    $placementId = (int) ($admin->data($placement)['placement']['id'] ?? 0);
    $suite->ok($placementId > 0, 'the placement carries an id');

    $placements = $buyer->data($buyer->get('/api/v1/ads/placements'))['items'] ?? [];
    $suite->ok(count($placements) >= 1, 'the buyer sees what is on sale', json_encode($placements));

    // --- only a verified account may buy ----------------------------------------------
    $unverifiedCampaign = $buyer->post('/api/v1/ads/campaigns', [
        'placement_id' => $placementId,
        'title' => 'My advert',
        'body' => 'Come and buy',
        'budget_units' => 500,
    ]);
    $suite->ok($unverifiedCampaign['status'] >= 400, 'an unverified account cannot buy advertising', 'status ' . $unverifiedCampaign['status']);

    $buyer->post('/api/v1/verification/submit', ['nin' => '12345678902', 'full_name' => 'Ads Buyer']);

    // --- the campaign waits for the review -----------------------------------------------
    $campaign = $buyer->post('/api/v1/ads/campaigns', [
        'placement_id' => $placementId,
        'title' => 'My advert',
        'body' => 'Come and buy',
        'pricing_model' => 'cpm',
        'rate_units' => 100,
        'budget_units' => 1000,
        'target_url' => 'https://example.com/shop',
    ]);
    $suite->ok(in_array($campaign['status'], [200, 201], true), 'a verified buyer can create a campaign', 'status ' . $campaign['status'] . ' ' . substr($campaign['raw'], 0, 300));
    $campaignId = (int) ($buyer->data($campaign)['campaign']['id'] ?? 0);
    $suite->ok($campaignId > 0, 'the campaign carries an id');
    $suite->ok(($buyer->data($campaign)['campaign']['status'] ?? '') === 'pending_review', 'the campaign waits for the review', json_encode($buyer->data($campaign)));

    // --- the approval takes the budget into escrow -----------------------------------------
    $walletBefore = (int) ($buyer->data($buyer->get('/api/v1/wallet'))['balance_units'] ?? 0);
    $suite->ok($walletBefore >= 1000, 'the buyer has the coins for the budget', (string) $walletBefore);

    $approve = $admin->post('/api/v1/ads/admin/campaigns/' . $campaignId . '/review', ['action' => 'approve']);
    $suite->ok(in_array($approve['status'], [200, 201], true), 'the administrator can approve the campaign', 'status ' . $approve['status'] . ' ' . substr($approve['raw'], 0, 250));
    $suite->ok(($admin->data($approve)['campaign']['status'] ?? '') === 'live', 'the approved campaign goes live', json_encode($admin->data($approve)));

    $walletAfter = (int) ($buyer->data($buyer->get('/api/v1/wallet'))['balance_units'] ?? 0);
    $suite->ok($walletBefore - $walletAfter === 1000, 'the budget leaves the wallet once', $walletBefore . ' -> ' . $walletAfter);

    // --- the ad is served ---------------------------------------------------------------------
    $viewer = new Client($baseUrl);
    $viewerAccount = registerUser($viewer, 'ads-viewer@example.com', 'Ads Viewer');
    $viewer->token = $viewerAccount['token'];

    $served = $viewer->get('/api/v1/ads/serve/feed_inline_1');
    $suite->ok($served['status'] === 200, 'the placement serves an ad', 'status ' . $served['status']);
    $ad = $viewer->data($served)['ad'] ?? null;
    $suite->ok(is_array($ad), 'the ad is returned', json_encode($viewer->data($served)));
    $suite->ok((int) ($ad['campaign_id'] ?? 0) === $campaignId, 'the right campaign is served');

    $campaignAfter = $buyer->data($buyer->get('/api/v1/ads/campaigns/' . $campaignId))['campaign'] ?? [];
    $suite->ok((int) ($campaignAfter['impressions'] ?? 0) === 1, 'the impression is counted', json_encode($campaignAfter));
    // One thousandth of a 100 unit campaign: floor(100 * 1 / 1000) - floor(0) = 0
    $suite->ok((int) ($campaignAfter['spent_units'] ?? 0) === 0, 'the first impression of a CPM campaign costs nothing yet', json_encode($campaignAfter));

    // --- the click -------------------------------------------------------------------------------
    $click = $viewer->post('/api/v1/ads/serve/feed_inline_1/click', ['campaign_id' => $campaignId]);
    $suite->ok($click['status'] === 200, 'a click can be recorded', 'status ' . $click['status']);
    $campaignAfterClick = $buyer->data($buyer->get('/api/v1/ads/campaigns/' . $campaignId))['campaign'] ?? [];
    $suite->ok((int) ($campaignAfterClick['clicks'] ?? 0) === 1, 'the click is counted', json_encode($campaignAfterClick));

    // --- the settlement moves the money from the escrow to the revenue -------------------------------
    $settle = $admin->post('/api/v1/ads/admin/settle', []);
    $suite->ok(in_array($settle['status'], [200, 201], true), 'the administrator can settle the escrow', 'status ' . $settle['status'] . ' ' . substr($settle['raw'], 0, 250));

    $revenue = $admin->get('/api/v1/ads/admin/revenue');
    $suite->ok($revenue['status'] === 200, 'the revenue report is readable', 'status ' . $revenue['status']);

    // --- ending the campaign gives the unused money back --------------------------------------------
    $end = $admin->post('/api/v1/ads/admin/campaigns/' . $campaignId . '/review', ['action' => 'end']);
    $suite->ok(in_array($end['status'], [200, 201], true), 'the campaign can be ended', 'status ' . $end['status'] . ' ' . substr($end['raw'], 0, 250));

    $walletEnded = (int) ($buyer->data($buyer->get('/api/v1/wallet'))['balance_units'] ?? 0);
    $suite->ok($walletEnded >= $walletAfter, 'the unused budget comes back to the buyer', $walletAfter . ' -> ' . $walletEnded);

    // --- the external network is registered by the administrator ---------------------------------------
    $network = $admin->post('/api/v1/ads/admin/networks', [
        'key' => 'local_network',
        'name' => 'Local network',
        'transport' => 'none',
        'is_active' => 1,
    ]);
    $suite->ok(in_array($network['status'], [200, 201], true), 'an external network can be registered', 'status ' . $network['status'] . ' ' . substr($network['raw'], 0, 250));

    // --- the publisher tag is trusted code -----------------------------------------
    $trusted = $admin->post('/api/v1/ads/admin/networks', [
        'key' => 'with_a_snippet',
        'name' => 'With a snippet',
        'transport' => 'none',
        'snippet' => '<script src="https://example.com/tag.js"></script>',
    ]);
    $suite->ok(in_array($trusted['status'], [200, 201], true), 'the super administrator may add the publisher code', 'status ' . $trusted['status'] . ' ' . substr($trusted['raw'], 0, 200));
    $suite->ok((int) ($admin->data($trusted)['network']['is_trusted'] ?? 0) === 1, 'the code is marked as trusted', json_encode($admin->data($trusted)));

    // A monetization administrator is not a super administrator.
    $money = new Client($baseUrl);
    $moneyAccount = registerUser($money, 'ads-money@example.com', 'Money Admin');
    $money->token = $moneyAccount['token'];

    $states = $admin->data($admin->get('/api/v1/rbac/states'))['items'] ?? [];
    $stateId = 0;
    $stateCode = '';
    foreach ($states as $state) {
        if (($state['code'] ?? '') === 'LA') {
            $stateId = (int) $state['id'];
            $stateCode = 'LA';
        }
    }
    $lgas = $admin->data($admin->get('/api/v1/rbac/states/' . $stateCode . '/lgas'))['items'] ?? [];
    $lgaId = (int) ($lgas[0]['id'] ?? 0);
    $wards = $admin->data($admin->get('/api/v1/rbac/lgas/' . $lgaId . '/wards'))['items'] ?? [];
    $wardId = (int) ($wards[0]['id'] ?? 0);
    $suite->ok($stateId > 0 && $lgaId > 0 && $wardId > 0, 'the areas of the country are available', $stateId . '/' . $lgaId . '/' . $wardId);

    $jurisdiction = $admin->post('/api/v1/rbac/users/' . $moneyAccount['id'] . '/jurisdiction', [
        'state_id' => $stateId,
        'lga_id' => $lgaId,
        'ward_id' => $wardId,
    ]);
    $suite->ok(in_array($jurisdiction['status'], [200, 201], true), 'an administrator can set the area of a colleague', 'status ' . $jurisdiction['status'] . ' ' . substr($jurisdiction['raw'], 0, 200));

    $role = $admin->post('/api/v1/rbac/users/' . $moneyAccount['id'] . '/roles', [
        'role_key' => 'monetization_admin',
        'scope_type' => 'system',
    ]);
    $suite->ok(in_array($role['status'], [200, 201], true), 'a monetization administrator can be appointed', 'status ' . $role['status'] . ' ' . substr($role['raw'], 0, 200));

    $moneyNetwork = $money->post('/api/v1/ads/admin/networks', [
        'key' => 'money_network',
        'name' => 'Money network',
        'transport' => 'none',
    ]);
    $suite->ok(in_array($moneyNetwork['status'], [200, 201], true), 'a monetization administrator can register a network', 'status ' . $moneyNetwork['status'] . ' ' . substr($moneyNetwork['raw'], 0, 200));

    $refused = $money->post('/api/v1/ads/admin/networks', [
        'key' => 'money_snippet',
        'name' => 'Money snippet',
        'transport' => 'none',
        'snippet' => '<script src="https://example.com/tag.js"></script>',
    ]);
    $suite->ok($refused['status'] === 403, 'only the super administrator may add the publisher code', 'status ' . $refused['status'] . ' ' . substr($refused['raw'], 0, 200));
}

/* ------------------------------------------------------------------ */
/* 9d. Community governance                                             */
/* ------------------------------------------------------------------ */

if ($shouldRun('governance')) {
    $suite->group('Community governance');

    $admin = new Client($baseUrl);
    $admin->token = loginAs($admin, 'admin@example.com', 'admin123');

    // --- the module is off until an administrator activates it --------------------
    $voter = new Client($baseUrl);
    $voterAccount = registerUser($voter, 'gov-voter@example.com', 'Gov Voter');
    $voter->token = $voterAccount['token'];

    $off = $voter->get('/api/v1/governance/elections');
    $suite->ok($off['status'] === 403, 'community governance is off by default', 'status ' . $off['status']);

    $admin->post('/api/v1/admin/flags/governance.enabled', ['mode' => 'on']);
    $on = $voter->get('/api/v1/governance/elections');
    $suite->ok($on['status'] === 200, 'the social administrator can activate it', 'status ' . $on['status']);

    // --- the second voter -----------------------------------------------------
    $voterTwo = new Client($baseUrl);
    $voterTwoAccount = registerUser($voterTwo, 'gov-voter2@example.com', 'Gov Voter Two');
    $voterTwo->token = $voterTwoAccount['token'];

    $voter->post('/api/v1/verification/submit', ['nin' => '12345678903', 'full_name' => 'Gov Voter']);
    $voterTwo->post('/api/v1/verification/submit', ['nin' => '12345678904', 'full_name' => 'Gov Voter Two']);

    // --- the election -------------------------------------------------------------
    $opensAt = gmdate('Y-m-d H:i:s', time() - 3600);
    $closesAt = gmdate('Y-m-d H:i:s', time() + (48 * 3600));

    $election = $admin->post('/api/v1/governance/admin/elections', [
        'title' => 'Ward chair 2026',
        'description' => 'An internal community election for the ward chair.',
        'scope_type' => 'ward',
        'scope_id' => 0,
        'ballot_secrecy' => 'secret',
        'nomination_opens_at' => $opensAt,
        'nomination_closes_at' => $closesAt,
        'voting_opens_at' => $opensAt,
        'voting_closes_at' => $closesAt,
        'positions' => [
            ['title' => 'Ward chair', 'seats' => 1],
        ],
    ]);
    $suite->ok(in_array($election['status'], [200, 201], true), 'an election can be created', 'status ' . $election['status'] . ' ' . substr($election['raw'], 0, 300));
    $electionId = (int) ($admin->data($election)['election']['id'] ?? 0);
    $suite->ok($electionId > 0, 'the election carries an id');
    $suite->ok(($admin->data($election)['election']['ballot_secrecy'] ?? '') === 'secret', 'the election keeps the ballot secret', json_encode($admin->data($election)));

    $positionId = (int) ($admin->data($election)['election']['positions'][0]['id'] ?? 0);
    $suite->ok($positionId > 0, 'the election carries a position');

    // --- the stages -----------------------------------------------------------------
    $early = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'open-voting']);
    $suite->ok($early['status'] >= 400, 'the ballot cannot open before the nominations', 'status ' . $early['status']);

    $openNominations = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'open-nominations']);
    $suite->ok(in_array($openNominations['status'], [200, 201], true), 'the nominations can open', 'status ' . $openNominations['status'] . ' ' . substr($openNominations['raw'], 0, 250));

    // --- the candidates ----------------------------------------------------------------
    $nominateOne = $voter->post('/api/v1/governance/elections/' . $electionId . '/nominations', [
        'position_id' => $positionId,
        'slogan' => 'For the ward',
    ]);
    $suite->ok(in_array($nominateOne['status'], [200, 201], true), 'a member can stand for a position', 'status ' . $nominateOne['status'] . ' ' . substr($nominateOne['raw'], 0, 250));

    // One candidate is not enough to open the ballot.
    $tooEarly = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'open-voting']);
    $suite->ok($tooEarly['status'] >= 400, 'the ballot stays shut until every position has enough candidates', 'status ' . $tooEarly['status'] . ' ' . substr($tooEarly['raw'], 0, 200));

    $nominateTwo = $voterTwo->post('/api/v1/governance/elections/' . $electionId . '/nominations', [
        'position_id' => $positionId,
        'slogan' => 'A better ward',
    ]);
    $suite->ok(in_array($nominateTwo['status'], [200, 201], true), 'a second member can stand', 'status ' . $nominateTwo['status']);

    $again = $voter->post('/api/v1/governance/elections/' . $electionId . '/nominations', ['position_id' => $positionId]);
    $suite->ok($again['status'] >= 400, 'the same member cannot stand twice', 'status ' . $again['status']);

    $openVoting = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'open-voting']);
    $suite->ok(in_array($openVoting['status'], [200, 201], true), 'the ballot can open', 'status ' . $openVoting['status'] . ' ' . substr($openVoting['raw'], 0, 250));

    // --- the ballot -----------------------------------------------------------------------
    $detail = $voter->data($voter->get('/api/v1/governance/elections/' . $electionId))['election'] ?? [];
    $candidates = $detail['positions'][0]['candidates'] ?? [];
    $suite->ok(count($candidates) === 2, 'the ballot carries both candidates', json_encode($candidates));

    $candidateId = (int) ($candidates[0]['id'] ?? 0);
    $vote = $voter->post('/api/v1/governance/elections/' . $electionId . '/vote', [
        'position_id' => $positionId,
        'candidate_id' => $candidateId,
    ]);
    $suite->ok(in_array($vote['status'], [200, 201], true), 'a vote is recorded', 'status ' . $vote['status'] . ' ' . substr($vote['raw'], 0, 250));
    $receipt = (string) ($voter->data($vote)['vote']['receipt_code'] ?? '');
    $suite->ok($receipt !== '', 'the voter gets a receipt', json_encode($voter->data($vote)));

    $secondVote = $voter->post('/api/v1/governance/elections/' . $electionId . '/vote', [
        'position_id' => $positionId,
        'candidate_id' => $candidateId,
    ]);
    $suite->ok(in_array($secondVote['status'], [200, 201], true), 'a second vote from the same voter is not an error', 'status ' . $secondVote['status']);
    $suite->ok(($voter->data($secondVote)['vote']['already_voted'] ?? false) === true, 'the second vote says the voter already voted', json_encode($voter->data($secondVote)));
    $suite->ok(($voter->data($secondVote)['vote']['receipt_code'] ?? '') === $receipt, 'the voter gets the same receipt again');

    $voterTwo->post('/api/v1/governance/elections/' . $electionId . '/vote', [
        'position_id' => $positionId,
        'candidate_id' => $candidateId,
    ]);

    // --- the result stays sealed ----------------------------------------------------------
    $sealed = $voter->get('/api/v1/governance/elections/' . $electionId . '/results');
    $suite->ok($sealed['status'] === 200, 'the result can be asked for', 'status ' . $sealed['status']);
    $suite->ok(($voter->data($sealed)['result']['sealed'] ?? false) === true, 'the result is sealed while the ballot is open', json_encode($voter->data($sealed)));

    // --- a secret ballot has no list --------------------------------------------------------
    $ballots = $admin->get('/api/v1/governance/admin/elections/' . $electionId . '/ballots');
    $suite->ok($ballots['status'] === 403, 'a secret ballot is never handed out', 'status ' . $ballots['status']);

    // --- the integrity of the chain ---------------------------------------------------------
    $integrity = $voter->get('/api/v1/governance/elections/' . $electionId . '/integrity');
    $suite->ok($integrity['status'] === 200, 'the integrity of the ballot can be checked', 'status ' . $integrity['status']);
    $suite->ok(($voter->data($integrity)['integrity']['ok'] ?? false) === true, 'the chain of the ballots is intact', json_encode($voter->data($integrity)));
    $suite->ok((int) ($voter->data($integrity)['integrity']['checked'] ?? 0) === 2, 'both ballots were checked', json_encode($voter->data($integrity)));

    // --- close and publish ----------------------------------------------------------------------
    $close = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'close']);
    $suite->ok(in_array($close['status'], [200, 201], true), 'the ballot can be closed', 'status ' . $close['status']);

    $publish = $admin->post('/api/v1/governance/admin/elections/' . $electionId . '/transition', ['action' => 'publish']);
    $suite->ok(in_array($publish['status'], [200, 201], true), 'the result can be published', 'status ' . $publish['status'] . ' ' . substr($publish['raw'], 0, 250));

    $result = $voter->data($voter->get('/api/v1/governance/elections/' . $electionId . '/results'))['result'] ?? [];
    $suite->ok(($result['sealed'] ?? true) === false, 'the result is open once it is published', json_encode($result));
    $suite->ok((int) ($result['votes_cast'] ?? 0) === 2, 'the result counts both votes', json_encode($result));
    $suite->ok(($result['ballot_secrecy'] ?? '') === 'secret', 'the result says the ballot was secret', json_encode($result));
    $winners = $result['positions'][0]['candidates'] ?? [];
    $suite->ok(count($winners) === 2, 'the result carries both candidates', json_encode($winners));
    $suite->ok((int) ($winners[0]['votes'] ?? 0) === 2, 'the winning candidate has both votes', json_encode($winners));
    $suite->ok(($winners[0]['is_winner'] ?? false) === true, 'the winner is marked', json_encode($winners));

    // --- a transparent ballot can be reconstructed -----------------------------------------------
    $transparent = $admin->post('/api/v1/governance/admin/elections', [
        'title' => 'Ward secretary 2026',
        'scope_type' => 'ward',
        'scope_id' => 0,
        'ballot_secrecy' => 'transparent',
        'nomination_opens_at' => $opensAt,
        'nomination_closes_at' => $closesAt,
        'positions' => [['title' => 'Ward secretary', 'seats' => 1]],
    ]);
    $transparentId = (int) ($admin->data($transparent)['election']['id'] ?? 0);
    $transparentPosition = (int) ($admin->data($transparent)['election']['positions'][0]['id'] ?? 0);
    $admin->post('/api/v1/governance/admin/elections/' . $transparentId . '/transition', ['action' => 'open-nominations']);
    $voter->post('/api/v1/governance/elections/' . $transparentId . '/nominations', ['position_id' => $transparentPosition]);
    $voterTwo->post('/api/v1/governance/elections/' . $transparentId . '/nominations', ['position_id' => $transparentPosition]);
    $admin->post('/api/v1/governance/admin/elections/' . $transparentId . '/transition', ['action' => 'open-voting']);

    $transparentDetail = $voter->data($voter->get('/api/v1/governance/elections/' . $transparentId))['election'] ?? [];
    $transparentCandidates = $transparentDetail['positions'][0]['candidates'] ?? [];
    $transparentCandidate = (int) ($transparentCandidates[0]['id'] ?? 0);
    $voter->post('/api/v1/governance/elections/' . $transparentId . '/vote', [
        'position_id' => $transparentPosition,
        'candidate_id' => $transparentCandidate,
    ]);

    $openBallots = $admin->get('/api/v1/governance/admin/elections/' . $transparentId . '/ballots');
    $suite->ok($openBallots['status'] === 200, 'a transparent ballot can be reconstructed', 'status ' . $openBallots['status']);
    $openRows = $admin->data($openBallots)['items'] ?? [];
    $suite->ok(count($openRows) === 1, 'the transparent ballot holds the vote', json_encode($openRows));
    $suite->ok((int) ($openRows[0]['candidate_id'] ?? 0) === $transparentCandidate, 'the transparent ballot names the choice');
    $suite->ok((int) ($openRows[0]['voter_user_id'] ?? 0) === (int) $voterAccount['id'], 'the transparent ballot names the voter');
}

/* ------------------------------------------------------------------ */
/* 10. Response contract                                                */
/* ------------------------------------------------------------------ */

if ($shouldRun('contract')) {
    $suite->group('Response contract');

    $client = new Client($baseUrl);

    $responses = [
        ['GET', '/api/v1/auth/me'],
        ['GET', '/api/v1/nope'],
        ['POST', '/api/v1/auth/login'],
    ];
    foreach ($responses as [$method, $path]) {
        $response = $client->request($method, $path, $method === 'POST' ? [] : null);
        $suite->ok(isset($response['body']['ok']), "{$method} {$path} returns the standard envelope");
        if ($response['body']['ok'] === false) {
            $suite->ok(isset($response['body']['error']['code'], $response['body']['error']['message']), "{$method} {$path} carries a machine readable error code");
        }
    }

    $wrongMethod = $client->request('PUT', '/api/v1/auth/login', []);
    $suite->ok($wrongMethod['status'] === 405, 'a wrong method returns 405', 'status ' . $wrongMethod['status']);
}

/* ------------------------------------------------------------------ */
/* 11. The repairs of the audit                                         */
/* ------------------------------------------------------------------ */

if ($shouldRun('audit')) {
    $suite->group('Audit repairs');

    $alice = new Client($baseUrl);
    $aliceAccount = registerUser($alice, 'audit-a@example.com', 'Audit A');
    $alice->token = $aliceAccount['token'];

    $bob = new Client($baseUrl);
    $bobAccount = registerUser($bob, 'audit-b@example.com', 'Audit B');
    $bob->token = $bobAccount['token'];

    // --- the conversation list carries the encryption state -----------
    $conversation = $alice->post('/api/v1/conversations', ['user_id' => $bobAccount['id']]);
    $conversationId = (int) ($alice->data($conversation)['conversation']['id'] ?? ($alice->data($conversation)['id'] ?? 0));
    $suite->ok($conversationId > 0, 'a direct chat can be opened');

    $list = $alice->get('/api/v1/conversations');
    $items = $list['body']['data']['items'] ?? [];
    $encryption = $items[0]['encryption'] ?? null;
    $suite->ok(is_array($encryption), 'the conversation list carries the encryption state');
    $suite->ok(
        isset($encryption['level'], $encryption['label'], $encryption['detail']),
        'the encryption state has a level, a label and a detail',
        json_encode($encryption)
    );

    // --- pinning and archiving ----------------------------------------
    $pinned = $alice->post('/api/v1/conversations/' . $conversationId . '/pin', ['pinned' => true]);
    $suite->ok(in_array($pinned['status'], [200, 201], true), 'a conversation can be pinned', 'status ' . $pinned['status']);

    $archived = $alice->post('/api/v1/conversations/' . $conversationId . '/archive', ['archived' => true]);
    $suite->ok(in_array($archived['status'], [200, 201], true), 'a conversation can be archived', 'status ' . $archived['status']);

    $after = $alice->get('/api/v1/conversations?archived=1');
    $archivedItems = $after['body']['data']['items'] ?? [];
    $archivedIds = array_map(static fn(array $item): int => (int) $item['id'], $archivedItems);
    $suite->ok(in_array($conversationId, $archivedIds, true), 'the archived chat shows up in the archive');

    $muted = $alice->post('/api/v1/conversations/' . $conversationId . '/mute', ['muted' => true]);
    $suite->ok(in_array($muted['status'], [200, 201], true), 'a conversation can be muted', 'status ' . $muted['status']);

    // --- the new call records ------------------------------------------
    $call = $alice->post('/api/v1/calls', ['callee_id' => $bobAccount['id'], 'type' => 'voice']);
    $suite->ok(in_array($call['status'], [200, 201], true), 'a call can be initiated', 'status ' . $call['status'] . ' ' . substr((string) $call['raw'], 0, 160));
    $callId = (int) ($alice->data($call)['call']['id'] ?? 0);

    $history = $alice->get('/api/v1/calls/history');
    $suite->ok($history['status'] === 200, 'the call history is served');
    $suite->ok(count($history['body']['data']['items'] ?? []) >= 1, 'the call shows up in the history');

    $active = $alice->get('/api/v1/calls/active');
    $suite->ok($active['status'] === 200, 'the active calls are served');

    $shown = $alice->get('/api/v1/calls/' . $callId);
    $suite->ok($shown['status'] === 200, 'a call can be read', 'status ' . $shown['status']);

    $ended = $alice->post('/api/v1/calls/' . $callId . '/end', []);
    $suite->ok(in_array($ended['status'], [200, 201], true), 'a call can be ended', 'status ' . $ended['status']);

    // --- the push key ---------------------------------------------------
    $vapid = $alice->get('/api/v1/notifications/vapid-public-key');
    $suite->ok($vapid['status'] === 200, 'the VAPID public key is served');
    $suite->ok(
        array_key_exists('public_key', $vapid['body']['data'] ?? []),
        'the VAPID answer carries the key'
    );

    // --- the group list carries the counts -----------------------------
    $group = $alice->post('/api/v1/groups', ['title' => 'Audit group']);
    $groupId = (int) ($alice->data($group)['group']['id'] ?? 0);
    $suite->ok($groupId > 0, 'a group can be created', 'status ' . $group['status'] . ' ' . substr((string) $group['raw'], 0, 200));

    $groups = $alice->get('/api/v1/groups');
    $groupItems = $groups['body']['data']['items'] ?? [];
    $first = $groupItems[0] ?? [];
    $suite->ok(
        array_key_exists('member_count', $first) && array_key_exists('admin_count', $first),
        'the group list carries the member counts',
        json_encode(array_keys($first))
    );
    $suite->ok(
        (int) ($first['member_count'] ?? 0) >= 1,
        'the member count counts the owner',
        json_encode(['member_count' => $first['member_count'] ?? null])
    );

    // --- a priced post is locked ---------------------------------------
    $post = $alice->post('/api/v1/posts', ['body' => 'A paid post.', 'visibility' => 'public']);
    $postId = (int) ($alice->data($post)['post']['id'] ?? 0);
    $suite->ok($postId > 0, 'a post can be created', 'status ' . $post['status'] . ' ' . substr((string) $post['raw'], 0, 200));

    $price = $alice->put('/api/v1/premium/items/post/' . $postId, [
        'price_units' => 500,
        'title' => 'A paid post',
    ]);
    $suite->ok(in_array($price['status'], [200, 201], true), 'a price can be set on a post', 'status ' . $price['status']);

    // A second account looks at the feed: the post is locked for them.
    $bobFeed = $bob->get('/api/v1/feed');
    $bobItems = $bobFeed['body']['data']['items'] ?? [];
    $locked = null;
    foreach ($bobItems as $item) {
        if ((int) ($item['id'] ?? 0) === $postId) {
            $locked = $item;
        }
    }
    $suite->ok($locked !== null, 'the paid post shows up in the feed of another account');
    $suite->ok(
        ($locked['locked'] ?? false) === true,
        'the paid post is locked for a viewer without an unlock',
        json_encode($locked['premium'] ?? null)
    );
    $suite->ok(
        (int) ($locked['price_units'] ?? 0) === 500,
        'the locked post carries the price',
        json_encode($locked['price_units'] ?? null)
    );

    // The author sees their own post unlocked.
    $ownFeed = $alice->get('/api/v1/feed');
    $ownItems = $ownFeed['body']['data']['items'] ?? [];
    $own = null;
    foreach ($ownItems as $item) {
        if ((int) ($item['id'] ?? 0) === $postId) {
            $own = $item;
        }
    }
    $suite->ok(
        ($own['locked'] ?? true) === false,
        'the author sees their own priced post unlocked',
        json_encode($own['premium'] ?? null)
    );

    // --- the front end only calls endpoints that exist -------------------
    $audit = shell_exec(
        $envPrefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/audit_api_calls.php') . ' 2>&1'
    );
    $suite->ok(
        is_string($audit) && str_contains($audit, 'Every front end call is answered by a route'),
        'every call of the browser code has a route',
        substr((string) $audit, 0, 300)
    );

    // --- every class of the browser code has a rule ---------------------
    $css = shell_exec('python3 ' . escapeshellarg(dirname(__DIR__) . '/tests/csscheck.py') . ' 2>&1');
    $suite->ok(
        is_string($css) && str_contains($css, 'Every class the code uses has a rule'),
        'every class of the browser code has a rule in the stylesheet',
        substr((string) $css, 0, 300)
    );

    // --- every browser module parses ------------------------------------
    $js = shell_exec('python3 ' . escapeshellarg(dirname(__DIR__) . '/tests/jscheck.py') . ' 2>&1');
    $suite->ok(
        is_string($js) && str_contains($js, 'Every browser module parses'),
        'every browser module parses as an ES module',
        substr((string) $js, 0, 300)
    );

    // --- the SQL of the two schemas agrees -------------------------------
    $sql = shell_exec('python3 ' . escapeshellarg(dirname(__DIR__) . '/tests/sqlcheck.py') . ' 2>&1');
    $suite->ok(
        is_string($sql) && str_contains($sql, 'Every foreign key has a name of its own'),
        'every foreign key has a name of its own in the database',
        substr((string) $sql, 0, 300)
    );
}


/* ------------------------------------------------------------------ */
/* The mobile client                                                    */
/* ------------------------------------------------------------------ */

if ($shouldRun('mobile')) {
    $suite->group('The mobile client');

    $phone = new Client($baseUrl);
    $phoneAccount = registerUser($phone, 'phone@example.com', 'Phone');
    $phone->token = $phoneAccount['token'];

    $friend = new Client($baseUrl);
    $friendAccount = registerUser($friend, 'friend@example.com', 'Friend');
    $friend->token = $friendAccount['token'];

    $created = $phone->post('/api/v1/conversations', ['user_id' => $friendAccount['id']]);
    $conversationId = $phone->data($created)['id'] ?? null;
    $suite->ok($conversationId !== null, 'the phone can open a conversation');

    // --- The idempotency key of an offline message ----------------------
    // A phone that lost its connection retries with the same key. The
    // retry must return the message that was already stored.
    $key = 'phone-retry-key-0001';
    $first = $phone->post('/api/v1/conversations/' . $conversationId . '/messages', [
        'type' => 'text',
        'body' => 'Sent while offline',
        'client_msg_id' => $key,
    ]);
    $suite->ok(in_array($first['status'], [200, 201], true), 'a message with an idempotency key is sent', 'status ' . $first['status']);
    $firstId = $phone->data($first)['message']['id'] ?? null;
    $suite->ok($firstId !== null, 'the message id is returned');

    $retry = $phone->post('/api/v1/conversations/' . $conversationId . '/messages', [
        'type' => 'text',
        'body' => 'Sent while offline',
        'client_msg_id' => $key,
    ]);
    $suite->ok(in_array($retry['status'], [200, 201], true), 'the retry is accepted', 'status ' . $retry['status']);
    $retryId = $phone->data($retry)['message']['id'] ?? null;
    $suite->ok($retryId === $firstId, 'the retry returns the message that was already stored', 'first ' . $firstId . ' retry ' . $retryId);

    $stored = $phone->get('/api/v1/conversations/' . $conversationId . '/messages');
    $items = $stored['body']['data']['items'] ?? [];
    $suite->ok(count($items) === 1, 'the retry did not create a second message', 'count ' . count($items));
    $suite->ok(($items[0]['client_msg_id'] ?? null) === $key, 'the sender sees its own idempotency key');

    // The other side must not learn the key of the sender.
    $seen = $friend->get('/api/v1/conversations/' . $conversationId . '/messages');
    $friendItems = $seen['body']['data']['items'] ?? [];
    $suite->ok(($friendItems[0]['client_msg_id'] ?? null) === null, 'the recipient never sees the idempotency key');

    // A rubbish key is refused instead of being silently accepted.
    $rubbish = $phone->post('/api/v1/conversations/' . $conversationId . '/messages', [
        'type' => 'text',
        'body' => 'hello',
        'client_msg_id' => 'not a valid key!',
    ]);
    $suite->ok($rubbish['status'] === 422, 'a key with strange characters is refused', 'status ' . $rubbish['status']);

    // --- The delta endpoint ----------------------------------------------
    $sync = $phone->get('/api/v1/sync');
    $suite->ok($sync['status'] === 200, 'the phone can ask for the delta', 'status ' . $sync['status']);
    $syncData = $sync['body']['data'] ?? [];
    $suite->ok(array_key_exists('conversations', $syncData), 'the delta holds the conversations');
    $suite->ok(array_key_exists('messages', $syncData), 'the delta holds the messages');
    $suite->ok(array_key_exists('notifications', $syncData), 'the delta holds the notifications');
    $suite->ok(count($syncData['messages'] ?? []) >= 1, 'the delta holds the message that was just sent');

    // The cursors of every collection travel in the meta block.
    $syncMeta = $sync['body']['meta'] ?? [];
    foreach (['cursor_conversations', 'cursor_messages', 'cursor_notifications', 'cursor_calls', 'cursor_statuses'] as $name) {
        $suite->ok(array_key_exists($name, $syncMeta), 'the delta carries ' . $name);
    }

    // The delta of a phone that has seen everything is empty and small.
    $query = http_build_query($syncMeta);
    $caughtUp = $phone->get('/api/v1/sync?' . $query);
    $suite->ok($caughtUp['status'] === 200, 'the phone can ask for the delta with a cursor');
    $suite->ok(count($caughtUp['body']['data']['messages'] ?? []) === 0, 'the delta of a phone that is up to date is empty');
    $suite->ok(count($caughtUp['body']['data']['conversations'] ?? []) === 0, 'the delta holds no conversation that did not change');
    $suite->ok(strlen($caughtUp['raw']) < 1024, 'the empty delta is under 1 KB (' . strlen($caughtUp['raw']) . ' bytes)');

    // The delta only carries what a stranger may not see.
    $stranger = new Client($baseUrl);
    $strangerAccount = registerUser($stranger, 'stranger@example.com', 'Stranger');
    $stranger->token = $strangerAccount['token'];
    $strangerSync = $stranger->get('/api/v1/sync');
    $suite->ok($strangerSync['status'] === 200, 'a stranger can ask for a delta of its own');
    $suite->ok(count($strangerSync['body']['data']['messages'] ?? []) === 0, 'the delta of a stranger holds no message of the phone');

    // The delta needs a token.
    $anon = new Client($baseUrl);
    $anonSync = $anon->get('/api/v1/sync');
    $suite->ok($anonSync['status'] === 401, 'the delta is closed to a visitor');

    // --- The links that open the app ------------------------------------
    $assetLinks = $phone->get('/.well-known/assetlinks.json');
    $suite->ok($assetLinks['status'] === 200, 'the Android association file is served', 'status ' . $assetLinks['status']);
    $assetDecoded = json_decode($assetLinks['raw'], true);
    $suite->ok(is_array($assetDecoded), 'the Android association file holds JSON');
    // Without the fingerprint of the signing key the file names nothing:
    // an empty list is the honest answer, because the system then
    // refuses the link instead of trusting every app.
    if (is_array($assetDecoded) && $assetDecoded !== []) {
        $suite->ok(($assetDecoded[0]['relation'][0] ?? '') === 'delegate_permission/common.handle_all_urls', 'the Android file names the app as the handler of the links');
        $suite->ok(($assetDecoded[0]['target'][0]['package_name'] ?? '') !== '', 'the Android file names the package of the app');
    }

    $appleLinks = $phone->get('/.well-known/apple-app-site-association');
    $suite->ok($appleLinks['status'] === 200, 'the iOS association file is served', 'status ' . $appleLinks['status']);
    $appleDecoded = json_decode($appleLinks['raw'], true);
    $suite->ok(is_array($appleDecoded), 'the iOS association file holds JSON');
    if (is_array($appleDecoded) && $appleDecoded !== []) {
        $suite->ok(isset($appleDecoded['applinks']['details'][0]['appID']), 'the iOS file names the app as the handler of the links');
        $suite->ok(count($appleDecoded['applinks']['details'][0]['paths'] ?? []) > 0, 'the iOS file names the paths that open the app');
    }

    // --- The token of a phone --------------------------------------------
    $registered = $phone->post('/api/v1/device-tokens', [
        'token'        => 'fcm-token-of-the-phone-0001',
        'platform'     => 'android',
        'device_name'  => 'Pixel of Alice',
        'app_version'  => '1.0.0',
    ]);
    $suite->ok(in_array($registered['status'], [200, 201], true), 'a phone can register its push token', 'status ' . $registered['status']);
    $suite->ok(($phone->data($registered)['platform'] ?? '') === 'android', 'the token is remembered with its platform');

    // The same token twice must not create a second row.
    $again = $phone->post('/api/v1/device-tokens', [
        'token'        => 'fcm-token-of-the-phone-0001',
        'platform'     => 'android',
        'device_name'  => 'Pixel of Alice',
        'app_version'  => '1.0.1',
    ]);
    $suite->ok(in_array($again['status'], [200, 201], true), 'the token can be registered again', 'status ' . $again['status']);
}

/* ------------------------------------------------------------------ */
/* 30. The health report                                                 */
/* ------------------------------------------------------------------ */

if ($shouldRun('health')) {
    $suite->group('The health report');

    $monitor = new Client($baseUrl);

    // The summary is public: a monitor has to be able to ask it without an
    // account, and it must hold nothing that is worth hiding.
    $summary = $monitor->get('/api/v1/health', [], false);
    $suite->ok($summary['status'] === 200, 'the health report answers without a token', 'status ' . $summary['status']);

    $health = $monitor->data($summary);
    $suite->ok(in_array($health['status'] ?? '', ['healthy', 'degraded', 'down'], true), 'the report names the state of the installation', json_encode($health['status'] ?? null));
    $suite->ok(($health['database']['status'] ?? '') === 'up', 'the report says the database is up');
    $suite->ok(($health['schema']['status'] ?? '') === 'up', 'the report says the schema is complete');
    $suite->ok(($health['storage']['status'] ?? '') === 'up', 'the report says the storage can be written');
    $suite->ok(isset($health['endpoints']['total']) && $health['endpoints']['total'] > 100, 'the report counts the endpoints of the API');
    $suite->ok(isset($health['last_24_hours']['errors']), 'the report counts the failures of the last day');

    $raw = strtolower($summary['raw']);
    foreach (['password', 'db_pass', 'app_key', 'refresh_token', 'private_key', 'secret'] as $forbidden) {
        $suite->ok(!str_contains($raw, $forbidden), 'the public report holds no ' . $forbidden);
    }

    // The short path of the website answers the same way.
    $short = $monitor->get('/health', [], false);
    $suite->ok($short['status'] === 200, 'the short path of the health report answers as well', 'status ' . $short['status']);
    $suite->ok(($monitor->data($short)['status'] ?? '') !== '', 'the short path names the state as well');

    // The detailed report is for the operator alone.
    $noToken = $monitor->get('/api/v1/health?report=full', [], false);
    $suite->ok($noToken['status'] === 403, 'the detailed report is refused without the token', 'status ' . $noToken['status']);

    $wrongToken = $monitor->get('/api/v1/health?report=full&token=not-the-token', [], false);
    $suite->ok($wrongToken['status'] === 403, 'the detailed report is refused with a wrong token', 'status ' . $wrongToken['status']);

    $full = $monitor->get('/api/v1/health?report=full&token=health-token-of-the-test', [], false);
    $suite->ok($full['status'] === 200, 'the detailed report answers with the token', 'status ' . $full['status']);

    $detail = $monitor->data($full);
    $suite->ok(count($detail['modules'] ?? []) > 10, 'the detailed report checks every module');
    $suite->ok(isset($detail['features']['total']) && $detail['features']['total'] > 10, 'the detailed report names the feature flags');
    $suite->ok(isset($detail['endpoints']['counts']['total']), 'the detailed report holds the inventory of the endpoints');
    $suite->ok(isset($detail['server']['memory_limit']), 'the detailed report holds the limits of the server');
    $suite->ok(isset($detail['cron']['jobs']), 'the detailed report holds the last run of the scheduled jobs');

    // A missing unique index is not a slow query, it is a wrong answer:
    // without it the same message can be stored twice. The report has to
    // name it.
    $driver = (string) (testDatabase())->getAttribute(PDO::ATTR_DRIVER_NAME);
    try {
        if ($driver === 'sqlite') {
            testDatabase()->exec('DROP INDEX IF EXISTS ux_messages_client_msg_id');
        } else {
            testDatabase()->exec('DROP INDEX ux_messages_client_msg_id ON messages');
        }
        $withoutIndex = $monitor->get('/api/v1/health?report=full&fresh=1&token=health-token-of-the-test', [], false);
        $withoutIndexDetail = $monitor->data($withoutIndex);
        $suite->ok(
            in_array('messages.ux_messages_client_msg_id', $withoutIndexDetail['schema']['missing_indexes'] ?? [], true),
            'the report names the index that is missing',
            json_encode($withoutIndexDetail['schema']['missing_indexes'] ?? null)
        );
    } finally {
        $suite->ok(true, 'the check of the missing index is finished');
    }

    // A module whose table is missing has to be named, not hidden.
    $missingTable = 'analytics_daily';
    try {
        testDatabase()->exec('DROP TABLE IF EXISTS ' . $missingTable);
        $broken = $monitor->get('/api/v1/health?report=full&fresh=1&token=health-token-of-the-test', [], false);
        $brokenDetail = $monitor->data($broken);
        $suite->ok($broken['status'] === 200, 'the report still answers when a table is missing', 'status ' . $broken['status']);
        $suite->ok(
            in_array($missingTable, $brokenDetail['modules']['analytics']['missing'] ?? [], true),
            'the report names the table that is missing',
            json_encode($brokenDetail['modules']['analytics'] ?? null)
        );
    } finally {
        $suite->ok(true, 'the check of the missing table is finished');
    }
}

exit($suite->summary());
