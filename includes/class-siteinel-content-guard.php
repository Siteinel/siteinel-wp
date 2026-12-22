<?php
/**
 * Keeps posts on URLs closed to AI bots out of every other page.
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
 * The early gate sees only the URL. WordPress shows the same post in many other places: feeds, archives,
 * search, the REST API, or any URL with ?p=1, and for a POST it does not even redirect to the post's own
 * address. Here WordPress knows which post it is about to show, so the rules are applied to the
 * address of the post. Only for visitors that call themselves an AI agent.
 */
class Siteinel_Content_Guard {

	/**
	 * @var Gate|null Set for an AI agent on a site with rules for a part of it.
	 */
	private static $gate = null;

	/**
	 * Whether the owner opened the requested URL to AI bots: then its list of posts stays whole.
	 *
	 * @var bool
	 */
	private static $open = false;

	/**
	 * @var array<int, bool> Closed, by post ID.
	 */
	private static $closed = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'start' ), 0 );
	}

	/**
	 * @return void
	 */
	public static function start() {
		$config = Config::load();
		$rules  = null === $config ? array() : ( $config->values['ai_disallowed_paths'] ?? array( '/' ) );
		// Nothing closed, or everything without exceptions: the early gate has settled it.
		if ( null === $config || ! $config->values['enabled'] || array() === $rules || ( array( '/' ) === $rules && array() === ( $config->values['ai_allowed_paths'] ?? array() ) ) ) {
			return;
		}
		self::watch( Gate::forSite(), wp_unslash( $_SERVER ), wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only compared with the URL rules.
	}

	/**
	 * @param Gate|null            $gate   Gate.
	 * @param array<string, mixed> $server $_SERVER.
	 * @param array<string, mixed> $post   $_POST.
	 * @return void
	 */
	public static function watch( $gate, array $server, array $post ) {
		self::$gate   = null;
		self::$closed = array();
		if ( null === $gate || ! $gate->claimsAi( $server ) ) {
			return;
		}
		self::$gate = $gate;
		self::$open = true === $gate->aiAccess( $server, $post );

		add_action( 'template_redirect', array( __CLASS__, 'refuse_single' ), 0 );
		add_filter( 'oembed_request_post_id', array( __CLASS__, 'embeddable' ) );
		if ( self::$open ) {
			return;
		}
		// get_posts() skips the filter below unless told otherwise.
		add_action( 'pre_get_posts', array( __CLASS__, 'keep_filters' ) );
		add_filter( 'the_posts', array( __CLASS__, 'without_closed' ), PHP_INT_MAX );
		add_filter( 'the_comments', array( __CLASS__, 'open_comments' ), PHP_INT_MAX );
		add_action( 'template_redirect', array( __CLASS__, 'comment_feed' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'rest_filters' ) );
	}

	/**
	 * @param WP_Query $query Any query.
	 * @return void
	 */
	public static function keep_filters( $query ) {
		$query->set( 'suppress_filters', false );
	}

	/**
	 * @return void
	 */
	public static function rest_filters() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'rest_item' ), PHP_INT_MAX, 2 );
		}
		add_filter( 'rest_prepare_comment', array( __CLASS__, 'rest_item' ), PHP_INT_MAX, 2 );
	}

	/**
	 * A single post, however it was asked for.
	 *
	 * @return void
	 */
	public static function refuse_single() {
		$post = is_singular() ? get_queried_object() : null;
		if ( $post instanceof WP_Post && self::is_closed( $post ) && null !== self::$gate ) {
			Gate::emit( self::$gate->refuse( $_SERVER, 'ai_user_agent', time() ), is_ssl() );
		}
	}

	/**
	 * @param array<int, mixed> $posts Posts of any query.
	 * @return array<int, mixed>
	 */
	public static function without_closed( $posts ) {
		$open = array_values( array_filter( (array) $posts, static fn ( $post ): bool => ! $post instanceof WP_Post || ! self::is_closed( $post ) ) );
		if ( count( $open ) !== count( (array) $posts ) ) {
			// Another visitor must not get this shortened page from a cache.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name that cache plugins look for.
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
			headers_sent() || nocache_headers();
		}

		return $open;
	}

	/**
	 * @param array<int, mixed> $comments Comments, or only their IDs or number.
	 * @return array<int, mixed>
	 */
	public static function open_comments( $comments ) {
		return array_values(
			array_filter(
				(array) $comments,
				static function ( $comment ): bool {
					$post = $comment instanceof WP_Comment ? get_post( (int) $comment->comment_post_ID ) : null;

					return ! $post instanceof WP_Post || ! self::is_closed( $post );
				}
			)
		);
	}

	/**
	 * Comment feeds read the database without a filter on the result.
	 *
	 * @return void
	 */
	public static function comment_feed() {
		global $wp_query;
		if ( is_comment_feed() && $wp_query instanceof WP_Query ) {
			$wp_query->comments      = self::open_comments( (array) $wp_query->comments );
			$wp_query->comment_count = count( $wp_query->comments );
		}
	}

	/**
	 * @param mixed $response Response.
	 * @param mixed $post     Post or comment.
	 * @return mixed
	 */
	public static function rest_item( $response, $post ) {
		$post = $post instanceof WP_Comment ? get_post( (int) $post->comment_post_ID ) : $post;

		return $post instanceof WP_Post && self::is_closed( $post )
			? new WP_REST_Response( array( 'code' => 'siteinel_closed', 'message' => 'Access denied.' ), 403, array( 'Cache-Control' => 'no-store' ) )
			: $response;
	}

	/**
	 * @param int $post_id Post asked for through oEmbed.
	 * @return int
	 */
	public static function embeddable( $post_id ) {
		$post = get_post( $post_id );

		return $post instanceof WP_Post && self::is_closed( $post ) ? 0 : $post_id;
	}

	/**
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_closed( $post ) {
		if ( null === self::$gate || ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}
		if ( ! isset( self::$closed[ $post->ID ] ) ) {
			$parts = wp_parse_url( (string) get_permalink( $post ) );
			$uri   = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

			self::$closed[ $post->ID ] = false === self::$gate->aiAccess( array( 'REQUEST_URI' => $uri ) );
		}

		return self::$closed[ $post->ID ];
	}
}
