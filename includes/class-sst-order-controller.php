<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Order Controller.
 *
 * Handles requests related to orders.
 *
 * @author  Simple Sales Tax
 * @package SST
 * @since   5.0
 */
class SST_Order_Controller {

	/** @var array Original item taxes during WooCommerce's address-driven recalculation. */
	private $paid_shipping_taxes = array();

	/** @var array Existing orders with a shipping update in the current REST request. */
	private $rest_shipping_orders = array();

	/**
	 * Constructor.
	 *
	 * @since 5.0
	 */
	public function __construct() {
		add_action( 'woocommerce_order_status_completed', array( $this, 'capture_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'capture_processing_order' ), 10, 2 );
		add_action( 'woocommerce_refund_created', array( $this, 'refund_order' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_order_item_meta' ) );
		add_filter( 'woocommerce_order_item_get_taxes', array( $this, 'fix_shipping_tax_issue' ), 10, 2 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'save_db_version' ) );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'track_rest_shipping_edit' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'clear_rest_shipping_edits' ), 10, 3 );
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'preserve_paid_shipping_taxes' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'check_shipping_destination_before_save' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'note_shipping_review_after_save' ), PHP_INT_MAX );
		add_action( 'woocommerce_new_order', array( $this, 'add_address_verification_notes' ), 10, 2 );
		add_action(
			'woocommerce_order_after_calculate_totals',
			array( $this, 'calculate_order_tax' ),
			10,
			2
		);
		add_filter(
			'woocommerce_order_data_store_cpt_get_orders_query',
			array( $this, 'handle_version_query_var' ),
			10,
			2
		);
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_certficiate' ) );
		add_filter(
			'woocommerce_order_hide_zero_taxes',
			array( $this, 'filter_hide_zero_taxes' )
		);
	}

	/**
	 * Record shipping edits before another REST pre-insert listener saves the
	 * order. Its object changes and any resolved review are gone by tax calculation.
	 */
	public function track_rest_shipping_edit( $order, $request, $creating ) {
		if ( ! $creating && $order instanceof WC_Order && $order->get_id()
			&& ( isset( $request['shipping'] ) || isset( $order->get_changes()['shipping'] ) )
			&& ( new SST_Order( $order ) )->should_preserve_paid_taxes()
		) {
			$this->rest_shipping_orders[ $order->get_id() ] = array( 'order' => $order, 'request' => $request );
		}
		return $order;
	}

	/** Release any unconsumed context if WooCommerce skips or aborts recalculation. */
	public function clear_rest_shipping_edits( $response, $handler, $request ) {
		foreach ( $this->rest_shipping_orders as $id => $context ) {
			if ( $request === $context['request'] ) {
				unset( $this->rest_shipping_orders[ $id ] );
			}
		}
		return $response;
	}

	/**
	 * WooCommerce (including its REST editor) recalculates native taxes for
	 * address-only updates. Keep the line taxes already collected on a TaxCloud sale.
	 */
	public function preserve_paid_shipping_taxes( $args, $order ) {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_id() ) {
			return;
		}

		$rest_edit = $order === ( $this->rest_shipping_orders[ $order->get_id() ]['order'] ?? null );
		if ( ! $rest_edit ) {
			$sst_order = new SST_Order( $order );
			if ( ( ! isset( $order->get_changes()['shipping'] ) && ! $sst_order->get_shipping_review() )
				|| ! $sst_order->should_preserve_paid_taxes()
			) {
				return;
			}
		}

		$order_object = spl_object_id( $order );
		$taxes        = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$taxes[ spl_object_id( $item ) ] = array( $item, $item->get_taxes( 'edit' ) );
		}
		$this->paid_shipping_taxes[ $order->get_id() ] = array( 'order' => $order_object, 'taxes' => $taxes );
	}

	/** Stage review metadata alongside the order edit, before WooCommerce discards the old address. */
	public function check_shipping_destination_before_save( $order ) {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_id() ) {
			return;
		}
		$snapshot = $this->paid_shipping_taxes[ $order->get_id() ] ?? null;
		if ( $snapshot && spl_object_id( $order ) === $snapshot['order'] ) {
			foreach ( $snapshot['taxes'] as list( $item, $taxes ) ) {
				if ( $taxes !== $item->get_taxes( 'edit' ) ) {
					$item->set_taxes( $taxes );
				}
			}
			// Core has now updated its tax lines. Retain only the order identity
			// until the after-totals callback decides whether SST should requote.
			$this->paid_shipping_taxes[ $order->get_id() ]['taxes'] = array();
		}
		$changes = $order->get_changes();
		if ( ! array_intersect_key( $changes, array( 'shipping' => true, 'date_paid' => true, 'status' => true ) )
			&& ! $order->get_meta( '_wootax_shipping_review', true, 'edit' )
		) {
			return;
		}
		$sst_order = new SST_Order( $order );
		// Marketplace parent orders are excluded from reporting by this filter.
		if ( apply_filters( 'sst_should_capture_order', true, $order, $sst_order ) ) {
			$sst_order->check_shipping_review();
		}
	}

	/** WooCommerce persists the edit before notifying listeners or firing status transitions. */
	public function note_shipping_review_after_save( $order ) {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_id() ) {
			return;
		}
		$review = $order->get_meta( '_wootax_shipping_review', true, 'edit' );
		if ( $review && $review !== $order->get_meta( '_wootax_shipping_review_noted', true, 'edit' ) ) {
			( new SST_Order( $order ) )->add_shipping_review_note();
		}
	}

	/** Flush verification notes after an admin/REST order first receives an ID. */
	public function add_address_verification_notes( $order_id, $order ) {
		$outcomes = $order->get_meta( '_sst_shipping_address_verification', true );
		if ( is_array( $outcomes ) && $outcomes ) {
			SST_Addresses::save_order_verification( $order, $outcomes );
		}
	}

	/**
	 * When an order is completed, mark it as captured in TaxCloud.
	 *
	 * @param int      $_order_id Order ID - unused.
	 * @param WC_Order $order     Order object.
	 *
	 * @return bool True on success, false on failure.
	 *
	 * @throws Exception If capture fails.
	 * @since 5.0
	 */
	public function capture_order( $_order_id, $order ) {
		$trigger = SST_Settings::get_capture_trigger();
		if ( 'completed' !== $trigger && 'both' !== $trigger ) {
			return false;
		}

		return $this->capture_order_for_trigger( $order, __( 'order_status_completed: Capturing order.', 'simple-sales-tax' ) );
	}

	/**
	 * When an order is processing, mark it as captured in TaxCloud if configured.
	 *
	 * @param int      $_order_id Order ID - unused.
	 * @param WC_Order $order     Order object.
	 *
	 * @return bool True on success, false on failure.
	 *
	 * @throws Exception If capture fails.
	 */
	public function capture_processing_order( $_order_id, $order ) {
		$trigger = SST_Settings::get_capture_trigger();
		if ( 'processing' !== $trigger && 'both' !== $trigger ) {
			return false;
		}

		return $this->capture_order_for_trigger( $order, __( 'order_status_processing: Capturing order.', 'simple-sales-tax' ) );
	}

	/**
	 * Capture the order for the selected trigger.
	 *
	 * @param WC_Order $order       Order object.
	 * @param string   $log_message Message to log before capture.
	 *
	 * @return bool True on success, false on failure.
	 */
	protected function capture_order_for_trigger( $order, $log_message ) {
		// Disable integration
		if (
			'yes' === SST_Settings::get( 'disable_integration' )
			|| empty( SST_Settings::get( 'tc_id' ) )
			|| empty( SST_Settings::get( 'tc_key' ) )
		) {
			SST_Logger::order_log( __( 'Integration disabled. Skipping order capture.', 'simple-sales-tax' ), $order->get_id() );
			return false;
		}

		$sst_order = new SST_Order( $order );

		// Logging
		SST_Logger::order_log( $log_message, $order->get_id() );

		return $sst_order->do_capture();
	}

	/**
	 * When a new refund is created, send a Returned request to TaxCloud.
	 *
	 * @param int   $refund_id ID of new refund.
	 * @param array $args      Refund arguments (see wc_create_refund()).
	 *
	 * @return bool True on success, false on failure.
	 *
	 * @throws Exception If refund fails.
	 * @since 5.0
	 */
	public function refund_order( $refund_id, $args ) {
		$order  = new SST_Order( $args['order_id'] );
		$refund = wc_get_order( $refund_id );
		$result = false;

		// Logging
		SST_Logger::order_log( __( 'refund_created triggered', 'simple-sales-tax' ), $order->get_id() );

		try {
			$result = $order->do_refund( $refund );

			// Avoid Deleting the refund - WooApi errors if the refund is deleted
			// if ( ! $result ) {
			// 	$refund->delete( true );
			// }
		} catch ( Exception $ex ) {
			// Avoid Deleting the refund - WooApi errors if the refund is deleted
			// $refund->delete( true );
			throw $ex; /* Let Woo handle the exception */
		}

		return $result;
	}

	/**
	 * Hides Simple Sales Tax order item meta.
	 *
	 * @param array $to_hide Meta keys to hide.
	 *
	 * @return array
	 * @since 5.0
	 */
	public function hide_order_item_meta( $to_hide ) {
		$to_hide[] = '_wootax_tax_amount';
		$to_hide[] = '_wootax_location_id';
		$to_hide[] = '_wootax_index';

		return $to_hide;
	}

	/**
	 * Temporary fix for #50. Ensures that tax data for shipping items is
	 * correctly formatted.
	 *
	 * @param array         $taxes Tax data for WooCommerce order item.
	 * @param WC_Order_Item $item  WooCommerce order item object.
	 *
	 * @return array
	 * @since 5.0
	 */
	public function fix_shipping_tax_issue( $taxes, $item ) {
		$snapshot = $this->paid_shipping_taxes[ $item->get_order_id() ]['taxes'][ spl_object_id( $item ) ] ?? null;
		if ( $snapshot && $item === $snapshot[0] ) {
			// WC_Abstract_Order::update_taxes() aggregates these values before saving.
			$taxes = $snapshot[1];
		}

		if ( 'shipping' === $item->get_type() ) {
			if ( isset( $taxes['total'], $taxes['total']['total'] ) ) {
				unset( $taxes['total']['total'] );
			}
		}

		return $taxes;
	}

	/**
	 * Runs when an order is saved to set the order DB version.
	 *
	 * @param WC_Order $order The WooCommerce order that is about to be saved.
	 */
	public function save_db_version( $order ) {
		$db_version = $order->get_meta( '_wootax_db_version', true );

		if ( empty( $db_version ) ) {
			$order->update_meta_data( '_wootax_db_version', SST()->version );
		}
	}

	/**
	 * Calculates tax for orders created via WooCommerce REST API.
	 *
	 * @param bool     $and_taxes Whether to calculate taxes
	 * @param WC_Order $order     Order object
	 */
	public function calculate_order_tax( $and_taxes, $order ) {
		// Note: sst_order_calculate_taxes sets `and_taxes` to false so
		// the `and_taxes` check prevents infinite recursion

		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}

		if ( $and_taxes && $order === ( $this->rest_shipping_orders[ $order->get_id() ]['order'] ?? null )
			&& ! doing_filter( 'woocommerce_rest_pre_insert_shop_order_object' )
		) {
			unset( $this->rest_shipping_orders[ $order->get_id() ] );
		}

		$snapshot = $this->paid_shipping_taxes[ $order->get_id() ] ?? null;
		if ( $snapshot && spl_object_id( $order ) === $snapshot['order'] ) {
			unset( $this->paid_shipping_taxes[ $order->get_id() ] );
			return;
		}

		// Disable integration
		if (
			'yes' === SST_Settings::get( 'disable_integration' )
			|| empty( SST_Settings::get( 'tc_id' ) )
			|| empty( SST_Settings::get( 'tc_key' ) )
		) {
			SST_Logger::order_log( __( 'Integration disabled. Skipping order tax calculation.', 'simple-sales-tax' ), $order->get_id() );
			return;
		}

		/**
		 * Data mover mode
		 * @since 8.4.1
		 */
		if ( 'data_mover' === sst_integration_mode() ) {
			SST_Logger::order_log( __( 'Data mover mode. Skipping order tax calculation.', 'simple-sales-tax' ), $order->get_id() );
			return;
		}

		$should_calculate = (
			WC()->is_rest_api_request()
			&& 'rest-api' === $order->get_created_via()
			&& $and_taxes
		);

		$should_calculate = $and_taxes && apply_filters( 'sst_should_calculate_order_tax', $should_calculate, $order );

		// Logging
		SST_Logger::order_log( __( 'Calculating order tax.', 'simple-sales-tax' ), $order->get_id(), $should_calculate );

		if ( $should_calculate ) {
			sst_order_calculate_taxes( $order );
		}
	}

	/**
	 * Adds support for querying orders by DB version and TaxCloud status with wc_get_orders()
	 *
	 * @param array $query      Args for WP_Query.
	 * @param array $query_vars Query vars from WC_Order_Query.
	 *
	 * @return array
	 */
	public function handle_version_query_var( $query, $query_vars ) {
		if ( ! is_array( $query['meta_query'] ) ) {
			$query['meta_query'] = array();
		}

		if ( ! empty( $query_vars['wootax_version'] ) ) {
			$query['meta_query'][] = array(
				'key'   => '_wootax_db_version',
				'value' => esc_attr( $query_vars['wootax_version'] ),
			);
		}

		if ( ! empty( $query_vars['wootax_status'] ) ) {
			$query['meta_query'][] = array(
				'key'   => '_wootax_status',
				'value' => esc_attr( $query_vars['wootax_status'] ),
			);
		}

		return $query;
	}

	/**
	 * Saves the exemption certificate for an order.
	 *
	 * @param int $order_id Order post ID.
	 */
	public function save_certficiate( $order_id ) {
		// Disabled certificate selectors are omitted from the admin form. Saving
		// another field must not remove the order's existing exemption.
		if ( ! isset( $_POST['exempt_cert'] ) ) {
			return;
		}

		$order       = new SST_Order( $order_id );
		$is_editable = 'pending' === $order->get_taxcloud_status();

		if ( ! $is_editable ) {
			return;
		}

		// Order editing alone does not grant access to the customer's certificates.
		$customer_id = (int) $order->get_customer_id();
		$can_manage  = $customer_id
			? SST_Certificates::current_user_can_manage_certificates( $customer_id )
			: ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
		if ( ! $can_manage ) {
			return;
		}

		$certificate_id = wp_unslash( $_POST['exempt_cert'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'none' === $certificate_id ) {
			$certificate_id = '';
		}
		if ( '' !== $certificate_id && SST_SINGLE_PURCHASE_CERT_ID !== $certificate_id && ! SST_Certificates::is_valid_certificate_id( $certificate_id ) ) {
			return;
		}
		if ( $certificate_id && SST_SINGLE_PURCHASE_CERT_ID !== $certificate_id ) {
			if ( 'data_mover' === sst_integration_mode() ) {
				// Imported checkout packages have no certificate selection. Check
				// ownership here and let capture validate each destination.
				if ( $customer_id < 1 || ! SST_Certificates::get_certificate( $certificate_id, $customer_id ) ) {
					return;
				}
			}
			$packages = 'data_mover' === sst_integration_mode() ? array() : $order->get_packages();
			if ( $packages ) {
				$applied = false;
				foreach ( $packages as $package ) {
					if ( isset( $package['certificate_id'] ) && $certificate_id === $package['certificate_id'] ) {
						$applied = true;
						break;
					}
				}
				if ( ! $applied ) {
					$certificate_id = '';
				}
			}
		}
		$order->set_certificate_id( $certificate_id );
		$order->save();
	}

	/**
	 * Filters woocommerce_order_hide_zero_taxes so zero taxes are
	 * shown if the SST "Show Zero Tax" setting is enabled.
	 *
	 * @return bool
	 */
	public function filter_hide_zero_taxes() {
		return 'true' !== SST_Settings::get( 'order_show_zero_tax', 'true' );
	}

}

new SST_Order_Controller();
