<?php
/**
 * REST endpoint for signed App pushes.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Signing\AppKeyAnnouncement;
use Siteinel\WP\Core\Signing\ArrayPublicKeyResolver;
use Siteinel\WP\Core\Signing\NonceStore;
use Siteinel\WP\Core\Signing\PushVerifier;
use Siteinel\WP\Core\IpList\IpListUpdater;
use Siteinel\WP\Gate\FailedCaptchas;
use Siteinel\WP\Gate\Storage;
use Siteinel\WP\Gate\Suspects;

/**
 * POST /wp-json/siteinel/v1/push (also ?rest_route=/siteinel/v1/push).
 *
 * Authentication is the App's Ed25519 signature over the canonical request (method, path,
 * timestamp, nonce, domain, body) plus a nonce replay check; no WordPress login. The gate
 * never challenges this route. Responses follow what the App's PushSender expects:
 * 200 delivered, 409 stale_version, 4xx with an `error` code otherwise.
 */
class Siteinel_Push_Receiver {

	const NAMESPACE_V1 = 'siteinel/v1';

	const ROUTE = '/push';

	/**
	 * @var NonceStore|null Test seam.
	 */
	public static $nonces = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Where the App sends pushes. The rest_route form works with every permalink structure and in
	 * a subfolder, so it stays right when the owner changes permalinks later.
	 *
	 * @return string
	 */
	public static function url() {
		return home_url( '/?rest_route=/' . self::NAMESPACE_V1 . self::ROUTE );
	}

