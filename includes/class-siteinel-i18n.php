<?php
/**
 * Translations of the plugin's own screens and messages.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Loads the plugin's translations from languages/. WordPress looks only for the exact locale
 * (es_MX), so a locale without its own file gets the shipped file of its language (es_ES).
 * Visitor pages are drawn before WordPress loads and are translated by the core's VisitorText.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */
class Siteinel_i18n {

	public const DOMAIN = 'siteinel';

	/**
	 * Shipped translations, by language: the locale whose file stands in for the whole language.
	 *
	 * @var array<string, string>
	 */
	public const SHIPPED = array(
		'es' => 'es_ES',
		'fr' => 'fr_FR',
		'de' => 'de_DE',
		'pt' => 'pt_BR',
		'it' => 'it_IT',
		'ja' => 'ja',
	);

	/**
	 * Load the plugin text domain for translation.
	 *
	 * @return void
	 */
	public function load_plugin_textdomain() {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- the translations come with the plugin, also when it is not installed from WordPress.org.
		load_plugin_textdomain( self::DOMAIN, false, dirname( dirname( plugin_basename( __FILE__ ) ) ) . '/languages/' );

		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$file   = self::fallback_file( $locale, dirname( __DIR__ ) . '/languages' );
		if ( null !== $file && ! is_textdomain_loaded( self::DOMAIN ) ) {
			load_textdomain( self::DOMAIN, $file, $locale );
		}
	}

	/**
	 * The shipped file for another locale of the same language, or null when there is none to use.
	 *
	 * @param string $locale WordPress locale, such as es_MX or de_DE_formal.
	 * @param string $dir    The plugin's languages folder.
	 * @return string|null
	 */
	public static function fallback_file( $locale, $dir ) {
		if ( 1 !== preg_match( '/^([a-z]{2,3})(?:_[A-Za-z0-9_]+)?$/', $locale, $m ) ) {
			return null;
		}
		$shipped = self::SHIPPED[ $m[1] ] ?? null;
		if ( null === $shipped || $shipped === $locale ) {
			return null;
		}
		$file = $dir . '/' . self::DOMAIN . '-' . $shipped . '.mo';

		return is_readable( $file ) ? $file : null;
	}
}
