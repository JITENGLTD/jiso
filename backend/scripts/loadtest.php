<?php
declare(strict_types=1);

/**
 * Load test for the polling and messaging endpoints.
 *
 * Simulates N concurrent clients against a running server and reports the
 * throughput, the latency distribution and the error rate. The numbers in
 * docs/DEPLOYMENT.md were produced with this script.
 *
 * Usage:
 *   php scripts/loadtest.php --url=http://127.0.0.1:8080 --clients=50 \
 *        --requests=200 --token=... [--endpoint=chat] [--duration=30]
 *
 * Endpoints
 *   poll   GET  /api/v1/conversations/1/messages?since_id=0   (the hot path)
 *   send   POST /api/v1/conversations/1/messages
 *   list   GET  /api/v1/conversations
 */

$options = getopt('', [
    'url::', 'clients::', 'requests::', 'token::', 'tokens::',
    'endpoint::', 'duration::', 'conversation::', 'help',
]);

if (isset($options['help'])) {
    echo <<<TXT
    Load test

      --url=       base URL of the running server (default http://127.0.0.1:8080)
      --clients=   number of concurrent clients (default 25)
      --requests=  requests per client (default 40)
      --token=     bearer token to use (a read-only token is enough for "poll")
      --tokens=    a file with one bearer token per line, one per client
      --endpoint=  poll | send | list            (default poll)
      --duration=  seconds to keep running, overrides --requests
      --conversation= the conversation id used by the poll and send endpoints

    TXT;
    exit(0);
}

$baseUrl = rtrim((string) ($options['url'] ?? 'http://127.0.0.1:8080'), '/');
$clients = max(1, (int) ($options['clients'] ?? 25));
$requestsPerClient = max(1, (int) ($options['requests'] ?? 40));
$token = (string) ($options['token'] ?? '');
$endpoint = (string) ($options['endpoint'] ?? 'poll');

// One token per client: real deployments have one account per person, and the
// rate limiter is applied per account.
$tokens = [$token];
$tokenFile = (string) ($options['tokens'] ?? '');
if ($tokenFile !== '' && is_file($tokenFile)) {
    $lines = array_values(array_filter(array_map('trim', (array) file($tokenFile, FILE_IGNORE_NEW_LINES))));
    if ($lines !== []) {
        $tokens = $lines;
    }
}
$duration = isset($options['duration']) ? (int) $options['duration'] : 0;
$conversationId = (int) ($options['conversation'] ?? 1);

if ($token === '' && getenv('LOADTEST_TOKEN') !== false) {
    $token = (string) getenv('LOADTEST_TOKEN');
}

echo "=== Load test ===\n";
echo "Target     : {$baseUrl}\n";
echo "Endpoint   : {$endpoint}\n";
echo "Clients    : {$clients} concurrent\n";
echo "Identities : " . count($tokens) . " account(s)\n";
echo "Per client : " . ($duration > 0 ? "{$duration}s" : "{$requestsPerClient} requests") . "\n";
echo str_repeat('-', 60) . "\n";

/** Build one request for a client. */
function makeRequest(string $baseUrl, string $endpoint, string $token, int $clientIndex, int $sequence, int $conversationId): array
{
    $headers = ['Accept: application/json'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }


    switch ($endpoint) {
        case 'send':
            return [
                'url' => $baseUrl . '/api/v1/conversations/' . $conversationId . '/messages',
                'post' => json_encode(['type' => 'text', 'body' => 'load test message ' . $clientIndex . '-' . $sequence]),
                'headers' => array_merge($headers, ['Content-Type: application/json']),
            ];
        case 'list':
            return ['url' => $baseUrl . '/api/v1/conversations?limit=25', 'headers' => $headers];
        default:
            return ['url' => $baseUrl . '/api/v1/conversations/' . $conversationId . '/messages?since_id=0&limit=50', 'headers' => $headers];
    }
}

$multi = curl_multi_init();
$handles = [];
$stats = [
    'sent' => 0,
    'ok' => 0,
    'limited' => 0,
    'errors' => 0,
    'statuses' => [],
    'bytes' => 0,
    'latencies' => [],
];

$start = microtime(true);
$deadline = $duration > 0 ? $start + $duration : null;
$sequence = 0;

// Prime the pool.
for ($i = 0; $i < $clients; $i++) {
    $spec = makeRequest($baseUrl, $endpoint, $tokens[$i % count($tokens)], $i, $sequence, $conversationId);
    $ch = curl_init($spec['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $spec['headers'],
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if (isset($spec['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $spec['post']);
    }
    curl_multi_add_handle($multi, $ch);
    $handles[(int) $ch] = ['handle' => $ch, 'client' => $i, 't0' => microtime(true)];
    $stats['sent']++;
    $sequence++;
}

$running = null;
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.05);

    while (($info = curl_multi_info_read($multi)) !== false) {
        $handle = $info['handle'];
        $meta = $handles[(int) $handle];
        $latency = (microtime(true) - $meta['t0']) * 1000;
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $body = (string) curl_multi_getcontent($handle);
        $size = strlen($body);

        $stats['latencies'][] = $latency;
        $stats['bytes'] += $size;
        $stats['statuses'][$status] = ($stats['statuses'][$status] ?? 0) + 1;
        if ($status >= 200 && $status < 400) {
            $stats['ok']++;
        } elseif ($status === 429) {
            // The rate limiter did its job - that is a throttle, not a fault.
            $stats['limited']++;
        } else {
            $stats['errors']++;
        }

        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
        unset($handles[(int) $handle]);

        // Refill the slot.
        if ($deadline === null && count($handles) < $clients) {
            $completed = $stats['sent'] - $clients;
            if ($completed >= $requestsPerClient * $clients) {
                continue;
            }
        }
        if ($deadline !== null && microtime(true) >= $deadline) {
            continue;
        }
        if ($deadline === null) {
            $done = $stats['sent'] - $clients;
            if ($done >= $requestsPerClient * $clients) {
                continue;
            }
        }

        $spec = makeRequest($baseUrl, $endpoint, $tokens[$meta['client'] % count($tokens)], $meta['client'], $sequence, $conversationId);
        $ch = curl_init($spec['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $spec['headers'],
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        if (isset($spec['post'])) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $spec['post']);
        }
        curl_multi_add_handle($multi, $ch);
        $handles[(int) $ch] = ['handle' => $ch, 'client' => $meta['client'], 't0' => microtime(true)];
        $stats['sent']++;
        $sequence++;
    }

    if ($deadline === null && $stats['sent'] >= $requestsPerClient * $clients && $handles === []) {
        break;
    }
} while (true);

$elapsed = microtime(true) - $start;

curl_multi_close($multi);

sort($stats['latencies']);
$count = count($stats['latencies']);
$percentile = static function (float $p) use ($stats, $count): float {
    if ($count === 0) {
        return 0.0;
    }
    $index = (int) floor($p * ($count - 1));
    return round($stats['latencies'][$index], 1);
};

$avg = $count > 0 ? round(array_sum($stats['latencies']) / $count, 1) : 0.0;

echo "Duration        : " . round($elapsed, 2) . " s\n";
echo "Requests        : {$stats['sent']}\n";
echo "Successful      : {$stats['ok']}\n";
echo "Rate limited    : {$stats['limited']} (HTTP 429)\n";
echo "Errors          : {$stats['errors']}\n";
echo "Throughput      : " . round($stats['sent'] / max(0.001, $elapsed), 1) . " req/s\n";
echo "Avg latency     : {$avg} ms\n";
echo 'p50 / p95 / p99 : ' . $percentile(0.5) . ' / ' . $percentile(0.95) . ' / ' . $percentile(0.99) . " ms\n";
echo 'Avg response    : ' . round($stats['bytes'] / max(1, $stats['sent']), 0) . " bytes\n";
echo "Total transfer  : " . round($stats['bytes'] / 1024, 1) . " KB\n";
echo "Status codes    : ";
$parts = [];
foreach ($stats['statuses'] as $status => $count) {
    $parts[] = $status . '×' . $count;
}
echo implode(', ', $parts) . "\n";

$errorRate = $stats['sent'] > 0 ? ($stats['errors'] / $stats['sent']) * 100 : 0;
$limitedRate = $stats['sent'] > 0 ? ($stats['limited'] / $stats['sent']) * 100 : 0;
echo str_repeat('-', 60) . "\n";
if ($errorRate > 1.0) {
    echo "RESULT          : FAIL - " . round($errorRate, 1) . "% errors\n";
    exit(1);
}
echo "RESULT          : PASS - " . round($errorRate, 2) . "% errors, "
    . round($limitedRate, 1) . "% rate limited, "
    . round($stats['sent'] / max(0.001, $elapsed), 1) . " req/s\n";
