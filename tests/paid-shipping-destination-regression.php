<?php

// Exercise the real controller callbacks with WooCommerce's before/after save order.
require __DIR__ . '/order-capture-regression.php';
require dirname( __DIR__ ) . '/includes/class-sst-order-controller.php';

function wc_get_is_paid_statuses() { return array( 'processing', 'completed' ); }
function SST() { return (object) array( 'version' => 'fixture' ); }
function WC() {
	return new class() {
		public function is_rest_api_request() { return true; }
	};
}
function sst_order_calculate_taxes( $order ) { ++$order->sst_requotes; }
class SST_Shipping {
	public static function is_local_pickup( $methods ) { return in_array( 'local_pickup', $methods, true ); }
}

class Shipping_Save_Test_Order extends WC_Order {
	private static $next_id = 605;
	private static $stored_meta = array();
	private $id;
	public $base = array();
	public $status = 'pending';
	public $fail_save = false;
	public $fail_note = false;
	public $has_date_paid = false;

	public function __construct() { $this->id = self::$next_id++; }
	public function get_id() { return $this->id; }
	public function save_meta_data() { self::$stored_meta[ $this->id ] = $this->meta; }
	public function reload() {
		$order = clone $this;
		$order->meta = self::$stored_meta[ $this->id ];
		return $order;
	}

	public function get_status( $context = 'view' ) { return $this->status; }
	public function get_date_paid( $context = 'view' ) { return $this->has_date_paid || $this->paid ? '2026-12-15' : null; }
	public function get_base_data() { return $this->base; }
	public function get_shipping_methods() {
		return array( new class() {
			public function get_method_id() { return 'flat_rate'; }
		} );
	}

	private function current_data() {
		$shipping = array();
		foreach ( array( 'country', 'state', 'city', 'postcode', 'address_1', 'address_2' ) as $field ) {
			$shipping[ $field ] = $this->{'shipping_' . $field};
		}
		return array( 'shipping' => $shipping, 'status' => $this->status, 'date_paid' => $this->get_date_paid() );
	}

	public function get_changes() {
		$current = $this->current_data();
		$changes = array();
		foreach ( $current as $prop => $value ) {
			if ( ! array_key_exists( $prop, $this->base ) || $value !== $this->base[ $prop ] ) {
				$changes[ $prop ] = $value;
			}
		}
		return $changes;
	}

	public function save() {
		do_action( 'woocommerce_before_order_object_save', $this );
		if ( $this->fail_save ) {
			throw new RuntimeException( 'Fixture save failed' );
		}
		parent::save();
		$old_status = $this->base['status'] ?? 'pending';
		$this->base = $this->current_data();
		do_action( 'woocommerce_after_order_object_save', $this );
		if ( $this->status !== $old_status ) {
			do_action( 'woocommerce_order_status_' . $this->status, $this->get_id(), $this );
		}
	}

	public function add_order_note( $message, $customer_note = false ) {
		return $this->fail_note ? 0 : parent::add_order_note( $message, $customer_note );
	}
}

$address = array( 'country' => 'US', 'state' => 'PR', 'city' => 'San Juan', 'address' => '7 Calle A', 'address_2' => 'Unit 2', 'postcode' => '00901-0001' );
$reference = SST_Shipping_Destination::reference( $address );
expect_same( $reference, SST_Shipping_Destination::reference( array_replace( $address, array( 'postcode' => '009010001', 'address_2' => 'Unit 4', 'city' => ' SAN  JUAN ' ) ) ), 'ZIP+4 separators, unit edits, whitespace and casing are equivalent' );
foreach ( array( '901-0001', '00901', '00901-0002' ) as $postcode ) {
	expect_same( false, $reference === SST_Shipping_Destination::reference( array_replace( $address, array( 'postcode' => $postcode ) ) ), 'Leading zeroes and ZIP+4 digits remain significant' );
}
expect_same( false, $reference === SST_Shipping_Destination::reference( array_replace( $address, array( 'address' => '', 'address_2' => '7 Calle A' ) ) ), 'Line two as the only street is significant' );
expect_same( '', SST_Shipping_Destination::reference( array() ), 'An unavailable address has no reference' );

