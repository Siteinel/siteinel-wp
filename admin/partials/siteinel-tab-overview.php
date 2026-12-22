<?php
/**
 * Overview tab: is the site guarded, what needs attention, AI visits, and a summary of the other tabs.
 *
 * @package Siteinel
 *
 * @var bool                 $siteinel_connected
 * @var bool                 $siteinel_is_paid
 * @var string               $siteinel_plan
 * @var string               $siteinel_host
 * @var array<string, mixed> $siteinel_sync
 * @var array<string, mixed> $siteinel_cache
 * @var string               $siteinel_cache_notice
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

$siteinel_pulled = $siteinel_sync['last_pull_at'] ?? null;
$siteinel_config = Siteinel\WP\Gate\Config::load();
// Without its settings file the gate lets everybody in.
$siteinel_guarded = null !== $siteinel_config && $siteinel_config->values['enabled'];
if ( ! $siteinel_guarded ) {
	/* translators: %s: directory path */
	$siteinel_intro = sprintf( __( 'Siteinel is not protecting this site: it cannot write to %s. Make that folder writable.', 'siteinel' ), Siteinel\WP\Gate\Config::dataDir() );
} elseif ( ! $siteinel_connected ) {
	$siteinel_intro = __( 'Siteinel works without an account, with the list of AI companies that came with this release. Connect an account to keep that list up to date.', 'siteinel' );
} elseif ( ! is_int( $siteinel_pulled ) ) {
	$siteinel_intro = __( 'The list that came with this release is in use until the first update arrives.', 'siteinel' );
} else {
	/* translators: %s: time, such as "5 minutes ago" */
	$siteinel_intro = sprintf( __( 'The bot list was updated %s.', 'siteinel' ), Siteinel_Admin::ago( $siteinel_pulled ) );
	// A plan that ended promises nothing.
	if ( 'active' === ( $siteinel_sync['status'] ?? 'active' ) ) {
		$siteinel_intro .= ' ' . ( $siteinel_is_paid ? __( 'New versions arrive as soon as they are published.', 'siteinel' ) : __( 'Your plan pulls updates on its schedule.', 'siteinel' ) );
	}
}

