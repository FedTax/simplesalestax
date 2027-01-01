<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once dirname( __DIR__ ) . '/class-sst-shipping-destination.php';

/**
 * Abstract Cart.
 *
 * Provides a consistent interface for performing tax lookups for a cart.
 * Extended by both SST_Checkout and SST_Order.
 *
 * @author  Simple Sales Tax
 * @package SST
 * @since   5.0
 */
abstract class SST_Abstract_Cart {

	/**
	 * TaxCloud API ID.
	 *
	 * @var string
	 */
	protected $api_id;

	/**
	 * TaxCloud API Key.
	 *
	 * @var string
	 */
	protected $api_key;

	/**
	 * Constructor.
	 *
	 * Sets the TaxCloud API ID and API Key.
	 */
	public function __construct() {
		$this->api_id  = SST_Settings::get( 'tc_id' );
		$this->api_key = SST_Settings::get( 'tc_key' );
		// Modify the TIC for the Colorado Excise Tax fee.
		add_filter( 'wootax_fee_tic', array( $this, 'filter_excise_tax_tic' ), 10, 2 );
	}

	/**
	 * Ensures the Colorado Excise Tax fee is sent with TIC 99990.
	 *
	 * @param int $tic Original TIC.
	 * @param object $fee Fee object.
	 * @return int
	 */
	public function filter_excise_tax_tic( $tic, $fee ) {
		$id = is_object( $fee ) && isset( $fee->id ) ? $fee->id : ( is_string( $fee ) ? $fee : '' );
		$name = is_object( $fee ) && isset( $fee->name ) ? $fee->name : '';
		if ( $id === 'co-excise-tax' || $id === 'CO EXCISE TAX' || $name === 'CO EXCISE TAX' ) {
			return 99990;
		}
		return $tic;
	}

	/**
	 * Check whether TaxCloud API credentials are configured.
	 *
	 * @return bool
	 */
	protected function has_api_credentials() {
		$this->api_id  = SST_Settings::get( 'tc_id' );
		$this->api_key = SST_Settings::get( 'tc_key' );

		return ! empty( $this->api_id ) && ! empty( $this->api_key );
	}

	/**
	 * Check whether TaxCloud integration is enabled and configured.
	 *
	 * @return bool
	 */
	protected function is_integration_active() {
		if ( 'yes' === SST_Settings::get( 'disable_integration', 'no' ) ) {
			return false;
		}

		return $this->has_api_credentials();
	}

	/**
	 * API errors can echo request bodies, authorization headers or connection URLs.
	 * Keep ordinary rejection details usable in logs, notices and order notes.
	 */
	protected function safe_api_detail( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '[redacted]';
		}

