<?php
namespace TaxCloud_V3;

use SST_TaxCloud_Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-sst-taxcloud-transport.php';

/** Preserve the WordPress HTTP transport, filters, proxy and TLS configuration. */
final class HttpClient {
	public static function request( $operation, $method, $url, $args ) {
		return SST_TaxCloud_Transport::request(
			'v3.' . $operation,
			static function ( $timeout, $connect, &$info ) use ( $method, $url, $args ) {
				$args['timeout'] = $timeout;
				return self::send( $method, $url, $args, $connect, $info );
			}
		);
	}

	private static function send( $method, $url, $args, $connect, &$info ) {
		$handle = null;
		$before = static function ( $ch, $request, $request_url ) use ( $url, $connect, &$handle ) {
			if ( $request_url === $url ) {
				$handle = $ch;
				if ( null !== $connect ) {
					curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, $connect ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WP has no separate connect timeout.
				}
			}
		};
		// Requests throws before curl.after_request on errors. Collect the data
		// immediately after the transfer, while PHP 7 still has a valid handle.
		$after = static function () use ( &$handle, &$info ) {
			if ( null !== $handle ) {
				$info   = SST_TaxCloud_Transport::curl_info( $handle );
				$handle = null;
			}
		};

		$hooks = function_exists( 'add_action' ) && function_exists( 'remove_action' );
		if ( $hooks ) {
			add_action( 'http_api_curl', $before, 10, 3 );
			add_action( 'requests-curl.after_send', $after, 10, 0 );
		}

		try {
			if ( 'POST' === $method ) {
				$response = wp_remote_post( $url, $args );
			} elseif ( 'GET' === $method ) {
				$response = wp_remote_get( $url, $args );
			} else {
				$args['method'] = $method;
				$response       = wp_remote_request( $url, $args );
			}
		} finally {
			if ( $hooks ) {
				remove_action( 'http_api_curl', $before );
				remove_action( 'requests-curl.after_send', $after );
			}
		}

		if ( ! is_wp_error( $response ) ) {
			$info['http_code'] = (int) wp_remote_retrieve_response_code( $response );
			return $response;
		}

		// Older transports and preempted requests can supply only the WP error.
		if ( empty( $info['errno'] ) && 'http_request_failed' === $response->get_error_code()
			&& preg_match( '/^cURL error (\d+):/i', $response->get_error_message(), $matches ) ) {
			$info['errno'] = (int) $matches[1];
		}

		if ( ! empty( $info['errno'] ) || false !== strpos( $response->get_error_message(), $url ) ) {
			return new \WP_Error( $response->get_error_code(), __( 'TaxCloud is temporarily unavailable. Please try again later.', 'simple-sales-tax' ) );
		}
		return $response;
	}
}
