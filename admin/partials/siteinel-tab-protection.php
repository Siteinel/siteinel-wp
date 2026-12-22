<?php
/**
 * Protection tab: every setting, in one form.
 *
 * @package Siteinel
 *
 * @var bool   $siteinel_connected
 * @var string $siteinel_plan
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
<?php foreach ( Siteinel_Admin::files_out_of_date() as $siteinel_row ) : ?>
	<div class="siteinel-note siteinel-note-row" role="status">
		<span class="siteinel-lamp siteinel-lamp-alert" aria-hidden="true"></span>
		<p class="siteinel-grow"><?php echo esc_html( $siteinel_row['text'] ); ?></p>
		<a class="button" href="<?php echo esc_url( $siteinel_row['url'] ); ?>"><?php echo esc_html( $siteinel_row['label'] ); ?></a>
	</div>
<?php endforeach; ?>
<?php
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a message after WordPress saved the settings.
if ( isset( $_GET['settings-updated'] ) && ( Siteinel_Files::llms_on() || ( get_option( Siteinel_Robots::AI_RULES ) && 'wordpress' === Siteinel_Robots::current()['source'] ) ) ) :
	?>
	<p class="siteinel-note siteinel-note-good" role="status"><?php esc_html_e( 'The files that Siteinel serves for you, robots.txt and llms.txt, follow the new settings already.', 'siteinel' ); ?></p>
<?php endif; ?>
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
		$siteinel_switch( Siteinel_Settings::BEHAVIOR_CHECK, Siteinel_Settings::behavior_check(), __( 'Behavior check', 'siteinel' ), esc_html__( 'Shows a captcha to visitors that behave like a bot: very fast reading, missing browser headers, opening decoys, or a browser driven by software. Adds a small script to your pages that sends five numbers and the page path to your own site. It never reads text, keystrokes or form data.', 'siteinel' ) );
		$siteinel_switch( Siteinel_Settings::BLOCK_FAILED_CAPTCHAS, Siteinel_Settings::block_failed_captchas(), __( 'Block after five wrong captchas', 'siteinel' ), esc_html__( 'An address that gets five captchas wrong within a day, and none right, gets 403 Forbidden for 24 hours. Search engines are never blocked by this, and neither are visitors who passed a captcha.', 'siteinel' ) );
		$siteinel_switch( Siteinel_Settings::BLOCKED_PAGE, Siteinel_Settings::blocked_page(), __( 'Siteinel page for blocked visitors', 'siteinel' ), esc_html__( 'Tells blocked visitors why, that Siteinel protects this site, and where to appeal if it is a mistake. The link to siteinel.app contains your domain, the IP address of the visitor and the reason. When off, they only read "Access denied."', 'siteinel' ) );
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

	<section class="siteinel-card" id="siteinel-countries">
		<h2><?php esc_html_e( 'Countries', 'siteinel' ); ?></h2>
		<fieldset class="siteinel-choices">
			<legend><?php esc_html_e( 'Block countries', 'siteinel' ); ?></legend>
			<p><?php esc_html_e( 'Visitors from these countries get 403 Forbidden, also after a captcha. Verified search engines still get in. The country of an address is an estimate, and a VPN hides it.', 'siteinel' ); ?></p>
			<div class="siteinel-countries" tabindex="0" role="group" aria-label="<?php esc_attr_e( 'Block countries', 'siteinel' ); ?>">
				<?php foreach ( Siteinel\WP\Core\Country\Countries::names( get_user_locale() ) as $siteinel_code => $siteinel_country ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( Siteinel_Settings::BLOCKED_COUNTRIES ); ?>[]" value="<?php echo esc_attr( $siteinel_code ); ?>" <?php checked( in_array( $siteinel_code, Siteinel_Settings::blocked_countries(), true ) ); ?> /> <?php echo esc_html( $siteinel_country ); ?></label>
				<?php endforeach; ?>
			</div>
			<?php if ( Siteinel_Settings::has_country_file() ) : ?>
				<?php if ( array() !== Siteinel_Settings::blocked_countries() && null === Siteinel\WP\Core\Country\CountryFile::open( Siteinel\WP\Gate\Config::countryPath() ) ) : ?>
					<p class="siteinel-note" role="status"><?php esc_html_e( 'The country file has not arrived yet. Until then, only a country that your proxy or CDN sends is blocked. It comes with the next run of WP-Cron.', 'siteinel' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<?php $siteinel_own_country = Siteinel\WP\Gate\Gate::forSite()?->country( $_SERVER ); ?>
				<p class="siteinel-note">
					<?php
					if ( null !== $siteinel_own_country ) {
						/* translators: %s: name of a country */
						echo esc_html( sprintf( __( 'Your CDN sends the country of a visitor. For your own visit it says: %s.', 'siteinel' ), Siteinel\WP\Core\Country\Countries::names( get_user_locale() )[ $siteinel_own_country ] ?? $siteinel_own_country ) );
					} else {
						esc_html_e( 'No country came with your own visit, so nobody is blocked by country yet. With Cloudflare, turn on "Add visitor location headers" under Managed Transforms. For another CDN, enter the name of its header under "Advanced proxy settings".', 'siteinel' );
					}
					echo ' ';
					esc_html_e( 'On paid plans, Siteinel also sends a file with the countries of all addresses, so this works without a CDN.', 'siteinel' );
					?>
				</p>
			<?php endif; ?>
			<p><a href="https://db-ip.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'IP Geolocation by DB-IP', 'siteinel' ); ?></a></p>
		</fieldset>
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
					<?php foreach ( Siteinel_Challenge_Preview::levels( '' !== $siteinel_plan ? $siteinel_plan : 'no_account' ) as $siteinel_try_key => $siteinel_try_level ) : ?>
						<option value="<?php echo esc_attr( $siteinel_try_key ); ?>" <?php disabled( ! $siteinel_try_level['available'] ); ?>><?php echo esc_html( $siteinel_try_level['available'] ? $siteinel_try_level['label'] : sprintf( /* translators: %s: challenge level */ __( '%s (paid plans)', 'siteinel' ), $siteinel_try_level['label'] ) ); ?></option>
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
				<p id="siteinel_ip_header_help"><?php esc_html_e( 'Automatic finds the visitor behind Cloudflare and most hosting proxies. Choose a header only if that proxy is really in front of your site. Otherwise visitors could fake their address.', 'siteinel' ); ?></p>
			</div>
			<select name="<?php echo esc_attr( Siteinel_Settings::IP_HEADER ); ?>" id="siteinel_ip_header" aria-describedby="siteinel_ip_header_help">
				<?php
				$siteinel_ip_labels = array(
					''                 => __( 'Automatic (recommended)', 'siteinel' ),
					'none'             => __( 'No proxy (REMOTE_ADDR)', 'siteinel' ),
					'cf-connecting-ip' => __( 'Cloudflare (CF-Connecting-IP)', 'siteinel' ),
					'true-client-ip'   => __( 'Akamai or Cloudflare Enterprise (True-Client-IP)', 'siteinel' ),
					'fastly-client-ip' => __( 'Fastly (Fastly-Client-IP)', 'siteinel' ),
					'x-sucuri-clientip' => __( 'Sucuri (X-Sucuri-ClientIP)', 'siteinel' ),
					'x-forwarded-for'  => __( 'Reverse proxy / load balancer (X-Forwarded-For)', 'siteinel' ),
					'x-real-ip'        => __( 'Nginx proxy (X-Real-IP)', 'siteinel' ),
					'custom'           => __( 'Another header (advanced settings)', 'siteinel' ),
				);
				foreach ( $siteinel_ip_labels as $siteinel_ip_value => $siteinel_ip_label ) :
					?>
					<option value="<?php echo esc_attr( $siteinel_ip_value ); ?>" <?php selected( Siteinel_Settings::ip_header(), $siteinel_ip_value ); ?>><?php echo esc_html( $siteinel_ip_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<details class="siteinel-advanced" <?php echo 'custom' === Siteinel_Settings::ip_header() || array() !== Siteinel_Settings::trusted_proxies() || '' !== Siteinel_Settings::country_header() ? 'open' : ''; ?>>
			<summary><?php esc_html_e( 'Advanced proxy settings', 'siteinel' ); ?></summary>
			<div class="siteinel-split">
				<div class="siteinel-field">
					<label for="siteinel_trusted_proxies"><?php esc_html_e( 'Trusted proxies', 'siteinel' ); ?></label>
					<textarea name="<?php echo esc_attr( Siteinel_Settings::TRUSTED_PROXIES ); ?>" id="siteinel_trusted_proxies" rows="4" class="code" spellcheck="false" aria-describedby="siteinel_trusted_proxies_help"><?php echo esc_textarea( implode( "\n", Siteinel_Settings::trusted_proxies() ) ); ?></textarea>
					<p id="siteinel_trusted_proxies_help"><?php esc_html_e( 'IP addresses or ranges of your proxy, one per line, such as 203.0.113.0/24. A forwarded address then counts only when it comes from one of them, so nobody can fake it by going around your proxy.', 'siteinel' ); ?></p>
					<p>
						<?php
						/* translators: %s: IP address */
						echo esc_html( sprintf( __( 'Your own visit to this page came from %s. Behind a proxy, that is an address of the proxy.', 'siteinel' ), Siteinel_Help::visitor()['connection'] ) );
						?>
					</p>
				</div>
				<div class="siteinel-field">
					<label for="siteinel_ip_header_name"><?php esc_html_e( 'Name of the header', 'siteinel' ); ?></label>
					<input type="text" name="<?php echo esc_attr( Siteinel_Settings::IP_HEADER_NAME ); ?>" id="siteinel_ip_header_name" class="code" maxlength="64" spellcheck="false" autocomplete="off" value="<?php echo esc_attr( Siteinel_Settings::ip_header_name() ); ?>" aria-describedby="siteinel_ip_header_name_help" />
					<p id="siteinel_ip_header_name_help"><?php esc_html_e( 'Only used when "Another header" is chosen above. Example: X-Client-IP', 'siteinel' ); ?></p>
					<label for="siteinel_country_header"><?php esc_html_e( 'Header with the country', 'siteinel' ); ?></label>
					<input type="text" name="<?php echo esc_attr( Siteinel_Settings::COUNTRY_HEADER ); ?>" id="siteinel_country_header" class="code" maxlength="64" spellcheck="false" autocomplete="off" value="<?php echo esc_attr( Siteinel_Settings::country_header() ); ?>" aria-describedby="siteinel_country_header_help" />
					<p id="siteinel_country_header_help"><?php esc_html_e( 'If your CDN sends the country of a visitor, such as CloudFront-Viewer-Country. Cloudflare works without this.', 'siteinel' ); ?></p>
				</div>
			</div>
		</details>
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
