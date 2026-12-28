<?php

/**
 * Unit test bootstrap: no WordPress install. WP functions are stubbed per test with Brain Monkey;
 * the few WP classes the plugin instantiates get minimal stand-ins here.
 */

require dirname(__DIR__).'/vendor/autoload.php';

define('ABSPATH', __DIR__.'/');
define('WPINC', 'wp-includes');
define('SITEINEL_VERSION', '1.0.0-test');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
define('SITEINEL_DATA_DIR', sys_get_temp_dir().'/siteinel-wp-tests-'.getmypid());
define('WP_CONTENT_DIR', sys_get_temp_dir().'/siteinel-wp-content-'.getmypid());
define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR.'/mu-plugins');
register_shutdown_function(static fn () => exec('rm -rf '.escapeshellarg(WP_CONTENT_DIR)));

if (! class_exists('WP_Error')) {
    require __DIR__.'/Stubs/WP_Error.php';
}

foreach (['includes/class-siteinel-api-client.php', 'includes/class-siteinel-autoloader.php', 'includes/class-siteinel-settings.php', 'includes/class-siteinel-notices.php', 'includes/class-siteinel-old-data.php', 'includes/class-siteinel-network.php', 'includes/class-siteinel-core-bridge.php', 'includes/class-siteinel-gate-sync.php', 'includes/class-siteinel-early-loader.php', 'includes/class-siteinel-state-store.php', 'includes/class-siteinel-wp-transport.php', 'includes/class-siteinel-sync.php', 'includes/class-siteinel-transient-nonce-store.php', 'includes/class-siteinel-push-receiver.php', 'includes/class-siteinel-behavior.php', 'includes/class-siteinel-escalation.php', 'includes/class-siteinel-admin-tools.php', 'includes/class-siteinel-honeypot.php', 'includes/class-siteinel-help.php', 'includes/class-siteinel-ajax-guard.php', 'includes/class-siteinel-content-guard.php', 'includes/class-siteinel-https.php', 'includes/class-siteinel-challenge-preview.php', 'includes/class-siteinel-robots.php', 'includes/class-siteinel-files.php', 'includes/class-siteinel-activity.php', 'admin/class-siteinel-admin.php', 'public/class-siteinel-public.php'] as $file) {
    require_once dirname(__DIR__).'/'.$file;
}

require_once __DIR__.'/Support/QueueTransport.php';
