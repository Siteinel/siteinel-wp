<?php
/**
 * Second look at admin-ajax.php and admin-post.php once WordPress knows who is logged in.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Gate;

/**
 * The early gate runs before WordPress can check a login, so on these two URLs it lets a request
 * with a login cookie through. Anyone can send such a cookie: when WordPress finds no logged-in
 * user behind it, the request is judged here, before any plugin's handler runs.
 */
class Siteinel_Ajax_Guard {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'enforce' ), 0 );
	}

	/**
	 * @return void
	 */
	public static function enforce() {
		if ( is_user_logged_in() ) {
			return;
		}
		$response = self::judge( wp_unslash( $_SERVER ), wp_unslash( $_COOKIE ), wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the gate reads only its own challenge fields.
		if ( null !== $response ) {
			Gate::emit( $response, is_ssl() );
		}
	}

	/**
	 * The gate's answer to a logged-out request whose login cookie made the early gate stand back.
	 *
	 * @param array<string, mixed> $server  $_SERVER.
	 * @param array<string, mixed> $cookies $_COOKIE.
	 * @param array<string, mixed> $post    $_POST.
	 * @return \Siteinel\WP\Gate\Response|null
	 */
	public static function judge( array $server, array $cookies, array $post ) {
		if ( ! Gate::isPublicAdminUrl( $server ) || ! Gate::claimsLogin( $cookies ) ) {
			return null; // Not one of the two URLs, or already judged by the early gate.
		}
		$cookies = array_filter( $cookies, static fn ( $name ): bool => ! Gate::claimsLogin( array( $name => '' ) ), ARRAY_FILTER_USE_KEY );

		return Gate::fromGlobals( $server, $cookies, $post, (int) floor( microtime( true ) * 1000 ) );
	}
}
