<?php
/**
 * Protection tab: every setting, in one form.
 *
 * @package Siteinel
 *
 * @var bool   $connected
 * @var string $plan
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** A setting that is on or off. The hidden field is what a switched off box sends. */
$siteinel_switch = static function ( $option, $on, $label, $help ) {
	?>
	<div class="siteinel-switch-row">
		<div class="siteinel-grow">
			<label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label>
			<p id="<?php echo esc_attr( $option ); ?>_help"><?php echo wp_kses( $help, array( 'code' => array() ) ); ?></p>
		</div>
		<input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
		<input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" role="switch" class="siteinel-switch" aria-describedby="<?php echo esc_attr( $option ); ?>_help" <?php checked( $on ); ?> />
	</div>
	<?php
};
$siteinel_robots_lines = Siteinel_Honeypot::missing_robots_lines();
?>
<form method="post" action="options.php" id="siteinel-protection" class="siteinel-stack">
	<?php settings_fields( 'siteinel' ); ?>

	<section class="siteinel-card">
		<h2><?php esc_html_e( 'AI bots that say who they are', 'siteinel' ); ?></h2>
		<p><?php esc_html_e( 'GPTBot, ClaudeBot, PerplexityBot and others. Write one rule per line, as in robots.txt. When a URL matches both lists, the longer rule wins.', 'siteinel' ); ?></p>
		<div class="siteinel-split">
			<div class="siteinel-field">
				<label for="siteinel_ai_disallowed_paths"><?php esc_html_e( 'URLs closed to AI bots', 'siteinel' ); ?></label>
				<textarea name="<?php echo esc_attr( Siteinel_Settings::AI_DISALLOWED_PATHS ); ?>" id="siteinel_ai_disallowed_paths" rows="5" class="code" spellcheck="false" aria-describedby="siteinel_ai_disallowed_paths_help"><?php echo esc_textarea( implode( "\n", Siteinel_Settings::ai_disallowed_paths() ) ); ?></textarea>
				<p id="siteinel_ai_disallowed_paths_help"><?php esc_html_e( 'They always get 403 Forbidden here: "/" is the whole site, "/members/" is that section, "/*.pdf$" is every PDF. Posts on these URLs are also kept out of feeds, search, archives and the REST API for these bots. Leave empty to turn this check off.', 'siteinel' ); ?></p>
			</div>
			<div class="siteinel-field">
				<label for="siteinel_ai_allowed_paths"><?php esc_html_e( 'URLs open to AI bots', 'siteinel' ); ?></label>
				<textarea name="<?php echo esc_attr( Siteinel_Settings::AI_ALLOWED_PATHS ); ?>" id="siteinel_ai_allowed_paths" rows="5" class="code" spellcheck="false" aria-describedby="siteinel_ai_allowed_paths_help"><?php echo esc_textarea( implode( "\n", Siteinel_Settings::ai_allowed_paths() ) ); ?></textarea>
				<p id="siteinel_ai_allowed_paths_help"><?php esc_html_e( 'Exceptions: pages, routes or API endpoints they may use, for example "/blog/" or "/wp-json/wp/v2/posts". Addresses listed for bad behavior are still challenged here.', 'siteinel' ); ?></p>
			</div>
		</div>
	</section>

	<section class="siteinel-card">
		<h2><?php esc_html_e( 'Bots that hide', 'siteinel' ); ?></h2>
		<fieldset class="siteinel-choices">
			<legend><?php esc_html_e( 'Confirmed bots', 'siteinel' ); ?></legend>
			<p><?php esc_html_e( 'Applies only to addresses Siteinel has confirmed as bots (confidence 95% or more). Other addresses are allowed or challenged, not blocked.', 'siteinel' ); ?></p>
			<div class="siteinel-split">
				<label class="siteinel-choice"><input type="radio" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_CONFIRMED ); ?>" value="0" <?php checked( ! Siteinel_Settings::block_confirmed() ); ?> /> <span><strong><?php esc_html_e( 'Show a hard challenge (recommended)', 'siteinel' ); ?></strong> <?php esc_html_e( 'A person listed by mistake can still get in.', 'siteinel' ); ?></span></label>
				<label class="siteinel-choice"><input type="radio" name="<?php echo esc_attr( Siteinel_Settings::BLOCK_CONFIRMED ); ?>" value="1" <?php checked( Siteinel_Settings::block_confirmed() ); ?> /> <span><strong><?php esc_html_e( 'Block with 403 Forbidden', 'siteinel' ); ?></strong> <?php esc_html_e( 'Nobody at these addresses gets in.', 'siteinel' ); ?></span></label>
			</div>
		</fieldset>
		<?php
		$siteinel_switch( Siteinel_Settings::BEHAVIOR_CHECK, Siteinel_Settings::behavior_check(), __( 'Behavior check', 'siteinel' ), esc_html__( 'Shows a captcha to visitors that behave like a bot: very fast reading, missing browser headers, opening decoys, or a browser driven by software. Adds a small script to your pages that sends four numbers and the page path to your own site. It never reads text, keystrokes or form data.', 'siteinel' ) );
		?>
		<div id="siteinel-honeypot">
			<?php
			$siteinel_switch(
				Siteinel_Settings::HONEYPOT,
				Siteinel_Settings::honeypot(),
				__( 'AI honeypot', 'siteinel' ),
				sprintf(
					/* translators: %s: list of URLs */
					esc_html__( 'Serves decoy URLs that only AI agents look for: %s. They contain nothing real, are closed to crawlers in robots.txt, and never replace a page or file of your site. With a Siteinel account, agents that open them are reported. URLs you opened to AI above get no decoy.', 'siteinel' ),
					'<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_values( Siteinel_Honeypot::decoys() ) ) ) . '</code>'
				)
			);
			?>
			<?php if ( '' !== $siteinel_robots_lines ) : ?>
				<div class="siteinel-note siteinel-split">
					<p><?php esc_html_e( 'Your site has its own robots.txt file, which Siteinel does not change. Add these lines to it, so that well-behaved crawlers stay away from the decoys:', 'siteinel' ); ?></p>
					<pre><?php echo esc_html( $siteinel_robots_lines ); ?></pre>
				</div>
			<?php endif; ?>
		</div>
	</section>

	<section class="siteinel-card siteinel-split" id="siteinel-try">
		<div>
			<h2><?php esc_html_e( 'See what a bot sees', 'siteinel' ); ?></h2>
			<p><?php esc_html_e( 'Opens a simulated suspected visit in a new tab. You can solve the challenge yourself. Nothing is recorded and your own access does not change.', 'siteinel' ); ?></p>
		</div>
		<div class="siteinel-field">
			<label for="siteinel_try_level"><?php esc_html_e( 'Response', 'siteinel' ); ?></label>
			<div class="siteinel-actions">
				<?php // These two belong to the form below: one form cannot hold another. ?>
				<select name="level" id="siteinel_try_level" form="siteinel-try-form">
					<?php foreach ( Siteinel_Challenge_Preview::levels( '' !== $plan ? $plan : 'no_account' ) as $try_key => $try_level ) : ?>
						<option value="<?php echo esc_attr( $try_key ); ?>" <?php disabled( ! $try_level['available'] ); ?>><?php echo esc_html( $try_level['available'] ? $try_level['label'] : sprintf( /* translators: %s: challenge level */ __( '%s (paid plans)', 'siteinel' ), $try_level['label'] ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button" form="siteinel-try-form"><?php esc_html_e( 'Try it in a new tab', 'siteinel' ); ?></button>
			</div>
		</div>
	</section>

	<section class="siteinel-card">
		<h2><?php esc_html_e( 'Search engines and site setup', 'siteinel' ); ?></h2>
		<div class="siteinel-search">
			<?php $siteinel_switch( Siteinel_Settings::BLOCK_SEARCH_ENGINES, Siteinel_Settings::block_search_engines(), __( 'Block web search engines', 'siteinel' ), esc_html__( 'Off by default: Google, Bing, Amazon search (Amzn-SearchBot, Amzn-User) and other search engines are let through.', 'siteinel' ) ); ?>
			<p class="siteinel-note siteinel-search-warning" role="status"><?php esc_html_e( 'Your pages will drop out of search results: search engines get 403 Forbidden on every URL except robots.txt.', 'siteinel' ); ?></p>
		</div>
		<?php $siteinel_switch( Siteinel_Settings::DASHBOARD_WIDGET, Siteinel_Settings::dashboard_widget(), __( 'Show AI visits on the WordPress dashboard', 'siteinel' ), esc_html__( 'Adds a box with the numbers and the graph.', 'siteinel' ) ); ?>
		<div class="siteinel-switch-row siteinel-split">
			<div>
				<label for="siteinel_ip_header"><?php esc_html_e( 'Visitor IP source', 'siteinel' ); ?></label>
				<p id="siteinel_ip_header_help"><?php esc_html_e( 'Only change this if your site is behind that CDN or proxy. Otherwise visitors could fake their address with the header.', 'siteinel' ); ?></p>
			</div>
			<select name="<?php echo esc_attr( Siteinel_Settings::IP_HEADER ); ?>" id="siteinel_ip_header" aria-describedby="siteinel_ip_header_help">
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
		</div>
	</section>

	<div class="siteinel-save">
		<p class="siteinel-grow" role="status" data-saved="<?php esc_attr_e( 'Everything is saved', 'siteinel' ); ?>" data-changed="<?php esc_attr_e( 'You have unsaved changes', 'siteinel' ); ?>"></p>
		<button type="reset" class="button siteinel-ghost" hidden><?php esc_html_e( 'Undo changes', 'siteinel' ); ?></button>
		<button type="submit" class="button siteinel-light"><?php esc_html_e( 'Save protection settings', 'siteinel' ); ?></button>
	</div>
</form>
<form method="get" target="_blank" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="siteinel-try-form">
	<input type="hidden" name="action" value="<?php echo esc_attr( Siteinel_Challenge_Preview::ACTION ); ?>" />
	<?php wp_nonce_field( Siteinel_Challenge_Preview::ACTION, '_wpnonce', false ); ?>
</form>
