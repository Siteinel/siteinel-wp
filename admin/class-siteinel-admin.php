<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://siteinel.app
 * @since      1.0.0
 *
 * @package    Siteinel
 * @subpackage Siteinel/admin
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Siteinel
 * @subpackage Siteinel/admin
 * @author     Your Name <email@example.com>
 */
class Siteinel_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $siteinel    The ID of this plugin.
	 */
	private $siteinel;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * @var bool The code posted with this request was refused.
	 */
	private static $connect_failed = false;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string    $siteinel       The name of this plugin.
	 * @param      string    $version    The version of this plugin.
	 */
	public function __construct( $siteinel, $version ) {

		$this->siteinel = $siteinel;
		$this->version = $version;

	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles( $hook_suffix ) {
		if ( ! self::shows_activity( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style( $this->siteinel, plugin_dir_url( __FILE__ ) . 'css/siteinel-admin.css', array(), $this->version, 'all' );
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_scripts( $hook_suffix ) {
		if ( ! self::shows_activity( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_script( $this->siteinel, plugin_dir_url( __FILE__ ) . 'js/siteinel-activity.js', array(), $this->version, true );
		if ( 'settings_page_siteinel' === $hook_suffix ) {
			wp_enqueue_script( $this->siteinel . '-settings', plugin_dir_url( __FILE__ ) . 'js/siteinel-settings.js', array(), $this->version, true );
		}
	}

	/**
	 * The settings screen, and the dashboard when it has the AI visits box.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return bool
	 */
	private static function shows_activity( $hook_suffix ) {
		return 'settings_page_siteinel' === $hook_suffix || ( 'index.php' === $hook_suffix && Siteinel_Settings::dashboard_widget() && current_user_can( 'manage_options' ) );
	}

	/**
	 * Settings → Siteinel menu.
	 *
	 * @since 1.0.0
	 */
	public function add_settings_page() {
		add_options_page(
			__( 'Siteinel', 'siteinel' ),
			__( 'Siteinel', 'siteinel' ),
			'manage_options',
			'siteinel',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Tabs of the settings screen: key => label.
	 *
	 * @return array<string, string>
	 */
	public static function tabs() {
		return array(
			'overview'   => __( 'Overview', 'siteinel' ),
			'protection' => __( 'Protection', 'siteinel' ),
			'connection' => __( 'Connection', 'siteinel' ),
		);
	}

	/**
	 * The open tab.
	 *
	 * @return string
	 */
	public static function tab() {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		return isset( self::tabs()[ $tab ] ) ? $tab : 'overview';
	}

	/**
	 * Address of a tab.
	 *
	 * @param string $tab    Tab key.
	 * @param string $anchor Optional id to jump to.
	 * @return string
	 */
	public static function url( $tab = 'overview', $anchor = '' ) {
		return admin_url( 'options-general.php?page=siteinel' . ( 'overview' === $tab ? '' : '&tab=' . $tab ) . ( '' === $anchor ? '' : '#' . $anchor ) );
	}

	/**
	 * Plan name as people know it.
	 *
	 * @param string $plan Plan slug.
	 * @return string
	 */
	public static function plan_label( $plan ) {
		$names = array(
			'free_account' => __( 'Free plan', 'siteinel' ),
			'scout'        => 'Scout',
			'guardian'     => 'Guardian',
			'sentinel'     => 'Sentinel',
		);

		return $names[ $plan ] ?? ( in_array( $plan, array( '', 'no_account' ), true ) ? __( 'unknown plan', 'siteinel' ) : $plan );
	}

	/**
	 * A moment as "5 minutes ago".
	 *
	 * @param mixed $time Unix time, or null.
	 * @return string
	 */
	public static function ago( $time ) {
		/* translators: %s: human time diff */
		return is_int( $time ) && $time > 0 ? sprintf( __( '%s ago', 'siteinel' ), human_time_diff( $time ) ) : __( 'never', 'siteinel' );
	}

	/**
	 * What the owner should look at, as rows for the overview.
	 *
	 * @param array<string, mixed> $sync  Sync status.
	 * @param string               $cache Cache notice, or ''.
	 * @return list<array{text: string, url: string, label: string}>
	 */
	public static function attention( array $sync, $cache ) {
		$rows    = array();
		$details = __( 'Details', 'siteinel' );
		if ( get_option( 'siteinel_connected' ) ) {
			if ( ! empty( $sync['last_error'] ) ) {
				$rows[] = array( 'text' => __( 'The last connection to Siteinel failed. Protection keeps running on the local list.', 'siteinel' ), 'url' => self::url( 'connection' ), 'label' => $details );
			}
			if ( ! empty( $sync['status'] ) && 'active' !== $sync['status'] ) {
				$rows[] = array( 'text' => __( 'Your Siteinel plan is not active.', 'siteinel' ), 'url' => self::url( 'connection' ), 'label' => $details );
			}
		}
		if ( '' !== Siteinel_Honeypot::missing_robots_lines() ) {
			$rows[] = array( 'text' => __( 'Your site has its own robots.txt file, so Siteinel cannot add the decoys to it. Add a few lines yourself.', 'siteinel' ), 'url' => self::url( 'protection', 'siteinel-honeypot' ), 'label' => __( 'Show the lines', 'siteinel' ) );
		}
		if ( '' !== $cache ) {
			$rows[] = array( 'text' => $cache, 'url' => self::url( 'connection', 'siteinel-cache' ), 'label' => $details );
		}

		return $rows;
	}

	/**
	 * Whether a connected site shows an open code box: after "Reconnect", and while a new code was refused.
	 *
	 * @return bool
	 */
	public static function reconnecting() {
		return self::$connect_failed || isset( $_GET['siteinel_reconnect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
	}

	/**
	 * Handle connect form + render settings.
	 *
	 * @since 1.0.0
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['siteinel_connect_nonce'] ) ) {
			// Dies on an invalid nonce; returns only when the request is genuine.
			check_admin_referer( 'siteinel_connect', 'siteinel_connect_nonce' );
			self::$connect_failed = ! $this->handle_connect_submit();
		}

		require plugin_dir_path( __FILE__ ) . 'partials/siteinel-admin-display.php';
	}

	/**
	 * Run the handshake when a setup code is posted.
	 *
	 * @since 1.0.0
	 * @return bool Whether the site is connected with the new code.
	 */
	private function handle_connect_submit() {
		$code = isset( $_POST['siteinel_setup_code'] ) ? strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['siteinel_setup_code'] ) ) ) : '';
		if ( $code === '' ) {
			add_settings_error( 'siteinel', 'siteinel_code_missing', __( 'Enter a setup code to connect.', 'siteinel' ), 'error' );
			return false;
		}

		if ( ! preg_match( '/^[A-Z0-9]{6,12}$/', $code ) ) {
			add_settings_error( 'siteinel', 'siteinel_code_invalid', __( 'That is not a setup code. It looks like BCDF-2345.', 'siteinel' ), 'error' );
			return false;
		}

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || $host === '' ) {
			add_settings_error( 'siteinel', 'siteinel_host', __( 'Could not determine this site hostname.', 'siteinel' ), 'error' );
			return false;
		}

		$client = new Siteinel_Api_Client( $this->version );
		$result = $client->handshake( $code, $host );

		if ( is_wp_error( $result ) ) {
			add_settings_error(
				'siteinel',
				'siteinel_handshake',
				esc_html( $result->get_error_message() ),
				'error'
			);
			return false;
		}

		update_option( 'siteinel_connected', true, false );
		update_option( 'siteinel_domain', isset( $result['domain'] ) ? (string) $result['domain'] : $host, false );
		update_option( 'siteinel_domain_id', isset( $result['domain_id'] ) ? (string) $result['domain_id'] : '', false );
		update_option( 'siteinel_plan', isset( $result['plan'] ) ? (string) $result['plan'] : '', false );
		update_option( 'siteinel_key_id', isset( $result['key_id'] ) ? (string) $result['key_id'] : '', false );

		// The API secret is kept only in the gate's guarded config.php (Siteinel_Sync::on_connected).
		delete_option( 'siteinel_secret' );

		/**
		 * Fires after a successful handshake. The gate config picks up the new plan here, and
		 * the account refresh (#22) pulls the App snapshot that replaces the bundled baseline.
		 *
		 * @param array<string, mixed> $result Handshake response.
		 */
		do_action( 'siteinel_connected', $result );

		add_settings_error( 'siteinel', 'siteinel_connected', __( 'Connected to Siteinel.', 'siteinel' ), 'success' );

		return true;
	}


}
