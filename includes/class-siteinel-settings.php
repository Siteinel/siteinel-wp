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
	const IP_HEADERS = array( '', 'cf-connecting-ip', 'x-forwarded-for', 'x-real-ip' );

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
	 * Header the visitor IP is read from ('' = REMOTE_ADDR).
	 *
	 * @return string
	 */
	public static function ip_header() {
		return self::sanitize_ip_header( get_option( self::IP_HEADER, '' ) );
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
	 * URLs open to AI.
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