	/**
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			self::NAMESPACE_V1,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_callback' ),
				'permission_callback' => '__return_true', // Authenticated by the App signature in handle().
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_callback( $request ) {
		$headers = array();
		foreach ( (array) $request->get_headers() as $name => $values ) {
			// WP lower-cases header names and turns dashes into underscores.
			$headers[ str_replace( '_', '-', (string) $name ) ] = (string) reset( $values );
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path only, compared byte-for-byte with the signed path.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		$result = self::handle( 'POST', '' !== $path ? $path : '/', $headers, (string) $request->get_body() );

		return new WP_REST_Response( $result['body'], $result['status'], array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Verify and apply one push.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $path    Request path as signed.
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Raw body.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public static function handle( $method, $path, array $headers, $body ) {
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || ! is_string( $payload['type'] ?? null ) ) {
			return self::reply( 400, array( 'error' => 'invalid_request' ) );
		}

		$domain   = (string) get_option( 'siteinel_domain', '' );
		$verifier = new PushVerifier( new ArrayPublicKeyResolver( Siteinel_Sync::app_keys() ), self::$nonces ?? new Siteinel_Transient_Nonce_Store(), $domain );
		$claimed  = is_string( $payload['domain'] ?? null ) ? $payload['domain'] : '';
		$verified = '' === $domain ? null : $verifier->verify( $headers, $method, $path, $body, $claimed );
		if ( null === $verified || ! $verified->valid ) {
			return self::reply(
				401,
				array(
					'error'  => 'invalid_signature',
					'reason' => null !== $verified && null !== $verified->error ? $verified->error->value : 'not_connected',
				)
			);
		}

		// Two Siteinel accounts can hold the same hostname. Only the one this site is connected to may
		// change it. The id is inside the signed body; an App from before it existed sends none.
		$connected = (string) get_option( 'siteinel_domain_id', '' );
		if ( isset( $payload['domain_id'] ) && '' !== $connected && $payload['domain_id'] !== $connected ) {
			return self::reply( 403, array( 'error' => 'other_account' ) );
		}

		$data   = is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		$result = match ( $payload['type'] ) {
			'ip_list' => self::apply_list( $data ),
			'plan' => self::apply_plan( $data ),
			'key_rotation' => self::apply_key_rotation( $data ),
			'egress_ips' => self::apply_egress_ips( $data ),
			'policy' => self::apply_policy(),
			'captcha_reset' => self::apply_captcha_reset( $data ),
			'test' => self::reply( 200, array( 'ok' => true, 'test_id' => $data['test_id'] ?? null ) ),
			default => self::reply( 400, array( 'error' => 'unknown_type' ) ),
		};

		if ( $result['status'] < 300 || 409 === $result['status'] ) {
			Siteinel_Sync::record( array( 'last_push_at' => time(), 'last_push_type' => $payload['type'] ) );
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $artifact Signed list artifact.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_list( array $artifact ) {
		$updater = new IpListUpdater( Storage::ipList(), new ArrayPublicKeyResolver( Siteinel_Sync::app_keys() ) );
		$outcome = Siteinel_Sync::apply( $updater, $artifact );

		switch ( $outcome ) {
			case 'applied':
				$list = $updater->current();
				Siteinel_Sync::record( array( 'list_version' => null !== $list ? $list->version : null, 'last_pull_outcome' => 'pushed' ) );
				return self::reply( 200, array( 'ok' => true, 'list_version' => null !== $list ? $list->version : null ) );
			case 'stale':
				return self::reply( 409, array( 'error' => 'stale_version' ) );
			case 'needs_full_list':
				// Our list does not match the delta's base: fetch a full list out of band.
				Siteinel_Sync::queue_pull();
				return self::reply( 409, array( 'error' => 'needs_full_list' ) );
			case 'bad_signature':
				return self::reply( 400, array( 'error' => 'invalid_signature', 'reason' => 'artifact' ) );
			case 'storage_failed':
				// Not stored: the App must treat this push as failed and retry it.
				return self::reply( 500, array( 'error' => 'storage_failed' ) );
			default:
				return self::reply( 400, array( 'error' => 'invalid_request' ) );
		}
	}

	/**
	 * @param array<string, mixed> $account Account payload.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_plan( array $account ) {
		if ( ! is_string( $account['plan'] ?? null ) ) {
			return self::reply( 400, array( 'error' => 'invalid_request' ) );
		}
		Siteinel_Sync::apply_account( $account );

		return self::reply( 200, array( 'ok' => true ) );
	}

	/**
	 * Trust a new App key only if it is signed by a key we already trust.
	 *
	 * @param array<string, mixed> $data Push data.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_key_rotation( array $data ) {
		$announcement = is_array( $data['app_key_announce'] ?? null ) ? AppKeyAnnouncement::fromArray( $data['app_key_announce'] ) : null;
		$trusted      = Siteinel_Sync::app_keys();
		$previous     = null !== $announcement ? ( $trusted[ $announcement->previousKeyId ] ?? null ) : null;
		if ( null === $announcement || null === $previous || ! $announcement->verifiedBy( $previous ) ) {
			return self::reply( 400, array( 'error' => 'invalid_key_announcement' ) );
		}
		Siteinel_Sync::trust_app_key( $announcement->keyId, $announcement->publicKey );

		return self::reply( 200, array( 'ok' => true, 'app_key_id' => $announcement->keyId ) );
	}

	/**
	 * @param array<string, mixed> $data Push data.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_egress_ips( array $data ) {
		$ips = is_array( $data['egress_ips'] ?? null ) ? array_values( array_filter( $data['egress_ips'], 'is_string' ) ) : array();
		update_option( 'siteinel_egress_ips', $ips, false );

		return self::reply( 200, array( 'ok' => true ) );
	}

	/**
	 * Challenge policy changes ride on the next list artifact: pull it now.
	 *
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_policy() {
		Siteinel_Sync::queue_pull();

		return self::reply( 200, array( 'ok' => true ) );
	}

	/**
	 * Treat an address like any other again: forget its wrong captchas, the block that followed and the
	 * suspicion, up to the given time. The Siteinel team saw that it is a person.
	 *
	 * @param array<string, mixed> $data Push data.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function apply_captcha_reset( array $data ) {
		$ip = is_string( $data['ip'] ?? null ) ? $data['ip'] : '';
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) || ! is_int( $data['at'] ?? null ) ) {
			return self::reply( 400, array( 'error' => 'invalid_request' ) );
		}
		$at    = min( $data['at'], time() );
		$state = Storage::state();
		( new FailedCaptchas( $state ) )->reset( $ip, $at );
		( new Suspects( $state ) )->reset( $ip, $at );

		return self::reply( 200, array( 'ok' => true ) );
	}

	/**
	 * @param int                  $status Status.
	 * @param array<string, mixed> $body   Body.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function reply( $status, array $body ) {
		return array( 'status' => $status, 'body' => $body );
	}
}
