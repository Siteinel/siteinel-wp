<?php
/**
 * Entry point from WordPress into the bundled siteinel/core.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\IpList\Policy;

/**
 * Loads core early (plugins_loaded, priority 0) and exposes what the gate needs.
 * Enforcement itself is wired by the early gate (SI-090); this class only guarantees
 * the shared logic is available and reports when it is not.
 */
class Siteinel_Core_Bridge {

	/**
	 * Whether the bundled core is loadable.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( Policy::class );
	}

	/**
	 * Bundled default cut-offs (a signed list may deliver newer ones).
	 *
	 * @return Policy
	 */
	public static function default_policy() {
		return Policy::defaults();
	}

	/**
	 * Hooked on plugins_loaded: surface a broken bundle to admins instead of failing silently.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::available() ) {
			do_action( 'siteinel_core_loaded' );
			return;
		}
		add_action(
			'admin_notices',
			static function () {
				if ( ! Siteinel_Notices::fit_here() ) {
					return;
				}
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Siteinel: the bundled core library is missing. Reinstall the plugin.', 'siteinel' ) . '</p></div>';
			}
		);
	}
}
