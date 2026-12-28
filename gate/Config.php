<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- This runs before WordPress has loaded, when its own functions do not exist yet. var_export() writes the settings file.

use Siteinel\WP\Core\AiAgent\PathRules;

/**
 * Gate configuration read from a PHP file in the data directory, because the gate runs before
 * WordPress loads its database (advanced-cache / MU stage). The admin side writes it.
 */
final class Config
{
    /** The Siteinel API. Fixed in code: never a setting, never stored. */
    private const API_BASE = 'https://api.siteinel.app/api/v1';

    /**
     * @param  array{site_secret: string, plan: string, block_confirmed: bool, enabled: bool, block_search_engines?: bool, behavior_check?: bool, block_failed_captchas?: bool, blocked_page?: bool, domain?: string, https_host?: string, plugin_version?: string, storage?: string, ip_header?: string, trusted_proxies?: list<string>, ai_disallowed_paths?: list<string>, ai_allowed_paths?: list<string>, blocked_countries?: list<string>, country_header?: string, credentials?: array{id: string, secret: string}|null}  $values
     */
    public function __construct(public readonly array $values) {}

    /** Siteinel developers point a test site at a local App with SITEINEL_API_BASE in wp-config.php. */
    public static function apiBase(): string
    {
        return rtrim(defined('SITEINEL_API_BASE') ? (string) constant('SITEINEL_API_BASE') : self::API_BASE, '/');
    }

