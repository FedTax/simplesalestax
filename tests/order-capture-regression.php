<?php

// Standalone capture checks with a fake API; no transactions leave this process.
// Run: php tests/order-capture-regression.php
define( 'ABSPATH', __DIR__ . '/' );

function __( $message ) { return $message; }
function add_filter() {}
function do_action() {}
function wcs_order_contains_renewal( $order ) { return $order->renewal; }
function wc_get_price_decimals() { return 2; }
function get_option( $name, $default = false ) { return $GLOBALS['wp_options'][ $name ] ?? $default; }
function wc_round_tax_total( $value, $precision = null ) { return round( (float) $value, is_null( $precision ) ? wc_get_price_decimals() : (int) $precision ); }
function apply_filters( $name, $value ) { return $value; }
function sst_unslash( $value ) { return $value; }
function maybe_unserialize( $value ) { return 'a:' === substr( $value, 0, 2 ) ? unserialize( $value ) : $value; }
function sst_integration_mode() { return 'realtime'; }
function wp_json_encode( $value ) { return json_encode( $value ); }

class SST_Settings {
	public static $capture = 'yes';
	public static function get( $key, $default = null ) {
		if ( 'capture_orders_in_taxcloud' === $key ) {
			return self::$capture;
		}
		return in_array( $key, array( 'tc_id', 'tc_key' ), true ) ? 'test' : $default;
	}
	public static function get_capture_trigger() { return 'both'; }
}
class SST_Logger {
	public static function add() {}
	public static function order_log() {}
}
class WC_Order {
	public $meta = array();
	public $saves = 0;
	public $refunds = array();
	public $renewal = false;
	public $paid = false;
	public $tax = 0;
	public $items = array();
	public $shipping_country = 'US';
	public $shipping_address_1 = '1 Microsoft Way';
	public $shipping_address_2 = '';
	public $shipping_state = 'WA';
	public $shipping_postcode = '98052';
	public $billing_country = 'US';
	public $billing_state = 'WA';
	public $billing_postcode = '98052';
	public function get_refunds() { return $this->refunds; }
	public function is_paid() { return $this->paid; }
	public function get_date_paid() { return $this->paid ? '2026-12-15' : null; }
	public function get_total_tax() { return $this->tax; }
	public function get_shipping_country() { return $this->shipping_country; }
	public function get_shipping_address_1() { return $this->shipping_address_1; }
	public function get_shipping_address_2() { return $this->shipping_address_2; }
	public function get_shipping_city() { return 'Redmond'; }
	public function get_shipping_state() { return $this->shipping_state; }
	public function get_shipping_postcode() { return $this->shipping_postcode; }
	public function get_billing_country() { return $this->billing_country; }
	public function get_billing_address_1() { return '1 Microsoft Way'; }
	public function get_billing_address_2() { return ''; }
	public function get_billing_city() { return 'Redmond'; }
	public function get_billing_state() { return $this->billing_state; }
	public function get_billing_postcode() { return $this->billing_postcode; }
	public function get_items( $types = 'line_item' ) {
		return array_filter( $this->items, static function ( $item ) use ( $types ) {
			return in_array( $item->type, (array) $types, true );
		} );
	}
	public function add_order_note( $message ) {}
	public function get_id() { return 605; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function calculate_totals( $and_taxes = true ) { $this->save(); }
	public function save() { ++$this->saves; }
}
class Capture_Test_Api {
	public $requests = array();
	public $fail = false;
	public function AuthorizedWithCapture( $request ) {
		$this->requests[] = $request;
		if ( $this->fail ) {
			throw new RuntimeException( 'Test capture rejected' );
		}
	}
}
$capture_api = new Capture_Test_Api();
function TaxCloud() { global $capture_api; return $capture_api; }

require dirname( __DIR__ ) . '/includes/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/abstracts/class-sst-abstract-cart.php';
require dirname( __DIR__ ) . '/includes/class-sst-order.php';

class Capture_Test_Order extends SST_Order {
	public $lookups = 0;
	public $lookup_packages = array();
	public $errors = array();
	protected function do_lookup() {
		++$this->lookups;
		$this->set_packages( $this->lookup_packages );
		return $this->lookup_packages;
	}
	protected function handle_error( $message ) { $this->errors[] = $message; }
}
class Test_Quoted_Renewal extends Capture_Test_Order {
	public function calculate_taxes() {
		return (bool) $this->do_lookup();
	}
}
function expect_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}
$packages = array( array(
	'customer_id' => 0,
	'cart_id'     => 'test-lookup-cart',
	'cart_items'  => array( array( 'type' => 'line_item', 'id' => 503, 'tic' => 0, 'price' => 100, 'qty' => 1 ) ),
) );

