<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- This runs before WordPress has loaded, when its own functions do not exist yet.

/**
 * Sliding-window counters for core's BrowsingMonitor: one small locked file per IP in the data
 * directory. (APCu was dropped: fetch-then-store loses concurrent hits without a lock.) Entries outside their window are dropped on every
 * write and stale files are pruned by WP-Cron, so storage stays bounded.
 */
final class FileCounterStore extends WindowCounters
{
    public function __construct(private ?string $dir = null) {}

    public function dir(): string
    {
        return $this->dir ?? Config::dataDir().'/counters';
    }

    /** Delete counter files untouched for longer than $maxAgeSeconds. */
    public function prune(int $now, int $maxAgeSeconds = 3600): int
    {
        $removed = 0;
        foreach (glob($this->dir().'/*.php') ?: [] as $file) {
            if ((int) @filemtime($file) < $now - $maxAgeSeconds && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @param  callable(array<string, mixed>): array{0: array<string, mixed>, 1: int}  $change
     */
    protected function mutate(string $ip, int $now, callable $change): int
    {
        $dir = $this->dir();
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true)) {
            return 0; // Cannot count: never report on guesswork.
        }
        // Named with the site secret: from the address alone nobody can tell the file.
        $name = hash_hmac('sha256', $ip, (string) (Config::load()?->values['site_secret'] ?? ''));
        $handle = @fopen($dir.'/'.$name.'.php', 'c+');
        if ($handle === false) {
            return 0;
        }
        try {
            flock($handle, LOCK_EX);
            $raw = stream_get_contents($handle);
            $data = is_string($raw) && $raw !== '' ? Config::decodeData($raw) : [];
            [$next, $count] = $change(is_array($data) ? $data : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, Config::GUARD.json_encode($next));
            flock($handle, LOCK_UN);

            return $count;
        } finally {
            fclose($handle);
        }
    }
}
