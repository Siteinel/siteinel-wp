<?php
/**
 * Installs the early gate hooks: a must-use plugin loader and an advanced-cache.php hook.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\DataDir;

/**
 * Boot method injection (Design.md, "page caching / CDN").
 *
 * - advanced-cache.php runs before full-page cache plugins serve a cached copy (WP Rocket,
 *   W3 Total Cache, WP Super Cache, and LiteSpeed's PHP side). If none exists we install our own;
 *   if another plugin owns it we insert a marked include at the top (chaining, never replacing),
 *   and re-insert it when that plugin regenerates its file.
 * - The MU-plugin loader covers sites without WP_CACHE / advanced-cache.
 * - Both only include gate/bootstrap.php, which runs at most once per request and fails open.
 */
class Siteinel_Early_Loader {

	const BEGIN = '/* BEGIN Siteinel early gate */';

	const END = '/* END Siteinel early gate */';

	const OWN_MARKER = '// Siteinel early gate drop-in';

	const MU_FILE = 'siteinel-early-gate.php';

	/**
	 * @var string
	 */
	private $content_dir;

	/**
	 * @var string
	 */
	private $mu_dir;

	/**
	 * @var string
	 */
	private $gate_file;

	/**
	 * @var string
	 */
	private $data_dir;

	/**
	 * @param string $content_dir WP_CONTENT_DIR, where WordPress looks for advanced-cache.php.
	 * @param string $mu_dir      WPMU_PLUGIN_DIR.
	 * @param string $gate_file   Absolute path to gate/bootstrap.php.
	 * @param string $data_dir    Data folder of this site (in a network: of the main site), from wp_upload_dir().
	 */
	public function __construct( $content_dir, $mu_dir, $gate_file, $data_dir ) {
		$this->content_dir = rtrim( $content_dir, '/\\' );
		$this->mu_dir      = rtrim( $mu_dir, '/\\' );
		$this->gate_file   = $gate_file;
		$this->data_dir    = $data_dir;
	}

	/**
	 * Loader for this WordPress install.
	 *
	 * @return self
	 */
	public static function for_site() {
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
		$mu      = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : $content . '/mu-plugins';

		return new self( $content, $mu, dirname( __DIR__ ) . '/gate/bootstrap.php', self::main_data_dir() );
	}

	/**
	 * Hook installer and checks into WordPress.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'siteinel_activate', array( __CLASS__, 'install_for_site' ) );
		add_action( 'siteinel_deactivate', array( __CLASS__, 'uninstall_for_site' ) );
		add_action( 'admin_init', array( __CLASS__, 'install_for_site' ) );
	}

	/**
	 * @return void
	 */
	public static function install_for_site() {
		self::for_site()->install();
		if ( is_multisite() ) {
			$site = get_site();
			if ( null !== $site ) {
				DataDir::noteSite( self::main_data_dir(), $site->domain, $site->path, Config::dataDir() );
			}
		}
	}

	/**
	 * The data folder that the loader files name: they are shared by all sites of a network.
	 *
	 * @return string
	 */
	private static function main_data_dir() {
		if ( ! is_multisite() || is_main_site() ) {
			return Config::dataDir();
		}
		switch_to_blog( get_main_site_id() );
		$dir = Config::dataDir();
		restore_current_blog();

		return $dir;
	}

	/**
	 * @return void
	 */
	public static function uninstall_for_site() {
		self::for_site()->uninstall();
	}

	/**
	 * Path of the advanced-cache drop-in.
	 *
	 * @return string
	 */
	public function advanced_cache_path() {
		return $this->content_dir . '/advanced-cache.php';
	}

	/**
	 * Path of the MU-plugin loader.
	 *
	 * @return string
	 */
	public function mu_path() {
		return $this->mu_dir . '/' . self::MU_FILE;
	}

	/**
	 * Install or repair both hooks. Idempotent and cheap when everything is in place.
	 *
	 * @return array{mu: bool, advanced_cache: string} advanced_cache: missing|chained|unwritable, or own when an older drop-in could not be removed
	 */
	public function install() {
		return array(
			'mu'             => $this->install_mu(),
			'advanced_cache' => $this->install_advanced_cache(),
		);
	}

	/**
	 * Remove everything Siteinel added, leaving other plugins' files intact.
	 *
	 * @return void
	 */
	public function uninstall() {
		if ( is_file( $this->mu_path() ) ) {
			wp_delete_file( $this->mu_path() );
		}
		$file = $this->advanced_cache_path();
		if ( ! is_file( $file ) || ! wp_is_writable( $file ) ) {
			return;
		}
		$code = (string) file_get_contents( $file );
		if ( false !== strpos( $code, self::OWN_MARKER ) ) {
			wp_delete_file( $file );
			return;
		}
		$stripped = $this->strip_block( $code );
		if ( $stripped !== $code ) {
			self::write( $file, $stripped );
		}
	}

	/**
	 * Current state for notices and the admin screen.
	 *
	 * @return array{mu: bool, advanced_cache: string, cache_plugin: string, wp_cache: bool}
	 */
	public function status() {
		$file  = $this->advanced_cache_path();
		$code  = is_file( $file ) ? (string) file_get_contents( $file ) : '';
		$state = 'missing';
		if ( false !== strpos( $code, self::OWN_MARKER ) ) {
			$state = 'own';
		} elseif ( false !== strpos( $code, self::BEGIN ) ) {
			$state = 'chained';
		} elseif ( '' !== $code ) {
			$state = 'foreign';
		}

		return array(
			'mu'             => is_file( $this->mu_path() ),
			'advanced_cache' => $state,
			'cache_plugin'   => self::detect_cache_plugin( $code ),
			'wp_cache'       => defined( 'WP_CACHE' ) && WP_CACHE,
		);
	}

