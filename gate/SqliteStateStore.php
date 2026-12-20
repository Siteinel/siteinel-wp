<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\State\StateStore;

/**
 * Behavior events and escalation state in the plugin's database. Like FileStateStore, a failed
 * write is dropped: losing a report must never break a page.
 */
final class SqliteStateStore implements StateStore
{
    public function __construct(private \SQLite3 $db) {}

    public function get(string $key, mixed $default = null): mixed
    {
        try {
            $row = Database::run($this->db, 'SELECT value FROM state WHERE name = ?', [[$key, SQLITE3_TEXT]])->fetchArray(SQLITE3_NUM);

            return is_array($row) ? json_decode((string) $row[0], true) : $default;
        } catch (\SQLite3Exception) {
            return $default;
        }
    }

    public function set(string $key, mixed $value): void
    {
        try {
            Database::run($this->db, 'INSERT OR REPLACE INTO state VALUES (?, ?)', [[$key, SQLITE3_TEXT], [(string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), SQLITE3_TEXT]]);
        } catch (\SQLite3Exception) {
            return;
        }
    }

    public function forget(string $key): void
    {
        try {
            Database::run($this->db, 'DELETE FROM state WHERE name = ?', [[$key, SQLITE3_TEXT]]);
        } catch (\SQLite3Exception) {
            return;
        }
    }
}
