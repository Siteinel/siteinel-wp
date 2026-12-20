<?php

/**
 * Settings screen: header, tabs and the open tab.
 *
 * @package Siteinel
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

$connected = (bool) get_option( 'siteinel_connected', false );
$sync      = Siteinel_Sync::status();
$plan      = (string) ( $sync['plan'] ?? get_option( 'siteinel_plan', '' ) );
$is_paid   = $connected && in_array( $plan, array( 'scout', 'guardian', 'sentinel' ), true );
$host      = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$domain    = (string) get_option( 'siteinel_domain', '' );
$domain    = '' !== $domain ? $domain : $host;
$open_tab  = Siteinel_Admin::tab();
$cache     = Siteinel_Early_Loader::for_site()->status();

$cache_notice = Siteinel_Early_Loader::notice_for( $cache );
?>
<div class="wrap siteinel-admin siteinel-screen">
	<div class="siteinel-header">
		<div class="siteinel-brand">
			<img src="<?php echo esc_url( plugin_dir_url( __DIR__ ) . 'images/siteinel-mark.png' ); ?>" alt="" width="44" height="44" />
			<div class="siteinel-grow">
				<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
				<p><?php echo esc_html( $connected ? $domain : $host ); ?></p>
			</div>
			<span class="siteinel-plan"><?php echo esc_html( $connected ? Siteinel_Admin::plan_label( $plan ) : __( 'No account', 'siteinel' ) ); ?></span>
			<a href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/login' ); ?>" target="_blank" rel="noopener"><?php $connected ? esc_html_e( 'Open your Siteinel account', 'siteinel' ) : esc_html_e( 'Sign in', 'siteinel' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a>
		</div>
		<nav class="siteinel-tabs" aria-label="<?php echo esc_attr( get_admin_page_title() ); ?>">
			<?php foreach ( Siteinel_Admin::tabs() as $siteinel_tab => $siteinel_label ) : ?>
				<a href="<?php echo esc_url( Siteinel_Admin::url( $siteinel_tab ) ); ?>"<?php echo $siteinel_tab === $open_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $siteinel_label ); ?></a>
			<?php endforeach; ?>
		</nav>
	</div>

	<div class="siteinel-main">
		<?php // WordPress moves its own notices to this line. ?>
		<hr class="wp-header-end" />
		<?php settings_errors( 'siteinel' ); ?>

		<?php require plugin_dir_path( __FILE__ ) . 'siteinel-tab-' . $open_tab . '.php'; ?>

		<p class="siteinel-foot">
			<?php esc_html_e( 'Siteinel does not track your visitors and sets no tracking cookies, also not for the behavior check.', 'siteinel' ); ?>
			<a href="<?php echo esc_url( Siteinel_Settings::PRIVACY_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'siteinel' ); ?></a>
			&middot;
			<a href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>"><?php esc_html_e( 'Suggested text for your own policy', 'siteinel' ); ?></a>
		</p>
	</div>
</div>
