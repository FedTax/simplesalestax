<?php

// DEV-10692. Run with php tests/subscription-renewal-tax-regression.php.
// Exercise the registered renewal filter with modeled WooCommerce orders and fixture quotes.
define( 'ABSPATH', __DIR__ . '/' );
define( 'SST_RATE_ID', 77 );
define( 'SST_DEFAULT_FEE_TIC', 10010 );
define( 'SST_SHIPPING_ITEM', 'SHIPPING' );

$filters = array();
$actions = array();
$active_filters = array();
$assertions = 0;

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $filters;
	$filters[ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function apply_filters( $hook, $value, ...$args ) {
	global $filters, $active_filters;
	$callbacks = $filters[ $hook ] ?? array();
	ksort( $callbacks );
	$active_filters[ $hook ] = ( $active_filters[ $hook ] ?? 0 ) + 1;
	try {
		foreach ( $callbacks as $group ) {
			foreach ( $group as list( $callback, $accepted_args ) ) {
				$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
			}
		}
	} finally {
		--$active_filters[ $hook ];
	}
	return $value;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $actions;
	$actions[ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function do_action( $hook, ...$args ) {
	global $actions;
	$callbacks = $actions[ $hook ] ?? array();
	ksort( $callbacks );
	$was_active = ! empty( $GLOBALS['current_actions'][ $hook ] );
	$GLOBALS['current_actions'][ $hook ] = true;
	try {
		foreach ( $callbacks as $group ) {
			foreach ( $group as list( $callback, $accepted_args ) ) {
				$callback( ...array_slice( $args, 0, $accepted_args ) );
			}
		}
	} finally {
		if ( ! $was_active ) {
			unset( $GLOBALS['current_actions'][ $hook ] );
		}
	}
}

function doing_filter( $hook ) {
	global $active_filters;
	return ! empty( $active_filters[ $hook ] );
}

function __( $message ) { return $message; }
function did_action() { return 0; }
function doing_action( $hook ) {
	if ( ! empty( $GLOBALS['scheduled_payment'] ) && 'woocommerce_scheduled_subscription_payment' === $hook ) {
		return true;
	}
	return ! empty( $GLOBALS['current_actions'][ $hook ] );
}
function get_current_user_id() { return $GLOBALS['current_user_id'] ?? 0; }
function get_option( $name, $default = false ) { return $GLOBALS['wp_options'][ $name ] ?? $default; }
function wp_unslash( $value ) { return $value; }
function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['wc_notices'][] = array( $type, $message ); }
function remove_query_arg( $keys ) { return '/my-account/view-subscription/435569/'; }
function wp_safe_redirect( $location ) { $GLOBALS['redirected_to'] = $location; return false; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function sst_get_api_version() { return 'v1'; }
function sst_integration_mode() { return SST_Settings::get( 'data_mover' ) ? 'data_mover' : 'realtime'; }
function wc_get_price_decimals() { return 2; }
function wc_round_tax_total( $value, $precision = null ) { return round( (float) $value, is_null( $precision ) ? wc_get_price_decimals() : (int) $precision ); }
function sst_get_shipping_tic() { return 11010; }
function sst_format_order_items( $items = array() ) { return WC_Subscriptions_Product::$one_time_shipping ? $items : array(); }
function sst_create_package( $package = array() ) { return $package; }
function wcs_order_contains_renewal( $order = null ) { return $order->contains_renewal ?? true; }
function wcs_get_subscription( $id ) { return $GLOBALS['test_subscriptions'][ $id ] ?? null; }
function WC() { return $GLOBALS['mock_wc'] ?? null; }
function TaxCloud() { return new Renewal_Test_Lookup(); }

class WP_Error {
	private $message;
	public function __construct( $code, $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}

class SST_Settings {
	public static $settings = array();
	public static function get( $key, $default = null ) { return self::$settings[ $key ] ?? $default; }
	public static function get_capture_trigger() { return 'both'; }
}

class SST_Logger {
	public static function add() {}
	public static function debug() {}
	public static function order_log() {}
}

class SST_Rate_Limit {
	public function limit_reached() { return SST_Settings::get( 'fixture_rate_limited', false ); }
	public function increment_count() {}
	public function log_limit_reached() {}
}

class SST_Product { public static function get_tic() { return 0; } }
class SST_Shipping { public static function is_local_delivery() { return false; } }
class WC_Cache_Helper { public static function get_transient_version() { return 'fixture'; } }
class WC_Subscriptions_Cart {
	public static $calculation_type = 'none';
	public static function get_calculation_type() { return self::$calculation_type; }
}
class WC_Subscriptions_Product {
	public static $one_time_shipping = false;
	public static function get_trial_length() { return 0; }
	public static function needs_one_time_shipping() { return self::$one_time_shipping; }
}

class Renewal_Test_Lookup {
	public static $responses = array();
	public static $calls = 0;
	public static $requests = array();
	public static $captures = array();

	public function AuthorizedWithCapture( $request ) {
		self::$captures[] = $request->getCartID();
	}

	public function Lookup( $request ) {
		++self::$calls;
		self::$requests[] = $request;
		$response = array_shift( self::$responses );
		if ( $response instanceof Throwable ) {
			throw $response;
		}
		return array( 'fixture-cart' => $response );
	}
}

class Renewal_Test_Item {
	public $id;
	public $type;
	public $total;
	public $needs_shipping = true;
	private $taxes;

	public function __construct( $id, $type, $total, $tax ) {
		$this->id = $id;
		$this->type = $type;
		$this->total = $total;
		$this->set_taxes( array( 'total' => array( 42 => $tax ), 'subtotal' => array( 42 => $tax ) ) );
	}

	public function get_id() { return $this->id; }
	public function get_product() { return $this; }
	public function needs_shipping() { return $this->needs_shipping; }
	public function get_taxes( $context = 'view' ) { return $this->taxes; }
	public function save() {}

	public function set_taxes( $taxes ) {
		$this->taxes = array( 'total' => array_map( 'floatval', $taxes['total'] ) );
		if ( 'line_item' === $this->type ) {
			$this->taxes['subtotal'] = array_map( 'floatval', $taxes['subtotal'] );
		}
	}
}

class WC_Order {
	public function get_changes() { return array(); }
	public $id = 435569;
	public $user_id = 51;
	public $created_via = 'subscription';
	public $paid = false;
	public $last_renewal = null;
	public $dynamic_packages = false;
	public $allow_native_tax_recalc = false;
	public $meta = array( '_wootax_status' => 'captured' );
	public $notes = array();
	public $items;
	public $packages = array();
	public $cart_taxes = array();
	public $shipping_taxes = array();
	public $total;
	public $status = 'pending';
	public $deleted = false;
	public $shipping_country = 'US';
	public $shipping_state = 'TX';
	public $billing_country = '';
	public $billing_postcode = '78701';
	public $assign_ids_on_save = false;
	public function get_total_tax() {
		// WooCommerce NumberUtil normalizes floating-point sums before rounding to cents.
		$tax = array_sum( $this->cart_taxes ) + array_sum( $this->shipping_taxes );
		return round( round( $tax, 6 ), wc_get_price_decimals() );
	}
	public function get_shipping_country() { return $this->shipping_country; }
	public function get_shipping_address_1() { return '100 Fixture Way'; }
	public function get_shipping_address_2() { return ''; }
	public function get_shipping_city() { return 'Austin'; }
	public function get_shipping_state() { return $this->shipping_state; }
	public function get_shipping_postcode() { return '78701'; }
	public function get_billing_country() { return $this->billing_country; }
	public function get_billing_address_1() { return '100 Fixture Way'; }
	public function get_billing_address_2() { return ''; }
	public function get_billing_city() { return 'Austin'; }
	public function get_billing_state() { return 'TX'; }
	public function get_billing_postcode() { return $this->billing_postcode; }
	public function get_user_id() { return $this->user_id; }
	public function get_created_via() { return $this->created_via; }
	public function is_paid() { return $this->paid; }
	public function get_date_paid() { return $this->paid ? '2026-10-20' : null; }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
	public function needs_payment() { return ! $this->paid && 'pending' === $this->status && $this->total > 0; }
	public function get_refunds() { return array(); }
	public function get_last_order( $return = 'ids', $order_types = 'any' ) { return $this->last_renewal; }
	public function update_status( $status, $note ) { $this->status = $status; $this->add_order_note( $note ); }
	public function delete( $force_delete = false ) { $this->deleted = (bool) $force_delete; return true; }

	public function __construct() {
		$this->items = array(
			101 => new Renewal_Test_Item( 101, 'line_item', 100, 9.0 ),
			102 => new Renewal_Test_Item( 102, 'fee', 25, 2.0 ),
			103 => new Renewal_Test_Item( 103, 'shipping', 10, 1.0 ),
		);
		$this->update_taxes();
		$this->calculate_totals( false );
	}

	public function __clone() {
		foreach ( $this->items as $id => $item ) {
			$this->items[ $id ] = clone $item;
		}
	}

	public function get_id() { return $this->id; }
	public function save() {}
	public function get_total_refunded() { return 0; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function add_order_note( $message ) { $this->notes[] = $message; }
	public function get_item( $id, $load = true ) { return $this->items[ $id ]; }
	public function add_item( $item ) { $this->items[ $item->get_id() ] = $item; }
	public function get_shipping_methods() { return $this->get_items( 'shipping' ); }

	public function get_items( $types = 'line_item' ) {
		return array_filter( $this->items, static function ( $item ) use ( $types ) {
			return in_array( $item->type, (array) $types, true );
		} );
	}

	// Model WooCommerce's rate rows separately from the taxes stored on each item,
	// including per-line tax rounding unless round-at-subtotal is enabled.
	public function update_taxes() {
		$this->cart_taxes = $this->shipping_taxes = array();
		$round_at_subtotal = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		foreach ( $this->items as $item ) {
			$totals = 'shipping' === $item->type ? 'shipping_taxes' : 'cart_taxes';
			foreach ( $item->get_taxes()['total'] as $rate => $tax ) {
				$tax_amount = $round_at_subtotal ? (float) $tax : wc_round_tax_total( $tax );
				$this->{$totals}[ $rate ] = ( $this->{$totals}[ $rate ] ?? 0.0 ) + $tax_amount;
			}
		}
	}

	public function calculate_totals( $and_taxes = true ) {
		do_action( 'woocommerce_order_before_calculate_totals', $and_taxes, $this );
		if ( $and_taxes ) {
			if ( ! $this->allow_native_tax_recalc ) {
				throw new RuntimeException( 'The renewal must use the taxes already on its items.' );
			}
			// Model WooCommerce's native calculate_taxes() wiping SST rates when standard WC tax tables are empty.
			foreach ( $this->items as $item ) {
				$item->set_taxes( array( 'total' => array(), 'subtotal' => array() ) );
			}
			$this->update_taxes();
		}
		$this->total = $this->get_total_tax();
		foreach ( $this->items as $item ) {
			$this->total += $item->total;
		}
		$this->total = round( $this->total, wc_get_price_decimals() );
		do_action( 'woocommerce_order_after_calculate_totals', $and_taxes, $this );
	}
}

require dirname( __DIR__ ) . '/includes/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/class-sst-addresses.php';
require getenv( 'SST_ABSTRACT_CART_TEST_FILE' ) ?: dirname( __DIR__ ) . '/includes/abstracts/class-sst-abstract-cart.php';
require getenv( 'SST_ORDER_TEST_FILE' ) ?: dirname( __DIR__ ) . '/includes/class-sst-order.php';
require getenv( 'SST_SUBSCRIPTIONS_TEST_FILE' ) ?: dirname( __DIR__ ) . '/includes/integrations/class-sst-subscriptions.php';

// Supply normalized packages from current order items so post-discount lookups send updated prices.
add_filter( 'wootax_order_packages', static function ( $packages, $order ) {
	if ( ! empty( $order->dynamic_packages ) ) {
		return array( renewal_test_package( $order->items[101], $order->items[102], $order->items[103] ) );
	}
	return $order->packages;
}, 10, 2 );

function renewal_test_package( $product, $fee = null, $shipping = null ) {
	$address = new TaxCloud\Address( '100 Fixture Way', '', 'Austin', 'TX', '78701' );
	return array(
		'origin'      => $address,
		'destination' => $address,
		'contents'    => array( array(
			'key' => $product->id, 'data' => $product, 'product_id' => $product->id,
			'variation_id' => 0, 'quantity' => 1, 'line_total' => $product->total,
			'line_tax' => array_sum( $product->get_taxes()['total'] ),
		) ),
		'fees'        => $fee ? array( $fee->id => (object) array( 'id' => 'fixture-fee', 'amount' => $fee->total, 'tax' => array_sum( $fee->get_taxes()['total'] ) ) ) : array(),
		'shipping'    => $shipping ? (object) array( 'id' => $shipping->id, 'method_id' => 'flat_rate', 'cost' => $shipping->total ) : null,
		'certificate' => null,
		'user'        => array( 'ID' => 51 ),
	);
}

function renewal_expect( $expected, $actual, $label ) {
	global $assertions;
	++$assertions;
	if ( $expected !== $actual ) {
		throw new RuntimeException( $label . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function renewal_fixture( $subscription, $responses, $options = array(), $split = false ) {
	SST_Settings::$settings = array_merge( array( 'tc_id' => 'fixture', 'tc_key' => 'fixture' ), $options );
	Renewal_Test_Lookup::$responses = $responses;
	Renewal_Test_Lookup::$calls = 0;
	Renewal_Test_Lookup::$requests = array();
	$order = clone $subscription;
	$order->packages[] = renewal_test_package( $order->items[101], $order->items[102], $order->items[103] );
	if ( $split ) {
		$order->items[104] = new Renewal_Test_Item( 104, 'line_item', 50, 5.0 );
		$order->packages[] = renewal_test_package( $order->items[104] );
	}
	return $order;
}

function run_renewal( $order, $subscription, $calls, $label, $held = false ) {
	$renewal = apply_filters( 'wcs_renewal_order_created', $order, $subscription );
	renewal_expect( $order, $renewal, "$label returns the same order" );
	renewal_expect( $held ? 'on-hold' : 'pending', $renewal->status, "$label payment status" );
	renewal_expect( $held ? 1 : 0, count( $renewal->notes ), "$label failure note count" );
	renewal_expect( $calls, Renewal_Test_Lookup::$calls, "$label quote count" );
}

$subscription = new WC_Order();
$quote = array( 10.0, 2.5, 1.5 );
$renewal = renewal_fixture( $subscription, array( $quote, $quote ) );
run_renewal( $renewal, $subscription, 1, 'Quoted renewal' );
renewal_expect( array( 'total' => array( SST_RATE_ID => 10.0 ), 'subtotal' => array( SST_RATE_ID => 10.0 ) ), $renewal->items[101]->get_taxes(), 'Quoted product replaces both copied tax arrays' );
renewal_expect( array( SST_RATE_ID => 2.5 ), $renewal->items[102]->get_taxes()['total'], 'Quoted fee replaces the copied rate' );
renewal_expect( array( SST_RATE_ID => 1.5 ), $renewal->items[103]->get_taxes()['total'], 'Quoted shipping replaces the copied rate' );
renewal_expect( array( SST_RATE_ID => 12.5 ), $renewal->cart_taxes, 'Only TaxCloud in order cart tax rows' );
renewal_expect( array( SST_RATE_ID => 1.5 ), $renewal->shipping_taxes, 'Only TaxCloud in order shipping tax rows' );
renewal_expect( 149.0, $renewal->total, 'Gross renewal total includes tax once' );
renewal_expect( 'fixture-cart', ( new SST_Order( $renewal ) )->get_packages()[0]['cart_id'], 'New quote remains available for capture' );
run_renewal( $renewal, $subscription, 2, 'Repeated renewal calculation' );
renewal_expect( 149.0, $renewal->total, 'Repeating calculation does not add tax again' );
renewal_expect( array( 'total' => array( 42 => 9.0 ), 'subtotal' => array( 42 => 9.0 ) ), $subscription->items[101]->get_taxes(), 'Original subscription keeps its item tax arrays' );
renewal_expect( array( 42 => 11.0 ), $subscription->cart_taxes, 'Original subscription keeps its cart tax' );
renewal_expect( array( 42 => 1.0 ), $subscription->shipping_taxes, 'Original subscription keeps its shipping tax' );
renewal_expect( 147.0, $subscription->total, 'Original subscription keeps its gross total' );

$migrated = new WC_Order();
$migrated->items = array(
	101 => new Renewal_Test_Item( 101, 'line_item', 100, 0 ),
	102 => new Renewal_Test_Item( 102, 'fee', 0, 0 ),
	103 => new Renewal_Test_Item( 103, 'shipping', 6.20, 0 ),
);
$migrated->update_taxes();
$migrated->calculate_totals( false );
$renewal = renewal_fixture( $migrated, array( array( 7.00, 0, 0.44 ) ) );
run_renewal( $renewal, $migrated, 1, 'Legacy subscription with zero copied tax' );
renewal_expect( 113.64, $renewal->total, 'Renewal total includes the fresh $7.44 quote before payment' );
renewal_expect( 106.20, $migrated->total, 'Legacy subscription keeps its original total' );

$renewal = renewal_fixture( $subscription, array( array( 0, '0.00', 0.0 ) ) );
run_renewal( $renewal, $subscription, 1, 'Zero quote' );
foreach ( $renewal->items as $item ) {
	renewal_expect( array( SST_RATE_ID => 0.0 ), $item->get_taxes()['total'], 'Explicit zero replaces the copied ' . $item->type . ' rate' );
}
renewal_expect( 135.0, $renewal->total, 'Valid zero quote yields the pretax total' );

WC_Subscriptions_Cart::$calculation_type = 'recurring_total';
$renewal = renewal_fixture( $subscription, array( $quote ) );
run_renewal( $renewal, $subscription, 1, 'Order quote in a recurring-cart request' );
renewal_expect( 'fixture-cart', ( new SST_Order( $renewal ) )->get_packages()[0]['cart_id'], 'Renewal saves its own quote even when a recurring cart is active' );
renewal_expect( false, apply_filters( 'wootax_save_packages_for_capture', true, null ), 'Recurring cart preview still skips capture storage' );
WC_Subscriptions_Cart::$calculation_type = 'none';

$error = new RuntimeException( 'TaxCloud fixture unavailable' );
$renewal = renewal_fixture( $subscription, array( $quote, $error ), array(), true );
run_renewal( $renewal, $subscription, 2, 'One successful and one failed package', true );
renewal_expect( array( SST_RATE_ID => 12.5, 42 => 5.0 ), $renewal->cart_taxes, 'Mixed outcomes rebuild cart tax rows' );
renewal_expect( array( SST_RATE_ID => 1.5 ), $renewal->shipping_taxes, 'Mixed outcomes rebuild shipping tax rows' );
renewal_expect( 204.0, $renewal->total, 'Mixed outcomes charge each package once' );

$renewal = renewal_fixture( $subscription, array( array( 0 => 10.0, 1 => null ) ) );
run_renewal( $renewal, $subscription, 1, 'Incomplete V1 quote', true );
renewal_expect( array( SST_RATE_ID => 10.0 ), $renewal->items[101]->get_taxes()['total'], 'A quoted item is still recalculated' );
renewal_expect( 2.0, $renewal->items[102]->get_taxes()['total'][42] ?? null, 'Null amount preserves the copied fee tax' );
renewal_expect( 1.0, $renewal->items[103]->get_taxes()['total'][42] ?? null, 'Missing amount preserves the copied shipping tax' );
renewal_expect( 148.0, $renewal->total, 'Incomplete quote preserves the tax on unquoted items' );

$renewal = renewal_fixture( $subscription, array( array( 'unavailable', INF, 'invalid' ) ) );
run_renewal( $renewal, $subscription, 1, 'Invalid amounts in V1 quote', true );
renewal_expect( 147.0, $renewal->total, 'Nonnumeric and nonfinite amounts preserve copied taxes' );

foreach ( array(
	'Failed quote' => array( array( $error ), array(), 1 ),
	'Skipped quote' => array( array(), array( 'fixture_rate_limited' => true ), 0 ),
	'Data Import' => array( array(), array( 'data_mover' => true ), 0 ),
	'Disabled integration' => array( array(), array( 'disable_integration' => 'yes' ), 0 ),
	'Unconfigured integration' => array( array(), array( 'tc_key' => '' ), 0 ),
) as $label => list( $responses, $options, $calls ) ) {
	$renewal = renewal_fixture( $subscription, $responses, $options );
	run_renewal( $renewal, $subscription, $calls, $label, in_array( $label, array( 'Failed quote', 'Skipped quote' ), true ) );
	renewal_expect( 11.0, $renewal->cart_taxes[42] ?? null, "$label preserves copied cart tax" );
	renewal_expect( 1.0, $renewal->shipping_taxes[42] ?? null, "$label preserves copied shipping tax" );
	renewal_expect( 147.0, $renewal->total, "$label preserves gross total" );
}

// DEV-10907: extensions sometimes treat the WCS filter as an action and omit the return.
$drop_order = static function ( $order ) {
	$order->update_meta_data( 'extension_ran', true );
};
add_filter( 'wcs_renewal_order_created', $drop_order );
$scheduled_payment = true;
$renewal = renewal_fixture( $migrated, array( array( 7.00, 0, 0.44 ) ) );
run_renewal( $renewal, $migrated, 1, 'Scheduled renewal after a missing filter return' );
renewal_expect( true, $renewal->get_meta( 'extension_ran' ), 'Changes to the original order survive' );
renewal_expect( 113.64, $renewal->total, 'Scheduled payment includes fresh tax after a missing return' );
renewal_expect( true, ( new SST_Order( $renewal ) )->do_capture(), 'Recovered renewal captures successfully' );
renewal_expect( false, ( new SST_Order( $renewal ) )->do_capture(), 'Duplicate capture trigger is ignored' );
renewal_expect( array( 'fixture-cart' ), Renewal_Test_Lookup::$captures, 'Only the quoted cart was captured once' );

// The scheduled action must stop before WCS can dispatch the gateway or auto-complete a zero total.
$renewal = renewal_fixture( $subscription, array( $error ) );
try {
	apply_filters( 'wcs_renewal_order_created', $renewal, $subscription );
	throw new LogicException( 'Failed scheduled renewal reached payment dispatch' );
} catch ( RuntimeException $ex ) {
	renewal_expect( 'on-hold', $renewal->status, 'Failed scheduled renewal stays on hold' );
}
$scheduled_payment = false;
unset( $filters['wcs_renewal_order_created'][10] );
Renewal_Test_Lookup::$responses = array( $quote );
( new SST_Order( $renewal, true ) )->calculate_renewal_totals();
renewal_expect( 149.0, $renewal->total, 'A successful recalculation repairs the existing renewal' );
renewal_expect( 'on-hold', $renewal->status, 'Recalculating a held renewal does not take payment' );

// V3 returns unrounded sub-cent line tax amounts while WooCommerce rounds each line
// by default (and at subtotal only when woocommerce_tax_round_at_subtotal is yes).
$subcent_quote = array( 0.825, 0.825, 0.825 );
$renewal = renewal_fixture( $subscription, array( $subcent_quote ) );
run_renewal( $renewal, $subscription, 1, 'Sub-cent V3 quote with per-line rounding' );
renewal_expect( 2.49, $renewal->get_total_tax(), 'WooCommerce per-line rounding yields 3 x 0.83' );
renewal_expect( 137.49, $renewal->total, 'Sub-cent per-line renewal total matches rounded tax' );

$v3_fixture_quote = array( array( 2.03125, 2.03125, 2.03125 ), array( 2.03125 ) );
$renewal = renewal_fixture( $subscription, $v3_fixture_quote, array(), true );
run_renewal( $renewal, $subscription, 2, 'Sub-cent V3 fixture quote rounding down per line' );
renewal_expect( 8.12, $renewal->get_total_tax(), 'WooCommerce per-line rounding yields 4 x 2.03' );

$GLOBALS['wp_options']['woocommerce_tax_round_at_subtotal'] = 'yes';
$renewal = renewal_fixture( $subscription, array( $subcent_quote ) );
run_renewal( $renewal, $subscription, 1, 'Sub-cent V3 quote with subtotal rounding' );
renewal_expect( 2.48, $renewal->get_total_tax(), 'Subtotal rounding yields round(2.475, 2)' );
renewal_expect( 137.48, $renewal->total, 'Sub-cent subtotal-rounded renewal total matches' );
unset( $GLOBALS['wp_options']['woocommerce_tax_round_at_subtotal'] );

// International and no-country renewals outside TaxCloud's US coverage keep WooCommerce's own taxes.
foreach ( array(
	'International renewal' => array( 'CA', 'CA', false ),
	'No-country renewal'    => array( '', '', false ),
	'US billing with missing packages' => array( '', 'US', true ),
) as $label => list( $shipping_country, $billing_country, $held ) ) {
	$order = renewal_fixture( $subscription, array() );
	$order->packages = array();
	$order->shipping_country = $shipping_country;
	$order->billing_country = $billing_country;
	run_renewal( $order, $subscription, 0, $label, $held );
}

// WCS 9.5+ Health Check calls WC_Subscriptions_Manager::process_renewal() directly
// under wp_ajax_wcs_health_check_tool_call inside a try/catch; rethrowing stops
// zero-total auto-completion and surfaces failure instead of marking resolved.
$GLOBALS['current_actions']['wp_ajax_wcs_health_check_tool_call'] = true;
$renewal = renewal_fixture( $subscription, array( $error ) );
try {
	apply_filters( 'wcs_renewal_order_created', $renewal, $subscription );
	throw new LogicException( 'Failed Health Check renewal reached process_renewal completion' );
} catch ( RuntimeException $ex ) {
	renewal_expect( 'on-hold', $renewal->status, 'Failed Health Check renewal stays on hold' );
	renewal_expect( false, $renewal->deleted, 'Failed Health Check renewal keeps the held order for review' );
}
unset( $GLOBALS['current_actions']['wp_ajax_wcs_health_check_tool_call'] );

// Modal early renewal calls trigger_gateway_renewal_payment_hook() right after
// wcs_create_renewal_order(); discard the uncharged order and abort before payment.
add_filter( 'wcs_renewal_order_created', $drop_order );
$GLOBALS['current_actions']['wp_loaded'] = true;
$_GET['process_early_renewal'] = '1';
$_GET['subscription_id'] = (string) $subscription->get_id();
$_GET['wcs_nonce'] = 'fixture-nonce';

$GLOBALS['wc_notices'] = array();
$GLOBALS['redirected_to'] = null;
$renewal = renewal_fixture( $subscription, array( $quote ) );
run_renewal( $renewal, $subscription, 1, 'Successful modal early renewal proceeds normally' );
renewal_expect( false, $renewal->deleted, 'Successful modal early renewal keeps the order' );
renewal_expect( null, $GLOBALS['redirected_to'], 'Successful modal early renewal does not redirect early' );

$GLOBALS['wc_notices'] = array();
$GLOBALS['redirected_to'] = null;
$renewal = renewal_fixture( $subscription, array( $error ) );
try {
	apply_filters( 'wcs_renewal_order_created', $renewal, $subscription );
	throw new LogicException( 'Failed modal early renewal reached gateway payment' );
} catch ( RuntimeException $ex ) {
	renewal_expect( true, $renewal->deleted, 'Failed modal early renewal deletes the uncharged order' );
	renewal_expect( 'pending', $renewal->status, 'Failed modal early renewal avoids on-hold status email' );
	renewal_expect( 1, count( $GLOBALS['wc_notices'] ), 'Failed modal early renewal records a customer notice' );
	renewal_expect( 'error', $GLOBALS['wc_notices'][0][0], 'Failed modal early renewal notice is an error' );
	renewal_expect( '/my-account/view-subscription/435569/', $GLOBALS['redirected_to'], 'Failed modal early renewal redirects back to subscription' );
}

// A different subscription ID in the query string must not trigger modal early-renewal deletion.
$_GET['subscription_id'] = '999999';
$GLOBALS['wc_notices'] = array();
$GLOBALS['redirected_to'] = null;
$renewal = renewal_fixture( $subscription, array( $error ) );
run_renewal( $renewal, $subscription, 1, 'Unrelated subscription during wp_loaded stays on hold', true );
renewal_expect( false, $renewal->deleted, 'Unrelated subscription renewal is not deleted' );
renewal_expect( null, $GLOBALS['redirected_to'], 'Unrelated subscription renewal does not redirect' );
unset( $GLOBALS['current_actions']['wp_loaded'], $_GET['process_early_renewal'], $_GET['subscription_id'], $_GET['wcs_nonce'] );
unset( $filters['wcs_renewal_order_created'][10] );

// WCS also allows a filter to replace the renewal order before tax calculation.
$original = renewal_fixture( $subscription, array() );
$replacement = renewal_fixture( $migrated, array( array( 7.00, 0, 0.44 ) ) );
add_filter( 'wcs_renewal_order_created', static function () use ( $replacement ) {
	return $replacement;
}, 50 );
renewal_expect( $replacement, apply_filters( 'wcs_renewal_order_created', $original, $subscription ), 'Valid replacement order wins' );
renewal_expect( 113.64, $replacement->total, 'Late calculation taxes the replacement' );
renewal_expect( 'captured', $original->get_meta( '_wootax_status' ), 'Unused original order was untouched' );
unset( $filters['wcs_renewal_order_created'][50] );

// A callback can create another renewal before returning to the outer filter.
$outer = renewal_fixture( $subscription, array() );
$inner = renewal_fixture( $migrated, array( array( 7.00, 0, 0.44 ), $quote ) );
add_filter( 'wcs_renewal_order_created', static function ( $order ) use ( $outer, $inner, $migrated ) {
	if ( $order === $outer ) {
		run_renewal( $inner, $migrated, 1, 'Nested renewal' );
	}
	return false;
} );
run_renewal( $outer, $subscription, 2, 'Outer renewal' );
renewal_expect( 113.64, $inner->total, 'Nested renewal keeps its own quote' );
renewal_expect( 149.0, $outer->total, 'Outer renewal keeps its own quote' );
unset( $filters['wcs_renewal_order_created'][10] );

// An extension can retry the same subscription and catch an exception before the final tax calculation.
$inner = renewal_fixture( $migrated, array() );
$outer = renewal_fixture( $subscription, array( $quote ) );
add_filter( 'wcs_renewal_order_created', static function ( $order, $subscription ) use ( $inner ) {
	if ( $order === $inner ) {
		throw new DomainException( 'Interrupted nested renewal' );
	}
	try {
		apply_filters( 'wcs_renewal_order_created', $inner, $subscription );
	} catch ( DomainException $ex ) {
		return null;
	}
}, 10, 2 );
run_renewal( $outer, $subscription, 1, 'Outer renewal after interrupted nested renewal' );
renewal_expect( 149.0, $outer->total, 'Only the outer renewal gets the quote' );
renewal_expect( 'captured', $inner->get_meta( '_wootax_status' ), 'Interrupted renewal stays untouched' );
unset( $filters['wcs_renewal_order_created'][10] );

renewal_expect( null, apply_filters( 'wcs_renewal_order_created', null, $subscription ), 'Missing order cannot reuse a previous renewal' );

$order = renewal_fixture( $subscription, array( $quote ) );
$order->meta['_wootax_status'] = 'pending';
$sst_order = new SST_Order( $order );
renewal_expect( true, $sst_order->calculate_taxes(), 'Ordinary order recalculation still succeeds' );
renewal_expect( array( 42 => 11.0, SST_RATE_ID => 12.5 ), $order->cart_taxes, 'Ordinary order recalculation retains its manual cart rates' );
renewal_expect( array( 42 => 1.0, SST_RATE_ID => 1.5 ), $order->shipping_taxes, 'Ordinary order recalculation retains its manual shipping rates' );

// DEV-10672: A custom renewal discount plugin hooked on wcs_renewal_order_created at
// priority 999 (past the old priority 100) runs before SST at PHP_INT_MAX, even when
// the plugin calls calculate_totals( true ) which wipes WC taxes. Only 1 lookup runs.
$discounted_quote = array( 4.0, 2.5, 1.5 );
$renewal = renewal_fixture( $subscription, array( $discounted_quote ) );
$renewal->id = 435601;
$renewal->dynamic_packages = true;
$renewal->allow_native_tax_recalc = true;
$discount_at_999 = static function ( $order ) {
	if ( 435601 === $order->get_id() ) {
		$order->items[101]->total = 40.0;
		$order->calculate_totals( true );
	}
	return $order;
};
add_filter( 'wcs_renewal_order_created', $discount_at_999, 999, 1 );
run_renewal( $renewal, $subscription, 1, 'Custom discount plugin at priority 999 runs before SST with single lookup' );
renewal_expect( 40.0, (float) Renewal_Test_Lookup::$requests[0]->getCartItems()[0]->getPrice(), 'TaxCloud quoted the discounted $40 item price' );
renewal_expect( 8.0, $renewal->get_total_tax(), 'Discounted renewal receives TaxCloud tax after plugin calculate_totals(true)' );
renewal_expect( 83.0, $renewal->total, 'Discounted renewal total equals $40 + $25 + $10 + $8 tax' );
renewal_expect( true, ( new SST_Order( $renewal, true ) )->has_valid_renewal_quote(), 'Saved fingerprint matches discounted renewal' );

// DEV-10907 + DEV-10672: a late discount callback changes the order but omits its return.
$renewal = renewal_fixture( $subscription, array( $discounted_quote ) );
$renewal->id = 435702;
$renewal->dynamic_packages = true;
$renewal->allow_native_tax_recalc = true;
add_filter( 'wcs_renewal_order_created', static function ( $order ) {
	$order->items[101]->total = 40.0;
	$order->calculate_totals( true );
}, 1000 );
run_renewal( $renewal, $subscription, 1, 'Late discount without a filter return' );
unset( $filters['wcs_renewal_order_created'][1000] );
renewal_expect( 40.0, (float) Renewal_Test_Lookup::$requests[0]->getCartItems()[0]->getPrice(), 'Recovered order uses the discounted item price' );
$subscription->last_renewal = $renewal;
do_action( 'woocommerce_scheduled_subscription_payment', $subscription );
renewal_expect( 83.0, $renewal->total, 'Recovered renewal includes the discount and tax before payment' );
renewal_expect( 1, Renewal_Test_Lookup::$calls, 'Pre-payment check reuses the recovered quote' );
$subscription->last_renewal = null;

// A pricing callback can change a line in SST's own calculate_totals(false) pass.
add_action( 'woocommerce_order_before_calculate_totals', static function ( $and_taxes, $order ) {
	if ( ! $and_taxes && 435700 === $order->get_id() ) {
		$order->items[101]->total = 40.0;
	}
}, 10, 2 );
$renewal = renewal_fixture( $subscription, array( $quote, $discounted_quote ) );
$renewal->id = 435700;
$renewal->dynamic_packages = true;
$scheduled_payment = true;
try {
	run_renewal( $renewal, $subscription, 2, 'Scheduled renewal discounted in the totals hook' );
} finally {
	$scheduled_payment = false;
}
renewal_expect( 40.0, (float) Renewal_Test_Lookup::$requests[1]->getCartItems()[0]->getPrice(), 'Retry quotes the discounted $40 item' );
renewal_expect( 8.0, $renewal->get_total_tax(), 'The discounted renewal uses the new quote tax' );
renewal_expect( 83.0, $renewal->total, 'The gateway total uses the discounted price and tax' );
renewal_expect( true, ( new SST_Order( $renewal, true ) )->has_valid_renewal_quote(), 'The final quote matches the discounted order' );

add_action( 'woocommerce_order_before_calculate_totals', static function ( $and_taxes, $order ) {
	if ( ! $and_taxes && 435701 === $order->get_id() ) {
		$order->items[101]->total -= 10.0;
	}
}, 10, 2 );
$renewal = renewal_fixture( $subscription, array( $quote, array( 9.0, 2.5, 1.5 ) ) );
$renewal->id = 435701;
$renewal->dynamic_packages = true;
run_renewal( $renewal, $subscription, 2, 'Renewal with pricing that keeps changing stops after one retry', true );
renewal_expect( array(), ( new SST_Order( $renewal, true ) )->get_packages(), 'A quote for unstable pricing is discarded before capture' );

// DEV-10672: A plugin running AFTER SST (same PHP_INT_MAX priority or later hook) that
// discounts the renewal and calls calculate_totals( true ) triggers immediate TaxCloud
// re-quoting via woocommerce_order_after_calculate_totals instead of leaving $0 tax.
$renewal = renewal_fixture( $subscription, array( $quote, $discounted_quote ) );
$renewal->id = 435602;
$renewal->dynamic_packages = true;
$renewal->allow_native_tax_recalc = true;
$late_discount = static function ( $order ) {
	if ( 435602 === $order->get_id() ) {
		$order->items[101]->total = 40.0;
		$order->calculate_totals( true );
	}
	return $order;
};
add_filter( 'wcs_renewal_order_created', $late_discount, PHP_INT_MAX, 1 );
run_renewal( $renewal, $subscription, 2, 'Late discount plugin after SST at PHP_INT_MAX re-quotes automatically' );
renewal_expect( 40.0, (float) Renewal_Test_Lookup::$requests[1]->getCartItems()[0]->getPrice(), 'Re-quote sends updated $40 discounted price' );
renewal_expect( 8.0, $renewal->get_total_tax(), 'Re-quote restores TaxCloud tax after WC native tax wipe' );
renewal_expect( 83.0, $renewal->total, 'Late-discounted renewal total includes fresh TaxCloud tax' );

// DEV-10672: A plugin that modifies the renewal between prepare_renewal (priority 1) and
// gateway payment (priority 10) WITHOUT calculate_totals( true ) (e.g., calculate_totals( false )
// even on a $0-tax quote) is caught at priority 9 before gateway dispatch.
$renewal = renewal_fixture( $subscription, array( array( 0.0, 0.0, 0.0 ), $discounted_quote ) );
$renewal->id = 435603;
$renewal->dynamic_packages = true;
run_renewal( $renewal, $subscription, 1, 'Initial $0 renewal quote before scheduled payment' );
$subscription->last_renewal = $renewal;
$GLOBALS['test_subscriptions'][ $subscription->get_id() ] = $subscription;

// Unmodified renewal incurs zero extra lookups at priority 9.
do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() );
renewal_expect( 1, Renewal_Test_Lookup::$calls, 'Unmodified renewal skips redundant pre-payment lookup' );

// Post-creation price mutation without calculate_totals(true) invalidates fingerprint and re-quotes before payment.
$renewal->items[101]->total = 40.0;
$renewal->calculate_totals( false );
renewal_expect( false, ( new SST_Order( $renewal, true ) )->has_valid_renewal_quote(), 'Post-quote price change invalidates saved renewal fingerprint even when tax is $0' );
do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() );
renewal_expect( 2, Renewal_Test_Lookup::$calls, 'Pre-payment guard re-quotes mutated renewal before gateway runs' );
renewal_expect( 40.0, (float) Renewal_Test_Lookup::$requests[1]->getCartItems()[0]->getPrice(), 'Pre-payment re-quote sends discounted $40 price' );
renewal_expect( 8.0, $renewal->get_total_tax(), 'Pre-payment re-quote applies fresh TaxCloud tax' );
renewal_expect( 83.0, $renewal->total, 'Pre-payment re-quote updates payable total before gateway runs' );

// If pre-payment re-quoting fails during scheduled payment, hold the order and throw to stop gateway dispatch.
$renewal = renewal_fixture( $subscription, array( $quote, $error ) );
$renewal->id = 435604;
$renewal->dynamic_packages = true;
run_renewal( $renewal, $subscription, 1, 'Initial renewal before failed pre-payment re-quote' );
$renewal->items[101]->total = 40.0;
$renewal->calculate_totals( false );
$subscription->last_renewal = $renewal;
try {
	do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() );
	throw new LogicException( 'Failed pre-payment re-quote reached gateway dispatch' );
} catch ( RuntimeException $ex ) {
	renewal_expect( 'on-hold', $renewal->status, 'Failed pre-payment re-quote puts renewal on hold' );
	renewal_expect( '', $renewal->get_meta( '_wootax_renewal_quote_hash' ), 'Failed pre-payment re-quote clears stale quote hash' );
}

// Paid renewals and checkout/store-api orders are never re-quoted by calculate_totals(true).
$paid_renewal = renewal_fixture( $subscription, array( $quote ) );
$paid_renewal->id = 435605;
$paid_renewal->meta['_wootax_status'] = 'pending';
$paid_renewal->paid = true;
$paid_renewal->allow_native_tax_recalc = true;
$paid_renewal->calculate_totals( true );
renewal_expect( 0, Renewal_Test_Lookup::$calls, 'Paid renewal ignores calculate_totals(true)' );

$store_api_order = renewal_fixture( $subscription, array( $quote ) );
$store_api_order->id = 435606;
$store_api_order->meta['_wootax_status'] = 'pending';
$store_api_order->created_via = 'store-api';
$store_api_order->allow_native_tax_recalc = true;
$store_api_order->calculate_totals( true );
renewal_expect( 0, Renewal_Test_Lookup::$calls, 'Store API checkout order ignores renewal after_calculate_totals hook' );

// Copied renewal metadata excludes the parent order's renewal fingerprints.
$source_meta = array(
	'_sst_shipping_address_verification' => array( 'status' => 'verified' ),
	'_wootax_renewal_quote_hash'          => 'stale-parent-hash',
	'_wootax_renewal_capture_hash'        => 'stale-parent-capture-hash',
	'_wootax_shipping_reference'         => 'stale-parent-reference',
	'_wootax_shipping_review'            => 'captured',
	'_wootax_shipping_review_noted'      => 'captured',
	'_wootax_packages'                    => serialize( array( array( 'cart_id' => 'old-parent-cart', 'sst_shipping_ref' => 'v1:' . str_repeat( 'a', 64 ) ) ) ),
	'_wootax_status'                      => 'captured',
	'_wootax_data_import_upload'          => '{"packages":[]}',
	'keep_me'                             => 'yes',
);
foreach ( array( 'subscription', 'parent', 'renewal_order', 'resubscribe_order' ) as $copy_type ) {
	$copied_meta = apply_filters( "wc_subscriptions_{$copy_type}_data", $source_meta );
	renewal_expect( array( 'keep_me' => 'yes' ), $copied_meta, "$copy_type copy strips TaxCloud reporting state and verification metadata" );
}

// One-time-shipping renewal packages use the order's customer ID, not get_current_user_id().
$GLOBALS['current_user_id'] = 99999;
WC_Subscriptions_Product::$one_time_shipping = true;
$one_time_order = renewal_fixture( $subscription, array() );
$one_time_order->user_id = 29207;
$no_ship_packages = apply_filters( 'wootax_order_packages_before_split', array(), $one_time_order );
renewal_expect( 1, count( $no_ship_packages ), 'One-time-shipping renewal creates a no-ship package' );
renewal_expect( 'independent', $no_ship_packages[0]['sst_shipping_ref'], 'One-time-shipping packages are independent of shipping edits' );
renewal_expect( true, $no_ship_packages[0]['sst_uses_billing'], 'One-time-shipping packages still validate billing inputs' );
renewal_expect( 29207, $no_ship_packages[0]['user']['ID'], 'No-ship renewal package preserves order customer ID over current user' );
WC_Subscriptions_Product::$one_time_shipping = false;
$GLOBALS['current_user_id'] = 0;

// Renewal quote fingerprint must be identical across PHP SAPIs with different
// serialize_precision settings (e.g., PHP-FPM 17 vs WP-CLI/Cron -1 for 35.99).
$prev_precision = ini_get( 'serialize_precision' );
try {
	ini_set( 'serialize_precision', '17' );
	$cross_sapi_renewal = renewal_fixture( $subscription, array( array( 3.74, 0.0, 0.0 ) ) );
	$cross_sapi_renewal->id = 435607;
	$cross_sapi_renewal->items[101]->total = 35.99;
	$cross_sapi_renewal->dynamic_packages = true;
	run_renewal( $cross_sapi_renewal, $subscription, 1, 'Renewal quoted under serialize_precision=17 succeeds' );

	ini_set( 'serialize_precision', '-1' );
	renewal_expect(
		true,
		( new SST_Order( $cross_sapi_renewal, true ) )->has_valid_renewal_quote(),
		'Renewal quote fingerprint remains valid across serialize_precision 17 and -1'
	);
} finally {
	if ( false !== $prev_precision ) {
		ini_set( 'serialize_precision', (string) $prev_precision );
	}
}

// Unsaved items assigned database IDs during save() must not invalidate the renewal quote fingerprint.
$unsaved_item_renewal = renewal_fixture( $subscription, array( $quote ) );
$unsaved_item_renewal->id = 435608;
$unsaved_fee = new Renewal_Test_Item( 0, 'fee', -5.0, 0.0 );
$unsaved_item_renewal->items[0] = $unsaved_fee;
run_renewal( $unsaved_item_renewal, $subscription, 1, 'Renewal with unsaved fee item quotes cleanly' );
$unsaved_fee->id = 9999;
unset( $unsaved_item_renewal->items[0] );
$unsaved_item_renewal->items[9999] = $unsaved_fee;
renewal_expect(
	true,
	( new SST_Order( $unsaved_item_renewal, true ) )->has_valid_renewal_quote(),
	'Persisting an unsaved item ID does not invalidate the renewal quote fingerprint'
);

// Billing address changes on a virtual renewal (with virtual split enabled) DO invalidate the quote hash,
// while billing-only changes on a physical renewal do NOT invalidate it.
$virtual_renewal = renewal_fixture( $subscription, array( $quote ) );
$virtual_renewal->id = 435609;
$virtual_renewal->items[101]->needs_shipping = false;
run_renewal( $virtual_renewal, $subscription, 1, 'Virtual renewal quotes cleanly' );
$virtual_renewal->billing_postcode = '78702';
renewal_expect(
	false,
	( new SST_Order( $virtual_renewal, true ) )->has_valid_renewal_quote(),
	'Billing postcode change on virtual renewal invalidates quote hash'
);

$physical_renewal = renewal_fixture( $subscription, array( $quote ) );
$physical_renewal->id = 435614;
run_renewal( $physical_renewal, $subscription, 1, 'Physical renewal quotes cleanly' );
$physical_renewal->billing_postcode = '78702';
renewal_expect(
	true,
	( new SST_Order( $physical_renewal, true ) )->has_valid_renewal_quote(),
	'Billing postcode change on physical renewal does not invalidate quote hash'
);

// Cancelled, trashed, and draft renewal orders are locked and ignored by calculate_totals(true).
foreach ( array( 'cancelled', 'trash', 'auto-draft', 'checkout-draft' ) as $locked_status ) {
	$locked_renewal = renewal_fixture( $subscription, array( $quote ) );
	$locked_renewal->id = 435610;
	$locked_renewal->status = $locked_status;
	$locked_renewal->meta['_wootax_status'] = 'pending';
	$locked_renewal->allow_native_tax_recalc = true;
	$locked_renewal->calculate_totals( true );
	renewal_expect( 0, Renewal_Test_Lookup::$calls, "Inactive ($locked_status) renewal ignores calculate_totals(true)" );
	renewal_expect( $locked_status, $locked_renewal->status, "Inactive ($locked_status) renewal keeps its status" );
}

// Active Store API checkout (e.g. WCS_Cart_Renewal reusing an existing subscription renewal) and
// REST API rest-api orders are skipped by recalc_taxes_after_renewal_totals().
$GLOBALS['mock_wc'] = new class {
	public $store_api = true;
	public $rest_api  = false;
	public function is_store_api_request() { return $this->store_api; }
	public function is_rest_api_request() { return $this->rest_api; }
};
$reused_store_api_renewal = renewal_fixture( $subscription, array( $quote ) );
$reused_store_api_renewal->id = 435611;
$reused_store_api_renewal->created_via = 'subscription';
$reused_store_api_renewal->meta['_wootax_status'] = 'pending';
$reused_store_api_renewal->allow_native_tax_recalc = true;
$reused_store_api_renewal->calculate_totals( true );
renewal_expect( 0, Renewal_Test_Lookup::$calls, 'Store API request skips renewal after_calculate_totals even when created_via is subscription' );

$GLOBALS['mock_wc']->store_api = false;
$GLOBALS['mock_wc']->rest_api  = true;
$rest_renewal = renewal_fixture( $subscription, array( $quote ) );
$rest_renewal->id = 435612;
$rest_renewal->created_via = 'rest-api';
$rest_renewal->meta['_wootax_status'] = 'pending';
$rest_renewal->allow_native_tax_recalc = true;
$rest_renewal->calculate_totals( true );
renewal_expect( 0, Renewal_Test_Lookup::$calls, 'REST API rest-api renewal skips duplicate priority-20 recalculation' );
$GLOBALS['mock_wc'] = null;

// A 100%-discounted pending renewal ($0 total, needs_payment() === false) mutated before priority 10
// is still re-quoted at priority 9 so stale pre-discount quotes are replaced.
$free_discounted = renewal_fixture( $subscription, array( $quote, array( 0.0, 0.0, 0.0 ) ) );
$free_discounted->id = 435613;
$free_discounted->dynamic_packages = true;
run_renewal( $free_discounted, $subscription, 1, 'Initial taxable renewal before 100% discount mutation' );
$free_discounted->items[101]->total = 0.0;
$free_discounted->items[102]->total = 0.0;
$free_discounted->items[103]->total = 0.0;
$free_discounted->cart_taxes = array();
$free_discounted->shipping_taxes = array();
$free_discounted->calculate_totals( false );
renewal_expect( false, $free_discounted->needs_payment(), '100%-discounted $0 renewal reports needs_payment() false' );
$subscription->last_renewal = $free_discounted;
$GLOBALS['test_subscriptions'][ $subscription->get_id() ] = $subscription;
do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() );
renewal_expect( 2, Renewal_Test_Lookup::$calls, 'Pre-payment guard re-quotes 100%-discounted $0 pending renewal' );
renewal_expect( true, ( new SST_Order( $free_discounted, true ) )->has_valid_renewal_quote(), '100%-discounted $0 renewal finishes with valid matching quote' );

// WCS persists copied data before firing wcs_renewal_order_created. Orders
// created for resubscription instead go through the usual new quote lifecycle.
function SST() { return (object) array( 'version' => 'fixture' ); }
function wc_get_is_paid_statuses() { return array( 'processing', 'completed' ); }
require dirname( __DIR__ ) . '/includes/class-sst-order-controller.php';
$GLOBALS['mock_wc'] = new class() {
	public function is_rest_api_request() { return false; }
	public function is_store_api_request() { return false; }
};

class Renewal_Copy_Test_Order extends WC_Order {
	public $meta = array();
	public $contains_renewal = true;
	public $shipping_postcode = '78701';
	private $previous_postcode = '78701';

	public function get_type() { return 'shop_order'; }
	public function get_shipping_postcode() { return $this->shipping_postcode; }
	public function get_changes() {
		return $this->previous_postcode === $this->shipping_postcode ? array() : array( 'shipping' => array( 'postcode' => $this->shipping_postcode ) );
	}
	public function get_base_data() {
		return array( 'status' => $this->status, 'shipping' => array( 'country' => 'US', 'postcode' => $this->previous_postcode ) );
	}
	public function save() {
		do_action( 'woocommerce_before_order_object_save', $this );
		$this->previous_postcode = $this->shipping_postcode;
		do_action( 'woocommerce_after_order_object_save', $this );
	}
	public function save_meta_data() {}
}

add_filter( 'wootax_order_packages', static function ( $packages, $order ) {
	if ( $order instanceof Renewal_Copy_Test_Order ) {
		foreach ( $packages as &$package ) {
			$package['destination'] = new TaxCloud\Address( '100 Fixture Way', '', 'Austin', 'TX', $order->get_shipping_postcode() );
			$package['sst_shipping_ref'] = SST_Shipping_Destination::reference( array(
				'country' => 'US', 'state' => 'TX', 'city' => 'Austin', 'address' => '100 Fixture Way', 'postcode' => $order->get_shipping_postcode(),
			) );
		}
		unset( $package );
	}
	return $packages;
}, 20, 2 );

$previous_shipping = array( 'country' => 'US', 'state' => 'TX', 'city' => 'Austin', 'address' => '100 Fixture Way', 'postcode' => '78701' );
$old_reference = SST_Shipping_Destination::reference( $previous_shipping );
$legacy_subscription = new Renewal_Copy_Test_Order();
$legacy_subscription->shipping_postcode = '78702';
$legacy_subscription->meta = array(
	'_wootax_packages' => serialize( array( array( 'cart_id' => 'parent-cart', 'cart_items' => array(), 'sst_shipping_ref' => $old_reference ) ) ),
	'_wootax_status' => 'captured',
	'_wootax_data_import_upload' => wp_json_encode( array( 'packages' => array( array( 'sst_shipping_ref' => $old_reference ) ) ) ),
);

foreach ( array( 'renewal_order', 'resubscribe_order' ) as $copy_type ) {
	$is_renewal = 'renewal_order' === $copy_type;
	// Also model an uncaptured parent quote inherited by resubscription.
	$legacy_subscription->meta['_wootax_status'] = $is_renewal ? 'captured' : 'pending';
	$child = renewal_fixture( new Renewal_Copy_Test_Order(), array( $quote ) );
	$child->id = $is_renewal ? 435614 : 435615;
	$child->contains_renewal = $is_renewal;
	$child->shipping_postcode = $legacy_subscription->shipping_postcode;
	$child->meta = apply_filters( "wc_subscriptions_{$copy_type}_data", $legacy_subscription->meta, $child, $legacy_subscription );
	$child->save();

	$sst = new SST_Order( $child );
	renewal_expect( '', $sst->get_shipping_review(), "$copy_type initial save has no false shipping review" );
	renewal_expect( array(), $child->notes, "$copy_type initial save has no false review note" );
	renewal_expect( array(), $sst->get_packages(), "$copy_type starts without the parent's quote" );
	renewal_expect( '', $sst->get_meta( 'data_import_upload' ), "$copy_type starts without the parent's upload journal" );

	if ( $is_renewal ) {
		run_renewal( $child, $legacy_subscription, 1, 'Renewal after copying a subscription with edited shipping' );
	} else {
		renewal_expect( true, $sst->calculate_taxes(), 'The resubscribe order can quote its own shipping address' );
	}
	renewal_expect( SST_Shipping_Destination::reference( array_replace( $previous_shipping, array( 'postcode' => '78702' ) ) ), $sst->get_meta( 'shipping_reference' ), "$copy_type gets a fresh reference for its own address" );
	$child->paid = true;
	$child->status = 'processing';
	$child->save();
	renewal_expect( true, $sst->do_capture(), "$copy_type reports the fresh quote" );
	renewal_expect( 'fixture-cart', end( Renewal_Test_Lookup::$captures ), "$copy_type captures its own cart ID" );
	renewal_expect( array(), $child->notes, "$copy_type never creates a false shipping note" );
}

echo "Subscription renewal tax regression checks passed ($assertions assertions).\n";
