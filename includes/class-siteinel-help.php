<?php
/**
 * Files the help tab writes for the owner to copy.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\AiAgent\AiAgents;
use Siteinel\WP\Gate\BlockedPage;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Storage;

/**
 * robots.txt and llms.txt with this site's own settings, name and pages. Nothing is written to disk:
 * the owner adds the files by hand.
 */
class Siteinel_Help {

	const EMAIL = 'help@siteinel.app';

	/**
	 * Names that only robots.txt knows: they switch the AI use of a search crawler off, and never visit.
	 */
	const ROBOTS_ONLY = array( 'Google-Extended', 'Applebot-Extended' );

	/**
	 * Where known SEO plugins put their sitemap, by a constant each defines.
	 */
	const SEO_SITEMAPS = array(
		'WPSEO_VERSION'     => '/sitemap_index.xml',
		'RANK_MATH_VERSION' => '/sitemap_index.xml',
		'AIOSEO_VERSION'    => '/sitemap.xml',
		'SEOPRESS_VERSION'  => '/sitemaps.xml',
	);

	/**
	 * How Siteinel sees the person who reads the Help tab.
	 *
	 * @return array{address: string, connection: string, unknown_proxy: bool}
	 */
	public static function visitor() {
		$visitor = Gate::visitor( $_SERVER, Siteinel_Settings::visitor_header(), Siteinel_Settings::trusted_proxies() );

		return array(
			'address'       => $visitor->address,
			'connection'    => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'unknown_proxy' => null !== $visitor->claimed,
		);
	}

	/**
	 * The hostname Siteinel knows this site by.
	 *
	 * @return string
	 */
	public static function host() {
		$domain = (string) get_option( 'siteinel_domain', '' );

		return '' !== $domain ? $domain : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Folder of the site below the domain, such as "/blog". Empty for a site at the top.
	 *
	 * @return string
	 */
	public static function subfolder() {
		return rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	}

	/**
	 * Address of a file at the top of the domain, the only place where crawlers look.
	 *
	 * @param string $file File name.
	 * @return string
	 */
	public static function root_url( $file ) {
		$home = home_url();
		$base = '' === self::subfolder() ? rtrim( $home, '/' ) : substr( rtrim( $home, '/' ), 0, -strlen( self::subfolder() ) );

		return $base . '/' . $file;
	}

	/**
	 * Folder on the server that belongs to the home page. WordPress itself can be in another one.
	 *
	 * @return string With a slash at the end.
	 */
	public static function home_dir() {
		return rtrim( function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH, '/\\' ) . '/';
	}

	/**
	 * Folder on the server that belongs to the top of the domain, as far as WordPress can tell.
	 *
	 * @return string With a slash at the end.
	 */
	public static function root_dir() {
		$dir = rtrim( self::home_dir(), '/' );
		$sub = self::subfolder();
		if ( '' !== $sub && str_ends_with( $dir, $sub ) ) {
			$dir = substr( $dir, 0, -strlen( $sub ) );
		}

		return $dir . '/';
	}

	/**
	 * Names for robots.txt: the AI bots of this release, those that came with the list, and the two
	 * that only robots.txt knows.
	 *
	 * @return list<string>
	 */
	public static function agents() {
		try {
			$listed = Storage::ipList( baseline: true )->load()['ai_agents'] ?? array();
		} catch ( Throwable $e ) {
			$listed = array();
		}
		$names = array();
		foreach ( array_merge( ...array_values( AiAgents::OPERATORS ), ...array( self::ROBOTS_ONLY, is_array( $listed ) ? $listed : array() ) ) as $name ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $name ) ) {
				$names[ strtolower( $name ) ] ??= $name;
			}
		}

