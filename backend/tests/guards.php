<?php
// The check runs against the application it was copied with.
$root = dirname(__DIR__);
$port = 8720;
$base = 'http://127.0.0.1:' . $port;
$env = [
    'DB_DRIVER' => 'sqlite', 'DB_PATH' => '/tmp/guard.db', 'APP_KEY' => 'k',
    'APP_URL' => $base, 'APP_ENV' => 'local', 'MAIL_TRANSPORT' => 'log', 'FORCE_HTTPS' => '0',
];
$d = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$p = proc_open(['php', '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/public/router.php'], $d, $pipes, $root, $env);
for ($i = 0; $i < 60; $i++) {
    usleep(100000);
    if (@file_get_contents($base . '/health')) {
        break;
    }
}
// A real .env with a secret in it.
file_put_contents($root . '/.env', "APP_KEY=super-secret-key\nDB_PASSWORD=root-secret\n");
$targets = ['/.env', '/.env.example', '/sql/schema.mysql.sql', '/storage/logs/app.log', '/config/config.php', '/src/Core/Auth.php', '/cron/cleanup.php'];
$leaks = 0;
foreach ($targets as $target) {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $body = (string) @file_get_contents($base . $target, false, $ctx);
    $status = 'unknown';
    foreach ($http_response_header ?? [] as $header) {
        if (stripos($header, 'HTTP/') === 0) {
            $status = trim(explode(' ', $header)[1] ?? '');
        }
    }
    $leaked = (str_contains($body, 'super-secret-key') || str_contains($body, 'root-secret')
        || str_contains($body, 'CREATE TABLE') || str_contains($body, 'class Auth')
        || str_contains($body, 'APP_KEY='));
    if ($leaked) {
        $leaks++;
    }
    printf("%-28s %s  leaked=%s  (%d bytes)\n", $target, $status, $leaked ? 'YES' : 'no', strlen($body));
}
@unlink($root . '/.env');
proc_terminate($p);
proc_close($p);
echo $leaks === 0 ? "\nPASS  no sensitive file is reachable\n" : "\nFAIL  $leaks sensitive file(s) leaked\n";
exit($leaks === 0 ? 0 : 1);
