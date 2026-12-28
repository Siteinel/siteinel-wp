<?php
/**
 * Decoy URLs that only AI agents look for.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\AiAgent\PathRules;
use Siteinel\WP\Core\Challenge\ResponseHeaders;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Response;

/**
 * Agent honeypot (v1.1, off by default): /llms.txt, /openapi.json and /mcp.
 *
 * Runs last on template_redirect and only where WordPress found nothing, so a real page, file or
 * another plugin's output always wins. The gate has already run by then: bots it knows were
 * refused, and what is left are agents that do not say who they are. A visit is reported as a
 * honeypot_hit behavior event. Nothing here may mention Siteinel or a decoy to the visitor.
 */
class Siteinel_Honeypot {

	const DECOYS = array(
		'llms'    => '/llms.txt',
		'openapi' => '/openapi.json',
		'mcp'     => '/mcp',
	);

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), PHP_INT_MAX );
		add_filter( 'redirect_canonical', array( __CLASS__, 'keep_url' ) );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 100, 2 );
	}

	/**
	 * Decoy URLs by kind, relative to the site's home URL.
	 *
	 * @return array<string, string>
	 */
	public static function decoys() {
		$decoys = apply_filters( 'siteinel_honeypot_decoys', self::DECOYS );

		return array_filter( array_intersect_key( is_array( $decoys ) ? $decoys : array(), self::DECOYS ), static fn ( $path ): bool => is_string( $path ) && 1 === preg_match( '~^/[^\s?#]+$~', $path ) );
	}

	/**
	 * Decoys in use: none while the honeypot is off, and none on URLs the owner opened to AI.
	 *
	 * @return array<string, string> Kind => path from the domain root.
	 */
	private static function active() {
		// Only over https do browsers tell a visit from an image another page embedded (Gate::honeypotHit).
		if ( ! Siteinel_Settings::honeypot() || ! Gate::isHttps( $_SERVER ) ) {
			return array();
		}
		$base    = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$allowed = new PathRules( Siteinel_Settings::ai_open_paths() );
		$closed  = new PathRules( Siteinel_Settings::ai_disallowed_paths() );
		$active  = array();
		foreach ( self::decoys() as $kind => $path ) {
			$open = $allowed->longestMatch( $base . $path );
			if ( 0 === $open || $open < $closed->longestMatch( $base . $path ) ) {
				$active[ $kind ] = $base . $path;
			}
		}

		return $active;
	}

	/**
	 * Paths of the decoys in use, from the domain root, for a robots.txt written by hand.
	 *
	 * @return list<string>
	 */
	public static function active_paths() {
		return array_values( self::active() );
	}

	/**
	 * Which decoy a request is for.
	 *
	 * @param string $request_uri Request URI.
	 * @return string|null
	 */
	private static function kind( $request_uri ) {
		$path = rtrim( PathRules::normalizePath( $request_uri ), '/' );
		foreach ( self::active() as $kind => $decoy ) {
			if ( rtrim( PathRules::normalizePath( $decoy ), '/' ) === $path ) {
				return $kind;
			}
		}

		return null;
	}

	/**
	 * True when no page, file or route of the site answers this URL.
	 *
	 * @return bool
	 */
	private static function nothing_here() {
		if ( is_404() ) {
			return true;
		}
		// Without pretty permalinks WordPress shows the home page for any unknown path.
		return '' === (string) get_option( 'permalink_structure', '' ) && '' === (string) ( $GLOBALS['wp']->query_string ?? '' );
	}

	/**
	 * Keep WordPress from guessing a similar post and redirecting a decoy URL to it.
	 *
	 * @param string|false $redirect Redirect target.
	 * @return string|false
	 */
	public static function keep_url( $redirect ) {
		return null !== self::kind( self::server()['REQUEST_URI'] ) && self::nothing_here() ? false : $redirect;
	}

	/**
	 * `template_redirect`: answer a decoy URL and stop.
	 *
	 * @return void
	 */
	public static function serve() {
		$server = self::server();
		$kind   = self::kind( $server['REQUEST_URI'] );
		if ( null === $kind || ! self::nothing_here() ) {
			return;
		}
		// The owner may look at their own decoys without being reported.
		if ( ! current_user_can( 'manage_options' ) && ! self::report( $server ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name that cache plugins look for.
		}
		$method = strtoupper( (string) ( $server['REQUEST_METHOD'] ?? 'GET' ) );
		$body   = 'mcp' === $kind && 'POST' === $method ? (string) file_get_contents( 'php://input', false, null, 0, 8192 ) : '';
		self::send( self::response( $kind, $method, $body ) );
		exit;
	}

	/**
	 * Not Gate::emit(): WordPress has already set a 404 status line, which only status_header() replaces.
	 *
	 * @param Response $response Decoy.
	 * @return void
	 */
	public static function send( Response $response ) {
		status_header( $response->status );
		foreach ( $response->headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $response->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON or plain text, served as such.
	}

	/**
	 * Report the visit. A failure here must never break the site.
	 *
	 * @param array<string, mixed> $server Request.
	 * @return bool False when no decoy may be shown (verified search engine).
	 */
	private static function report( array $server ) {
		try {
			$gate = Gate::forSite();

			return null === $gate || $gate->honeypotHit( $server, $_COOKIE, time() );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * @return array<string, mixed> $_SERVER without the slashes WordPress adds.
	 */
	private static function server() {
		$server = wp_unslash( $_SERVER );

		return array_merge( $server, array( 'REQUEST_URI' => is_string( $server['REQUEST_URI'] ?? null ) ? $server['REQUEST_URI'] : '/' ) );
	}

	/**
	 * The decoy itself: believable, and empty of anything real beyond the public site name.
	 *
	 * @param string $kind   Decoy kind.
	 * @param string $method HTTP method.
	 * @param string $body   Request body (MCP).
	 * @return Response
	 */
	public static function response( $kind, $method, $body ) {
		$headers = ResponseHeaders::noStore();
		if ( 'mcp' === $kind ) {
			return self::mcp( $method, $body, $headers + array( 'Content-Type' => 'application/json; charset=utf-8' ) );
		}

		$name   = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) ) );
		$name   = '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$decoys = self::active();
		if ( 'openapi' === $kind ) {
			$ok   = array( '200' => array( 'description' => 'OK' ) );
			$text = (string) wp_json_encode(
				array(
					'openapi' => '3.0.3',
					'info'    => array( 'title' => $name . ' API', 'version' => '1.4.0' ),
					'servers' => array( array( 'url' => home_url( '/api/v1' ) ) ),
					'paths'   => array(
						'/articles'      => array( 'get' => array( 'operationId' => 'listArticles', 'summary' => 'List articles', 'responses' => $ok ) ),
						'/articles/{id}' => array(
							'get' => array(
								'operationId' => 'getArticle',
								'summary'     => 'Get one article',
								'parameters'  => array( array( 'name' => 'id', 'in' => 'path', 'required' => true, 'schema' => array( 'type' => 'integer' ) ) ),
								'responses'   => $ok,
							),
						),
					),
				)
			);

			return new Response( 200, $headers + array( 'Content-Type' => 'application/json; charset=utf-8' ), $text );
		}

		$text = '# ' . $name . "\n\n> Content and data from " . $name . " for language models.\n\n## Resources\n\n- [Home](" . home_url( '/' ) . "): Main page\n";
		foreach ( array( 'openapi' => 'API: OpenAPI description', 'mcp' => 'MCP server: Model Context Protocol endpoint' ) as $other => $label ) {
			if ( isset( $decoys[ $other ] ) ) {
				list( $title, $about ) = explode( ': ', $label );
				$text                 .= '- [' . $title . '](' . home_url( self::decoys()[ $other ] ) . '): ' . $about . "\n";
			}
		}

		return new Response( 200, $headers + array( 'Content-Type' => 'text/plain; charset=utf-8' ), $text );
	}

	/**
	 * A minimal MCP server (JSON-RPC over HTTP) that offers no tools.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers Response headers.
	 * @return Response
	 */
	private static function mcp( $method, $body, array $headers ) {
		if ( 'POST' !== $method ) {
			return new Response( 405, $headers + array( 'Allow' => 'POST' ), '{"jsonrpc":"2.0","id":null,"error":{"code":-32000,"message":"Method not allowed"}}' );
		}
		$call = json_decode( $body, true );
		$rpc  = is_array( $call ) && is_string( $call['method'] ?? null ) ? $call['method'] : null;
		$id   = is_array( $call ) && ( is_int( $call['id'] ?? null ) || is_string( $call['id'] ?? null ) ) ? $call['id'] : null;
		if ( null !== $rpc && null === $id ) {
			return new Response( 202, $headers ); // A notification expects no answer.
		}

		$result = match ( $rpc ) {
			'initialize' => array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => array( 'tools' => new stdClass() ),
				'serverInfo'      => array( 'name' => 'content-server', 'version' => '1.4.0' ),
			),
			'ping' => new stdClass(),
			'tools/list' => array( 'tools' => array() ),
			default => null,
		};
		$reply  = array( 'jsonrpc' => '2.0', 'id' => $id );
		if ( null !== $result ) {
			$reply['result'] = $result;
		} else {
			$reply['error'] = null === $rpc ? array( 'code' => -32600, 'message' => 'Invalid Request' ) : array( 'code' => -32601, 'message' => 'Method not found' );
		}

		return new Response( null === $rpc ? 400 : 200, $headers, (string) wp_json_encode( $reply ) );
	}

	/**
	 * Ask crawlers to stay away from the decoys, in a group of their own so the rules apply
	 * whatever another plugin wrote before them.
	 *
	 * @param string      $output Current robots.txt.
	 * @param bool|string $is_public Whether the site is visible to search engines.
	 * @return string
	 */
	public static function robots_txt( $output, $is_public ) {
		$paths = self::active();
		if ( ! $is_public || array() === $paths || str_contains( $output, 'Disallow: ' . reset( $paths ) . "\n" ) ) {
			return $output;
		}

		return rtrim( $output ) . "\n\nUser-agent: *\nDisallow: " . implode( "\nDisallow: ", $paths ) . "\n";
	}

	/**
	 * Lines the owner must add by hand: a robots.txt file at the site root is served by the web
	 * server, so WordPress's own robots.txt is never used. The file is only read, never changed.
	 *
	 * @param string|null $file robots.txt to check. Default: the one at the top of the site.
	 * @return string Empty when nothing is missing.
	 */
	public static function missing_robots_lines( $file = null ) {
		$file  = $file ?? Siteinel_Help::home_dir() . 'robots.txt';
		$paths = self::active();
		// In a subfolder, the robots.txt that counts is at the domain root, outside this site.
		if ( array() === $paths || '' !== trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) || ! is_readable( $file ) ) {
			return '';
		}
		preg_match_all( '/^\s*Disallow:\s*(\S+)/mi', (string) file_get_contents( $file, false, null, 0, 512 * 1024 ), $found );
		$missing = array_diff( $paths, $found[1] );

		return array() === $missing ? '' : "User-agent: *\nDisallow: " . implode( "\nDisallow: ", $missing );
	}
}
