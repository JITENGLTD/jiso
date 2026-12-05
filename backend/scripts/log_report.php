<?php
declare(strict_types=1);

/**
 * The review of the error log.
 *
 * Usage:
 *   php scripts/log_report.php [options]
 *
 *   --days=7       how many days of the app log to read (default 7)
 *   --hours=24     keep only the lines of the last 24 hours (wins over --days)
 *   --errors=20    how many errors are printed in full (default 20)
 *   --path=DIR     where the app log lives (default: the STORAGE_PATH of the
 *                  installation, then <app>/storage/logs)
 *   --file=FILE    read one log file instead of the folder - any format: the
 *                  app log, the error log of the host, the Apache log
 *   --json         print the report as JSON, for a machine
 *   --app-root=DIR the installation to look at (default: the parent of the
 *                  folder of this script)
 *
 * It only reads. It never writes and it never deletes.
 *
 * Two kinds of log are understood:
 *   - the app log (storage/logs/app-YYYY-MM-DD.log): one entry per line,
 *     with the context as JSON at the end of the line.
 *   - the error log of the host (cPanel, Apache, PHP): plain text lines.
 *
 * Everything that looks like a secret - tokens, passwords, private keys - and
 * everything that identifies a person - the mail addresses and the IP numbers
 * - is masked before it is printed, so the report can be pasted into a chat
 * or into a ticket.
 */

$options = getopt('', ['days::', 'hours::', 'errors::', 'path::', 'file::', 'json::', 'app-root::']);

$days = max(1, (int) ($options['days'] ?? 7));
$hours = max(0, (int) ($options['hours'] ?? 0));
$showErrors = max(1, (int) ($options['errors'] ?? 20));
$appRoot = rtrim((string) ($options['app-root'] ?? dirname(__DIR__)), '/');
$singleFile = (string) ($options['file'] ?? '');
$asJson = array_key_exists('json', $options);

$logDir = rtrim((string) ($options['path'] ?? resolveLogDir($appRoot)), '/');

/* ------------------------------------------------------------------ */
/* Where the log is                                                   */
/* ------------------------------------------------------------------ */

/**
 * The folder of the log of this installation.
 *
 * The same order as the bootstrap: config/config.php, then the .env file of
 * the installation, then the real environment. The database is never touched,
 * so the tool still runs on a host where the database is down.
 */
function resolveLogDir(string $appRoot): string
{
    $config = loadConfig($appRoot);
    $storage = (string) ($config['STORAGE_PATH'] ?? '');
    if ($storage === '') {
        $storage = $appRoot . '/storage';
    }
    return rtrim($storage, '/') . '/logs';
}

/**
 * @return array<string,string>
 */
function loadConfig(string $appRoot): array
{
    $values = [];
    $defaults = $appRoot . '/config/config.php';
    if (is_file($defaults)) {
        $loaded = require $defaults;
        if (is_array($loaded)) {
            foreach ($loaded as $key => $value) {
                if (is_scalar($value)) {
                    $values[(string) $key] = (string) $value;
                }
            }
        }
    }
    foreach ([$appRoot . '/.env', dirname($appRoot) . '/.env'] as $envFile) {
        if (!is_file($envFile) || !is_readable($envFile)) {
            continue;
        }
        foreach (readEnvFile($envFile) as $key => $value) {
            $values[$key] = $value;
        }
        break;
    }
    foreach ($values as $key => $value) {
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            $values[$key] = $env;
        }
    }
    return $values;
}

/**
 * @return array<string,string>
 */
