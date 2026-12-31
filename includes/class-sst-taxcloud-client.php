<?php
/**
 * Keep the SDK's payloads, response parsing and endpoint-specific exceptions.
 */

use TaxCloud\Exceptions\RequestException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-sst-taxcloud-transport.php';

class SST_TaxCloud_Client extends TaxCloud\Client {
	private $handle;

	public function __destruct() {
		// PHP 8 releases CurlHandle objects automatically.
		if ( is_resource( $this->handle ) ) {
			curl_close( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Release the SDK handle on PHP 7.
		}
	}

	protected function post( string $endpoint, JsonSerializable $payload ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return parent::post( $endpoint, $payload );
		}

		$url     = $this->base_uri . $endpoint;
		$headers = apply_filters( 'taxcloud_api_headers', self::$headers, $endpoint );
		$body    = json_encode( $payload );
		$result  = SST_TaxCloud_Transport::request(
			'v1.' . $endpoint,
			function ( $timeout, $connect, &$info ) use ( $url, $headers, $body ) {
				return $this->send( $url, $headers, $body, $timeout, $connect, $info );
			}
		);

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			throw new RequestException( esc_html( $result->get_error_message() ), (int) ( $error_data['errno'] ?? 0 ) );
		}
		return $result;
	}

	/** Reset per-call options while keeping libcurl's connection cache. */
	protected function send( $url, $headers, $body, $timeout, $connect, &$info ) {
		if ( ! $this->handle ) {
			$this->handle = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Reuse the V1 SDK connection.
		} else {
			curl_reset( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_reset -- Clear previous request options.
		}

		// libcurl may resend a POST if a reused connection drops before any response.
		// Use a fresh connection for operations that must only be sent once.
		$options = array(
			CURLOPT_URL            => $url,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_FRESH_CONNECT  => null === $connect,
			CURLOPT_CAINFO         => __DIR__ . '/vendor/fedtax/php-taxcloud/cacert.pem',
			CURLOPT_POSTFIELDS     => $body,
		);
		if ( null !== $connect ) {
			$options[ CURLOPT_CONNECTTIMEOUT ] = $connect;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Retain SDK trust store and separate timeouts.
		if ( $this->handle && curl_setopt_array( $this->handle, $options ) ) {
			$result = curl_exec( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Use the configured SDK handle.
			$info   = SST_TaxCloud_Transport::curl_info( $this->handle );
			if ( false !== $result ) {
				return $result;
			}
		}

		return new WP_Error(
			'http_request_failed',
			__( 'TaxCloud is temporarily unavailable. Please try again later.', 'simple-sales-tax' ),
			array( 'errno' => $info['errno'] ?? 0 )
		);
	}
}
