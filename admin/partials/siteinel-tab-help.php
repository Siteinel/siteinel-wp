<?php
/**
 * Help tab: robots.txt, llms.txt and the sitemap by hand, and who to ask.
 *
 * @package Siteinel
 *
 * @var bool $siteinel_connected
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

use Siteinel\WP\Gate\BlockedPage;

/** A form that turns one of the files on or off. */
$siteinel_switch_form = static function ( $what, $on, $text, $on_label, $off_label ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteinel-actions">
		<input type="hidden" name="action" value="<?php echo esc_attr( Siteinel_Files::ACTION ); ?>" />
		<input type="hidden" name="what" value="<?php echo esc_attr( $what ); ?>" />
		<?php wp_nonce_field( Siteinel_Files::ACTION ); ?>
		<?php if ( ! $on ) : ?>
			<input type="hidden" name="on" value="1" />
		<?php endif; ?>
		<p class="siteinel-grow"><?php echo esc_html( $text ); ?></p>
		<button type="submit" class="button<?php echo $on ? '' : ' button-primary'; ?>"><?php echo esc_html( $on ? $off_label : $on_label ); ?></button>
	</form>
	<?php
};

/** Text to copy. The button appears only when its script runs. */
$siteinel_copy = static function ( $id, $text, $label ) {
	?>
	<div class="siteinel-copy">
		<div class="siteinel-copy-head">
			<p id="<?php echo esc_attr( $id ); ?>-label"><?php echo esc_html( $label ); ?></p>
			<button type="button" class="button" data-siteinel-copy="<?php echo esc_attr( $id ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>-label" hidden><?php esc_html_e( 'Copy', 'siteinel' ); ?></button>
		</div>
		<pre id="<?php echo esc_attr( $id ); ?>" tabindex="0" role="region" aria-labelledby="<?php echo esc_attr( $id ); ?>-label"><?php echo esc_html( $text ); ?></pre>
	</div>
	<?php
};
$siteinel_link = static function ( $url, $label ) {
	?>
	<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $label ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteinel' ); ?></span></a>
	<?php
};
$siteinel_steps = static function ( array $steps ) {
	echo '<ol>';
	foreach ( $steps as $step ) {
		echo '<li>' . wp_kses( $step, array( 'code' => array() ) ) . '</li>';
	}
	echo '</ol>';
};

$siteinel_sub       = Siteinel_Help::subfolder();
$siteinel_folder    = '<code>' . esc_html( Siteinel_Help::root_dir() ) . '</code>';
$siteinel_robots    = Siteinel_Help::root_url( 'robots.txt' );
$siteinel_llms      = home_url( '/llms.txt' );
$siteinel_sitemap   = Siteinel_Help::sitemap_url();
$siteinel_has_llms  = is_file( Siteinel_Help::home_dir() . 'llms.txt' );
$siteinel_site      = Siteinel_Help::host();
$siteinel_parts     = array(
	'siteinel-robots'  => 'robots.txt',
	'siteinel-llms'    => 'llms.txt',
	'siteinel-mcp'     => __( 'MCP server', 'siteinel' ),
	'siteinel-sitemap' => __( 'Sitemap', 'siteinel' ),
	'siteinel-proxy'   => __( 'Behind a proxy or CDN', 'siteinel' ),
	'siteinel-contact' => __( 'Get help', 'siteinel' ),
);
?>
<section class="siteinel-card">
	<h2><?php esc_html_e( 'Files that tell bots about your site', 'siteinel' ); ?></h2>
	<p><?php esc_html_e( 'You do not need any of this for Siteinel to work. These files are for bots that follow the rules, and Siteinel stops the others. Everything below is filled in for your site.', 'siteinel' ); ?></p>
	<ul class="siteinel-jump">
		<?php foreach ( $siteinel_parts as $siteinel_id => $siteinel_label ) : ?>
			<li><a href="#<?php echo esc_attr( $siteinel_id ); ?>"><?php echo esc_html( $siteinel_label ); ?></a></li>
		<?php endforeach; ?>
	</ul>
	<h3><?php esc_html_e( 'How to add a file to your site', 'siteinel' ); ?></h3>
	<?php
	$siteinel_steps(
		array(
			esc_html__( 'Copy the text below into a plain text editor, change what you like, and save it under the name given. Not in Word: it adds formatting.', 'siteinel' ),
			/* translators: %s: folder on the server */
			sprintf( esc_html__( 'Open the file manager of your hosting, or connect with SFTP, and go to the main folder of the domain. On this server it is probably %s.', 'siteinel' ), $siteinel_folder ),
			esc_html__( 'If a file with that name is already there, add your lines to it. Otherwise upload yours.', 'siteinel' ),
		)
	);
	?>
	<?php if ( '' !== $siteinel_sub ) : ?>
		<p class="siteinel-note">
			<?php
			/* translators: 1: folder of the site, such as /blog, 2: address */
			echo esc_html( sprintf( __( 'This WordPress is in the folder %1$s. Bots look for robots.txt only at the top of the domain, at %2$s, and it counts for everything on the domain. llms.txt goes into the folder of this WordPress.', 'siteinel' ), $siteinel_sub, $siteinel_robots ) );
			?>
		</p>
	<?php endif; ?>
