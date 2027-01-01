<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Canonical customer-supplied shipping fields, before address verification. */
final class SST_Shipping_Destination {

	const INDEPENDENT = 'independent';
	const CONFLICT    = 'conflict';

	/** Field order is part of the v1 signature format. */
	public const FIELDS = array( 'country', 'state', 'city', 'address_1', 'address_2', 'postcode' );

	/** Return the tax-relevant fields of a package or order address. */
	public static function normalize( $address ) {
		$fields = array();
		foreach ( self::FIELDS as $field ) {
			$value = (string) ( $address[ $field ] ?? ( 'address_1' === $field ? ( $address['address'] ?? '' ) : '' ) );
			$value = trim( preg_replace( '/\s+/u', ' ', $value ) ?? $value );
			$fields[ $field ] = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
		}
		if ( '' !== $fields['address_1'] ) {
			$fields['address_2'] = '';
		}
		if ( 'us' === $fields['country'] && preg_match( '/^\d{5}[- ]?\d{4}$/D', $fields['postcode'] ) ) {
			$fields['postcode'] = str_replace( array( '-', ' ' ), '', $fields['postcode'] );
		}
		return $fields;
	}

	/** Return an empty reference only when the supplied address has no usable fields. */
	public static function reference( $address ) {
		$fields = self::normalize( $address );
		return array_filter( $fields, 'strlen' ) ? 'v1:' . hash( 'sha256', wp_json_encode( array_values( $fields ) ) ) : '';
	}

	/** Check that the reference uses a supported signature format. */
	public static function is_reference( $reference ) {
		return is_string( $reference ) && 1 === preg_match( '/^v1:[a-f0-9]{64}$/D', $reference );
	}

	/** Summarize all quoted packages without allowing an independent package to mask a shipping package. */
	public static function package_reference( $packages ) {
		$references = array_column( $packages, 'sst_shipping_ref' );
		$shipping   = array_values( array_unique( array_filter( $references, array( self::class, 'is_reference' ) ) ) );
		if ( count( $shipping ) > 1 ) {
			return self::CONFLICT;
		}
		if ( $shipping ) {
			return $shipping[0];
		}
		foreach ( $packages as $package ) {
			if ( self::INDEPENDENT !== ( $package['sst_shipping_ref'] ?? '' ) ) {
				return '';
			}
		}
		return $packages ? self::INDEPENDENT : '';
	}
}
