<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\State\StateStore;
use Siteinel\WP\Core\Stats\Outcome;

/**
 * How many requests got through and how many looked like AI, per hour, for the numbers in wp-admin. Counts only: no address,
 * user agent or page. Kept on this site for 31 days, with or without an account.
 *
 * - suspected: every request that looked like AI or a bot, including the two below;
 * - challenged: got a captcha or challenge page;
 * - blocked: got 403;
 * - passed: let through, suspected or not. Only with SQLite: in the state file, every page view would
 *   wait for the one before it.
 *
 * With SQLite, every request for a page is also counted once by its Outcome, so that those add up to all of them.
 */
final class ActivityLog
{
    public const KINDS = ['suspected', 'challenged', 'blocked'];

    private const KEEP_HOURS = 744;

    /** In front of an Outcome, in the column `kind`. */
    private const VISIT = 'visit:';

    private const KEY = 'siteinel.activity';

    /** @param  \SQLite3|null  $db  Null on servers without SQLite: the counts then live in the state file. */
    public function __construct(private ?\SQLite3 $db, private StateStore $state) {}

    public function countsPassed(): bool
    {
        return $this->db !== null;
    }

    /** One for each request for a page. Not kept without SQLite. */
    public function visit(Outcome $outcome, int $now): void
    {
        if ($this->countsPassed()) {
            $this->count([self::VISIT.$outcome->value], intdiv($now, 3600), true);
        }
    }

    /** @param  'suspected'|'challenged'|'blocked'  $outcome */
    public function add(string $outcome, int $now): void
    {
        $this->count(array_values(array_unique(['suspected', $outcome])), intdiv($now, 3600), false);
    }

    /**
     * @param  list<string>  $kinds
     * @param  bool  $mayMiss  One visit less in the numbers, rather than a slower page.
     */
    private function count(array $kinds, int $hour, bool $mayMiss): void
    {
        if ($this->db === null) {
            Config::withLock('activity', function () use ($kinds, $hour): void {
                $hours = $this->stored();
                foreach ($kinds as $kind) {
                    $hours[$hour][$kind] = ($hours[$hour][$kind] ?? 0) + 1;
                }
                $this->state->set(self::KEY, array_filter($hours, static fn (int $h): bool => $h > $hour - self::KEEP_HOURS, ARRAY_FILTER_USE_KEY));
            });

            return;
        }
        try {
            $this->increment($this->db, $kinds, $hour);
        } catch (\Exception $e) {
            if ($mayMiss && Database::isBusy($e)) {
                return;
            }
            try {
                // A database from before this table existed.
                $this->db->exec('CREATE TABLE IF NOT EXISTS activity (hour INTEGER NOT NULL, kind TEXT NOT NULL, hits INTEGER NOT NULL, PRIMARY KEY (hour, kind)) WITHOUT ROWID');
                $this->increment($this->db, $kinds, $hour);
            } catch (\Exception) {
                return; // Losing a count must never break a page.
            }
        }
    }

    /**
     * Counts per hour (Unix time / 3600), oldest first. Hours without any are left out.
     *
     * @return array<int, array<string, int>>
     */
    public function hours(int $now): array
    {
        $first = intdiv($now, 3600) - self::KEEP_HOURS;
        if ($this->db === null) {
            $hours = array_filter($this->stored(), static fn (int $h): bool => $h > $first, ARRAY_FILTER_USE_KEY);
            ksort($hours);

            return $hours;
        }
        $hours = [];
        foreach ($this->rows($first) as $hour => $counts) {
            foreach ($counts as $kind => $hits) {
                // Before 1.2.0, what passed was counted as such.
                $kind = in_array($kind, [self::VISIT.Outcome::Passed->value, self::VISIT.Outcome::PassedCaptcha->value], true) ? 'passed' : $kind;
                if (! str_starts_with($kind, self::VISIT)) {
                    $hours[$hour][$kind] = ($hours[$hour][$kind] ?? 0) + $hits;
                }
            }
        }

        return $hours;
    }

    /**
     * Requests for pages per hour (Unix time / 3600), by Outcome, oldest first. Empty without SQLite.
     *
     * @return array<int, array<string, int>>
     */
    public function visits(int $now): array
    {
        $hours = [];
        foreach ($this->rows(intdiv($now, 3600) - self::KEEP_HOURS) as $hour => $counts) {
            foreach ($counts as $kind => $hits) {
                if (str_starts_with($kind, self::VISIT)) {
                    $hours[$hour][substr($kind, strlen(self::VISIT))] = $hits;
                }
            }
        }

        return $hours;
    }

    /** @return array<int, array<string, int>> */
    private function rows(int $first): array
    {
        if ($this->db === null) {
            return [];
        }
        $hours = [];
        try {
            $rows = Database::run($this->db, 'SELECT hour, kind, hits FROM activity WHERE hour > ? ORDER BY hour', [[$first, SQLITE3_INTEGER]]);
            while (is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
                $hours[(int) $row[0]][(string) $row[1]] = (int) $row[2];
            }
        } catch (\Exception) {
            return []; // No table yet: nothing has been counted.
        }

        return $hours;
    }

    public function prune(int $now): void
    {
        if ($this->db === null) {
            return; // add() drops old hours itself.
        }
        try {
            Database::run($this->db, 'DELETE FROM activity WHERE hour <= ?', [[intdiv($now, 3600) - self::KEEP_HOURS, SQLITE3_INTEGER]]);
        } catch (\Exception) {
            return;
        }
    }

    /** @param  array<int, string>  $kinds */
    private function increment(\SQLite3 $db, array $kinds, int $hour): void
    {
        foreach ($kinds as $kind) {
            Database::run($db, 'INSERT INTO activity (hour, kind, hits) VALUES (?, ?, 1) ON CONFLICT (hour, kind) DO UPDATE SET hits = hits + 1', [[$hour, SQLITE3_INTEGER], [$kind, SQLITE3_TEXT]]);
        }
    }

    /** @return array<int, array<string, int>> */
    private function stored(): array
    {
        $hours = $this->state->get(self::KEY, []);

        /** @var array<int, array<string, int>> */
        return is_array($hours) ? $hours : [];
    }
}
