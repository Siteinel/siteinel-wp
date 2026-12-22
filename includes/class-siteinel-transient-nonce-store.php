<?php
/**
 * Replay protection for App pushes.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Signing\NonceStore;
use Siteinel\WP\Gate\Config;

/**
 * Remembers push nonces atomically: one file per nonce created with fopen 'x' (exclusive create
 * fails if it exists), so two in-flight copies of the same signed push cannot both pass.
 * Expired nonce files are pruned. With a persistent object cache, wp_cache_add (atomic add) is
 * used instead. Falls back to transients only when the data directory is unusable.
 */
class Siteinel_Transient_Nonce_Store implements NonceStore {

	/**
	 * @param string $scope       Scope (app key).
	 * @param string $nonce       Nonce.
	 * @param int    $ttl_seconds Lifetime.
	 * @return bool False when the nonce was already seen.
	 */
	public function remember( string $scope, string $nonce, int $ttl_seconds ): bool {
		$key = md5( $scope . '|' . $nonce );

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key, 1, 'siteinel_nonces', max( 1, $ttl_seconds ) );
		}

		$dir = Config::dataDir() . '/nonces';
		if ( Config::ensureDataDir() && wp_mkdir_p( $dir ) ) {
			self::prune( $dir, max( 1, $ttl_seconds ) );
			$file = $dir . '/' . $key . '.php';
			if ( file_exists( $file ) ) {
				return false; // Seen (fast path); the exclusive create below settles races.
			}
			$handle = @fopen( $file, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $handle ) {
				return false;
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return true;
		}

		$transient = 'siteinel_n_' . $key;
		if ( false !== get_transient( $transient ) ) {
			return false;
		}

		return (bool) set_transient( $transient, 1, max( 1, $ttl_seconds ) );
	}

	/**
	 * Drop nonce files older than the window (cheap: at most once a minute).
	 *
	 * @param string $dir Nonce directory.
	 * @param int    $ttl Lifetime.
	 * @return void
	 */
	private static function prune( $dir, $ttl ) {
		$stamp = $dir . '/.pruned';
		if ( is_file( $stamp ) && (int) filemtime( $stamp ) > time() - 60 ) {
			return;
		}
		touch( $stamp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- only sets the time; WP_Filesystem may need FTP details that a push does not have.
		foreach ( glob( $dir . '/*.php' ) ?: array() as $file ) {
			if ( (int) filemtime( $file ) < time() - $ttl ) {
				wp_delete_file( $file );
			}
		}
	}
}