// Online orders retain their existing lookup cart when captured.
$order = new WC_Order();
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $packages );
expect_same( true, $sst->do_capture(), 'Online capture succeeds' );
expect_same( 0, $sst->lookups, 'Online capture reuses its lookup' );
expect_same( 1, count( $capture_api->requests ), 'One capture request sent' );
$request = $capture_api->requests[0];
expect_same( 'test-lookup-cart', $request->getCartID(), 'Capture references the calculated cart' );
expect_same( 0, $request->getCustomerID(), 'Guest customer zero is valid' );
expect_same( '605_0', $request->getOrderID(), 'Package order ID is stable' );
expect_same( 'captured', $sst->get_taxcloud_status(), 'Capture status saved' );
expect_same( 1, $order->saves, 'Order saved after successful API call' );
expect_same( false, $sst->do_capture(), 'Duplicate status trigger is skipped' );
expect_same( 1, count( $capture_api->requests ), 'Duplicate trigger sends no second capture' );

// Paid FooSales orders have WooCommerce tax but no TaxCloud lookup metadata.
// Capture must prepare lookup packages without recalculating the paid totals.
$order = new WC_Order();
$order->meta['_foosales_order_source'] = 'foosales_app';
$sst = new Capture_Test_Order( $order );
$sst->lookup_packages = $packages;
expect_same( true, $sst->do_capture(), 'POS capture rebuilds missing lookup metadata' );
expect_same( 1, $sst->lookups, 'POS capture performs one lookup' );
expect_same( 2, count( $capture_api->requests ), 'POS capture request sent' );
expect_same( 'captured', $sst->get_taxcloud_status(), 'POS marked captured after API success' );

// Failed lookup must not send capture or mark the order captured.
$order = new WC_Order();
$sst = new Capture_Test_Order( $order );
expect_same( false, $sst->do_capture(), 'Missing lookup data fails capture' );
expect_same( 2, count( $capture_api->requests ), 'Missing lookup sends no capture' );
expect_same( 'pending', $sst->get_taxcloud_status(), 'Missing lookup stays pending' );
expect_same( 0, $order->saves, 'Failed lookup does not save success' );

// Rejected requests stay pending and can be retried against the same cart.
$order = new WC_Order();
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $packages );
$capture_api->fail = true;
expect_same( false, $sst->do_capture(), 'API rejection fails capture' );
expect_same( 'pending', $sst->get_taxcloud_status(), 'Rejected capture stays pending' );
expect_same( 0, $order->saves, 'Rejected capture does not save success' );
expect_same( 1, count( $sst->errors ), 'Rejection is surfaced' );
$capture_api->fail = false;
expect_same( true, $sst->do_capture(), 'Capture retry succeeds' );
expect_same( 0, $sst->lookups, 'Retry preserves original lookup cart' );
expect_same( 'captured', $sst->get_taxcloud_status(), 'Retry saves captured state' );

// A pre-capture WooCommerce refund leaves the TaxCloud status pending.
foreach ( array( 'full' => 100, 'shipping' => 0.5 ) as $label => $amount ) {
	foreach ( array( $packages, array() ) as $saved ) {
		$order = new WC_Order();
		$order->refunds = array( (object) array( 'amount' => $amount ) );
		$sst = new Capture_Test_Order( $order );
		$sst->set_packages( $saved );
		$sst->lookup_packages = $packages;
		$before = count( $capture_api->requests );
		expect_same( false, $sst->do_capture(), "$label refund blocks original sale" );
		expect_same( 0, $sst->lookups, "$label refund blocks lookup" );
		expect_same( $before, count( $capture_api->requests ), "$label refund blocks transmission" );
		expect_same( 'pending', $sst->get_taxcloud_status(), "$label refund preserves sync status" );
	}
}

$order = new WC_Order();
$order->renewal = true;
$sst = new Capture_Test_Order( $order );
$sst->lookup_packages = $packages;
$before = count( $capture_api->requests );
expect_same( false, $sst->do_capture(), 'Paid renewal missing its quote cannot be captured' );
expect_same( 0, $sst->lookups, 'No new tax quote after payment' );
$packages[0]['response'] = array( 'test-lookup-cart' => array( 7.44 ) );
$sst->set_packages( $packages );
expect_same( false, $sst->do_capture(), 'Paid renewal with stale tax cannot be captured' );
expect_same( $before, count( $capture_api->requests ), 'Neither failure transmits a capture' );
$order->tax = 7.44;
expect_same( true, $sst->do_capture(), 'Matching renewal captures the saved cart' );

