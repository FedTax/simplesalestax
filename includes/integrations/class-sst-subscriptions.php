<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Subscriptions.
 *
 * Enables WooCommerce Subscriptions support.
 *
 * @author  Simple Sales Tax
 * @package SST
 * @since   5.0
 */
class SST_Subscriptions {

	/** @var array Original orders for active renewal filters. */
	private $original_renewal_orders = array();

	/**
	 * Renewal order IDs whose creation-time TaxCloud calculation has run in this request.
	 *
	 * @var array<int, bool>
	 */
	private $recalculated_renewals = array();

	/**
	 * Re-entrancy guard for renewal tax recalculation keyed by order ID.
	 *
	 * @var array<int, bool>
	 */
	private $recalculating_renewals = array();

	/**
	 * Constructor.
	 *
	 * @since 5.0
	 */
	public function __construct() {
		add_filter( 'wootax_add_fees', array( $this, 'exclude_fees' ) );
		add_filter( 'wootax_cart_packages_before_split', array( $this, 'add_package_for_no_ship_subs' ), 10, 2 );
		add_filter( 'wootax_order_packages_before_split', array( $this, 'add_order_package_for_no_ship_subs' ), 10, 2 );
		add_filter( 'wootax_product_tic', array( $this, 'set_signup_fee_tic' ), 10, 3 );
		add_filter( 'woocommerce_calculated_total', array( $this, 'save_shipping_taxes' ), 1200, 2 );
		add_action( 'woocommerce_cart_updated', array( $this, 'restore_shipping_taxes' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'destroy_session' ) );
		add_filter( 'wc_subscriptions_subscription_data', array( $this, 'exclude_address_verification_meta' ) );
		add_filter( 'wc_subscriptions_parent_data', array( $this, 'exclude_address_verification_meta' ) );
		add_filter( 'wc_subscriptions_renewal_order_data', array( $this, 'exclude_address_verification_meta' ) );
		add_filter( 'wc_subscriptions_resubscribe_order_data', array( $this, 'exclude_address_verification_meta' ) );
		add_filter( 'wcs_renewal_order_created', array( $this, 'remember_renewal_order' ), PHP_INT_MIN );
		add_filter( 'wcs_renewal_order_created', array( $this, 'recalc_taxes_for_renewal' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'recalc_taxes_after_renewal_totals' ), 20, 2 );
		add_action( 'woocommerce_scheduled_subscription_payment', array( $this, 'ensure_renewal_taxes_before_payment' ), 9, 1 );
		add_filter( 'wootax_save_packages_for_capture', array( $this, 'should_save_packages_for_capture' ), 10, 2 );
		add_filter( 'woocommerce_subscriptions_calculated_total', array( $this, 'filter_calculated_total' ) );
	}

	/**
	 * Exclude fees from tax lookups when subscription there is no subscription
	 * sign up fee and all subscriptions qualify for a free trial.
	 *
	 * @param bool $add_fees Whether to include fees in the tax lookup.
	 *
	 * @return bool
	 * @since 5.0
	 */
	public function exclude_fees( $add_fees ) {
		if ( ! did_action( 'woocommerce_calculate_totals' ) ) {
			return $add_fees; /* In backend; TODO: better way to handle? */
		} else {
			$calc_type           = WC_Subscriptions_Cart::get_calculation_type();
			$sign_up_fee         = WC_Subscriptions_Cart::get_cart_subscription_sign_up_fee();
			$all_have_free_trial = WC_Subscriptions_Cart::all_cart_items_have_free_trial();

			if ( 'recurring_total' !== $calc_type && 0 === (int) $sign_up_fee && $all_have_free_trial ) {
				return false;
			}
		}

		return $add_fees;
	}

