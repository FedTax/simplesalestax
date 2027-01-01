<?php
/** Temporary local MU plugin. Installed/removed by the Cypress Docker runner. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sst_e2e_context() {
  $context = get_option( 'sst_cypress_v3_context', array() );
  $run = getenv( 'SST_E2E_RUN' ) ?: ( $_COOKIE['sst_e2e_run'] ?? '' );
  return ! empty( $context['run'] ) && hash_equals( $context['run'], (string) $run ) ? $context : null;
}

// Load the plugins needed for the current test request.
add_filter( 'option_active_plugins', function( $plugins ) {
  $context = sst_e2e_context();
  $excluded = array();
  if ( ! empty( $context['localwp'] ) ) {
    $excluded = array(
      'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php',
      'checkoutwc-lite/checkout-for-woocommerce.php',
    );
  }
  if ( ! empty( $context['productBundlesInactive'] ) ) {
    $excluded[] = 'woocommerce-product-bundles/woocommerce-product-bundles.php';
  }
  return $excluded ? array_values( array_diff( $plugins, $excluded ) ) : $plugins;
} );

// Admin view transitions can reject when Cypress navigates to the login page.
add_action( 'admin_enqueue_scripts', function() {
  if ( sst_e2e_context() ) { wp_dequeue_style( 'wp-view-transitions-admin' ); }
}, 20 );

// Astra's fallback menu otherwise lists the run's long disposable page titles,
// pushing checkout summaries out of view. Keep normal storefront navigation.
add_filter( 'wp_list_pages_excludes', function( $ids ) {
  $context = sst_e2e_context();
  return $context ? array_merge( $ids, array_values( array_intersect_key( $context,
    array_flip( array( 'cartClassic', 'checkoutClassic', 'cartBlock', 'checkoutBlock' ) ) ) ) ) : $ids;
} );

// Harmless deserialization canary for DEV-10621. The fixture stores its serialized
// string through WooCommerce so WordPress still owns the first metadata decode.
class SST_E2E_Certificate_Gadget {
  public $run;
  public function __construct( $run ) { $this->run = $run; }
  public function __wakeup() {
    $context = sst_e2e_context();
    if ( ! $context || 'fixture' !== $context['mode'] || empty( $context['certificateSecurity'] ) || $this->run !== $context['run'] ) { return; }
    ++$context['certificateSecurity']['wakeups'];
    update_option( 'sst_cypress_v3_context', $context, false );
  }
}

function sst_e2e_credentials( $context ) {
  if ( 'fixture' === $context['mode'] ) {
    return array(
      'apiLoginIDRealtime' => 'cypress-fixture-realtime-login', 'apiKeyRealtime' => 'cypress-fixture-realtime-connection',
      'apiLoginIDDataImport' => 'cypress-fixture-import-login', 'apiKeyDataImport' => 'cypress-fixture-import-connection',
    );
  }
  $file = '/tmp/sst-cypress-' . $context['run'] . '/credentials.json';
  $credentials = is_readable( $file ) ? json_decode( file_get_contents( $file ), true ) : null;
  if ( ! is_array( $credentials ) ) { throw new Exception( 'The local Cypress connection credentials are unavailable.' ); }
  return $credentials;
}

// Overrides apply only to the run's cookie/CLI process. Other visitors keep their settings.
add_filter( 'option_woocommerce_wootax_settings', function( $settings ) {
  $context = sst_e2e_context();
  if ( ! $context ) { return $settings; }
  $settings = array_merge( $settings, array(
    'api_version' => 'v3', 'disable_integration' => 'no', 'show_exempt' => ( $context['showExempt'] ?? true ) ? 'true' : 'false',
    'restrict_exempt' => 'no', 'enable_taxcloud_rate_limit' => ! empty( $context['rateLimit'] ) ? 'yes' : 'no',
    'taxcloud_rate_limit_requests' => 5, 'taxcloud_rate_limit_window' => 60,
    'taxcloud_rate_limit_scope' => 'customer', 'taxcloud_rate_limit_skip_admin' => 'no',
    'show_rate_limit_notice' => 'no', 'force_tax_lookup' => ! empty( $context['rateLimit'] ) ? 'yes' : 'no',
    'capture_orders_in_taxcloud' => empty( $context['manualCaptureOnly'] ) ? 'yes' : 'no', 'capture_trigger' => $context['shippingReviewCaptureTrigger'] ?? 'completed',
    'show_zero_tax' => 'true', 'disable_virtual_split' => 'no',
    'data_mover' => ! empty( $context['dataMover'] ),
    'addresses' => array( wp_json_encode( array( 'ID' => 'cypress-origin', 'Default' => true,
      'Address1' => '323 Washington Ave N', 'Address2' => '', 'City' => 'Minneapolis',
      'State' => 'MN', 'Zip5' => '55401', 'Zip4' => '' ) ) ),
    'default_origin_addresses' => array( 'cypress-origin' ),
  ) );
  if ( ! empty( $context['coTax'] ) ) {
    $settings['show_exempt'] = 'true';
    unset( $settings['exempt_roles'], $settings['excise_exempt_roles'] );
  }
  if ( ! empty( $context['adminExemptionProductId'] ) ) {
    $settings['addresses'][] = wp_json_encode( array( 'ID' => 'cypress-fl-origin', 'Default' => false,
      'Address1' => '200 Cypress St', 'Address2' => '', 'City' => 'Tavares', 'State' => 'FL', 'Zip5' => '32778', 'Zip4' => '' ) );
  }
  if ( ! empty( $context['addressVerification'] ) ) {
    $settings = array_merge( $settings, array(
      'show_exempt' => 'false', 'force_tax_lookup' => 'yes',
      'require_verified_shipping_address' => $context['addressVerification']['required'] ? 'yes' : 'no',
    ) );
  }
  if ( ! empty( $context['certificateSecurity'] ) ) { $settings['log_requests'] = 'yes'; }
  $credentials = sst_e2e_credentials( $context );
  $suffix = ! empty( $context['dataMover'] ) ? 'DataImport' : 'Realtime';
  $settings['tc_id'] = $credentials[ 'apiLoginID' . $suffix ];
  $settings['tc_key'] = $credentials[ 'apiKey' . $suffix ];
  if ( ! empty( $context['unconfigured'] ) ) {
    $settings['tc_id'] = '';
    $settings['tc_key'] = '';
    $settings['addresses'] = array();
    $settings['default_origin_addresses'] = array();
  }
  // An integration ID from the saved connection must not follow another key.
  $settings['tc_integration_id'] = '';
  $settings['tc_connection_id'] = '';
  return $settings;
} );
// Verification updates runtime SST settings. Do not persist the scoped fixture
// credentials/integration IDs into the real site's saved settings.
add_filter( 'pre_update_option_woocommerce_wootax_settings', function( $new, $old ) {
  return sst_e2e_context() ? $old : $new;
}, 10, 2 );
foreach ( array( 'cart', 'checkout' ) as $page ) {
  add_filter( 'option_woocommerce_' . $page . '_page_id', function( $id ) use ( $page ) {
    $context = sst_e2e_context();
    return $context ? $context[ $page . ( ! empty( $context['blocks'] ) ? 'Block' : 'Classic' ) ] : $id;
  } );
}
add_filter( 'option_woocommerce_cheque_settings', function( $settings ) {
  if ( sst_e2e_context() ) { $settings['enabled'] = 'yes'; }
  return $settings;
} );
// Keep the address tests independent of installed online payment gateways.
add_filter( 'option_woocommerce_stripe_settings', function( $settings ) {
  $context = sst_e2e_context();
  if ( ! empty( $context['addressVerification'] ) ) { $settings['enabled'] = 'no'; }
  return $settings;
} );
add_filter( 'woocommerce_available_payment_gateways', function( $gateways ) {
  $context = sst_e2e_context();
  return ! empty( $context['addressVerification'] ) || ! empty( $context['productBundles'] )
    ? array_intersect_key( $gateways, array( 'cheque' => true ) )
    : $gateways;
} );
add_filter( 'woocommerce_package_rates', function( $rates ) {
  $context = sst_e2e_context();
  if ( ! empty( $context['productBundles'] ) ) {
    return array( 'sst-bundle-test' => new WC_Shipping_Rate( 'sst-bundle-test', 'Cypress bundle shipping', 5, array(), 'flat_rate' ) );
  }
  return ! empty( $context['addressVerification'] )
    ? array( 'sst-address-test' => new WC_Shipping_Rate( 'sst-address-test', 'Cypress address test shipping', 0, array(), 'flat_rate' ) )
    : $rates;
}, 100 );
foreach ( array( 'woocommerce_enable_guest_checkout' => 'yes', 'woocommerce_enable_signup_and_login_from_checkout' => 'no' ) as $option => $value ) {
  add_filter( 'option_' . $option, function( $saved ) use ( $value ) {
    $context = sst_e2e_context();
    return $context && 'fixture' === $context['mode'] && ( ! empty( $context['checkoutExemption'] ) || ! empty( $context['rateLimit'] ) ) ? $value : $saved;
  } );
}
// Match the Docker test helper on LocalWP, scoped strictly to this run.
add_filter( 'woocommerce_store_api_disable_nonce_check', function( $disabled ) {
  $context = sst_e2e_context();
  return $context && ! empty( $context['localwp'] ) ? true : $disabled;
} );
add_action( 'woocommerce_order_status_on-hold', function( $id ) {
  $context = sst_e2e_context();
  if ( ! $context || empty( $context['localwp'] ) ) { return; }
  $order = wc_get_order( $id );
  if ( $order && 'cheque' === $order->get_payment_method()
    && in_array( $order->get_billing_email(), array( $context['username'] . '@example.test', $context['username'] . '-guest@example.test' ), true ) ) {
    $order->payment_complete();
  }
} );
// Observe real limiter/cache state; this endpoint neither sets counters nor quotes.
add_action( 'template_redirect', function() {
  if ( ! isset( $_GET['sst_e2e_rate_limit_state'] ) ) { return; }
  $context = sst_e2e_context();
  if ( ! $context || 'fixture' !== $context['mode'] || empty( $context['rateLimit'] ) ) { return; }
  $cache = WC()->session->get( 'sst_package_cache', array() );
  wp_send_json_success( array(
    'limited' => ( new SST_Rate_Limit() )->limit_reached(),
    'enabled' => SST_Settings::get( 'enable_taxcloud_rate_limit' ),
    'requests' => (int) SST_Settings::get( 'taxcloud_rate_limit_requests' ),
    'forceLookup' => SST_Settings::get( 'force_tax_lookup' ),
    'notice' => SST_Settings::get( 'show_rate_limit_notice' ),
    'customerId' => get_current_user_id(),
    'cache' => array_values( array_map( function( $package ) {
      return array( 'hasResponse' => ! empty( $package['response'] ), 'hasError' => is_wp_error( $package['response'] ?? null ) );
    }, $cache ) ),
  ) );
}, 0 );
// Observe the real frontend WC session without invoking SST's validating getter.
add_action( 'template_redirect', function() {
  if ( ! isset( $_GET['sst_e2e_checkout_exemption_session'] ) ) { return; }
  $context = sst_e2e_context();
  if ( ! $context || 'fixture' !== $context['mode'] || empty( $context['checkoutExemption'] ) ) { return; }
  wp_send_json_success( array( 'certificateId' => WC()->session->get( 'sst_certificate_id', '' ) ) );
}, 0 );
// Model a tax provider marking the buyer exempt while Data Import owns upload.
add_action( 'woocommerce_before_calculate_totals', function() {
  $context = sst_e2e_context();
  if ( ! empty( $context['dataImportStorefront'] ) && 'fixture' === $context['mode']
    && get_current_user_id() === (int) $context['customerId'] && WC()->customer ) {
    WC()->customer->set_is_vat_exempt( true );
  }
}, 100 );
// Test emails never go to a mail transport.
add_filter( 'pre_wp_mail', function( $result ) { return sst_e2e_context() ? true : $result; } );
add_filter( 'sst_package_order_id', function( $id, $order, $key ) {
  $context = sst_e2e_context();
  if ( ! $context || (int) $order->get_customer_id() !== (int) $context['customerId'] ) { return $id; }
  $base = 'cy-v3-' . substr( $context['run'], 0, 8 ) . '-' . $order->get_id();
  if ( $order->get_meta( 'sst_order_id' ) !== $base ) {
    $order->update_meta_data( 'sst_order_id', $base ); $order->save();
  }
  return $base . '_' . $key;
}, 100, 3 );

// Exercise both editors without changing the store's saved storage setting.
foreach ( array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled' ) as $option ) {
  add_filter( 'pre_option_' . $option, function( $default ) {
    $context = sst_e2e_context();
    return ! empty( $context['classicCaptureEditor'] ) ? 'no' : $default;
  } );
}

function sst_e2e_record( $url, $args, $response ) {
  $context = sst_e2e_context();
  if ( ! $context ) { return; }
  $path = parse_url( $url, PHP_URL_PATH );
  $credentials = sst_e2e_credentials( $context );
  $suffix = ! empty( $context['dataMover'] ) ? 'DataImport' : 'Realtime';
  $matched = null;
  if ( preg_match( '#/connections/([^/]+)#', $path, $connection ) ) {
    $matched = rawurldecode( $connection[1] ) === $credentials[ 'apiKey' . $suffix ];
  }
  $path = preg_replace( '#/connections/[^/]+#', '/connections/:connection', $path );
  $body = json_decode( $args['body'] ?? '', true );
  $result = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
  if ( false !== strpos( $path, '/auth/token' ) ) {
    $matched = ( $body['apiLoginID'] ?? '' ) === $credentials[ 'apiLoginID' . $suffix ] && ( $body['apiKey'] ?? '' ) === $credentials[ 'apiKey' . $suffix ];
    $body = null; $result = null;
  }
  $record = array( 'method' => $args['method'] ?? 'GET', 'path' => $path, 'request' => $body,
    'connectionProfile' => ! empty( $context['dataMover'] ) ? 'dataImport' : 'realtime', 'credentialsMatched' => $matched,
    'status' => is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response ),
    'response' => $result, 'error' => is_wp_error( $response ) ? $response->get_error_code() : null );
  // Never persist credentials, connection keys, or bearer tokens in evidence.
  $json = wp_json_encode( $record );
  $settings = get_option( 'woocommerce_wootax_settings' );
  foreach ( array_merge( array_values( $credentials ), array( $settings['tc_connection_id'] ?? '', $settings['tc_integration_id'] ?? '' ) ) as $secret ) {
    if ( $secret ) { $json = str_replace( $secret, '[redacted]', $json ); }
  }
  file_put_contents( '/tmp/sst-cypress-' . $context['run'] . '/requests.ndjson', $json . "\n", FILE_APPEND | LOCK_EX );
}

function sst_e2e_taxcloud_url( $url ) {
  return in_array( parse_url( $url, PHP_URL_HOST ), array(
    'api.v3.taxcloud.com', 'api.v3.taxcloud.net',
    'taxcloudapi-appservice-core-prod.azurewebsites.net', 'staging-taxcloudapi.azurewebsites.net',
  ), true );
}
add_action( 'http_api_debug', function( $response, $type, $class, $args, $url ) {
  $context = sst_e2e_context();
  if ( $context && 'live' === $context['mode'] && 'response' === $type && sst_e2e_taxcloud_url( $url ) ) {
    sst_e2e_record( $url, $args, $response );
  }
}, 10, 5 );

add_filter( 'pre_http_request', function( $preempt, $args, $url ) {
  $context = sst_e2e_context();
  if ( ! $context || 'fixture' !== $context['mode'] || ! sst_e2e_taxcloud_url( $url ) ) { return $preempt; }
  $path = parse_url( $url, PHP_URL_PATH );
  $method = $args['method'] ?? 'GET';
  $body = json_decode( $args['body'] ?? '{}', true );
  $state = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
  $status = 200;
  $result = null;
  $invalid_cart = null;
  if ( 'POST' === $method && preg_match( '#/carts$#', $path ) ) {
    foreach ( $body['items'] ?? array() as $index => $cart ) {
      if ( strlen( $cart['cartId'] ?? '' ) > 50 ) {
        $invalid_cart = array( 'message' => 'expected length <= 50',
          'location' => "body.items[$index].cartId", 'value' => $cart['cartId'] );
      }
      foreach ( array( 'origin', 'destination' ) as $kind ) {
        $address = $cart[ $kind ] ?? array();
        if ( 'US' === ( $address['countryCode'] ?? '' ) && ! preg_match( '/^\d{5}(?:-\d{4})?$/D', $address['zip'] ?? '' ) ) {
          $invalid_cart = array( 'message' => 'zip has a bad value for country US',
            'location' => "body.items[$index].$kind.zip", 'value' => $address['zip'] ?? '' );
        }
      }
    }
  }
  if ( $invalid_cart ) {
    $status = 422; $result = array( 'detail' => 'validation failed', 'errors' => array( $invalid_cart ) );
  } elseif ( true === ( $context['failure'] ?? false ) && preg_match( '#/carts$#', $path ) ) {
    $status = 422; $result = array( 'detail' => 'Cypress injected cart rejection' );
  } elseif ( 'capture' === ( $context['failure'] ?? false ) && 'POST' === $method && preg_match( '#/(?:carts/orders|connections/[^/]+/orders)$#', $path ) ) {
    $status = 503; $result = array( 'detail' => 'Cypress injected capture rejection' );
  } elseif ( 'refund' === ( $context['failure'] ?? false ) && 'POST' === $method && preg_match( '#/orders/refunds/[^/]+$#', $path ) ) {
    $status = 503; $result = array( 'detail' => 'Cypress injected refund rejection' );
  } elseif ( str_ends_with( $path, '/auth/token' ) ) {
    $result = array( 'access_token' => 'fixture-bearer', 'connection_id' => 'fixture-integration' );
  } elseif ( preg_match( '#^/mgmt/connections/[^/]+$#', $path ) ) {
    $result = array( 'id' => 'fixture-integration', 'options' => array( 'data_mover' => array( 'flag' => ! empty( $context['dataMover'] ) ) ) );
  } elseif ( str_ends_with( $path, '/ping' ) ) {
    $result = array( 'message' => 'Successfully authenticated' );
  } elseif ( '/tax/verify-address' === $path ) {
    $result = $body;
    $outcome = $context['addressVerification']['outcome'] ?? 'verified';
    if ( 'corrected' === $outcome ) {
      $result['city'] = 'Riverside'; $result['zip'] = '92508-8114';
    } elseif ( 'standardized' === $outcome ) {
      $result['line1'] = str_replace( 'Drive', 'Dr', $body['line1'] );
      $result['city'] = strtoupper( $body['city'] ); $result['zip'] = '92508-8114';
    } elseif ( 'timeout' === $outcome ) {
      $response = new WP_Error( 'http_request_failed', 'cURL error 28: Cypress address verification timeout' );
      sst_e2e_record( $url, $args, $response );
      return $response;
    } elseif ( in_array( $outcome, array( 'rejected', 'unavailable', 'unauthorized', 'rateLimited' ), true ) ) {
      $responses = array(
        'rejected' => array( 422, 'Address not found' ), 'unavailable' => array( 503, 'Service unavailable' ),
        'unauthorized' => array( 401, 'Unauthorized' ), 'rateLimited' => array( 429, 'Too many requests' ),
      );
      list( $status, $detail ) = $responses[ $outcome ]; $result = array( 'detail' => $detail );
    }
  } elseif ( '/tax/tic/search' === $path ) {
    $result = array( 'query' => $body['query'], 'results' => array( array( 'ticId' => 0, 'description' => 'Uncategorized' ) ), 'nextCursor' => null );
    if ( ! empty( $context['coTax'] ) ) {
      $tics = array( 99990 => 'Colorado Excise Tax', 90505 => 'Firearms', 90506 => 'Ammunition' );
      $result['results'] = array();
      foreach ( $tics as $tic => $description ) {
        if ( false !== stripos( $description . ' ' . $tic, $body['query'] ) ) {
          $result['results'][] = array( 'ticId' => $tic, 'description' => $description );
        }
      }
    }
  } elseif ( '/tax/exemption-certificates' === $path ) {
    parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
    $result = array( 'items' => array_values( array_filter( $state['certificates'], function( $cert ) use ( $query ) {
      return null === $cert['disabledAt'] && ( ! isset( $query['customerId'] ) || $cert['customerId'] === $query['customerId'] );
    } ) ), 'nextCursor' => null );
  } elseif ( preg_match( '#/exemption-certificates(?:/([^/]+))?$#', $path, $match ) ) {
    $id = isset( $match[1] ) ? rawurldecode( $match[1] ) : null;
    if ( 'POST' === $method ) {
      if ( mb_strlen( $body['customerBusinessDescription'] ?? '', 'UTF-8' ) > 20 || mb_strlen( $body['reasonDescription'] ?? '', 'UTF-8' ) > 20 ) {
        $status = 422; $result = array( 'detail' => 'Certificate descriptions must be at most 20 characters.' );
      } else {
        $id = wp_generate_uuid4(); $status = 201;
        $result = array_merge( $body, array( 'certificateId' => $id, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ) ) );
        $state['certificates'][ $id ] = $result;
      }
    } elseif ( isset( $state['certificates'][ $id ] ) ) {
      $result = $state['certificates'][ $id ];
      if ( 'DELETE' === $method ) { $state['certificates'][ $id ]['disabledAt'] = gmdate( 'c' ); $result = null; $status = 204; }
    } else { $status = 404; $result = array( 'detail' => 'Certificate not found' ); }
  } elseif ( str_ends_with( $path, '/carts/orders' ) ) {
    $status = 201;
    if ( ! isset( $state['carts'][ $body['cartId'] ] ) ) { $status = 404; $result = array( 'detail' => 'Cart not found' ); }
    else {
      $result = array_merge( $state['carts'][ $body['cartId'] ], $body );
      $result['completedDate'] = $body['completedDate'] ?? ( ! empty( $body['completed'] ) ? gmdate( 'c' ) : null );
      $state['orders'][ $body['orderId'] ] = $result;
    }
  } elseif ( preg_match( '#/carts(?:/([^/]+))?$#', $path, $match ) ) {
    if ( 'POST' === $method ) {
      $items = array();
      foreach ( $body['items'] as $cart ) {
        $cart['cartId'] = $cart['cartId'] ?: 'cart-' . wp_generate_uuid4();
        $exempt = ! empty( $cart['exemption']['exemptionId'] );
        $rate = $exempt || 'OR' === $cart['destination']['state'] ? 0 : 0.1;
        if ( ! empty( $context['adminExemptionProductId'] )
          && in_array( (string) $context['adminExemptionProductId'], array_column( $cart['lineItems'], 'itemId' ), true ) ) {
          // DEV-10586 uses the reported 6% response only for its dedicated product.
          $rate = $exempt ? 0 : 0.06;
        }
        foreach ( $cart['lineItems'] as &$item ) {
          $item_rate = $rate;
          if ( ! empty( $context['coTax'] ) && ! $exempt && 'CO' === $cart['destination']['state'] ) {
            // Reproduce the merchant's reported API response. These are controlled
            // assumptions, not a live assertion about Colorado tax rates or 99990.
            $item_rate = 99990 === (int) $item['tic'] ? 1 : 0.075;
          }
          $item['tax'] = array( 'amount' => round( $item['price'] * $item['quantity'] * $item_rate, 2 ), 'rate' => $item_rate );
        }
        unset( $item );
        $state['carts'][ $cart['cartId'] ] = $cart;
        $items[] = $cart;
      }
      $result = array( 'items' => $items );
    } else { $result = $state['carts'][ rawurldecode( $match[1] ) ] ?? null; }
  } elseif ( preg_match( '#/orders/refunds/([^/]+)$#', $path, $match ) ) {
    $id = rawurldecode( $match[1] ); $status = 201;
    if ( ! isset( $state['orders'][ $id ] ) ) { $status = 404; $result = array( 'detail' => 'Order not found' ); }
    else { $result = array( array( 'idempotencyKey' => $body['idempotencyKey'] ?? '', 'items' => $body['items'] ?? array() ) ); }
  } elseif ( preg_match( '#/connections/([^/]+)/orders(?:/([^/]+))?$#', $path, $match ) ) {
    if ( 'POST' === $method ) {
      $status = 201;
      $result = array_merge( $body, array( 'connectionId' => rawurldecode( $match[1] ) ) );
      if ( 'missing-exemption' === ( $context['failure'] ?? false ) ) { unset( $result['exemption'] ); }
      if ( 'taxed-exemption' === ( $context['failure'] ?? false ) ) {
        $result['lineItems'][0]['tax'] = array( 'amount' => 10, 'rate' => 0.1 );
      }
      $state['orders'][ $body['orderId'] ] = $result;
    }
    else {
      $id = rawurldecode( $match[2] );
      if ( 'PATCH' === $method && ! empty( $state['orders'][ $id ]['completedDate'] ) ) {
        $status = 400; $result = array( 'detail' => 'order is already completed, completed date cannot be updated' );
      } else {
        if ( 'PATCH' === $method && isset( $state['orders'][ $id ] ) ) { $state['orders'][ $id ] = array_merge( $state['orders'][ $id ], $body ); }
        $result = $state['orders'][ $id ] ?? null;
        if ( null === $result ) { $status = 404; $result = array( 'detail' => 'Order not found' ); }
      }
    }
  } else { return new WP_Error( 'sst_e2e_unhandled_request', 'Unhandled TaxCloud fixture route: ' . $method . ' ' . $path ); }
  update_option( 'sst_cypress_v3_remote', $state, false );
  $response = array( 'response' => array( 'code' => $status, 'message' => 'Cypress fixture' ),
    'headers' => array(), 'body' => 204 === $status ? '' : wp_json_encode( $result ), 'cookies' => array() );
  sst_e2e_record( $url, $args, $response );
  return $response;
}, 10, 3 );
