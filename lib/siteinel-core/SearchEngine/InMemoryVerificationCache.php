<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\SearchEngine;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\Clock\Clock;
use Siteinel\WP\Core\Clock\SystemClock;

final class InMemoryVerificationCache implements VerificationCache
{
    /** @var array<string, array{verified: bool, expires: int}> */
    private array $results = [];

    private Clock $clock;

    public function __construct(?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock;
    }

    public function get(string $ip): ?bool
    {
        $entry = $this->results[$ip] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['expires'] <= $this->clock->now()) {
            unset($this->results[$ip]);

            return null;
        }

        return $entry['verified'];
    }

    public function put(string $ip, bool $verified, int $ttlSeconds): void
    {
        $now = $this->clock->now();
        $this->results = array_filter($this->results, static fn (array $e): bool => $e['expires'] > $now);
        $this->results[$ip] = ['verified' => $verified, 'expires' => $now + $ttlSeconds];
    }
}
