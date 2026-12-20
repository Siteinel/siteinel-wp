<?php
/**
 * The public-facing side: adds the browser check to the site's pages.
 *
 * @package    Siteinel
 * @subpackage Siteinel/public
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\Gate;

/**
 * Enqueues public/js/siteinel-public.js, which reports to this site's own gate.
 */
class Siteinel_Public {

	/**
	 * @var string
	 */
	private $siteinel;

	/**
	 * @var string
	 */
	private $version;

	/**
	 * @param string $siteinel The name of the plugin.
	 * @param string $version  The version of this plugin.
	 */
	public function __construct( $siteinel, $version ) {
		$this->siteinel = $siteinel;
		$this->version  = $version;
	}

	/**
	 * Same markup for every visitor, so page caches can store it.
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		if ( ! Siteinel_Settings::behavior_check() || current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( $this->siteinel, plugin_dir_url( __FILE__ ) . 'js/siteinel-public.js', array(), $this->version, true );
		wp_add_inline_script( $this->siteinel, 'window.siteinelCheck = ' . wp_json_encode( array( 'url' => home_url( '/?' . Gate::REPORT_FIELD . '=1' ) ) ) . ';', 'before' );
	}
}
