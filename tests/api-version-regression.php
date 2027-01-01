<?php
/** Run with: php tests/api-version-regression.php. No external requests or database writes. */

namespace TaxCloud {
	// Replace only the legacy network client; requests and plugin routing are real.
	class Client {
		// Substitute the SDK's HTTP response for location requests.
		protected function post( string $endpoint, \JsonSerializable $payload ) {
			\Routing_Http::$v1[] = array( $endpoint, $payload );
			if ( \Routing_Http::$fail ) {
				throw new Exceptions\RequestException( 'cURL error 28: Operation timed out (fixture-secret)' );
			}
			return \Routing_Http::$location_body ?? json_encode( array( 'ResponseType' => 3, 'Locations' => \Routing_Http::$locations ) );
		}

		public function __call( $method, $args ) {
			if ( 'GetLocations' === $method ) {
				return ( new Response\GetLocationsResponse( $this->post( $method, $args[0] ) ) )->getLocations();
			}
			\Routing_Http::$v1[] = array( $method, $args[0] );
			if ( '' !== \Routing_Http::$v1_error ) {
				throw new \RuntimeException( \Routing_Http::$v1_error );
			}
			if ( \Routing_Http::$fail ) {
				$echo = in_array( $method, array( 'Lookup', 'AuthorizedWithCapture', 'Returned' ), true ) ? json_encode( $args[0] ) : '';
				throw new \RuntimeException( 'TaxCloud rejected the request.' . $echo );
			}
			if ( 'Lookup' === $method ) { return array( 'test-cart' => array( 0 => 1.0 ) ); }
			if ( 'VerifyAddress' === $method ) { return new Address( '1 Main St', '', 'Raleigh', 'NC', '27601' ); }
			if ( 'GetTICs' === $method ) { return array( 0 => 'Uncategorized' ); }
			if ( 'GetExemptCertificates' === $method ) { return array(); }
			if ( 'AddExemptCertificate' === $method ) { return 'legacy-certificate'; }
			if ( 'DeleteExemptCertificate' === $method ) { return true; }
			if ( 'AuthorizedWithCapture' === $method || 'Returned' === $method ) { return true; }
			throw new \RuntimeException( 'Unexpected V1 operation: ' . $method );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 604800 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'SST_DEFAULT_FEE_TIC', 10010 );
	define( 'SST_DEFAULT_SHIPPING_TIC', '11010' );
	define( 'SST_SINGLE_PURCHASE_CERT_ID', 'single-purchase' );
	define( 'SST_SHIPPING_ITEM', 'SHIPPING' );
	define( 'DB_NAME', 'modeled_order_store' );

	$wpdb = new class {
		public $prefix = 'test_';
		private $locked = false;
		public function prepare( $query, $value ) { return $query; }
		public function get_var( $query ) {
			if ( false !== strpos( $query, 'GET_LOCK' ) ) {
				if ( $this->locked ) { return 0; }
				$this->locked = true;
				return 1;
			}
			$this->locked = false;
			return 1;
		}
	};

	class Routing_Http {
		public static $v1 = array();
		public static $v3 = array();
		public static $fail = false;
		public static $v1_error = '';
		public static $body = array();
		public static $options = array();
		public static $locations = array();
		public static $location_body;
		public static $saving = false;
		public static $overrides = array();
		public static $transients = array();
		public static $user_meta = array();
		public static $assertions = 0;
		public static $import = false;
		public static $remote = array();
		public static $import_fault = '';
		public static $during_upload;
		public static $capture_allowed = true;
		public static $denied_cap = '';
		public static $logs = array();

		public static function reset( $version = null ) {
			self::$v1 = self::$v3 = self::$transients = array();
			self::$locations = self::$overrides = WC_Admin_Settings::$errors = array();
			self::$location_body = null;
			self::$user_meta = array();
			SST_Rate_Limit::$count = 0;
			self::$fail = false;
			self::$v1_error = '';
			self::$body = array();
			self::$import = false;
			self::$remote = array();
			self::$import_fault = '';
			self::$during_upload = null;
			self::$capture_allowed = true;
			self::$denied_cap = '';
			self::$logs = array();
			WC_Order::$persisted_meta = array();
			WC_Order::$private_notes = array();
			WC_Order::$fees = 1;
			WC_Order::$status = 'completed';
			WC_Order::$refunds = array();
			WC_Order::$date_completed = null;
			WC_Order::$city = 'Raleigh';
			WC_Order::$shipping_postcode = '27601';
			WC_Order::$fee_price = 5;
			WC_Order::$capture_items = null;
			WC_Order::$shipping_tax = 0;
			Routing_Order::$package_builds = 0;
			self::$options = array( 'tc_id' => 'test-login', 'tc_key' => 'test-connection', 'data_mover' => false );
			if ( null !== $version ) { self::$options['api_version'] = $version; }
			SST_Settings::load_settings();
			self::$transients['sst_tc_v3_token_' . md5( 'test-login:test-connection' )] = 'test-token';
		}

		public static function request( $method, $url, $args ) {
			self::$v3[] = array( $method, $url, $args );
			$path = parse_url( $url, PHP_URL_PATH );
			if ( self::$import && preg_match( '#/orders(?:/([^/]+))?$#', $path, $match ) ) {
				$status = 200;
				if ( 'GET' === $method ) {
					$body = self::$remote[ $match[1] ] ?? array();
					$status = $body ? 200 : 404;
					if ( 'lookup' === self::$import_fault ) { $status = 503; }
				} else {
					if ( self::$during_upload ) { ( self::$during_upload )(); }
					$body = json_decode( $args['body'], true );
					$body['connectionId'] = SST_Settings::get( 'tc_key' );
					if ( in_array( self::$import_fault, array( 'reject', 'validation' ), true )
						|| ( 'partial' === self::$import_fault && '42_1' === $body['orderId'] ) ) {
						$status = 'validation' === self::$import_fault ? 422 : 503;
					} else {
						self::$remote[ $body['orderId'] ] = $body;
						$status = 201;
						if ( 'lost' === self::$import_fault ) { return new WP_Error( 'timeout', 'Timed out after creating order' ); }
						if ( 'malformed' === self::$import_fault ) { $body = array(); }
					if ( 'missing-exemption' === self::$import_fault ) { unset( $body['exemption'] ); }
					if ( 'taxed-exemption' === self::$import_fault ) {
						$body['lineItems'][0]['tax']['amount'] = 1.20;
						$body['lineItems'][0]['tax']['apiKey'] = 'old-secret';
						$body['exemption']['access_token'] = 'test-token';
					}
					if ( in_array( self::$import_fault, array( 'missing-exemption', 'taxed-exemption' ), true ) ) {
						self::$remote[ $body['orderId'] ] = $body;
					}
					}
				}
				return array( 'response' => array( 'code' => $status ), 'body' => json_encode( $body ) );
			}
			$error = 'TaxCloud rejected the request.';
			if ( self::$fail && preg_match( '#/(carts|refunds)(/|$)#', $path ) ) {
				$error .= ' ' . $path . ' Authorization: Bearer test-token';
			}
			return array(
				'response' => array( 'code' => self::$fail ? 503 : 200 ),
				'body' => json_encode( self::$fail ? array( 'detail' => $error ) : self::$body ),
			);
		}
	}

	function expect_same( $expected, $actual, $message ) {
		++Routing_Http::$assertions;
		if ( $expected !== $actual ) {
			throw new \RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
		}
	}
	function assert_route( $version, $v1_method, $v3_path, $message ) {
		if ( 'v1' === $version ) {
			expect_same( array(), Routing_Http::$v3, $message . ': no V3 call' );
			expect_same( true, count( Routing_Http::$v1 ) > 0, $message . ': V1 called' );
			foreach ( Routing_Http::$v1 as $request ) { expect_same( $v1_method, $request[0], $message ); }
		} else {
			expect_same( array(), Routing_Http::$v1, $message . ': no V1 call' );
			expect_same( true, count( Routing_Http::$v3 ) > 0, $message . ': V3 called' );
			foreach ( Routing_Http::$v3 as $request ) {
				expect_same( $v3_path, parse_url( $request[1], PHP_URL_PATH ), $message );
			}
		}
	}

	function __( $message ) { return $message; }
	function add_action() {}
	function do_action() {}
	function add_filter() {}
	function has_filter() { return false; }
	function doing_action( $hook ) { return Routing_Http::$saving && 'woocommerce_update_options_integration_wootax' === $hook; }
	function apply_filters( $hook, $value, $key = null ) {
		if ( 'sst_get_option' === $hook ) { return Routing_Http::$overrides[ $key ] ?? $value; }
		return 'sst_should_capture_order' === $hook ? Routing_Http::$capture_allowed : $value;
	}
	function did_action() { return 0; }
	function get_option( $key, $default = null ) {
		if ( 'wootax_version' === $key ) { return '8.4.25'; }
		return 'woocommerce_wootax_settings' === $key ? Routing_Http::$options : $default;
	}
	function update_option( $key, $value ) { Routing_Http::$options = $value; }
	function get_transient( $key ) { return Routing_Http::$transients[ $key ] ?? false; }
	function set_transient( $key, $value, $ttl = 0 ) { Routing_Http::$transients[ $key ] = $value; }
	function get_current_user_id() { return 42; }
	function get_user_by( $field, $id ) { return new WP_User( $id ); }
	function wp_get_current_user() { return new WP_User( 42 ); }
	function delete_transient( $key ) { unset( Routing_Http::$transients[ $key ] ); }
	function wc_get_price_decimals() { return 2; }
	function wc_get_page_id() { return 0; }
	function current_user_can( $capability ) { return Routing_Http::$denied_cap !== $capability; }
	function check_ajax_referer( $action, $field, $stop = true ) { return $action === ( $_POST[ $field ] ?? null ); }
	function wp_send_json_error( $body, $status ) {
		$response = new Routing_Ajax_Response( $body['message'], $status );
		$response->body = $body;
		throw $response;
	}
	function wp_die( $message = '' ) { throw new Routing_Ajax_Response( $message ); }
	function absint( $value ) { return abs( (int) $value ); }
	function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html__( $value ) { return esc_html( $value ); }
	function wc_clean( $value ) { return $value; }
	function wc_save_order_items() { throw new LogicException( 'Recalculate reached item persistence before checking shipping' ); }
	function sanitize_title( $value ) { return strtolower( $value ); }
	function wc_get_order( $id ) { return $GLOBALS['routing_order']; }
	function wp_unslash( $value ) { return $value; }
	function sanitize_text_field( $value ) { return trim( (string) $value ); }
	function get_user_meta( $user_id, $key, $single = false ) { return Routing_Http::$user_meta[ $user_id ][ $key ] ?? ''; }
	function update_user_meta( $user_id, $key, $value ) { Routing_Http::$user_meta[ $user_id ][ $key ] = $value; }
	function delete_user_meta( $user_id, $key ) { unset( Routing_Http::$user_meta[ $user_id ][ $key ] ); }
	function wp_date( $format, $timestamp = null ) { return date( $format, $timestamp ?? time() ); }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function maybe_unserialize( $value ) { return 'a:' === substr( $value, 0, 2 ) ? unserialize( $value ) : $value; }
	function get_woocommerce_currency() { return 'USD'; }
	function SST() { return (object) array( 'version' => 'test' ); }
	function add_query_arg( $args, $url = '' ) { return $url . '?' . http_build_query( $args ); }
	function wp_create_nonce( $action ) { return 'nonce-' . $action; }
	function wp_remote_post( $url, $args ) { return Routing_Http::request( 'POST', $url, $args ); }
	function wp_remote_get( $url, $args ) { return Routing_Http::request( 'GET', $url, $args ); }
	function wp_remote_request( $url, $args ) { return Routing_Http::request( $args['method'], $url, $args ); }
	function wp_remote_retrieve_body( $response ) { return $response['body']; }
	function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }

