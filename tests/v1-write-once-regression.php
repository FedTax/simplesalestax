<?php
/** Count real V1 requests when the server receives a write and drops its response. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

if ( 'server' === ( $argv[1] ?? '' ) ) {
	$server = stream_socket_server( 'tcp://127.0.0.1:0' );
	if ( ! $server ) {
		exit( 1 );
	}
	echo stream_socket_get_name( $server, false ) . "\n";

	$clients = array();
	$seen    = array();
	$next_id = 0;
	while ( true ) {
		$read  = array_merge( array( $server ), array_values( $clients ) );
		$write = $except = null;
		if ( ! stream_select( $read, $write, $except, 8 ) ) {
			break;
		}
		foreach ( $read as $socket ) {
			if ( $socket === $server ) {
				$client = stream_socket_accept( $server, 0 );
				if ( $client ) {
					stream_set_timeout( $client, 3 );
					$clients[ ++$next_id ] = $client;
				}
				continue;
			}

			$id      = array_search( $socket, $clients, true );
			$request = stream_get_line( $socket, 65536, "\r\n\r\n" );
			if ( false === $request || ! preg_match( '#^POST /(\w+) HTTP/#', $request, $path )
				|| ! preg_match( '/^Content-Length: (\d+)\r?$/mi', $request, $length )
				|| strlen( (string) stream_get_contents( $socket, (int) $length[1] ) ) !== (int) $length[1] ) {
				fclose( $socket );
				unset( $clients[ $id ] );
				continue;
			}

			$endpoint = $path[1];
			echo $endpoint . ' ' . $id . "\n";
			if ( 'Lookup' !== $endpoint && empty( $seen[ $endpoint ] ) ) {
				// The request body has arrived, but the client gets no response.
				$seen[ $endpoint ] = true;
				fclose( $socket );
				unset( $clients[ $id ] );
				continue;
			}

			$body = '{"ResponseType":3,"CartID":"cart","CartItemsResponse":[{"CartItemIndex":0,"TaxAmount":1}]}';
			fwrite( $socket, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen( $body ) . "\r\n\r\n" . $body );
		}
	}
	exit;
}

require __DIR__ . '/api-v3/bootstrap.php';
require dirname( __DIR__ ) . '/includes/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/class-sst-taxcloud-client.php';

function __( $message ) { return $message; }
function esc_html( $message ) { return htmlspecialchars( $message ); }
function apply_filters( $hook, $headers ) { return $headers; }

putenv( 'NO_PROXY=127.0.0.1' );
putenv( 'no_proxy=127.0.0.1' );
putenv( 'PHP_TAXCLOUD_REQUEST_TIMEOUT=4' );
putenv( 'PHP_TAXCLOUD_CONNECT_TIMEOUT' );

$server = proc_open( array( PHP_BINARY, __FILE__, 'server' ), array( 1 => array( 'pipe', 'w' ), 2 => STDERR ), $pipes );
if ( ! is_resource( $server ) ) {
	throw new RuntimeException( 'Could not start the V1 test server.' );
}

try {
	stream_set_timeout( $pipes[1], 5 );
	$host = trim( (string) fgets( $pipes[1] ) );
	SST_V3_Test::true( 1 === preg_match( '/^127\.0\.0\.1:\d+$/', $host ), 'The loopback server must be listening.' );

	$client  = new SST_TaxCloud_Client( 'http://' . $host . '/' );
	$address = new TaxCloud\Address( '1 Main St', '', 'Raleigh', 'NC', '27601' );
	$items   = array( new TaxCloud\CartItem( 0, 'item', 0, 10, 1 ) );
	$lookup  = new TaxCloud\Request\Lookup( 'fixture', 'fixture', '1', 'cart', $items, $address, $address );
	$refund  = new TaxCloud\Request\Returned( 'fixture', 'fixture', 'order', $items, '2026-01-01' );
	$capture = new TaxCloud\Request\AuthorizedWithCapture( 'fixture', 'fixture', '1', 'cart', 'order', '2026-01-01', '2026-01-01' );

	$client->Lookup( $lookup );
	$client->Lookup( $lookup );
	$failures = array();
	foreach ( array( 'Returned' => $refund, 'AuthorizedWithCapture' => $capture ) as $endpoint => $request ) {
		$client->Lookup( $lookup );
		try {
			$client->$endpoint( $request );
		} catch ( TaxCloud\Exceptions\BaseException $error ) {
			$failures[] = $endpoint;
		}
	}
	stream_set_blocking( $pipes[1], false );
	$requests = trim( stream_get_contents( $pipes[1] ) );
	foreach ( array( 'Returned', 'AuthorizedWithCapture' ) as $endpoint ) {
		$count = preg_match_all( '/^' . $endpoint . ' \d+$/m', $requests );
		SST_V3_Test::same( 1, $count, "$endpoint must reach the server exactly once." );
	}
	SST_V3_Test::same( 1, preg_match( '/^Lookup (\d+)\nLookup \1$/m', $requests ), 'V1 lookups should still reuse a connection.' );
	SST_V3_Test::same( array( 'Returned', 'AuthorizedWithCapture' ), $failures, 'Both missing write responses must surface as errors.' );
	echo "V1 refund and capture each reached the server once.\n";
} finally {
	fclose( $pipes[1] );
	proc_terminate( $server );
	proc_close( $server );
}