$siteinel_closed = Siteinel_Settings::ai_disallowed_paths();
if ( array() === $siteinel_closed ) {
	$siteinel_ai_state = __( 'Off', 'siteinel' );
} elseif ( ! in_array( '/', $siteinel_closed, true ) ) {
	$siteinel_ai_state = __( 'Closed on some URLs', 'siteinel' );
} else {
	$siteinel_ai_state = array() === Siteinel_Settings::ai_allowed_paths() ? __( 'Closed on the whole site', 'siteinel' ) : __( 'Closed, with exceptions', 'siteinel' );
}
$siteinel_on_off = static function ( $on ) {
	return $on ? __( 'On', 'siteinel' ) : __( 'Off', 'siteinel' );
};
// Label, state, and whether it is on.
$siteinel_guards = array(
	array( __( 'AI bots', 'siteinel' ), $siteinel_ai_state, array() !== $siteinel_closed ),
	array( __( 'Confirmed bots', 'siteinel' ), Siteinel_Settings::block_confirmed() ? __( 'Blocked: 403 Forbidden', 'siteinel' ) : __( 'Hard challenge', 'siteinel' ), true ),
	array( __( 'Behavior check', 'siteinel' ), $siteinel_on_off( Siteinel_Settings::behavior_check() ), Siteinel_Settings::behavior_check() ),
	array( __( 'Block after five wrong captchas', 'siteinel' ), $siteinel_on_off( Siteinel_Settings::block_failed_captchas() ), Siteinel_Settings::block_failed_captchas() ),
	array( __( 'AI honeypot', 'siteinel' ), $siteinel_on_off( Siteinel_Settings::honeypot() ), Siteinel_Settings::honeypot() ),
	array( __( 'Web search engines', 'siteinel' ), Siteinel_Settings::block_search_engines() ? __( 'Blocked: 403 Forbidden', 'siteinel' ) : __( 'Let through', 'siteinel' ), Siteinel_Settings::block_search_engines() ),
);
$siteinel_links  = array(
	array( __( 'Account', 'siteinel' ), Siteinel_Admin::plan_label( $siteinel_plan ), true ),
	array( __( 'Last list pull', 'siteinel' ), Siteinel_Admin::ago( $siteinel_pulled ), is_int( $siteinel_pulled ) ),
	array( __( 'Last push received', 'siteinel' ), $siteinel_is_paid ? Siteinel_Admin::ago( $siteinel_sync['last_push_at'] ?? null ) : __( 'Paid plans', 'siteinel' ), $siteinel_is_paid && ! empty( $siteinel_sync['last_push_at'] ) ),
	array( __( 'Last behavior report', 'siteinel' ), Siteinel_Admin::ago( $siteinel_sync['last_behavior_flush_at'] ?? null ), ! empty( $siteinel_sync['last_behavior_flush_at'] ) ),
	array( __( 'Early check', 'siteinel' ), $siteinel_cache['mu'] ? __( 'Installed', 'siteinel' ) : __( 'Not installed', 'siteinel' ), (bool) $siteinel_cache['mu'] ),
);
$siteinel_boxes  = array( 'protection' => $siteinel_guards ) + ( $siteinel_connected ? array( 'connection' => $siteinel_links ) : array() );
?>
<section class="siteinel-hero<?php echo $siteinel_guarded ? '' : ' siteinel-hero-off'; ?>">
	<div class="siteinel-grow">
		<h2><?php $siteinel_guarded ? esc_html_e( 'Your site is guarded', 'siteinel' ) : esc_html_e( 'Your site is not guarded', 'siteinel' ); ?></h2>
		<p><?php echo esc_html( $siteinel_intro ); ?></p>
		<div class="siteinel-actions">
			<?php if ( ! $siteinel_connected ) : ?>
				<a class="button siteinel-light" href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/signup' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a free account', 'siteinel' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a>
			<?php endif; ?>
			<a class="button <?php echo $siteinel_connected ? 'siteinel-light' : 'siteinel-ghost'; ?>" href="<?php echo esc_url( Siteinel_Admin::url( 'protection', 'siteinel-try' ) ); ?>"><?php esc_html_e( 'See what a bot sees', 'siteinel' ); ?></a>
			<a class="button siteinel-ghost" href="<?php echo esc_url( Siteinel_Admin::url( 'protection' ) ); ?>"><?php esc_html_e( 'Change protection', 'siteinel' ); ?></a>
		</div>
	</div>
	<svg class="siteinel-tiles" aria-hidden="true" viewBox="0 0 228 124" width="228" height="124">
		<?php for ( $siteinel_i = 0; $siteinel_i < 45; $siteinel_i++ ) : ?>
			<rect x="<?php echo (int) ( $siteinel_i % 9 * 26 ); ?>" y="<?php echo (int) ( intdiv( $siteinel_i, 9 ) * 26 ); ?>" width="20" height="20" rx="3" class="siteinel-tile-<?php echo 23 === $siteinel_i ? 'lit' : (int) ( ( $siteinel_i * 5 + intdiv( $siteinel_i, 9 ) ) % 3 ); ?>" />
		<?php endfor; ?>
	</svg>
</section>

<?php foreach ( Siteinel_Admin::attention( $siteinel_sync, $siteinel_cache_notice ) as $siteinel_row ) : ?>
	<div class="siteinel-note siteinel-note-row">
		<span class="siteinel-lamp siteinel-lamp-alert" aria-hidden="true"></span>
		<p class="siteinel-grow"><?php echo esc_html( $siteinel_row['text'] ); ?></p>
		<a class="button" href="<?php echo esc_url( $siteinel_row['url'] ); ?>"><?php echo esc_html( $siteinel_row['label'] ); ?></a>
	</div>
