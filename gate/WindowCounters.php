<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\Behavior\CounterStore;

/** Sliding-window counting for core's BrowsingMonitor; subclasses only store one visitor's data. */
abstract class WindowCounters implements CounterStore
{
    /** Hard cap on timestamps kept per bucket (above every core threshold). */
    private const MAX_PER_BUCKET = 256;

    public function hit(string $ip, string $bucket, int $windowSeconds, int $now): int
    {
        return $this->mutate($ip, $now, function (array $data) use ($bucket, $windowSeconds, $now): array {
            $hits = array_values(array_filter((array) ($data['h'][$bucket] ?? []), static fn ($t): bool => is_int($t) && $t > $now - $windowSeconds));
            $hits[] = $now;
            $data['h'][$bucket] = array_slice($hits, -self::MAX_PER_BUCKET);

            return [$data, count($hits)];
        });
    }

    public function count(string $ip, string $bucket, int $windowSeconds, int $now): int
    {
        return $this->mutate($ip, $now, static fn (array $data): array => [$data, count(array_filter((array) ($data['h'][$bucket] ?? []), static fn ($t): bool => is_int($t) && $t > $now - $windowSeconds))]);
    }

    public function distinct(string $ip, string $bucket, string $value, int $windowSeconds, int $now): int
    {
        return $this->mutate($ip, $now, function (array $data) use ($bucket, $value, $windowSeconds, $now): array {
            $values = array_filter((array) ($data['d'][$bucket] ?? []), static fn ($t): bool => is_int($t) && $t > $now - $windowSeconds);
            $values[$value] = $now;
            $data['d'][$bucket] = array_slice($values, -self::MAX_PER_BUCKET, null, true);

            return [$data, count($values)];
        });
    }

    /** Delete counters untouched for longer than $maxAgeSeconds. */
    abstract public function prune(int $now, int $maxAgeSeconds = 3600): int;

    /**
     * Read, change and store one visitor's data under a lock. Returns 0 when it cannot be stored.
     *
     * @param  callable(array<string, mixed>): array{0: array<string, mixed>, 1: int}  $change
     */
    abstract protected function mutate(string $ip, int $now, callable $change): int;
}
