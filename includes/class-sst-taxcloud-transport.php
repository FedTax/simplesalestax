<?php
/**
 * Transport policy shared by the legacy SDK and the WordPress HTTP client.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SST_TaxCloud_Transport {
	// Opt in by operation. A lost response does not mean a write failed.
	private const RETRYABLE = array(
		'v1.Lookup',
		'v1.VerifyAddress',
		'v1.GetLocations',
		'v1.GetTICs',
		'v1.GetExemptCertificates',
		'v3.calculate_tax',
		'v3.verify_address',
		'v3.search_tics',
		'v3.get_certificate',
		'v3.get_certificates',
	);

	private static $order_id;

	/** Send diagnostics to the matching order log only for the duration of this call. */
	public static function for_order( $order_id, callable $request ) {
		$previous       = self::$order_id;
		self::$order_id = $order_id;
		try {
			return $request();
		} finally {
			self::$order_id = $previous;
		}
	}

	private static function timeout( $name, $default ) {
		$value = filter_var( getenv( $name ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $value ? $default : $value;
	}

	/**
	 * Run a transport once, allowing one retry within the original deadline.
	 * The callback returns the unmodified response or a WP_Error and fills
	 * $info by reference. A null connection timeout preserves the transport's
	 * default when the operation is ineligible for retry.
	 */
	public static function request( $operation, callable $send ) {
		$retryable = in_array( $operation, self::RETRYABLE, true );
		$timeout   = self::timeout( 'PHP_TAXCLOUD_REQUEST_TIMEOUT', 30 );
		$connect   = $retryable ? self::timeout( 'PHP_TAXCLOUD_CONNECT_TIMEOUT', 5 ) : null;
		$deadline  = microtime( true ) + $timeout;

		for ( $attempt = 1; ; ++$attempt ) {
			$info            = array();
			$start           = microtime( true );
			$connect_timeout = $retryable ? min( $connect, $timeout ) : null;
			$response        = $send( $timeout, $connect_timeout, $info );

			if ( ! is_wp_error( $response ) ) {
				if ( 2 === $attempt ) {
					$status = $info['http_code'] ?? 0;
					$ok     = $status >= 200 && $status < 300;
					if ( is_string( $response ) ) {
						// V1 also reports application failures inside HTTP 200.
						$body = json_decode( $response, true );
						$ok   = $ok && 3 === (int) ( $body['ResponseType'] ?? 0 );
					}
					self::log( $operation, $attempt, $ok ? 'success' : 'fail-after-retry', $info );
				}
				return $response;
			}

			$info += array( 'errno' => 0, 'total_time' => microtime( true ) - $start );
			$retry = 1 === $attempt
				&& $retryable
				&& in_array( $info['errno'], array( 6, 7, 28, 35, 55, 56 ), true )
				&& ( $info['http_code'] ?? 0 ) < 400;

			// WordPress Requests enforces a one-second minimum timeout.
			if ( $retry ) {
				$delay = random_int( 250000, 500000 );
				$retry = $deadline - microtime( true ) >= 1 + $delay / 1000000;
			}

			if ( ! $retry ) {
				self::log( $operation, $attempt, 1 === $attempt ? 'not-retried' : 'fail-after-retry', $info );
				return $response;
			}

			self::log( $operation, $attempt, 'retrying', $info );
			usleep( $delay );
			$timeout = (int) floor( $deadline - microtime( true ) );
			if ( $timeout < 1 ) {
				self::log( $operation, $attempt, 'budget-exhausted', $info );
				return $response;
			}
		}
	}

	/** Never include URLs, headers, payloads or raw cURL messages in diagnostics. */
	public static function curl_info( $handle ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_errno,WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- WP_Error omits transport timings.
		$errno = curl_errno( $handle );
		$info  = curl_getinfo( $handle );
		return array(
			'errno'              => $errno,
			'namelookup_time'    => $info['namelookup_time'],
			'connect_time'       => $info['connect_time'],
			'appconnect_time'    => curl_getinfo( $handle, CURLINFO_APPCONNECT_TIME ),
			'pretransfer_time'   => $info['pretransfer_time'],
			'starttransfer_time' => $info['starttransfer_time'],
			'total_time'         => $info['total_time'],
			'http_code'          => $info['http_code'],
			'primary_ip'         => $info['primary_ip'],
		);
		// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_errno,WordPress.WP.AlternativeFunctions.curl_curl_getinfo
	}

	private static function log( $operation, $attempt, $outcome, $info ) {
		if ( ! is_callable( array( 'SST_Logger', 'debug' ) ) ) {
			return;
		}

		// Older WooCommerce file handlers only write the message.
		$context = array(
			'operation'     => $operation,
			'attempt'       => $attempt,
			'retry_outcome' => $outcome,
		) + $info;
		$message = 'TaxCloud HTTP request ' . wp_json_encode( $context );
		SST_Logger::debug( $message, $context );
		if ( self::$order_id ) {
			SST_Logger::order_log( $message, self::$order_id, $context );
		}
	}
}
