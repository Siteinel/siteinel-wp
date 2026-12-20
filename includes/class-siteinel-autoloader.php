<?php
/**
 * Autoloader for the bundled, prefixed siteinel/core (lib/siteinel-core).
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PSR-4 loader for `Siteinel\WP\Core\` → lib/siteinel-core/ and `Siteinel\WP\Gate\` → gate/. No Composer on the host.
 */
class Siteinel_Autoloader {

	const PREFIX = 'Siteinel\\WP\\Core\\';

	const GATE_PREFIX = 'Siteinel\\WP\\Gate\\';

	/**
	 * @var string
	 */
	private static $base_dir = '';

	/**
	 * Register once.
	 *
	 * @param string $base_dir Directory holding the bundled core.
	 * @return void
	 */
	public static function register( $base_dir ) {
		if ( '' !== self::$base_dir ) {
			return;
		}
		self::$base_dir = rtrim( $base_dir, '/\\' ) . '/';
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * @param string $class Fully qualified class name.
	 * @return void
	 */
	public static function load( $class ) {
		if ( 0 === strpos( $class, self::GATE_PREFIX ) ) {
			// The gate lives beside lib/: <plugin>/gate/.
			$file = dirname( self::$base_dir, 2 ) . '/gate/' . str_replace( '\\', '/', substr( $class, strlen( self::GATE_PREFIX ) ) ) . '.php';
		} elseif ( 0 === strpos( $class, self::PREFIX ) ) {
			$file = self::$base_dir . str_replace( '\\', '/', substr( $class, strlen( self::PREFIX ) ) ) . '.php';
		} else {
			return;
		}
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
