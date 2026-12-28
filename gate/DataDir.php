<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- Parts of this run before WordPress has loaded, when its own functions do not exist yet.

/**
 * Where a site's data is: uploads/siteinel/<32 random characters>. The uploads folder is the site's own,
 * also in a network of sites, and the random part keeps every file in it from being found by guessing.
 *
 * Before WordPress has loaded, wp_upload_dir() does not exist. The early loader brings the folder then, as
 * WordPress named it. In a network it brings the main site's folder, which has one small file per site that
 * names that site's folder.
 */
final class DataDir
{
    /** Option with the random part of the path. */
    public const KEY_OPTION = 'siteinel_data_key';

    private const KEY = '/^[a-f0-9]{32}$/';

    /** What Siteinel writes into a data folder. config.php is last: without it the gate does not use the folder. */
    private const FILES = ['siteinel-*.sqlite*', 'list.php*', 'state.php', 'countries.bin*', 'config.php*'];

    private const TEMPORARY = ['counters/*.php', 'nonces/*.php', 'nonces/.pruned', 'sites/*.php*', 'lock-*.php', 'index.php', '.htaccess'];

    /** This site's uploads/siteinel, from WordPress. */
    public static function root(): string
    {
        return rtrim(wp_upload_dir(null, false)['basedir'], '/\\').'/siteinel';
    }

    /** The current site's data folder, from WordPress. */
    public static function ofSite(): string
    {
        return self::root().'/'.self::key();
    }

    /** The data folder of the site this request is for, before WordPress has loaded, or '' when it is not known. */
    public static function early(string $dir, array $server, bool $network): string
    {
        if (! $network || $dir === '') {
            return $dir;
        }
        $host = is_string($server['HTTP_HOST'] ?? null) ? $server['HTTP_HOST'] : '';
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $folders = array_slice(array_values(array_filter(explode('/', explode('?', $uri)[0]), static fn (string $part): bool => $part !== '')), 0, 3);
        // The longest path wins, as in WordPress: example.com/shop/ before example.com/.
        for ($n = count($folders); $n >= 0; $n--) {
            $file = self::siteFile($dir, $host, $n === 0 ? '/' : '/'.implode('/', array_slice($folders, 0, $n)).'/');
            if (is_file($file)) {
                $found = include $file;

                return is_string($found) ? $found : '';
            }
        }

        return '';
    }

    /** Note in the main site's folder where the data of the site at this address is. */
    public static function noteSite(string $mainDir, string $host, string $path, string $dir): bool
    {
        $file = self::siteFile($mainDir, $host, $path);
        $code = "<?php\nif (! defined('ABSPATH')) {\n    exit;\n}\n\nreturn ".var_export($dir, true).";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes the file.
        if (is_file($file) && file_get_contents($file) === $code) {
            return true;
        }

        return Config::protect($mainDir) && (is_dir(dirname($file)) || @mkdir(dirname($file), 0755, true)) && Config::atomicWrite($file, $code);
    }

    /** Move what is worth keeping from one data folder into another, and delete the old one. */
    public static function move(string $from, string $to): bool
    {
        if (! is_file($from.'/config.php') || ! Config::protect($to)) {
            return false;
        }
        foreach (self::FILES as $pattern) {
            foreach (glob($from.'/'.$pattern) ?: [] as $file) {
                if (! @rename($file, $to.'/'.basename($file))) {
                    return false;
                }
            }
        }
        self::delete($from);

        return true;
    }

    /** Delete Siteinel's files in a data folder, and the folder unless the owner keeps other files there. */
    public static function delete(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        foreach ([...self::FILES, ...self::TEMPORARY] as $pattern) {
            foreach (glob($dir.'/'.$pattern) ?: [] as $file) {
                @unlink($file);
            }
        }
        foreach (['/counters', '/nonces', '/sites', ''] as $folder) {
            if (is_dir($dir.$folder)) {
                @rmdir($dir.$folder);
            }
        }
    }

    /** Delete all of Siteinel's data in a site's uploads folder. */
    public static function deleteRoot(string $root): void
    {
        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match(self::KEY, basename($dir)) === 1) {
                self::delete($dir);
            }
        }
        self::delete($root);
    }

    /** Whether the parent of this folder is Siteinel's too, so that it needs protection as well. */
    public static function hasOwnParent(string $dir): bool
    {
        return preg_match(self::KEY, basename($dir)) === 1 && basename(dirname($dir)) === 'siteinel';
    }

    private static function siteFile(string $dir, string $host, string $path): string
    {
        return $dir.'/sites/'.sha1(strtolower((string) preg_replace('/:(80|443)$/', '', $host).$path)).'.php';
    }

    private static function key(): string
    {
        $key = get_option(self::KEY_OPTION);
        if (is_string($key) && preg_match(self::KEY, $key) === 1) {
            return $key;
        }
        global $wpdb;
        if ($key !== false) {
            delete_option(self::KEY_OPTION); // Damaged.
        }
        // Two first requests at once must agree on one folder. add_option() would let the second replace the
        // key of the first, IGNORE does not.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above; happens once per site.
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'on')", self::KEY_OPTION, bin2hex(random_bytes(16))));
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(self::KEY_OPTION, 'options');

        return (string) get_option(self::KEY_OPTION);
    }
}