	class WP_Error {
		public function get_error_data() { return $this->data; }
		public function get_error_code() { return $this->code; }
		private $message;
		private $data;
		private $code;
		public function __construct( $code, $message, $data = null ) { $this->message = $message; $this->code = $code; $this->data = $data; }
		public function get_error_message() { return $this->message; }
	}
	class Routing_Ajax_Response extends RuntimeException { public $body; }
	class WC_Blocks_Utils {
		public static function has_block_in_page() { return false; }
	}
	class WP_Roles {
		public function get_names() { return array(); }
	}
	class WP_User {
		public $ID;
		public $user_email = '';
		public $user_login = '';
		public function __construct( $id ) { $this->ID = $id; }
	}
	// Exercise the real plugin logger and inspect what reaches WooCommerce.
	function wc_get_logger() {
		return new class {
			public function __call( $level, $args ) {
				Routing_Http::$logs[] = array( 'level' => $level, 'message' => $args[0] ) + $args[1];
			}
		};
	}
	function check_logs( $operation, $diagnostics = array() ) {
		// JSON invokes SDK serializers, while PHP serialization also sees protected fields.
		$json = wp_json_encode( Routing_Http::$logs );
		expect_same( true, is_string( $json ) && ! empty( Routing_Http::$logs ), "$operation produces readable logs" );
		$contents = $json . serialize( Routing_Http::$logs ) . serialize( $diagnostics );
		foreach ( array( 'test-login', 'test-connection', 'test-token', 'old-secret', 'apiLoginID', 'apiKey' ) as $secret ) {
			expect_same( false, strpos( $contents, $secret ), "$operation keeps credentials out of logs, notices and notes" );
		}
	}
	class WC_Integration { public $id; }
	class WC_Admin_Settings {
		public static $errors = array();
		public static $messages = array();
		public static function add_error( $message ) { self::$errors[] = $message; }
		public static function add_message( $message ) { self::$messages[] = $message; }
	}
	class SST_Rate_Limit {
		public static $count = 0;
		public function limit_reached() { return false; }
		public function increment_count() { ++self::$count; }
	}
	class SST_Product {
		public static function get_tic() { return 0; }
	}
	class Routing_Product {
		public function get_id() { return 7; }
	}
	class SST_Shipping {
		public static function is_local_delivery( $method ) { return 'local_delivery' === $method; }
	}
	class WC_Order {
		public function is_paid() { return $this->has_status( array( 'processing', 'completed' ) ); }
		public function get_date_paid() { return null; }
		public function get_changes() { return array(); }
		public static $persisted_meta = array();
		public static $private_notes = array();
		public static $fees = 1;
		public static $status = 'completed';
		public static $refunds = array();
		public static $date_completed;
		public static $city = 'Raleigh';
		public static $shipping_postcode = '27601';
		public function get_shipping_country() { return 'US'; }
		public function get_shipping_state() { return 'NC'; }
		public function get_shipping_city() { return 'Raleigh'; }
		public function get_shipping_address_1() { return '1 Main St'; }
		public function get_shipping_address_2() { return ''; }
		public function get_shipping_postcode() { return self::$shipping_postcode; }
		public static $fee_price = 5;
		public static $capture_items;
		public static $shipping_tax = 0;
		public function __construct( $id = 42 ) {
			if ( Routing_Http::$import ) { $this->meta = self::$persisted_meta; }
		}
		public function read_meta_data( $force_read = false ) {
			if ( Routing_Http::$import ) { $this->meta = self::$persisted_meta; }
		}
		public function save_meta_data() {
			if ( Routing_Http::$import ) { self::$persisted_meta = $this->meta; }
		}
		public $meta = array();
		public $notes = array();
		public function get_id() { return 42; }
		public function get_customer_id() { return 42; }
		public function get_type() { return 'shop_order'; }
		public function get_status() { return self::$status; }
		public function has_status( $statuses ) { return in_array( self::$status, (array) $statuses, true ); }
		public function get_refunds() { return self::$refunds; }
		public function get_data() {
			return array( 'total' => self::$fee_price * self::$fees, 'date_completed' => self::$date_completed, 'billing' => array( 'city' => self::$city ) );
		}
		public function get_items( $types ) {
			if ( null !== self::$capture_items ) {
				return array_filter( self::$capture_items, function ( $item ) use ( $types ) {
					return in_array( $item->get_type(), (array) $types, true );
				} );
			}
			if ( 'line_item' === $types ) {
				return array();
			}
			$ids = range( 1, self::$fees );
			return array_combine( $ids, array_map( function ( $id ) { return new Routing_Fee_Item( $id ); }, $ids ) );
		}
		public function get_shipping_tax() { return self::$shipping_tax; }
		public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
		public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		public function get_date_completed() { return self::$date_completed; }
		public function get_date_created() { return null; }
		public function get_currency() { return 'USD'; }
		public function get_total_refunded() { return 0; }
		public function get_remaining_refund_amount() { return 10; }
		public function add_order_note( $message, $customer_note = false ) {
			$this->notes[] = $message;
			if ( ! $customer_note ) { self::$private_notes[] = $message; }
			return count( $this->notes );
		}
		public function save() {}
	}
	class Routing_Fee_Item {
		private $id;
		public function __construct( $id ) { $this->id = $id; }
		public function get_id() { return $this->id; }
		public function get_type() { return 'fee'; }
		public function get_data() { return array( 'total' => WC_Order::$fee_price, 'total_tax' => 0.5 ); }
		public function get_name() { return 'handling'; }
		public function get_total_tax() { return 0.5; }
		public function get_meta() { return ''; }
	}
	class Routing_Capture_Item {
		private $id;
		private $type;
		private $tax;
		private $meta;
		public function __construct( $id, $type, $tax, $meta = array() ) {
			$this->id = $id;
			$this->type = $type;
			$this->tax = $tax;
			$this->meta = $meta;
		}
		public function get_id() { return $this->id; }
		public function get_type() { return $this->type; }
		public function get_product() { return new Routing_Product(); }
		public function get_product_id() { return 7; }
		public function get_variation_id() { return 0; }
		public function get_method_id() { return 'flat_rate'; }
		public function get_total() { return 9.95; }
		public function get_total_tax() { return $this->tax; }
		public function get_taxes() { return array( 'total' => $this->tax ? array( 1 => $this->tax ) : array() ); }
		public function get_data() { return array( 'total_tax' => $this->tax ); }
		public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	}
	class Routing_Refund {
		public function get_id() { return 100; }
		public function get_items( $types ) { return array( new Routing_Refund_Item() ); }
	}
	class Routing_Refund_Item {
		public function get_type() { return 'shipping'; }
		public function get_method_id() { return 'flat_rate:7'; }
		public function get_total() { return -2.50; }
	}
	class Routing_Fee_Refund {
		public function get_id() { return 101; }
		public function get_items( $types ) { return array( new Routing_Fee_Refund_Item() ); }
	}
	class Routing_Fee_Refund_Item {
		public function get_type() { return 'fee'; }
		public function get_name() { return 'handling'; }
		public function get_total() { return -2.50; }
	}

	require dirname( __DIR__ ) . '/includes/vendor/autoload.php';
	// Optional snapshot mode compares the same legacy requests against an exported
	// develop tree without checking out or running that branch on the store.
	$plugin_root = getenv( 'SST_ROUTING_PLUGIN_ROOT' ) ?: dirname( __DIR__ );
	foreach ( array( 'class-sst-settings.php', 'class-sst-logger.php', 'sst-functions.php', 'class-sst-certificates.php',
		'class-sst-origin-address.php', 'class-sst-addresses.php', 'class-sst-tic.php',
		'abstracts/class-sst-abstract-cart.php', 'class-sst-order.php', 'class-sst-order-controller.php', 'class-sst-ajax.php', 'admin/class-sst-integration.php' ) as $file ) {
		require $plugin_root . '/includes/' . $file;
	}

	class Routing_Order extends SST_Order {
		public static $package_builds = 0;
		public $errors = array();
		public function create_packages() {
			++self::$package_builds;
			$address = new TaxCloud\Address( '1 Main St', '', WC_Order::$city, 'NC', '27601' );
			return array_fill( 0, WC_Order::$fees, array(
				'contents' => array(),
				'fees' => array( (object) array( 'id' => 'handling', 'amount' => WC_Order::$fee_price, 'tax' => 0.5 ) ),
				'shipping' => null, 'map' => array(), 'user' => array( 'ID' => 42 ),
				'origin' => $address, 'destination' => $address, 'certificate' => null,
			) );
		}
		public function v3_request( &$package ) { return $this->get_v3_lookup_for_package( $package, 0 ); }
		public function import_package( $package ) {
			$package['request'] = $this->get_lookup_for_package( $package );
			return $this->compress_package_data( $package );
		}
		public function lookup( $package ) {
			if ( 'v1' === sst_get_api_version() ) { $package['request'] = $this->get_lookup_for_package( $package ); }
			return $this->do_package_lookup( $package, 0 );
		}
		protected function handle_error( $message ) {
			$this->errors[] = $message;
			parent::handle_error( $message );
		}
	}
	class Routing_Calculation extends Routing_Order {
		public $test_package;
		public $updates = 0;
		protected function do_lookup() { return array( $this->test_package ); }
		protected function reset_taxes() {}
		protected function update_taxes() { ++$this->updates; }
	}

	function legacy_snapshot() {
		$snapshot = array();
		foreach ( array( 'item-price', 'line-subtotal' ) as $basis ) {
			foreach ( array( null, 'saved', 'single-purchase' ) as $kind ) {
				Routing_Http::reset( 'v1' );
				SST_Settings::set( 'tax_based_on', $basis );
				SST_Settings::set( 'shipping_tic', 11010 );
				$address = new TaxCloud\Address( '1 Main St', '', 'Raleigh', 'NC', '27601' );
				$certificate = new TaxCloud\ExemptionCertificate( array( new TaxCloud\ExemptState( 'NC', 'Resale', 'QA-ONLY' ) ),
					'single-purchase' === $kind, '42', 'QA', 'Buyer', '', '1 Main St', '', 'Raleigh', 'NC', '27601',
					new TaxCloud\TaxID( 'FEIN', 'QA-ONLY', 'NC' ), 'RetailTrade', '', 'Resale', 'QA resale', '2026-01-01T00:00:00Z' );
				$data = $certificate->jsonSerialize();
				$data['CertificateID'] = 'legacy-certificate';
				SST_Certificates::set_certificates( 42, array( 'legacy-certificate' => TaxCloud\ExemptionCertificate::fromArray( $data ) ) );
				$package = array( 'contents' => array( 'item' => array( 'key' => 'item', 'line_total' => 25.50, 'quantity' => 3,
					'product_id' => 7, 'variation_id' => 0, 'data' => new Routing_Product() ) ),
					'fees' => array( (object) array( 'id' => 'handling', 'amount' => 2.50 ) ),
					'shipping' => (object) array( 'id' => 'flat_rate:7', 'method_id' => 'flat_rate:7', 'cost' => 4.25 ), 'map' => array(),
					'user' => array( 'ID' => 42 ), 'origin' => $address, 'destination' => $address,
					'certificate' => 'saved' === $kind ? new TaxCloud\ExemptionCertificateBase( 'legacy-certificate' ) : ( $kind ? $certificate : null ) );
				$order = new Routing_Order( new WC_Order() );
				$result = $order->lookup( $package );
				expect_same( false, is_wp_error( $result['response'] ), 'V1 rich cart lookup succeeds' );
				assert_route( 'v1', 'Lookup', '', 'Products, fees, shipping and exemptions remain on V1' );
				$compressed = $order->compress_package_data( $result );
				unset( $compressed['api_version'] ); // New ownership metadata does not change V1 API behavior.
				$snapshot[ $basis . ':' . ( $kind ?: 'taxable' ) ] = array( Routing_Http::$v1, $compressed );
			}
		}
		Routing_Http::reset( 'v1' );
		$snapshot['address'] = array( SST_Addresses::verify_address( $address ), Routing_Http::$v1 );
		Routing_Http::reset( 'v1' );
		$snapshot['tics'] = array( sst_get_tics(), Routing_Http::$v1 );
		Routing_Http::reset( 'v1' );
		$snapshot['create-certificate'] = array( SST_Certificates::add_certificate_object( $certificate, 42 ), Routing_Http::$v1 );
		Routing_Http::reset( 'v1' );
		SST_Certificates::set_certificates( 42, array( 'legacy-certificate' => TaxCloud\ExemptionCertificate::fromArray( $data ) ) );
		SST_Certificates::delete_certificate( 'legacy-certificate', 42 );
		$snapshot['delete-certificate'] = Routing_Http::$v1;
		Routing_Http::reset( 'v1' );
		SST_Settings::set( 'addresses', array() );
		$snapshot['origins'] = array( SST_Addresses::get_origin_addresses( true ), Routing_Http::$v1 );
		foreach ( array( false, true ) as $fail ) {
			Routing_Http::reset( 'v1' );
			Routing_Http::$fail = $fail;
			$order = new Routing_Order( new WC_Order() );
			$order->set_packages( array( $compressed ) );
			$snapshot['capture:' . (int) $fail] = array( $order->do_capture(), Routing_Http::$v1, $order->get_taxcloud_status() );
			Routing_Http::$v1 = array();
			$snapshot['refund:' . (int) $fail] = array( $order->do_refund( new Routing_Refund() ), Routing_Http::$v1, $order->get_taxcloud_status() );
		}
		// Capture/return timestamps are intentionally generated at execution time.
		$normalize = function( $value ) use ( &$normalize ) {
			if ( is_object( $value ) ) { $value = json_decode( wp_json_encode( $value ), true ); }
			if ( is_array( $value ) ) { return array_map( $normalize, $value ); }
			return is_string( $value ) && preg_match( '/^\d{4}-\d\d-\d\dT/', $value ) ? '<timestamp>' : $value;
		};
		return $normalize( $snapshot );
	}

