<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

/** Visit counters in the plugin's database: one row per visitor, pruned by WP-Cron. */
final class SqliteCounterStore extends WindowCounters
{
    public function __construct(private \SQLite3 $db) {}

    public function prune(int $now, int $maxAgeSeconds = 3600): int
    {
        try {
            Database::run($this->db, 'DELETE FROM counters WHERE updated_at < ?', [[$now - $maxAgeSeconds, SQLITE3_INTEGER]]);

            return $this->db->changes();
        } catch (\SQLite3Exception) {
            return 0;
        }
    }

    protected function mutate(string $ip, int $now, callable $change): int
    {
        try {
            return Database::write($this->db, function () use ($ip, $now, $change): int {
                $visitor = sha1($ip);
                $row = Database::run($this->db, 'SELECT data FROM counters WHERE visitor = ?', [[$visitor, SQLITE3_TEXT]])->fetchArray(SQLITE3_NUM);
                $data = is_array($row) ? json_decode((string) $row[0], true) : [];
                [$next, $count] = $change(is_array($data) ? $data : []);
                Database::run($this->db, 'INSERT OR REPLACE INTO counters VALUES (?, ?, ?)', [[$visitor, SQLITE3_TEXT], [(string) json_encode($next), SQLITE3_TEXT], [$now, SQLITE3_INTEGER]]);

                return $count;
            });
        } catch (\SQLite3Exception) {
            return 0; // Cannot count: never report on guesswork.
        }
    }
}