<?php endforeach; ?>

<?php if ( ! $siteinel_connected ) : ?>
	<section class="siteinel-card siteinel-split">
		<div>
			<h2><?php esc_html_e( 'Already have an account?', 'siteinel' ); ?></h2>
			<p><?php esc_html_e( 'Enter the one-time setup code from your Siteinel account (Domains → Setup code). Codes expire in 24 hours.', 'siteinel' ); ?></p>
		</div>
		<?php require plugin_dir_path( __FILE__ ) . 'siteinel-setup-code.php'; ?>
	</section>
<?php endif; ?>

<section class="siteinel-card">
	<?php Siteinel_Activity::render(); ?>
</section>

<div class="siteinel-columns">
	<?php foreach ( $siteinel_boxes as $siteinel_box => $siteinel_rows ) : ?>
		<section class="siteinel-card">
			<div class="siteinel-card-head">
				<h2><?php echo esc_html( Siteinel_Admin::tabs()[ $siteinel_box ] ); ?></h2>
				<a href="<?php echo esc_url( Siteinel_Admin::url( $siteinel_box ) ); ?>"><?php 'protection' === $siteinel_box ? esc_html_e( 'Change', 'siteinel' ) : esc_html_e( 'Details', 'siteinel' ); ?></a>
			</div>
			<ul class="siteinel-states">
				<?php foreach ( $siteinel_rows as list( $siteinel_label, $siteinel_state, $siteinel_on ) ) : ?>
					<li><span class="siteinel-lamp<?php echo $siteinel_on ? '' : ' siteinel-lamp-off'; ?>" aria-hidden="true"></span><span class="siteinel-grow"><?php echo esc_html( $siteinel_label ); ?></span> <span class="siteinel-state"><?php echo esc_html( $siteinel_state ); ?></span></li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endforeach; ?>
</div>

<?php if ( Siteinel_Admin_Tools::show_upgrade_prompt() ) : ?>
	<section class="siteinel-card">
		<div class="siteinel-card-head">
			<h2><?php esc_html_e( 'What an account adds', 'siteinel' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="siteinel_dismiss_upgrade" />
				<?php wp_nonce_field( 'siteinel_dismiss_upgrade' ); ?>
				<button type="submit" class="button-link"><?php esc_html_e( 'Not now', 'siteinel' ); ?></button>
			</form>
		</div>
		<div class="siteinel-scroll">
			<table class="siteinel-table siteinel-compare">
				<thead>
					<tr>
						<td></td>
						<th scope="col"><?php esc_html_e( 'No account', 'siteinel' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Free account', 'siteinel' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Paid plans', 'siteinel' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Bot list', 'siteinel' ); ?></th><td><?php esc_html_e( 'Comes with each release', 'siteinel' ); ?></td><td><?php esc_html_e( 'Updated once a year', 'siteinel' ); ?></td><td><?php esc_html_e( 'Updated often, sent by push', 'siteinel' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'AI crawlers', 'siteinel' ); ?></th><td><?php esc_html_e( 'AI companies', 'siteinel' ); ?></td><td><?php esc_html_e( 'AI companies', 'siteinel' ); ?></td><td><?php esc_html_e( 'Also big platforms such as Meta and Google', 'siteinel' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Challenge', 'siteinel' ); ?></th><td><?php esc_html_e( 'Basic captcha', 'siteinel' ); ?></td><td><?php esc_html_e( 'Basic captcha', 'siteinel' ); ?></td><td><?php esc_html_e( 'Dynamic: light, medium and hard', 'siteinel' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Helps flag new crawlers', 'siteinel' ); ?></th><td><?php esc_html_e( 'No', 'siteinel' ); ?></td><td><?php esc_html_e( 'Yes', 'siteinel' ); ?></td><td><?php esc_html_e( 'Yes', 'siteinel' ); ?></td></tr>
				</tbody>
			</table>
		</div>
	</section>
<?php endif; ?>