	$snapshot = legacy_snapshot();
	if ( in_array( '--legacy-snapshot', $argv, true ) ) {
		echo wp_json_encode( $snapshot ) . "\n";
		exit;
	}
	expect_same( 15, count( $snapshot ), 'Legacy parity covers six rich carts, addresses, origins, TICs, certificates, capture and refund outcomes' );

	// Use the real settings reader and writer, including sites upgraded without a saved version.
	foreach ( array( null, '', 'invalid', 'V3', 'v1', 'v3' ) as $value ) {
		Routing_Http::reset( $value );
		expect_same( 'v3' === $value ? 'v3' : 'v1', sst_get_api_version(), 'Only explicit V3 opts in' );
	}
	Routing_Http::reset();
	foreach ( array( 'v3', 'v1' ) as $value ) {
		SST_Settings::set( 'api_version', $value );
		SST_Settings::load_settings();
		expect_same( $value, sst_get_api_version(), 'Saved selection survives settings reload' );
	}

	// Simulate WooCommerce passing validated form fields to the filter before saving.
	$integration = new class extends SST_Integration {
		public function __construct() { $this->id = 'wootax'; }
	};
	$save_origins = function ( $fields = array() ) use ( $integration ) {
		WC_Admin_Settings::$errors = array();
		WC_Admin_Settings::$messages = array();
		Routing_Http::$saving = true;
		$pending = array_merge( Routing_Http::$options, $fields );
		Routing_Http::$options = $integration->filter_origin_addresses( $pending );
		Routing_Http::$saving = false;
		SST_Settings::load_settings();
	};
	$first = new TaxCloud\Location( 11, '1 Main St', '', 'Raleigh', 'NC', '27601' );
	$added = new TaxCloud\Location( 22, '2 State St', 'Unit 3', 'Madison', 'WI', '53703', '1234' );
	foreach ( array( 'v3', 'v1' ) as $version ) {
		Routing_Http::reset( $version );
		Routing_Http::$options = array( 'api_version' => $version, 'address_mismatch' => false, 'addresses' => array() );
		Routing_Http::$locations = array( $first );
		$save_origins( array( 'tc_id' => 'new-login', 'tc_key' => 'new-key' ) );
		assert_route( 'v1', 'GetLocations', '', "$version settings use v1 GetLocations" );
		expect_same( array( 'apiLoginID' => 'new-login', 'apiKey' => 'new-key' ), Routing_Http::$v1[0][1]->jsonSerialize(), 'First save uses submitted credentials' );
		expect_same( array( 11 ), array_keys( SST_Addresses::get_origin_addresses() ), "$version fresh setup exposes the first origin" );
		expect_same( null, SST_Addresses::get_default_address(), 'The merchant chooses the default' );
		$integration->filter_origin_addresses( Routing_Http::$options );
		expect_same( 1, count( Routing_Http::$v1 ), 'Ordinary reads and unrelated option updates do not refresh origins' );

		$selection = $integration->validate_default_origin_addresses_field( 'default_origin_addresses', array( '11' ) );
		$save_origins( array( 'default_origin_addresses' => $selection ) );
		Routing_Http::$locations = array( $added, new TaxCloud\Location( 11, '3 Main St', '', 'Raleigh', 'NC', '27601' ) );
		$save_origins();
		expect_same( array( 11, 22 ), array_keys( SST_Addresses::get_origin_addresses() ), "$version adds a location while preserving order" );
		expect_same( array( 11 ), array_keys( SST_Addresses::get_default_addresses() ), 'The surviving default remains selected' );
		expect_same( '3 Main St', SST_Addresses::get_default_address()->getAddress1(), 'Edited location updates in place' );
		expect_same( '1234', SST_Addresses::get_address( 22 )->getZip4(), 'ZIP extension survives refresh' );
		expect_same( $version, sst_get_api_version(), 'Origin refresh leaves tax routing alone' );

		$save_origins( array( 'default_origin_addresses' => array( '11', '22' ) ) );
		expect_same( 11, SST_Addresses::get_default_address()->getID(), 'Pickup keeps the first default even when TaxCloud reorders locations' );
		$saved = Routing_Http::$options;
		Routing_Http::$locations = array( $first );
		$forced = SST_Addresses::get_origin_addresses( true );
		expect_same( array( 11 ), array_keys( $forced ), 'Forced reads return the latest list' );
		expect_same( true, $forced[11]->getDefault(), 'Forced reads preserve matching defaults' );
		expect_same( $saved, Routing_Http::$options, 'Forced reads never persist a partial list' );

		$bad_zip = array_replace( $first->jsonSerialize(), array( 'Zip5' => 'X12345' ) );
		foreach ( array(
			'missing list' => '{"ResponseType":3}',
			'null list'    => '{"ResponseType":3,"Locations":null}',
			'bad row'      => '{"ResponseType":3,"Locations":[null]}',
			'invalid ZIP'  => json_encode( array( 'ResponseType' => 3, 'Locations' => array( $added, $bad_zip ) ) ),
			'duplicate ID' => json_encode( array( 'ResponseType' => 3, 'Locations' => array( $first, $first ) ) ),
		) as $case => $body ) {
			Routing_Http::$location_body = $body;
			$save_origins();
			expect_same( $saved, Routing_Http::$options, "$version $case keeps the last good origins and defaults" );
			expect_same( 1, count( WC_Admin_Settings::$errors ), "$version $case shows a refresh error" );
		}
		Routing_Http::$location_body = null;
		Routing_Http::$fail = true;
		$save_origins();
		expect_same( $saved, Routing_Http::$options, 'A failed refresh preserves cached origins' );
		$save_origins( array( 'tc_key' => 'invalid' ) );
		expect_same( $saved, Routing_Http::$options, 'Do not attach cached origins to unverified credentials' );
		Routing_Http::$fail = false;

		Routing_Http::$locations = array( $added );
		$save_origins();
		expect_same( array( '22' ), SST_Settings::get( 'default_origin_addresses' ), 'Only removed defaults are dropped' );
		Routing_Http::$locations = array( $first );
		$save_origins();
		expect_same( null, SST_Addresses::get_default_address(), 'A missing default is never silently replaced' );
		expect_same( 1, count( WC_Admin_Settings::$errors ), 'A missing default prompts reselection' );
		Routing_Http::$locations = array();
		$save_origins();
		expect_same( array(), SST_Addresses::get_origin_addresses(), 'A successful empty list clears removed locations' );
	}

	$no_street = array_replace( $added->jsonSerialize(), array( 'LocationID' => 33, 'Name' => 'Madison warehouse', 'Address1' => '' ) );
	$no_city   = array_replace( $added->jsonSerialize(), array( 'LocationID' => 44, 'City' => '' ) );
	foreach ( array( 'v1', 'v3' ) as $version ) {
		Routing_Http::reset( $version );
		Routing_Http::$options = array( 'api_version' => $version, 'address_mismatch' => false, 'addresses' => array() );
		Routing_Http::$locations = array( $no_street, $first, $no_city );
		$save_origins( array( 'tc_id' => 'new-login', 'tc_key' => 'new-key', 'log_requests' => 'no' ) );
		expect_same( 'new-login', SST_Settings::get( 'tc_id' ), "$version saves new credentials with an incomplete location" );
		expect_same( 'new-key', SST_Settings::get( 'tc_key' ), "$version saves the submitted key" );
		expect_same( 'no', SST_Settings::get( 'log_requests' ), "$version saves unrelated settings" );
		$expected_ids = 'v1' === $version ? array( 33, 11 ) : array( 11 );
		expect_same( $expected_ids, array_keys( SST_Addresses::get_origin_addresses() ), "$version offers every usable location" );
		expect_same( $expected_ids, array_keys( SST_Addresses::get_origin_addresses( true ) ), "$version forced refresh follows the address requirements" );
		expect_same( array(), WC_Admin_Settings::$errors, "$version partial refresh succeeds" );
		$notice = implode( ' ', WC_Admin_Settings::$messages );
		expect_same( true, false !== strpos( $notice, '#44' ), "$version identifies the location missing a city" );
		expect_same( 'v3' === $version, false !== strpos( $notice, 'Madison warehouse' ), 'Only V3 skips the location missing a street' );
	}

	Routing_Http::reset( 'v1' );
	SST_Settings::set( 'address_mismatch', false );
	SST_Settings::set( 'addresses', array() );
	Routing_Http::$locations = array( $no_street );
	$save_origins( array( 'default_origin_addresses' => array( '33' ) ) );
	expect_same( 33, SST_Addresses::get_default_address()->getID(), 'V1 keeps a blank-street location as the only default' );
	$cached_origins = SST_Settings::get( 'addresses' );
	Routing_Http::$fail = true;
	$save_origins( array( 'api_version' => 'v3', 'log_requests' => 'no' ) );
	expect_same( 'v1', sst_get_api_version(), 'A timeout keeps V1 if the saved origins are incompatible with V3' );
	expect_same( $cached_origins, SST_Settings::get( 'addresses' ), 'The timeout preserves the working origin cache' );
	expect_same( 33, SST_Addresses::get_default_address()->getID(), 'The timeout preserves the working default' );
	expect_same( 'no', SST_Settings::get( 'log_requests' ), 'The timeout still allows unrelated settings to be saved' );
	expect_same( true, false !== strpos( WC_Admin_Settings::$errors[0], 'API version remains V1' ), 'The notice explains why the API version did not change' );
	Routing_Http::$fail = false;
	Routing_Http::$locations[] = $first;
	$save_origins( array( 'api_version' => 'v3' ) );
	expect_same( array( 11 ), array_keys( SST_Addresses::get_origin_addresses() ), 'A version change checks locations against the submitted API version' );
	expect_same( null, SST_Addresses::get_default_address(), 'Switching to V3 drops the incomplete default' );
	expect_same( true, false !== strpos( WC_Admin_Settings::$errors[0], 'Madison warehouse' ), 'The reselect notice identifies the skipped default' );
	$save_origins( array( 'api_version' => 'v1', 'default_origin_addresses' => array( '11' ) ) );
	Routing_Http::$locations = array( $first );
	$save_origins();
	Routing_Http::$fail = true;
	$save_origins( array( 'api_version' => 'v3' ) );
	expect_same( 'v3', sst_get_api_version(), 'A timeout does not block a V3 switch if all cached origins are compatible' );
	expect_same( 11, SST_Addresses::get_default_address()->getID(), 'A compatible cached default survives the switch' );

