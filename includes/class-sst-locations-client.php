<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-sst-taxcloud-client.php';

/**
 * Fetch and validate the GetLocations payload using the shared V1 transport.
 */
class SST_Locations_Client extends SST_TaxCloud_Client {

	/**
	 * @param \TaxCloud\Request\GetLocations $request Request body.
	 * @return object[]|WP_Error Validated locations indexed by ID, or a classified failure.
	 */
	public function fetch_locations( \TaxCloud\Request\GetLocations $request ) {
		try {
			$body = $this->post( 'GetLocations', $request );
		} catch ( \TaxCloud\Exceptions\RequestException $exception ) {
			// The SDK's WordPress fallback can report timeouts as text.
			if ( 28 === $exception->getCode() || preg_match( '/\b(?:timeout|timed?\s*out)\b/i', $exception->getMessage() ) ) {
				return self::failure( 'sst_origin_timeout', __( 'TaxCloud did not respond in time while refreshing shipping origins. Try saving again.', 'simple-sales-tax' ) );
			}

			return self::failure( 'sst_origin_fetch', __( 'Could not reach TaxCloud to refresh shipping origins. Try saving again.', 'simple-sales-tax' ) );
		}

		// Distinguish a missing list from a successful empty list. Keep names for notices.
		$response = json_decode( $body );
		if ( ! is_numeric( $response->ResponseType ?? null ) ) {
			return self::invalid_response();
		}
		if ( \TaxCloud\MessageType::OK !== \TaxCloud\MessageType::fromValue( $response->ResponseType ) ) {
			return self::rejected_request( $response->Messages ?? array() );
		}
		if ( ! is_array( $response->Locations ?? null ) ) {
			return self::invalid_response();
		}

		$locations = array();
		foreach ( $response->Locations as $row ) {
			$id = $row->LocationID ?? null;
			if ( ! ( is_int( $id ) || is_string( $id ) ) || '' === trim( (string) $id ) || isset( $locations[ $id ] ) ) {
				return self::failure( 'sst_origin_id', __( 'TaxCloud returned an invalid or duplicate shipping location ID. Check your locations and save again.', 'simple-sales-tax' ) );
			}

			$row->Address1 = $row->Address1 ?? '';
			$row->Address2 = $row->Address2 ?? '';
			$row->City     = $row->City ?? '';
			$row->Zip4     = $row->Zip4 ?? '';
			if ( ! is_string( $row->Address1 ) || ! is_string( $row->Address2 ) || ! is_string( $row->City )
				|| ! is_string( $row->State ?? null ) || '' === trim( $row->State ) ) {
				return self::invalid_address();
			}

			// SST_Origin_Address truncates ZIP fields, so validate the complete values first.
			if ( ! self::valid_zip_part( $row->Zip5 ?? null, 5 )
				|| ( '' !== $row->Zip4 && ! self::valid_zip_part( $row->Zip4, 4 ) ) ) {
				return self::invalid_address();
			}

			$locations[ $id ] = $row;
		}

		return $locations;
	}

	private static function invalid_response() {
		return self::failure( 'sst_origin_response', __( 'TaxCloud returned an invalid shipping origins response. Try saving again.', 'simple-sales-tax' ) );
	}

	private static function invalid_address() {
		return self::failure( 'sst_origin_address', __( 'TaxCloud returned a malformed shipping origin address. Check your locations and save again.', 'simple-sales-tax' ) );
	}

	private static function rejected_request( $messages ) {
		foreach ( (array) $messages as $message ) {
			$detail = is_string( $message ) ? $message : ( $message->Message ?? '' );
			if ( ! is_string( $detail ) ) {
				continue;
			}
			if ( false !== stripos( $detail, 'The Merchant for this APILoginID has been disabled' ) ) {
				return self::failure( 'sst_origin_merchant_disabled', __( 'TaxCloud says the account for these credentials is disabled. Contact TaxCloud to restore access.', 'simple-sales-tax' ) );
			}
			if ( preg_match( '~\b(?:Invalid apiLoginID and/or apiKey|apiLoginID and/or apiKey is invalid)\b~i', $detail ) ) {
				return self::failure( 'sst_origin_auth', __( 'TaxCloud rejected the API ID or API key. Check your credentials and save again.', 'simple-sales-tax' ) );
			}
		}

		return self::failure( 'sst_origin_rejected', __( 'TaxCloud could not return shipping origins. Try saving again.', 'simple-sales-tax' ) );
	}

	private static function failure( $code, $message ) {
		SST_Logger::error( 'GetLocations failed.', array( 'reason' => $code ) );
		return new WP_Error( $code, $message );
	}

	private static function valid_zip_part( $value, $length ) {
		return ( is_string( $value ) || is_int( $value ) )
			&& strlen( (string) $value ) === $length
			&& 1 === preg_match( '/^[0-9]+$/D', (string) $value );
	}
}
