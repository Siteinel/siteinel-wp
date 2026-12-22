<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- This runs before WordPress has loaded, when its own functions do not exist yet.

/**
 * The plugin's own SQLite file in the data directory: IP ranges, AI agent names, behavior state and
 * visit counters. The gate opens it directly, before WordPress and its database are loaded.
 *
 * Settings, the site secret and the API credential stay in config.php: a web server that ignores
 * .htaccess would send a .sqlite file to anyone who asks for it, so its name is derived from the
 * site secret and cannot be guessed.
 */
final class Database
{
    private const SCHEMA = 1;

    /** Never hold a visitor up for another request's write. */
    private const BUSY_TIMEOUT_MS = 250;

    private const CORRUPT = [11, 26]; // SQLITE_CORRUPT, SQLITE_NOTADB

    private const TRANSIENT = [5, 6]; // SQLITE_BUSY, SQLITE_LOCKED

    /** @var array<string, \SQLite3> */
    private static array $open = [];

    public static function isBusy(\Exception $e): bool
    {
        return in_array($e->getCode(), self::TRANSIENT, true);
    }

    /** SQLite needs the PHP extension and a local disk; SITEINEL_STORAGE = 'files' opts out (network drives). */
    public static function supported(): bool
    {
        return class_exists(\SQLite3::class) && ! (defined('SITEINEL_STORAGE') && constant('SITEINEL_STORAGE') === 'files');
    }

    public static function path(): ?string
    {
        $secret = Config::load()?->values['site_secret'];

        return $secret === null ? null : Config::dataDir().'/siteinel-'.substr(hash_hmac('sha256', 'database', $secret), 0, 32).'.sqlite';
    }

    /** The database, or null when it does not exist yet or cannot be used. Never creates it. */
    public static function connect(): ?\SQLite3
    {
        $path = self::supported() ? self::path() : null;
        if ($path === null || ! is_file($path)) {
            return null;
        }
        if (isset(self::$open[$path])) {
            return self::$open[$path];
        }
        try {
            $db = self::open($path, SQLITE3_OPEN_READWRITE);
            if ($db->querySingle('PRAGMA user_version') !== self::SCHEMA) {
                return null;
            }

            return self::$open[$path] = $db;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Create the database, replacing one that is damaged or from another schema.
     *
     * @return bool|null True when usable, false when this server cannot use SQLite, null when only busy.
     */
    public static function create(): ?bool
    {
        $path = self::supported() ? self::path() : null;
        if ($path === null || ! Config::ensureDataDir()) {
            return false;
        }
        self::close();
        self::removeFiles($path);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $db = self::open($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
                $version = $db->querySingle('PRAGMA user_version');
                if ($version === self::SCHEMA) {
                    return true;
                }
                if ($version === 0) {
                    self::createSchema($db);

                    return true;
                }
                $db->close();
            } catch (\Exception $e) {
                if (self::isBusy($e)) {
                    return null;
                }
                if (! in_array($e->getCode(), self::CORRUPT, true)) {
                    return false;
                }
                unset($db);
            }
            self::removeFiles();
        }

        return false;
    }

    /** Close this request's connection. */
    public static function close(): void
    {
        foreach (self::$open as $db) {
            $db->close();
        }
        self::$open = [];
    }

    /**
     * Run $fn in a write transaction.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function write(\SQLite3 $db, callable $fn): mixed
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $db->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * @param  array<int, array{0: string|int, 1: int}>  $values  Value and SQLITE3_* type, in order.
     */
    public static function run(\SQLite3 $db, string $sql, array $values): \SQLite3Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException('siteinel_sqlite_prepare');
        }
        foreach ($values as $i => [$value, $type]) {
            $statement->bindValue($i + 1, $value, $type);
        }
        $result = $statement->execute();
        if ($result === false) {
            throw new \RuntimeException('siteinel_sqlite_execute');
        }

        return $result;
    }

    private static function open(string $path, int $flags): \SQLite3
    {
        $db = new \SQLite3($path, $flags);
        $db->enableExceptions(true);
        $db->busyTimeout(self::BUSY_TIMEOUT_MS);
        $db->exec('PRAGMA synchronous = NORMAL');

        return $db;
    }

    private static function createSchema(\SQLite3 $db): void
    {
        // Write-ahead log: visitors keep reading the old list while a new one is being saved.
        $db->exec('PRAGMA journal_mode = WAL');
        self::write($db, static function () use ($db): void {
            $db->exec('CREATE TABLE list (id INTEGER PRIMARY KEY CHECK (id = 1), header TEXT NOT NULL)');
            $db->exec('CREATE TABLE ranges (kind TEXT NOT NULL, network BLOB NOT NULL, prefix INTEGER NOT NULL, entry TEXT NOT NULL, PRIMARY KEY (kind, network, prefix)) WITHOUT ROWID');
            $db->exec('CREATE TABLE agents (name TEXT PRIMARY KEY) WITHOUT ROWID');
            $db->exec('CREATE TABLE state (name TEXT PRIMARY KEY, value TEXT NOT NULL) WITHOUT ROWID');
            $db->exec('CREATE TABLE counters (visitor TEXT PRIMARY KEY, data TEXT NOT NULL, updated_at INTEGER NOT NULL) WITHOUT ROWID');
            $db->exec('CREATE INDEX counters_updated_at ON counters (updated_at)');
            $db->exec('PRAGMA user_version = '.self::SCHEMA);
        });
    }

    /** Delete Siteinel databases (with their log files), except the one at $keep. */
    private static function removeFiles(?string $keep = null): void
    {
        foreach (glob(Config::dataDir().'/siteinel-*.sqlite*') ?: [] as $file) {
            if ($keep === null || ! str_starts_with($file, $keep)) {
                @unlink($file);
            }
        }
    }
}
