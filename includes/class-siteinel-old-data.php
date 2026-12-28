<?php
/**
 * Moves the data of versions first released on GitHub out of wp-content.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\DataDir;

/**
 * Versions released on GitHub until December 2026 kept their data in wp-content/siteinel. It holds the site's key
 * for its Siteinel account and visitor addresses, so it is moved into the uploads folder and the old folder is
 * deleted. Nothing is ever written there.
 */
class Siteinel_Old_Data {

	/**
	 * The old folder. The only place that names it. Networks also shared a folder that the owner chose.
	 *
	 * @return string
	 */
	public static function dir() {
		return defined( 'SITEINEL_DATA_DIR' ) && DataDir::isNetwork() ? rtrim( SITEINEL_DATA_DIR, '/' ) : WP_CONTENT_DIR . '/siteinel';
	}

	/**
	 * Take over the old data, if there is any and it is this site's.
	 *
	 * @return bool Whether it was moved.
	 */
	public static function move() {
		$old = defined( 'SITEINEL_DATA_DIR' ) && ! DataDir::isNetwork() ? null : Config::load( self::dir() . '/config.php' );
		if ( null === $old ) {
			return false;
		}
		// All sites of a network shared the old folder. Its key belongs to the site it was connected as.
		$domain = (string) ( $old->values['domain'] ?? '' );
		if ( is_multisite() && ( '' === $domain ? ! is_main_site() : get_option( 'siteinel_domain' ) !== $domain ) ) {
			return false;
		}

		return DataDir::move( self::dir(), Config::dataDir() );
	}
}
