<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\State\StateStore;

/**
 * Addresses whose behavior added up to a likely bot: they get a captcha until the mark expires.
 * Kept on this site only, on every plan. Bounded, and expired marks are dropped on every write.
 */
final class Suspects
{
    public const TTL = 3600;

    private const MAX = 2000;

    private const KEY = 'siteinel.suspects';

    public function __construct(private StateStore $state) {}

    public function mark(string $ip, int $now): void
    {
        Config::withLock('suspects', function () use ($ip, $now): void {
            $marks = array_filter($this->all(), static fn (int $until): bool => $until > $now);
            $key = AddressKey::of($ip);
            unset($marks[$key]);
            $marks[$key] = $now + self::TTL;
            $this->state->set(self::KEY, array_slice($marks, -self::MAX, null, true));
        });
    }

    public function has(string $ip, int $now): bool
    {
        return ($this->all()[AddressKey::of($ip)] ?? 0) > $now;
    }

    /** Take the mark off an address, unless it got it after that moment. */
    public function reset(string $ip, int $at): void
    {
        Config::withLock('suspects', function () use ($ip, $at): void {
            $marks = $this->all();
            $key = AddressKey::of($ip);
            if (isset($marks[$key]) && $at + FailedCaptchas::CLOCK_SKEW >= $marks[$key] - self::TTL) {
                unset($marks[$key]);
                $this->state->set(self::KEY, $marks);
            }
        });
    }

    /** @return array<string, int> */
    private function all(): array
    {
        $marks = $this->state->get(self::KEY, []);

        /** @var array<string, int> */
        return is_array($marks) ? array_filter($marks, 'is_int') : [];
    }
}
