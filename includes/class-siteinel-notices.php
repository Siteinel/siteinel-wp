<?php
/**
 * Where Siteinel may show a notice.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices stay away from other screens of wp-admin. Only what stops protection is also shown on the
 * dashboard and the list of plugins; everything else waits on Siteinel's own screen.
 */
class Siteinel_Notices {

	const OWN_SCREEN = 'settings_page_siteinel';

	/**
	 * For problems that stop protection.
	 *
	 * @return bool
	 */
	public static function fit_here() {
		return self::is_screen( array( self::OWN_SCREEN, 'dashboard', 'plugins' ) );
	}

	/**
	 * For everything else.
	 *
	 * @return bool
	 */
	public static function on_own_screen() {
		return self::is_screen( array( self::OWN_SCREEN ) );
	}

	/**
	 * @param list<string> $ids Screen ids.
	 * @return bool
	 */
	private static function is_screen( array $ids ) {
		$screen = get_current_screen();

		return null !== $screen && in_array( $screen->id, $ids, true ) && current_user_can( 'manage_options' );
	}
}
