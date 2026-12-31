<?php
/** Run with php tests/taxcloud-transport-regression.php. No network or database. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'SST_TAXCLOUD_STAGING', false );
require __DIR__ . '/api-v3/bootstrap.php';
require __DIR__ . '/api-v3/fixtures.php';
require dirname( __DIR__ ) . '/includes/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/class-sst-locations-client.php';

function __( $message ) { return $message; }
function esc_html( $message ) { return htmlspecialchars( $message ); }
function apply_filters( $hook, $headers, $endpoint ) {
	SST_V3_Test::same( 'taxcloud_api_headers', $hook );
	$headers[] = 'X-Test: ' . $endpoint;
	return $headers;
}

// Detect hooks that leak into the next request, including on exceptions.
$transport_hooks = array();
function add_action( $name, $callback ) {
	$GLOBALS['transport_hooks'][ $name ] = $callback;
}
function remove_action( $name, $callback ) {
	SST_V3_Test::same( $GLOBALS['transport_hooks'][ $name ], $callback );
	unset( $GLOBALS['transport_hooks'][ $name ] );
}

class SST_Logger {
	public static $events = array();
	public static $orders = array();
	public static function debug( $message, $context ) {
		SST_V3_Test::true( false === strpos( $message . json_encode( $context ), 'test-connection' ), 'Leaked a connection key.' );
		self::$events[] = $context;
	}
	public static function order_log( $message, $id, $context ) {
		self::$orders[] = $id;
	}
	public static function error( $message, $context ) {}
}

// Exercise the SDK's own request serialization, response parsing and exceptions.
class Transport_Test_Client extends SST_Locations_Client {
	public $responses = array();
	public $sent = array();

	protected function send( $url, $headers, $body, $timeout, $connect, &$info ) {
		if ( ! $this->responses ) {
			throw new LogicException( 'Unexpected replay of ' . $url );
		}
		SST_V3_Test::true( in_array( 'X-Test: ' . basename( $url ), $headers, true ) );
		$this->sent[] = compact( 'url', 'body', 'timeout', 'connect' );
		$response = array_shift( $this->responses );
		if ( is_int( $response ) ) {
			$info = array( 'errno' => $response, 'http_code' => 0 );
			return new WP_Error( 'http_request_failed', 'Unavailable', array( 'errno' => $response ) );
		}
		$info = array( 'errno' => 0, 'http_code' => 200 );
		return json_encode( $response );
	}

	public function probe( $operation ) {
		return $this->post( $operation, new TaxCloud\Request\RequestBase( 'test-login', 'test-connection' ) );
	}
}

putenv( 'PHP_TAXCLOUD_REQUEST_TIMEOUT' );
putenv( 'PHP_TAXCLOUD_CONNECT_TIMEOUT' );
$client  = new Transport_Test_Client();
$address = new TaxCloud\Address( '123 Main St', '', 'Seattle', 'WA', '98101' );
$items   = array( new TaxCloud\CartItem( 0, 'item', 10010, 10, 1 ) );
$lookup  = new TaxCloud\Request\Lookup( 'test-login', 'test-connection', 'buyer', 'cart', $items, $address, $address );
$capture = new TaxCloud\Request\AuthorizedWithCapture( 'test-login', 'test-connection', 'buyer', 'cart', 'order', '2026-01-01', '2026-01-01' );
$ok      = array( 'ResponseType' => 3 );
$quote   = $ok + array( 'CartID' => 'cart', 'CartItemsResponse' => array( array( 'CartItemIndex' => 0, 'TaxAmount' => 1.25 ) ) );

$client->responses = array( $quote, $ok, 28, $quote );
SST_V3_Test::same( array( 'cart' => array( 1.25 ) ), $client->Lookup( $lookup ) );
SST_V3_Test::same( true, $client->AuthorizedWithCapture( $capture ) );
SST_V3_Test::same( null, $client->sent[1]['connect'], 'Capture keeps its original connection budget.' );
SST_V3_Test::same( array(), SST_Logger::$events );
SST_V3_Test::same( array( 'cart' => array( 1.25 ) ), $client->Lookup( $lookup ) );
SST_V3_Test::same( array( 'retrying', 'success' ), array_column( SST_Logger::$events, 'retry_outcome' ) );
SST_V3_Test::same( $client->sent[2]['body'], $client->sent[3]['body'] );
SST_V3_Test::same( 5, $client->sent[2]['connect'] );
SST_V3_Test::same( 30, $client->sent[2]['timeout'] );
SST_V3_Test::true( $client->sent[3]['timeout'] < 30 );

foreach ( array( 'Lookup' => 6, 'VerifyAddress' => 7, 'GetLocations' => 35, 'GetTICs' => 55, 'GetExemptCertificates' => 56 ) as $operation => $errno ) {
	$client->responses = array( $errno, $ok );
	$client->probe( $operation );
	SST_V3_Test::same( array(), $client->responses, $operation );
}
foreach ( array( 'AuthorizedWithCapture', 'Captured', 'Returned', 'AddTransactions', 'AddExemptCertificate', 'DeleteExemptCertificate', 'Unknown' ) as $operation ) {
	$client->responses = array( 28 );
	try {
		$client->probe( $operation );
		throw new LogicException( "Expected $operation failure." );
	} catch ( TaxCloud\Exceptions\RequestException $ex ) {
		SST_V3_Test::same( 'not-retried', end( SST_Logger::$events )['retry_outcome'] );
	}
}
foreach ( array( array( 28, 28 ), array( 60 ) ) as $failures ) {
	$client->responses = $failures;
	try {
		$client->Lookup( $lookup );
		throw new LogicException( 'Expected Lookup failure.' );
	} catch ( TaxCloud\Exceptions\LookupException $ex ) {
		SST_V3_Test::same( count( $failures ), end( SST_Logger::$events )['attempt'] );
		SST_V3_Test::same( array(), $client->responses );
	}
}

putenv( 'PHP_TAXCLOUD_REQUEST_TIMEOUT=1' );
$client->responses = array( 28 );
try {
	SST_TaxCloud_Transport::for_order( 123, static fn() => $client->Lookup( $lookup ) );
	throw new LogicException( 'Expected timeout.' );
} catch ( TaxCloud\Exceptions\LookupException $ex ) {
	SST_V3_Test::same( 'not-retried', end( SST_Logger::$events )['retry_outcome'] );
}
putenv( 'PHP_TAXCLOUD_REQUEST_TIMEOUT' );

putenv( 'PHP_TAXCLOUD_CONNECT_TIMEOUT=2' );
$client->responses = array( $quote );
$client->Lookup( $lookup );
SST_V3_Test::same( 2, end( $client->sent )['connect'] );
foreach ( array( 'v3.calculate_tax' => 2, 'v3.create_order' => null, 'v3.refund_order' => null ) as $operation => $connect ) {
	SST_TaxCloud_Transport::request( $operation, static function ( $timeout, $connect_timeout, &$info ) use ( $operation, $connect ) {
		SST_V3_Test::same( 30, $timeout, $operation );
		SST_V3_Test::same( $connect, $connect_timeout, $operation );
		return array();
	} );
}
putenv( 'PHP_TAXCLOUD_CONNECT_TIMEOUT' );

$origins = new Transport_Test_Client();
$request = new TaxCloud\Request\GetLocations( 'test-login', 'test-connection' );
$origin  = array( 'LocationID' => 'warehouse', 'Name' => 'Seattle', 'Address1' => '123 Main St', 'Address2' => '', 'City' => 'Seattle', 'State' => 'WA', 'Zip5' => '98101', 'Zip4' => '' );
$origins->responses = array( 28, $ok + array( 'Locations' => array( $origin ) ) );
$locations = $origins->fetch_locations( $request );
SST_V3_Test::same( $origin, (array) $locations['warehouse'], 'Decode and validate the GetLocations response after retry.' );
SST_V3_Test::same( $origins->sent[0]['body'], $origins->sent[1]['body'] );
SST_V3_Test::same( array( 5, 5 ), array_column( $origins->sent, 'connect' ) );
SST_V3_Test::true( $origins->sent[1]['timeout'] < $origins->sent[0]['timeout'] );
SST_V3_Test::same( array( 'retrying', 'success' ), array_column( array_slice( SST_Logger::$events, -2 ), 'retry_outcome' ) );

$origins->responses = array( 28, 28 );
SST_V3_Test::error( $origins->fetch_locations( $request ), 'sst_origin_timeout' );
SST_V3_Test::same( array(), $origins->responses );
SST_V3_Test::same( array( 'retrying', 'fail-after-retry' ), array_column( array_slice( SST_Logger::$events, -2 ), 'retry_outcome' ) );

$origins->responses = array( array( 'ResponseType' => 1, 'Messages' => array( 'Invalid apiLoginID and/or apiKey' ) ) );
SST_V3_Test::error( $origins->fetch_locations( $request ), 'sst_origin_auth' );
SST_V3_Test::same( 5, count( $origins->sent ), 'Do not retry credential rejections.' );

$transient = new WP_Error( 'http_request_failed', 'cURL error 28: https://example.invalid/connections/test-connection' );
foreach ( SST_V3_Fixtures::endpoints() as $name => $endpoint ) {
	list( $method, $path, $invoke ) = $endpoint;
	SST_V3_Test_Http::reset();
	SST_V3_Test_Http::cache_token();
	$url = SST_V3_Test_Http::api_base() . $path;
	SST_V3_Test_Http::expect( $method, $url, $transient );
	$safe = in_array( $name, array( 'Calculate carts', 'Verify address', 'Search TICs', 'Get certificate', 'List certificates' ), true );
	if ( $safe ) {
		SST_V3_Test_Http::expect( $method, $url, SST_V3_Test_Http::json( array( 'ok' => true ) ) );
		SST_V3_Test::same( array( 'ok' => true ), $invoke(), $name );
		$calls = SST_V3_Test_Http::requests();
		SST_V3_Test::same( $calls[0]['args']['body'] ?? null, $calls[1]['args']['body'] ?? null );
	} else {
		$error = SST_V3_Test::error( $invoke(), 'http_request_failed' );
		SST_V3_Test::true( false === strpos( $error->get_error_message(), 'test-connection' ), $name );
	}
	SST_V3_Test_Http::verify();
}

foreach ( array( $transient, SST_V3_Test_Http::json( array( 'detail' => 'Unavailable' ), 503 ) ) as $final ) {
	SST_V3_Test_Http::reset();
	SST_V3_Test_Http::cache_token();
	list( $method, $path, $invoke ) = SST_V3_Fixtures::endpoints()['Calculate carts'];
	$url = SST_V3_Test_Http::api_base() . $path;
	SST_V3_Test_Http::expect( $method, $url, $transient );
	SST_V3_Test_Http::expect( $method, $url, $final );
	SST_V3_Test::error( $invoke() );
	SST_V3_Test::same( 'fail-after-retry', end( SST_Logger::$events )['retry_outcome'] );
	SST_V3_Test_Http::verify();
}
foreach ( array(
	new WP_Error( 'http_request_failed', 'cURL error 60: certificate validation failed' ),
	new WP_Error( 'http_request_not_executed', 'Request blocked' ),
) as $permanent ) {
	SST_V3_Test_Http::reset();
	SST_V3_Test_Http::cache_token();
	SST_V3_Test_Http::expect( $method, $url, $permanent );
	SST_V3_Test::error( $invoke(), $permanent->get_error_code() );
	SST_V3_Test::same( 'not-retried', end( SST_Logger::$events )['retry_outcome'] );
	SST_V3_Test_Http::verify();
}
SST_V3_Test_Http::reset();
SST_V3_Test_Http::cache_token();
SST_V3_Test_Http::expect( $method, $url, null, static function () {
	throw new LogicException( 'Interrupted transport' );
} );
try {
	$invoke();
	throw new RuntimeException( 'Expected a transport exception.' );
} catch ( LogicException $ex ) {
	SST_V3_Test::same( 'Interrupted transport', $ex->getMessage() );
}
SST_V3_Test::same( array(), $transport_hooks );
SST_V3_Test::same( array( 123 ), SST_Logger::$orders, 'Order log scope must end even when the SDK throws.' );
echo "V1 and V3 transport regression checks passed.\n";