foreach ( array( 'regular', 'renewal', 'renewal with checkout replacement' ) as $kind ) {
	foreach ( array( 'pending', 'captured' ) as $phase ) {
		list( $order, $sst, $original ) = paid_shipping_fixture( $kind, 'v1', true, null, new Shipping_Save_Test_Order() );
		$order->save();
		if ( 'captured' === $phase ) {
			expect_same( true, $sst->do_capture(), "$kind captures before address-only edit" );
		}
		$before = count( $capture_api->requests );
		$order->shipping_address_1 = '2 Microsoft Way';
		$order->save();
		$order = $order->reload();
		$sst = new Capture_Test_Order( $order );
		expect_same( $phase, $sst->get_meta( 'shipping_review' ), "$kind $phase address-only save persists review" );
		expect_same( 1, count( $order->notes ), "$kind $phase address-only save adds one note" );
		expect_same( false, $order->notes[0][1], "$kind $phase note is private" );
		$order->save();
		$order->shipping_address_1 = '4 Microsoft Way';
		$order->save();
		expect_same( false, $sst->do_capture(), "$kind $phase repeated capture skipped" );
		expect_same( 1, count( $order->notes ), "$kind $phase repeated saves and capture deduplicate notes" );
		expect_same( $before, count( $capture_api->requests ), "$kind $phase makes no remote writes" );
		expect_same( array( $original ), $sst->get_packages(), "$kind $phase preserves original quote" );
		$order->shipping_address_1 = '1  MICROSOFT Way';
		$order->save();
		expect_same( '', $sst->get_meta( 'shipping_review' ), "$kind $phase normalized restoration clears review" );
		expect_same( '', $sst->get_meta( 'shipping_review_noted' ), "$kind $phase restoration clears note marker" );
		expect_same( 1, count( $order->notes ), "$kind $phase restoration keeps the historical note" );
		$order->shipping_address_1 = '3 Microsoft Way';
		$order->save();
		expect_same( 2, count( $order->notes ), "$kind $phase a later discrepancy adds a new note" );
	}
}


// Pay-date evidence survives an unrelated WooCommerce status change.
list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
$order->paid = false;
$order->has_date_paid = true;
$order->status = 'on-hold';
$order->save();
$order->shipping_postcode = '98109';
$order->save();
expect_same( 'pending', $sst->get_shipping_review(), 'Date paid protects on-hold orders' );

// A legacy paid shipped order can use the persisted pre-edit address. An unchanged
// legacy order remains capturable when no trustworthy earlier address is available.
foreach ( array( 'pending', 'captured' ) as $phase ) {
	list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', false, null, new Shipping_Save_Test_Order() );
	$order->save();
	if ( 'captured' === $phase ) {
		expect_same( true, $sst->do_capture(), 'Unchanged legacy order captures' );
	}
	expect_same( '', $sst->get_meta( 'shipping_reference' ), 'A legacy capture cannot infer the original lookup address' );
	$order->shipping_city = 'Bellevue';
	$order->save();
	expect_same( $phase, $sst->get_shipping_review(), 'Legacy save compares the original persisted address' );
	$order->shipping_city = 'Redmond';
	$order->save();
	expect_same( '', $sst->get_shipping_review(), 'Legacy restoration clears the review' );
}

