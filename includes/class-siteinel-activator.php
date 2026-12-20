<?php

/**
 * Fired during plugin activation
 *
 * @link       https://siteinel.app
 * @since      1.0.0
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since      1.0.0
 * @package    Siteinel
 * @subpackage Siteinel/includes
 * @author     Excellent InGenuity LLC
 */
class Siteinel_Activator {

	/**
	 * Plugin activate hook. Components (early gate installer, schedules) attach to
	 * the `siteinel_activate` action so this class stays a thin entry point.
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		do_action( 'siteinel_activate' );
	}

}
