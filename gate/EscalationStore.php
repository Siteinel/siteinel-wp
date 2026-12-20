<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\Behavior\Event;
use Siteinel\WP\Core\State\StateStore;
use Siteinel\WP\Core\Support\Utf8;

/**
 * Guardian/Sentinel behavior escalation state, shared by the gate (pre-WordPress) and the
 * WordPress side that calls the App after the response is sent:
 *
 * - pending: unlisted IPs whose behavior looked suspicious, with their signals, waiting for
 *   POST /ip-check;
 * - verdicts: the App's answer per IP (level, action) until its ttl expires;
 * - local challenges: the App could not be reached, so the IP gets L0 on its next request.
 *
 * Bounded: at most MAX_PENDING pending IPs and MAX_VERDICTS verdicts; expired entries are dropped.
 */
final class EscalationStore
{
    public const MAX_PENDING = 200;

    public const MAX_VERDICTS = 2000;

    public const LOCAL_CHALLENGE_TTL = 3600;

    private const KEY = 'siteinel.escalation';

    public function __construct(private StateStore $state) {}

    /**
     * Queue an IP for the escalation check unless it already has an answer.
     *
     * @param  list<Event>  $events  Suspicious events for this IP.
     */
    public function queue(string $ip, string $userAgent, array $events, int $now): void
    {
        if ($events === [] || $this->verdict($ip, $now) !== null) {
            return;
        }
        $this->mutate($now, function (array $data) use ($ip, $userAgent, $events, $now): array {
            if (isset($data['verdicts'][$ip])) {
                return $data; // Answered while this request waited for the lock.
            }
            $known = isset($data['pending'][$ip]);
            if (! $known && count($data['pending']) >= self::MAX_PENDING) {
                return $data; // Full: keep the IPs already waiting (they are checked first).
            }
            $signals = $data['pending'][$ip]['signals'] ?? [];
            foreach ($events as $event) {
                $signals[] = array_filter(['type' => $event->type->value, 'count' => $event->meta['count'] ?? $event->meta['distinct_paths'] ?? null, 'window_s' => $event->meta['window_s'] ?? null], static fn ($v): bool => $v !== null);
            }
            $data['pending'][$ip] = ['user_agent' => Utf8::clean($userAgent, 512), 'signals' => array_slice($signals, -20), 'at' => $known ? (int) $data['pending'][$ip]['at'] : $now, 'seen' => $now];

            return $data;
        });
    }

    /**
     * Oldest pending IPs first.
     *
     * @return array<string, array{user_agent: string, signals: list<array<string, mixed>>, at: int}>
     */
    public function pending(int $now, int $limit): array
    {
        /** @var array<string, array{user_agent: string, signals: list<array<string, mixed>>, at: int}> */
        return array_slice($this->data($now)['pending'], 0, $limit, true);
    }

    /** Record the App's answer and take the IP off the queue. */
    public function setVerdict(string $ip, string $level, string $action, int $ttl, int $now): void
    {
        $this->mutate($now, function (array $data) use ($ip, $level, $action, $ttl, $now): array {
            unset($data['pending'][$ip], $data['verdicts'][$ip]);
            $data['verdicts'][$ip] = ['level' => $level, 'action' => $action, 'expires' => $now + max(60, $ttl)];
            $data['verdicts'] = array_slice($data['verdicts'], -self::MAX_VERDICTS, null, true);

            return $data;
        });
    }

    /** The App could not answer in time: show L0 on this IP's next request. */
    public function markLocalChallenge(string $ip, int $now): void
    {
        $this->setVerdict($ip, 'unknown', 'local_challenge', self::LOCAL_CHALLENGE_TTL, $now);
    }

    /** Drop a pending IP without an answer (e.g. the App refused the request). */
    public function forget(string $ip, int $now): void
    {
        $this->mutate($now, function (array $data) use ($ip): array {
            unset($data['pending'][$ip]);

            return $data;
        });
    }

    /** @return array{level: string, action: string, expires: int}|null */
    public function verdict(string $ip, int $now): ?array
    {
        $verdict = $this->data($now)['verdicts'][$ip] ?? null;

        return is_array($verdict) ? $verdict : null;
    }

    /**
     * Read-modify-write under the escalation lock, so concurrent requests never save a stale
     * copy over each other's queued IPs or verdicts.
     *
     * @param  callable(array{pending: array<string, mixed>, verdicts: array<string, array{level: string, action: string, expires: int}>}): array<string, mixed>  $change
     */
    private function mutate(int $now, callable $change): void
    {
        Config::withLock('escalation', function () use ($now, $change): void {
            $this->state->set(self::KEY, $change($this->data($now)));
        });
    }

    /** @return array{pending: array<string, mixed>, verdicts: array<string, array{level: string, action: string, expires: int}>} */
    private function data(int $now): array
    {
        $raw = $this->state->get(self::KEY, []);
        $raw = is_array($raw) ? $raw : [];
        $verdicts = array_filter(is_array($raw['verdicts'] ?? null) ? $raw['verdicts'] : [], static fn ($v): bool => is_array($v) && (int) ($v['expires'] ?? 0) > $now);
        $pending = array_filter(is_array($raw['pending'] ?? null) ? $raw['pending'] : [], static fn ($p): bool => is_array($p) && (int) ($p['seen'] ?? $p['at'] ?? 0) > $now - 3600);

        /** @var array{pending: array<string, mixed>, verdicts: array<string, array{level: string, action: string, expires: int}>} */
        return ['pending' => $pending, 'verdicts' => $verdicts];
    }
}
