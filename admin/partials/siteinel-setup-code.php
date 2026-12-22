<?php
/**
 * Form for the setup code.
 *
 * @package Siteinel
 *
 * @var bool   $siteinel_connected
 * @var string $siteinel_host
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}
?>
<form method="post" action="<?php echo esc_url( Siteinel_Admin::url( 'connection' ) ); ?>" id="siteinel-connect" class="siteinel-field">
	<?php wp_nonce_field( 'siteinel_connect', 'siteinel_connect_nonce' ); ?>
	<label for="siteinel_setup_code">
		<?php
		/* translators: %s: hostname */
		echo esc_html( sprintf( __( 'Setup code for %s', 'siteinel' ), $siteinel_host ) );
		?>
	</label>
	<div class="siteinel-actions">
		<input name="siteinel_setup_code" id="siteinel_setup_code" type="text" pattern="[A-Za-z0-9 \-]{6,14}" maxlength="14" autocapitalize="characters" spellcheck="false" autocomplete="one-time-code" aria-describedby="siteinel_setup_code_help" required<?php echo $siteinel_connected ? ' autofocus' : ''; ?> />
		<button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'siteinel' ); ?></button>
		<?php if ( $siteinel_connected ) : ?>
			<a class="button" href="<?php echo esc_url( Siteinel_Admin::url( 'connection' ) ); ?>"><?php esc_html_e( 'Cancel', 'siteinel' ); ?></a>
		<?php endif; ?>
	</div>
	<p id="siteinel_setup_code_help"><?php esc_html_e( 'Code from your Siteinel account, such as BCDF-2345.', 'siteinel' ); ?></p>
</form>
