<?php
/**
 * Drives the load test against a throw-away server so the numbers in
 * docs/LOADTEST.md can be reproduced with one command.
 *
 *     php tests/loadrun.php
 */
// Pick a free port so a stray server from an earlier run cannot answer.
$port = 8600;
for ($attempt = 0; $attempt < 50; $attempt++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($socket === false) {
        break;
    }
    fclose($socket);
    $port++;
}
$db = sys_get_temp_dir() . '/nexatest_load.db';
@unlink($db);
$base = "http://127.0.0.1:$port";
// The simulated users all sign in from one address, so the registration and
// sign-in limits are relaxed for this run - the poll limit is the one under
// test and it stays in place.
$storageDir = sys_get_temp_dir() . '/nexatest_load_storage';
foreach (['cache', 'logs', 'uploads', 'media'] as $sub) {
    @mkdir($storageDir . '/' . $sub, 0775, true);
}
// Start from a clean rate-limit counter, otherwise the counters of the
// previous run would still be in place.
foreach ((array) glob($storageDir . '/cache/*.cache') as $file) {
    @unlink((string) $file);
}
$limitsFile = sys_get_temp_dir() . '/nexatest_load_limits.php';
file_put_contents($limitsFile, '<?php return ' . var_export([
    'login' => [500, 60],
    'register' => [500, 60],
    'poll' => [600, 60],
    'chat' => [1000, 60],
    'api' => [5000, 60],
], true) . ';');

$env = [
    'DB_DRIVER' => 'sqlite',
    'DB_PATH' => $db,
    'APP_KEY' => 'testkey',
    'APP_URL' => $base,
    'APP_ENV' => 'local',
    'MAIL_TRANSPORT' => 'log',
    'FORCE_HTTPS' => '0',
    'RATE_LIMITS_PATH' => $limitsFile,
    'STORAGE_PATH' => $storageDir,
];
exec('DB_DRIVER=sqlite DB_PATH=' . escapeshellarg($db) . ' APP_KEY=testkey APP_URL=' . escapeshellarg($base)
    . ' APP_ENV=local MAIL_TRANSPORT=log FORCE_HTTPS=0 RATE_LIMITS_PATH=' . escapeshellarg($limitsFile)
    . ' STORAGE_PATH=' . escapeshellarg($storageDir)
    . ' php ' . dirname(__DIR__) . '/scripts/install.php --admin-password=admin123 > /dev/null 2>&1');

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w'],
];
$process = proc_open(
    ['php', '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/router.php'],
    $descriptors,
    $pipes,
    dirname(__DIR__),
    $env
);
for ($i = 0; $i < 80; $i++) {
    usleep(100000);
    if (@file_get_contents($base . '/health')) {
        break;
    }
}

function call(string $base, string $method, string $path, ?array $body, ?string $token): array
{
    $header = "Content-Type: application/json\r\n";
    if ($token !== null) {
        $header .= 'Authorization: Bearer ' . $token . "\r\n";
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $header,
            'content' => $body === null ? null : json_encode($body),
            'ignore_errors' => true,
        ],
    ]);
    return json_decode((string) file_get_contents($base . $path, false, $context), true) ?: [];
}

// One account per simulated user, exactly like a real deployment.
$tokenFile = sys_get_temp_dir() . '/nexatest_tokens.txt';
$tokens = [];
$userIds = [];
for ($i = 0; $i < 60; $i++) {
    $email = 'poll' . $i . '@example.com';
    call($base, 'POST', '/api/v1/auth/register', [
        'email' => $email,
        'password' => 'Str0ngPassw0rd!',
        'name' => 'Poller ' . $i,
        'terms_accepted' => true,
    ], null);
    $login = call($base, 'POST', '/api/v1/auth/login', ['identifier' => $email, 'password' => 'Str0ngPassw0rd!'], null);
    $token = $login['data']['tokens']['access_token'] ?? '';
    // New accounts cannot be added to a group until they allow it - the
    // simulated users opt in so they can share one busy conversation.
    call($base, 'PUT', '/api/v1/users/me/privacy', ['group_add_permission' => 'everyone'], $token);
    $tokens[] = $token;
    $userIds[] = (int) ($login['data']['user']['id'] ?? 0);
}
file_put_contents($tokenFile, implode("\n", array_values(array_filter($tokens))));
$userToken = $tokens[0];
// Every simulated user joins one group so they all poll a conversation they
// are allowed to read - exactly the shape of a busy shared account.
$group = call($base, 'POST', '/api/v1/groups', [
    'title' => 'Load test group',
    'description' => 'Simulated users',
    'member_ids' => array_slice($userIds, 1),
], $userToken);
$conversationId = (int) ($group['data']['group']['conversation_id'] ?? 0);
if ($conversationId <= 0) {
    fwrite(STDERR, "Could not create the load test group: " . substr((string) json_encode($group), 0, 200) . "\n");
    exit(1);
}

// The cost of one poll without any queueing.
$times = [];
for ($i = 0; $i < 40; $i++) {
    $t0 = microtime(true);
    call($base, 'GET', '/api/v1/conversations/' . $conversationId . '/messages?since_id=0&limit=50', null, $userToken);
    $times[] = (microtime(true) - $t0) * 1000;
}
sort($times);
printf("One poll, no queueing: average %.1f ms, p95 %.1f ms\n\n", array_sum($times) / count($times), $times[(int) (count($times) * 0.95)]);

foreach ([['poll', 10, 40], ['poll', 25, 40], ['poll', 60, 20], ['list', 25, 20]] as [$endpoint, $clients, $requests]) {
    echo "--- endpoint: $endpoint, $clients concurrent clients ---\n";
    passthru('php ' . dirname(__DIR__) . '/scripts/loadtest.php --url=' . $base
        . ' --clients=' . $clients . ' --requests=' . $requests . ' --token=' . escapeshellarg($userToken)
        . ' --endpoint=' . $endpoint . ' --conversation=' . $conversationId
        . ' --tokens=' . escapeshellarg($tokenFile));
    echo "\n";
}

proc_terminate($process);
proc_close($process);
