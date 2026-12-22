<?php

/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       https://siteinel.app
 * @since      1.0.0
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    Siteinel
 * @subpackage Siteinel/includes
 * @author     Your Name <email@example.com>
 */
class Siteinel {

	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Siteinel_Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $siteinel    The string used to uniquely identify this plugin.
	 */
	protected $siteinel;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;

	/**
	 * Define the core functionality of the plugin.
	 *
	 * Set the plugin name and the plugin version that can be used throughout the plugin.
	 * Load the dependencies, define the locale, and set the hooks for the admin area and
	 * the public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		if ( defined( 'SITEINEL_VERSION' ) ) {
			$this->version = SITEINEL_VERSION;
		} else {
			$this->version = '1.0.0';
		}
		$this->siteinel = 'siteinel';

		$this->load_dependencies();
		$this->set_locale();
		$this->define_admin_hooks();
		$this->define_public_hooks();

	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Include the following files that make up the plugin:
	 *
	 * - Siteinel_Loader. Orchestrates the hooks of the plugin.
	 * - Siteinel_i18n. Defines internationalization functionality.
	 * - Siteinel_Admin. Defines all hooks for the admin area.
	 * - Siteinel_Public. Defines all hooks for the public side of the site.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {

		/**
		 * The class responsible for orchestrating the actions and filters of the
		 * core plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-loader.php';

		/**
		 * The class responsible for defining internationalization functionality
		 * of the plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-i18n.php';

		/**
		 * HTTP client for App API handshake / authenticated calls.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-api-client.php';

		/**
		 * Settings with defaults, and the bridge into the bundled siteinel/core.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-settings.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-core-bridge.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-gate-sync.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-early-loader.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-state-store.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-wp-transport.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-https.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-sync.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-transient-nonce-store.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-push-receiver.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-behavior.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-escalation.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-admin-tools.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-honeypot.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-help.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-ajax-guard.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-content-guard.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-challenge-preview.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-robots.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-files.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-siteinel-activity.php';

		/**
		 * The class responsible for defining all actions that occur in the admin area.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-siteinel-admin.php';

		/**
		 * The class responsible for defining all actions that occur in the public-facing
		 * side of the site.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'public/class-siteinel-public.php';

		$this->loader = new Siteinel_Loader();

	}

	/**
	 * Define the locale for this plugin for internationalization.
	 *
	 * Uses the Siteinel_i18n class in order to set the domain and to register the hook
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function set_locale() {

		$plugin_i18n = new Siteinel_i18n();

		$this->loader->add_action( 'plugins_loaded', $plugin_i18n, 'load_plugin_textdomain' );
		// Static entry points: hooked directly (the loader expects object components).
		add_action( 'plugins_loaded', array( 'Siteinel_Core_Bridge', 'boot' ), 0 );
		add_action( 'admin_init', array( 'Siteinel_Settings', 'register' ) );
		Siteinel_Gate_Sync::register();
		Siteinel_Https::register();
		Siteinel_Early_Loader::register();
		Siteinel_Sync::register();
		Siteinel_Push_Receiver::register();
		Siteinel_Behavior::register();
		Siteinel_Escalation::register();
		Siteinel_Admin_Tools::register();
		Siteinel_Honeypot::register();
		Siteinel_Ajax_Guard::register();
		Siteinel_Content_Guard::register();
		Siteinel_Challenge_Preview::register();
		Siteinel_Robots::register();
		Siteinel_Files::register();
		Siteinel_Activity::register();

	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_admin_hooks() {

		$plugin_admin = new Siteinel_Admin( $this->get_siteinel(), $this->get_version() );

		$this->loader->add_action( 'admin_menu', $plugin_admin, 'add_settings_page' );
		add_action( 'admin_init', array( 'Siteinel_Settings', 'suggest_privacy_text' ) );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts' );

	}

	/**
	 * Register all of the hooks related to the public-facing functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_public_hooks() {

		$plugin_public = new Siteinel_Public( $this->get_siteinel(), $this->get_version() );

		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_scripts' );
		// Signing in, signing up and lost passwords are not pages of the theme.
		$this->loader->add_action( 'login_enqueue_scripts', $plugin_public, 'enqueue_scripts' );

	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_siteinel() {
		return $this->siteinel;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    Siteinel_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}

}
