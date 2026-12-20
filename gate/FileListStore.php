<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\IpList\ListStore;

/**
 * The current IP list as guarded JSON (list.php) in the data directory (no database at gate time).
 *
 * Until the App delivers a list, reads fall back to the baseline bundled in the release zip
 * (data/baseline-list.json), so Free protection works offline and never-connected (#19).
 * Saves always go to the data directory; the bundled file is never written.
 */
final class FileListStore implements ListStore
{
    public function __construct(private ?string $file = null, private ?string $fallback = null) {}

    public static function bundledBaseline(): string
    {
        return dirname(__DIR__).'/data/baseline-list.json';
    }

    public function path(): string
    {
        return $this->file ?? Config::dataDir().'/list.php';
    }

    public function load(): ?array
    {
        return self::read($this->path()) ?? ($this->fallback !== null ? self::read($this->fallback) : null);
    }

    /** @return array<string, mixed>|null */
    private static function read(string $file): ?array
    {
        if (! is_readable($file)) {
            return null;
        }

        return Config::decodeData((string) file_get_contents($file));
    }

    /**
     * @throws \RuntimeException when the list cannot be stored, so callers never report a
     *                           version as applied that is not on disk
     */
    public function save(array $list): void
    {
        if (! Config::ensureDataDir() || ! Config::writeData($this->path(), $list)) {
            throw new \RuntimeException('siteinel_list_not_saved');
        }
    }
}