	/**
	 * Which page-cache plugin wrote an advanced-cache.php.
	 *
	 * @param string $code File contents.
	 * @return string Slug, or '' when unknown.
	 */
	public static function detect_cache_plugin( $code ) {
		$signatures = array(
			'wp-rocket'       => array( 'WP Rocket', 'WP_ROCKET' ),
			'w3-total-cache'  => array( 'W3 Total Cache', 'W3TC' ),
			'wp-super-cache'  => array( 'WP SUPER CACHE', 'wp-cache-phase1', 'WPCACHEHOME' ),
			'litespeed-cache' => array( 'LiteSpeed', 'LSCACHE' ),
		);
		foreach ( $signatures as $slug => $needles ) {
			foreach ( $needles as $needle ) {
				if ( false !== stripos( $code, $needle ) ) {
					return $slug;
				}
			}
		}

		return '';
	}

	/**
	 * What the settings screen says when the gate cannot run before the page cache.
	 *
	 * @param array{mu: bool, advanced_cache: string, cache_plugin: string, wp_cache: bool} $status Status.
	 * @return string Notice text, or '' when all is well.
	 */
	public static function notice_for( $status ) {
		if ( $status['wp_cache'] && 'foreign' === $status['advanced_cache'] ) {
			return __( 'Siteinel could not add its early check to wp-content/advanced-cache.php (not writable). Cached pages may be served to flagged visitors. Make the file writable or see the Siteinel FAQ.', 'siteinel' );
		}
		if ( 'litespeed-cache' === $status['cache_plugin'] ) {
			return __( 'LiteSpeed server cache can serve pages before PHP runs. Exclude visitors with the siteinel_allow cookie from the cache and see the Siteinel FAQ for the recommended LiteSpeed/CDN rules.', 'siteinel' );
		}
		if ( ! $status['mu'] && 'missing' === $status['advanced_cache'] ) {
			return __( 'Siteinel could not install its early-boot loader (wp-content is not writable). Protection still runs, but later in the request.', 'siteinel' );
		}

		return '';
	}

	/**
	 * @return bool
	 */
	private function install_mu() {
		$code = "<?php\n/**\n * Plugin Name: Siteinel early gate\n * Description: Loads the Siteinel request gate before other plugins. Managed by the Siteinel plugin.\n */\n\n"
			. "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\n" . $this->include_line() . "\n";
		if ( is_file( $this->mu_path() ) && (string) file_get_contents( $this->mu_path() ) === $code ) {
			return true;
		}
		if ( ! wp_mkdir_p( $this->mu_dir ) ) {
			return false;
		}

		return self::write( $this->mu_path(), $code );
	}

	/**
	 * @return string missing|chained|unwritable|own
	 */
	private function install_advanced_cache() {
		$file  = $this->advanced_cache_path();
		$block = self::BEGIN . "\n" . $this->include_line() . "\n" . self::END;

		// Without a page cache the MU loader is enough. A file of our own would stop cache plugins from
		// being set up later (WP Super Cache never replaces another plugin's), so remove older ones.
		$code = is_file( $file ) ? (string) file_get_contents( $file ) : '';
		if ( false !== strpos( $code, self::OWN_MARKER ) ) {
			wp_delete_file( $file );
			clearstatcache( true, $file );
			return is_file( $file ) ? 'own' : 'missing';
		}
		if ( '' === $code ) {
			return 'missing';
		}
		$fresh = $this->strip_block( $code );
		// Insert right after the opening tag so the gate runs before the cache plugin's code.
		$updated = (string) preg_replace_callback( '/^<\?php[ \t]*\R?/', static fn (): string => "<?php\n" . $block . "\n", $fresh, 1 );
		if ( $updated === $fresh ) {
			return 'unwritable'; // Not a plain PHP file we can safely chain into.
		}
		if ( $updated === $code ) {
			return 'chained';
		}
		if ( ! wp_is_writable( $file ) ) {
			return 'unwritable';
		}

		return self::write( $file, $updated ) ? 'chained' : 'unwritable';
	}

	/**
	 * Replace a file atomically (temp file + rename). WordPress includes advanced-cache.php on
	 * every request, so an in-place write could let a request compile a half-written file.
	 *
	 * @param string $file    Target.
	 * @param string $content Contents.
	 * @return bool
	 */
	private static function write( $file, $content ) {
		return Config::atomicWrite( $file, $content );
	}

	/**
	 * @param string $code File contents.
	 * @return string Contents without the Siteinel block.
	 */
	private function strip_block( $code ) {
		$pattern = '/' . preg_quote( self::BEGIN, '/' ) . '.*?' . preg_quote( self::END, '/' ) . '\R?/s';

		return (string) preg_replace( $pattern, '', $code );
	}

	/**
	 * @return string
	 */
	private function include_line() {
		return "if ( ! defined( 'SITEINEL_EARLY_DIR' ) ) { define( 'SITEINEL_EARLY_DIR', " . self::quote( $this->data_dir ) . ' ); } '
			. 'if ( is_readable( ' . self::quote( $this->gate_file ) . ' ) ) { require_once ' . self::quote( $this->gate_file ) . '; }';
	}

	/**
	 * @param string $text Text.
	 * @return string The text as a PHP string.
	 */
	private static function quote( $text ) {
		return "'" . addcslashes( $text, "'\\" ) . "'";
	}
}
