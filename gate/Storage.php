<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- This runs before WordPress has loaded, when its own functions do not exist yet.

use Siteinel\WP\Core\Behavior\Detection;
use Siteinel\WP\Core\IpList\ListStore;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\StateStore;

/**
 * Picks where the plugin's data lives: its SQLite database, or guarded files on servers without
 * the SQLite extension. Everything else asks here and does not care which one it gets.
 */
final class Storage
{
    /** @param  bool  $baseline  Fall back to the list bundled with the plugin (the gate), or only see App deliveries (the updater). */
    public static function ipList(bool $baseline = false): ListStore
    {
        $bundled = $baseline ? FileListStore::bundledBaseline() : null;
        $db = Database::connect();

        return $db === null ? new FileListStore(null, $bundled) : new SqliteListStore($db, $bundled === null ? null : new FileListStore($bundled));
    }

    /** How behavior is judged: as the App delivered it with the list, or as built in. */
    public static function detection(): Detection
    {
        $store = self::ipList(baseline: true);
        $policy = $store instanceof SqliteListStore ? $store->forIp('')?->policy : Policy::fromArray((array) ($store->load()['policy'] ?? []));

        return $policy?->detection() ?? new Detection;
    }

    public static function state(): StateStore
    {
        $db = Database::connect();

        return $db === null ? new FileStateStore : new SqliteStateStore($db);
    }

    public static function counters(): WindowCounters
    {
        $db = Database::connect();

        return $db === null ? new FileCounterStore : new SqliteCounterStore($db);
    }

    public static function activity(): ActivityLog
    {
        return new ActivityLog(Database::connect(), self::state());
    }

    /** Whether setUp() has work to do. Cheap: runs on every WordPress request. */
    public static function needsSetup(Config $config, string $pluginVersion): bool
    {
        return match ($config->values['storage'] ?? '') {
            'sqlite' => Database::connect() === null,
            // SQLite did not work here before: try again only after a plugin update.
            'files' => Database::supported() && ($config->values['plugin_version'] ?? '') !== $pluginVersion,
            default => true,
        };
    }

    /** Create the database when the server can use one, and move data kept in files into it. */
    public static function setUp(string $pluginVersion): void
    {
        $ready = Database::create();
        if ($ready === null) {
            return; // Busy: the next request tries again.
        }
        $db = $ready ? Database::connect() : null;
        if ($db !== null) {
            self::importFiles($db);
        }
        Config::write(['storage' => $db !== null ? 'sqlite' : 'files', 'plugin_version' => $pluginVersion]);
    }

    private static function importFiles(\SQLite3 $db): void
    {
        $files = new FileListStore;
        $list = $files->load();
        $store = new SqliteListStore($db);
        if ($list !== null && ($store->load()['version'] ?? 0) < ($list['version'] ?? 0)) {
            $store->save($list);
        }
        $state = new SqliteStateStore($db);
        $stateFile = (new FileStateStore)->path();
        foreach (is_readable($stateFile) ? Config::decodeData((string) file_get_contents($stateFile)) ?? [] : [] as $key => $value) {
            $state->set((string) $key, $value);
        }
        // Counters cover minutes: not worth moving.
        $counters = (new FileCounterStore)->dir();
        array_map(static fn (string $file): bool => @unlink($file), array_filter([$files->path(), $stateFile, ...(glob($counters.'/*.php') ?: [])], 'is_file'));
        if (is_dir($counters)) {
            @rmdir($counters);
        }
    }
}