function readEnvFile(string $path): array
{
    $out = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return $out;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        if (strlen($value) >= 2) {
            $first = $value[0];
            if (($first === '"' || $first === "'") && str_ends_with($value, $first)) {
                $value = substr($value, 1, -1);
            }
        }
        $out[$key] = $value;
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* The files                                                          */
/* ------------------------------------------------------------------ */

$files = [];
if ($singleFile !== '') {
    if (!is_file($singleFile) || !is_readable($singleFile)) {
        fwrite(STDERR, "Cannot read {$singleFile}\n");
        exit(1);
    }
    $files = [$singleFile];
} else {
    if (!is_dir($logDir)) {
        fwrite(STDERR, "No log folder at {$logDir}\n");
        fwrite(STDERR, "Give another folder with --path=DIR, or one file with --file=FILE.\n");
        exit(1);
    }
    $files = glob($logDir . '/app-*.log') ?: [];
    sort($files);
    if ($files === []) {
        fwrite(STDERR, "No log file in {$logDir}\n");
        fwrite(STDERR, "Give another folder with --path=DIR, or one file with --file=FILE.\n");
        exit(1);
    }
    // A window of hours can reach into the file of the day before, so the
    // last few files are read and the lines are kept by their time.
    $files = array_slice($files, $hours > 0 ? -max(2, (int) ceil($hours / 24) + 1) : -$days);
}

/* ------------------------------------------------------------------ */
/* The lines                                                          */
/* ------------------------------------------------------------------ */

$lines = [];
foreach ($files as $file) {
    $handle = fopen($file, 'r');
    if ($handle === false) {
        continue;
    }
    while (($raw = fgets($handle)) !== false) {
        $raw = rtrim($raw, "\r\n");
        if (trim($raw) === '') {
            continue;
        }
        if (preg_match('/^\s*#\d+\s+/', $raw) === 1) {
            // The call path belongs to the failure above it.
            if ($lines !== []) {
                [$frameFile, $frameLine] = extractWhere($raw);
                if ($frameFile !== '') {
                    $last = count($lines) - 1;
                    $lines[$last]['trace'][] = $frameFile . ($frameLine !== '' ? ':' . $frameLine : '');
                }
            }
            continue;
        }
        if (preg_match('/^Stack trace:/i', $raw) === 1) {
            continue;
        }
        $lines[] = parseLine($raw, basename($file));
    }
    fclose($handle);
}

/**
 * One line of any log, brought to the same shape.
 *
 * @return array{time:string,level:string,message:string,context:array,file:string,line:string,source:string}
 */
function parseLine(string $raw, string $source): array
{
    $entry = [
        'time'    => '',
        'level'   => 'OTHER',
        'message' => $raw,
        'context' => [],
        'file'    => '',
        'line'    => '',
        'trace'   => [],
        'source'  => $source,
    ];

    // The app log: [2026-12-04 00:24:27] ERROR: the message {"the":"context"}
    if (preg_match('/^\[([^\]]+)\]\s+([A-Z]+):\s*(.*)$/', $raw, $match) === 1) {
        $entry['time'] = trim($match[1]);
        $entry['level'] = strtoupper($match[2]);
        $entry['message'] = $match[3];
        $brace = strpos($entry['message'], '{');
        if ($brace !== false && substr($entry['message'], -1) === '}') {
            $decoded = json_decode(substr($entry['message'], $brace), true);
            if (is_array($decoded)) {
                $entry['context'] = $decoded;
                $entry['message'] = rtrim(substr($entry['message'], 0, $brace));
            }
        }
        $where = (string) ($entry['context']['file'] ?? '');
        if ($where !== '') {
            [$entry['file'], $entry['line']] = splitFileLine($where);
        }
        return $entry;
    }

    // The error log of the host: plain text.
    $entry['level'] = classifyTextLevel($raw);
    if (preg_match('/^\[([^\]]+)\]/', $raw, $match) === 1) {
        $entry['time'] = trim($match[1]);
    }
    [$entry['file'], $entry['line']] = extractWhere($raw);
    $entry['message'] = stripHostNoise($raw);
    return $entry;
}

/**
 * The level of a line of the error log of the host.
 *
 * cPanel writes the level in brackets ([error], [notice], [warn]) and the
 * other hosts write it in the text of the line ("PHP Warning:").
 */
function classifyTextLevel(string $raw): string
{
    $lower = strtolower($raw);
    if (preg_match('/\[(error|core:error)\]/', $lower) === 1) {
        return 'ERROR';
    }
    if (preg_match('/\[(warn|warning)\]/', $lower) === 1) {
        return 'WARNING';
    }
    if (preg_match('/\[(notice|info)\]/', $lower) === 1) {
        return 'NOTICE';
    }
    if (preg_match('/\[(debug)\]/', $lower) === 1) {
        return 'DEBUG';
    }
    if (str_contains($lower, 'php fatal error') || str_contains($lower, 'uncaught ')
        || str_contains($lower, 'parse error') || str_contains($lower, 'allowed memory size')
        || str_contains($lower, 'maximum execution time')) {
        return 'ERROR';
    }
    if (str_contains($lower, 'php warning')) {
        return 'WARNING';
    }
    if (str_contains($lower, 'php notice')) {
        return 'NOTICE';
    }
    if (str_contains($lower, 'php deprecated') || str_contains($lower, 'deprecated:')) {
        return 'DEPRECATED';
    }
    return 'OTHER';
}

/**
 * Take the noise of the host off a line: the time, the client, the process.
 */
function stripHostNoise(string $raw): string
{
    $text = $raw;
    // The brackets of the host: the time, the level, the client, the process.
    for ($round = 0; $round < 4; $round++) {
        if (preg_match('/^\[([^\]]*)\]\s*/', $text, $match) !== 1) {
            break;
        }
        if (!isNoiseBracket($match[1])) {
            break;
        }
        $text = substr($text, strlen($match[0]));
    }
    $text = (string) preg_replace('/\bFile: [^,]+, Line: \d+,\s*/i', '', $text);
    // The place is shown on its own, so it is taken off the message.
    $text = (string) preg_replace('/\s+in \S*\.php(:\d+| on line \d+)\s*$/i', '', $text);
    return trim($text);
}

/**
 * True when a bracket at the start of a line is the noise of the host and
 * not part of the message.
 */
function isNoiseBracket(string $content): bool
{
    $content = trim($content);
    if ($content === '') {
        return true;
    }
    $lower = strtolower($content);
    if (str_starts_with($lower, 'client ') || str_starts_with($lower, 'pid ')) {
        return true;
    }
    if (in_array($lower, ['error', 'core:error', 'notice', 'warn', 'warning', 'info', 'debug', 'crit', 'alert', 'emerg', 'trace'], true)) {
        return true;
    }
    if (preg_match('/\d{4}-\d{2}-\d{2}/', $content) === 1) {
        return true;
    }
    // Fri Dec  4 00:31:12 2026   or   Wed Oct 11 14:32:52.123456 2023
    return preg_match('/^[A-Z][a-z]{2} [A-Z][a-z]{2} +\d+ [\d:.]+ \d{4}$/', $content) === 1;
}

/**
 * The file and the line a line of the host log points at.
 *
 * @return array{0:string,1:string}
 */
function extractWhere(string $raw): array
{
    if (preg_match('/in (\S+\.php) on line (\d+)/i', $raw, $match) === 1) {
        return [shortPath($match[1]), $match[2]];
    }
    if (preg_match('/File: (\S+\.php), Line: (\d+)/i', $raw, $match) === 1) {
        return [shortPath($match[1]), $match[2]];
    }
    if (preg_match('/in (\S+\.php):(\d+)/i', $raw, $match) === 1) {
        return [shortPath($match[1]), $match[2]];
    }
    if (preg_match('/#\d+ (\S+\.php)\((\d+)\)/', $raw, $match) === 1) {
        return [shortPath($match[1]), $match[2]];
    }
    return ['', ''];
}

/**
 * A path without the home directory of the host: only the last two parts of
 * the path are kept, they are enough to find the file and they do not tell
 * anybody where the account lives.
 */
function shortPath(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $parts = explode('/', $path);
    $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    if (count($parts) <= 2) {
        return implode('/', $parts);
    }
    return implode('/', array_slice($parts, -2));
}

/**
 * @return array{0:string,1:string}
 */
function splitFileLine(string $where): array
{
    if (preg_match('/^(.*):(\d+)$/', $where, $match) === 1) {
        return [$match[1], $match[2]];
    }
    return [$where, ''];
}

/* ------------------------------------------------------------------ */
/* The window                                                         */
/* ------------------------------------------------------------------ */

// The window of hours: the lines that are older are left out. A line whose
// time cannot be read is kept, because a failure is never hidden by a
// missing timestamp.
$windowStart = 0;
if ($hours > 0) {
    $windowStart = time() - ($hours * 3600);
    $kept = [];
    foreach ($lines as $line) {
        $stamp = $line['time'] !== '' ? strtotime((string) $line['time']) : false;
        if ($stamp === false || $stamp >= $windowStart) {
            $kept[] = $line;
        }
    }
    $lines = $kept;
}

/* ------------------------------------------------------------------ */
/* The redaction                                                      */
/* ------------------------------------------------------------------ */

/**
 * Take the secrets and the personal data out of a line, so that the report
 * can be shared.
 */
function redact(string $text): string
{
    $patterns = [
        '/("(?:password|passwd|secret|token|access_token|refresh_token|api_key|private_key|authorization)"\s*:\s*")[^"]*(")/i' => '$1***$2',
        '/((?:password|passwd|secret|token|access_token|refresh_token|api_key|private_key|authorization)\s*[=:]\s*)([^\s,}\]]+)/i' => '$1***',
        '/Bearer\s+[A-Za-z0-9._\-]{12,}/' => 'Bearer ***',
        '/\beyJ[A-Za-z0-9._\-]{20,}\b/' => '***',
        '/([A-Za-z0-9._\-]{4,})\.[A-Za-z0-9._\-]{4,}\.[A-Za-z0-9._\-]{10,}/' => '***',
        '/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/' => '***@$1',
        '/\b\d{1,3}(?:\.\d{1,3}){3}\b/' => 'IP',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $text = (string) preg_replace($pattern, $replacement, $text);
    }
    return $text;
}

/* ------------------------------------------------------------------ */
/* The groups                                                         */
/* ------------------------------------------------------------------ */

/**
 * The key of a group: the message without the numbers and the values that
 * change, so that the same failure counts as one problem.
 *
 * The error of the context is part of the key, because two different
 * database errors behind the same "Fatal error" are two different problems
 * and have to be told apart.
 */
function groupKey(array $line): string
{
    $key = (string) $line['message'];
    foreach (['error', 'reason', 'cause'] as $field) {
        if (isset($line['context'][$field]) && is_string($line['context'][$field])) {
            $key .= ' - ' . $line['context'][$field];
            break;
        }
    }
    $key = (string) preg_replace('#/[\w\-./]+/([\w\-./]+\.php)#', '$1', $key);
    $key = (string) preg_replace('/\b\d{2,}\b/', 'N', $key);
    $key = (string) preg_replace('/\b[0-9a-f]{8,}\b/i', 'X', $key);
    $key = (string) preg_replace('/\s+/', ' ', $key);
    $key = trim($key);
    if ((string) $line['file'] !== '') {
        $key .= ' @ ' . $line['file'] . ((string) $line['line'] !== '' ? ':' . $line['line'] : '');
    }
    return $key;
}

/**
 * What a failure means and what to do about it.
 */
function hintFor(string $haystack): string
{
    $needles = [
        'Unknown column'            => 'The database is behind the code: a column is missing. Run scripts/install.php.',
        'Base table or view not found' => 'A table of the schema is missing. Run scripts/install.php.',
        'no such table'              => 'A table of the schema is missing. Run scripts/install.php.',
        'SQLSTATE'                  => 'The database refused a statement.',
        'Duplicate entry'           => 'A unique index refused a second row.',
        'Deadlock'                  => 'Two requests waited for each other.',
        'Fatal error'               => 'The request ended in a fatal error.',
        'Uncaught'                  => 'An exception was not handled.',
        'Parse error'               => 'The file has a syntax error; it was never loaded.',
        'Permission denied'         => 'The storage is not writable, or a file cannot be read.',
        'Failed to open stream'     => 'A file could not be opened; check the rights of the storage.',
        'Allowed memory size'       => 'The memory limit of the host was reached.',
        'memory exhausted'          => 'The memory limit of the host was reached.',
        'Maximum execution'         => 'The request took longer than the limit of the host.',
        'Undefined array key'       => 'A key the code expects was missing from the input.',
        'Undefined variable'        => 'A variable was used before it was set.',
        'Undefined index'           => 'A key the code expects was missing from the input.',
        'Call to undefined method'  => 'The code calls a method that does not exist.',
        'Call to undefined function' => 'The code calls a function that does not exist.',
        'Too few arguments'         => 'A function was called with too few arguments.',
        'TypeError'                 => 'A value of the wrong type was passed.',
        'Deprecated'                => 'The code uses something PHP will remove; it still works today.',
        'headers already sent'      => 'Something was printed before the headers; a stray echo is above the code.',
        'Cannot modify header'      => 'Something was printed before the headers; a stray echo is above the code.',
        'cURL error 6'              => 'The name of the host could not be resolved (DNS).',
        'cURL error 28'             => 'The request to the other server timed out.',
        'cURL error 60'             => 'The certificate of the other server could not be verified.',
        'certificate verify failed' => 'The certificate of the other server could not be verified.',
        'Token expired'             => 'A push token was refused.',
        'TOKEN_GONE'                => 'A push token is gone and has to be removed.',
        'unable to queue'           => 'The queue of the push could not be written.',
        'Unable to queue'           => 'The queue of the push could not be written.',
        'session_start'             => 'The session could not be started; check the rights of the storage.',
        'Maximum function nesting'  => 'The code called itself too deeply.',
        'mysqli'                    => 'The database refused the connection or the query.',
    ];
    foreach ($needles as $needle => $why) {
        if (stripos($haystack, $needle) !== false) {
            return $why;
        }
    }
    return '';
}

/* ------------------------------------------------------------------ */
/* The report                                                         */
/* ------------------------------------------------------------------ */

$counts = ['ERROR' => 0, 'WARNING' => 0, 'NOTICE' => 0, 'DEPRECATED' => 0, 'INFO' => 0, 'DEBUG' => 0, 'OTHER' => 0];
$groups = [];
$byDay = [];

foreach ($lines as $line) {
    $level = strtoupper((string) $line['level']);
    if (!array_key_exists($level, $counts)) {
        $level = 'OTHER';
    }
    $counts[$level]++;
    $day = substr((string) $line['time'], 0, 10);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
        // The log of the host writes the date in its own way.
        $stamp = $line['time'] !== '' ? strtotime((string) $line['time']) : false;
        $day = $stamp !== false ? date('Y-m-d', $stamp) : '';
    }
    if ($day !== '') {
        $byDay[$day][$level] = ($byDay[$day][$level] ?? 0) + 1;
    }

    if ($level !== 'ERROR' && $level !== 'WARNING') {
        continue;
    }

    $key = groupKey($line);
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'count'  => 0,
            'level'  => $level,
            'first'  => $line['time'],
            'last'   => $line['time'],
            'sample' => $line,
            'why'    => '',
        ];
    }
    $groups[$key]['count']++;
    $groups[$key]['last'] = $line['time'];

    $haystack = (string) $line['message'];
    foreach (['error', 'reason', 'cause'] as $field) {
        if (isset($line['context'][$field]) && is_string($line['context'][$field])) {
            $haystack .= ' ' . $line['context'][$field];
        }
    }
    if ($groups[$key]['why'] === '') {
        $groups[$key]['why'] = hintFor($haystack);
    }
}

