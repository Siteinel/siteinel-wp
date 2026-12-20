<?php

/**
 * HTTP client for Siteinel App API (v1).
 *
 * @package Siteinel
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Thin wp_remote_* wrapper for handshake and future authenticated calls.
 */
class Siteinel_Api_Client {

	/**
	 * @var string
	 */
	private $plugin_version;

	/**
	 * @param string $plugin_version Semver string.
	 */
	public function __construct( $plugin_version = SITEINEL_VERSION ) {
		$this->plugin_version = $plugin_version;
	}

	/**
	 * Exchange a one-time setup code for per-domain API credentials.
	 *
	 * @param string $code     Setup code, letters and digits.
	 * @param string $hostname Site hostname (no scheme).
	 * @return array|WP_Error Success payload or error.
	 */
	public function handshake( $code, $hostname ) {
		return $this->request(
			'POST',
			'/handshake',
			array(
				'code'           => (string) $code,
				'domain'         => strtolower( untrailingslashit( $hostname ) ),
				'plugin_version' => $this->plugin_version,
				'api_version'    => 1,
				'client_type'    => 'wp',
				'push_url'       => Siteinel_Push_Receiver::url(),
			)
		);
	}

	/**
	 * Liveness probe.
	 *
	 * @return array|WP_Error
	 */
	public function health() {
		return $this->request( 'GET', '/health' );
	}

	/**
	 * @param string               $method GET|POST.
	 * @param string               $path   Path under API base.
	 * @param array<string, mixed> $body   JSON body for POST.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, array $body = array() ) {
		$url  = Siteinel\WP\Gate\Config::apiBase() . $path;
		$args = array(
			'timeout' => 20,
			'headers' => array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
		);

		if ( 'POST' === strtoupper( $method ) ) {
			$args['method'] = 'POST';
			$args['body']   = wp_json_encode( $body );
		} else {
			$args['method'] = 'GET';
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'siteinel_bad_response',
				__( 'Unexpected response from Siteinel.', 'siteinel' ),
				array( 'status' => $code, 'body' => $raw )
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			// Strip tags from remote text — settings_errors prints messages unescaped.
			$message = isset( $data['message'] )
				? wp_strip_all_tags( (string) $data['message'] )
				: __( 'Siteinel request failed.', 'siteinel' );

			$error_code = isset( $data['error'] )
				? sanitize_key( (string) $data['error'] )
				: 'siteinel_http_error';

			return new WP_Error(
				$error_code !== '' ? $error_code : 'siteinel_http_error',
				$message,
				array( 'status' => $code, 'data' => $data )
			);
		}

		return $data;
	}
}
