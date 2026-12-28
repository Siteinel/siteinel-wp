<?php

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Gate;

/**
 * Standalone gate entry. Loaded by the MU-plugin loader or the advanced-cache drop-in (early
 * boot), and by the main plugin as a late fallback. Plain PHP only: WordPress is not loaded yet.
 */
if (! defined('ABSPATH')) {
    exit;
}
if (defined('SITEINEL_GATE_RAN') || PHP_SAPI === 'cli') {
    return;
}
require_once dirname(__DIR__).'/includes/class-siteinel-autoloader.php';
Siteinel_Autoloader::register(dirname(__DIR__).'/lib/siteinel-core');

if (! is_file(Config::path())) {
    return; // The early loader does not know this site's folder (yet): the main plugin asks WordPress.
}
define('SITEINEL_GATE_RAN', true);

// phpcs:disable WordPress.Security -- WordPress has not loaded, so there are no nonces and no helpers. A captcha answer carries its own signed token, and Gate checks every value.
$siteinel_response = Gate::fromGlobals($_SERVER, $_COOKIE, $_POST, (int) floor(microtime(true) * 1000));

if ($siteinel_response !== null) {
    Gate::emit($siteinel_response, (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
}
