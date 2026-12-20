<?php

use Siteinel\WP\Gate\Gate;

/**
 * Standalone gate entry. Loaded by the MU-plugin loader or the advanced-cache drop-in (early
 * boot), and by the main plugin as a late fallback. Plain PHP only: WordPress is not loaded yet.
 */
if (! defined('ABSPATH') || defined('SITEINEL_GATE_RAN') || PHP_SAPI === 'cli') {
    return;
}
define('SITEINEL_GATE_RAN', true);

require_once dirname(__DIR__).'/includes/class-siteinel-autoloader.php';
Siteinel_Autoloader::register(dirname(__DIR__).'/lib/siteinel-core');

$siteinel_response = Gate::fromGlobals($_SERVER, $_COOKIE, $_POST, (int) floor(microtime(true) * 1000));

if ($siteinel_response !== null) {
    Gate::emit($siteinel_response, (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
}
