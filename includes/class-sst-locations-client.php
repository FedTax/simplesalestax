<?php

defined( 'ABSPATH' ) || exit;

/**
 * Validate GetLocations before the v1 SDK turns a missing or null list into an empty array.
 */
class SST_Locations_Client extends \TaxCloud\Client {

	/**
	 * @param string           $endpoint API method.
	 * @param JsonSerializable $payload  Request body.
	 * @return string Validated JSON for the SDK's response decoder.
	 * @throws \TaxCloud\Exceptions\RequestException When the response cannot be used as a location list.
	 */
	protected function post( string $endpoint, JsonSerializable $payload ) {
		$body = parent::post( $endpoint, $payload );
		if ( 'GetLocations' !== $endpoint ) {
			return $body;
		}

		// Decode objects as objects so that only an explicit JSON [] can clear the cache.
		$response = json_decode( $body );
		if ( ! is_numeric( $response->ResponseType ?? null )
			|| \TaxCloud\MessageType::OK !== \TaxCloud\MessageType::fromValue( $response->ResponseType )
			|| ! is_array( $response->Locations ?? null ) ) {
			throw new \TaxCloud\Exceptions\RequestException( 'Invalid GetLocations response.' );
		}

		foreach ( $response->Locations as $row ) {
			$id = $row->LocationID ?? null;
			if ( ! ( is_int( $id ) || is_string( $id ) ) || '' === trim( (string) $id )
				|| ! is_string( $row->Address1 ?? null ) || '' === trim( $row->Address1 )
				|| ! is_string( $row->City ?? null ) || '' === trim( $row->City )
				|| ! is_string( $row->State ?? null ) || '' === trim( $row->State ) ) {
				throw new \TaxCloud\Exceptions\RequestException( 'Invalid GetLocations address.' );
			}

			// The SDK reads both optional fields unconditionally.
			$row->Address2 = $row->Address2 ?? '';
			$row->Zip4     = $row->Zip4 ?? '';
			// The SDK matches digit substrings and SST_Origin_Address truncates the result.
			// Check the entire value before either can accept a malformed postal code.
			if ( ! is_string( $row->Address2 )
				|| ! self::valid_zip_part( $row->Zip5 ?? null, 5 )
				|| ( '' !== $row->Zip4 && ! self::valid_zip_part( $row->Zip4, 4 ) ) ) {
				throw new \TaxCloud\Exceptions\RequestException( 'Invalid GetLocations address.' );
			}
		}

		return wp_json_encode( $response );
	}

	private static function valid_zip_part( $value, $length ) {
		return ( is_string( $value ) || is_int( $value ) )
			&& strlen( (string) $value ) === $length
			&& 1 === preg_match( '/^[0-9]+$/D', (string) $value );
	}
}
