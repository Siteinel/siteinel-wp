<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- This runs before WordPress has loaded, when its own functions do not exist yet.

use Siteinel\WP\Core\Behavior\BrowserSignals;
use Siteinel\WP\Core\Behavior\BrowsingMonitor;
use Siteinel\WP\Core\Behavior\CounterStore;
use Siteinel\WP\Core\Behavior\Detection;
use Siteinel\WP\Core\Behavior\Event;
use Siteinel\WP\Core\Behavior\EventBuffer;
use Siteinel\WP\Core\Behavior\EventType;
use Siteinel\WP\Core\Behavior\Suspicion;
use Siteinel\WP\Core\Challenge\L0ChallengeService;
use Siteinel\WP\Core\State\StateStore;

/**
 * Collects behavior events at gate time into core's bounded EventBuffer. WP-Cron flushes them
 * to POST /behavior/events (Siteinel_Behavior). Only connected accounts buffer and report; without
 * one, signals are only weighed on this site (counters of hashed addresses, pruned after an hour).
 */
final class BehaviorRecorder
{
    private const ASSET_EXTENSIONS = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'map', 'mp4', 'webm', 'pdf'];

    private BrowsingMonitor $monitor;

    private BrowserSignals $browser;

    private Suspicion $suspicion;

    private EventBuffer $buffer;

    private Detection $detection;

    /** @param  bool  $reports  False without an account: nothing could be reported, so nothing is buffered. */
    public function __construct(private StateStore $state, private CounterStore $counters, bool $dailyBatch, private bool $reports = true)
    {
        $this->tune(new Detection);
        $this->buffer = new EventBuffer($state, EventBuffer::intervalFor($dailyBatch));
    }

    /** Judge by these values: the ones the App delivered with the list, or the built-in ones. */
    public function tune(Detection $detection): void
    {
        $this->detection = $detection;
        $this->browser = new BrowserSignals($this->counters, $detection);
        $this->suspicion = new Suspicion($this->counters, $detection);
        $this->monitor = new BrowsingMonitor($this->counters, $detection->thresholds, $detection->toolAgents);
    }

    public static function forPlan(string $plan): self
    {
        return new self(Storage::state(), Storage::counters(), $plan === 'free_account', $plan !== 'no_account' && $plan !== '');
    }

    public function state(): StateStore
    {
        return $this->state;
    }

    public function buffer(): EventBuffer
    {
        return $this->buffer;
    }

    /**
     * Take the due batch under the buffer lock.
     *
     * @return array{events: list<array<string, mixed>>, previous_flush: mixed}|null
     */
    public function takeBatch(StateStore $state, int $now): ?array
    {
        return Config::withLock('behavior', function () use ($state, $now): ?array {
            if (! $this->buffer->shouldFlush($now)) {
                return null;
            }
            $previous = $state->get('siteinel.behavior_last_flush');

            return ['events' => $this->buffer->drain($now), 'previous_flush' => $previous];
        });
    }

    /**
     * Put a batch the App did not receive back, and undo the flush time drain() recorded so the
     * retry schedule (not the full Free interval) decides when to try again.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function returnBatch(StateStore $state, array $events, mixed $previousFlush, bool $keepEvents): void
    {
        Config::withLock('behavior', function () use ($state, $events, $previousFlush, $keepEvents): void {
            if ($keepEvents) {
                $this->buffer->restore($events);
            }
            $previousFlush === null ? $state->forget('siteinel.behavior_last_flush') : $state->set('siteinel.behavior_last_flush', $previousFlush);
        });
    }

    /**
     * Browsing signals for a request the gate let through.
     *
     * @param  array<string, mixed>  $server  $_SERVER
     * @param  bool  $browserCheck  Also judge visitors that claim to be a browser (pages carry the script).
     * @return list<Event> The events raised (already buffered for reporting).
     */
    public function observe(string $ip, array $server, int $now, bool $verifiedSearchEngine, bool $browserCheck): array
    {
        $userAgent = is_string($server['HTTP_USER_AGENT'] ?? null) ? $server['HTTP_USER_AGENT'] : '';
        $path = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $extension = strtolower(pathinfo((string) parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION));
        $byPage = BrowserSignals::claimsBrowser($userAgent) && ! BrowsingMonitor::isAnomalousAgent($userAgent, $this->detection->toolAgents) && BrowserSignals::isLoadedByPage($server);
        $events = $byPage ? [] : $this->monitor->observe($ip, $userAgent, $path, in_array($extension, self::ASSET_EXTENSIONS, true), $now, $verifiedSearchEngine);
        if ($browserCheck && ! $verifiedSearchEngine) {
            $events = [...$events, ...$this->browser->observe($ip, $server, $now, true)];
        }
        $this->record($events);

        return $events;
    }

    /**
     * What the page script (public/js/siteinel-public.js) saw.
     *
     * @param  array<array-key, mixed>  $report  Untrusted form fields.
     */
    public function browserReport(string $ip, string $userAgent, string $path, array $report, int $now): ?Event
    {
        $event = $this->browser->report($ip, $userAgent, $path, $report, $now);
        $this->record($event === null ? [] : [$event]);

        return $event;
    }

    /**
     * True when this address's signals now add up to a likely bot.
     *
     * @param  list<Event>  $events  New signals.
     * @param  bool  $watched  The list says to watch this address.
     */
    public function isLikelyBot(string $ip, array $events, int $now, bool $watched = false): bool
    {
        return $events !== [] && $this->suspicion->add($ip, $events, $now, $watched);
    }

    /** @param  list<Event>  $events */
    private function record(array $events): void
    {
        if ($events === [] || ! $this->reports) {
            return;
        }
        // EventBuffer reads, appends and writes: hold the lock so concurrent visitors and
        // the flush never overwrite each other's events.
        Config::withLock('behavior', function () use ($events): void {
            foreach ($events as $event) {
                $this->buffer->add($event);
            }
        });
    }

    /** A visitor asked for a decoy URL (Siteinel_Honeypot). Null when the address is unusable. */
    public function honeypotHit(string $ip, string $userAgent, string $path, int $now): ?Event
    {
        $event = Event::make(EventType::HoneypotHit, $ip, $userAgent, $path, $now);
        $this->record($event === null ? [] : [$event]);

        return $event;
    }

    /**
     * The gate refused a visitor: its user agent names an AI company, its address is confirmed on the
     * list, or it got too many captchas wrong (a list_block with `failed_captchas` in its meta). Reported once an hour per address and user agent, so a crawler that keeps trying does not
     * fill the buffer.
     *
     * @param  EventType::AiAgent|EventType::ListBlock  $type
     * @param  array<string, int>  $meta
     */
    public function refused(EventType $type, string $ip, string $userAgent, string $path, int $now, array $meta = []): void
    {
        if (! $this->reports) {
            return;
        }
        try {
            if ($this->counters->hit($ip, $type->value.($meta === [] ? '' : '+').':'.substr(hash('sha256', $userAgent), 0, 16), 3600, $now) > 1) {
                return;
            }
            $event = Event::make($type, $ip, $userAgent, $path, $now, $meta);
            $this->record($event === null ? [] : [$event]);
        } catch (\Throwable) {
            // The gate lets a request through when anything fails: a lost report must not open the site.
        }
    }

    /** Whether this captcha was not answered before. A bot could otherwise send every choice with one token. */
    public function isFirstAnswer(string $ip, string $tokenId, int $now): bool
    {
        try {
            // 0: the counter was busy. A right answer must not fail for that.
            return $this->counters->hit($ip, 'answered:'.$tokenId, L0ChallengeService::MAX_AGE_SECONDS, $now) <= 1;
        } catch (\Throwable) {
            return true; // A full disk must not lock people out.
        }
    }

    /** Captcha signals: served / pass / fail for the local L0 (and App challenges via #20). */
    public function challenge(EventType $type, string $ip, string $userAgent, string $path, int $now, string $level = 'l0'): void
    {
        $event = Event::make($type, $ip, $userAgent, $path, $now, ['level_l0' => $level === 'l0' ? 1 : 0]);
        $this->record($event === null ? [] : [$event]);
    }
}