// Multi-line V3 quotes with sub-cent line taxes match WooCommerce's per-line rounding.
$v3_packages = array( array(
	'customer_id' => 0,
	'cart_id'     => 'test-v3-subcent-cart',
	'cart_items'  => array(
		array( 'index' => 0, 'type' => 'line_item', 'id' => 501, 'tic' => 0, 'price' => 10, 'qty' => 1 ),
		array( 'index' => 1, 'type' => 'line_item', 'id' => 502, 'tic' => 0, 'price' => 10, 'qty' => 1 ),
		array( 'index' => 2, 'type' => 'line_item', 'id' => 503, 'tic' => 0, 'price' => 10, 'qty' => 1 ),
	),
	'response'    => array( 'test-v3-subcent-cart' => array( 0.825, 0.825, 0.825 ) ),
) );
$order = new WC_Order();
$order->renewal = true;
$order->tax = 2.48;
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $v3_packages );
expect_same( false, $sst->do_capture(), 'Per-line rounding rejects mismatched raw-summed renewal tax' );
$order->tax = 2.49;
expect_same( true, $sst->do_capture(), 'Per-line rounding captures matching sub-cent renewal quote' );

$GLOBALS['wp_options']['woocommerce_tax_round_at_subtotal'] = 'yes';
$order = new WC_Order();
$order->renewal = true;
$order->tax = 2.48;
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $v3_packages );
expect_same( true, $sst->do_capture(), 'Subtotal rounding captures matching subtotal-rounded renewal quote' );
unset( $GLOBALS['wp_options']['woocommerce_tax_round_at_subtotal'] );

// DEV-10672: A post-quote line-item price change blocks capture even when order tax still matches (e.g., $0 tax).
$zero_packages = array( array(
	'customer_id' => 0,
	'cart_id'     => 'test-zero-renewal-cart',
	'cart_items'  => array( array( 'index' => 0, 'type' => 'line_item', 'id' => 503, 'tic' => 0, 'price' => 52.49, 'qty' => 4 ) ),
	'response'    => array( 'test-zero-renewal-cart' => array( 0.0 ) ),
) );
$order = new WC_Order();
$order->renewal = true;
$order->tax = 0.0;
$order->items = array(
	1372717 => (object) array( 'id' => 1372717, 'type' => 'line_item', 'total' => 209.96 ),
);
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $zero_packages );
$fingerprint_method = new ReflectionMethod( SST_Order::class, 'get_renewal_order_fingerprint' );
$fingerprint_method->setAccessible( true );
$sst->update_meta( 'renewal_quote_hash', $fingerprint_method->invoke( $sst ) );
$order->items[1372717]->total = 111.96;
$before = count( $capture_api->requests );
expect_same( false, $sst->do_capture(), 'Post-quote price discount blocks stale renewal capture even when tax is $0' );
expect_same( $before, count( $capture_api->requests ), 'Blocked stale renewal sends no capture request' );
$order->items[1372717]->total = 209.96;
expect_same( true, $sst->do_capture(), 'Unchanged renewal items match saved quote hash and capture' );

// Billing address updates (e.g. card billing ZIP during order-pay) must not block capture on a physical renewal.
$order = new WC_Order();
$order->renewal = true;
$order->tax = 0.0;
$order->items = array(
	1372718 => (object) array( 'id' => 1372718, 'type' => 'line_item', 'total' => 209.96 ),
);
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $zero_packages );
$sst->update_meta( 'renewal_quote_hash', $fingerprint_method->invoke( $sst ) );
$order->billing_postcode = '98004';
$order->billing_state = 'OR';
expect_same( true, $sst->do_capture(), 'Billing-only update on physical renewal still captures' );

// Shipping address change on a physical renewal DOES invalidate the quote hash and blocks capture.
$order = new WC_Order();
$order->renewal = true;
$order->tax = 0.0;
$order->items = array(
	1372719 => (object) array( 'id' => 1372719, 'type' => 'line_item', 'total' => 209.96 ),
);
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $zero_packages );
$sst->update_meta( 'renewal_quote_hash', $fingerprint_method->invoke( $sst ) );
$order->shipping_postcode = '98109';
expect_same( false, $sst->do_capture(), 'Shipping postcode change on physical renewal blocks stale capture' );