</section>

<section class="siteinel-card" id="siteinel-robots">
	<div class="siteinel-card-head">
		<h2>robots.txt</h2>
		<?php $siteinel_link( $siteinel_robots, __( 'Open yours', 'siteinel' ) ); ?>
	</div>
	<p><?php esc_html_e( 'Tells bots which pages to leave alone. It is a request: good bots follow it, others do not.', 'siteinel' ); ?></p>
	<p class="siteinel-note siteinel-note-good">
		<?php
		if ( is_file( Siteinel_Help::root_dir() . 'robots.txt' ) ) {
			esc_html_e( 'Your site has its own robots.txt file. Add the lines you want to it. Nothing else adds lines to that file: not WordPress, not Siteinel.', 'siteinel' );
		} elseif ( '' !== $siteinel_sub ) {
			esc_html_e( 'We found no robots.txt file at the top of your domain. The one WordPress makes is not used there, so you need a file.', 'siteinel' );
		} else {
			esc_html_e( 'Your site has no robots.txt file, and does not need one: WordPress answers this address itself, and Siteinel adds its decoys there while the AI honeypot is on. Make a file only if you want more rules, such as those for AI bots below. It then replaces the one from WordPress completely.', 'siteinel' );
		}
		?>
	</p>
	<?php $siteinel_copy( 'siteinel-robots-text', Siteinel_Help::robots_txt(), __( 'robots.txt for this site', 'siteinel' ) ); ?>
	<?php if ( array() === Siteinel_Settings::ai_disallowed_paths() ) : ?>
		<p><?php esc_html_e( 'There are no rules for AI bots in it, because no URL is closed to them under Protection.', 'siteinel' ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'The rules for AI bots are the ones you chose under Protection. Copy the text again when you change them.', 'siteinel' ); ?></p>
	<?php endif; ?>
	<?php
	$siteinel_robots_now      = Siteinel_Robots::current();
	$siteinel_robots_findings = 'none' === $siteinel_robots_now['source'] ? array() : Siteinel_Robots::findings( $siteinel_robots_now['text'], $siteinel_robots_now['source'] );
	$siteinel_robots_ai_on    = (bool) get_option( Siteinel_Robots::AI_RULES );
	?>
	<?php if ( 'none' !== $siteinel_robots_now['source'] ) : ?>
		<h3><?php esc_html_e( 'Check of your robots.txt', 'siteinel' ); ?></h3>
		<p><?php 'file' === $siteinel_robots_now['source'] ? esc_html_e( 'This is the file on your server. Siteinel only reads it, and never changes it.', 'siteinel' ) : esc_html_e( 'This is the robots.txt that WordPress and your plugins make.', 'siteinel' ); ?></p>
		<?php if ( array() === $siteinel_robots_findings ) : ?>
			<p class="siteinel-note siteinel-note-good"><?php esc_html_e( 'Nothing to improve.', 'siteinel' ); ?></p>
		<?php else : ?>
			<ul class="siteinel-findings">
				<?php foreach ( $siteinel_robots_findings as $siteinel_finding ) : ?>
					<li class="siteinel-finding-<?php echo esc_attr( $siteinel_finding->severity ); ?>">
						<strong><?php 'problem' === $siteinel_finding->severity ? esc_html_e( 'Problem', 'siteinel' ) : esc_html_e( 'Suggestion', 'siteinel' ); ?><?php echo null === $siteinel_finding->line ? '' : esc_html( ', ' . sprintf( /* translators: %d: line number */ __( 'Line %d', 'siteinel' ), $siteinel_finding->line ) ); ?>:</strong>
						<?php echo esc_html( Siteinel_Robots::message( $siteinel_finding ) ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( 'file' === $siteinel_robots_now['source'] ) : ?>
				<p><?php esc_html_e( 'To fix it, change the file on your server. The text above shows a whole file for this site to start from.', 'siteinel' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php
		$siteinel_can_add = 'wordpress' === $siteinel_robots_now['source'] && '' !== Siteinel_Help::ai_group();
		if ( $siteinel_can_add && ( $siteinel_robots_ai_on || in_array( 'ai_open', array_map( static fn ( $f ) => $f->code, $siteinel_robots_findings ), true ) ) ) :
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteinel-actions">
				<input type="hidden" name="action" value="<?php echo esc_attr( Siteinel_Robots::ACTION ); ?>" />
				<?php wp_nonce_field( Siteinel_Robots::ACTION ); ?>
				<?php if ( $siteinel_robots_ai_on ) : ?>
					<p class="siteinel-grow"><?php esc_html_e( 'Siteinel adds the rules for AI bots to this robots.txt.', 'siteinel' ); ?></p>
					<button type="submit" class="button"><?php esc_html_e( 'Stop adding them', 'siteinel' ); ?></button>
				<?php else : ?>
					<input type="hidden" name="on" value="1" />
					<p class="siteinel-grow"><?php esc_html_e( 'Siteinel adds them to the robots.txt of WordPress, and keeps them up to date with your settings under Protection. Nothing is written to a file.', 'siteinel' ); ?></p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Add the rules for AI bots for me', 'siteinel' ); ?></button>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	<?php endif; ?>
	<h3><?php esc_html_e( 'What the lines mean', 'siteinel' ); ?></h3>
	<dl class="siteinel-terms">
		<dt><code>User-agent: GPTBot</code></dt>
		<dd><?php esc_html_e( 'The bot that the next lines are for. An asterisk (*) means every bot that is not named. A named bot follows only its own lines.', 'siteinel' ); ?></dd>
		<dt><code>Disallow: /members/</code></dt>
		<dd><?php esc_html_e( 'Do not read addresses that start with this. A single slash (/) is the whole site.', 'siteinel' ); ?></dd>
		<dt><code>Allow: /blog/</code></dt>
		<dd><?php esc_html_e( 'An exception to Disallow. The longer rule wins.', 'siteinel' ); ?></dd>
		<dt><code>Sitemap: https://…</code></dt>
		<dd><?php esc_html_e( 'The full address of your sitemap.', 'siteinel' ); ?></dd>
	</dl>
	<p><?php esc_html_e( 'Google-Extended and Applebot-Extended are not visitors. They tell Google and Apple not to use your pages for AI, and do not change your place in their search results.', 'siteinel' ); ?></p>
	<h3><?php esc_html_e( 'Check it', 'siteinel' ); ?></h3>
	<p><?php esc_html_e( 'Open the address in a private window: you should see your text. Google Search Console shows under Settings → robots.txt whether Google could read it.', 'siteinel' ); ?></p>
</section>

<section class="siteinel-card" id="siteinel-llms">
	<div class="siteinel-card-head">
		<h2>llms.txt</h2>
		<?php $siteinel_link( $siteinel_llms, __( 'Open yours', 'siteinel' ) ); ?>
	</div>
	<p><?php esc_html_e( 'A short guide to your site for AI assistants: what it is about and which pages matter. Add one only if you want AI to read your site. It is a proposal, and not every AI company uses it.', 'siteinel' ); ?></p>
	<p class="siteinel-note<?php echo $siteinel_has_llms || Siteinel_Files::llms_on() ? ' siteinel-note-good' : ''; ?>">
		<?php
		if ( Siteinel_Files::llms_on() && ! $siteinel_has_llms ) {
			esc_html_e( 'Siteinel serves llms.txt for you. No decoy is shown at this address.', 'siteinel' );
		} elseif ( $siteinel_has_llms ) {
			esc_html_e( 'Your site has its own llms.txt file. No decoy is shown at this address.', 'siteinel' );
		} elseif ( in_array( $siteinel_sub . '/llms.txt', Siteinel_Honeypot::active_paths(), true ) ) {
			esc_html_e( 'Your AI honeypot shows a decoy at this address, and whoever opens it counts as suspicious. Your own file takes its place. Also open the address to AI, as below, so that robots.txt no longer tells bots to stay away.', 'siteinel' );
		} else {
			esc_html_e( 'Your site has no llms.txt file.', 'siteinel' );
		}
		?>
	</p>
	<?php if ( $siteinel_has_llms ) : ?>
		<?php $siteinel_copy( 'siteinel-llms-text', Siteinel_Help::llms_txt(), __( 'llms.txt for this site, with your pages', 'siteinel' ) ); ?>
		<p><?php esc_html_e( 'Say in a few words after each link what the page is about, and take out what AI should not read.', 'siteinel' ); ?></p>
		<p><?php esc_html_e( 'Siteinel can also serve llms.txt itself, and keep it up to date. Delete your file from the server for that.', 'siteinel' ); ?></p>
		<?php $siteinel_copy( 'siteinel-llms-rule', $siteinel_sub . '/llms.txt', __( 'Add this line under Protection → URLs open to AI bots', 'siteinel' ) ); ?>
		<p><?php esc_html_e( 'Open the pages in your llms.txt there as well. While they are closed, AI bots get 403 Forbidden on them.', 'siteinel' ); ?> <a href="<?php echo esc_url( Siteinel_Admin::url( 'protection', 'siteinel_ai_allowed_paths' ) ); ?>"><?php esc_html_e( 'Change protection', 'siteinel' ); ?></a></p>
	<?php else : ?>
		<?php
		$siteinel_switch_form(
			'llms',
			Siteinel_Files::llms_on(),
			Siteinel_Files::llms_on() ? __( 'Siteinel serves your llms.txt. It lists your newest pages and posts that AI bots may open, and changes with them and with your protection settings. AI bots may always read it.', 'siteinel' ) : __( 'Siteinel can serve llms.txt for you, kept up to date with your pages and your protection settings. AI bots may then read it, even where the rest of the site is closed to them.', 'siteinel' ),
			__( 'Serve llms.txt', 'siteinel' ),
			__( 'Stop serving it', 'siteinel' )
		);
		?>
		<?php if ( Siteinel_Files::llms_on() ) : ?>
			<?php $siteinel_copy( 'siteinel-llms-text', Siteinel_Files::llms_txt(), __( 'Your llms.txt as it is served now', 'siteinel' ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteinel-field">
				<input type="hidden" name="action" value="<?php echo esc_attr( Siteinel_Files::ACTION ); ?>" />
				<input type="hidden" name="what" value="intro" />
				<?php wp_nonce_field( Siteinel_Files::ACTION ); ?>
				<label for="siteinel_llms_intro"><?php esc_html_e( 'Your own text, after the name of the site', 'siteinel' ); ?></label>
				<textarea name="intro" id="siteinel_llms_intro" rows="5" class="code" aria-describedby="siteinel_llms_intro_help"><?php echo esc_textarea( (string) get_option( Siteinel_Files::LLMS_INTRO, '' ) ); ?></textarea>
				<p id="siteinel_llms_intro_help"><?php esc_html_e( 'What your site is about, and which pages matter most, in Markdown. Pages closed to AI bots under Protection are left out of the list.', 'siteinel' ); ?></p>
				<p><button type="submit" class="button"><?php esc_html_e( 'Save the text', 'siteinel' ); ?></button></p>
			</form>
		<?php else : ?>
			<?php $siteinel_copy( 'siteinel-llms-text', Siteinel_Help::llms_txt(), __( 'llms.txt for this site, with your pages', 'siteinel' ) ); ?>
			<p><?php esc_html_e( 'Or make a file yourself: say in a few words after each link what the page is about, and take out what AI should not read.', 'siteinel' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<h3><?php esc_html_e( 'Check it', 'siteinel' ); ?></h3>
	<p><?php esc_html_e( 'This command asks for the file as GPTBot. You should see your text. If you see "Access denied.", the address is still closed.', 'siteinel' ); ?></p>
	<?php $siteinel_copy( 'siteinel-llms-test', 'curl -A "GPTBot/1.2" ' . $siteinel_llms, __( 'For a terminal on your computer', 'siteinel' ) ); ?>
</section>

<section class="siteinel-card" id="siteinel-mcp">
	<div class="siteinel-card-head">
		<h2><?php esc_html_e( 'MCP server', 'siteinel' ); ?></h2>
		<?php
		if ( Siteinel_Files::catalog_on() ) {
			$siteinel_link( home_url( Siteinel_Files::CATALOG_PATH ), __( 'Open yours', 'siteinel' ) );
		}
		?>
	</div>
	<p><?php esc_html_e( 'An MCP server lets AI assistants do things on your site, such as search it, when you allow them. AI clients find it through a small file, /.well-known/ai-catalog.json, as the MCP standard describes (SEP-2127).', 'siteinel' ); ?></p>
	<?php if ( ! Siteinel_Files::has_mcp() ) : ?>
		<p class="siteinel-note siteinel-note-good"><?php esc_html_e( 'Your site has no MCP server, so there is nothing to point to, and Siteinel serves no file. The WordPress MCP Adapter plugin adds a server. Your AI honeypot may still show a decoy at /mcp.', 'siteinel' ); ?></p>
	<?php elseif ( '' !== $siteinel_sub ) : ?>
		<p class="siteinel-note"><?php esc_html_e( 'The file has to be at the top of the domain, outside the folder of this WordPress, so Siteinel cannot serve it.', 'siteinel' ); ?></p>
	<?php else : ?>
		<?php
		$siteinel_switch_form(
			'catalog',
			Siteinel_Files::catalog_on(),
			Siteinel_Files::catalog_on() ? __( 'Siteinel serves the file, which points AI clients to the MCP server of the WordPress MCP Adapter. AI bots may always read it. The server itself decides what they may do.', 'siteinel' ) : __( 'The WordPress MCP Adapter runs an MCP server on your site. Siteinel can serve the file that lets AI clients find it.', 'siteinel' ),
			__( 'Serve the file', 'siteinel' ),
			__( 'Stop serving it', 'siteinel' )
		);
		?>
		<?php if ( Siteinel_Files::catalog_on() ) : ?>
			<?php $siteinel_copy( 'siteinel-mcp-text', (string) wp_json_encode( Siteinel_Files::catalog(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ), __( 'ai-catalog.json as it is served now', 'siteinel' ) ); ?>
		<?php endif; ?>
	<?php endif; ?>
</section>

<section class="siteinel-card" id="siteinel-sitemap">
	<div class="siteinel-card-head">
		<h2><?php esc_html_e( 'Sitemap', 'siteinel' ); ?></h2>
		<?php
		if ( '' !== $siteinel_sitemap ) {
			$siteinel_link( $siteinel_sitemap, __( 'Open yours', 'siteinel' ) );
		}
		?>
	</div>
	<p><?php esc_html_e( 'A list of all your public pages for search engines. WordPress, or your SEO plugin, writes it and keeps it up to date. Do not write one by hand.', 'siteinel' ); ?></p>
	<?php if ( '' !== $siteinel_sitemap ) : ?>
		<?php $siteinel_copy( 'siteinel-sitemap-url', $siteinel_sitemap, __( 'Address of your sitemap', 'siteinel' ) ); ?>
		<?php $siteinel_copy( 'siteinel-sitemap-line', 'Sitemap: ' . $siteinel_sitemap, __( 'Line for a robots.txt of your own', 'siteinel' ) ); ?>
	<?php else : ?>
		<p class="siteinel-note"><?php esc_html_e( 'We found no sitemap. WordPress makes none while Settings → Reading → "Discourage search engines" is ticked, or when a plugin turned it off. Check there, or in the settings of your SEO plugin.', 'siteinel' ); ?></p>
	<?php endif; ?>
	<h3><?php esc_html_e( 'Check it and tell search engines', 'siteinel' ); ?></h3>
	<?php
	$siteinel_steps(
		array(
			esc_html__( 'Open the address. You should see a list of links. If you see "not found", save Settings → Permalinks once and try again.', 'siteinel' ),
			esc_html__( 'In Google Search Console, choose your site, then Sitemaps, and paste the address.', 'siteinel' ),
			esc_html__( 'In Bing Webmaster Tools, do the same. Other search engines use the Bing index or read robots.txt.', 'siteinel' ),
		)
	);
	?>
	<p class="siteinel-links">
		<?php $siteinel_link( 'https://search.google.com/search-console/sitemaps', 'Google Search Console' ); ?>
		<?php $siteinel_link( 'https://www.bing.com/webmasters/sitemaps', 'Bing Webmaster Tools' ); ?>
	</p>
	<?php if ( Siteinel_Settings::block_search_engines() ) : ?>
		<p class="siteinel-note"><?php esc_html_e( 'You block web search engines under Protection, so they cannot read your sitemap or your pages.', 'siteinel' ); ?></p>
	<?php endif; ?>
</section>

<section class="siteinel-card" id="siteinel-proxy">
	<h2><?php esc_html_e( 'Behind a proxy or CDN', 'siteinel' ); ?></h2>
	<p><?php esc_html_e( 'A proxy or CDN, such as Cloudflare, stands between your visitors and your server. Siteinel has to know the address of the visitor, not that of the proxy.', 'siteinel' ); ?></p>
	<?php $siteinel_visitor = Siteinel_Help::visitor(); ?>
	<p>
		<?php
		/* translators: %s: IP address */
		echo wp_kses( sprintf( esc_html__( 'Siteinel sees you at this address: %s', 'siteinel' ), '<code>' . esc_html( $siteinel_visitor['address'] ) . '</code>' ), array( 'code' => array() ) );
		?>
	</p>
	<?php if ( $siteinel_visitor['unknown_proxy'] ) : ?>
		<p class="siteinel-note"><?php esc_html_e( 'You came through a proxy that Siteinel does not know. Visitors are judged by the address of that proxy until you choose it under Visitor IP source.', 'siteinel' ); ?></p>
	<?php endif; ?>
	<?php
	$siteinel_steps(
		array(
			esc_html__( 'Look up your own address, for example by searching the web for "what is my IP". It should be the one above.', 'siteinel' ),
			esc_html__( 'If it is another one, open Protection → Visitor IP source. Choose Cloudflare, or the header that your host or proxy sends. Your host can tell you which.', 'siteinel' ),
			esc_html__( 'If nothing is in front of your site, choose "No proxy". A bot can then gain nothing from a made-up header.', 'siteinel' ),
		)
	);
	?>
	<p><?php esc_html_e( '"Automatic" knows Cloudflare and proxies in the network of your server by their address. It does not believe a forwarded address from anywhere else, because any visitor can write one.', 'siteinel' ); ?></p>
	<p><?php esc_html_e( 'Under Advanced proxy settings you can name another header and list the addresses of your proxy. With that list, nobody who goes around the proxy can fake an address.', 'siteinel' ); ?></p>
</section>

<section class="siteinel-card" id="siteinel-contact">
	<h2><?php esc_html_e( 'Get help', 'siteinel' ); ?></h2>
	<div class="siteinel-split">
		<div>
			<h3><?php esc_html_e( 'Write to us', 'siteinel' ); ?></h3>
			<p>
				<a href="<?php echo esc_url( 'mailto:' . Siteinel_Help::EMAIL . '?subject=' . rawurlencode( 'Siteinel ' . SITEINEL_VERSION . ': ' . $siteinel_site ) ); ?>"><?php echo esc_html( Siteinel_Help::EMAIL ); ?></a><br />
				<?php esc_html_e( 'Tell us your domain and what you expected to happen.', 'siteinel' ); ?>
			</p>
		</div>
		<div>
			<h3><?php esc_html_e( 'Guides', 'siteinel' ); ?></h3>
			<p>
				<?php $siteinel_link( BlockedPage::siteinelUrl() . '/docs', __( 'Open the guides', 'siteinel' ) ); ?><br />
				<?php $siteinel_connected ? esc_html_e( 'Sign in with your Siteinel account to read them.', 'siteinel' ) : esc_html_e( 'They come with a Siteinel account, also a free one.', 'siteinel' ); ?>
			</p>
		</div>
	</div>
	<h3><?php esc_html_e( 'Somebody was blocked by mistake', 'siteinel' ); ?></h3>
	<p><?php esc_html_e( 'You, or the person who was blocked, can appeal the block of an IP address or a user agent. The Siteinel team looks at every appeal.', 'siteinel' ); ?></p>
	<p><?php $siteinel_link( Siteinel_Help::appeal_url(), __( 'Open the appeal form', 'siteinel' ) ); ?></p>
	<?php
	$siteinel_copy(
		'siteinel-appeal-text',
		/* translators: 1: domain, 2: address of the form */
		sprintf( __( "You could not open %1\$s? Our bot protection may have blocked you by mistake. Please fill in this form, and a person will look at it: %2\$s\nOpen it with the same device and connection, so that it can fill in your IP address.", 'siteinel' ), $siteinel_site, Siteinel_Help::appeal_url() ),
		__( 'Text for the person who was blocked', 'siteinel' )
	);
	?>
	<?php if ( ! $siteinel_connected ) : ?>
		<p class="siteinel-note"><?php esc_html_e( 'Without a Siteinel account, the team cannot lift a block on your site for you. A block after five wrong captchas ends after 24 hours, and you can turn that rule off under Protection.', 'siteinel' ); ?></p>
	<?php endif; ?>
</section>
<p id="siteinel-copied" class="screen-reader-text" role="status" data-copied="<?php esc_attr_e( 'Copied', 'siteinel' ); ?>" data-failed="<?php esc_attr_e( 'Could not copy. The text is selected: press Ctrl+C or ⌘C.', 'siteinel' ); ?>"></p>
