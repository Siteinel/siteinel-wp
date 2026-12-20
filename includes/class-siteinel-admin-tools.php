<?php
/**
 * Settings-screen actions: push test and the no-account upgrade prompt.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\ApiException;

/**
 * Push test (paid plans): asks the App to send a signed test push to this site and shows what
 * happened, with a help link. It only diagnoses; it never changes other plugins' settings.
 */
class Siteinel_Admin_Tools {

	/**
	 * Where owners create or open their account. A plain link: WordPress.org allows it on our own screen.
	 */
	const ACCOUNT_URL = 'https://siteinel.app';

	const PUSH_TEST_TRANSIENT = 'siteinel_push_test_result';

	const UPGRADE_DISMISSED_META = 'siteinel_upgrade_dismissed';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_post_siteinel_push_test', array( __CLASS__, 'handle_push_test' ) );
		add_action( 'admin_post_siteinel_dismiss_upgrade', array( __CLASS__, 'handle_dismiss_upgrade' ) );
	}

	/**
	 * @return void
	 */
	public static function handle_push_test() {
		self::guard( 'siteinel_push_test' );
		set_transient( self::PUSH_TEST_TRANSIENT, self::run_push_test(), 10 * MINUTE_IN_SECONDS );
		self::back( '&tab=connection#siteinel-push' );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function run_push_test() {
		try {
			return Siteinel_Sync::client()->pushTest( Siteinel_Push_Receiver::url() );
		} catch ( ApiException $e ) {
			return array(
				'ok'     => false,
				'error'  => $e->error,
				'detail' => $e->isPlanRequired()
					? __( 'Push updates are part of the paid plans.', 'siteinel' )
					: __( 'Siteinel could not be reached to start the test. Protection keeps running on the local list.', 'siteinel' ),
			);
		}
	}

	/**
	 * @return void
	 */
	public static function handle_dismiss_upgrade() {
		self::guard( 'siteinel_dismiss_upgrade' );
		update_user_meta( get_current_user_id(), self::UPGRADE_DISMISSED_META, SITEINEL_VERSION );
		self::back();
	}

	/**
	 * After each version update, no-account installs see a dismissible prompt for the free account.
	 *
	 * @return bool
	 */
	public static function show_upgrade_prompt() {
		if ( get_option( 'siteinel_connected' ) ) {
			return false;
		}

		return SITEINEL_VERSION !== (string) get_user_meta( get_current_user_id(), self::UPGRADE_DISMISSED_META, true );
	}

	/**
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'siteinel' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * @param string $tab Rest of the address: the tab to open.
	 * @return void
	 */
	private static function back( $tab = '' ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=siteinel' . $tab ) );
		exit;
	}
}
