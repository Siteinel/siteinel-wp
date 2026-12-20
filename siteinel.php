<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              https://siteinel.app
 * @since             1.0.0
 * @package           Siteinel
 *
 * @wordpress-plugin
 * Plugin Name:       Siteinel
 * Plugin URI:        https://siteinel.app/
 * Description:       Block and challenge AI bots before they read your site. A service by Excellent InGenuity LLC.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.4
 * Author:            Excellent InGenuity LLC
 * Author URI:        https://excellentingenuity.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       siteinel
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Currently plugin version.
 * Uses SemVer - https://semver.org
 */
define( 'SITEINEL_VERSION', '1.1.0' );

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-siteinel-activator.php
 */
function activate_siteinel() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-siteinel-activator.php';
	Siteinel_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-siteinel-deactivator.php
 */
function deactivate_siteinel() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-siteinel-deactivator.php';
	Siteinel_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'activate_siteinel' );
register_deactivation_hook( __FILE__, 'deactivate_siteinel' );

/**
 * Bundled siteinel/core (prefixed as Siteinel\WP\Core) — loaded before anything uses it.
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-siteinel-autoloader.php';
Siteinel_Autoloader::register( plugin_dir_path( __FILE__ ) . 'lib/siteinel-core' );

/**
 * Request gate. Normally already run by the MU-plugin loader or advanced-cache drop-in;
 * this late fallback covers sites where neither is installed (it is a no-op if it ran).
 */
require_once plugin_dir_path( __FILE__ ) . 'gate/bootstrap.php';

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-siteinel.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function run_siteinel() {

	$plugin = new Siteinel();
	$plugin->run();

}
run_siteinel();
