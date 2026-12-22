<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * @link       https://siteinel.app
 * @since      1.0.0
 *
 * @package    Siteinel
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$siteinel_options = array(
	'siteinel_api_base',
	'siteinel_connected',
	'siteinel_domain',
	'siteinel_domain_id',
	'siteinel_plan',
	'siteinel_key_id',
	'siteinel_secret',
	'siteinel_ai_disallowed_paths',
	'siteinel_ai_allowed_paths',
	'siteinel_honeypot',
	'siteinel_robots_ai_rules',
	'siteinel_llms_serve',
	'siteinel_llms_intro',
	'siteinel_ai_catalog',
	'siteinel_behavior_check',
	'siteinel_block_failed_captchas',
	'siteinel_blocked_page',
	'siteinel_blocked_countries',
	'siteinel_country_header',
	'siteinel_dashboard_widget',
	'siteinel_behavior_failures',
	'siteinel_escalation_breaker_until',
	'siteinel_block_confirmed',
	'siteinel_block_search_engines',
	'siteinel_ip_header',
	'siteinel_ip_header_name',
	'siteinel_trusted_proxies',
	'siteinel_app_keys',
	'siteinel_sync_status',
	'siteinel_egress_ips',
);

/**
 * Delete handshake options for the current blog.
 *
 * @param array<int, string> $options Option names.
 */
$siteinel_delete_options = static function ( array $options ): void {
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	// Client state, one option per key (Siteinel_State_Store).
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress cannot list options by the start of their name, and this runs once.
	$states = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'siteinel_state_' ) . '%' ) );
	foreach ( $states as $state ) {
		delete_option( $state );
	}
};

if ( is_multisite() ) {
	$siteinel_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $siteinel_site_ids as $siteinel_site_id ) {
		switch_to_blog( (int) $siteinel_site_id );
		$siteinel_delete_options( $siteinel_options );
		restore_current_blog();
	}
} else {
	$siteinel_delete_options( $siteinel_options );
}

// The gate's own data (config, database or files, with visitor addresses) in wp-content/siteinel.
$siteinel_data_dir = defined( 'SITEINEL_DATA_DIR' ) ? rtrim( SITEINEL_DATA_DIR, '/' ) : WP_CONTENT_DIR . '/siteinel';
if ( is_dir( $siteinel_data_dir ) ) {
	foreach ( array( 'siteinel-*.sqlite*', 'counters/*.php', 'nonces/*.php', 'nonces/.pruned', 'lock-*.php', 'config.php*', 'list.php*', 'state.php', 'countries.bin*', 'index.php', '.htaccess' ) as $siteinel_pattern ) {
		foreach ( glob( $siteinel_data_dir . '/' . $siteinel_pattern ) ?: array() as $siteinel_file ) {
			wp_delete_file( $siteinel_file );
		}
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem can ask for FTP details, which nobody could enter here.
	foreach ( array( 'counters', 'nonces' ) as $siteinel_folder ) {
		if ( is_dir( $siteinel_data_dir . '/' . $siteinel_folder ) ) {
			rmdir( $siteinel_data_dir . '/' . $siteinel_folder );
		}
	}
	@rmdir( $siteinel_data_dir ); // Stays when the owner keeps other files there.
}
