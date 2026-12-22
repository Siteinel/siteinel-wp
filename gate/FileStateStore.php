<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- This runs before WordPress has loaded, when its own functions do not exist yet.

use Siteinel\WP\Core\State\StateStore;

/**
 * Small key/value file (guarded JSON, state.php) in the data directory, usable before WordPress loads (the gate
 * buffers behavior events here; WP-Cron flushes them). Writes hold an exclusive lock.
 */
final class FileStateStore implements StateStore
{
    public function __construct(private ?string $file = null) {}

    public function path(): string
    {
        return $this->file ?? Config::dataDir().'/state.php';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $data = $this->read();

        return array_key_exists($key, $data) ? $data[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->update(static function (array $data) use ($key, $value): array {
            $data[$key] = $value;

            return $data;
        });
    }

    public function forget(string $key): void
    {
        $this->update(static function (array $data) use ($key): array {
            unset($data[$key]);

            return $data;
        });
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        $handle = is_readable($this->path()) ? @fopen($this->path(), 'r') : false;
        if ($handle === false) {
            return [];
        }
        // update() rewrites the file in place: without a shared lock a read in the middle of a
        // write sees an empty or cut file, and the caller would save that over the real state.
        flock($handle, LOCK_SH);
        $raw = stream_get_contents($handle);
        fclose($handle);

        return is_string($raw) ? Config::decodeData($raw) ?? [] : [];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private function update(callable $change): void
    {
        if (! Config::ensureDataDir() && $this->file === null) {
            return;
        }
        $handle = @fopen($this->path(), 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($handle);
            $data = is_string($raw) && $raw !== '' ? Config::decodeData($raw) : [];
            $next = $change(is_array($data) ? $data : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, Config::GUARD.json_encode($next, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}