// Reopening a paid order and editing the address in the same request cannot
// turn the address change into an unpaid quote replacement.
list( $order, $sst, $original ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
SST_Settings::$trigger = 'completed';
$order->status = 'processing';
$order->save();
SST_Settings::$trigger = 'both';
$order->status = 'pending';
$order->paid = false;
$order->shipping_postcode = '98109';
expect_same( false, $sst->set_packages( array() ), 'Package replacement honors the persisted paid state' );
$order->save();
expect_same( 'pending', $sst->get_shipping_review(), 'Reopening a paid order does not release the hold' );
expect_same( array( $original ), $sst->get_packages(), 'Reopening a paid order preserves its quote packages' );

// No private note appears on a failed save. If the first note fails, only the
// durable flag is present until the next successful save retries the note.
list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
$order->save();
$order->shipping_address_1 = '2 Microsoft Way';
$order->fail_save = true;
try {
	$order->save();
	throw new LogicException( 'Expected a simulated save failure' );
} catch ( RuntimeException $error ) {
	expect_same( 'Fixture save failed', $error->getMessage(), 'Save error is the expected fixture failure' );
}
expect_same( array(), $order->notes, 'Failed save adds no review note' );
expect_same( '', ( new Capture_Test_Order( $order->reload() ) )->get_shipping_review(), 'Failed save does not persist a review' );
$order->fail_save = false;
$order->fail_note = true;
$order->save();
$order = $order->reload();
$sst = new Capture_Test_Order( $order );
expect_same( 'pending', $sst->get_shipping_review(), 'Failed note still leaves a review after reload' );
expect_same( '', $sst->get_meta( 'shipping_review_noted' ), 'Failed note leaves no deduplication marker' );
$order->fail_note = false;
$order->save();
expect_same( 1, count( $order->notes ), 'Next successful save retries the note' );

// Changing address and completing payment on the same save checks the saved quote.
foreach ( array( 'processing', 'completed' ) as $trigger ) {
	SST_Settings::$trigger = $trigger;
	list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
	$order->paid = false;
	$order->save();
	$order->paid = true;
	$order->shipping_postcode = '98109';
	$order->status = $trigger;
	$before = shipping_capture_count();
	$order->save();
	expect_same( 'pending', $sst->get_shipping_review(), "$trigger checks even on the first paid save" );
	expect_same( 1, count( $order->notes ), "$trigger and save share one private note" );
	expect_same( $before, shipping_capture_count(), "$trigger sends no stale cart" );
}
SST_Settings::$trigger = 'both';

list( $order, $sst, $original ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
$order->paid = false;
$order->save();
$order->shipping_postcode = '98109';
$order->save();
expect_same( '', $sst->get_shipping_review(), 'Unpaid shipping edits have no review' );
$new_quote = $original;
$new_quote['sst_shipping_ref'] = SST_Shipping_Destination::reference( array( 'country' => 'US', 'state' => 'WA', 'city' => 'Redmond', 'address' => '1 Microsoft Way', 'postcode' => '98109' ) );
$sst->set_packages( array( $new_quote ) );
$order->paid = true;
expect_same( true, $sst->do_capture(), 'Unpaid requote legitimately updates the reference for later capture' );

list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
$order->save();
$order->shipping_address_1 = '2 Microsoft Way';
expect_same( false, $sst->calculate_taxes(), 'Direct paid recalculation stops before resetting line taxes' );
expect_same( 0, $sst->lookups, 'Paid recalculation performs no lookup' );

foreach ( array( 'pending', 'partially_refunded', 'refunded' ) as $status ) {
	list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
	$sst->update_meta( 'status', $status );
	$order->refunds = array( (object) array( 'amount' => 1 ) );
	$order->save();
	$order->shipping_postcode = '98109';
	$order->save();
	expect_same( 'partially_refunded' === $status ? 'captured' : '', $sst->get_shipping_review(), "$status applies review only to a remaining captured sale" );
	expect_same( $status, $sst->get_taxcloud_status(), "$status preserves the refund status" );
}

list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
expect_same( true, $sst->do_capture(), 'Capture a sale before it enters review' );
$order->shipping_postcode = '98109';
$order->save();
$sst->update_meta( 'status', 'refunded' );
$order->save();
expect_same( 'captured', $sst->get_shipping_review(), 'A status change cannot clear an outstanding discrepancy' );
$order->shipping_postcode = '98052';
$order->save();
expect_same( '', $sst->get_shipping_review(), 'Restoration resolves a review after a full refund' );
expect_same( 'refunded', $sst->get_taxcloud_status(), 'Restoration leaves the full refund intact' );

// An explicitly excluded marketplace parent must not acquire a hold.
list( $order, $sst ) = paid_shipping_fixture( 'regular', 'v1', true, null, new Shipping_Save_Test_Order() );
$order->save();
$GLOBALS['capture_test_filters']['sst_should_capture_order'] = false;
$order->shipping_city = 'Bellevue';
$order->save();
expect_same( '', $sst->get_shipping_review(), 'Filtered marketplace parent stays quiet' );
expect_same( true, $sst->do_capture(), 'Capture filter keeps its existing return semantics' );
unset( $GLOBALS['capture_test_filters']['sst_should_capture_order'] );

// Model WooCommerce's native tax overwrite, aggregation via the item getter,
// and the order saves in update_taxes() and calculate_totals().
class Native_Shipping_Test_Item {
	public $type = 'line_item';
	public $total = 100.0;
	private $order_id;
	private $taxes = array( 'total' => array( 1 => 10.0 ), 'subtotal' => array( 1 => 10.0 ) );

	public function __construct( $order_id ) { $this->order_id = $order_id; }
	public function get_order_id() { return $this->order_id; }
	public function get_type() { return $this->type; }
	public function set_taxes( $taxes ) { $this->taxes = $taxes; }
	public function get_taxes( $context = 'view' ) {
		return 'edit' === $context ? $this->taxes : apply_filters( 'woocommerce_order_item_get_taxes', $this->taxes, $this );
	}
}

class Native_Shipping_Test_Order extends Shipping_Save_Test_Order {
	public $total = 110.0;
	public $created_via = 'checkout';
	public $sst_requotes = 0;
	public function get_created_via() { return $this->created_via; }
	public function calculate_totals( $and_taxes = true ) {
		if ( $and_taxes ) {
			do_action( 'woocommerce_order_before_calculate_taxes', array(), $this );
			$item = $this->items[9001];
			$item->set_taxes( array( 'total' => array( 42 => 9.21 ), 'subtotal' => array( 42 => 9.21 ) ) );
			$this->tax = array_sum( $item->get_taxes()['total'] );
			$this->save();
		}
		$this->total = 100.0 + $this->tax;
		$this->save();
		do_action( 'woocommerce_order_after_calculate_totals', $and_taxes, $this );
	}
}

function native_shipping_order( $status = 'pending', $reference = null ) {
	list( $order, $sst, $package ) = paid_shipping_fixture( 'regular', 'v1', true, $reference, new Native_Shipping_Test_Order() );
	$order->tax = 10.0;
	$order->items[9001] = new Native_Shipping_Test_Item( $order->get_id() );
	$order->status = 'processing';
	$sst->update_meta( 'status', $status );
	$order->save();
	return array( $order, $sst, $package );
}

function expect_preserved_native_taxes( $order, $label ) {
	expect_same( 10.0, $order->tax, "$label preserves aggregate tax" );
	expect_same( 110.0, $order->total, "$label preserves the total" );
	expect_same( array( 'total' => array( 1 => 10.0 ), 'subtotal' => array( 1 => 10.0 ) ), $order->items[9001]->get_taxes( 'edit' ), "$label preserves the persisted item taxes" );
}

// Like Composite Products, this REST extension saves before core calculates totals.
add_filter( 'woocommerce_rest_pre_insert_shop_order_object', static function ( $order, $request ) {
	if ( ! empty( $request['pre_save'] ) ) {
		$order->calculate_totals( false );
	}
	return $order;
}, 10, 2 );

SST_Settings::$trigger = 'completed';
foreach ( array( false, true ) as $pre_save ) {
	foreach ( array( 'material', 'cosmetic', 'restore', 'independent' ) as $edit ) {
		list( $order, $sst ) = native_shipping_order( 'material' === $edit ? 'pending' : 'captured', 'independent' === $edit ? SST_Shipping_Destination::INDEPENDENT : null );
		$street = '2 Microsoft Way';
		if ( 'restore' === $edit ) {
			$order->created_via = 'rest-api';
			$order->shipping_address_1 = $street;
			$order->save();
			expect_same( 'captured', $sst->get_shipping_review(), 'Restoration fixture starts with a captured review' );
			$street = '1 Microsoft Way';
		} elseif ( 'cosmetic' === $edit ) {
			$street = '1 MICROSOFT Way';
		}
		$order->shipping_address_1 = $street;
		$request = new ArrayObject( array( 'shipping' => array( 'address_1' => $street ), 'pre_save' => $pre_save ) );
		$order = apply_filters( 'woocommerce_rest_pre_insert_shop_order_object', $order, $request, false );
		expect_same( ! $pre_save, isset( $order->get_changes()['shipping'] ), 'Fixture models pre-insert clearing the shipping changes' );
		$order->calculate_totals( true );
		expect_preserved_native_taxes( $order, "$edit REST update (pre-save " . ( $pre_save ? 'on' : 'off' ) . ')' );
		expect_same( 0, $order->sst_requotes, "$edit suppresses the late SST recalculation" );
		expect_same( 'material' === $edit ? 'pending' : '', $sst->get_shipping_review(), "$edit has the expected review state" );
		if ( 'material' !== $edit ) {
			$order->calculate_totals( true );
			expect_same( 9.21, $order->tax, 'REST shipping protection is consumed before an unrelated calculation on the same object' );
			if ( 'restore' === $edit ) {
				expect_same( 1, $order->sst_requotes, 'An unrelated calculation on a REST-created order can still use SST' );
			}
		}
	}
}

// Aborted REST requests leave no preservation context on a reused order object.
list( $order, $sst ) = native_shipping_order( 'captured' );
$order->shipping_address_1 = '1 MICROSOFT Way';
$request = new ArrayObject( array( 'shipping' => array( 'address_1' => $order->shipping_address_1 ), 'pre_save' => true ) );
$order = apply_filters( 'woocommerce_rest_pre_insert_shop_order_object', $order, $request, false );
$response = new RuntimeException( 'Fixture REST update aborted after pre-insert' );
expect_same( $response, apply_filters( 'rest_request_after_callbacks', $response, array(), $request ), 'REST cleanup returns the original response' );
$order->calculate_totals( true );
expect_same( 9.21, $order->tax, 'An aborted request cannot affect a later calculation' );

list( $order, $sst, $package ) = native_shipping_order();
$sst->update_meta( 'data_import_upload', wp_json_encode( array( 'packages' => array( $package ) ) ) );
$order->delete_meta_data( '_wootax_packages' );
$order->delete_meta_data( '_wootax_shipping_reference' );
$order->save_meta_data();
$order->shipping_postcode = '98109';
$order->calculate_totals( true );
expect_preserved_native_taxes( $order, 'Paid order with only a Data Import journal' );
expect_same( 'pending', $sst->get_shipping_review(), 'Journal evidence detects the discrepancy' );

list( $order, $sst ) = native_shipping_order();
$order->paid = false;
$order->status = 'pending';
$order->shipping_postcode = '98109';
$order->calculate_totals( true );
expect_preserved_native_taxes( $order, 'Same-save reopening while changing shipping' );
expect_same( 'pending', $sst->get_shipping_review(), 'The original paid state is checked before save' );
SST_Settings::$trigger = 'both';

echo "Paid shipping destination regression checks passed (fake API; no external capture).\n";
