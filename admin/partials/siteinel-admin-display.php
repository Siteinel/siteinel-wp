<?php

/**
 * Admin settings / connect UI.
 *
 * @package Siteinel
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

$connected = (bool) get_option( 'siteinel_connected', false );
$key_id    = (string) get_option( 'siteinel_key_id', '' );
$plan      = (string) get_option( 'siteinel_plan', '' );
$domain    = (string) get_option( 'siteinel_domain', '' );
$host      = wp_parse_url( home_url(), PHP_URL_HOST );
$settings  = admin_url( 'options-general.php?page=siteinel' );
// A connected site needs no code: the box opens only to connect again.
$locked = $connected && ! Siteinel_Admin::reconnecting();
?>

<div class="wrap siteinel-admin">
	<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

	<?php settings_errors( 'siteinel' ); ?>

	<h2><?php esc_html_e( 'AI visits', 'siteinel' ); ?></h2>
	<?php Siteinel_Activity::render(); ?>

	<?php if ( Siteinel_Admin_Tools::show_upgrade_prompt() ) : ?>
		<div class="siteinel-card siteinel-upsell">
			<h2><?php esc_html_e( 'Get updates with a free Siteinel account', 'siteinel' ); ?></h2>
			<p><?php esc_html_e( 'Without an account, Siteinel protects you with the list of AI companies bundled in this release only. A free account updates that list once a year and lets your site help flag new crawlers. Paid plans add the AI crawlers of big platforms such as Meta and Google, frequent updates, push delivery and stronger challenges.', 'siteinel' ); ?></p>
			<div>
				<a class="button button-primary" href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/signup' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a free account', 'siteinel' ); ?></a>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteinel-inline">
					<input type="hidden" name="action" value="siteinel_dismiss_upgrade" />
					<?php wp_nonce_field( 'siteinel_dismiss_upgrade' ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Not now', 'siteinel' ); ?></button>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $connected ) : ?>
		<div class="notice notice-success inline">
			<p>
				<?php
				printf(
					/* translators: 1: hostname, 2: plan slug */
					esc_html__( 'Connected as %1$s (%2$s).', 'siteinel' ),
					esc_html( $domain !== '' ? $domain : (string) $host ),
					esc_html( $plan !== '' ? $plan : __( 'unknown plan', 'siteinel' ) )
				);
				?>
			</p>
			<p><a href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/login' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open your Siteinel account', 'siteinel' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a></p>
			<?php if ( $key_id !== '' ) : ?>
				<p><code><?php echo esc_html( $key_id ); ?></code></p>
			<?php endif; ?>
		</div>

		<?php
		$sync      = Siteinel_Sync::status();
		$when      = static function ( $ts ) {
			return is_int( $ts ) && $ts > 0 ? sprintf( /* translators: %s: human time diff */ __( '%s ago', 'siteinel' ), human_time_diff( $ts ) ) : __( 'never', 'siteinel' );
		};
		$refreshed = isset( $_GET['siteinel_refreshed'] ) ? sanitize_key( wp_unslash( $_GET['siteinel_refreshed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		?>
		<?php if ( '1' === $refreshed ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Account refreshed.', 'siteinel' ); ?></p></div>
		<?php elseif ( '0' === $refreshed ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'Could not reach Siteinel. Protection keeps running on the local list.', 'siteinel' ); ?></p></div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Sync', 'siteinel' ); ?></h2>
		<table class="widefat striped siteinel-sync" style="max-width:640px">
			<tbody>
				<tr><th><?php esc_html_e( 'Plan', 'siteinel' ); ?></th><td><?php echo esc_html( (string) ( $sync['plan'] ?? $plan ) ); ?><?php echo isset( $sync['status'] ) && 'active' !== $sync['status'] ? ' (' . esc_html( (string) $sync['status'] ) . ')' : ''; ?></td></tr>
				<tr><th><?php esc_html_e( 'IP and user agent list version', 'siteinel' ); ?></th><td><?php echo isset( $sync['list_version'] ) ? esc_html( Siteinel_Sync::version_label( (int) $sync['list_version'] ) ) : esc_html__( 'bundled baseline', 'siteinel' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Last list pull', 'siteinel' ); ?></th><td><?php echo esc_html( $when( $sync['last_pull_at'] ?? null ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Last push received', 'siteinel' ); ?></th><td><?php echo esc_html( $when( $sync['last_push_at'] ?? null ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Last behavior report', 'siteinel' ); ?></th><td><?php echo esc_html( $when( $sync['last_behavior_flush_at'] ?? null ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Account checked', 'siteinel' ); ?></th><td><?php echo esc_html( $when( $sync['account_at'] ?? null ) ); ?></td></tr>
				<?php if ( ! empty( $sync['last_behavior_error'] ) ) : ?>
					<tr><th><?php esc_html_e( 'Last behavior report error', 'siteinel' ); ?></th><td><code><?php echo esc_html( (string) $sync['last_behavior_error'] ); ?></code> <?php echo esc_html( $when( $sync['last_behavior_error_at'] ?? null ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( ! empty( $sync['last_error'] ) ) : ?>
					<tr><th><?php esc_html_e( 'Last connection error', 'siteinel' ); ?></th><td><code><?php echo esc_html( (string) $sync['last_error'] ); ?></code> <?php echo esc_html( $when( $sync['last_error_at'] ?? null ) ); ?></td></tr>
				<?php endif; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="siteinel_refresh_account" />
			<?php wp_nonce_field( 'siteinel_refresh_account' ); ?>
			<?php submit_button( __( 'Refresh account', 'siteinel' ), 'secondary', 'submit', false ); ?>
		</form>

		<?php
		$push_result = get_transient( Siteinel_Admin_Tools::PUSH_TEST_TRANSIENT );
		$is_paid     = in_array( (string) ( $sync['plan'] ?? $plan ), array( 'scout', 'guardian', 'sentinel' ), true );
		?>
		<h2><?php esc_html_e( 'Push delivery', 'siteinel' ); ?></h2>
		<?php if ( $is_paid ) : ?>
			<p class="description"><?php esc_html_e( 'Paid plans receive list updates by signed push to this site. The test asks Siteinel to send one now and reports what happened. It never changes your other plugins or firewall settings.', 'siteinel' ); ?></p>
			<?php if ( is_array( $push_result ) ) : ?>
				<div class="notice inline <?php echo ! empty( $push_result['ok'] ) ? 'notice-success' : 'notice-error'; ?>">
					<p>
						<?php if ( ! empty( $push_result['ok'] ) ) : ?>
							<?php esc_html_e( 'Push received. Updates will reach this site as soon as they are published.', 'siteinel' ); ?>
						<?php else : ?>
							<strong><?php esc_html_e( 'The test push did not get through.', 'siteinel' ); ?></strong>
							<?php echo esc_html( (string) ( $push_result['detail'] ?? $push_result['error'] ?? '' ) ); ?>
							<?php if ( ! empty( $push_result['help_url'] ) ) : ?>
								<a href="<?php echo esc_url( (string) $push_result['help_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How to allow Siteinel pushes', 'siteinel' ); ?></a>
							<?php endif; ?>
						<?php endif; ?>
					</p>
					<?php if ( empty( $push_result['ok'] ) && ! empty( $push_result['egress_ips'] ) && is_array( $push_result['egress_ips'] ) ) : ?>
						<p><?php esc_html_e( 'Allow requests from these Siteinel addresses to the push route:', 'siteinel' ); ?> <code><?php echo esc_html( implode( ', ', array_map( 'strval', $push_result['egress_ips'] ) ) ); ?></code></p>
					<?php endif; ?>
					<?php if ( empty( $push_result['ok'] ) ) : ?>
						<p class="description"><?php esc_html_e( 'Need a hand? Priority setup help is included with Guardian and Sentinel.', 'siteinel' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="siteinel_push_test" />
				<?php wp_nonce_field( 'siteinel_push_test' ); ?>
				<?php submit_button( __( 'Send a test push', 'siteinel' ), 'secondary', 'submit', false ); ?>
			</form>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Your plan pulls updates on its schedule. Push delivery comes with the paid plans.', 'siteinel' ); ?></p>
		<?php endif; ?>
	<?php else : ?>
		<p><?php esc_html_e( 'Enter the one-time setup code from your Siteinel account (Domains → Setup code). Codes expire in 24 hours.', 'siteinel' ); ?></p>
		<p>
			<?php esc_html_e( 'No account yet? Siteinel works without one.', 'siteinel' ); ?>
			<a href="<?php echo esc_url( Siteinel_Admin_Tools::ACCOUNT_URL . '/signup' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get an account', 'siteinel' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a>
		</p>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( $settings ); ?>" id="siteinel-connect">
		<?php wp_nonce_field( 'siteinel_connect', 'siteinel_connect_nonce' ); ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="siteinel_setup_code"><?php esc_html_e( 'Setup code', 'siteinel' ); ?></label></th>
				<td>
					<input name="siteinel_setup_code" id="siteinel_setup_code" type="text" pattern="[A-Za-z0-9 \-]{6,14}" maxlength="14" autocapitalize="characters" spellcheck="false" class="regular-text" autocomplete="one-time-code" aria-describedby="siteinel_setup_code_help" <?php echo $locked ? 'disabled' : 'required'; ?><?php echo $connected && ! $locked ? ' autofocus' : ''; ?> />
					<p class="description" id="siteinel_setup_code_help"><?php $locked ? esc_html_e( 'This site is connected. Press Reconnect to enter a new code.', 'siteinel' ) : esc_html_e( 'Code from your Siteinel account, such as BCDF-2345.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'This site', 'siteinel' ); ?></th>
				<td><code><?php echo esc_html( (string) $host ); ?></code></td>
			</tr>
		</table>

		<p class="submit">
			<?php if ( $locked ) : ?>
				<a class="button" href="<?php echo esc_url( $settings . '&siteinel_reconnect=1#siteinel-connect' ); ?>"><?php esc_html_e( 'Reconnect', 'siteinel' ); ?></a>
			<?php else : ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'siteinel' ); ?></button>
				<?php if ( $connected ) : ?>
					<a class="button" href="<?php echo esc_url( $settings . '#siteinel-connect' ); ?>"><?php esc_html_e( 'Cancel', 'siteinel' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
		</p>
	</form>

	<hr />
	<h2><?php esc_html_e( 'Protection', 'siteinel' ); ?></h2>
	<form method="post" action="options.php">
		<?php settings_fields( 'siteinel' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="siteinel_ai_disallowed_paths"><?php esc_html_e( 'URLs closed to AI bots', 'siteinel' ); ?></label></th>
				<td>
					<textarea name="<?php echo esc_attr( Siteinel_Settings::AI_DISALLOWED_PATHS ); ?>" id="siteinel_ai_disallowed_paths" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", Siteinel_Settings::ai_disallowed_paths() ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Bots that identify themselves as AI (GPTBot, ClaudeBot, PerplexityBot and others) always get 403 Forbidden on these URLs. One rule per line, written as in robots.txt: "/" is the whole site, "/members/" is that section, "/*.pdf$" is every PDF. Leave empty to turn this check off. Posts on these URLs are also kept out of feeds, search, archives and the REST API for these bots.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="siteinel_ai_allowed_paths"><?php esc_html_e( 'URLs open to AI bots', 'siteinel' ); ?></label></th>
				<td>
					<textarea name="<?php echo esc_attr( Siteinel_Settings::AI_ALLOWED_PATHS ); ?>" id="siteinel_ai_allowed_paths" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", Siteinel_Settings::ai_allowed_paths() ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Exceptions: pages, routes or API endpoints AI bots may use, for example "/blog/" or "/wp-json/wp/v2/posts". When a URL matches both lists, the longer rule wins. Addresses listed for bad behavior are still challenged here.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Confirmed bots', 'siteinel' ); ?></th>
				<td>
					<fieldset>
						<label><input type="radio" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_CONFIRMED ); ?>" value="0" <?php checked( ! Siteinel_Settings::block_confirmed() ); ?> /> <?php esc_html_e( 'Show a hard challenge (recommended)', 'siteinel' ); ?></label><br />
						<label><input type="radio" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_CONFIRMED ); ?>" value="1" <?php checked( Siteinel_Settings::block_confirmed() ); ?> /> <?php esc_html_e( 'Block with 403 Forbidden', 'siteinel' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Applies only to addresses Siteinel has confirmed as bots (confidence 95% or more). Other addresses are allowed or challenged, not blocked.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Web search engines', 'siteinel' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_SEARCH_ENGINES ); ?>" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_SEARCH_ENGINES ); ?>" value="1" <?php checked( Siteinel_Settings::block_search_engines() ); ?> /> <?php esc_html_e( 'Block web search engines', 'siteinel' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off by default: Google, Bing, Amazon search (Amzn-SearchBot, Amzn-User) and other search engines are let through. When on, they get 403 Forbidden on every URL except robots.txt, and your pages will drop out of search results.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Behavior check', 'siteinel' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( Siteinel_Settings::BEHAVIOR_CHECK ); ?>" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( Siteinel_Settings::BEHAVIOR_CHECK ); ?>" value="1" <?php checked( Siteinel_Settings::behavior_check() ); ?> /> <?php esc_html_e( 'Show a captcha to visitors that behave like a bot', 'siteinel' ); ?></label>
					<p class="description"><?php esc_html_e( 'Catches agents that hide behind a normal browser name and an unlisted address: very fast reading, missing browser headers, opening decoys, or a browser driven by software. Adds a small script to your pages that sends four numbers and the page path to your own site. It never reads text, keystrokes or form data.', 'siteinel' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'AI honeypot', 'siteinel' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( Siteinel_Settings::HONEYPOT ); ?>" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( Siteinel_Settings::HONEYPOT ); ?>" value="1" <?php checked( Siteinel_Settings::honeypot() ); ?> /> <?php esc_html_e( 'Serve decoy URLs that only AI agents look for', 'siteinel' ); ?></label>
					<p class="description">
						<?php
						printf(
							/* translators: %s: list of URLs */
							esc_html__( 'Decoys: %s. They contain nothing real, are closed to crawlers in robots.txt, and never replace a page or file your site already has at that address. With a Siteinel account, agents that open them are reported. URLs you opened to AI above get no decoy.', 'siteinel' ),
							'<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_values( Siteinel_Honeypot::decoys() ) ) ) . '</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each URL is escaped.
						);
						?>
					</p>
					<?php $siteinel_robots_lines = Siteinel_Honeypot::missing_robots_lines(); ?>
					<?php if ( '' !== $siteinel_robots_lines ) : ?>
						<div class="notice notice-warning inline">
							<p><?php esc_html_e( 'Your site has its own robots.txt file, which Siteinel does not change. Add these lines to it, so that well-behaved crawlers stay away from the decoys:', 'siteinel' ); ?></p>
							<pre><?php echo esc_html( $siteinel_robots_lines ); ?></pre>
						</div>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Dashboard', 'siteinel' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( Siteinel_Settings::DASHBOARD_WIDGET ); ?>" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( Siteinel_Settings::DASHBOARD_WIDGET ); ?>" value="1" <?php checked( Siteinel_Settings::dashboard_widget() ); ?> /> <?php esc_html_e( 'Show AI visits on the WordPress dashboard', 'siteinel' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="siteinel_ip_header"><?php esc_html_e( 'Visitor IP source', 'siteinel' ); ?></label></th>
				<td>
					<select name="<?php echo esc_attr( Siteinel_Settings::IP_HEADER ); ?>" id="siteinel_ip_header">
						<?php
						$ip_labels = array(
							''                 => __( 'Direct connection (REMOTE_ADDR)', 'siteinel' ),
							'cf-connecting-ip' => __( 'Cloudflare (CF-Connecting-IP)', 'siteinel' ),
							'x-forwarded-for'  => __( 'Reverse proxy / load balancer (X-Forwarded-For)', 'siteinel' ),
							'x-real-ip'        => __( 'Nginx proxy (X-Real-IP)', 'siteinel' ),
						);
						foreach ( $ip_labels as $ip_value => $ip_label ) :
							?>
							<option value="<?php echo esc_attr( $ip_value ); ?>" <?php selected( Siteinel_Settings::ip_header(), $ip_value ); ?>><?php echo esc_html( $ip_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Only change this if your site is behind that CDN or proxy. Otherwise visitors could fake their address with the header.', 'siteinel' ); ?></p>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Save protection settings', 'siteinel' ) ); ?>
	</form>

	<h2 id="siteinel-try"><?php esc_html_e( 'See what a suspected AI visitor sees', 'siteinel' ); ?></h2>
	<p><?php esc_html_e( 'Opens a simulated suspected visit in a new tab. You can solve the challenge yourself. Nothing is recorded and your own access does not change.', 'siteinel' ); ?></p>
	<form method="get" target="_blank" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( Siteinel_Challenge_Preview::ACTION ); ?>" />
		<?php wp_nonce_field( Siteinel_Challenge_Preview::ACTION, '_wpnonce', false ); ?>
		<label for="siteinel_try_level"><?php esc_html_e( 'Response', 'siteinel' ); ?></label>
		<select name="level" id="siteinel_try_level">
			<?php foreach ( Siteinel_Challenge_Preview::levels( '' !== $plan ? $plan : 'no_account' ) as $try_key => $try_level ) : ?>
				<option value="<?php echo esc_attr( $try_key ); ?>" <?php disabled( ! $try_level['available'] ); ?>><?php echo esc_html( $try_level['available'] ? $try_level['label'] : sprintf( /* translators: %s: challenge level */ __( '%s (paid plans)', 'siteinel' ), $try_level['label'] ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="button"><?php esc_html_e( 'Try it in a new tab', 'siteinel' ); ?></button>
	</form>

	<?php $cache = Siteinel_Early_Loader::for_site()->status(); ?>
	<h2><?php esc_html_e( 'Page cache', 'siteinel' ); ?></h2>
	<table class="widefat striped siteinel-sync">
		<tbody>
			<tr><th><?php esc_html_e( 'Early check (must-use loader)', 'siteinel' ); ?></th><td><?php echo $cache['mu'] ? esc_html__( 'Installed', 'siteinel' ) : esc_html__( 'Not installed', 'siteinel' ); ?></td></tr>
			<tr><th><?php esc_html_e( 'advanced-cache.php', 'siteinel' ); ?></th><td>
				<?php
				$cache_states = array(
					'own'     => __( 'Siteinel drop-in installed', 'siteinel' ),
					'chained' => __( 'Siteinel runs before your cache plugin', 'siteinel' ),
					'foreign' => __( 'Owned by another plugin; Siteinel could not add its check', 'siteinel' ),
					'missing' => __( 'Not needed: no page cache found', 'siteinel' ),
				);
				echo esc_html( $cache_states[ $cache['advanced_cache'] ] ?? $cache['advanced_cache'] );
				?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Cache plugin detected', 'siteinel' ); ?></th><td><?php echo '' !== $cache['cache_plugin'] ? esc_html( $cache['cache_plugin'] ) : esc_html__( 'None', 'siteinel' ); ?></td></tr>
		</tbody>
	</table>
	<?php $cache_notice = Siteinel_Early_Loader::notice_for( $cache ); ?>
	<?php if ( '' !== $cache_notice ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html( $cache_notice ); ?></p></div>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'Using Cloudflare or another CDN? See the Siteinel FAQ for the cache bypass rules.', 'siteinel' ); ?></p>

	<hr />
	<p class="description">
		<?php esc_html_e( 'Siteinel does not track your visitors and sets no tracking cookies, also not for the behavior check.', 'siteinel' ); ?>
		<a href="<?php echo esc_url( Siteinel_Settings::PRIVACY_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'siteinel' ); ?></a>
		&middot;
		<a href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>"><?php esc_html_e( 'Suggested text for your own policy', 'siteinel' ); ?></a>
	</p>

</div>
