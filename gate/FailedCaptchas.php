<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\State\StateStore;

/**
 * Five wrong captchas within a day, with none passed in between, close the site to an address for a
 * day. On this site only, on every plan. The Siteinel team can end it sooner, when it is a person who is
 * bad at captchas. Bounded, and what is over is dropped on every write.
 */
final class FailedCaptchas
{
    /** Visitors one connection address may claim to speak for. The oldest go first. */
    private const MAX_CLAIMS = 200;

    public const LIMIT = 5;

    public const WINDOW = 86400;

    public const BLOCK = 86400;

    /** Seconds the clocks of the App and this site may differ. */
    public const CLOCK_SKEW = 300;

    private const MAX = 2000;

    private const KEY = 'siteinel.failed_captchas';

    public function __construct(private StateStore $state) {}

    /** @return int|null Until when the address is blocked, when this was one wrong answer too many. */
    public function failed(string $ip, int $now, ?string $claimed = null): ?int
    {
        $until = null;
        Config::withLock('captchas', function () use ($ip, $now, $claimed, &$until): void {
            $all = array_filter($this->all(), static fn (array $entry): bool => $entry['until'] > $now || max([0, ...$entry['failed']]) > $now - self::WINDOW);
            $key = self::key($ip, $claimed);
            if (($all[$key]['until'] ?? 0) > $now) {
                $until = $all[$key]['until']; // Blocked while this request was on its way.

                return;
            }
            $failed = array_filter($all[$key]['failed'] ?? [], static fn (int $at): bool => $at > $now - self::WINDOW);
            $failed[] = $now;
            $until = count($failed) >= self::LIMIT ? $now + self::BLOCK : null;
            unset($all[$key]);
            // Blocked: the count starts again after it.
            $all[$key] = ['failed' => $until === null ? array_values($failed) : [], 'until' => $until ?? 0];
            // A sender that makes up a new address each time must not push everybody else's count out.
            $claims = $claimed === null ? [] : self::claims($all, $ip);
            $all = array_diff_key($all, array_flip(array_slice($claims, 0, max(0, count($claims) - self::MAX_CLAIMS))));
            $this->state->set(self::KEY, array_slice($all, -self::MAX, null, true));
        });

        return $until;
    }

    /** A captcha was passed: start counting again. */
    public function passed(string $ip, ?string $claimed = null): void
    {
        $key = self::key($ip, $claimed);
        if (isset($this->all()[$key])) {
            $this->forget($key);
        }
    }

    /** Until when the address is blocked, or null. */
    public function blockedUntil(string $ip, int $now, ?string $claimed = null): ?int
    {
        $until = $this->all()[self::key($ip, $claimed)]['until'] ?? 0;

        return $until > $now ? $until : null;
    }

    /**
     * Start over for an address, and for those it claimed to speak for: forget its wrong answers up to a moment, and the block that began by then.
     * What came later stays, so an order that arrives late, or twice, does no harm.
     */
    public function reset(string $ip, int $at): void
    {
        $at += self::CLOCK_SKEW;
        Config::withLock('captchas', function () use ($ip, $at): void {
            $all = $this->all();
            foreach ([AddressKey::of($ip), ...self::claims($all, $ip)] as $key) {
                if (! isset($all[$key])) {
                    continue;
                }
                $failed = array_values(array_filter($all[$key]['failed'], static fn (int $time): bool => $time > $at));
                $until = $all[$key]['until'] - self::BLOCK > $at ? $all[$key]['until'] : 0;
                if ($failed === [] && $until === 0) {
                    unset($all[$key]);
                } else {
                    $all[$key] = ['failed' => $failed, 'until' => $until];
                }
            }
            $this->state->set(self::KEY, $all);
        });
    }

    private function forget(string $key): void
    {
        Config::withLock('captchas', function () use ($key): void {
            $all = $this->all();
            unset($all[$key]);
            $this->state->set(self::KEY, $all);
        });
    }

    /** An address claimed through an unknown proxy has a count of its own, which no other sender can touch. */
    private static function key(string $ip, ?string $claimed): string
    {
        return AddressKey::of($ip).($claimed === null ? '' : '|'.AddressKey::of($claimed));
    }

    /**
     * @param  array<string, mixed>  $all
     * @return list<string> Keys of what this address claimed, the oldest first.
     */
    private static function claims(array $all, string $ip): array
    {
        return array_values(array_filter(array_map('strval', array_keys($all)), static fn (string $key): bool => str_starts_with($key, AddressKey::of($ip).'|')));
    }

    /** @return array<string, array{failed: list<int>, until: int}> */
    private function all(): array
    {
        $entries = [];
        foreach ((array) $this->state->get(self::KEY, []) as $key => $entry) {
            if (is_array($entry)) {
                $entries[(string) $key] = ['failed' => array_values(array_filter((array) ($entry['failed'] ?? []), 'is_int')), 'until' => (int) ($entry['until'] ?? 0)];
            }
        }

        return $entries;
    }
}
