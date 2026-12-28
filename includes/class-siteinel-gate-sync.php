<?php
/**
 * Keeps the early gate's file config in step with WordPress settings.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Storage;

/**
 * The gate runs before the database is available, so it reads config.php in the data folder (DataDir).
 * This class writes that file from the plugin's options.
 */
class Siteinel_Gate_Sync {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'siteinel_activate', array( __CLASS__, 'sync' ) );
		add_action( 'init', array( __CLASS__, 'ensure' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'siteinel_connected', array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::BLOCK_CONFIRMED, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::BLOCK_CONFIRMED, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::BLOCK_SEARCH_ENGINES, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::BLOCK_SEARCH_ENGINES, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::BEHAVIOR_CHECK, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::BEHAVIOR_CHECK, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::BLOCK_FAILED_CAPTCHAS, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::BLOCK_FAILED_CAPTCHAS, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::BLOCKED_PAGE, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::BLOCKED_PAGE, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_siteinel_plan', array( __CLASS__, 'sync' ) );
		add_action( 'add_option_siteinel_plan', array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::IP_HEADER, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::IP_HEADER, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::IP_HEADER_NAME, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::IP_HEADER_NAME, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::TRUSTED_PROXIES, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::TRUSTED_PROXIES, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::AI_DISALLOWED_PATHS, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::AI_DISALLOWED_PATHS, array( __CLASS__, 'sync' ) );
		add_action( 'update_option_' . Siteinel_Settings::AI_ALLOWED_PATHS, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . Siteinel_Settings::AI_ALLOWED_PATHS, array( __CLASS__, 'sync' ) );
		foreach ( array( Siteinel_Settings::BLOCKED_COUNTRIES, Siteinel_Settings::COUNTRY_HEADER ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'sync' ) );
			add_action( 'add_option_' . $option, array( __CLASS__, 'sync' ) );
		}
		add_action( 'update_option_siteinel_domain', array( __CLASS__, 'sync' ) );
		add_action( 'siteinel_deactivate', array( __CLASS__, 'disable' ) );
	}

	/**
	 * Create the config and the database when they are missing. WordPress runs activation hooks
	 * only on activation, not when an active plugin is updated, copied to a new server or restored
	 * without its data folder, and without a config the gate lets every request through.
	 *
	 * @return void
	 */
	public static function ensure() {
		if ( ! self::incomplete() ) {
			return;
		}
		// One request does it: a second would replace the site secret the first just wrote.
		Config::withLock(
			'setup',
			static function (): void {
				clearstatcache();
				if ( ! self::incomplete() ) {
					return;
				}
				if ( null === Config::load() ) {
					Siteinel_Old_Data::move();
					self::sync();
				}
				if ( null === Config::load() ) {
					return; // Not writable: render_notice() tells the owner.
				}
				Storage::setUp( SITEINEL_VERSION );
				Siteinel_Early_Loader::install_for_site(); // It names the data folder.
				// The App's list did not survive: do not wait for the plan's next scheduled one.
				if ( get_option( 'siteinel_connected' ) && null === Storage::ipList()->load() ) {
					Siteinel_Sync::queue_pull();
				}
			}
		);
	}

	/**
	 * @return bool
	 */
	private static function incomplete() {
		$config = Config::load();

		return null === $config || Storage::needsSetup( $config, SITEINEL_VERSION );
	}

	/**
	 * Tell the owner when protection is off because the config cannot be stored.
	 *
	 * @return void
	 */
	public static function render_notice() {
		if ( Siteinel_Notices::fit_here() && null === Config::load() ) {
			/* translators: %s: directory path */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Siteinel is not protecting this site: it cannot write to %s. Make that folder writable.', 'siteinel' ), Config::dataDir() ) ) . '</p></div>';
		}
	}

	/**
	 * Write the current settings (keeps the existing site secret).
	 *
	 * @return void
	 */
	public static function sync() {
		Config::write(
			array(
				'plan'                  => (string) get_option( 'siteinel_plan', 'no_account' ),
				'block_confirmed'       => Siteinel_Settings::block_confirmed(),
				'block_search_engines'  => Siteinel_Settings::block_search_engines(),
				'behavior_check'        => Siteinel_Settings::behavior_check(),
				'block_failed_captchas' => Siteinel_Settings::block_failed_captchas(),
				'blocked_page'          => Siteinel_Settings::blocked_page(),
				'ip_header'             => Siteinel_Settings::visitor_header(),
				'trusted_proxies'       => Siteinel_Settings::trusted_proxies(),
				'ai_disallowed_paths'   => Siteinel_Settings::ai_disallowed_paths(),
				'ai_allowed_paths'      => Siteinel_Settings::ai_open_paths(),
				'blocked_countries'     => Siteinel_Settings::blocked_countries(),
				'country_header'        => Siteinel_Settings::country_header(),
				'enabled'               => true,
				'domain'                => (string) get_option( 'siteinel_domain', '' ),
				'plugin_version'        => SITEINEL_VERSION,
			)
		);
	}

	/**
	 * Turn the gate off without deleting its secret or list (re-activation resumes).
	 *
	 * @return void
	 */
	public static function disable() {
		Config::write( array( 'enabled' => false ) );
	}
}