	Routing_Http::reset( 'v3' );
	Routing_Http::$options = array( 'api_version' => 'v3', 'address_mismatch' => false, 'addresses' => array() );
	Routing_Http::$locations = array( $no_street, $no_city );
	$save_origins( array( 'tc_id' => 'new-login', 'tc_key' => 'new-key' ) );
	expect_same( 'new-login', SST_Settings::get( 'tc_id' ), 'V3 saves verified credentials even when all origins need updates' );
	expect_same( array(), SST_Addresses::get_origin_addresses(), 'V3 offers no incompatible origins' );
	expect_same( 1, count( WC_Admin_Settings::$messages ), 'V3 tells the merchant how to fix the incomplete origins' );

	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'address_mismatch', false );
	SST_Settings::set( 'addresses', array() );
	Routing_Http::$locations = array( $first );
	$save_origins( array( 'default_origin_addresses' => array( '11' ) ) );
	$saved = Routing_Http::$options;
	$attempt = array( 'tc_id' => 'next-login', 'tc_key' => 'next-key' );
	$origin_failures = array(
		'sst_origin_timeout' => array( null, 'did not respond in time' ),
		'sst_origin_auth' => array(
			'{"ResponseType":0,"Messages":[{"Message":"Invalid apiLoginID and/or apiKey (fixture-secret)"}]}',
			'Check your credentials',
		),
		'sst_origin_merchant_disabled' => array(
			'{"ResponseType":0,"Messages":[{"Message":"The Merchant for this APILoginID has been disabled (fixture-secret)"}]}',
			'account for these credentials is disabled',
		),
		'sst_origin_address' => array(
			'{"ResponseType":3,"Locations":[{"LocationID":55,"Address1":"fixture-secret","City":"Raleigh","State":"NC","Zip5":"invalid"}]}',
			'a malformed shipping origin address',
		),
		'sst_origin_rejected' => array(
			'{"ResponseType":0,"Messages":[{"Message":"Location service unavailable (fixture-secret)"}]}',
			'could not return shipping origins',
		),
	);
	foreach ( $origin_failures as $reason => list( $body, $message ) ) {
		Routing_Http::$fail = null === $body;
		Routing_Http::$location_body = $body;
		$save_origins( $attempt );
		expect_same( $saved, Routing_Http::$options, "$reason keeps saved credentials and their cached origins together" );
		$error = implode( ' ', WC_Admin_Settings::$errors );
		expect_same( true, false !== strpos( $error, $message ), "$reason gives a specific settings message" );
		expect_same( 'sst_origin_auth' === $reason, false !== strpos( $error, 'Check your credentials' ), 'Only an explicit credential rejection blames the credentials' );
		expect_same( true, false !== strpos( $error, 'Settings were not saved' ), 'The merchant knows the attempted change must be saved again' );
		$entry = end( Routing_Http::$logs );
		expect_same( 'error', $entry['level'], "$reason is recorded as an error" );
		expect_same( 'GetLocations failed.', $entry['message'], "$reason has a safe support message" );
		expect_same( array( 'reason' => $reason ), $entry['_context'], "$reason identifies the failure without raw details" );
		expect_same( false, strpos( wp_json_encode( $entry ), 'fixture-secret' ), "$reason keeps raw API details out of the log" );
		expect_same( false, strpos( $error, 'fixture-secret' ), "$reason keeps raw API details out of the notice" );
	}
	Routing_Http::$fail = false;
	Routing_Http::$location_body = null;
	Routing_Http::$locations = array( $added );
	$save_origins( $attempt );
	expect_same( 'next-login', SST_Settings::get( 'tc_id' ), 'A successful retry saves changed credentials' );
	expect_same( array( 22 ), array_keys( SST_Addresses::get_origin_addresses() ), 'A successful retry caches origins from the new account' );

	Routing_Http::reset( 'v3' );
	Routing_Http::$locations = array( $first );
	SST_Settings::set( 'address_mismatch', false );
	SST_Settings::set( 'addresses', array() );
	Routing_Http::$overrides = array( 'tc_id' => 'site-login', 'tc_key' => 'site-key' );
	$save_origins( array( 'tc_id' => '', 'tc_key' => '' ) );
	expect_same( array( 'apiLoginID' => 'site-login', 'apiKey' => 'site-key' ), Routing_Http::$v1[0][1]->jsonSerialize(), 'Respect filtered credentials' );
	expect_same( '', Routing_Http::$options['tc_key'], 'Filtered credentials are not persisted' );
	SST_Settings::set( 'address_mismatch', true );
	$integration->refresh_origin_address_list();
	expect_same( 1, count( Routing_Http::$v1 ), 'Unmapped legacy origins prevent refresh' );

	// Saved origins may contain an empty ZIP+4. V3 rejects a trailing hyphen.
	foreach ( array( 'v1', 'v3' ) as $version ) {
		Routing_Http::reset( $version );
		foreach ( array( null, '', '2427', '0000' ) as $zip4 ) {
			$origin = new SST_Origin_Address( 'origin', true, '323 Washington Ave N', '', 'Minneapolis', 'MN', '55401', $zip4 );
			$converted = SST_Addresses::to_address( $origin );
			expect_same( '55401', $converted->getZip5(), 'Origin conversion preserves ZIP5 for ' . $version );
			if ( 'v3' === $version ) {
				expect_same( '' === (string) $zip4 ? '55401' : '55401-' . $zip4, $converted->getZip(), 'V3 origin uses a valid ZIP with optional extension' );
			} else {
				expect_same( $origin->getZip4(), $converted->getZip4(), 'V1 origin preserves ZIP4' );
			}
		}
	}

	foreach ( array( 'v1', 'v3' ) as $version ) {
		foreach ( array( false, true ) as $fail ) {
			Routing_Http::reset( $version );
			Routing_Http::$fail = $fail;
			Routing_Http::$body = array( 'items' => array( array( 'cartId' => '42_0', 'lineItems' => array( array( 'index' => 0, 'tax' => array( 'amount' => 1.0 ) ) ) ) ) );
			$address = new TaxCloud\Address( '1 Main St', '', 'Raleigh', 'NC', '27601' );
			$package = array( 'contents' => array(), 'fees' => array( (object) array( 'id' => 'test-fee', 'amount' => 10 ) ), 'shipping' => null, 'map' => array(), 'user' => array( 'ID' => 42 ), 'origin' => $address, 'destination' => $address, 'certificate' => null );
			$result = ( new Routing_Order( new WC_Order() ) )->lookup( $package );
			expect_same( $fail, is_wp_error( $result['response'] ), 'Lookup propagates failure' );
			expect_same( 1, SST_Rate_Limit::$count, 'Successful and rejected lookup attempts consume one request for ' . $version );
			assert_route( $version, 'Lookup', '/tax/connections/test-connection/carts', 'Lookup uses selected version, including failure' );
			check_logs( "$version lookup", $fail ? array( $result['response']->get_error_message() ) : array() );
			if ( ! $fail ) {
				$diagnostic = end( Routing_Http::$logs )['_context'];
				expect_same( $result['cart_id'], $diagnostic['cart_id'], 'Lookup log identifies the cart' );
				expect_same( array( 1.0 ), $diagnostic['tax_by_line'], 'Lookup log preserves line tax' );
			}

			Routing_Http::reset( $version );
			Routing_Http::$fail = $fail;
			Routing_Http::$body = array( 'line1' => '1 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601' );
			SST_Addresses::verify_address( $address );
			assert_route( $version, 'VerifyAddress', '/tax/verify-address', 'Address verification uses selected version, including failure' );

			Routing_Http::reset( $version );
			Routing_Http::$fail = $fail;
			Routing_Http::$body = array( 'items' => array() );
			expect_same( array(), SST_Certificates::get_certificates( 42 ), 'Empty or failed certificate lookup returns no certificates' );
			expect_same( true, count( Routing_Http::$v3 ) > 0, 'Saved certificates retain develop\'s shared V3 lookup in both settings' );
			if ( 'v1' === $version ) {
				expect_same( true, count( Routing_Http::$v1 ) > 0, 'V1 sites retain develop\'s legacy certificate fallback' );
			} else {
				expect_same( array(), Routing_Http::$v1, 'Explicit V3 certificate lookup does not fall back to V1' );
			}
		}
	}

	// HTTP 200 is only a valid quote when it contains exactly the requested
	// cart and a finite tax amount for each line. Zero tax is a valid result.
	$address = new TaxCloud\Address( '1 Main St', '', 'Raleigh', 'NC', '27601' );
	$quote_package = array( 'contents' => array(), 'fees' => array( (object) array( 'id' => 'fee-a', 'amount' => 10 ), (object) array( 'id' => 'fee-b', 'amount' => 5 ) ),
		'shipping' => null, 'user' => array( 'ID' => 42 ), 'origin' => $address, 'destination' => $address, 'certificate' => null );
	$valid_cart = array( 'cartId' => '42_0', 'lineItems' => array( array( 'index' => 0, 'tax' => array( 'amount' => 0 ) ), array( 'index' => 1, 'tax' => array( 'amount' => 1.25 ) ) ) );
	$invalid_quotes = array(
		'missing items' => array( 'unexpected' => true ),
		'empty items' => array( 'items' => array() ),
		'scalar items' => array( 'items' => 'invalid' ),
		'scalar cart' => array( 'items' => array( 'invalid' ) ),
		'extra cart' => array( 'items' => array( $valid_cart, $valid_cart ) ),
	);
	foreach ( array( null, '', 'another-cart' ) as $cart_id ) {
		$cart = $valid_cart; $cart['cartId'] = $cart_id;
		$invalid_quotes['wrong cart ID ' . var_export( $cart_id, true )] = array( 'items' => array( $cart ) );
	}
	foreach ( array( null, 'invalid', array(), array( $valid_cart['lineItems'][0] ), array( $valid_cart['lineItems'][0], $valid_cart['lineItems'][0] ),
		array( array( 'index' => 9, 'tax' => array( 'amount' => 0 ) ), $valid_cart['lineItems'][1] ), array( 'invalid', $valid_cart['lineItems'][1] ) ) as $i => $lines ) {
		$cart = $valid_cart; $cart['lineItems'] = $lines;
		$invalid_quotes['invalid line collection ' . $i] = array( 'items' => array( $cart ) );
	}
	foreach ( array( null, false, 'invalid', array() ) as $i => $tax ) {
		$cart = $valid_cart; $cart['lineItems'][0]['tax']['amount'] = $tax;
		$invalid_quotes['invalid tax ' . $i] = array( 'items' => array( $cart ) );
	}
	foreach ( $invalid_quotes as $name => $response ) {
		Routing_Http::reset( 'v3' );
		Routing_Http::$body = $response;
		$result = ( new Routing_Order( new WC_Order() ) )->lookup( $quote_package );
		expect_same( true, is_wp_error( $result['response'] ), $name . ' must report a lookup error' );
		expect_same( 1, SST_Rate_Limit::$count, $name . ' counts the attempted request' );
		expect_same( array(), Routing_Http::$v1, $name . ' never falls back to V1' );
		$calculation = new Routing_Calculation( new WC_Order() );
		$calculation->test_package = $result;
		expect_same( false, $calculation->calculate_taxes(), $name . ' cannot be treated as a successful zero-tax calculation' );
		expect_same( 1, count( $calculation->errors ), $name . ' reaches the checkout/order error handler' );
		expect_same( 0, $calculation->updates, $name . ' never finalizes tax totals' );
	}
	Routing_Http::reset( 'v3' );
	$calculation = new Routing_Calculation( new WC_Order() );
	$calculation->test_package = array( 'response' => new WP_Error( 'lookup_error', 'Authorization failed for test-login at /connections/test-connection/carts' ) );
	$calculation->calculate_taxes();
	check_logs( 'Lookup failure with a connection URL', $calculation->errors );
	expect_same( 'Failed to calculate sales tax: Authorization failed for [redacted] at /connections/[redacted]/carts', $calculation->errors[0], 'Preserve safe error details' );

	$credential_errors = array(
		'Invalid apiLoginID and/or apiKey' => 'Invalid apiLoginID and/or apiKey',
		'APILoginID and/or APIKey is invalid' => 'APILoginID and/or APIKey is invalid',
		'The Merchant for this APILoginID has been disabled' => 'The Merchant for this APILoginID has been disabled',
		'Rejected "apiKey":"old-secret\\"with spaces" during lookup' => 'Rejected [redacted] during lookup',
		'Rejected tc_id=old-secret-login&tc_key=old-secret-key while authenticating' => 'Rejected [redacted]&[redacted] while authenticating',
		'Rejected Authorization: Bearer old-secret-token for the connection' => 'Rejected [redacted] for the connection',
		'Rejected request: {"apiLoginID":"old-secret-login","apiKey":"old-secret-key","destination":"Customer address"}' => 'Rejected request: [redacted]',
	);
	foreach ( $credential_errors as $reason => $expected ) {
		Routing_Http::reset( 'v1' );
		$calculation = new Routing_Calculation( new WC_Order() );
		$calculation->test_package = array( 'response' => new WP_Error( 'lookup_error', $reason ) );
		$calculation->calculate_taxes();
		expect_same( array( "Failed to calculate sales tax: $expected" ), $calculation->errors, 'Credential error keeps the readable rejection detail' );
	}

	Routing_Http::reset( 'v1' );
	$disabled_merchant = 'The Merchant for this APILoginID has been disabled';
	Routing_Http::$v1_error = $disabled_merchant;
	$wc_order = new WC_Order();
	$order    = new Routing_Order( $wc_order );
	$order->set_packages( array( array(
		'api_version'     => 'v1',
		'cart_id'         => 'stored-cart',
		'customer_id'     => 42,
		'shipping_method' => 'flat_rate:7',
		'cart_items'      => array( array( 'type' => 'shipping', 'id' => 'SHIPPING', 'tic' => 11010, 'price' => 10, 'qty' => 1 ) ),
	) ) );
	expect_same( false, $order->do_capture(), 'V1 capture fails for a disabled merchant' );
	expect_same( array( "Failed to capture order 42: $disabled_merchant." ), $order->errors, 'V1 capture preserves the rejection reason' );
	expect_same( 'pending', $order->get_taxcloud_status(), 'Rejected capture stays pending' );
	$order->update_meta( 'status', 'captured' );
	expect_same( false, $order->do_refund( new Routing_Refund() ), 'V1 refund fails for a disabled merchant' );
	expect_same( array( "Failed to sync refund for order 42 to TaxCloud: $disabled_merchant." ), $wc_order->notes, 'V1 refund note preserves the rejection reason' );
	expect_same( 'captured', $order->get_taxcloud_status(), 'Rejected refund stays captured' );

	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'addresses', array( '{"city":"Raleigh"}' ) );
	$integration = new class extends SST_Integration {
		public function __construct() {}
		public function generate_debug_report() { return parent::generate_debug_report(); }
		protected function get_system_status_report() { return array(); }
		protected function tail_log( $handle, $lines = 1 ) { return 'N/A'; }
	};
	$report = $integration->generate_debug_report();
	foreach ( array( 'tc_id' => 'test-login', 'tc_key' => 'test-connection' ) as $key => $secret ) {
		expect_same( true, false !== strpos( $report, '"' . $key . '": "[redacted]"' ), "$key is masked in the report" );
		expect_same( false, strpos( $report, $secret ), "$key value is absent from the report" );
		expect_same( $secret, SST_Settings::get( $key ), "$key is still available for TaxCloud requests" );
	}
	expect_same( true, false !== strpos( $report, '"api_version": "v3"' ), 'Report preserves the API version' );
	expect_same( true, false !== strpos( $report, '"city": "Raleigh"' ), 'Report preserves decoded origin addresses' );

	Routing_Http::reset( 'v3' );
	$valid_cart['lineItems'] = array_reverse( $valid_cart['lineItems'] );
	Routing_Http::$body = array( 'items' => array( $valid_cart ) );
	$result = ( new Routing_Order( new WC_Order() ) )->lookup( $quote_package );
	expect_same( array( '42_0' => array( 1 => 1.25, 0 => 0 ) ), $result['response'], 'Valid zero tax and reordered line results retain their indices' );

	// The shared certificate mapper must reject missing V3 descriptions before
	// authentication/HTTP, while retaining V1's existing optional Resale value.
	foreach ( array( 'v1', 'v3' ) as $version ) {
		Routing_Http::reset( $version );
		$certificate = new TaxCloud\ExemptionCertificate( array( new TaxCloud\ExemptState( 'NC', 'Resale', 'QA-ONLY' ) ), false, '',
			'QA', 'Buyer', '', '1 Main St', '', 'Raleigh', 'NC', '27601', new TaxCloud\TaxID( 'FEIN', 'QA-ONLY', 'NC' ), 'RetailTrade', '', 'Resale', '   ' );
		try {
			$id = SST_Certificates::add_certificate_object( $certificate, 42 );
			expect_same( 'v1', $version, 'Blank descriptions are accepted only by legacy certificate registration' );
			expect_same( 'legacy-certificate', $id, 'V1 certificate registration remains unchanged' );
		} catch ( \InvalidArgumentException $error ) {
			expect_same( 'v3', $version, 'V3 validates the missing description' );
			expect_same( 'Please enter the exemption reason description.', $error->getMessage(), 'Missing description gives an actionable validation message' );
			expect_same( array(), Routing_Http::$v3, 'Invalid certificate does not reach HTTP' );
		}
	}

	// develop already reads saved certificates using V3, even with V1 selected.
	foreach ( array( 'v1', 'v3' ) as $version ) {
		Routing_Http::reset( $version );
		Routing_Http::$body = array( 'items' => array( array( 'certificateId' => 'shared-v3-certificate',
			'customerId' => '42', 'customerName' => 'QA Buyer', 'customerBusinessType' => 'RetailTrade',
			'reason' => 'Resale', 'reasonDescription' => 'QA resale', 'singlePurchase' => false,
			'address' => array( 'line1' => '1 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601' ),
			'states' => array( array( 'abbreviation' => 'NC' ) ), 'createdDate' => '2026-01-01T00:00:00Z' ) ) );
		$certificates = SST_Certificates::get_certificates( 42 );
		expect_same( array( 'shared-v3-certificate' ), array_keys( $certificates ), 'Both settings retain develop\'s existing V3 saved certificates' );
		assert_route( 'v3', '', '/tax/exemption-certificates', 'Existing V3 certificates avoid unnecessary legacy fallback' );
		expect_same( true, SST_Certificates::certificate_covers_state( $certificates['shared-v3-certificate'], 'NC', 42 ), 'Shared certificate state coverage remains usable' );
	}

	// Submitted tax IDs survive V3's intentionally smaller schema, cache expiry,
	// refreshes and API switches. Local metadata must never invent availability.
	foreach ( array( 'v1', 'v3' ) as $created_version ) {
		foreach ( array( 'FEIN', 'StateIssued' ) as $tax_type ) {
			Routing_Http::reset( $created_version );
			Routing_Http::$body = array( 'certificateId' => 'v3-certificate' );
			$submitted = new TaxCloud\TaxID( $tax_type, 'QA-TAX-ID', 'NC' );
			$certificate = new TaxCloud\ExemptionCertificate( array( new TaxCloud\ExemptState( 'NC', 'Other', 'QA-TAX-ID' ) ), false, '',
				'QA', 'Buyer', '', '1 Main St', '', 'Raleigh', 'NC', '27601', $submitted, 'Other', 'QA business', 'Other', 'QA test' );
			$id = SST_Certificates::add_certificate_object( $certificate, 42 );
			expect_same( 1, count( Routing_Http::$user_meta[42] ), 'Successful reusable creation retains tax ID details' );
			$remote = array( 'certificateId' => $id, 'customerId' => '42', 'customerName' => 'QA Buyer',
				'customerBusinessType' => 'Other', 'reason' => 'Other', 'states' => array( array( 'abbreviation' => 'NC' ) ) );
			Routing_Http::$body = array( 'items' => array( $remote ) );
			foreach ( array( 'v1', 'v3' ) as $read_version ) {
				SST_Settings::set( 'api_version', $read_version );
				SST_Certificates::delete_certificates( 42 );
				$fetched = SST_Certificates::get_certificate( $id, 42 );
				expect_same( $submitted->jsonSerialize(), $fetched->getDetail()->getPurchaserTaxID()->jsonSerialize(), "$created_version to $read_version: tax type, number and issuing state survive refresh" );
				$requests = count( Routing_Http::$v3 );
				$cached = SST_Certificates::get_certificates( 42, false );
				expect_same( $submitted->jsonSerialize(), $cached[$id]->getDetail()->getPurchaserTaxID()->jsonSerialize(), 'Cached reads retain the same tax ID details' );
				expect_same( $requests, count( Routing_Http::$v3 ), 'Cached reads do not issue HTTP requests' );
				$display = SST_Certificates::format_certificate( $fetched );
				expect_same( sst_prettify( $tax_type ), $display['TaxType'], 'View displays the submitted tax ID type' );
				expect_same( 'QA-TAX-ID', $display['IDNumber'], 'View displays the submitted tax ID number' );
			}
			expect_same( '', SST_Certificates::get_certificate( $id, 43 )->getDetail()->getPurchaserTaxID()->getIDNumber(), 'Tax IDs are private to their customer' );
			SST_Settings::set( 'tc_key', 'other-connection' );
			expect_same( '', SST_Certificates::get_certificate( $id, 42 )->getDetail()->getPurchaserTaxID()->getIDNumber(), 'Tax IDs are private to their connection even with a cached matching ID' );
			SST_Settings::set( 'tc_key', 'test-connection' );
			Routing_Http::$body = array( 'items' => array() );
			SST_Certificates::delete_certificates( 42 );
			expect_same( array(), SST_Certificates::get_certificates( 42 ), 'Retained tax IDs cannot resurrect a certificate removed remotely' );
			Routing_Http::$body = array( 'items' => array( $remote ) );
			SST_Certificates::delete_certificates( 42 );
			SST_Certificates::get_certificates( 42 );
			Routing_Http::$fail = true;
			try { SST_Certificates::delete_certificate( $id, 42 ); } catch ( \Throwable $error ) {}
			expect_same( 1, count( Routing_Http::$user_meta[42] ), 'Failed remote deletion retains the local tax ID' );
			Routing_Http::$fail = false;
			SST_Certificates::delete_certificates( 42 );
			SST_Certificates::delete_certificate( $id, 42 );
			expect_same( array(), Routing_Http::$user_meta[42], 'Successful remote deletion removes the local tax ID' );
		}
	}
	$unknown = SST_Certificates::format_certificate( SST_Certificates::build_v1_cert_from_v3( $remote ) );
	expect_same( 'Not available', $unknown['TaxType'], 'Unknown tax ID type is not fabricated as FEIN' );
	expect_same( 'Not available', $unknown['IDNumber'], 'Unavailable tax ID is explicitly identified' );
	Routing_Http::reset( 'v3' );
	Routing_Http::$fail = true;
	try { SST_Certificates::add_certificate_object( $certificate, 42 ); } catch ( \Throwable $error ) {}
	expect_same( array(), Routing_Http::$user_meta, 'Failed registration does not retain tax ID details' );

	// Data Import was already a V3 integration on develop. V1 selection must
	// neither disable it nor send the imported order to AuthorizedWithCapture.
	foreach ( array( 'v1', 'v3' ) as $version ) {
		Routing_Http::reset( $version );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		$address = new TaxCloud\Address( '1 Main St', '', 'Raleigh', 'NC', '27601' );
		$order = new Routing_Order( new WC_Order() );
		$package = $order->import_package( array( 'contents' => array(), 'fees' => array( (object) array( 'id' => 'handling', 'amount' => 5, 'tax' => 0.5 ) ),
			'shipping' => null, 'map' => array(), 'user' => array( 'ID' => 42 ), 'origin' => $address, 'destination' => $address, 'certificate' => null ) );
		expect_same( 'v3', $package['api_version'], 'Data Import packages belong to V3 in both settings' );
		$order->set_packages( array( $package ) );
		$order->save_meta_data();
		expect_same( true, $order->do_capture(), 'Existing V3 Data Import succeeds with either selection' );
		expect_same( 'GET', Routing_Http::$v3[0][0], 'Check for an existing import before posting' );
		array_shift( Routing_Http::$v3 );
		assert_route( 'v3', '', '/tax/connections/test-connection/orders', 'Existing Data Import remains V3' );
		$payload = json_decode( Routing_Http::$v3[0][2]['body'], true );
		expect_same( 0.5, $payload['lineItems'][0]['tax']['amount'], 'Data Import preserves the WooCommerce fee tax' );
		Routing_Http::$v3 = array();
		Routing_Http::$body = array();
		expect_same( true, $order->do_refund( new Routing_Fee_Refund() ), 'Existing Data Import refund succeeds in both settings' );
		assert_route( 'v3', '', '/tax/connections/test-connection/orders/refunds/42_0', 'Existing Data Import refunds remain V3' );
	}

	// Both Data Import entry points share the post-lock guard, including a
	// retry with an interrupted upload journal and a previously accepted POST.
	foreach ( array( false, true ) as $retry ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		$shipping_package = $package;
		$shipping_package['sst_shipping_ref'] = SST_Shipping_Destination::reference(
			array( 'country' => 'US', 'state' => 'NC', 'city' => 'Raleigh', 'address' => '1 Main St', 'postcode' => '27601' )
		);
		$order = new Routing_Order( new WC_Order() );
		$order->set_packages( array( $shipping_package ) );
		$order->save_meta_data();
		if ( $retry ) {
			Routing_Http::$import_fault = 'lost';
			expect_same( true, is_wp_error( $order->capture_data_import_manually() ), 'Fixture loses the original upload response' );
			Routing_Http::$import_fault = '';
		}
		$journal = $order->get_meta( 'data_import_upload' );
		Routing_Http::$v3 = array();
		WC_Order::$shipping_postcode = '27602';
		$error = $order->capture_data_import_manually();
		expect_same( 'sst_shipping_review', $error->get_error_code(), 'Manual Data Import reports the shipping hold' );
		expect_same( false, $order->do_capture(), 'Automatic Data Import also blocks mismatched saved packages' );
		expect_same( array(), Routing_Http::$v3, 'Shipping review makes no Data Import requests' );
		expect_same( $journal, $order->get_meta( 'data_import_upload' ), 'Shipping review leaves the upload journal unchanged' );
		expect_same( 'pending', $order->get_shipping_review(), 'Data Import hold persists on reload' );
		WC_Order::$shipping_postcode = '27601';
		expect_same( true, $order->capture_data_import_manually(), 'Restoring the original destination permits normal Data Import recovery' );
		expect_same( '', $order->get_shipping_review(), 'Data Import recovery clears the shipping hold' );
		expect_same( $shipping_package['sst_shipping_ref'], $order->get_meta( 'shipping_reference' ), 'Metadata-only capture retains the shipping reference' );
		$writes = array_filter( Routing_Http::$v3, static function ( $request ) { return 'POST' === $request[0] && false !== strpos( $request[1], '/orders' ); } );
		expect_same( $retry ? 0 : 1, count( $writes ), 'Data Import never repeats a confirmed remote sale' );
		foreach ( $writes as $request ) {
			expect_same( false, strpos( $request[2]['body'], 'sst_shipping_ref' ), 'Data Import payload omits the internal reference' );
		}
	}

	// The real admin handler must reject recalculation before WooCommerce
	// can save line items or take over an international tax calculation.
	foreach ( array( 'US', 'CA' ) as $country ) {
		foreach ( array( 'active', 'unflagged' ) as $review_state ) {
			Routing_Http::reset( 'v3' );
			$routing_order = new WC_Order();
			$order = new SST_Order( $routing_order );
			$order->set_packages( array( $shipping_package ) );
			WC_Order::$shipping_postcode = '27602';
			if ( 'active' === $review_state ) {
				$order->check_shipping_review( true );
			}
			$_POST = array( 'order_id' => '42', 'country' => $country, 'state' => 'NC', 'city' => 'Raleigh', 'postcode' => '27602', 'items' => 'order_item_qty%5B11%5D=2', 'security' => 'calc-totals' );
			try {
				SST_Ajax::calc_line_taxes();
				throw new LogicException( "$country $review_state request fell through to WooCommerce" );
			} catch ( Routing_Ajax_Response $response ) {
				expect_same( $order->get_shipping_review_message(), $response->getMessage(), "$country $review_state shows the shipping review" );
			}
			expect_same( 'pending', $order->get_shipping_review(), "$country $review_state persists the review" );
			expect_same( 1, count( $routing_order->notes ), "$country $review_state produces just one note" );
			expect_same( array(), Routing_Http::$v3, "$country $review_state calls no TaxCloud API" );
		}
	}

	foreach ( array( 'pending', 'captured', 'partially_refunded' ) as $status ) {
		Routing_Http::reset( 'v3' );
		$routing_order = new WC_Order();
		$order = new SST_Order( $routing_order );
		$order->set_packages( 'pending' === $status ? array( $shipping_package ) : array() );
		$order->update_meta( 'status', $status );
		$_POST = array( 'order_id' => '42', 'country' => 'CA', 'state' => 'BC', 'city' => 'Vancouver', 'postcode' => 'V5K 0A1', 'items' => '', 'security' => 'calc-totals' );
		try {
			SST_Ajax::calc_line_taxes();
			throw new LogicException( "$status request fell through to WooCommerce before the address was saved" );
		} catch ( Routing_Ajax_Response $response ) {
			expect_same( true, false !== strpos( $response->getMessage(), 'Save the shipping address' ), "$status gets a message to save the address first" );
		}
		expect_same( '', $order->get_shipping_review(), "$status has no persisted discrepancy from the unsaved form" );
	}

	Routing_Http::reset( 'v3' );
	WC_Order::$status = 'pending';
	$routing_order = new WC_Order();
	( new SST_Order( $routing_order ) )->set_packages( array( $shipping_package ) );
	SST_Ajax::calc_line_taxes();
	expect_same( '', ( new SST_Order( $routing_order ) )->get_shipping_review(), 'Unpaid non-US recalculation still falls through to WooCommerce' );

	// The manual-capture AJAX endpoint surfaces the existing review exactly
	// once. Use the Data Import store stub so the real lock and reload run.
	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	Routing_Http::$import = true;
	$routing_order = new WC_Order();
	$order = new SST_Order( $routing_order );
	$order->set_packages( array( $shipping_package ) );
	$order->save_meta_data();
	WC_Order::$shipping_postcode = '27602';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( 'order_id' => '42', 'nonce' => 'sst_capture_order_42' );
	foreach ( array( 'first click', 'retry' ) as $attempt ) {
		$routing_order = new WC_Order();
		try {
			SST_Ajax::capture_order();
			throw new LogicException( 'Expected a shipping review AJAX response' );
		} catch ( Routing_Ajax_Response $response ) {
			expect_same( 409, $response->getCode(), "$attempt returns a conflict response" );
			expect_same( 'sst_shipping_review', $response->body['outcome'], "$attempt returns the shipping review outcome" );
			expect_same( false, $response->body['eligible'], "$attempt removes the capture action" );
			expect_same( array(), $routing_order->notes, "$attempt adds no generic failure note" );
		}
	}
	$order = new SST_Order( new WC_Order() );
	expect_same( array( $order->get_shipping_review_message() ), WC_Order::$private_notes, 'Manual capture and retry produce a single private shipping warning' );
	expect_same( 'pending', WC_Order::$persisted_meta['_wootax_shipping_review_noted'], 'The private review note marker is saved' );
	expect_same( array(), Routing_Http::$v3, 'Manual capture retries send no API requests' );
	$_POST = array();

	// An imported order must carry the certificate that explains its zero tax.
	$certificate_id = '10762000-1234-4321-abcd-123456789abc';
	$illinois = array( 'city' => 'Chicago', 'countryCode' => 'US', 'line1' => '1 Main St', 'state' => 'IL', 'zip' => '60601' );
	$resale_certificate = SST_Certificates::build_v1_cert_from_v3( array(
		'certificateId' => $certificate_id,
		'customerName'  => 'Test reseller',
		'states' => array( array( 'abbreviation' => 'IL' ) ),
		'reason' => 'Resale',
	) );
	$exempt_package = $package;
	$exempt_package['destination'] = $illinois;
	$exempt_package['cart_items'] = array(
		array(
			'type' => 'line_item', 'cart_id' => 'product-key', 'index' => 0, 'itemId' => '7',
			'price' => 14.95, 'quantity' => 1, 'tax' => array( 'amount' => 0, 'rate' => 0 ),
		),
	);
	$certificate_upload_cases = array(
		'Stored package certificate'     => array( $certificate_id, '', 'IL', 0, true, true ),
		'Stored order certificate'       => array( '', $certificate_id, 'IL', 0, true, true ),
		'Customer certificate at capture' => array( '', '', 'IL', 0, true, true ),
		'Zero tax with no certificate'   => array( '', '', 'IL', 0, false, false ),
		'No selection outside covered state' => array( '', '', 'WI', 0, true, false ),
		'No selection with tax charged' => array( '', '', 'IL', 1.20, true, false ),
		'Certificate for another state'  => array( $certificate_id, '', 'WI', 0, true, false ),
		"Another customer's certificate" => array( $certificate_id, '', 'IL', 0, false, false ),
		'WooCommerce charged tax'        => array( $certificate_id, '', 'IL', 1.20, true, false ),
		'Legacy certificate hash'        => array( md5( $certificate_id ), '', 'IL', 0, true, false ),
	);
	foreach ( $certificate_upload_cases as $label => list( $package_cert, $order_cert, $state, $tax, $owned, $expected ) ) {
		Routing_Http::reset( $order_cert ? 'v1' : 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		SST_Certificates::set_certificates( 42, array() );
		SST_Certificates::set_certificates( $owned ? 42 : 43, array( $certificate_id => $resale_certificate ) );
		WC_Order::$capture_items = array(
			11 => new Routing_Capture_Item( 11, 'line_item', $tax, array( '_sst_cart_item_key' => 'product-key' ) ),
		);
		$upload_package = $exempt_package;
		$upload_package['destination']['state'] = $state;
		$upload_package['destination']['zip']   = 'IL' === $state ? '60601' : '53202';
		$upload_package['certificate_id'] = $package_cert;
		$order = new Routing_Order( new WC_Order() );
		$order->set_certificate_id( $order_cert );
		$order->set_packages( array( $upload_package ) );
		$order->save_meta_data();

		$result = $order_cert ? $order->capture_data_import_manually() : $order->do_capture();
		expect_same( true, $result, "$label: capture completes" );
		$remote = Routing_Http::$remote['42_0'];
		$expected_exemption = $expected ? array( 'exemptionId' => $certificate_id, 'isExempt' => true ) : null;
		expect_same( $expected_exemption, $remote['exemption'] ?? null, "$label: exemption in uploaded payload" );
		expect_same( $tax, $remote['lineItems'][0]['tax']['amount'], "$label: WooCommerce tax amount is preserved" );
	}

	// Imported checkout packages predate the admin's certificate selection.
	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	SST_Certificates::set_certificates( 42, array( $certificate_id => $resale_certificate ) );
	$routing_order = new WC_Order();
	$routing_order->meta['_wootax_packages'] = array( $exempt_package );
	$_POST = array( 'exempt_cert' => $certificate_id );
	( new SST_Order_Controller() )->save_certficiate( 42 );
	expect_same( $certificate_id, $routing_order->get_meta( '_wootax_exempt_cert' ), 'Data Import admin save preserves an owned certificate despite unexempted packages' );
	$_POST = array( 'exempt_cert' => 'ffffffff-ffff-ffff-ffff-ffffffffffff' );
	( new SST_Order_Controller() )->save_certficiate( 42 );
	expect_same( $certificate_id, $routing_order->get_meta( '_wootax_exempt_cert' ), 'Data Import admin save rejects a certificate outside the customer list' );
	$_POST = array();

	foreach ( array( 'missing-exemption', 'taxed-exemption' ) as $fault ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		Routing_Http::$import_fault = $fault;
		SST_Certificates::set_certificates( 42, array( $certificate_id => $resale_certificate ) );
		WC_Order::$capture_items = array(
			11 => new Routing_Capture_Item( 11, 'line_item', 0, array( '_sst_cart_item_key' => 'product-key' ) ),
		);
		$order = new Routing_Order( new WC_Order() );
		$order->set_certificate_id( $certificate_id );
		$order->set_packages( array( $exempt_package ) );
		$order->save_meta_data();
		$error = $order->capture_data_import_manually();
		expect_same( 'sst_capture_mismatch', $error->get_error_code(), "$fault: remote tax treatment does not match the upload" );
		expect_same( true, false !== strpos( $error->get_error_message(), 'have support void the TaxCloud order' ), "$fault: mismatch explains how to correct the remote order" );
		$diagnostic = end( Routing_Http::$logs )['_context'];
		check_logs( 'Data Import mismatch' );
		expect_same( array( array( 'amount' => 0.0, 'rate' => 0.0 ) ), $diagnostic['expected_tax'], "$fault: diagnostic records the uploaded tax" );
		expect_same( 'taxed-exemption' === $fault ? 1.20 : 0, $diagnostic['returned_tax'][0]['amount'], "$fault: diagnostic records the remote tax" );
		expect_same( 'pending', $order->get_taxcloud_status(), "$fault: the order remains pending" );

		Routing_Http::$v3 = array();
		expect_same( 'sst_capture_mismatch', $order->capture_data_import_manually()->get_error_code(), "$fault: retry still reports the mismatch" );
		expect_same( array( 'GET' ), array_column( Routing_Http::$v3, 0 ), "$fault: retry does not reupload an existing order" );
	}

	// A pre-release recovery snapshot has no certificate in its fingerprint.
	// If that request reached TaxCloud, an upgrade must retain it for review.
	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	Routing_Http::$import = true;
	Routing_Http::$import_fault = 'lost';
	SST_Certificates::set_certificates( 42, array( $certificate_id => $resale_certificate ) );
	$wc_order = new WC_Order();
	$order = new Routing_Order( $wc_order );
	$order->set_certificate_id( $certificate_id );
	$order->set_packages( array( $package ) );
	$order->save_meta_data();
	expect_same( true, is_wp_error( $order->capture_data_import_manually() ), 'Lost response retains recovery data' );
	$legacy_data = $wc_order->get_data();
	foreach ( $wc_order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
		$legacy_data['items'][ $item->get_id() ] = $item->get_data();
	}
	$upload = json_decode( WC_Order::$persisted_meta['_wootax_data_import_upload'], true );
	$upload['fingerprint'] = hash( 'sha256', wp_json_encode( $legacy_data ) );
	WC_Order::$persisted_meta['_wootax_data_import_upload'] = wp_json_encode( $upload );
	Routing_Http::$v3 = array();
	expect_same( 'sst_capture_changed', $order->capture_data_import_manually()->get_error_code(), 'Legacy certificate snapshot with a remote order requires review' );
	expect_same( array( 'GET' ), array_column( Routing_Http::$v3, 0 ), 'Upgrade recovery never duplicates the remote order' );

	// A late tax provider can leave zero tax in checkout packages. Older
	// classic orders can record shipping tax only in the order summary.
	foreach ( array( 0.0, 0.88 ) as $shipping_line_tax ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		WC_Order::$shipping_tax = 0.88;
		WC_Order::$capture_items = array(
			11 => new Routing_Capture_Item( 11, 'line_item', 1.33, array( '_sst_cart_item_key' => 'product-key' ) ),
			12 => new Routing_Capture_Item( 12, 'shipping', $shipping_line_tax ),
			13 => new Routing_Fee_Item( 13 ),
		);
		$checkout_package = $package;
		$checkout_package['shipping_method'] = 'flat_rate';
		$checkout_package['cart_items'] = array(
			array( 'type' => 'line_item', 'cart_id' => 'product-key', 'index' => 0, 'itemId' => '7', 'price' => 14.95, 'quantity' => 1, 'tax' => array( 'amount' => 0, 'rate' => 0 ) ),
			array( 'type' => 'shipping', 'cart_id' => '0', 'index' => 1, 'itemId' => 'SHIPPING', 'price' => 9.95, 'quantity' => 1, 'tax' => array( 'amount' => 0, 'rate' => 0 ) ),
			array_replace( $package['cart_items'][0], array( 'index' => 2, 'tax' => array( 'amount' => 0, 'rate' => 0 ) ) ),
		);
		$order = new Routing_Order( new WC_Order() );
		$order->set_packages( array( $checkout_package ) );
		$order->save_meta_data();
		expect_same( true, $order->do_capture(), 'Data Import captures checkout packages with stale tax' );
		$lines = Routing_Http::$remote['42_0']['lineItems'];
		expect_same( array( 1.33, 0.88, 0.5 ), array_column( array_column( $lines, 'tax' ), 'amount' ), 'Capture sends saved product, shipping, and fee tax' );
		expect_same( array( 0, 1, 2 ), array_column( $lines, 'index' ), 'Tax refresh preserves capture line indexes' );
	}

	foreach ( array( false, true ) as $shipping_summary_only ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		WC_Order::$shipping_tax = 1.03;
		// The same product and method appear in two packages. Order item
		// insertion order differs from the saved cart package order.
		WC_Order::$capture_items = array(
			21 => new Routing_Capture_Item( 21, 'line_item', 2.00, array( '_sst_cart_item_key' => 'other-product-key' ) ),
			22 => new Routing_Capture_Item( 22, 'shipping', $shipping_summary_only ? 0 : 0.15, array( '_sst_shipping_package_key' => '1' ) ),
			11 => new Routing_Capture_Item( 11, 'line_item', 1.33, array( '_sst_cart_item_key' => 'product-key' ) ),
			12 => new Routing_Capture_Item( 12, 'shipping', $shipping_summary_only ? 0 : 0.88, array( '_sst_shipping_package_key' => '0' ) ),
		);
		$first = $checkout_package;
		unset( $first['cart_items'][2] );
		$second = $first;
		$second['cart_items'][0]['cart_id'] = 'other-product-key';
		$second['cart_items'][1]['cart_id'] = '1';
		$second['origin']['city'] = 'Durham';

		$order = new Routing_Order( new WC_Order() );
		$order->set_packages( array( $first, $second ) );
		$order->save_meta_data();
		if ( $shipping_summary_only ) {
			expect_same( 'sst_capture_tax', $order->capture_data_import_manually()->get_error_code(), 'Aggregate shipping tax cannot identify the taxes for multiple shipments' );
			expect_same( array(), Routing_Http::$v3, 'Ambiguous shipping tax sends no capture requests' );
			continue;
		}
		expect_same( true, $order->capture_data_import_manually(), 'Data Import preserves taxes for distinct shipments of the same product' );
		foreach ( array( array( 1.33, 0.88 ), array( 2, 0.15 ) ) as $index => $taxes ) {
			$upload = Routing_Http::$remote[ '42_' . $index ];
			expect_same( $taxes, array_column( array_column( $upload['lineItems'], 'tax' ), 'amount' ), 'Capture taxes are matched by cart and shipping package keys' );
		}
		expect_same( 'Durham', Routing_Http::$remote['42_1']['origin']['city'], 'Tax refresh keeps the second package origin' );
	}

	foreach ( array( 'lookup', 'lost', 'malformed', 'partial' ) as $fault ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		SST_Settings::set( 'capture_orders_in_taxcloud', 'no' );
		Routing_Http::$import = true;
		Routing_Http::$import_fault = $fault;
		WC_Order::$fees = 'partial' === $fault ? 2 : 1;
		$order = new Routing_Order( new WC_Order() );
		$order->set_packages( array_fill( 0, WC_Order::$fees, $package ) );
		$order->save_meta_data();

		expect_same( false, $order->do_capture(), 'Automatic capture respects the capture setting' );
		Routing_Http::$capture_allowed = false;
		expect_same( 'sst_capture_unavailable', $order->capture_data_import_manually()->get_error_code(), 'Filter can veto a manual import' );
		expect_same( array(), Routing_Http::$v3, 'Skipped captures never reach TaxCloud' );
		Routing_Http::$capture_allowed = true;
		Routing_Http::$during_upload = function() {
			SST_Settings::set( 'capture_orders_in_taxcloud', 'yes' );
			$other = new Routing_Order( new WC_Order() );
			expect_same( false, $other->do_capture(), 'Overlapping automatic capture cannot start' );
			SST_Settings::set( 'capture_orders_in_taxcloud', 'no' );
		};

		expect_same( true, is_wp_error( $order->capture_data_import_manually() ), 'Failed response is reported for ' . $fault );
		expect_same( 'pending', $order->get_taxcloud_status(), 'Failure leaves TaxCloud status pending' );
		$posts = array_values( array_filter( Routing_Http::$v3, function( $request ) { return 'POST' === $request[0]; } ) );
		expect_same( 'lookup' === $fault ? 0 : WC_Order::$fees, count( $posts ), 'Upload posts before retry' );
		Routing_Http::$v3 = array();
		Routing_Http::$import_fault = '';
		if ( 'lookup' !== $fault ) {
			SST_Settings::set( 'tc_key', 'other-connection' );
			expect_same( 'sst_capture_changed', $order->capture_data_import_manually()->get_error_code(), 'Changed connection cannot resume a frozen upload' );
			SST_Settings::set( 'tc_key', 'test-connection' );
			++WC_Order::$fees;
			expect_same( 'sst_capture_changed', $order->capture_data_import_manually()->get_error_code(), 'Changed order cannot resume a frozen upload' );
			--WC_Order::$fees;
			$posts = array_filter( Routing_Http::$v3, function( $request ) { return 'POST' === $request[0]; } );
			expect_same( array(), $posts, 'Changed uploaded order sends no POST' );
		}
		expect_same( true, $order->capture_data_import_manually(), 'Unchanged order can retry ' . $fault );
		expect_same( 'captured', $order->get_taxcloud_status(), 'Only a complete upload marks the order captured' );
		$posts = array_values( array_filter( Routing_Http::$v3, function( $request ) { return 'POST' === $request[0]; } ) );
		expect_same( in_array( $fault, array( 'lookup', 'partial' ), true ) ? 1 : 0, count( $posts ), 'Retry only posts the package missing from TaxCloud' );
		if ( 'partial' === $fault ) {
			expect_same( '42_1', json_decode( $posts[0][2]['body'], true )['orderId'], 'Retry preserves the original second package ID' );
		}
		expect_same( WC_Order::$fees, count( Routing_Http::$remote ), 'One order per package after retries' );
	}

	// Rejected Processing uploads can be completed or corrected before retry.
	// Only a complete GET/404 check permits discarding the original snapshot.
	foreach ( array( 'reject', 'validation' ) as $fault ) {
		foreach ( array( false, true ) as $automatic ) {
			Routing_Http::reset( 'v3' );
			SST_Settings::set( 'data_mover', true );
			Routing_Http::$import = true;
			Routing_Http::$import_fault = $fault;
			WC_Order::$status = 'processing';
			WC_Order::$fees = 2;
			$order = new Routing_Order( new WC_Order() );
			$order->set_packages( array_fill( 0, 2, $package ) );
			$order->save_meta_data();
			$capture = function() use ( $automatic, $order ) {
				return $automatic ? $order->do_capture() : $order->capture_data_import_manually();
			};
			$result = $capture();
			expect_same( true, $automatic ? false === $result : is_wp_error( $result ), 'Initial upload is rejected' );
			expect_same( array(), Routing_Http::$remote, 'Rejected upload created no packages' );
			$original = WC_Order::$persisted_meta['_wootax_data_import_upload'];

			WC_Order::$status = 'completed';
			WC_Order::$date_completed = new DateTimeImmutable( '2026-11-17T12:00:00+00:00' );
			WC_Order::$city = 'Durham';
			WC_Order::$fee_price = 12;
			Routing_Http::$import_fault = 'lookup';
			$result = $capture();
			expect_same( true, $automatic ? false === $result : 'sst_capture_lookup' === $result->get_error_code(), 'Unavailable GET cannot clear the frozen upload' );
			expect_same( $original, WC_Order::$persisted_meta['_wootax_data_import_upload'], 'Lookup outage preserves the original snapshot' );
			expect_same( 0, Routing_Order::$package_builds, 'No rebuild without proof that all remote IDs are missing' );

			Routing_Http::$v3 = array();
			Routing_Http::$import_fault = '';
			expect_same( true, $capture(), 'Completing and correcting a rejected order permits retry' );
			expect_same( 1, Routing_Order::$package_builds, 'Retry rebuilds from persisted WooCommerce data' );
			expect_same( 'GET', Routing_Http::$v3[0][0], 'First original package ID is checked before rebuilding' );
			expect_same( 'GET', Routing_Http::$v3[1][0], 'Second original package ID is checked before any POST' );
			expect_same( 'captured', $order->get_taxcloud_status(), 'Corrected order is captured' );
			foreach ( Routing_Http::$remote as $remote ) {
				expect_same( 'Durham', $remote['destination']['city'], 'Corrected address replaces stale checkout packages' );
				expect_same( 12, $remote['lineItems'][0]['price'], 'Corrected item price is uploaded' );
				expect_same( '2026-11-17T12:00:00+00:00', $remote['completedDate'], 'Completion date is refreshed after rejection' );
			}
			expect_same( false, isset( WC_Order::$persisted_meta['_wootax_data_import_upload'] ), 'Successful retry clears recovery metadata' );
		}
	}

	// Even an unconfirmed later remote package prevents rebuilding the upload.
	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	Routing_Http::$import = true;
	Routing_Http::$import_fault = 'reject';
	WC_Order::$fees = 2;
	$order = new Routing_Order( new WC_Order() );
	$order->set_packages( array_fill( 0, 2, $package ) );
	$order->save_meta_data();
	expect_same( true, is_wp_error( $order->capture_data_import_manually() ), 'Two-package upload starts with an unconfirmed failure' );
	$saved_upload = WC_Order::$persisted_meta['_wootax_data_import_upload'];
	$upload = json_decode( $saved_upload, true );
	// Model a second remote package whose success was never confirmed locally.
	$remote = $upload['payloads']['42_1'];
	$remote['connectionId'] = 'test-connection';
	$remote['currency'] = array( 'currencyCode' => 'USD' );
	Routing_Http::$remote['42_1'] = $remote;
	Routing_Http::$import_fault = '';
	Routing_Http::$v3 = array();
	WC_Order::$city = 'Durham';
	expect_same( 'sst_capture_changed', $order->capture_data_import_manually()->get_error_code(), 'A later remote package blocks rebuilding even when the first is missing' );
	expect_same( 2, count( Routing_Http::$v3 ), 'Every original package must be checked before discarding the snapshot' );
	expect_same( $saved_upload, WC_Order::$persisted_meta['_wootax_data_import_upload'], 'Remote partial upload retains its original snapshot' );
	expect_same( 0, Routing_Order::$package_builds, 'Partial remote success never rebuilds the order' );

	// Real Time checkout evidence excludes the manual button, but automatic
	// capture must still upload the saved WC order if the store changes modes.
	foreach ( array( 'cart_id', 'response', 'api_version', 'request' ) as $evidence ) {
		Routing_Http::reset( 'v3' );
		SST_Settings::set( 'data_mover', true );
		Routing_Http::$import = true;
		$order = new Routing_Order( new WC_Order() );
		$realtime = $package;
		$realtime[ $evidence ] = array(
			'cart_id' => 'previous-realtime-cart', 'response' => array( 'previous-realtime-cart' => array( 1 ) ),
			'api_version' => 'v1', 'request' => new TaxCloud\Request\Lookup( 'test', 'test', 42, null, array(), $address, $address ),
		)[ $evidence ];
		$order->set_packages( array( $realtime ) );
		$order->save_meta_data();
		expect_same( false, $order->is_data_import_capture_candidate(), 'Real Time evidence keeps the manual button hidden' );
		expect_same( 'sst_capture_unavailable', $order->capture_data_import_manually()->get_error_code(), 'Direct manual request is rejected' );
		expect_same( true, $order->do_capture(), 'Automatic capture continues after the store changes to Data Import' );
		expect_same( 1, Routing_Order::$package_builds, 'Real Time packages are rebuilt as order upload packages' );
		expect_same( array(), Routing_Http::$v1, 'Data Import uses no V1 capture' );
		expect_same( 2, count( Routing_Http::$v3 ), 'One existence check and one order upload' );
		expect_same( '/tax/connections/test-connection/orders', parse_url( Routing_Http::$v3[1][1], PHP_URL_PATH ), 'Automatic capture uses Orders API' );
		expect_same( 'captured', $order->get_taxcloud_status(), 'Mode-switched order is captured' );
	}

	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	Routing_Http::$import = true;
	$order = new Routing_Order( new WC_Order() );
	foreach ( array( 'pending', 'on-hold', 'cancelled', 'failed', 'refunded' ) as $status ) {
		WC_Order::$status = $status;
		expect_same( false, $order->is_data_import_capture_candidate(), 'WooCommerce ' . $status . ' order is ineligible' );
	}
	WC_Order::$status = 'processing';
	expect_same( true, $order->is_data_import_capture_candidate(), 'Processing order can be captured' );
	WC_Order::$refunds = array( new Routing_Refund() );
	expect_same( false, $order->is_data_import_capture_candidate(), 'An existing WooCommerce refund blocks capture' );
	WC_Order::$refunds = array();
	$order->update_meta( 'status', 'partially_refunded' );
	expect_same( false, $order->is_data_import_capture_candidate(), 'A partially refunded TaxCloud order cannot be captured' );
	$order->update_meta( 'status', 'pending' );
	SST_Settings::set( 'disable_integration', 'yes' );
	expect_same( false, $order->can_capture_data_import_order(), 'Disabled integration blocks manual capture' );

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( 'order_id' => '42', 'nonce' => 'sst_capture_order_42' );
	foreach ( array( 'manage_woocommerce', 'edit_shop_order' ) as $denied ) {
		Routing_Http::$denied_cap = $denied;
		try {
			SST_Ajax::capture_order();
			throw new RuntimeException( 'Permission check must end the request' );
		} catch ( Routing_Ajax_Response $result ) {
			expect_same( 403, $result->getCode(), 'Missing ' . $denied . ' denies a request with a valid nonce' );
		}
	}
	$_POST = array();
	expect_same( array(), Routing_Http::$v3, 'Ineligible requests do not reach TaxCloud' );
	Routing_Http::reset( 'v3' );

	// Register the real SDK single-purchase object through the plugin's V3 mapper,
	// then reload order metadata and force another quote. It must not register twice.
	foreach ( array( 'Software QA test — certificate review', str_repeat( 'é', 19 ) . '😀more' ) as $description ) {
		Routing_Http::reset( 'v3' );
		Routing_Http::$body = array( 'certificateId' => 'registered-certificate' );
		$certificate = new TaxCloud\ExemptionCertificate(
			array( new TaxCloud\ExemptState( 'TX', 'Other', 'QA-TEST-ONLY' ) ), true, '42',
			'QA', 'Test', '', '1100 Congress Ave', '', 'Austin', 'TX', '78701',
			new TaxCloud\TaxID( 'StateIssued', 'QA-TEST-ONLY', 'TX' ), 'Other', $description, 'Other', $description
		);
		$address = new TaxCloud_V3\Model\Address( array( 'line1' => '1100 Congress Ave', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701' ) );
		$package = array( 'contents' => array(), 'fees' => array(), 'shipping' => null, 'user' => array( 'ID' => 42 ), 'origin' => $address, 'destination' => $address, 'certificate' => $certificate );
		$order = new WC_Order();
		$sst = new Routing_Order( $order );
		$request = $sst->v3_request( $package );
		$payload = json_decode( Routing_Http::$v3[0][2]['body'], true );
		foreach ( array( 'customerBusinessDescription', 'reasonDescription' ) as $field ) {
			expect_same( mb_substr( $description, 0, 20, 'UTF-8' ), $payload[ $field ], 'V3 descriptions fit the character limit without corrupting UTF-8' );
		}
		expect_same( 'registered-certificate', $request['items'][0]['exemption']['exemptionId'], 'Quote applies the newly registered certificate' );
		expect_same( 'registered-certificate', $package['certificate']->getCertificateID(), 'Package retains the remote certificate ID' );
		$reloaded = new Routing_Order( $order );
		$package['certificate'] = $reloaded->get_single_purchase_certificate();
		expect_same( 'registered-certificate', $package['certificate']->getCertificateID(), 'Order metadata persists the certificate ID' );
		$request = $reloaded->v3_request( $package );
		expect_same( 1, count( Routing_Http::$v3 ), 'Recalculation reuses the certificate without registration or customer-list lookup' );
		expect_same( 'registered-certificate', $request['items'][0]['exemption']['exemptionId'], 'Recalculation remains exempt' );
		$package['destination'] = new TaxCloud_V3\Model\Address( array( 'line1' => '1 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601' ) );
		$request = $reloaded->v3_request( $package );
		expect_same( false, isset( $request['items'][0]['exemption'] ), 'Persisted single-purchase certificate cannot exempt a different state' );

		// Failure must stop lookup rather than silently calculating a taxable cart.
		Routing_Http::reset( 'v3' );
		Routing_Http::$fail = true;
		$package['destination'] = $address;
		$package['certificate'] = $certificate;
		$result = ( new Routing_Order( new WC_Order() ) )->lookup( $package );
		expect_same( true, is_wp_error( $result['response'] ), 'Registration failure propagates to the checkout tax error handler' );
		assert_route( 'v3', '', '/tax/connections/test-connection/exemption-certificates', 'Failed registration never submits a taxable cart' );

		Routing_Http::reset( 'v3' );
		$failed_order = new Routing_Order( new WC_Order() );
		$result = $failed_order->lookup( $package );
		expect_same( true, is_wp_error( $result['response'] ), 'A successful HTTP response without a certificate ID is still a registration failure' );
		expect_same( null, $failed_order->get_single_purchase_certificate(), 'An invalid certificate response is not persisted as registered' );
		assert_route( 'v3', '', '/tax/connections/test-connection/exemption-certificates', 'Missing ID never submits an unexempted cart' );
	}

	// A disabled admin selector is not posted when changing a Processing order
	// back to Pending payment. Preserve the certificate unless explicitly cleared.
	$routing_order = new WC_Order();
	$routing_order->update_meta_data( '_wootax_exempt_cert', SST_SINGLE_PURCHASE_CERT_ID );
	$controller = new SST_Order_Controller();
	$_POST = array( 'order_status' => 'wc-pending' );
	$controller->save_certficiate( 42 );
	expect_same( SST_SINGLE_PURCHASE_CERT_ID, $routing_order->get_meta( '_wootax_exempt_cert' ), 'Saving an unrelated field preserves a disabled exemption selection' );
	$_POST['exempt_cert'] = '';
	$controller->save_certficiate( 42 );
	expect_same( '', $routing_order->get_meta( '_wootax_exempt_cert' ), 'An explicitly cleared selector removes the exemption' );
	$_POST = array();

	// Capture/refund must use the API that owns the stored cart, even after an option switch.
	// Existing unmarked packages remain V1; this is historical ownership, not failure fallback.
	foreach ( array( 'v1', 'v3' ) as $selected ) {
		foreach ( array( 'legacy', 'v1', 'v3' ) as $stored ) {
			foreach ( array( false, true ) as $fail ) {
				$owner = 'legacy' === $stored ? 'v1' : $stored;
				Routing_Http::reset( $selected );
				Routing_Http::$fail = $fail;
				$package = array( 'cart_id' => 'stored-cart', 'customer_id' => 42, 'shipping_method' => 'flat_rate:7', 'cart_items' => array( array( 'type' => 'shipping', 'id' => 'SHIPPING', 'tic' => 11010, 'price' => 10, 'qty' => 1 ) ) );
				// Old packages can carry credentials unrelated to the active settings.
				$package['request'] = array( 'apiLoginID' => 'old-secret-login', 'apiKey' => 'old-secret-key' );
				if ( 'legacy' !== $stored ) { $package['api_version'] = $stored; }
				if ( 'v3' === $owner ) { $package['cart_items'][0]['itemId'] = 'SHIPPING'; }
				$order = new WC_Order();
				$sst = new Routing_Order( $order );
				$sst->set_packages( array( $package ) );
				expect_same( ! $fail, $sst->do_capture(), 'Capture success/failure returned' );
				assert_route( $owner, 'AuthorizedWithCapture', '/tax/connections/test-connection/carts/orders', 'Capture preserves package owner after switch' );
				expect_same( $fail ? 'pending' : 'captured', $sst->get_taxcloud_status(), 'Capture changes status only on success' );
				check_logs( "$owner capture", $sst->errors );
				$entries = array_column( Routing_Http::$logs, null, 'message' );
				$summary = $entries['Capturing order packages:']['_context'];
				expect_same( $owner, $summary['api_version'], 'Log identifies the actual API used for capture' );
				expect_same( array( 'stored-cart' ), $summary['cart_ids'], 'Log identifies the saved carts' );
				if ( 'v1' === $owner ) {
					$sent = Routing_Http::$v1[0][1]->jsonSerialize();
					expect_same( 'test-login', $sent['apiLoginID'], 'Capture retains the API login' );
					expect_same( 'test-connection', $sent['apiKey'], 'Capture retains the API key' );
					$outcome = $fail ? 'Failed to capture order.' : 'AuthorizedWithCapture request successfully sent.';
					foreach ( array( 'Sending AuthorizedWithCapture request.', $outcome ) as $event ) {
						expect_same( 'wootax-order-42', $entries[ $event ]['source'], 'Capture retains the order log source' );
						expect_same( '42_0', $entries[ $event ]['_context']['order_id'], 'Capture identifies the package order' );
						expect_same( 'stored-cart', $entries[ $event ]['_context']['cart_id'], 'Capture identifies the lookup cart' );
					}
				} else {
					expect_same( 'Bearer test-token', Routing_Http::$v3[0][2]['headers']['Authorization'], 'V3 capture retains authorization' );
					if ( $fail ) {
						expect_same( 503, $entries['Failed to create order from cart in TaxCloud.']['_context']['status'], 'V3 capture retains failure status' );
					}
				}

				Routing_Http::reset( $selected );
				Routing_Http::$fail = $fail;
				Routing_Http::$body = array( 'connectionId' => 'test-connection', 'access_token' => 'test-token' );
				$sst->update_meta( 'status', 'partially_refunded' );
				expect_same( ! $fail, $sst->do_refund( new Routing_Refund() ), 'Repeated partial refund success/failure returned' );
				assert_route( $owner, 'Returned', '/tax/connections/test-connection/orders/refunds/42_0', 'Refund preserves package owner after switch' );
				check_logs( "$owner refund", array( $sst->errors, $order->notes ) );
				expect_same( $fail ? 1 : 0, count( $order->notes ), 'Failed refund leaves an actionable note for either API' );
			}
		}
	}

	Routing_Http::reset( 'v3' );
	SST_Settings::set( 'data_mover', true );
	$result = ( new Routing_Order( new WC_Order() ) )->lookup( array() );
	expect_same( array(), $result, 'Existing Data Import mode still skips realtime lookup' );
	expect_same( array(), Routing_Http::$v1, 'Data Import does not call V1 lookup' );
	expect_same( array(), Routing_Http::$v3, 'Data Import does not call V3 lookup' );

	echo 'API version regression checks passed (' . Routing_Http::$assertions . " assertions).\n";
}
