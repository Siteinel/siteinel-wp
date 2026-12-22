<?php
/**
 * Plugin settings with defaults.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\AiAgent\PathRules;
use Siteinel\WP\Core\Country\Countries;
use Siteinel\WP\Core\Decision\Plan;
use Siteinel\WP\Core\Ip\Cidr;

/**
 * Typed access to the plugin's options.
 */
class Siteinel_Settings {

	const PRIVACY_URL = 'https://siteinel.app/policies/privacy';

	/**
	 * Offer the site owner a text for their own privacy policy (Settings > Privacy > Policy Guide).
	 *
	 * @return void
	 */
	public static function suggest_privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . __( 'This site uses Siteinel to keep AI bots out. It checks the IP address, user agent and behavior of each visit on our own server. It does not track visitors and sets no tracking cookies. After somebody passes a captcha, the cookie "siteinel_allow" remembers this for about 30 minutes.', 'siteinel' ) . '</p>';
		if ( get_option( 'siteinel_connected' ) ) {
			$text .= '<p>' . __( 'Suspicious visits are reported to Siteinel (Excellent InGenuity LLC): IP address, user agent, page path and time, never cookies, form data or names. The reports are deleted after 90 days.', 'siteinel' )
				. ' <a href="' . esc_url( self::PRIVACY_URL ) . '">' . __( 'Privacy policy of Siteinel', 'siteinel' ) . '</a></p>';
		}
		wp_add_privacy_policy_content( 'Siteinel', wp_kses_post( $text ) );
	}

	/**
	 * Confirmed bots: show a hard challenge (default) or answer 403 (opt-in).
	 */
	const BLOCK_CONFIRMED = 'siteinel_block_confirmed';

	const IP_HEADER = 'siteinel_ip_header';

	/**
	 * Name of the header for the choice "custom".
	 */
	const IP_HEADER_NAME = 'siteinel_ip_header_name';

	/**
	 * Addresses and ranges a forwarded address is believed from, one per line.
	 */
	const TRUSTED_PROXIES = 'siteinel_trusted_proxies';

	/**
	 * Answer web search engines with 403. Off by default: they are let through.
	 */
	const BLOCK_SEARCH_ENGINES = 'siteinel_block_search_engines';

	/**
	 * URLs known AI user agents get 403 on, one robots.txt-style rule per line. Empty = check off.
	 */
	const AI_DISALLOWED_PATHS = 'siteinel_ai_disallowed_paths';

	/**
	 * Default: the whole site.
	 */
	const AI_DISALLOWED_PATHS_DEFAULT = '/';

	/**
	 * URLs open to AI, as exceptions to the above (the longer matching rule wins).
	 */
	const AI_ALLOWED_PATHS = 'siteinel_ai_allowed_paths';

	/**
	 * Watch how visitors behave and challenge the ones that act like bots. On by default.
	 */
	const BEHAVIOR_CHECK = 'siteinel_behavior_check';

	/**
	 * Refuse an address for a day after five wrong captchas. On by default.
	 */
	const BLOCK_FAILED_CAPTCHAS = 'siteinel_block_failed_captchas';

	/**
	 * Tell refused visitors who protects the site and where to appeal. Off: only "Access denied."
	 */
	const BLOCKED_PAGE = 'siteinel_blocked_page';

	/**
	 * ISO codes of the countries this site is closed to. Paid plans.
	 */
	const BLOCKED_COUNTRIES = 'siteinel_blocked_countries';

	/**
	 * Header in which the owner's proxy sends the visitor's country. Cloudflare's needs no setting.
	 */
	const COUNTRY_HEADER = 'siteinel_country_header';

	/**
	 * Show the AI visits box on the WordPress dashboard.
	 */
	const DASHBOARD_WIDGET = 'siteinel_dashboard_widget';

	/**
	 * Decoy URLs for AI agents (v1.1): off until the owner turns it on.
	 */
	const HONEYPOT = 'siteinel_honeypot';

	/**
	 * Visitor IP sources an admin can choose (behind a CDN or reverse proxy).
	 */
	const IP_HEADERS = array( '', 'none', 'cf-connecting-ip', 'true-client-ip', 'fastly-client-ip', 'x-sucuri-clientip', 'x-forwarded-for', 'x-real-ip', 'custom' );

	/**
	 * Register options with the Settings API.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			'siteinel',
			self::BLOCK_CONFIRMED,
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::BLOCK_SEARCH_ENGINES,
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::BEHAVIOR_CHECK,
			array(
				'type'              => 'boolean',
				'default'           => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::BLOCK_FAILED_CAPTCHAS,
			array(
				'type'              => 'boolean',
				'default'           => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::BLOCKED_PAGE,
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::DASHBOARD_WIDGET,
			array(
				'type'              => 'boolean',
				'default'           => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::HONEYPOT,
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			'siteinel',
			self::IP_HEADER,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_ip_header' ),
			)
		);
		register_setting(
			'siteinel',
			self::IP_HEADER_NAME,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_header_name' ),
			)
		);
		register_setting(
			'siteinel',
			self::BLOCKED_COUNTRIES,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( Countries::class, 'codes' ),
			)
		);
		register_setting(
			'siteinel',
			self::COUNTRY_HEADER,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_header_name' ),
			)
		);
		register_setting(
			'siteinel',
			self::TRUSTED_PROXIES,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_trusted_proxies' ),
			)
		);
		register_setting(
			'siteinel',
			self::AI_DISALLOWED_PATHS,
			array(
				'type'              => 'string',
				'default'           => self::AI_DISALLOWED_PATHS_DEFAULT,
				'sanitize_callback' => array( __CLASS__, 'sanitize_path_rules' ),
			)
		);
		register_setting(
			'siteinel',
			self::AI_ALLOWED_PATHS,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_path_rules' ),
			)
		);
	}

	/**
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_ip_header( $value ) {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';

		return in_array( $value, self::IP_HEADERS, true ) ? $value : '';
	}

	/**
	 * Header the visitor IP is read from ('' = find out, see VisitorAddress; 'none' = REMOTE_ADDR).
	 *
	 * @return string
	 */
	public static function ip_header() {
		return self::sanitize_ip_header( get_option( self::IP_HEADER, '' ) );
	}

	/**
	 * @param mixed $value Submitted value, such as "X-Client-IP".
	 * @return string
	 */
	public static function sanitize_header_name( $value ) {
		$value = is_string( $value ) ? strtolower( trim( $value, " \t\r\n:" ) ) : '';

		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $value ) ? $value : '';
	}

	/**
	 * Name of the header for the choice "custom".
	 *
	 * @return string
	 */
	public static function ip_header_name() {
		return self::sanitize_header_name( get_option( self::IP_HEADER_NAME, '' ) );
	}

	/**
	 * The source the gate uses: '' (find out), 'none' or the name of a header.
	 *
	 * @return string
	 */
	public static function visitor_header() {
		$source = self::ip_header();

		return 'custom' === $source ? self::ip_header_name() : $source;
	}

	/**
	 * One address or range per line. What is neither is left out, with a message.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_trusted_proxies( $value ) {
		$proxies = array();
		$wrong   = array();
		foreach ( preg_split( '/[\s,]+/', is_string( $value ) ? $value : '', -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $entry ) {
			$range = Cidr::tryParse( $entry );
			// "Everybody" would let any visitor choose an address.
			if ( null === $range || str_ends_with( $range->toString(), '/0' ) ) {
				$wrong[] = $entry;
			} else {
				$proxies[] = $range->toString();
			}
		}
		// WordPress cleans a new option twice: say it once.
		if ( array() !== $wrong && function_exists( 'add_settings_error' ) && ! in_array( 'siteinel_trusted_proxies', array_column( get_settings_errors( 'siteinel' ), 'code' ), true ) ) {
			/* translators: %s: what was typed, separated by commas */
			add_settings_error( 'siteinel', 'siteinel_trusted_proxies', sprintf( __( 'Left out of the trusted proxies, because it is not an IP address or range: %s', 'siteinel' ), esc_html( implode( ', ', array_slice( $wrong, 0, 10 ) ) ) ) );
		}

		return implode( "\n", array_slice( array_unique( $proxies ), 0, 200 ) );
	}

	/**
	 * Addresses and ranges a forwarded address is believed from.
	 *
	 * @return list<string>
	 */
	public static function trusted_proxies() {
		$proxies = get_option( self::TRUSTED_PROXIES, '' );

		return is_string( $proxies ) && '' !== $proxies ? explode( "\n", $proxies ) : array();
	}

	/**
	 * One rule per line: trimmed, unique, starting with "/" (or "*").
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_path_rules( $value ) {
		$rules = array();
		foreach ( preg_split( '/[\r\n]+/', is_string( $value ) ? $value : '' ) ?: array() as $line ) {
			$rule = (string) preg_replace( '/[\x00-\x1f\x7f]/', '', trim( $line ) );
			if ( '' !== $rule ) {
				$rules[] = in_array( $rule[0], array( '/', '*' ), true ) ? $rule : '/' . $rule;
			}
		}

		return implode( "\n", array_unique( $rules ) );
	}

	/**
	 * URLs known AI user agents may not use.
	 *
	 * @return list<string>
	 */
	public static function ai_disallowed_paths() {
		return self::path_rules( self::AI_DISALLOWED_PATHS, self::AI_DISALLOWED_PATHS_DEFAULT );
	}

	/**
	 * URLs open to AI: the owner's, and the files the plugin serves to AI (see Siteinel_Files).
	 *
	 * @return list<string>
	 */
	public static function ai_open_paths() {
		return array_values( array_unique( array( ...self::ai_allowed_paths(), ...( class_exists( 'Siteinel_Files' ) ? Siteinel_Files::open_paths() : array() ) ) ) );
	}

	/**
	 * Whether AI bots may open a path from the domain root: the longer rule wins, an open one on a tie.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function ai_may_open( $path ) {
		$closed = ( new PathRules( self::ai_disallowed_paths() ) )->longestMatch( $path );

		return 0 === $closed || ( new PathRules( self::ai_open_paths() ) )->longestMatch( $path ) >= $closed;
	}

	/**
	 * URLs open to AI, as the owner wrote them.
	 *
	 * @return list<string>
	 */
	public static function ai_allowed_paths() {
		return self::path_rules( self::AI_ALLOWED_PATHS, '' );
	}

	/**
	 * @param string $option        Option name.
	 * @param string $default_rules Rules used until the option is saved.
	 * @return list<string>
	 */
	private static function path_rules( $option, $default_rules ) {
		$rules = self::sanitize_path_rules( get_option( $option, $default_rules ) );

		return '' === $rules ? array() : explode( "\n", $rules );
	}

	/**
	 * Whether visitors that behave like a bot get a captcha.
	 *
	 * @return bool
	 */
	public static function behavior_check() {
		return (bool) get_option( self::BEHAVIOR_CHECK, true );
	}

	/**
	 * Whether an address is refused for a day after five wrong captchas.
	 *
	 * @return bool
	 */
	public static function block_failed_captchas() {
		return (bool) get_option( self::BLOCK_FAILED_CAPTCHAS, true );
	}

	/**
	 * Whether refused visitors get the page of Siteinel instead of one line of text. Off until the owner
	 * turns it on: it names Siteinel and links to it.
	 *
	 * @return bool
	 */
	public static function blocked_page() {
		return (bool) get_option( self::BLOCKED_PAGE, false );
	}

	/**
	 * Countries this site is closed to, as the owner chose them.
	 *
	 * @return list<string> ISO codes.
	 */
	public static function blocked_countries() {
		return Countries::codes( get_option( self::BLOCKED_COUNTRIES, array() ) );
	}

	/**
	 * Whether Siteinel's server sends this site the file with the countries of addresses.
	 *
	 * @return bool
	 */
	public static function has_country_file() {
		return ( Plan::tryFrom( (string) get_option( 'siteinel_plan', 'no_account' ) ) ?? Plan::NoAccount )->hasCountryFile();
	}

	/**
	 * @return string
	 */
	public static function country_header() {
		return self::sanitize_header_name( get_option( self::COUNTRY_HEADER, '' ) );
	}

	/**
	 * @return bool
	 */
	public static function dashboard_widget() {
		return (bool) get_option( self::DASHBOARD_WIDGET, true );
	}

	/**
	 * Whether confirmed bots get 403 instead of a hard challenge.
	 *
	 * @return bool
	 */
	public static function block_confirmed() {
		return (bool) get_option( self::BLOCK_CONFIRMED, false );
	}

	/**
	 * Whether the owner chose to refuse web search engines.
	 *
	 * @return bool
	 */
	public static function block_search_engines() {
		return (bool) get_option( self::BLOCK_SEARCH_ENGINES, false );
	}

	/**
	 * Whether the decoy URLs are served.
	 *
	 * @return bool
	 */
	public static function honeypot() {
		return (bool) get_option( self::HONEYPOT, false );
	}
}
