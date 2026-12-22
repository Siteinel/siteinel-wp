<?php
/**
 * Connection tab: account, sync, page cache and push delivery.
 *
 * @package Siteinel
 *
 * @var bool                 $siteinel_connected
 * @var bool                 $siteinel_is_paid
 * @var string               $siteinel_plan
 * @var string               $siteinel_host
 * @var string               $siteinel_domain
 * @var array<string, mixed> $siteinel_sync
 * @var array<string, mixed> $siteinel_cache
 * @var string               $siteinel_cache_notice
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

$siteinel_key_id    = (string) get_option( 'siteinel_key_id', '' );
$siteinel_refreshed = isset( $_GET['siteinel_refreshed'] ) ? sanitize_key( wp_unslash( $_GET['siteinel_refreshed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

$siteinel_cache_states = array(
	'own'     => __( 'Siteinel drop-in installed', 'siteinel' ),
	'chained' => __( 'Siteinel runs before your cache plugin', 'siteinel' ),
	'foreign' => __( 'Owned by another plugin; Siteinel could not add its check', 'siteinel' ),
	'missing' => __( 'Not needed: no page cache found', 'siteinel' ),
);
?>
<?php if ( '1' === $siteinel_refreshed ) : ?>
	<div class="notice notice-success inline"><p><?php esc_html_e( 'Account refreshed.', 'siteinel' ); ?></p></div>
<?php elseif ( '0' === $siteinel_refreshed ) : ?>
	<div class="notice notice-error inline"><p><?php esc_html_e( 'Could not reach Siteinel. Protection keeps running on the local list.', 'siteinel' ); ?></p></div>
<?php endif; ?>

<?php if ( $siteinel_connected ) : ?>
	<section class="siteinel-card">
		<div class="siteinel-card-head">
			<div>
				<h2>
					<span class="siteinel-lamp" aria-hidden="true"></span>
					<?php
					/* translators: %s: hostname */
					echo esc_html( sprintf( __( 'Connected as %s', 'siteinel' ), $siteinel_domain ) );
					?>
				</h2>
				<p>
					<?php echo esc_html( Siteinel_Admin::plan_label( $siteinel_plan ) . ( isset( $siteinel_sync['status'] ) && 'active' !== $siteinel_sync['status'] ? ' (' . $siteinel_sync['status'] . ')' : '' ) ); ?>
					&middot;
					<?php echo esc_html( __( 'Account checked', 'siteinel' ) . ': ' . Siteinel_Admin::ago( $siteinel_sync['account_at'] ?? null ) ); ?>
				</p>
			</div>
			<div class="siteinel-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="siteinel_refresh_account" />
					<?php wp_nonce_field( 'siteinel_refresh_account' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Refresh account', 'siteinel' ); ?></button>
				</form>
				<?php if ( ! Siteinel_Admin::reconnecting() ) : ?>
					<a class="button" href="<?php echo esc_url( Siteinel_Admin::url( 'connection' ) . '&siteinel_reconnect=1#siteinel-connect' ); ?>"><?php esc_html_e( 'Reconnect', 'siteinel' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
		if ( Siteinel_Admin::reconnecting() ) {
			require plugin_dir_path( __FILE__ ) . 'siteinel-setup-code.php';
		}
		?>
	</section>
<?php else : ?>
	<section class="siteinel-card siteinel-split">
		<div>
			<h2><?php esc_html_e( 'Connect your account', 'siteinel' ); ?></h2>
			<p><?php esc_html_e( 'Enter the one-time setup code from your Siteinel account (Domains → Setup code). Codes expire in 24 hours.', 'siteinel' ); ?></p>
			<p>
				<?php esc_html_e( 'No account yet? Siteinel works without one.', 'siteinel' ); ?>
				<a href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/signup' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get an account', 'siteinel' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a>
			</p>
		</div>
		<?php require plugin_dir_path( __FILE__ ) . 'siteinel-setup-code.php'; ?>
	</section>
<?php endif; ?>

<div class="siteinel-columns">
	<?php if ( $siteinel_connected ) : ?>
		<section class="siteinel-card">
			<h2><?php esc_html_e( 'Sync', 'siteinel' ); ?></h2>
			<table class="siteinel-table">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'IP and user agent list version', 'siteinel' ); ?></th><td><?php echo isset( $siteinel_sync['list_version'] ) ? esc_html( Siteinel_Sync::version_label( (int) $siteinel_sync['list_version'] ) ) : esc_html__( 'bundled baseline', 'siteinel' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Last list pull', 'siteinel' ); ?></th><td><?php echo esc_html( Siteinel_Admin::ago( $siteinel_sync['last_pull_at'] ?? null ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Last push received', 'siteinel' ); ?></th><td><?php echo esc_html( Siteinel_Admin::ago( $siteinel_sync['last_push_at'] ?? null ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Last behavior report', 'siteinel' ); ?></th><td><?php echo esc_html( Siteinel_Admin::ago( $siteinel_sync['last_behavior_flush_at'] ?? null ) ); ?></td></tr>
					<?php if ( ! empty( $siteinel_sync['last_behavior_error'] ) ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Last behavior report error', 'siteinel' ); ?></th><td><code><?php echo esc_html( (string) $siteinel_sync['last_behavior_error'] ); ?></code> <?php echo esc_html( Siteinel_Admin::ago( $siteinel_sync['last_behavior_error_at'] ?? null ) ); ?></td></tr>
					<?php endif; ?>
					<?php if ( ! empty( $siteinel_sync['last_error'] ) ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Last connection error', 'siteinel' ); ?></th><td><code><?php echo esc_html( (string) $siteinel_sync['last_error'] ); ?></code> <?php echo esc_html( Siteinel_Admin::ago( $siteinel_sync['last_error_at'] ?? null ) ); ?></td></tr>
					<?php endif; ?>
					<?php if ( '' !== $siteinel_key_id ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Key id', 'siteinel' ); ?></th><td><code><?php echo esc_html( $siteinel_key_id ); ?></code></td></tr>
					<?php endif; ?>
				</tbody>
			</table>
		</section>
	<?php endif; ?>

	<section class="siteinel-card" id="siteinel-cache">
		<h2><?php esc_html_e( 'Page cache', 'siteinel' ); ?></h2>
		<table class="siteinel-table">
			<tbody>
				<tr><th scope="row"><?php esc_html_e( 'Early check (must-use loader)', 'siteinel' ); ?></th><td><?php echo $siteinel_cache['mu'] ? esc_html__( 'Installed', 'siteinel' ) : esc_html__( 'Not installed', 'siteinel' ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'advanced-cache.php', 'siteinel' ); ?></th><td><?php echo esc_html( $siteinel_cache_states[ $siteinel_cache['advanced_cache'] ] ?? $siteinel_cache['advanced_cache'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Cache plugin detected', 'siteinel' ); ?></th><td><?php echo '' !== $siteinel_cache['cache_plugin'] ? esc_html( $siteinel_cache['cache_plugin'] ) : esc_html__( 'None', 'siteinel' ); ?></td></tr>
			</tbody>
		</table>
		<?php if ( '' !== $siteinel_cache_notice ) : ?>
			<p class="siteinel-note"><?php echo esc_html( $siteinel_cache_notice ); ?></p>
		<?php endif; ?>
		<p><?php esc_html_e( 'Using Cloudflare or another CDN? See the Siteinel FAQ for the cache bypass rules.', 'siteinel' ); ?></p>
	</section>
</div>

<?php if ( $siteinel_connected ) : ?>
	<?php $siteinel_push_result = $siteinel_is_paid ? get_transient( Siteinel_Admin_Tools::PUSH_TEST_TRANSIENT ) : false; ?>
	<section class="siteinel-card" id="siteinel-push">
		<div class="siteinel-card-head">
			<div>
				<h2><?php esc_html_e( 'Push delivery', 'siteinel' ); ?></h2>
				<p><?php $siteinel_is_paid ? esc_html_e( 'Paid plans receive list updates by signed push to this site. The test asks Siteinel to send one now and reports what happened. It never changes your other plugins or firewall settings.', 'siteinel' ) : esc_html_e( 'Your plan pulls updates on its schedule. Push delivery comes with the paid plans.', 'siteinel' ); ?></p>
			</div>
			<?php if ( $siteinel_is_paid ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="siteinel_push_test" />
					<?php wp_nonce_field( 'siteinel_push_test' ); ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Send a test push', 'siteinel' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php if ( is_array( $siteinel_push_result ) && ! empty( $siteinel_push_result['ok'] ) ) : ?>
			<p class="siteinel-note siteinel-note-good" role="status"><?php esc_html_e( 'Push received. Updates will reach this site as soon as they are published.', 'siteinel' ); ?></p>
		<?php elseif ( is_array( $siteinel_push_result ) ) : ?>
			<div class="siteinel-note" role="status">
				<p>
					<strong><?php esc_html_e( 'The test push did not get through.', 'siteinel' ); ?></strong>
					<?php echo esc_html( (string) ( $siteinel_push_result['detail'] ?? $siteinel_push_result['error'] ?? '' ) ); ?>
					<?php if ( ! empty( $siteinel_push_result['help_url'] ) ) : ?>
						<a href="<?php echo esc_url( (string) $siteinel_push_result['help_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How to allow Siteinel pushes', 'siteinel' ); ?></a>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $siteinel_push_result['egress_ips'] ) && is_array( $siteinel_push_result['egress_ips'] ) ) : ?>
					<p><?php esc_html_e( 'Allow requests from these Siteinel addresses to the push route:', 'siteinel' ); ?> <code><?php echo esc_html( implode( ', ', array_map( 'strval', $siteinel_push_result['egress_ips'] ) ) ); ?></code></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Need a hand? Priority setup help is included with Guardian and Sentinel.', 'siteinel' ); ?></p>
			</div>
		<?php endif; ?>
	</section>
<?php endif; ?>
