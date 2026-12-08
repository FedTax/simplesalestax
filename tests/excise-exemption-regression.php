<?php
/** INT-1701: php tests/excise-exemption-regression.php. No external requests. */

define( 'ABSPATH', __DIR__ . '/' );
define( 'SST_PLUGIN_BASENAME', 'simple-sales-tax/simple-sales-tax.php' );
define( 'SST_DEFAULT_SHIPPING_TIC', '11010' );

$test_actions         = array();
$test_roles           = array(
	'administrator' => array( 'name' => 'Administrator', 'capabilities' => array( 'read' => true ) ),
	'customer'      => array( 'name' => 'Customer', 'capabilities' => array( 'read' => true ) ),
);
$test_options         = array();
$test_users           = array();
$test_current_user_id = 0;
$test_assertions      = 0;

function add_action( $hook, $callback, $priority = 10 ) {
	global $test_actions;
	$test_actions[] = array( 'hook' => $hook, 'callback' => $callback, 'priority' => $priority );
}
function add_filter() {}
function has_filter() { return false; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function add_query_arg( $args ) { return '?' . http_build_query( $args ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function apply_filters( $hook, $value ) { return $value; }
function __( $message ) { return $message; }
function current_time( $format ) { return '20261208'; }
function wc_get_page_id() { return 0; }
function get_option( $key, $default = false ) {
	global $test_options;
	return array_key_exists( $key, $test_options ) ? $test_options[ $key ] : $default;
}
function update_option( $key, $value ) {
	global $test_options;
	$test_options[ $key ] = $value;
}
function get_role( $role ) {
	global $test_roles;
	return isset( $test_roles[ $role ] ) ? (object) $test_roles[ $role ] : null;
}
function add_role( $role, $display_name, $capabilities = array() ) {
	global $test_roles;
	if ( isset( $test_roles[ $role ] ) ) {
		return null;
	}
	$test_roles[ $role ] = array( 'name' => $display_name, 'capabilities' => $capabilities );
	return (object) $test_roles[ $role ];
}
function get_current_user_id() {
	global $test_current_user_id;
	return $test_current_user_id;
}
function is_user_logged_in() {
	return get_current_user_id() > 0;
}
function get_user_by( $field, $value ) {
	global $test_users;
	if ( 'id' !== $field ) {
		return false;
	}
	return $test_users[ (int) $value ] ?? false;
}
function wp_get_current_user() {
	$user = get_user_by( 'id', get_current_user_id() );
	return $user ? $user : (object) array( 'ID' => 0, 'roles' => array() );
}

class WP_Roles {
	public function get_names() {
		global $test_roles;
		$names = array();
		foreach ( $test_roles as $slug => $data ) {
			$names[ $slug ] = $data['name'];
		}
		return $names;
	}
}
class WC_Blocks_Utils {
	public static function has_block_in_page() { return false; }
}
class SST_Product {
	public static $tics = array( 101 => '90505', 102 => '90506', 103 => '00000' );
	public static function get_tic( $product_id, $variation_id = 0 ) { return self::$tics[ $product_id ] ?? '00000'; }
	public static function is_gun_or_ammo_tic( $tic ) { return in_array( (string) $tic, array( '90505', '90506' ), true ); }
}
class SST_Certificates {
	public static $covers_state = false;
	public static function certificate_covers_state( $certificate, $state, $user_id = null ) { return self::$covers_state; }
}

require dirname( __DIR__ ) . '/includes/sst-functions.php';
require dirname( __DIR__ ) . '/includes/class-sst-settings.php';
require dirname( __DIR__ ) . '/includes/class-sst-install.php';
require dirname( __DIR__ ) . '/includes/abstracts/class-sst-abstract-cart.php';

class Excise_Test_Cart extends SST_Abstract_Cart {
	protected function get_package_order_id( $key, $package = array() ) { return 'cart'; }
	protected function get_packages() { return array(); }
	protected function set_packages( $packages = array() ) {}
	protected function get_base_packages() { return array(); }
	protected function create_packages() { return array(); }
	protected function get_saved_package( $hash ) { return false; }
	protected function save_package( $hash, $package ) {}
	protected function reset_taxes() {}
	protected function update_taxes() {}
	protected function set_product_tax( $id, $tax ) {}
	protected function set_shipping_tax( $id, $tax ) {}
	protected function set_fee_tax( $id, $tax ) {}
	public function get_certificate() { return null; }
	protected function handle_error( $message ) {}
	public function excise( $items, $state ) { return $this->calculate_excise_tax( $items, $state ); }
}

class SST_Order extends Excise_Test_Cart {
	public $customer_id = 0;
	public function get_customer_id() { return $this->customer_id; }
}

function expect_same( $expected, $actual, $message ) {
	global $test_assertions;
	++$test_assertions;
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function set_saved_settings( array $settings ) {
	global $test_options;
	$test_options['woocommerce_wootax_settings'] = $settings;
	SST_Settings::load_settings();
}

// 1. Role registration on install/upgrade before WC_Integrations loads form fields.
$has_before_wc_init = false;
foreach ( $test_actions as $action ) {
	if ( 'before_woocommerce_init' === $action['hook'] && array( 'SST_Install', 'add_roles' ) === $action['callback'] ) {
		$has_before_wc_init = true;
	}
}
expect_same( true, $has_before_wc_init, 'SST_Install::add_roles runs on before_woocommerce_init' );

SST_Install::add_roles();
expect_same( true, isset( $test_roles['exempt-customer'] ), 'add_roles creates exempt-customer role' );
expect_same( true, isset( $test_roles['excise-exempt-customer'] ), 'add_roles creates excise-exempt-customer role' );
expect_same(
	$test_roles['exempt-customer']['capabilities'],
	$test_roles['excise-exempt-customer']['capabilities'],
	'excise-exempt-customer has same capabilities as exempt-customer'
);
SST_Install::add_roles(); // Idempotent.
expect_same( 'Excise Exempt Customer', $test_roles['excise-exempt-customer']['name'], 'add_roles is idempotent' );

// 2. Settings default, field ordering, options, and empty-string handling.
expect_same( array( 'excise-exempt-customer' ), SST_Settings::get_default( 'excise_exempt_roles' ), 'default excise_exempt_roles is excise-exempt-customer' );

set_saved_settings( array( 'show_exempt' => 'false' ) );
$fields = SST_Settings::get_form_fields();
$keys   = array_keys( $fields );
expect_same(
	array_search( 'exempt_roles', $keys, true ) + 1,
	array_search( 'excise_exempt_roles', $keys, true ),
	'excise_exempt_roles appears directly after exempt_roles'
);
expect_same( 'multiselect', $fields['excise_exempt_roles']['type'], 'excise_exempt_roles is a multiselect' );
expect_same( array( 'excise-exempt-customer' ), $fields['excise_exempt_roles']['default'], 'form field default matches default role' );
expect_same( true, isset( $fields['excise_exempt_roles']['options']['excise-exempt-customer'] ), 'excise-exempt-customer is listed in role options' );
expect_same( false, ! empty( $fields['excise_exempt_roles']['disabled'] ), 'excise_exempt_roles stays enabled even when show_exempt is false' );
expect_same( array( 'excise-exempt-customer' ), SST_Settings::get( 'excise_exempt_roles', array() ), 'unset option falls back to default role on upgrade' );

set_saved_settings( array( 'excise_exempt_roles' => '' ) );
expect_same( array(), SST_Settings::get( 'excise_exempt_roles', array() ), 'cleared multiselect yields empty array' );

// 3. Cart & order excise calculation across roles and settings.
$test_users = array(
	1 => (object) array( 'ID' => 1, 'roles' => array( 'administrator' ) ),
	2 => (object) array( 'ID' => 2, 'roles' => array( 'customer' ) ),
	3 => (object) array( 'ID' => 3, 'roles' => array( 'customer', 'excise-exempt-customer' ) ),
	4 => (object) array( 'ID' => 4, 'roles' => array( 'customer', 'exempt-customer' ) ),
	5 => (object) array( 'ID' => 5, 'roles' => array( 'customer', 'peace-officer' ) ),
);

$gun_items  = array( array( 'product_id' => 101, 'line_total' => 100 ) );
$ammo_items = array( array( 'product_id' => 102, 'line_total' => 100 ) );
$cart       = new Excise_Test_Cart();
$order      = new SST_Order();

// Default setting (unset in options -> defaults to excise-exempt-customer).
set_saved_settings( array( 'show_exempt' => 'false' ) );

$test_current_user_id = 0;
expect_same( 6.5, $cart->excise( $gun_items, 'CO' ), 'guest customer pays CO excise' );

$test_current_user_id = 2;
expect_same( 6.5, $cart->excise( $gun_items, 'CO' ), 'regular customer pays CO excise' );

$test_current_user_id = 3;
expect_same( 0, $cart->excise( $gun_items, 'CO' ), 'excise-exempt customer pays zero CO excise on firearms' );
expect_same( 0, $cart->excise( $ammo_items, 'CO' ), 'excise-exempt customer pays zero CO excise on ammunition' );
expect_same( false, sst_is_user_tax_exempt(), 'excise-exempt role alone does not grant sales tax exemption' );

$test_current_user_id = 4;
expect_same( 6.5, $cart->excise( $gun_items, 'CO' ), 'exempt-customer role alone without CO cert still pays CO excise' );
expect_same( true, sst_is_user_tax_exempt(), 'exempt-customer role grants sales tax exemption flag' );

// Order path checks order customer_id rather than current logged-in user.
$test_current_user_id = 1; // Admin viewing/recalculating order.
$order->customer_id   = 3;
expect_same( 0, $order->excise( $gun_items, 'CO' ), 'SST_Order uses order customer_id for excise-exempt customer' );

$test_current_user_id = 3; // Current user is excise-exempt, order belongs to regular customer or guest.
$order->customer_id   = 2;
expect_same( 6.5, $order->excise( $gun_items, 'CO' ), 'SST_Order does not exempt regular customer order when current user is excise-exempt' );

$order->customer_id = 0;
expect_same( 6.5, $order->excise( $gun_items, 'CO' ), 'SST_Order does not exempt guest order when current user is excise-exempt' );

// Cleared setting disables role-based excise exemption.
set_saved_settings( array( 'excise_exempt_roles' => '' ) );
$test_current_user_id = 3;
expect_same( 6.5, $cart->excise( $gun_items, 'CO' ), 'cleared excise_exempt_roles charges CO excise to excise-exempt-customer' );

// Custom configured role.
set_saved_settings( array( 'excise_exempt_roles' => array( 'peace-officer' ) ) );
$test_current_user_id = 5;
expect_same( 0, $cart->excise( $ammo_items, 'CO' ), 'custom configured role exempts CO excise' );
$test_current_user_id = 3;
expect_same( 6.5, $cart->excise( $ammo_items, 'CO' ), 'unselected default role pays CO excise when replaced by custom role' );

echo "Excise exemption regression checks passed ($test_assertions assertions).\n";