		$credential_field = '(?:api[\s_-]?(?:login[\s_-]?id|key)|authorization|access_?token|connection_?id|tc_(?:id|key))';
		$credential_value = <<<'REGEX'
		(?:"(?:[^"\\]++|\\.)*+(?:"|$)|'(?:[^'\\]++|\\.)*+(?:'|$)|(?:(?:Bearer|Basic)\h+)?[^\s&,;"'<>\]}]+)
		REGEX;
		$detail = preg_replace(
			array(
				// An echoed JSON request can also contain customer and order data.
				'~\{.*"' . $credential_field . '"\s*:.*\}\s*$~is',
				// Match a value assignment, leaving field names in ordinary prose alone.
				'~(?<![\w-])["\']?' . $credential_field . '["\']?\s*(?:=>|[:=])\s*' . $credential_value . '~is',
				'~\bBearer\h+[^\s,;"\'<>\]}]+~i',
			),
			'[redacted]',
			(string) $value
		);
		if ( null === $detail ) {
			return '[redacted]';
		}

		$replacements = array();
		foreach ( array( $this->api_id, $this->api_key ) as $secret ) {
			if ( is_string( $secret ) && '' !== $secret ) {
				$replacements[ $secret ]                 = '[redacted]';
				$replacements[ rawurlencode( $secret ) ] = '[redacted]';
			}
		}

		return strtr( $detail, $replacements );
	}

	/**
	 * A lookup package still contains the authenticated SDK request before compression.
	 * Only copy the cart ID and numeric line taxes into diagnostics.
	 */
	private function lookup_log_context( $package ) {
		if ( 'yes' !== SST_Settings::get( 'log_requests' ) ) {
			return array();
		}

		$taxes = is_array( $package['response'] ?? null ) ? current( $package['response'] ) : array();
		$lines = array();
		foreach ( is_array( $taxes ) ? $taxes : array() as $index => $amount ) {
			if ( is_int( $index ) && is_numeric( $amount ) && is_finite( (float) $amount ) ) {
				$lines[ $index ] = (float) $amount;
			}
		}

		return array(
			'cart_id'     => $this->safe_api_detail( $package['cart_id'] ?? '' ),
			'tax_by_line' => $lines,
		);
	}

	/**
	 * Perform a tax lookup and update the sales tax for all items.
	 *
	 * @return bool True on success, false on error.
	 * @since 5.0
	 */
	public function calculate_taxes() {

		// Integration disabled?
		if ( 'yes' === SST_Settings::get( 'disable_integration' )) {
			SST_Logger::add( __( 'Integration disabled. Skipping tax calculation.', 'simple-sales-tax' ) );
			return false;
		}

		// No API Login ID or API Key? Bail.
		if ( ! $this->has_api_credentials() ) {
			SST_Logger::add( __( 'API Login ID or API Key is empty. Skipping lookup.', 'simple-sales-tax' ) );
			return false;
		}

		$this->reset_taxes();

		// Perform tax lookup(s).
		foreach ( $this->do_lookup() as $package ) {

			// Real-time tax calculation is disabled?.
			if ( 'data_mover' === sst_integration_mode() ) {
				SST_Logger::add( __( 'Real-time tax calculation is disabled. Calculating tax from saved packages.', 'simple-sales-tax' ), $this->lookup_log_context( $package ) );
				continue;
			}

			$response = isset( $package['response'] ) && !empty( $package['response'] ) ? $package['response'] : false;

			// No response? Bail.
			if ( ! $response ) {
				SST_Logger::add( __( 'No response from TaxCloud. Skipping lookup.', 'simple-sales-tax' ) );
				continue;
			}

			if ( ! is_wp_error( $response ) ) {
				$tax_totals = current( $package['response'] );
				$cart_items = $package['cart_items'];

				foreach ( $cart_items as $index => $item ) {
					$tax_total = is_array( $tax_totals ) ? ( $tax_totals[ $index ] ?? null ) : null;
					// A missing or invalid amount is different from a valid zero-tax quote.
					if ( ! is_numeric( $tax_total ) || ! is_finite( (float) $tax_total ) ) {
						continue;
					}

					switch ( $item['type'] ) {
						case 'shipping':
							$this->set_shipping_tax(
								$item['cart_id'],
								$tax_total
							);
							break;
						case 'line_item':
							$this->set_product_tax(
								$item['cart_id'],
								$tax_total
							);
							break;
						case 'fee':
							// Don't apply tax to CO EXCISE TAX fee - it's a tax itself
							$fee_id = isset( $item['id'] ) ? $item['id'] : '';
							if ( $fee_id === 'co-excise-tax' || $fee_id === 'CO EXCISE TAX' ) {
								// Skip setting tax on excise tax fee - TaxCloud may return tax for it
								// but we don't want to charge tax on a tax
								break;
							}
							$this->set_fee_tax(
								$item['cart_id'],
								$tax_total
							);
					}
				}
			} else {
				$this->handle_error(
					sprintf(
						/* translators: error message from TaxCloud API response. */
						__( 'Failed to calculate sales tax: %s', 'simple-sales-tax' ),
						$this->safe_api_detail( $response->get_error_message() )
					)
				);

				return false;
			}
		}

		// Update tax totals.
		$this->update_taxes();

		return true;
	}

	/**
	 * Perform a tax lookup for each cart shipping package.
	 *
	 * @return array Array of packages.
	 * @since 5.0
	 */
	protected function do_lookup() {
		$packages = array();
		$data_mover = SST_Settings::get( 'data_mover' );

		foreach ( $this->create_packages() as $key => $package ) {
			if ( ! $this->should_do_lookup( $package ) ) {
				continue;
			}

			if ( ! $this->is_destination_valid( $package ) ) {
				// Wait for a complete destination address.
				SST_Logger::add( __( 'Tax lookup failed: Shipping destination address is invalid.', 'simple-sales-tax' ), $package['destination'] );
				continue;
			}

			if ( ! $this->is_origin_valid( $package ) ) {
				SST_Logger::add(
					__(
						'Failed to calculate sales tax: Shipping origin address is invalid.',
						'simple-sales-tax'
					)
				);
				continue;
			}

			$data_mover = SST_Settings::get( 'data_mover', false );
			if ( $data_mover || 'v3' !== sst_get_api_version() ) {
				$package['request'] = $this->get_lookup_for_package( $package );
			}

			$hash          		= $this->get_package_hash( $package );
			$saved_package 		= $this->get_saved_package( $hash );
			$force_tax_lookup	= SST_Settings::get( 'force_tax_lookup' );

			if ( ! $data_mover ) {
				// A skipped lookup is not a tax quote, even if an older request cached it.
				if ( empty( $saved_package['response'] ) ) {
					$saved_package = false;
				} elseif ( 'yes' === $force_tax_lookup && ! is_wp_error( $saved_package['response'] ) ) {
					// Keep a usable quote when a forced refresh would exceed the limit.
					$rate_limit = new SST_Rate_Limit();
					if ( $rate_limit->limit_reached() ) {
						$force_tax_lookup = 'no';
					}
				}
			}

			if ( 'yes' === $force_tax_lookup || false === $saved_package ) {
				$saved_package = $this->compress_package_data(
					$this->do_package_lookup( $package, $key )
				);

				if ( $saved_package && ( $data_mover || ! empty( $saved_package['response'] ) ) ) {
					$this->save_package( $hash, $saved_package );
				}
			} else {
				SST_Logger::debug( __( 'Tax lookup skipped: Package already saved.', 'simple-sales-tax' ), $this->lookup_log_context( $saved_package ) );
			}

			if ( $saved_package ) {
				$packages[] = $saved_package;
			}
		}

		if ( apply_filters( 'wootax_save_packages_for_capture', true, $this ) ) {
			$this->set_packages( $packages );
		}

		return $packages;
	}

	/**
	 * Perform a tax lookup for a shipping package.
	 *
	 * @param array $package Package to perform tax lookup for.
	 * @param mixed $key     Package key.
	 *
	 * @return array Updated package.
	 */
	protected function do_package_lookup( $package, $key = null ) {
		// Skip lookup if real-time tax calculation is disabled. [Data Import Mode]
		if ( 'data_mover' === sst_integration_mode() ) {
			SST_Logger::add( __( 'Real-time tax calculation is disabled. Skipping lookup.', 'simple-sales-tax' ) );
			return $package;
		}

		// Check rate limit.
		$rate_limit = new SST_Rate_Limit();
		if ( $rate_limit->limit_reached() ) {
			$rate_limit->log_limit_reached();
			return $package;
		}

		// If V3
		if ( 'v3' === sst_get_api_version() ) {
			$package = $this->do_v3_package_lookup( $package, $key, $rate_limit );
			return $package;
		}

		// Can remove below when all integration will use v3 only
		try {
			$rate_limit->increment_count();

			$package['response'] = TaxCloud()->Lookup( $package['request'] );

			if ( ! is_array( $package['response'] ) || empty( $package['response'] ) ) {
				throw new UnexpectedValueException(
					__( 'TaxCloud returned an invalid lookup response.', 'simple-sales-tax' )
				);
			}

			$package['cart_id']  = key( $package['response'] );

			SST_Logger::debug( __( 'Tax lookup response:', 'simple-sales-tax' ), $this->lookup_log_context( $package ) );
		} catch ( Throwable $ex ) {
			$detail              = $this->safe_api_detail( $ex->getMessage() );
			$package['response'] = new WP_Error( 'lookup_error', $detail );
			SST_Logger::debug( __( 'Tax lookup failed. Exception:', 'simple-sales-tax' ), array( 'exception' => get_class( $ex ), 'message' => $detail ) );
		}

		return $package;
	}

	/**
	 * Perform a V3 tax lookup for a shipping package.
	 *
	 * @param array          $package    Package to perform tax lookup for.
	 * @param mixed          $key        Package key.
	 * @param SST_Rate_Limit $rate_limit Rate limit object.
	 *
	 * @return array Updated package.
	 * @since 8.4.7
	 */
	protected function do_v3_package_lookup( $package, $key, $rate_limit ) {
		$carts_api = new TaxCloud_V3\Carts();

		try {
			$request = $this->get_v3_lookup_for_package( $package, $key );
			// Failed lookup attempts consume the limit just like V1 requests.
			$rate_limit->increment_count();
			$response = $carts_api->calculate_tax( $request );

			if ( is_wp_error( $response ) ) {
				throw new Exception( $response->get_error_message() );
			}

			if ( ! is_array( $response ) || empty( $response ) ) {
				throw new UnexpectedValueException(
					__( 'TaxCloud returned an invalid lookup response.', 'simple-sales-tax' )
				);
			}

			$package['response'] = $this->prepare_v3_response( $response, $request );
			$package['cart_id']  = key( $package['response'] );

			SST_Logger::debug( __( 'TaxCloud V3 lookup response:', 'simple-sales-tax' ), $this->lookup_log_context( $package ) );
		} catch ( Throwable $ex ) {
			$detail              = $this->safe_api_detail( $ex->getMessage() );
			$package['response'] = new WP_Error( 'lookup_error', $detail );
			SST_Logger::debug( __( 'TaxCloud V3 lookup failed. Exception:', 'simple-sales-tax' ), array( 'exception' => get_class( $ex ), 'message' => $detail ) );
		}

		return $package;
	}

	/**
	 * Generate a Lookup request for a given package.
	 *
	 * @param array $package Package to construct Lookup request for.
	 *
	 * @return TaxCloud\Request\Lookup|array
	 * @since 5.0
	 */
	protected function get_lookup_for_package( &$package ) {
		$cart_items = array();
		$based_on   = SST_Settings::get( 'tax_based_on' );
		// V3: Data Mover Mode.
		$data_mover = SST_Settings::get( 'data_mover', false );
		$v3_data    = array();

		/* Add products */
		foreach ( $package['contents'] as $cart_id => $item ) {
			$line_total       = $item['line_total'];
			$discounted_price = $data_mover && $item['quantity'] <= 0
				? 0.0
				: round( $line_total / $item['quantity'], wc_get_price_decimals() );

			/* Set quantity and price according to 'Tax Based On' setting. */
			if ( 'line-subtotal' === $based_on ) {
				$quantity = 1;
				$price    = $line_total;
			} else {
				$quantity = $item['quantity'];
				$price    = $discounted_price;
			}

			/* Give devs a chance to change the taxable product price. */
			$price = apply_filters( 'wootax_product_price', $price, $item['data'], $item );

			$tic = SST_Product::get_tic( $item['product_id'], $item['variation_id'] );

			$cart_items[]     = new TaxCloud\CartItem(
				count( $cart_items ),
				$item['variation_id'] ? $item['variation_id'] : $item['product_id'],
				$tic,
				$price,
				$quantity
			);

			// V3: Data Mover Mode.
			if ( $data_mover ) {
				// Calculate tax rate
				$line_tax = isset( $item['line_tax'] ) ? (float) $item['line_tax'] : 0.0;
				$taxable_amount = $price * $quantity;
				$tax_rate = ( $taxable_amount > 0 ) ? ( $line_tax / $taxable_amount ) : 0.0;

				$v3_data = new TaxCloud_V3\Model\CartItem( array(
					'index' => count( $cart_items ) - 1,
					'itemId' => $item['variation_id'] ? $item['variation_id'] : $item['product_id'],
					'price' => $price,
					'quantity' => $quantity,
					'tax' => array(
						'amount' => round( $line_tax, 2 ),
						'rate' => $tax_rate,
					),
					'tic' => $tic,
				) );
			}

			$package['map'][] = array(
				'type'    => 'line_item',
				'id'      => $item['data']->get_id(),
				'cart_id' => isset( $item['shipping_item_key'] ) ? $item['shipping_item_key'] : $item['key'],
				'v3_data' => $v3_data
			);
		}

		/* Add fees */
		foreach ( $package['fees'] as $cart_id => $fee ) {
			$cart_items[]     = new TaxCloud\CartItem(
				count( $cart_items ),
				$fee->id,
				apply_filters( 'wootax_fee_tic', SST_DEFAULT_FEE_TIC, $fee ),
				apply_filters( 'wootax_fee_price', $fee->amount, $fee ),
				1
			);

			// V3: Data Mover Mode.
			if ( $data_mover ) {
				$fee_tax = isset( $fee->tax ) ? (float) $fee->tax : 0.0;
				$fee_price = (float) apply_filters( 'wootax_fee_price', $fee->amount, $fee );

				$v3_data = new TaxCloud_V3\Model\CartItem( array(
					'index' => count( $cart_items ) - 1,
					'itemId' => $fee->id,
					'price' => $fee_price,
					'quantity' => 1,
					'tax' => array(
						'amount' => round( $fee_tax, 2 ),
						'rate' => $fee_price > 0 ? $fee_tax / $fee_price : 0.0,
					),
					'tic' => apply_filters( 'wootax_fee_tic', SST_DEFAULT_FEE_TIC, $fee ),
				) );
			}

			$package['map'][] = array(
				'type'    => 'fee',
				'id'      => $fee->id,
				'cart_id' => $cart_id,
				'v3_data' => $v3_data
			);
		}

		/* Add shipping */
		$shipping_rate  = $package['shipping'];
		$local_delivery = false;

		if ( ! is_null( $shipping_rate ) ) {
			$local_delivery = SST_Shipping::is_local_delivery( $shipping_rate->method_id );

			$cart_items[]     = new TaxCloud\CartItem(
				count( $cart_items ),
				SST_SHIPPING_ITEM,
				sst_get_shipping_tic( $shipping_rate->method_id ),
				apply_filters( 'wootax_shipping_price', $shipping_rate->cost, $shipping_rate ),
				1
			);

			// V3: Data Mover Mode.
			if ( $data_mover ) {
				$shipping_price = (float) apply_filters( 'wootax_shipping_price', $shipping_rate->cost, $shipping_rate );
				$shipping_taxes = method_exists( $shipping_rate, 'get_taxes' ) ? $shipping_rate->get_taxes() : array();
				$shipping_tax   = is_array( $shipping_taxes ) ? (float) array_sum( $shipping_taxes ) : 0.0;

				$v3_data = new TaxCloud_V3\Model\CartItem( array(
					'index' => count( $cart_items ) - 1,
					'itemId' => SST_SHIPPING_ITEM,
					'price' => $shipping_price,
					'quantity' => 1,
					'tax' => array(
						'amount' => round( $shipping_tax, 2 ),
						'rate' => $shipping_price > 0 ? $shipping_tax / $shipping_price : 0.0,
					),
					'tic' => sst_get_shipping_tic( $shipping_rate->method_id ),
				) );
			}

			$package['map'][] = array(
				'type'    => 'shipping',
				'id'      => SST_SHIPPING_ITEM,
				'cart_id' => $shipping_rate->id,
				'v3_data' => $v3_data
			);
		}

		// TaxCloud's legacy Lookup can honor an explicitly supplied certificate ID
		// outside its covered states. Check the effective destination of each
		// package before sending that ID (including local pickup and virtual goods).
		if (
			$package['certificate'] instanceof TaxCloud\ExemptionCertificateBase
			&& ! SST_Certificates::certificate_covers_state(
				$package['certificate'],
				$package['destination']->getState(),
				$package['user']['ID']
			)
		) {
			SST_Logger::add(
				__( 'Exemption certificate does not cover this package destination. Calculating tax without it.', 'simple-sales-tax' ),
				array(
					'certificate_id' => $package['certificate']->getCertificateID(),
					'state'          => $package['destination']->getState(),
				)
			);
			$package['certificate'] = null;
		}

		/* Build Lookup */
		if ( $data_mover ) {
			/**
			 * V3: Data Mover Mode - Prepare request as array.
			 * @since 8.4.1
			 */
			$request = array(
				'customerId' => $package['user']['ID'],
				'cartItems' => $cart_items,
				'origin' => $package['origin'],
				'destination' => $package['destination'],
				'localDelivery' => $local_delivery,
				'certificate' => $package['certificate']
			);
		} else {
			$request = new TaxCloud\Request\Lookup(
				$this->api_id,
				$this->api_key,
				$package['user']['ID'],
				null,
				$cart_items,
				$package['origin'],
				$package['destination'],
				$local_delivery,
				$package['certificate']
			);
		}

		return $request;
	}

	/**
	 * Generate a V3 Lookup request for a given package.
	 *
	 * @param array $package Package to construct Lookup request for.
	 * @param mixed $key     Package key.
	 *
	 * @return array
	 * @since 8.4.7
	 */
	protected function get_v3_lookup_for_package( &$package, $key ) {
		// Apply the same destination-state restriction as the legacy lookup.
		// Admin orders store V3 exemption models; checkout uses SDK certificates.
		if ( null !== $package['certificate'] ) {
			$certificate = $package['certificate'];
			if ( ! $certificate instanceof \TaxCloud\ExemptionCertificateBase ) {
				$certificate_id = is_object( $certificate ) && method_exists( $certificate, 'getCertificateID' )
					? $certificate->getCertificateID()
					: ( is_array( $certificate ) ? ( $certificate['exemptionId'] ?? '' ) : '' );
				$certificate = new \TaxCloud\ExemptionCertificateBase( $certificate_id );
			}

			if ( ! SST_Certificates::certificate_covers_state( $certificate, $package['destination']->getState(), $package['user']['ID'] ) ) {
				SST_Logger::add( __( 'Exemption certificate does not cover this package destination. Calculating tax without it.', 'simple-sales-tax' ) );
				$package['certificate'] = null;
			}
		}

		$cart_id  = $this->get_package_order_id( $key, $package );
		$items    = array();
		$index    = 0;
		$based_on = SST_Settings::get( 'tax_based_on' );

		foreach ( $package['contents'] as $item ) {
			$line_total = $item['line_total'];
			$qty        = $item['quantity'];

			/* Mirror the tax_based_on logic from the v1 lookup path. */
			if ( 'line-subtotal' === $based_on ) {
				$price    = $line_total;
				$quantity = 1;
			} else {
				/* Guard against division-by-zero (PHP 8 throws DivisionByZeroError). */
				$price    = $qty > 0 ? round( $line_total / $qty, wc_get_price_decimals() ) : 0.0;
				$quantity = $qty;
			}

			$price = apply_filters( 'wootax_product_price', $price, $item['data'], $item );

			$items[] = array(
				'index'    => $index++,
				'itemId'   => (string) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] ),
				'price'    => (float) $price,
				'quantity' => (float) $quantity,
				'tic'      => (int) SST_Product::get_tic( $item['product_id'], $item['variation_id'] ),
			);
		}

		foreach ( $package['fees'] as $fee ) {
			$items[] = array(
				'index'    => $index++,
				'itemId'   => (string) $fee->id,
				'price'    => (float) apply_filters( 'wootax_fee_price', $fee->amount, $fee ),
				'quantity' => 1.0,
				'tic'      => (int) apply_filters( 'wootax_fee_tic', SST_DEFAULT_FEE_TIC, $fee ),
			);
		}

		$local_delivery = false;

		if ( ! is_null( $package['shipping'] ) ) {
			$local_delivery = SST_Shipping::is_local_delivery( $package['shipping']->method_id );

			$items[] = array(
				'index'    => $index++,
				'itemId'   => SST_SHIPPING_ITEM,
				'price'    => (float) apply_filters( 'wootax_shipping_price', $package['shipping']->cost, $package['shipping'] ),
				'quantity' => 1.0,
				'tic'      => (int) sst_get_shipping_tic( $package['shipping']->method_id ),
			);
		}

		$cart = array(
			'cartId'           => $cart_id,
			'customerId'       => 'customer-' . $package['user']['ID'],
			'currencyCode'     => get_woocommerce_currency(),
			'deliveredBySeller' => $local_delivery,
			'destination'      => array(
				'city'        => $package['destination']->getCity(),
				'countryCode' => method_exists( $package['destination'], 'getCountryCode' ) ? $package['destination']->getCountryCode() : 'US',
				'line1'       => $package['destination']->getAddress1(),
				'line2'       => $package['destination']->getAddress2(),
				'state'       => $package['destination']->getState(),
				'zip'         => method_exists( $package['destination'], 'getZip' ) ? $package['destination']->getZip() : $package['destination']->getZip5(),
			),
			'origin'           => array(
				'city'        => $package['origin']->getCity(),
				'countryCode' => method_exists( $package['origin'], 'getCountryCode' ) ? $package['origin']->getCountryCode() : 'US',
				'line1'       => $package['origin']->getAddress1(),
				'line2'       => $package['origin']->getAddress2(),
				'state'       => $package['origin']->getState(),
				'zip'         => method_exists( $package['origin'], 'getZip' ) ? $package['origin']->getZip() : $package['origin']->getZip5(),
			),
			'lineItems'        => $items,
		);

		if ( ! is_null( $package['certificate'] ) ) {
			$certificate    = $package['certificate'];
			$certificate_id = '';

			if ( is_object( $certificate ) && method_exists( $certificate, 'getCertificateID' ) ) {
				$certificate_id = $certificate->getCertificateID();
			} elseif ( is_object( $certificate ) && method_exists( $certificate, 'getCertificateId' ) ) {
				$certificate_id = $certificate->getCertificateId();
			} elseif ( is_array( $certificate ) && ! empty( $certificate['exemptionId'] ) ) {
				$certificate_id = $certificate['exemptionId'];
			}

			if ( empty( $certificate_id ) && is_object( $certificate ) && method_exists( $certificate, 'getDetail' ) ) {
				try {
					$user_id = isset( $package['user']['ID'] ) ? $package['user']['ID'] : 0;
					$certificate_id = SST_Certificates::add_certificate_object( $certificate, $user_id );

					if ( empty( $certificate_id ) ) {
						throw new UnexpectedValueException( __( 'TaxCloud did not return an exemption certificate ID.', 'simple-sales-tax' ) );
					}

					// The legacy SDK has no ID setter. Rebuild it with the registered
					// ID before saving so subsequent lookups reuse the same certificate.
					$certificate_data = $certificate->jsonSerialize();
					$certificate_data['CertificateID'] = $certificate_id;
					$certificate = \TaxCloud\ExemptionCertificate::fromArray( $certificate_data );
					$package['certificate'] = $certificate;

					if ( ! empty( $certificate_id ) && is_a( $this, 'SST_Order' ) ) {
						$this->set_single_purchase_certificate( $certificate );
						$this->save();
					}
				} catch ( Exception $ex ) {
					SST_Logger::add( 'Failed to register single-purchase certificate in V3: ' . $this->safe_api_detail( $ex->getMessage() ) );
					throw $ex;
				}
			}

			if ( ! empty( $certificate_id ) ) {
				$cart['exemption'] = array(
					'exemptionId' => $certificate_id,
				);
			} else {
				SST_Logger::add( 'Skipping V3 exemption payload because certificate ID is empty.' );
			}
		}

		return array(
			'items' => array( $cart ),
		);
	}

	/**
	 * Prepare V3 response for use by calculate_taxes.
	 *
	 * @param array $response V3 API response.
	 * @param array $request  Original V3 lookup request.
	 *
	 * @return array
	 * @throws UnexpectedValueException If the response omits or changes the requested cart/lines.
	 * @since 8.4.7
	 */
	protected function prepare_v3_response( $response, $request ) {
		$invalid_response = __( 'TaxCloud returned an invalid lookup response.', 'simple-sales-tax' );
		$expected_cart    = $request['items'][0];

		// A package lookup submits one cart. Never accept an empty, unrelated,
		// or partial successful response as a zero-tax quote.
		if ( ! isset( $response['items'] ) || ! is_array( $response['items'] ) || 1 !== count( $response['items'] ) ) {
			throw new UnexpectedValueException( $invalid_response ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$cart = reset( $response['items'] );
		if ( ! is_array( $cart ) || ( $cart['cartId'] ?? null ) !== $expected_cart['cartId']
			|| ! isset( $cart['lineItems'] ) || ! is_array( $cart['lineItems'] )
			|| count( $cart['lineItems'] ) !== count( $expected_cart['lineItems'] ) ) {
			throw new UnexpectedValueException( $invalid_response ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$expected_indices = array_fill_keys( array_column( $expected_cart['lineItems'], 'index' ), true );
		$tax_amounts      = array();
		foreach ( $cart['lineItems'] as $item ) {
			$index  = is_array( $item ) ? ( $item['index'] ?? null ) : null;
			$amount = is_array( $item ) ? ( $item['tax']['amount'] ?? null ) : null;
			if ( ! ( is_int( $index ) || ( is_string( $index ) && ctype_digit( $index ) ) )
				|| ! isset( $expected_indices[ $index ] ) || array_key_exists( $index, $tax_amounts )
				|| ! is_numeric( $amount ) || ! is_finite( (float) $amount ) ) {
				throw new UnexpectedValueException( $invalid_response ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			$tax_amounts[ $index ] = $amount;
		}

		return array( $cart['cartId'] => $tax_amounts );
	}

	/**
	 * Get a unique ID for a package for use as a CartID in TaxCloud.
	 *
	 * Note: SST_Order overrides this method to return '{order_id}_{key}'
	 * instead of an MD5 hash of the package contents and destination.
	 * The cart-side lookup uses this MD5-based version, whereas the order-side
	 * capture uses the override. This works properly because $package['cart_id']
	 * is preserved through compress_package_data.
	 *
	 * @param mixed $key     Package key.
	 * @param array $package Package data.
	 * @return string ID.
	 * @since 8.4.7
	 */
	protected function get_package_order_id( $key, $package ) {
		$certificate_id = '';
		if ( isset( $package['certificate'] ) && is_object( $package['certificate'] ) && method_exists( $package['certificate'], 'getCertificateID' ) ) {
			$certificate_id = $package['certificate']->getCertificateID();

			if ( empty( $certificate_id ) && method_exists( $package['certificate'], 'getDetail' ) ) {
				$certificate_id = md5( wp_json_encode( $package['certificate']->getDetail() ) );
			}
		} else if ( isset( $package['certificate_id'] ) ) {
			$certificate_id = $package['certificate_id'];
		}

		$session_customer_id = '';
		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) {
			$session_customer_id = WC()->session->get_customer_id();
		}

		return md5(
			serialize( $package['contents'] ) .
			serialize( $package['destination'] ) .
			serialize( $key ) .
			serialize( isset( $package['user']['ID'] ) ? $package['user']['ID'] : 0 ) .
			serialize( $certificate_id ) .
			serialize( $session_customer_id )
		);
	}

	/**
	 * Split package into one or more subpackages, one for each product
	 * origin address.
	 *
	 * @todo This method is doing too much and should be split into smaller methods.
	 *
	 * @param array $package Package.
	 *
	 * @return array Subpackages (empty on error).
	 * @since 5.0
	 */
	protected function split_package( $package ) {
		$shipping_reference = $package['sst_shipping_ref'] ?? '';
		if ( SST_Shipping_Destination::is_reference( $shipping_reference )
			&& $shipping_reference !== SST_Shipping_Destination::reference( $package['destination'] )
		) {
			// A package filter replaced the destination with an address of unknown provenance.
			$shipping_reference = '';
			unset( $package['sst_shipping_ref'] );
		}
		$packages = array();

		// Convert destination address to Address object.
		try {
			if ( 'v3' === sst_get_api_version() ) {
				$destination = new \TaxCloud_V3\Model\Address(
					array(
						'city'        => $package['destination']['city'],
						'countryCode' => isset( $package['destination']['country'] ) ? $package['destination']['country'] : 'US',
						'line1'       => isset( $package['destination']['address_1'] ) ? $package['destination']['address_1'] : $package['destination']['address'],
						'line2'       => isset( $package['destination']['address_2'] ) ? $package['destination']['address_2'] : '',
						'state'       => $package['destination']['state'],
						'zip'         => $package['destination']['postcode'],
					)
				);
			} else {
				$destination = new TaxCloud\Address(
					isset( $package['destination']['address_1'] ) ? $package['destination']['address_1'] : $package['destination']['address'],
					isset( $package['destination']['address_2'] ) ? $package['destination']['address_2'] : '',
					$package['destination']['city'],
					$package['destination']['state'],
					substr( $package['destination']['postcode'], 0, 5 ),
					substr( preg_replace( '/[^0-9]/', '', $package['destination']['postcode'] ), 5, 4 ) ?: null
				);
			}
			SST_Logger::add( __( 'Shipping destination verifying', 'simple-sales-tax' ), $destination );
			// TODO: substr sometimes include trailing dash, e.g. 12345-
			$package['destination'] = SST_Addresses::verify_address( $destination, $outcome );
			$this->handle_address_verification( $outcome );
		} catch ( Exception $ex ) {
			if ( empty( $package['destination']['postcode'] ) ) {
				$this->handle_address_verification( array(
					'input_hash' => md5( wp_json_encode( $package['destination'] ) ),
					'status'     => 'skipped',
					'reason'     => 'missing_street_or_zip',
					'changes'    => array(),
				) );
			}
			SST_Logger::add( __( 'Shipping destination is not a verified address.', 'simple-sales-tax' ), $this->safe_api_detail( $ex->getMessage() ) );
			return array();
		}

		// Preserve packages with an explicit origin and shipping charges with
		// no product lines. Numeric keys keep packages with the same origin
		// distinct when the caller merges the results.
		if ( ( isset( $package['origin'] ) && $package['origin'] instanceof SST_Origin_Address )
			|| ( empty( $package['contents'] ) && ! empty( $package['shipping'] ) )
		) {
			return array( $this->format_package( $package ) );
		}

		// Split package into subpackages.
		foreach ( $package['contents'] as $cart_key => $item ) {
			$origin = $this->get_origin_for_product( $item, $package['destination'] );

			if ( ! $origin ) {
				$this->handle_error(
					sprintf(
						/* translators: WooCommerce product ID. */
						__( 'Failed to calculate sales tax: no origin address for product %d.', 'simple-sales-tax' ),
						$item['product_id']
					)
				);

				return array();
			}

			$origin_id = $origin->getID();

			// Create subpackage for origin if need be and associate any
			// shipping charges with the first subpackage.
			if ( ! array_key_exists( $origin_id, $packages ) ) {
				$subpackage = array(
					'origin'      => $origin,
					'destination' => $package['destination'],
					// Keep the order customer when an admin or background job recalculates tax.
					'user'        => $package['user'] ?? null,
				);

				if ( '' !== $shipping_reference ) {
					$subpackage['sst_shipping_ref'] = $shipping_reference;
				}
				if ( ! empty( $package['sst_uses_billing'] ) ) {
					$subpackage['sst_uses_billing'] = true;
				}

				if ( isset( $package['shipping'] ) ) {
					$subpackage['shipping'] = $package['shipping'];
					unset( $package['shipping'] );
				}

				$packages[ $origin_id ] = $this->format_package( $subpackage );
			}

			// Add item to package.
			$packages[ $origin_id ]['contents'][ $cart_key ] = $item;
		}

		return array_values( $packages );
	}

	/** Handle verification separately from tax errors; order calculations never block. */
	protected function handle_address_verification( $outcome ) {}

	/**
	 * Formats a SST cart package, ensuring that all required fields are set
	 * and have the correct type.
	 *
	 * @param array $package Cart package.
	 *
	 * @return array
	 */
	protected function format_package( $package ) {
		if ( ! isset( $package['origin'] ) ) {
			$package['origin'] = SST_Addresses::get_default_address();
		} elseif ( ! ( $package['origin'] instanceof SST_Origin_Address ) ) {
			SST_Logger::add(
				__( 'Origin address for shipping package is invalid. Using default origin address from TaxCloud for WooCommerce settings.', 'simple-sales-tax' )
			);
			$package['origin'] = SST_Addresses::get_default_address();
		}

		$package['origin'] = SST_Addresses::to_address( $package['origin'] );

		if ( ! isset( $package['certificate'] ) ) {
			$package['certificate'] = $this->get_certificate();
		}

		if ( ! isset( $package['user'] ) ) {
			$package['user'] = array( 'ID' => get_current_user_id() );
		}

		return sst_create_package( $package );
	}

	/**
	 * Get the hash of a shipping package.
	 *
	 * @param array $package WooCommerce cart shipping package.
	 *
	 * @return string
	 * @since 5.0
	 */
	private function get_package_hash( $package ) {
		$package  = $this->compress_package_data( $package );
		$version  = WC_Cache_Helper::get_transient_version( 'shipping' );
		$md5_hash = md5( wp_json_encode( $package ) . $version );

		return "sst_pack_{$md5_hash}";
	}

	/**
	 * Get the origin address to use for a given product.
	 *
	 * By default, we use the following procedure to determine the address
	 * to use:
	 *
	 *  1) If there is only one shipment origin for the product, use it.
	 *  2) If there are multiple shipment origins, use one in the customer's state.
	 *  3) If there are no origins in the customers state, use the first  origin.
	 *
	 * @param array  $item        Associative array with details about product.
	 * @param object $destination Shipping destination address.
	 *
	 * @return SST_Origin_Address
	 * @since 5.0
	 */
	protected function get_origin_for_product( $item, $destination ) {
		$origins = SST_Product::get_origin_addresses( $item['sst_origin_product_id'] ?? $item['product_id'] );
		$origin  = null;

		if ( ! empty( $origins ) ) {
			$origin = current( $origins );

			foreach ( $origins as $candidate ) {
				if ( $candidate->getState() === $destination->getState() ) {
					$origin = $candidate;
					break;
				}
			}
		}

		return apply_filters( 'wootax_origin_address', $origin, $item, $destination );
	}

	/**
	 * Is the package origin address valid?
	 *
	 * @param array $package WooCommerce shipping package.
	 *
	 * @return bool
	 * @since 7.0.2
	 */
	protected function is_origin_valid( $package ) {
		$is_address_object = isset( $package['origin'] ) && (
			'v3' === sst_get_api_version()
				? SST_Addresses::is_address_object( $package['origin'] )
				: $package['origin'] instanceof TaxCloud\Address
		);

		// Debug: Check if valid origin
		SST_Logger::add(
			__(
				'Checking package origin address validity',
				'simple-sales-tax'
			),
			array(
				'isset'             => isset( $package['origin'] ),
				'type'              => isset( $package['origin'] ) && is_object( $package['origin'] ) ? get_class( $package['origin'] ) : null,
				'is_address_object' => $is_address_object,
			)
		);

		return $is_address_object;
	}

	/**
	 * Is the package destination address valid?
	 *
	 * @param array $package WooCommerce shipping package.
	 *
	 * @return bool
	 * @since 7.0.2
	 */
	protected function is_destination_valid( $package ) {
		return (
			isset( $package['destination'] ) &&
			SST_Addresses::is_valid( $package['destination'] )
		);
	}

	/**
	 * Can we perform a lookup for the given package?
	 *
	 * @param array $package WooCommerce shipping package.
	 *
	 * @return bool
	 * @since 7.0.2
	 */
	protected function should_do_lookup( $package ) {
		return true;
	}

	/**
	 * Checks whether a cart package has a valid destination for TaxCloud
	 * lookup requests.
	 *
	 * @param array $package Cart package.
	 *
	 * @return bool True if cart package destination is valid, else false.
	 * @since 6.2.2
	 */
	public function is_package_destination_valid( $package ) {
		$valid = true;

		if ( ! isset( $package['destination'], $package['destination']['country'] ) ) {
			$valid = false;
		} else {
			if ( 'US' !== $package['destination']['country'] ) {
				$valid = false;
			}
		}

		return apply_filters( 'sst_is_package_destination_valid', $valid, $package );
	}

	/**
	 * Prepares a cart package for saving to the session or the database.
	 * Strips out unnecessary data to reduce space usage.
	 *
	 * @todo Rewrite lookup code to use compressed data format so this is not necessary.
	 *
	 * @param array $package Package data.
	 *
	 * @return array Compressed package data.
	 */
	public function compress_package_data( $package ) {
		// V3: Data Mover Mode.
		$data_mover = SST_Settings::get( 'data_mover', false );
		if ( $data_mover ) {
			$package                = ( new TaxCloud_V3\Model\CompressedPackage( $package ) )->get_package();
			$package['api_version'] = 'v3';
			return $package;
		}

		$already_compressed = isset( $package['cart_items'] );

		if ( $already_compressed ) {
			return $package;
		}

		// Set new keys with compressed data.
		$package['api_version']         = sst_get_api_version();
		$package['customer_id']         = $package['user']['ID'];
		$package['cart_items']          = $this->get_package_cart_items( $package );
		$package['shipping_method']     = '';
		$package['shipping_cost']       = 0;
		$package['origin_address']      = '';
		$package['destination_address'] = '';
		$package['certificate_id']      = '';

		if ( ! empty( $package['shipping'] ) ) {
			$package['shipping_method'] = $package['shipping']->method_id;
			$package['shipping_cost']   = $package['shipping']->cost;
		}

		if ( isset( $package['origin'] ) && SST_Addresses::is_address_object( $package['origin'] ) ) {
			$package['origin_address'] = SST_Addresses::format(
				$package['origin']
			);
		}

		if ( isset( $package['destination'] ) && SST_Addresses::is_address_object( $package['destination'] ) ) {
			$package['destination_address'] = SST_Addresses::format(
				$package['destination']
			);
		}

		$certificate = $package['certificate'];

		if ( 'v3' !== sst_get_api_version() && $certificate instanceof \TaxCloud\ExemptionCertificate ) {
			$detail       = $certificate->getDetail();
			$detail_array = json_decode( wp_json_encode( $detail ), true );
			unset( $detail_array['CreatedDate'] );
			$package['certificate_id'] = md5( wp_json_encode( $detail_array ) );
		} elseif ( 'v3' !== sst_get_api_version() && $certificate instanceof \TaxCloud\ExemptionCertificateBase ) {
			$package['certificate_id'] = $certificate->getCertificateId();
		} elseif ( is_object( $certificate ) && method_exists( $certificate, 'getDetail' ) && empty( $certificate->getCertificateID() ) ) {
			// Single-purchase certificate without an ID. Use a stable hash of the certificate detail object as the ID.
			$detail       = $certificate->getDetail();
			$detail_array = json_decode( wp_json_encode( $detail ), true );
			unset( $detail_array['CreatedDate'] );
			$package['certificate_id'] = md5( wp_json_encode( $detail_array ) );
		} elseif ( is_object( $certificate ) && method_exists( $certificate, 'getCertificateId' ) ) {
			// Entity-based exemption certificate with ID
			$package['certificate_id'] = $certificate->getCertificateId();
		}

		// Remove keys not required to set tax amounts or capture/refund orders.
		$extra_keys = array(
			'contents',
			'fees',
			'shipping',
			'map',
			'user',
			'request',
			'origin',
			'destination',
			'certificate',
		);

		$package = array_diff_key( $package, array_flip( $extra_keys ) );

		return $package;
	}

	/**
	 * Get the cart items for a given package.
	 *
	 * @param array $package Package data.
	 *
	 * @return array Cart items.
	 * @since 7.0.0
	 */
	protected function get_package_cart_items( $package ) {
		$cart_items = array();

		if ( 'v3' !== sst_get_api_version() ) {
			foreach ( $package['request']->getCartItems() as $key => $item ) {
				$map_entry    = $package['map'][ $key ];
				$cart_items[] = array_merge(
					$map_entry,
					array(
						'qty'   => $item->getQty(),
						'tic'   => $item->getTIC(),
						'price' => $item->getPrice(),
					)
				);
			}

			return $cart_items;
		}

		$based_on   = SST_Settings::get( 'tax_based_on' );

		foreach ( $package['contents'] as $item ) {
			$line_total = $item['line_total'];
			$qty        = $item['quantity'];

			if ( 'line-subtotal' === $based_on ) {
				$price    = $line_total;
				$quantity = 1;
			} else {
				$price    = $qty > 0 ? round( $line_total / $qty, wc_get_price_decimals() ) : 0.0;
				$quantity = $qty;
			}

			$price   = apply_filters( 'wootax_product_price', $price, $item['data'], $item );
			$item_id = (string) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] );

			$cart_items[] = array(
				'index'   => count( $cart_items ),
				'type'    => 'line_item',
				'id'      => $item['data']->get_id(),
				'cart_id' => isset( $item['shipping_item_key'] ) ? $item['shipping_item_key'] : $item['key'],
				'itemId'  => $item_id,
				'qty'     => $quantity,
				'tic'     => (int) SST_Product::get_tic( $item['product_id'], $item['variation_id'] ),
				'price'   => (float) $price,
			);
		}

		foreach ( $package['fees'] as $cart_id => $fee ) {
			$cart_items[] = array(
				'index'   => count( $cart_items ),
				'type'    => 'fee',
				'id'      => $fee->id,
				'cart_id' => $cart_id,
				'itemId'  => (string) $fee->id,
				'qty'     => 1,
				'tic'     => (int) apply_filters( 'wootax_fee_tic', SST_DEFAULT_FEE_TIC, $fee ),
				'price'   => (float) apply_filters( 'wootax_fee_price', $fee->amount, $fee ),
			);
		}

		if ( ! empty( $package['shipping'] ) ) {
			$cart_items[] = array(
				'index'   => count( $cart_items ),
				'type'    => 'shipping',
				'id'      => SST_SHIPPING_ITEM,
				'cart_id' => $package['shipping']->id,
				'itemId'  => SST_SHIPPING_ITEM,
				'qty'     => 1,
				'tic'     => (int) sst_get_shipping_tic( $package['shipping']->method_id ),
				'price'   => (float) apply_filters( 'wootax_shipping_price', $package['shipping']->cost, $package['shipping'] ),
			);
		}

		return $cart_items;
	}

	/**
	 * Get saved packages for this cart.
	 *
	 * @return array
	 * @since 5.0
	 */
	abstract protected function get_packages();

	/**
	 * Set saved packages for this cart.
	 *
	 * @param array $packages Packages to save (default: array()).
	 *
	 * @since 5.0
	 */
	abstract protected function set_packages( $packages = array() );

	/**
	 * Get the base packages for the cart. The base packages are split by origin
	 * and otherwise processed to generate the packages sent to TaxCloud.
	 *
	 * The packages returned by this method must satisfy the following criteria.
	 *
	 * Completeness: The keys 'contents', 'user', 'shipping', and 'destination'
	 * must be defined.
	 *
	 * Inclusiveness: Every item in the cart must be included in exactly one
	 * package.
	 *
	 * @return array
	 * @since 5.5
	 */
	abstract protected function get_base_packages();

	/**
	 * Create shipping packages for this cart.
	 *
	 * Every package should have the following structure:
	 *
	 *  array(
	 *      'contents'      => array(
	 *          ...
	 *          array(
	 *              'variation_id' => 123,
	 *              'product_id'   => 456,
	 *              'quantity'     => 1,
	 *              'data'         => WC_Product,
	 *          )
	 *          ...
	 *      ),
	 *      'fees'          => array(
	 *          ...
	 *          object(
	 *              'id'     => 123,
	 *              'amount' => 2.50,
	 *          )
	 *          ...
	 *      ),
	 *      'shipping'      => array(
	 *          'method_id' => 'local_delivery',
	 *          'cost'      => 9.99,
	 *      ),
	 *      'map'           => array(
	 *          ...
	 *          array(
	 *              'type'    => 'cart'|'shipping'|'fee',
	 *              'id'      => 456,
	 *              'cart_id' => 'abc',
	 *          )
	 *          ...
	 *      ),
	 *      'user'          => array(
	 *          'ID' => 1,
	 *      ),
	 *      'request'       => null,
	 *      'response'      => null,
	 *      'origin'        => object,
	 *      'destination'   => object,
	 *      'certificate'   => object|null
	 *  )
	 *
	 * @return array
	 * @since 5.0
	 */
	abstract protected function create_packages();

	/**
	 * Gets a saved package by its package hash.
	 *
	 * @param string $hash Package hash.
	 *
	 * @return array|bool The saved package with the given hash, or false if no such package exists.
	 */
	abstract protected function get_saved_package( $hash );

	/**
	 * Saves a package.
	 *
	 * @param string $hash    Package hash.
	 * @param array  $package Package to save.
	 */
	abstract protected function save_package( $hash, $package );

	/**
	 * Reset sales tax totals.
	 *
	 * @since 5.0
	 */
	abstract protected function reset_taxes();

	/**
	 * Update sales tax totals.
	 *
	 * @since 5.0
	 */
	abstract protected function update_taxes();

	/**
	 * Set the tax for a product.
	 *
	 * @param mixed $id  Product ID.
	 * @param float $tax Sales tax for product.
	 *
	 * @since 5.0
	 */
	abstract protected function set_product_tax( $id, $tax );

	/**
	 * Set the tax for a shipping item.
	 *
	 * @param mixed $id  Item ID.
	 * @param float $tax Sales tax for item.
	 *
	 * @since 5.0
	 */
	abstract protected function set_shipping_tax( $id, $tax );

	/**
	 * Set the tax for a fee.
	 *
	 * @param mixed $id  Fee ID.
	 * @param float $tax Sales tax for fee.
	 *
	 * @since 5.0
	 */
	abstract protected function set_fee_tax( $id, $tax );

	/**
	 * Get the exemption certificate for the customer.
	 *
	 * @return object|null
	 * @since 7.0.0
	 */
	abstract public function get_certificate();

	/**
	 * Handle an error by logging it or displaying it to the user.
	 *
	 * @param string $message Message describing the error.
	 *
	 * @since 5.0
	 */
	abstract protected function handle_error( $message );

	/**
	 * Calculates the Colorado excise tax for a given set of items and destination state.
	 *
	 * @param array  $items List of cart/order items.
	 * @param string $state Destination state code.
	 * @return float Calculated excise tax.
	 */
	protected function calculate_excise_tax( $items, $state ) {
		$is_colorado_order = 'CO' === strtoupper( $state );

		if ( ! $is_colorado_order || current_time( 'Ymd' ) < 20250401 ) {
			return 0;
		}

		$user_id = $this instanceof SST_Order ? $this->get_customer_id() : get_current_user_id();
		$user    = $user_id ? get_user_by( 'id', $user_id ) : false;
		if ( $user && array_intersect( (array) $user->roles, (array) SST_Settings::get( 'excise_exempt_roles', array() ) ) ) {
			return 0;
		}

		$certificate = $this->get_certificate();
		if ( $certificate instanceof \TaxCloud_V3\Model\Exemption ) {
			$certificate = new \TaxCloud\ExemptionCertificateBase( $certificate->getCertificateID() );
		}
		if ( SST_Certificates::certificate_covers_state( $certificate, $state, $user_id ) ) {
			return 0;
		}

		$excise_tax                = 0;
		$has_gun_or_ammo_tic_item  = false;

		foreach ( $items as $item ) {
			$product_id   = $item['product_id'] ?? 0;
			$variation_id = $item['variation_id'] ?? 0;

			if ( ! $product_id ) {
				continue;
			}

			$tic = SST_Product::get_tic( $product_id, $variation_id );

			if ( SST_Product::is_gun_or_ammo_tic( $tic ) ) {
				$has_gun_or_ammo_tic_item = true;
				$line_total               = $item['line_total'] ?? 0;
				$excise_tax              += $line_total * 0.065;
			}
		}

		if ( ! $has_gun_or_ammo_tic_item ) {
			return 0;
		}

		return $excise_tax;
	}

}
