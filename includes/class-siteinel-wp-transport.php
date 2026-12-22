<?php
/**
 * siteinel/core Transport over the WordPress HTTP API.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\Transport;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;

/**
 * wp_remote_request with TLS verification on and no redirects (signed paths must not move).
 */
class Siteinel_Wp_Transport implements Transport {

	/**
	 * @param string                $method     HTTP method.
	 * @param string                $url        URL.
	 * @param array<string, string> $headers    Headers.
	 * @param string                $body       Body.
	 * @param int                   $timeout_ms Timeout in ms.
	 * @return TransportResponse
	 * @throws TransportException On network failure.
	 */
	public function send( string $method, string $url, array $headers, string $body, int $timeout_ms ): TransportResponse {
		if ( ! Siteinel\WP\Gate\Config::isSafeUrl( $url ) ) {
			throw new TransportException( FailureType::Tls, 'https_required' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => max( 1, $timeout_ms ) / 1000,
			'redirection' => 0,
			'sslverify'   => true,
		);
		if ( '' !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output. Pages escape it where they show it.
			throw new TransportException( self::failure_type( $response->get_error_message() ), $response->get_error_message() );
		}

		$headers_out = array();
		foreach ( self::header_list( wp_remote_retrieve_headers( $response ) ) as $name => $value ) {
			$headers_out[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return new TransportResponse( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ), $headers_out );
	}

	/**
	 * wp_remote_retrieve_headers() returns a Requests CaseInsensitiveDictionary, which an
	 * (array) cast turns into its private properties, not header names.
	 *
	 * @param mixed $headers Headers from WP.
	 * @return array<array-key, mixed>
	 */
	public static function header_list( $headers ) {
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$all = $headers->getAll();
			return is_array( $all ) ? $all : array();
		}

		return is_array( $headers ) ? $headers : array();
	}

	/**
	 * Map a WP_Error message (cURL text) to a core failure type.
	 *
	 * @param string $message Error message.
	 * @return FailureType
	 */
	public static function failure_type( $message ) {
		$message = strtolower( $message );

		return match ( true ) {
			str_contains( $message, 'timed out' ) || str_contains( $message, 'timeout' ) => FailureType::Timeout,
			str_contains( $message, 'resolve host' ) || str_contains( $message, 'dns' ) => FailureType::Dns,
			str_contains( $message, 'ssl' ) || str_contains( $message, 'certificate' ) || str_contains( $message, 'tls' ) => FailureType::Tls,
			str_contains( $message, 'connect' ) || str_contains( $message, 'refused' ) => FailureType::Connect,
			default => FailureType::Other,
		};
	}
}