	/**
	 * Keep verification results and TaxCloud reporting state on the original order.
	 *
	 * @param array $data Order data WooCommerce Subscriptions is about to copy.
	 * @return array Data without the original order's verification and quote metadata.
	 */
	public function exclude_address_verification_meta( $data ) {
		unset(
			$data['_sst_shipping_address_verification'],
			$data['_sst_shipping_address_verification_notes'],
			$data['_wootax_renewal_quote_hash'],
			$data['_wootax_renewal_capture_hash'],
			$data['_wootax_shipping_reference'],
			$data['_wootax_shipping_review'],
			$data['_wootax_shipping_review_noted'],
			$data['_wootax_packages'],
			$data['_wootax_status'],
			$data['_wootax_data_import_upload']
		);
		return $data;
	}

	/**
	 * Keep the same fallback as wcs_create_renewal_order() in case another
	 * callback omits its return before our late tax calculation.
	 */
	public function remember_renewal_order( $renewal_order ) {
		$this->original_renewal_orders[] = array(
			'order' => $renewal_order,
			'depth' => $this->original_renewal_orders ? $this->renewal_filter_depth() : 0,
		);
		return $renewal_order;
	}

	/**
	 * Only nested renewals need a depth check. A caught exception can leave
	 * WordPress's hook stack unbalanced, so use the PHP call depth.
	 */
	private function renewal_filter_depth() {
		if ( ! function_exists( 'debug_backtrace' ) ) {
			// Hosts can disable debug_backtrace(). Count frames without throwing or logging.
			return count( ( new Exception() )->getTrace() );
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace, QITStandard.PHP.DebugCode.DebugFunctionFound -- Count frames without collecting order data.
		return count( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) );
	}

	/**
	 * This function is executed when a new renewal order is created. It
	 * recalculates the sales tax for the order to account for the fact
	 * that the customer address (and tax rates) may have changed.
	 *
	 * @param mixed               $renewal_order The filtered renewal order.
	 * @param WC_Subscription|int $subscription  The subscription associated with the renewal order.
	 *
	 * @return mixed Renewal order, or the filter value if no order was supplied.
	 * @since 5.0
	 */
	public function recalc_taxes_for_renewal( $renewal_order, $subscription ) {
		$original = array_pop( $this->original_renewal_orders );
		if ( $this->original_renewal_orders ) {
			// Discard nested renewals that threw before the final tax calculation.
			$depth = $this->renewal_filter_depth();
			while ( $original['depth'] > $depth ) {
				$original = array_pop( $this->original_renewal_orders );
			}
		}

		if ( ! $renewal_order instanceof WC_Order ) {
			if ( ! $original || ! $original['order'] instanceof WC_Order ) {
				return $renewal_order;
			}
			$renewal_order = $original['order'];
		}

		$order = new SST_Order( $renewal_order, true );

		/* Reset status to ensure Lookup isn't blocked */
		$order->update_meta( 'status', 'pending' );

		$order_id = (int) $order->get_id();
		$this->recalculated_renewals[ $order_id ] = true;

		$this->recalculate_renewal_order( $renewal_order, $subscription );

		return $renewal_order;
	}

	/**
	 * Re-quote TaxCloud taxes if another plugin calls calculate_totals( true ) on an
	 * unpaid pending renewal order after renewal creation, which otherwise wipes SST
	 * taxes via WooCommerce's native tax tables.
	 *
	 * @param bool     $and_taxes Whether WooCommerce recalculated taxes.
	 * @param WC_Order $order     Order object.
	 */
	public function recalc_taxes_after_renewal_totals( $and_taxes, $order ) {
		if ( ! $and_taxes || ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}

		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
			return;
		}

		if ( ! function_exists( 'wcs_order_contains_renewal' ) || ! wcs_order_contains_renewal( $order ) ) {
			return;
		}

		if ( method_exists( $order, 'get_created_via' ) && in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return;
		}