uasort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

$total = count($lines);
$errors = array_values(array_filter($lines, static fn (array $line): bool => strtoupper((string) $line['level']) === 'ERROR'));
$warnings = array_values(array_filter($lines, static fn (array $line): bool => strtoupper((string) $line['level']) === 'WARNING'));

if ($asJson) {
    $out = [
        'source'  => $singleFile !== '' ? $singleFile : $logDir,
        'files'   => count($files),
        'lines'   => $total,
        'counts'  => $counts,
        'by_day'  => $byDay,
        'groups'  => [],
        'errors'  => [],
        'warnings' => [],
    ];
    foreach ($groups as $key => $group) {
        $out['groups'][] = [
            'count'  => $group['count'],
            'level'  => $group['level'],
            'first'  => $group['first'],
            'last'   => $group['last'],
            'key'    => redact((string) $key),
            'why'    => $group['why'],
            'file'   => (string) $group['sample']['file'],
            'line'   => (string) $group['sample']['line'],
        ];
    }
    foreach (array_slice($errors, -$showErrors) as $line) {
        $out['errors'][] = [
            'time'    => $line['time'],
            'level'   => $line['level'],
            'message' => redact((string) $line['message']),
            'context' => json_decode((string) redact((string) json_encode($line['context'], JSON_UNESCAPED_SLASHES)), true),
        ];
    }
    foreach ($warnings as $line) {
        $out['warnings'][] = [
            'time'    => $line['time'],
            'message' => redact((string) $line['message']),
        ];
    }
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo "JiSo log review\n";
echo str_repeat('=', 60) . "\n";
echo 'Source : ' . ($singleFile !== '' ? $singleFile : $logDir) . "\n";
echo 'Files  : ' . count($files) . ($singleFile !== '' ? '' : ($hours > 0 ? '' : ' (the last ' . $days . ' day' . ($days === 1 ? '' : 's') . ')')) . "\n";
if ($hours > 0) {
    echo 'Window : the last ' . $hours . ' hours, from ' . date('Y-m-d H:i:s', $windowStart) . ' to ' . date('Y-m-d H:i:s') . ' (' . date_default_timezone_get() . ")\n";
}
echo 'Lines  : ' . $total
    . '   errors: ' . $counts['ERROR']
    . '   warnings: ' . $counts['WARNING']
    . '   notices: ' . $counts['NOTICE']
    . '   deprecated: ' . $counts['DEPRECATED']
    . '   info: ' . $counts['INFO'] . "\n\n";

if ($total === 0) {
    echo "Nothing in the log.\n";
    exit(0);
}

if ($byDay !== []) {
    echo "--- By day ---\n";
    foreach ($byDay as $day => $levels) {
        $parts = [];
        foreach ($levels as $level => $count) {
            $parts[] = $level . ' ' . $count;
        }
        echo '  ' . $day . '   ' . implode('   ', $parts) . "\n";
    }
    echo "\n";
}

if ($groups === []) {
    echo "No error and no warning in the period.\n";
    exit(0);
}

echo "--- What needs a human ---\n";
$shown = 0;
foreach ($groups as $key => $group) {
    if ($shown >= 15) {
        echo '  ... and ' . (count($groups) - $shown) . " more kinds of failure\n";
        break;
    }
    $shown++;
    echo '  ' . $group['count'] . 'x  ' . redact((string) $key) . "\n";
    echo '        first: ' . $group['first'] . '   last: ' . $group['last'] . "\n";
    if ($group['why'] !== '') {
        echo '        ' . $group['why'] . "\n";
    }
    $context = (array) $group['sample']['context'];
    if (isset($context['path'])) {
        echo '        path: ' . redact((string) $context['path']) . "\n";
    }
    $trace = (array) ($group['sample']['trace'] ?? []);
    if ($trace !== []) {
        echo '        call path: ' . implode(' -> ', array_slice($trace, 0, 4)) . "\n";
    }
}

if ($groups !== []) {
    $topKey = '';
    $top = null;
    foreach ($groups as $candidateKey => $candidate) {
        $topKey = $candidateKey;
        $top = $candidate;
        break;
    }
    echo "\n--- Start here ---\n";
    echo '  The most frequent failure is "' . redact((string) $topKey) . '" (' . (int) $top['count'] . ' times).' . "\n";
    if ($top['why'] !== '') {
        echo '  ' . $top['why'] . "\n";
    }
    $where = (string) $top['sample']['file'];
    if ($where !== '') {
        echo '  Where: ' . $where . ((string) $top['sample']['line'] !== '' ? ':' . $top['sample']['line'] : '') . "\n";
    }
    $trace = (array) ($top['sample']['trace'] ?? []);
    if ($trace !== []) {
        echo '  Call path: ' . implode(' -> ', array_slice($trace, 0, 4)) . "\n";
    }
}

echo "\n--- The last {$showErrors} errors in full ---\n";
foreach (array_slice($errors, -$showErrors) as $line) {
    echo '  [' . $line['time'] . '] ' . redact((string) $line['message']);
    if ($line['context'] !== []) {
        echo ' ' . redact((string) json_encode($line['context'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    echo "\n";
}

echo "\n--- The warnings, grouped ---\n";
if ($warnings === []) {
    echo "  none\n";
} else {
    $warningGroups = [];
    foreach ($warnings as $line) {
        $key = groupKey($line);
        $warningGroups[$key] = ($warningGroups[$key] ?? 0) + 1;
    }
    arsort($warningGroups);
    foreach (array_slice($warningGroups, 0, 10, true) as $key => $count) {
        echo '  ' . $count . 'x  ' . redact((string) $key) . "\n";
    }
}

$noises = array_values(array_filter($lines, static fn (array $line): bool => in_array(strtoupper((string) $line['level']), ['NOTICE', 'DEPRECATED'], true)));
if ($noises !== []) {
    echo "\n--- The notices and the deprecations, grouped ---\n";
    $noiseGroups = [];
    foreach ($noises as $line) {
        $key = groupKey($line);
        $noiseGroups[$key] = ($noiseGroups[$key] ?? 0) + 1;
    }
    arsort($noiseGroups);
    foreach (array_slice($noiseGroups, 0, 8, true) as $key => $count) {
        echo '  ' . $count . 'x  ' . redact((string) $key) . "\n";
    }
    echo "  They do not break a request, but they are the noise that hides a\n";
    echo "  real failure.\n";
}

echo "\n";
echo "Nothing in this report is a secret: the tokens, the passwords and the\n";
echo "private keys are replaced, and the mail addresses and the IP numbers\n";
echo "are masked before they are printed.\n";
