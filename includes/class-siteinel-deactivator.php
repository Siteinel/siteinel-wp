<?php

/**
 * Fired during plugin deactivation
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
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @since      1.0.0
 * @package    Siteinel
 * @subpackage Siteinel/includes
 * @author     Excellent InGenuity LLC
 */
class Siteinel_Deactivator {

	/**
	 * Plugin deactivate hook. Components (early gate installer, schedules) attach to
	 * the `siteinel_deactivate` action so this class stays a thin entry point.
	 *
	 * @since    1.0.0
	 */
	public static function deactivate() {
		do_action( 'siteinel_deactivate' );
	}

}