		// Storefront / Blocks checkout (including WCS_Cart_Renewal reusing an existing
		// renewal order) and REST API orders are handled by SST_Checkout / SST_Order_Controller.
		if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT ) {
			return;
		}

		if ( function_exists( 'WC' ) && WC() ) {
			if ( method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() ) {
				return;
			}

			if (
				method_exists( WC(), 'is_rest_api_request' )
				&& WC()->is_rest_api_request()
				&& method_exists( $order, 'get_created_via' )
				&& 'rest-api' === $order->get_created_via()
			) {
				return;
			}
		}

		$order_id = (int) $order->get_id();
		if ( ! empty( $this->recalculating_renewals[ $order_id ] ) ) {
			return;
		}

		// During wcs_renewal_order_created, let recalc_taxes_for_renewal() run once at
		// PHP_INT_MAX instead of quoting twice when an earlier discount plugin recalculates.
		if ( doing_filter( 'wcs_renewal_order_created' ) && empty( $this->recalculated_renewals[ $order_id ] ) ) {
			return;
		}

		if ( $this->is_renewal_order_locked( $order ) ) {
			return;
		}

		$sst_order = new SST_Order( $order, true );
		if ( 'pending' !== $sst_order->get_taxcloud_status() || $sst_order->has_valid_renewal_quote() ) {
			return;
		}

		$this->recalculate_renewal_order( $order, null );
	}

	/**
	 * Verify right before WCS dispatches scheduled gateway payment (priority 10)
	 * that the unpaid renewal still has a TaxCloud quote matching its current items.
	 *
	 * Catches custom plugins that discount or mutate the renewal order between
	 * prepare_renewal() (priority 1) and gateway payment (priority 10), even if
	 * they pass $and_taxes = false or save items without calling calculate_totals().
	 *
	 * @param int|WC_Subscription $subscription_id Subscription ID or object.
	 */
	public function ensure_renewal_taxes_before_payment( $subscription_id ) {
		if ( ! is_object( $subscription_id ) && ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}

		$subscription = is_object( $subscription_id ) ? $subscription_id : wcs_get_subscription( $subscription_id );
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_last_order' ) ) {
			return;
		}

		if (
			( method_exists( $subscription, 'is_manual' ) && $subscription->is_manual() )
			|| (
				function_exists( 'wcs_get_subscription_ended_statuses' )
				&& method_exists( $subscription, 'has_status' )
				&& $subscription->has_status( wcs_get_subscription_ended_statuses() )
			)
		) {
			return;
		}

		$renewal_order = $subscription->get_last_order( 'all', 'renewal' );
		if ( ! $renewal_order instanceof WC_Order ) {
			return;
		}

		if ( method_exists( $renewal_order, 'has_status' ) ) {
			if ( ! $renewal_order->has_status( array( 'pending', 'failed' ) ) ) {
				return;
			}
		} elseif ( method_exists( $renewal_order, 'needs_payment' ) && ! $renewal_order->needs_payment() ) {
			return;
		}

		if ( $this->is_renewal_order_locked( $renewal_order ) ) {
			return;
		}

		$sst_order = new SST_Order( $renewal_order, true );
		if ( 'pending' !== $sst_order->get_taxcloud_status() || $sst_order->has_valid_renewal_quote() ) {
			return;
		}

		$this->recalculate_renewal_order( $renewal_order, $subscription );
	}

	/**
	 * Whether a renewal order is already paid, refunded, or inactive and must not be re-quoted.
	 *
	 * @param WC_Order $order Renewal order.
	 *
	 * @return bool
	 */
	private function is_renewal_order_locked( $order ) {
		return (
			( method_exists( $order, 'is_paid' ) && $order->is_paid() )
			|| ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() )
			|| ( method_exists( $order, 'get_refunds' ) && $order->get_refunds() )
			|| 0.0 < (float) $order->get_total_refunded()
			|| ( method_exists( $order, 'has_status' ) && $order->has_status( array( 'cancelled', 'refunded', 'trash', 'auto-draft', 'checkout-draft' ) ) )
		);
	}

	/**
	 * Recalculate renewal taxes with consistent failure handling across hooks.
	 *
	 * @param WC_Order             $renewal_order Renewal order to recalculate.
	 * @param WC_Subscription|null $subscription  Related subscription, if known.
	 *
	 * @throws Throwable Rethrows during scheduled payment, Health Check, or modal early renewal.
	 */
	private function recalculate_renewal_order( $renewal_order, $subscription = null ) {
		$order    = new SST_Order( $renewal_order, true );
		$order_id = (int) $order->get_id();

		if ( ! empty( $this->recalculating_renewals[ $order_id ] ) ) {
			return;
		}

		$this->recalculating_renewals[ $order_id ] = true;
		try {
			$order->calculate_renewal_totals();
		} catch ( Throwable $ex ) {
			SST_Logger::order_log( __( 'Failed to calculate sales tax for renewal order.', 'simple-sales-tax' ), $order->get_id(), $ex->getMessage() );

			if ( null === $subscription && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
				$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );
				$subscription  = is_array( $subscriptions ) ? reset( $subscriptions ) : null;
			}

			// Modal early renewal dispatches payment immediately without checking order status.
			if ( $this->is_early_renewal_modal_request( $subscription ) ) {
				if ( method_exists( $renewal_order, 'delete' ) ) {
					$renewal_order->delete( true );
				}
				if ( function_exists( 'wc_add_notice' ) ) {
					wc_add_notice( __( 'We could not confirm the sales tax for this renewal right now. Please try again later.', 'simple-sales-tax' ), 'error' );
				}
				if ( function_exists( 'wp_safe_redirect' ) && function_exists( 'remove_query_arg' ) ) {
					$redirect_url = remove_query_arg( array( 'process_early_renewal', 'subscription_id', 'wcs_nonce' ) );
					if ( wp_safe_redirect( $redirect_url ) ) {
						exit;
					}
				}
				throw $ex;
			}

			$renewal_order->update_status( 'on-hold', $ex->getMessage() );
			// Stop scheduled payment and WCS 9.5+ Health Check renewal dispatch,
			// including WC_Subscriptions_Manager::process_renewal()'s auto-completion of zero totals.
			if ( doing_action( 'woocommerce_scheduled_subscription_payment' ) || doing_action( 'wp_ajax_wcs_health_check_tool_call' ) ) {
				throw $ex;
			}
		} finally {
			unset( $this->recalculating_renewals[ $order_id ] );
		}
	}

	/**
	 * Whether WCS_Early_Renewal_Modal_Handler::process_early_renewal_request() is
	 * creating this renewal order during wp_loaded.
	 *
	 * @param mixed $subscription Subscription being renewed.
	 *
	 * @return bool
	 */
	private function is_early_renewal_modal_request( $subscription ) {
		// WCS_Early_Renewal_Modal_Handler verifies wcs_nonce before calling wcs_create_renewal_order().
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! doing_action( 'wp_loaded' ) || ! isset( $_GET['process_early_renewal'], $_GET['subscription_id'], $_GET['wcs_nonce'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$requested_id = abs( (int) wp_unslash( $_GET['subscription_id'] ) );
		return is_object( $subscription )
			&& method_exists( $subscription, 'get_id' )
			&& $requested_id > 0
			&& $requested_id === (int) $subscription->get_id();
	}

	/**
	 * Subscriptions will recalculate the shipping totals for the main cart
	 * after calculating the recurring totals. When this is done, the shipping
	 * taxes for the main cart will be reset. This function saves the
	 * computed shipping taxes before the recurring totals are calculated so
	 * they can be restored later.
	 *
	 * IMPORTANT: This hook needs to run after SST_Checkout::calculate_tax_totals().
	 *
	 * @param double  $total Current cart total.
	 * @param WC_Cart $cart  Cart object.
	 *
	 * @return double
	 * @since 5.0
	 */
	public function save_shipping_taxes( $total, $cart ) {
		$calc_type = WC_Subscriptions_Cart::get_calculation_type();

		if ( in_array( $calc_type, array( 'none', 'recurring_total' ), true ) ) {
			$saved_taxes = WC()->session->get( 'sst_saved_shipping_taxes', array() );

			$saved_taxes[ $calc_type ] = $cart->get_shipping_taxes();

			WC()->session->set( 'sst_saved_shipping_taxes', $saved_taxes );
		}

		return $total;
	}

	/**
	 * Restore shipping taxes after recurring order totals are updated.
	 *
	 * @since 5.0
	 */
	public function restore_shipping_taxes() {
		$calc_type = WC_Subscriptions_Cart::get_calculation_type();

		if ( in_array( $calc_type, array( 'none', 'recurring_total' ), true ) ) {
			$saved_taxes = WC()->session->get( 'sst_saved_shipping_taxes', array() );

			if ( array_key_exists( $calc_type, $saved_taxes ) ) {
				WC()->cart->set_shipping_taxes( $saved_taxes[ $calc_type ] );
			}
		}
	}

	/**
	 * Delete session data post-checkout.
	 *
	 * @since 5.0
	 */
	public function destroy_session() {
		WC()->session->set( 'sst_saved_shipping_taxes', array() );
	}

	/**
	 * When the cart calculation type is 'none,' Subscriptions removes all
	 * subscriptions with free trials from the cart packages. Similarly, when
	 * the calculation type is 'recurring_total,' it removes all subscriptions
	 * that have one time shipping. As a consequence, the fees for these subs
	 * (if any) will not be included in lookups. To avoid this, we hook
	 * wootax_cart_packages_before_split and add a special package containing
	 * all removed subs. Since all subs in this package do not ship, we use the
	 * customer billing address as the destination address.
	 *
	 * @param array   $packages SST packages for cart.
	 * @param WC_Cart $cart     WooCommerce cart object.
	 *
	 * @return array
	 * @since 5.0
	 */
	public function add_package_for_no_ship_subs( $packages, $cart ) {
		$contents  = array();
		$calc_type = WC_Subscriptions_Cart::get_calculation_type();

		if ( 'none' === $calc_type && WC_Subscriptions_Cart::cart_contains_free_trial() ) {
			foreach ( $cart->get_cart() as $key => $cart_item ) {
				if ( WC_Subscriptions_Product::get_trial_length( $cart_item['data'] ) > 0 ) {
					$contents[ $key ] = $cart_item;
				}
			}
		} elseif ( 'recurring_total' === $calc_type ) {
			foreach ( $cart->get_cart() as $key => $cart_item ) {
				if ( WC_Subscriptions_Product::needs_one_time_shipping( $cart_item['data'] ) ) {
					$contents[ $key ] = $cart_item;
				}
			}
		}

		if ( ! empty( $contents ) ) {   /* Add package */
			$packages[] = sst_create_package(
				array(
					'contents'    => $contents,
					'user'        => array(
						'ID' => get_current_user_id(),
					),
					'sst_shipping_ref' => SST_Shipping_Destination::INDEPENDENT,
					'sst_uses_billing'  => true,
					'destination' => array(
						'address'   => WC()->customer->get_billing_address(),
						'address_2' => WC()->customer->get_billing_address_2(),
						'city'      => WC()->customer->get_billing_city(),
						'state'     => WC()->customer->get_billing_state(),
						'postcode'  => WC()->customer->get_billing_postcode(),
					),
				)
			);
		}

		return $packages;
	}

	/**
	 * Same as add_package_for_no_ship_subs, but for when we're calculating the
	 * tax for an order from the Edit Order screen.
	 *
	 * @param array    $packages SST packages for order.
	 * @param WC_Order $order    WooCommerce order object.
	 *
	 * @return array
	 * @since 6.0.13
	 */
	public function add_order_package_for_no_ship_subs( $packages, $order ) {
		$contents = array();

		/** @var WC_Order_Item_Product $item */
		if ( ! wcs_order_contains_renewal( $order ) ) {
			foreach ( $order->get_items() as $item_id => $item ) {
				if ( WC_Subscriptions_Product::get_trial_length( $item->get_product() ) > 0 ) {
					$contents[ $item_id ] = $item;
				}
			}
		} else {
			foreach ( $order->get_items() as $item_id => $item ) {
				if ( WC_Subscriptions_Product::needs_one_time_shipping( $item->get_product() ) ) {
					$contents[ $item_id ] = $item;
				}
			}
		}

		if ( ! empty( $contents ) ) {   /* Add package */
			$contents   = sst_format_order_items( $contents );
			$packages[] = sst_create_package(
				array(
					'contents'    => $contents,
					'user'        => array(
						'ID' => $order->get_user_id(),
					),
					'sst_shipping_ref' => SST_Shipping_Destination::INDEPENDENT,
					'sst_uses_billing'  => true,
					'destination' => array(
						'address'   => $order->get_billing_address_1(),
						'address_2' => $order->get_billing_address_2(),
						'city'      => $order->get_billing_city(),
						'state'     => $order->get_billing_state(),
						'postcode'  => $order->get_billing_postcode(),
					),
				)
			);
		}

		return $packages;
	}

	/**
	 * If we are calculating tax for the initial order (i.e. the calculation
	 * type is 'none'), set the TIC for all subscription products with a free
	 * trial period and sign up fee to "Membership fees" (91070). If this isn't
	 * done, sign-up fees will be taxed as if they are subscriptions.
	 *
	 * @param int $tic          TIC to use for product.
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (default: 0).
	 *
	 * @return int
	 * @since 5.0
	 */
	public function set_signup_fee_tic( $tic, $product_id, $variation_id = 0 ) {
		if ( ! $this->is_initial_subscription_order() ) {
			return $tic;
		}

		$has_free_trial = WC_Subscriptions_Product::get_trial_length( $product_id ) > 0;
		$has_fee        = WC_Subscriptions_Product::get_sign_up_fee( $product_id );

		if ( $has_free_trial && $has_fee ) {
			return apply_filters( 'wootax_sign_up_fee_tic', 91070 ); // Default is "Membership fees" (91070).
		}

		return $tic;
	}

	/**
	 * Checks whether we're calculating the tax for an initial subscription order.
	 *
	 * @return bool
	 */
	private function is_initial_subscription_order() {
		if ( isset( $_REQUEST['order_id'] ) ) { // phpcs:ignore WordPress.CSRF.NonceVerification
			// Re-calculating totals in WP admin.
			return ! wcs_order_contains_renewal( absint( $_REQUEST['order_id'] ) ); // phpcs:ignore WordPress.CSRF.NonceVerification
		} elseif ( doing_filter( 'wcs_renewal_order_created' ) ) {
			return false;
		}

		return 'none' === WC_Subscriptions_Cart::get_calculation_type();
	}

	/**
	 * Filters `wootax_save_packages_for_capture` to prevent Simple Sales Tax from sending recurring totals to TaxCloud.
	 *
	 * @return bool
	 */
	public function should_save_packages_for_capture( $save = true, $cart = null ) {
		return $save && ( $cart instanceof SST_Order || 'none' === WC_Subscriptions_Cart::get_calculation_type() );
	}

	/**
	 * Filters calculated total to fix double tax on initial cart with
	 * WC 9.2+.
	 *
	 * @param float $total Cart total
	 *
	 * @return float
	 */
	public function filter_calculated_total( $total ) {
		$taxes   = WC()->cart->get_cart_contents_taxes();
		$sst_tax = isset( $taxes[ SST_RATE_ID ] ) ? $taxes[ SST_RATE_ID ] : 0;

		return max( 0, round( $total - $sst_tax, wc_get_price_decimals() ) );
	}

}

new SST_Subscriptions();
