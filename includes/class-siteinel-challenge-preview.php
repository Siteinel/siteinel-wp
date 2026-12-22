<?php
/**
 * "Try a challenge": shows the owner what a suspected AI visitor gets.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\ApiException;
use Siteinel\WP\Core\Challenge\L0ChallengeService;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\Decision\Plan;
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Gate\BlockedPage;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Gate;

/**
 * Opens in a new tab from the settings screen. The challenges are real and answers are really checked,
 * but nothing is recorded, no allow cookie is set, and the visitor address is a documentation one.
 */
class Siteinel_Challenge_Preview {

	const ACTION = 'siteinel_try_challenge';

	/**
	 * Reserved for documentation (RFC 5737). The App keeps it out of scores and reports.
	 */
	const PREVIEW_IP = '192.0.2.1';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * What can be tried: key => label and whether this plan has it.
	 *
	 * @param string $plan Plan slug.
	 * @return array<string, array{label: string, available: bool}>
	 */
	public static function levels( $plan ) {
		$core = Plan::tryFrom( $plan );
		$paid = null !== $core && $core->hasAppChallenge() && (bool) get_option( 'siteinel_connected' );

		return array(
			'l0'     => array(
				'label'     => __( 'Basic captcha', 'siteinel' ),
				'available' => true,
			),
			'light'  => array(
				'label'     => __( 'Dynamic challenge: light', 'siteinel' ),
				'available' => $paid,
			),
			'medium' => array(
				'label'     => __( 'Dynamic challenge: medium', 'siteinel' ),
				'available' => $paid,
			),
			'hard'   => array(
				'label'     => __( 'Dynamic challenge: hard', 'siteinel' ),
				'available' => $paid,
			),
			'block'  => array(
				'label'     => __( 'Blocked: 403 Forbidden', 'siteinel' ),
				'available' => true,
			),
		);
	}

	/**
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'siteinel' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$level = isset( $_REQUEST['level'] ) ? sanitize_key( wp_unslash( $_REQUEST['level'] ) ) : 'l0';
		$url   = add_query_arg(
			array(
				'action'   => self::ACTION,
				'level'    => $level,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo self::page( $level, (string) get_option( 'siteinel_plan', 'no_account' ), $url, wp_unslash( $_POST ), (int) floor( microtime( true ) * 1000 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- complete HTML document, escaped where it is built.
		exit;
	}

	/**
	 * The page for one step: the challenge, or what happens after an answer.
	 *
	 * @param string               $level  Level key.
	 * @param string               $plan   Plan slug.
	 * @param string               $url    This preview's address, where answers are posted.
	 * @param array<string, mixed> $post   Submitted fields.
	 * @param int                  $now_ms Time in milliseconds.
	 * @return string HTML document.
	 */
	public static function page( $level, $plan, $url, array $post, $now_ms ) {
		$levels = self::levels( $plan );
		if ( empty( $levels[ $level ]['available'] ) ) {
			return self::result( __( 'Not part of your plan', 'siteinel' ), __( 'Dynamic challenges come with the paid plans. Suspected visitors to your site get the basic captcha.', 'siteinel' ) );
		}
		if ( 'block' === $level && Siteinel_Settings::blocked_page() ) {
			return self::with_banner( BlockedPage::html( Siteinel_Help::host(), self::PREVIEW_IP, 'list', null, Gate::language( $_SERVER ) ) );
		}
		if ( 'block' === $level ) {
			return self::result( __( 'Access denied.', 'siteinel' ), __( 'This is all a blocked visitor gets: one line of text, with status 403 Forbidden.', 'siteinel' ) );
		}

		return 'l0' === $level || '1' === ( $post[ L0Renderer::FIELD_SOUND ] ?? null ) ? self::basic( $url, $post, $now_ms ) : self::dynamic( $level, $url, $post );
	}