    /** Credentials and reports never travel in the open. Only a computer talking to itself may use http. */
    public static function isSafeUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return match (strtolower((string) ($parts['scheme'] ?? ''))) {
            'https' => $host !== '',
            'http' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
            default => false,
        };
    }

    /**
     * This site's data directory, see DataDir. An owner can choose another one with SITEINEL_DATA_DIR in
     * wp-config.php; in a network, each site has its own folder in it. '' when WordPress has not loaded and the early loader does not know the site.
     */
    public static function dataDir(): string
    {
        if (defined('SITEINEL_DATA_DIR') && ! DataDir::isNetwork()) {
            return rtrim((string) constant('SITEINEL_DATA_DIR'), '/');
        }
        if (function_exists('did_action') && did_action('muplugins_loaded') && function_exists('wp_upload_dir')) {
            return DataDir::ofSite();
        }

        return DataDir::early(defined('SITEINEL_EARLY_DIR') ? (string) constant('SITEINEL_EARLY_DIR') : '', $_SERVER, DataDir::isNetwork());
    }

    public static function path(): string
    {
        return self::dataDir().'/config.php';
    }

    /** Which country an address is in. Only on sites that block countries. */
    public static function countryPath(): string
    {
        return self::dataDir().'/countries.bin';
    }

    /** The stored config, or null when the plugin has not written one yet (gate stays open). */
    public static function load(?string $file = null): ?self
    {
        $file ??= self::path();
        if ($file === '/config.php' || ! is_readable($file)) {
            return null;
        }
        $values = include $file;
        if (! is_array($values) || ! is_string($values['site_secret'] ?? null) || strlen($values['site_secret']) < 32) {
            return null;
        }

        $credentials = $values['credentials'] ?? null;

        return new self([
            'site_secret' => $values['site_secret'],
            'plan' => is_string($values['plan'] ?? null) ? $values['plan'] : 'no_account',
            'block_confirmed' => (bool) ($values['block_confirmed'] ?? false),
            'enabled' => (bool) ($values['enabled'] ?? true),
            'block_search_engines' => (bool) ($values['block_search_engines'] ?? false),
            'behavior_check' => (bool) ($values['behavior_check'] ?? true),
            'block_failed_captchas' => (bool) ($values['block_failed_captchas'] ?? true),
            'blocked_page' => (bool) ($values['blocked_page'] ?? false),
            'domain' => is_string($values['domain'] ?? null) ? $values['domain'] : '',
            'plugin_version' => is_string($values['plugin_version'] ?? null) ? $values['plugin_version'] : '0.0.0',
            'https_host' => is_string($values['https_host'] ?? null) ? $values['https_host'] : '',
            'storage' => is_string($values['storage'] ?? null) ? $values['storage'] : '',
            'ip_header' => is_string($values['ip_header'] ?? null) ? $values['ip_header'] : '',
            'trusted_proxies' => is_array($values['trusted_proxies'] ?? null) ? array_values(array_filter($values['trusted_proxies'], 'is_string')) : [],
            // Missing (config written by an older version) means the default; an empty list means off.
            'ai_disallowed_paths' => is_array($values['ai_disallowed_paths'] ?? null) ? array_values(array_filter($values['ai_disallowed_paths'], 'is_string')) : PathRules::WHOLE_SITE,
            'ai_allowed_paths' => is_array($values['ai_allowed_paths'] ?? null) ? array_values(array_filter($values['ai_allowed_paths'], 'is_string')) : [],
            'blocked_countries' => is_array($values['blocked_countries'] ?? null) ? array_values(array_filter($values['blocked_countries'], 'is_string')) : [],
            'country_header' => is_string($values['country_header'] ?? null) ? $values['country_header'] : '',
            // The API credential lives here (a guarded PHP file), not in the database, so the gate
            // can sign App calls before WordPress loads; both sides read and rotate this one copy.
            'credentials' => is_array($credentials) && is_string($credentials['id'] ?? null) && is_string($credentials['secret'] ?? null)
                ? ['id' => $credentials['id'], 'secret' => $credentials['secret']] : null,
        ]);
    }

    /**
     * Write the config atomically (temp file + rename), creating a protected data directory.
     *
     * @param  array<string, mixed>  $values
     */
    public static function write(array $values): bool
    {
        if (! self::ensureDataDir()) {
            return false;
        }
        $loaded = self::load();
        $current = $loaded !== null ? $loaded->values : [];
        $merged = array_merge(['site_secret' => bin2hex(random_bytes(32)), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true], $current, $values);
        $php = "<?php\n// Siteinel gate config. Generated by the plugin; do not edit.\nif (! defined('ABSPATH')) {\n    exit;\n}\n\nreturn ".var_export($merged, true).";\n";

        return self::atomicWrite(self::path(), $php);
    }

    public static function ensureDataDir(): bool
    {
        return self::protect(self::dataDir());
    }

    /** Create a data directory that is unlisted, and unreadable from the web on Apache-like servers. */
    public static function protect(string $dir): bool
    {
        // Some plugins put uploads on a remote store (s3://…), where files cannot be locked or included.
        if ($dir === '' || str_contains($dir, '://') || (! is_dir($dir) && ! @mkdir($dir, 0755, true))) {
            return false;
        }
        foreach (DataDir::hasOwnParent($dir) ? [dirname($dir), $dir] : [$dir] as $folder) {
            foreach (['index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\nDeny from all\n"] as $name => $content) {
                if (! file_exists($folder.'/'.$name)) {
                    @file_put_contents($folder.'/'.$name, $content);
                }
            }
        }

        return is_writable($dir);
    }

    /** First line of every data file: PHP exits before the JSON if the web server serves it. */
    public const GUARD = "<?php exit; ?>\n";

    /**
     * Data files are .php with GUARD in front, so a server that ignores .htaccess (nginx)
     * executes them (empty output) instead of serving visitor IPs or the list.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function writeData(string $file, array $data): bool
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json !== false && self::atomicWrite($file, self::GUARD.$json);
    }

    /** @return array<array-key, mixed>|null */
    public static function decodeData(string $raw): ?array
    {
        if (str_starts_with($raw, self::GUARD)) {
            $raw = substr($raw, strlen(self::GUARD));
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Run $fn while holding an exclusive lock named $name (read-modify-write of shared files
     * across concurrent requests). Without a usable data directory it runs unlocked.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function withLock(string $name, callable $fn): mixed
    {
        $handle = self::ensureDataDir() ? @fopen(self::dataDir().'/lock-'.preg_replace('/[^a-z0-9_-]/', '', $name).'.php', 'c') : false;
        if ($handle === false) {
            return $fn();
        }
        try {
            flock($handle, LOCK_EX);

            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function atomicWrite(string $file, string $content): bool
    {
        if (! is_dir(dirname($file)) || ! is_writable(dirname($file))) {
            return false;
        }
        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            return false;
        }
        if (! @rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        return true;
    }
}
