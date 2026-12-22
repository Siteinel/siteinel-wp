<?php
/**
 * Files for AI that the plugin can serve itself: llms.txt, and the catalog that points AI clients to the
 * site's MCP server. Both follow the settings on every request, so they never need updating.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\AiAgent\PathRules;
use Siteinel\WP\Gate\Config;

/**
 * A file of the same name on the server always wins: the web server sends it before WordPress runs.
 */
class Siteinel_Files {

	const ACTION = 'siteinel_files';

	/**
	 * Whether the plugin serves /llms.txt.
	 */
	const LLMS = 'siteinel_llms_serve';

	/**
	 * The owner's own text at the top of llms.txt.
	 */
	const LLMS_INTRO = 'siteinel_llms_intro';

	/**
	 * Whether the plugin serves /.well-known/ai-catalog.json for the MCP server of the site.
	 */
	const CATALOG = 'siteinel_ai_catalog';

	const CATALOG_PATH = '/.well-known/ai-catalog.json';

	/**
	 * Route of the default server of the WordPress MCP Adapter, under the REST API.
	 */
	const MCP_ROUTE = 'mcp/mcp-adapter-default-server';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		// Before the honeypot, which runs last.
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 1 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_gate_open' ) );
		foreach ( array( self::LLMS, self::CATALOG ) as $option ) {
			add_action( 'update_option_' . $option, array( 'Siteinel_Gate_Sync', 'sync' ) );
			add_action( 'add_option_' . $option, array( 'Siteinel_Gate_Sync', 'sync' ) );
		}
	}

	/**
	 * Whether the plugin serves llms.txt.
	 *
	 * @return bool
	 */
	public static function llms_on() {
		return (bool) get_option( self::LLMS, false );
	}

	/**
	 * Whether the site has an MCP server that a catalog can point to: that of the WordPress MCP Adapter.
	 *
	 * @return bool
	 */
	public static function has_mcp() {
		return class_exists( 'WP\\MCP\\Core\\McpAdapter' );
	}

	/**
	 * Whether the plugin serves the catalog. Only at the top of the domain, and only with an MCP server.
	 *
	 * @return bool
	 */
	public static function catalog_on() {
		return (bool) get_option( self::CATALOG, false ) && self::has_mcp() && '' === Siteinel_Help::subfolder();
	}

	/**
	 * Paths the plugin serves to AI bots, from the domain root. They are open to them, whatever is closed.
	 *
	 * @return list<string>
	 */
	public static function open_paths() {
		$paths = array();
		if ( self::llms_on() ) {
			$paths[] = Siteinel_Help::subfolder() . '/llms.txt';
		}
		if ( self::catalog_on() ) {
			$paths[] = self::CATALOG_PATH;
		}

		return $paths;
	}

	/**
	 * The gate reads the URLs open to AI from its config. An MCP server comes and goes with its plugin,
	 * without any setting of ours changing, so the next admin page brings the config up to date.
	 *
	 * @return void
	 */
	public static function keep_gate_open() {
		$config = Config::load();
		if ( null !== $config && ( $config->values['ai_allowed_paths'] ?? array() ) !== Siteinel_Settings::ai_open_paths() ) {
			Siteinel_Gate_Sync::sync();
		}
	}

	/**
	 * Answer for one of the files, and stop.
	 *
	 * @return void
	 */
	public static function serve() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared.
		$path = rtrim( PathRules::normalizePath( $uri ), '/' );
		if ( self::llms_on() && Siteinel_Help::subfolder() . '/llms.txt' === $path ) {
			self::send( 'text/plain; charset=utf-8', self::llms_txt() );
		}
		if ( self::catalog_on() && self::CATALOG_PATH === $path ) {
			self::send( 'application/ai-catalog+json', (string) wp_json_encode( self::catalog(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
		}
	}

	/**
	 * The owner's text, then the pages and posts that AI bots may open.
	 *
	 * @return string
	 */
	public static function llms_txt() {
		$intro = trim( (string) get_option( self::LLMS_INTRO, '' ) );
		$text  = Siteinel_Help::llms_txt( true );
		if ( '' === $intro ) {
			return $text;
		}
		// The owner's text comes after the title, which llms.txt wants on the first line.
		$lines = explode( "\n", $text, 2 );

		return $lines[0] . "\n\n" . $intro . "\n" . ( $lines[1] ?? '' );
	}

	/**
	 * The AI Catalog of SEP-2127, with the Server Card of the MCP server inline.
	 *
	 * @return array<string, mixed>
	 */
	public static function catalog() {
		$host = self::domain();

		return array(
			'specVersion' => '1.0',
			'entries'     => array(
				array(
					'identifier' => 'urn:air:' . $host . ':mcp:wordpress',
					'type'       => 'application/mcp-server-card+json',
					'data'       => self::server_card(),
				),
			),
		);
	}

	/**
	 * What an MCP client needs to connect. Nothing secret: abilities stay private until the owner opens them.
	 *
	 * @return array<string, mixed>
	 */
	public static function server_card() {
		$host  = self::domain();
		$name  = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) );
		$about = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES ) ) );
		$card  = array(
			'$schema'     => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
			// Reverse DNS, with one slash.
			'name'        => implode( '.', array_reverse( explode( '.', $host ) ) ) . '/wordpress',
			'version'     => (string) get_bloginfo( 'version' ),
			'description' => self::cut( '' !== $about ? $about : 'Abilities of this WordPress site.', 100 ),
			'websiteUrl'  => home_url( '/' ),
			'remotes'     => array(
				array(
					'type' => 'streamable-http',
					'url'  => rest_url( self::MCP_ROUTE ),
				),
			),
		);
		if ( '' !== $name ) {
			$card['title'] = self::cut( $name, 100 );
		}

		return $card;
	}

	/**
	 * The host name, without a port or anything else that a Server Card name may not hold.
	 *
	 * @return string
	 */
	private static function domain() {
		$host = strtolower( (string) preg_replace( '/[^a-zA-Z0-9.-]/', '', (string) preg_replace( '/:\d+$/', '', Siteinel_Help::host() ) ) );

		return '' !== trim( $host, '.-' ) ? trim( $host, '.-' ) : 'localhost';
	}

	/**
	 * Save a switch or the text of llms.txt.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'siteinel' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		$on   = ! empty( $_POST['on'] );
		if ( 'llms' === $what ) {
			update_option( self::LLMS, $on, false );
		} elseif ( 'catalog' === $what ) {
			update_option( self::CATALOG, $on, false );
		} elseif ( 'intro' === $what ) {
			$intro = isset( $_POST['intro'] ) ? sanitize_textarea_field( wp_unslash( $_POST['intro'] ) ) : '';
			update_option( self::LLMS_INTRO, self::cut( $intro, 4000 ), false );
		}
		wp_safe_redirect( Siteinel_Admin::url( 'help', 'catalog' === $what ? 'siteinel-mcp' : 'siteinel-llms' ) );
		exit;
	}

	/**
	 * Send a file and stop.
	 *
	 * @param string $type Content type.
	 * @param string $body Body.
	 * @return void
	 */
	private static function send( $type, $body ) {
		status_header( 200 );
		header( 'Content-Type: ' . $type );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text or JSON, served as such.
		exit;
	}

	/**
	 * At most $length characters, without breaking one.
	 *
	 * @param string $text   Text.
	 * @param int    $length Characters.
	 * @return string
	 */
	private static function cut( $text, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}
}
