<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Fixed-window rate limiter backed by the cache layer.
 *
 * Buckets are declared in config/rate_limits.php so limits are configurable
 * per deployment without touching code.
 */
final class RateLimiter
{
    /** @var array<string,array{limit:int,window:int}> */
    private static array $buckets = [];

    public static function configure(array $buckets): void
    {
        self::$buckets = $buckets;
    }

    /**
     * The limits of one bucket.
     *
     * config/rate_limits.php stores them as [limit, window]; an associative
     * array is accepted as well.
     */
    public static function bucket(string $name): array
    {
        $raw = self::$buckets[$name] ?? [60, 60];
        if (isset($raw['limit'])) {
            return ['limit' => (int) $raw['limit'], 'window' => (int) ($raw['window'] ?? 60)];
        }
        return ['limit' => (int) ($raw[0] ?? 60), 'window' => (int) ($raw[1] ?? 60)];
    }

    /**
     * Register a hit. Returns false when the caller exceeded the limit.
     *
     * @param string $identity usually the IP or the user id
     */
    public static function hit(string $bucket, string $identity, ?int $limit = null, ?int $window = null): bool
    {
        $config = self::bucket($bucket);
        $limit = $limit ?? (int) $config['limit'];
        $window = $window ?? (int) $config['window'];
        if ($limit <= 0) {
            return true; // limit disabled
        }

        $key = self::key($bucket, $identity, $window);
        $counter = Cache::get($key, 0);
        if (!is_int($counter)) {
            $counter = 0;
        }
        $counter++;
        Cache::set($key, $counter, $window + 5);
        return $counter <= $limit;
    }

    /** Check without incrementing (used for reporting remaining quota). */
    public static function allowed(string $bucket, string $identity, ?int $limit = null, ?int $window = null): bool
    {
        $config = self::bucket($bucket);
        $limit = $limit ?? (int) $config['limit'];
        $window = $window ?? (int) $config['window'];
        if ($limit <= 0) {
            return true;
        }
        $counter = Cache::get(self::key($bucket, $identity, $window), 0);
        return is_int($counter) ? $counter < $limit : true;
    }

    public static function remaining(string $bucket, string $identity, ?int $limit = null, ?int $window = null): int
    {
        $config = self::bucket($bucket);
        $limit = $limit ?? (int) $config['limit'];
        $window = $window ?? (int) $config['window'];
        $counter = Cache::get(self::key($bucket, $identity, $window), 0);
        return max(0, $limit - (is_int($counter) ? $counter : 0));
    }

    public static function clear(string $bucket, string $identity): void
    {
        $config = self::bucket($bucket);
        Cache::forget(self::key($bucket, $identity, (int) $config['window']));
    }

    private static function key(string $bucket, string $identity, int $window): string
    {
        $slot = (int) floor(time() / max(1, $window));
        return 'rl:' . $bucket . ':' . sha1($identity) . ':' . $slot;
    }
}