		return array_values( $names );
	}

	/**
	 * A whole robots.txt for this site: what WordPress writes itself, plus the rules for AI bots.
	 *
	 * @return string
	 */
	public static function robots_txt() {
		$admin  = rtrim( (string) wp_parse_url( admin_url(), PHP_URL_PATH ), '/' );
		$decoys = array_map( static fn ( $path ): string => 'Disallow: ' . $path, Siteinel_Honeypot::active_paths() );
		$groups = array( implode( "\n", array( 'User-agent: *', 'Disallow: ' . $admin . '/', 'Allow: ' . $admin . '/admin-ajax.php', ...$decoys ) ) );
		$ai     = self::ai_group();
		if ( '' !== $ai ) {
			$groups[] = $ai;
		}
		$sitemap = self::sitemap_url();
		if ( '' !== $sitemap ) {
			$groups[] = 'Sitemap: ' . $sitemap;
		}

		return implode( "\n\n", $groups );
	}

	/**
	 * The group of robots.txt for AI bots, as chosen under Protection. Empty when nothing is closed to them.
	 *
	 * @return string
	 */
	public static function ai_group() {
		$closed = Siteinel_Settings::ai_disallowed_paths();
		if ( array() === $closed ) {
			return '';
		}
		$decoys = array_map( static fn ( $path ): string => 'Disallow: ' . $path, Siteinel_Honeypot::active_paths() );

		return implode(
			"\n",
			array(
				...array_map( static fn ( $name ): string => 'User-agent: ' . $name, self::agents() ),
				...array_map( static fn ( $rule ): string => 'Disallow: ' . $rule, $closed ),
				...array_map( static fn ( $rule ): string => 'Allow: ' . $rule, Siteinel_Settings::ai_open_paths() ),
				// A bot with a group of its own does not read the group for everybody.
				...( in_array( '/', $closed, true ) ? array() : $decoys ),
			)
		);
	}

	/**
	 * The sitemap that robots.txt announces: that of WordPress, or of the plugin that replaces it.
	 *
	 * @return string Empty when there is none.
	 */
	public static function sitemap_url() {
		$file   = self::root_dir() . 'robots.txt';
		$robots = is_readable( $file ) ? (string) file_get_contents( $file, false, null, 0, 512 * 1024 ) : '';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$robots .= "\n" . (string) apply_filters( 'robots_txt', '', (bool) get_option( 'blog_public', true ) );
		if ( 1 === preg_match( '~^\s*Sitemap:\s*(https?://\S+)~mi', $robots, $found ) ) {
			return $found[1];
		}
		foreach ( self::SEO_SITEMAPS as $constant => $path ) {
			if ( defined( $constant ) ) {
				return home_url( $path );
			}
		}

		return '';
	}

	/**
	 * An llms.txt with the name, the tagline and the public pages of this site.
	 *
	 * @return string
	 */
	public static function llms_txt( $open_only = false ) {
		$name    = self::plain( get_bloginfo( 'name' ) );
		$tagline = self::plain( get_bloginfo( 'description' ) );
		$text    = '# ' . ( '' !== $name ? $name : self::host() ) . "\n";
		if ( '' !== $tagline ) {
			$text .= "\n> " . $tagline . "\n";
		}
		$lists = array(
			'Pages' => array( 'post_type' => 'page', 'orderby' => 'menu_order title', 'order' => 'ASC', 'numberposts' => 10 ),
			'Posts' => array( 'post_type' => 'post', 'orderby' => 'date', 'order' => 'DESC', 'numberposts' => 5 ),
		);
		foreach ( $lists as $title => $query ) {
			$lines = array();
			foreach ( get_posts( $query + array( 'post_status' => 'publish', 'has_password' => false ) ) as $post ) {
				$label   = str_replace( array( '[', ']' ), array( '(', ')' ), self::plain( get_the_title( $post ) ) );
				$address = (string) get_permalink( $post );
				$path = (string) wp_parse_url( $address, PHP_URL_PATH );
				// Served by the plugin, the file lists only what AI bots may open, as robots.txt says.
				if ( $open_only && ! Siteinel_Settings::ai_may_open( '' === $path ? '/' : $path ) ) {
					continue;
				}
				if ( '' !== $label && '' !== $address ) {
					$lines[] = '- [' . $label . '](' . str_replace( array( '(', ')', ' ' ), array( '%28', '%29', '%20' ), $address ) . ')';
				}
			}
			if ( array() !== $lines ) {
				$text .= "\n## " . $title . "\n\n" . implode( "\n", $lines ) . "\n";
			}
		}

		return $text;
	}

	/**
	 * Form for visitors who were blocked by mistake.
	 *
	 * @return string
	 */
	public static function appeal_url() {
		return BlockedPage::appealUrl( self::host() );
	}

	/**
	 * One line of text without markup.
	 *
	 * @param string $text Text with entities or tags.
	 * @return string
	 */
	private static function plain( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) ) );
	}
}
