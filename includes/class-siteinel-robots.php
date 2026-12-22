<?php
/**
 * Checks the robots.txt of the site, and adds the rules for AI bots to the one WordPress makes, if the
 * owner asks for it.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Robots\Finding;
use Siteinel\WP\Core\Robots\RobotsCheck;
use Siteinel\WP\Gate\Config;

/**
 * A robots.txt file on the server, or one that another plugin wrote there, is only read, never changed.
 */
class Siteinel_Robots {

	const ACTION = 'siteinel_robots_ai_rules';

	/**
	 * Whether the robots.txt that WordPress makes gets the group for AI bots.
	 */
	const AI_RULES = 'siteinel_robots_ai_rules';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 110, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'siteinel_activate', array( __CLASS__, 'first_install' ), 0 );
	}

	/**
	 * A new site gets the rules for AI bots in its robots.txt. One that had the plugin before keeps what it had.
	 *
	 * @return void
	 */
	public static function first_install() {
		if ( null === Config::load() ) {
			add_option( self::AI_RULES, true, '', false );
		}
	}

	/**
	 * Add the group for AI bots, when the owner turned it on.
	 *
	 * @param string      $output    Current robots.txt.
	 * @param bool|string $is_public Whether the site wants to be in search engines.
	 * @return string
	 */
	public static function robots_txt( $output, $is_public ) {
		$group = get_option( self::AI_RULES ) ? Siteinel_Help::ai_group() : '';

		return '' === $group || ! $is_public ? $output : rtrim( (string) $output ) . "\n\n" . $group . "\n";
	}

	/**
	 * The robots.txt that bots get, and where it comes from: "file" on the server, "wordpress" when
	 * WordPress (and plugins) answer the address, "none" when this site cannot answer it.
	 *
	 * @return array{source: string, text: string}
	 */
	public static function current() {
		$file = Siteinel_Help::root_dir() . 'robots.txt';
		if ( is_file( $file ) ) {
			return array(
				'source' => 'file',
				'text'   => is_readable( $file ) ? (string) file_get_contents( $file, false, null, 0, RobotsCheck::MAX_BYTES + 1 ) : '',
			);
		}
		if ( '' !== Siteinel_Help::subfolder() ) {
			return array(
				'source' => 'none',
				'text'   => '',
			);
		}
		// What do_robots() prints, without sending headers.
		$public = (string) get_option( 'blog_public', '1' );
		$output = "User-agent: *\n";
		if ( '0' === $public ) {
			$output .= "Disallow: /\n";
		} else {
			$path    = (string) wp_parse_url( site_url(), PHP_URL_PATH );
			$output .= "Disallow: $path/wp-admin/\nAllow: $path/wp-admin/admin-ajax.php\n";
		}

		return array(
			'source' => 'wordpress',
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
			'text'   => (string) apply_filters( 'robots_txt', $output, $public ),
		);
	}

	/**
	 * What is wrong with the robots.txt, or could be better.
	 *
	 * @param string $text   robots.txt.
	 * @param string $source Where it comes from, as in current().
	 * @return list<Finding>
	 */
	public static function findings( $text, $source = 'file' ) {
		$findings = RobotsCheck::check(
			$text,
			Siteinel_Help::agents(),
			Siteinel_Settings::ai_disallowed_paths(),
			Siteinel_Honeypot::active_paths(),
			'0' !== (string) get_option( 'blog_public', '1' ),
			Siteinel_Help::sitemap_url(),
			Siteinel_Settings::ai_open_paths()
		);

		// The decoys of the honeypot come in a group of their own for everybody, on purpose: see Siteinel_Honeypot::robots_txt().
		return 'wordpress' === $source ? array_values( array_filter( $findings, static fn ( Finding $f ): bool => 'repeated_agent' !== $f->code || '*' !== $f->subject ) ) : $findings;
	}

	/**
	 * Words for a finding. Its subject comes from the file: escape it when printing.
	 *
	 * @param Finding $finding Finding.
	 * @return string
	 */
	public static function message( Finding $finding ) {
		$s = $finding->subject;
		switch ( $finding->code ) {
			case 'too_big':
				return __( 'The file is larger than 500 KB. Google reads no further than that.', 'siteinel' );
			case 'unknown_line':
				/* translators: %s: the line */
				return sprintf( __( 'This line is not understood, and is skipped: "%s". Each line needs a name, a colon and a value, such as "Disallow: /private/".', 'siteinel' ), $s );
			case 'unknown_field':
				/* translators: %s: name at the start of the line, such as Noindex */
				return sprintf( __( '"%s" is not part of robots.txt. Search engines skip this line.', 'siteinel' ), $s );
			case 'sitemap_url':
				/* translators: %s: what the line has */
				return sprintf( __( 'A sitemap needs its full address, starting with https://, not "%s".', 'siteinel' ), $s );
			case 'outside_group':
				return __( 'This rule comes before the first User-agent line, so no bot follows it.', 'siteinel' );
			case 'relative_path':
				/* translators: %s: path */
				return sprintf( __( 'A path has to start with a slash: "/%s".', 'siteinel' ), $s );
			case 'blocks_everything':
				return __( 'Every bot is asked to stay away from the whole site, also search engines. If you want to be found, remove "Disallow: /" from the group for User-agent: *.', 'siteinel' );
			case 'decoys_open':
				/* translators: %s: paths, separated by spaces */
				return sprintf( __( 'Your AI honeypot has decoys that this file does not close: %s. Polite bots could open them and count as suspicious. Add a Disallow line for each to the group for User-agent: *.', 'siteinel' ), $s );
			case 'reveals':
				/* translators: %s: path */
				return sprintf( __( 'Disallow does not hide %s. It tells everybody where it is. Protect it with a password, or remove it from the server, and take out this line.', 'siteinel' ), $s );
			case 'conflict':
				/* translators: %s: path */
				return sprintf( __( '%s is both allowed and disallowed for the same bots. Allow wins, so the Disallow line does nothing.', 'siteinel' ), $s );
			case 'crawl_delay':
				return __( 'Google ignores Crawl-delay. Some other bots follow it.', 'siteinel' );
			case 'repeated_agent':
				/* translators: %s: name of a bot */
				return sprintf( __( '%s has more than one group. Google combines them, but other bots may read only the first. Put its rules in one group.', 'siteinel' ), $s );
			case 'ai_open':
				$names = explode( ', ', $s );
				if ( count( $names ) > 8 ) {
					/* translators: 1: names of bots, separated by commas, 2: how many more */
					$s = sprintf( __( '%1$s and %2$d more', 'siteinel' ), implode( ', ', array_slice( $names, 0, 8 ) ), count( $names ) - 8 );
				}
				/* translators: %s: names of bots, separated by commas */
				return sprintf( __( 'This file lets these AI bots read pages that you closed to them under Protection: %s. Siteinel blocks them anyway. The lines below tell polite bots before they come.', 'siteinel' ), $s );
			case 'ai_closed':
				/* translators: %s: paths, separated by spaces */
				return sprintf( __( 'This file tells AI bots to stay away from URLs that you opened to them under Protection: %s. Polite bots will not come. The lines below fit your settings.', 'siteinel' ), $s );
			case 'no_sitemap':
				/* translators: %s: address of the sitemap */
				return sprintf( __( 'Your sitemap is not mentioned. Add the line "Sitemap: %s" so that search engines find all your pages.', 'siteinel' ), $s );
		}

		return $finding->code;
	}

	/**
	 * Turn the group for AI bots in the robots.txt of WordPress on or off.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'siteinel' ), 403 );
		}
		check_admin_referer( self::ACTION );
		update_option( self::AI_RULES, ! empty( $_POST['on'] ), false );
		wp_safe_redirect( Siteinel_Admin::url( 'help', 'siteinel-robots' ) );
		exit;
	}
}
