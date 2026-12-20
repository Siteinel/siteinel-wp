<?php
/**
 * siteinel/core StateStore backed by WordPress options.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\State\StateStore;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\GateStateStore;

/**
 * Core client state (RTT samples, failure log) as non-autoloaded options. The API credential
 * is the exception: it lives in the gate's guarded config.php so the early gate can sign App
 * calls with the same, rotated secret (see GateStateStore).
 */
class Siteinel_State_Store implements StateStore {

	const PREFIX = 'siteinel_state_';

	/**
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		if ( GateStateStore::CREDENTIALS === $key ) {
			$config = Config::load();
			return null !== $config && null !== ( $config->values['credentials'] ?? null ) ? $config->values['credentials'] : $default;
		}

		return get_option( self::option( $key ), $default );
	}

	/**
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public function set( string $key, mixed $value ): void {
		if ( GateStateStore::CREDENTIALS === $key ) {
			Config::write( array( 'credentials' => $value ) );
			return;
		}
		update_option( self::option( $key ), $value, false );
	}

	/**
	 * @param string $key Key.
	 * @return void
	 */
	public function forget( string $key ): void {
		if ( GateStateStore::CREDENTIALS === $key ) {
			Config::write( array( 'credentials' => null ) );
			return;
		}
		delete_option( self::option( $key ) );
	}

	/**
	 * @param string $key Core key such as siteinel.credentials.
	 * @return string
	 */
	public static function option( $key ) {
		return self::PREFIX . str_replace( '.', '_', $key );
	}
}
