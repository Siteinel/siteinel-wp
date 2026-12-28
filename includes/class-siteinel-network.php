<?php
/**
 * Networks of sites (multisite).
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Database;
use Siteinel\WP\Gate\DataDir;

/**
 * An account belongs to one domain. Every site of a network has the protection without an account, until it is
 * connected itself, with a setup code for its own domain. This class makes sure that no site uses the account
 * of another one: not when a site was copied together with its settings and files, and not before WordPress
 * has loaded.
 */
class Siteinel_Network {

	const NOTED = 'siteinel_sites_noted';

	/**
	 * What a connection leaves in a site's options.
	 */
	const ACCOUNT_OPTIONS = array( 'siteinel_connected', 'siteinel_domain', 'siteinel_domain_id', 'siteinel_plan', 'siteinel_key_id', 'siteinel_secret', 'siteinel_app_keys', 'siteinel_sync_status', 'siteinel_egress_ips' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'check_account' ), 5 ); // Before Siteinel_Gate_Sync::ensure().
		add_action( 'wp_initialize_site', array( __CLASS__, 'note_new_site' ) );
	}

	/**
	 * Drop an account that was made for another domain, with everything that came with it. The site goes on
	 * with the protection without an account. Its own settings stay.
	 *
	 * @return void
	 */
	public static function check_account() {
		$site   = get_site();
		$config = Config::load();
		if ( null === $site || null === $config ) {
			return;
		}
		if ( get_option( 'siteinel_connected' ) ) {
			$hosts = array( $site->domain, (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
			$mine  = self::is_for( (string) get_option( 'siteinel_domain', '' ), $hosts );
		} else {
			$mine = null === ( $config->values['credentials'] ?? null );
		}
		if ( $mine ) {
			return;
		}
		foreach ( self::ACCOUNT_OPTIONS as $option ) {
			delete_option( $option );
		}
		// The list, the secret and the visitors of the other site go too. ensure() starts a new folder.
		Database::close();
		DataDir::delete( Config::dataDir() );
		delete_option( DataDir::KEY_OPTION );
	}

	/**
	 * Whether an account made for this domain fits one of these hosts. WordPress sees www.example.com and
	 * example.com as one site.
	 *
	 * @param string       $domain Domain of the account.
	 * @param list<string> $hosts  Hosts of the site.
	 * @return bool
	 */
	public static function is_for( $domain, array $hosts ) {
		$plain = static fn ( string $host ): string => (string) preg_replace( '/^www\.|:\d+$/', '', strtolower( $host ) );

		return '' !== $domain && in_array( $plain( $domain ), array_map( $plain, $hosts ), true );
	}

	/**
	 * In a network with sites in folders, tell the early check which folders are other sites. Without that it
	 * would take example.com/shop/ for a page of example.com, and use the settings and plan of that site.
	 *
	 * @param string $main_dir Data folder of the main site.
	 * @return void
	 */
	public static function note_folder_sites( $main_dir ) {
		if ( ! is_multisite() || is_subdomain_install() || get_site_transient( self::NOTED ) === $main_dir ) {
			return;
		}
		foreach ( get_sites( array( 'number' => 0 ) ) as $site ) {
			self::note( $main_dir, $site );
		}
		set_site_transient( self::NOTED, $main_dir, DAY_IN_SECONDS );
	}

	/**
	 * @param WP_Site $site The new site.
	 * @return void
	 */
	public static function note_new_site( $site ) {
		if ( ! is_subdomain_install() ) {
			self::note( Siteinel_Early_Loader::main_data_dir(), $site );
		}
	}

	/**
	 * @param string  $main_dir Data folder of the main site.
	 * @param WP_Site $site     Site.
	 * @return void
	 */
	private static function note( $main_dir, $site ) {
		if ( '/' !== $site->path && ! DataDir::isNoted( $main_dir, $site->domain, $site->path ) ) {
			DataDir::noteSite( $main_dir, $site->domain, $site->path, '' ); // '': known, and without a data folder.
		}
	}
}
