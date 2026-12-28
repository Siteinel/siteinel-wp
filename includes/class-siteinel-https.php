<?php
/**
 * Https for every visitor.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Gate;

/**
 * Tells the gate which host may be redirected to https, and the owner when the site has none.
 *
 * A proxy that does not say how the visitor came makes every request look like http, and a redirect
 * would then never end. So the redirect starts only once an administrator's own https visit was
 * recognised as one, and stops when their visit no longer is. The login and admin pages are never
 * redirected by the gate, so an administrator can always get there.
 */
class Siteinel_Https {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'learn' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * @return bool Whether the site's own address is https.
	 */
	private static function site_uses_https() {
		return 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && 'https' === wp_parse_url( site_url(), PHP_URL_SCHEME );
	}

	/**
	 * Keep the gate's https host in step with what this administrator's request shows.
	 *
	 * @return void
	 */
	public static function learn() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$config = Config::load();
		if ( null === $config ) {
			return;
		}
		$host = '';
		if ( self::site_uses_https() && Gate::isHttps( $_SERVER ) && null === wp_parse_url( home_url(), PHP_URL_PORT ) ) {
			$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		}
		if ( $host !== ( $config->values['https_host'] ?? '' ) ) {
			Config::write( array( 'https_host' => $host ) );
		}
	}

	/**
	 * Only on Siteinel's own screen: the site is protected, and nothing here is urgent.
	 *
	 * @return void
	 */
	public static function render_notice() {
		if ( ! Siteinel_Notices::on_own_screen() || ( self::site_uses_https() && Gate::isHttps( $_SERVER ) ) ) {
			return;
		}
		$text = self::site_uses_https()
			? __( 'Siteinel cannot tell that you are using https, so it does not redirect http visitors and serves no decoys. Ask your host or CDN to send the X-Forwarded-Proto header.', 'siteinel' )
			: __( 'Siteinel needs https. Until this site uses it, bots are still blocked, but visitors are not redirected to https and no decoys are served. Install a certificate at your host, then change both addresses under Settings → General to https.', 'siteinel' );
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
	}
}