	/**
	 * @param string               $url    Answer address.
	 * @param array<string, mixed> $post   Submitted fields.
	 * @param int                  $now_ms Time in milliseconds.
	 * @return string
	 */
	private static function basic( $url, array $post, $now_ms ) {
		$config = Config::load();
		if ( null === $config ) {
			return self::result( __( 'Not available', 'siteinel' ), __( 'Siteinel has no configuration on this site yet. Open the settings page once and try again.', 'siteinel' ) );
		}
		// Not the site's own secret: a solved preview must not be usable on the live site.
		$service = new L0ChallengeService( self::secret() );
		$error   = null;
		$sound   = '1' === ( $post[ L0Renderer::FIELD_SOUND ] ?? null );
		if ( is_string( $post[ L0Renderer::FIELD_TOKEN ] ?? null ) ) {
			$answer = $post[ L0Renderer::FIELD_ANSWER ] ?? '';
			if ( $service->verify( $post[ L0Renderer::FIELD_TOKEN ], is_string( $answer ) ? $answer : '', self::PREVIEW_IP, $now_ms )->passed ) {
				return self::passed();
			}
			$error = 'That was not right. Please try again.';
		}

		return self::with_banner( L0Renderer::render( $sound ? $service->issueSound( self::PREVIEW_IP, $now_ms ) : $service->issue( self::PREVIEW_IP, $now_ms ), $url, '', $error, Gate::language( $_SERVER ) ) );
	}

	/**
	 * @param string               $level light|medium|hard.
	 * @param string               $url   Answer address.
	 * @param array<string, mixed> $post  Submitted fields.
	 * @return string
	 */
	private static function dynamic( $level, $url, array $post ) {
		$error = null;
		try {
			if ( is_string( $post[ AppChallengeRenderer::FIELD_ID ] ?? null ) ) {
				$result = Siteinel_Sync::client()->verifyChallenge( $post[ AppChallengeRenderer::FIELD_ID ], AppChallengeRenderer::answerFrom( $post, self::secret() ), self::PREVIEW_IP );
				if ( true === ( $result['passed'] ?? false ) ) {
					return self::passed();
				}
				$error = 'That was not right. Please try again.';
			}
			$html = AppChallengeRenderer::render( Siteinel_Sync::client()->mintChallenge( self::PREVIEW_IP, $level ), $url, self::secret(), $error, Gate::language( $_SERVER ) );
		} catch ( ApiException $e ) {
			$html = null;
		}

		return null === $html
			? self::result( __( 'Siteinel did not answer', 'siteinel' ), __( 'When this happens to a real visitor, your site shows the basic captcha instead, so people always have a way in.', 'siteinel' ) )
			: self::with_banner( $html );
	}

	/**
	 * Derived from the site's secret, so a preview answer means nothing on the live site.
	 *
	 * @return string
	 */
	private static function secret() {
		$config = Config::load();

		return hash_hmac( 'sha256', 'challenge-preview', null === $config ? '' : $config->values['site_secret'] );
	}

	/**
	 * @return string
	 */
	private static function passed() {
		return self::result( __( 'Passed', 'siteinel' ), __( 'A real visitor would now see the page they asked for and would not be asked again for a while.', 'siteinel' ) );
	}

	/**
	 * Put a strip on top of a challenge page that says it is a preview.
	 *
	 * @param string $html Challenge document.
	 * @return string
	 */
	private static function with_banner( $html ) {
		return str_replace( '<body>', '<body><p role="note" style="position:fixed;top:0;left:0;right:0;margin:0;padding:.6rem 1rem;background:#1d4247;color:#fff;text-align:center;font-size:.9rem">' . esc_html__( 'Preview: what a suspected AI visitor sees. Nothing here is recorded.', 'siteinel' ) . '</p>', $html );
	}

	/**
	 * @param string $title Heading.
	 * @param string $text  Explanation.
	 * @return string HTML document.
	 */
	private static function result( $title, $text ) {
		return self::with_banner(
			'<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . '</title>'
			. '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f5f6f8;color:#1d2330;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}main{background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.08);padding:2rem;max-width:28rem;width:90%}h1{font-size:1.25rem;margin:0 0 .5rem}a{color:#1d4ed8}</style></head><body><main><h1>'
			. esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( admin_url( 'options-general.php?page=siteinel&tab=protection#siteinel-try' ) ) . '">' . esc_html__( 'Back to Siteinel settings', 'siteinel' ) . '</a></p></main></body></html>'
		);
	}
}