// Paid renewals capture the original quote after secondary address and catalog updates.
$order = new WC_Order();
$order->renewal = true;
$order->tax = 8.4;
$order->items = array( 9001 => new class() {
	public $type = 'line_item';
	public $total = 100.0;
	public $tax_status = 'taxable';
	public function get_tax_status() { return $this->tax_status; }
} );
$quoted = new Test_Quoted_Renewal( $order );
$quoted->lookup_packages = array( array(
	'customer_id' => 0,
	'cart_id'     => 'paid-renewal-cart',
	'cart_items'  => array( array( 'index' => 0, 'type' => 'line_item', 'id' => 503, 'tic' => 0, 'price' => 100, 'qty' => 1 ) ),
	'response'    => array( 'paid-renewal-cart' => array( 8.4 ) ),
) );
$quoted->calculate_renewal_totals();
$sst = new Capture_Test_Order( $order );
$order->shipping_address_2 = 'Apt 4';
expect_same( false, $sst->has_valid_renewal_quote(), 'An unpaid renewal still validates the full shipping address' );
$order->paid = true;
$before = count( $capture_api->requests );
$order->items[9001]->total = 90.0;
expect_same( false, $sst->do_capture(), 'A paid renewal price change still blocks capture' );
$order->items[9001]->total = 100.0;
$order->shipping_address_1 = '2 Microsoft Way';
expect_same( false, $sst->do_capture(), 'A paid renewal street change still blocks capture' );
$order->shipping_address_1 = '1 Microsoft Way';
$order->shipping_postcode = '98109';
expect_same( false, $sst->do_capture(), 'A paid renewal postcode change still blocks capture' );
$order->shipping_postcode = '98052';
$order->tax = 9.0;
expect_same( false, $sst->do_capture(), 'A paid renewal tax mismatch still blocks capture' );
$order->tax = 8.4;
expect_same( $before, count( $capture_api->requests ), 'Material changes sent no capture request' );
expect_same( true, $sst->do_capture(), 'A paid renewal still captures after an apartment number edit' );
expect_same( 0, $sst->lookups, 'Paid renewal capture never re-quotes the edited order' );
expect_same( 'paid-renewal-cart', $capture_api->requests[ $before ]->getCartID(), 'Capture uses the original paid quote' );

$order = clone $order;
$order->meta['_wootax_status'] = 'pending';
$order->shipping_address_1 = '1 MICROSOFT  WAY';
$order->items[9001] = clone $order->items[9001];
$order->items[9001]->tax_status = 'none';
expect_same( true, ( new Capture_Test_Order( $order ) )->do_capture(), 'Paid renewal captures after street formatting and catalog tax status changes' );

// Replacing packages via set_packages() (e.g. WCS_Cart_Renewal checkout reuse) clears stale renewal fingerprints.
$order = new WC_Order();
$order->renewal = true;
$order->tax = 0.0;
$order->items = array(
	1372720 => (object) array( 'id' => 1372720, 'type' => 'line_item', 'total' => 209.96 ),
);
$sst = new Capture_Test_Order( $order );
$sst->set_packages( $zero_packages );
$sst->update_meta( 'renewal_quote_hash', $fingerprint_method->invoke( $sst ) );
$sst->update_meta( 'renewal_capture_hash', $fingerprint_method->invoke( $sst, true ) );
$order->items[1372720]->total = 99.00;
$sst->set_packages( $zero_packages );
expect_same( '', $sst->get_meta( 'renewal_quote_hash' ), 'Replacing packages clears stale renewal quote hash' );
expect_same( '', $sst->get_meta( 'renewal_capture_hash' ), 'Replacing packages clears stale renewal capture hash' );
expect_same( true, $sst->do_capture(), 'Re-quoted checkout renewal captures without stale pre-checkout hash failure' );

// Setting packages on a regular order does not write empty renewal fingerprint meta rows.
$regular_order = new WC_Order();
$regular_sst = new Capture_Test_Order( $regular_order );
$regular_sst->set_packages( $packages );
expect_same( false, array_key_exists( '_wootax_renewal_quote_hash', $regular_order->meta ), 'Regular orders do not get empty renewal_quote_hash meta' );
expect_same( false, array_key_exists( '_wootax_renewal_capture_hash', $regular_order->meta ), 'Regular orders do not get empty renewal_capture_hash meta' );

// The configured capture switch blocks lookup and transmission entirely.
SST_Settings::$capture = 'no';
$before = count( $capture_api->requests );
$order = new WC_Order();
$sst = new Capture_Test_Order( $order );
$sst->lookup_packages = $packages;
expect_same( false, $sst->do_capture(), 'Disabled capture is skipped' );
expect_same( 0, $sst->lookups, 'Disabled capture does not look up' );
expect_same( $before, count( $capture_api->requests ), 'Disabled capture sends no requests' );
expect_same( 'pending', $sst->get_taxcloud_status(), 'Disabled capture stays pending' );

echo "Order capture regression checks passed (fake API; no external capture).\n";
