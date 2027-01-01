<?php
/** WP-CLI fixture setup, read-only evidence, and controlled test operations. */
$input = json_decode( base64_decode( getenv( 'SST_E2E_PAYLOAD' ) ), true );
$action = $input['action'];
$context = get_option( 'sst_cypress_v3_context', array() );
if ( 'setup' !== $action && ( $context['run'] ?? '' ) !== $input['run'] ) { throw new Exception( 'No matching Cypress run.' ); }
$result = null;
if ( 'setup' === $action ) {
  if ( $context ) { throw new Exception( 'A previous Cypress run needs cleanup before another can start.' ); }
  $localwp = ! empty( $input['localwp'] );
  $admin = $localwp ? ( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0] ?? null ) : get_user_by( 'login', 'admin' );
  if ( ! $admin ) { throw new Exception( 'The test site needs an administrator.' ); }
  $context = array( 'run' => $input['run'], 'mode' => $input['mode'], 'localwp' => $localwp,
    'adminId' => $admin->ID,
    'password' => wp_generate_password( 24, false ), 'username' => 'cy-' . substr( $input['run'], 0, 12 ),
    'dataMover' => false, 'blocks' => false, 'failure' => false );
  $user_id = wp_insert_user( array( 'user_login' => $context['username'], 'user_pass' => $context['password'],
    'user_email' => $context['username'] . '@example.test', 'role' => 'customer' ) );
  if ( is_wp_error( $user_id ) ) { throw new Exception( $user_id->get_error_message() ); }
  $context['customerId'] = $user_id;
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'Buyer', 'country' => 'US',
    'address_1' => '323 Washington Ave N', 'address_2' => '', 'city' => 'Minneapolis', 'state' => 'MN',
    'postcode' => '55401', 'email' => $context['username'] . '@example.test', 'phone' => '6125550100' );
  foreach ( $address as $key => $value ) {
    update_user_meta( $user_id, 'billing_' . $key, $value );
    update_user_meta( $user_id, 'shipping_' . $key, $value );
  }
  $product = new WC_Product_Simple();
  $product->set_name( 'Cypress V3 ' . $input['run'] );
  $product->set_regular_price( '100' ); $product->set_virtual( true ); $product->set_tax_status( 'taxable' );
  $product->set_status( 'publish' ); $product->update_meta_data( '_wootax_tic', 0 );
  $context['productId'] = $product->save();
  foreach ( array( 'cartClassic' => '[woocommerce_cart]', 'checkoutClassic' => '[woocommerce_checkout]',
    'cartBlock' => '<!-- wp:woocommerce/cart /-->', 'checkoutBlock' => '<!-- wp:woocommerce/checkout /-->' ) as $key => $content ) {
    if ( in_array( $key, array( 'cartBlock', 'checkoutBlock' ), true ) ) {
      $block = 'cartBlock' === $key ? 'woocommerce/cart' : 'woocommerce/checkout';
      foreach ( get_posts( array( 'post_type' => 'page', 'numberposts' => -1 ) ) as $page ) {
        if ( has_block( $block, $page ) && false === strpos( $page->post_title, 'Cypress ' ) ) { $content = $page->post_content; break; }
      }
    }
    $context[ $key ] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish',
      'post_title' => 'Cypress ' . $key . ' ' . $input['run'], 'post_content' => $content ) );
  }
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = true;
} elseif ( 'info' === $action ) {
  $result = array_intersect_key( $context, array_flip( array( 'username', 'password', 'productId', 'customerId', 'mode', 'localwp' ) ) );
  foreach ( array( 'cartClassic', 'checkoutClassic', 'cartBlock', 'checkoutBlock' ) as $key ) { $result[ $key ] = get_permalink( $context[ $key ] ); }
  $result['subscriptions'] = function_exists( 'wcs_create_renewal_order' );
} elseif ( 'configure' === $action ) {
  foreach ( array( 'dataMover', 'blocks', 'unconfigured', 'showExempt', 'checkoutExemption', 'rateLimit', 'manualCaptureOnly', 'classicCaptureEditor', 'dataImportStorefront' ) as $key ) { if ( isset( $input[ $key ] ) ) { $context[ $key ] = (bool) $input[ $key ]; } }
  if ( array_key_exists( 'failure', $input ) ) {
    if ( ! in_array( $input['failure'], array( false, true, 'capture', 'refund', 'missing-exemption', 'taxed-exemption' ), true ) ) { throw new Exception( 'Unknown fixture failure.' ); }
    if ( 'live' === $context['mode'] && false !== $input['failure'] ) { throw new Exception( 'Failure injection is fixture only.' ); }
    $context['failure'] = $input['failure'];
  }
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = true;
} elseif ( 'manualCaptureOrder' === $action ) {
  if ( empty( $context['dataMover'] ) || empty( $context['manualCaptureOnly'] ) ) { throw new Exception( 'Enable the manual capture test profile first.' ); }
  wp_set_current_user( $context['adminId'] );
  $order = wc_create_order( array( 'customer_id' => $context['customerId'], 'created_via' => 'admin' ) );
  if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'Buyer', 'country' => 'US',
    'address_1' => '323 Washington Ave N', 'city' => 'Minneapolis', 'state' => 'MN',
    'postcode' => '55401', 'email' => $context['username'] . '@example.test' );
  $order->set_address( $address, 'billing' );
  if ( empty( $input['empty'] ) ) {
    $order->add_product( wc_get_product( $context['productId'] ), 1 );
  }
  $order->calculate_totals( false );
  $order->set_status( ! empty( $input['completed'] ) ? 'completed' : 'processing' );
  if ( ! empty( $input['realtimePackages'] ) ) {
    ( new SST_Order( $order ) )->set_packages( array( array( 'cart_id' => 'cypress-realtime-cart', 'api_version' => 'v3' ) ) );
  }
  $order->save();
  $result = array( 'id' => $order->get_id(), 'url' => $order->get_edit_order_url() );
} elseif ( 'dataImportExemptionOrder' === $action || 'dataImportExemptionCustomer' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['dataMover'] ) || empty( $context['manualCaptureOnly'] ) ) {
    throw new Exception( 'Data Import exemption orders require the manual capture fixture profile.' );
  }
  $selection = $input['selection'] ?? 'order';
  if ( ! in_array( $selection, array( 'order', 'package', 'none', 'no-certificate' ), true ) ) { throw new Exception( 'Unknown certificate selection.' ); }
  $certificate_id = wp_generate_uuid4();
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'Reseller', 'country' => 'US',
    'address_1' => '1 Main St', 'city' => 'Chicago', 'state' => 'IL', 'postcode' => '60601',
    'email' => $context['username'] . '@example.test' );
  $certificate = array( 'certificateId' => $certificate_id, 'customerId' => (string) $context['customerId'],
    'customerName' => 'Cypress Reseller', 'customerBusinessType' => 'RetailTrade', 'reason' => 'Resale',
    'reasonDescription' => 'QA resale exemption', 'singlePurchase' => false, 'disabledAt' => null,
    'createdDate' => gmdate( 'c' ), 'states' => array( array( 'abbreviation' => 'IL' ) ),
    'address' => array( 'line1' => '1 Main St', 'city' => 'Chicago', 'state' => 'IL', 'zip' => '60601', 'countryCode' => 'US' ) );
  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
  // Isolate each case from certificates left by earlier cases for this buyer.
  $remote['certificates'] = array_filter( $remote['certificates'], function( $saved ) use ( $context ) {
    return (string) $context['customerId'] !== (string) $saved['customerId'];
  } );
  if ( 'no-certificate' !== $selection ) { $remote['certificates'][ $certificate_id ] = $certificate; }
  update_option( 'sst_cypress_v3_remote', $remote, false );
  SST_Certificates::delete_certificates( $context['customerId'] );
  if ( 'dataImportExemptionCustomer' === $action ) {
    foreach ( $address as $key => $value ) {
      update_user_meta( $context['customerId'], 'billing_' . $key, $value );
      update_user_meta( $context['customerId'], 'shipping_' . $key, $value );
    }
    $result = array( 'certificateId' => $certificate_id );
  } else {
    $order = new WC_Order();
    $order->set_customer_id( $context['customerId'] );
    $order->set_created_via( 'admin' );
    $order->set_address( $address, 'billing' );
    $order->set_address( $address, 'shipping' );
    $item_id = $order->add_product( wc_get_product( $context['productId'] ), 1 );
    $order->calculate_totals( false );
    $order->set_status( 'processing' );
    if ( 'order' === $selection ) { $order->update_meta_data( '_wootax_exempt_cert', $certificate_id ); }
    if ( 'package' === $selection ) {
      // Model a legacy checkout package whose certificate was saved on the package.
      ( new SST_Order( $order ) )->set_packages( array( array(
        'api_version' => 'v3', 'customer_id' => $context['customerId'], 'certificate_id' => $certificate_id,
        'origin' => $certificate['address'], 'destination' => $certificate['address'],
        'cart_items' => array( array( 'type' => 'line_item', 'cart_id' => $item_id, 'index' => 0,
          'itemId' => (string) $context['productId'], 'price' => 100, 'quantity' => 1, 'tic' => 0,
          'tax' => array( 'amount' => 0, 'rate' => 0 ) ) ),
      ) ) );
    }
    $order->save();
    $result = array( 'id' => $order->get_id(), 'url' => $order->get_edit_order_url(), 'certificateId' => $certificate_id );
  }
} elseif ( 'productBundlesSetup' === $action ) {
  if ( 'fixture' !== $context['mode'] || ! class_exists( 'WC_Product_Bundle' ) ) {
    throw new Exception( 'Install and activate WooCommerce Product Bundles on the local fixture site.' );
  }
  if ( ! empty( $context['productBundles'] ) ) { throw new Exception( 'Product Bundles fixtures already exist.' ); }
  $context['showExempt'] = false;
  $context['productBundles'] = array();
  $component = new WC_Product_Simple();
  $component->set_name( 'Cypress bundle component' );
  $component->set_regular_price( '40' );
  $component->set_catalog_visibility( 'hidden' );
  $component->update_meta_data( 'wootax_tic', '20010' );
  $context['productBundles']['component'] = $component->save();
  update_option( 'sst_cypress_v3_context', $context, false );
  foreach ( array( 'fixed' => '80', 'mixed' => '10' ) as $type => $price ) {
    $priced = 'mixed' === $type;
    $bundle = new WC_Product_Bundle();
    $bundle->set_name( 'Cypress ' . $type . ' bundle' );
    $bundle->set_regular_price( $price );
    $bundle->set_catalog_visibility( 'hidden' );
    $bundle->update_meta_data( 'wootax_tic', '40010' );
    $bundle->set_bundled_data_items( array( array(
      'product_id' => $component->get_id(),
      'meta_data'  => array( 'quantity_min' => 2, 'quantity_max' => 2,
        'priced_individually' => $priced ? 'yes' : 'no', 'discount' => $priced ? 25 : 0,
        'shipped_individually' => 'no' ),
    ) ) );
    $context['productBundles'][ $type ] = $bundle->save();
    update_option( 'sst_cypress_v3_context', $context, false );
  }
  $result = $context['productBundles'] + array(
    'fixedUrl' => get_permalink( $context['productBundles']['fixed'] ),
    'mixedUrl' => get_permalink( $context['productBundles']['mixed'] ),
  );
} elseif ( 'productBundlesMode' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['productBundles'] ) ) { throw new Exception( 'No Product Bundles fixture exists.' ); }
  $context['productBundlesInactive'] = empty( $input['active'] );
  $context['blocks'] = ! empty( $input['blocks'] );
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = true;
} elseif ( 'productBundlesState' === $action ) {
  $result = class_exists( 'WC_Product_Bundle' );
} elseif ( 'productBundlesCapture' === $action || 'productBundlesRefund' === $action ) {
  $order = wc_get_order( $input['id'] );
  if ( 'fixture' !== $context['mode'] || empty( $context['productBundles'] ) || ! $order instanceof WC_Order
    || (int) $order->get_customer_id() !== (int) $context['customerId'] ) {
    throw new Exception( 'Product Bundles order must belong to this fixture run.' );
  }
  if ( 'productBundlesCapture' === $action ) {
    $order->update_status( 'completed' );
    $result = $order->get_status();
  } else {
    // Refund the selected original line through WooCommerce's normal refund hook.
    $line = $order->get_item( $input['lineId'], false );
    if ( ! $line || $line->get_quantity() < 1 || $line->get_total() <= 0 ) { throw new Exception( 'Expected a priced order line.' ); }
    $price = round( $line->get_total() / $line->get_quantity(), wc_get_price_decimals() );
    $taxes = array_map( function( $amount ) use ( $line ) {
      return round( $amount / $line->get_quantity(), wc_get_price_decimals() );
    }, $line->get_taxes()['total'] );
    $refund = wc_create_refund( array(
      'order_id' => $order->get_id(), 'amount' => $price + array_sum( $taxes ),
      'line_items' => array( $line->get_id() => array( 'qty' => 1, 'refund_total' => $price, 'refund_tax' => $taxes ) ),
      'refund_payment' => false,
    ) );
    if ( is_wp_error( $refund ) ) { throw new Exception( $refund->get_error_message() ); }
    $result = $refund->get_id();
  }
} elseif ( 'addressVerification' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Address failure scenarios require fixture mode.' ); }
  $outcome = $input['outcome'] ?? 'verified';
  if ( ! in_array( $outcome, array( 'verified', 'corrected', 'standardized', 'rejected', 'timeout', 'unavailable', 'unauthorized', 'rateLimited' ), true ) ) {
    throw new Exception( 'Unknown address verification fixture outcome.' );
  }
  $context['addressVerification'] = array( 'outcome' => $outcome, 'required' => ! empty( $input['required'] ) );
  $context['blocks'] = ! empty( $input['blocks'] );
  $context['dataMover'] = $context['coTax'] = $context['unconfigured'] = false;
  if ( empty( $context['addressProductId'] ) ) {
    $product = new WC_Product_Simple();
    $product->set_name( 'Cypress DEV-10605 shipping address ' . $context['run'] );
    $product->set_regular_price( '100' ); $product->set_virtual( false ); $product->set_tax_status( 'taxable' );
    $product->set_status( 'publish' ); $product->update_meta_data( 'wootax_tic', 0 );
    $context['addressProductId'] = $product->save();
  }
  // Give each scenario a distinct cache key and a fresh customer session. Only
  // this run's customer/product are changed; saved merchant settings stay intact.
  $address = array( 'address_1' => '10605 Cypress ' . substr( wp_generate_uuid4(), 0, 8 ) . ' Drive',
    'address_2' => '', 'city' => in_array( $outcome, array( 'verified', 'standardized' ), true ) ? 'Riverside' : 'Riverisde',
    'country' => 'US', 'state' => 'CA', 'postcode' => '92508' );
  foreach ( array( 'billing_', 'shipping_' ) as $prefix ) {
    foreach ( $address as $key => $value ) { update_user_meta( $context['customerId'], $prefix . $key, $value ); }
  }
  ( new WC_Session_Handler() )->delete_session( $context['customerId'] );
  delete_user_meta( $context['customerId'], '_woocommerce_persistent_cart_' . get_current_blog_id() );
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = array( 'productId' => $context['addressProductId'], 'address' => $address );
} elseif ( 'paidShippingPayment' === $action || 'paidShippingRestUpdate' === $action ) {
  $order = wc_get_order( $input['id'] );
  if ( 'fixture' !== $context['mode'] || empty( $context['addressVerification'] ) || ! $order
    || (int) $order->get_customer_id() !== (int) $context['customerId'] ) {
    throw new Exception( 'Paid shipping cases require an order belonging to this fixture run.' );
  }
  wp_set_current_user( $context['adminId'] );
  if ( 'paidShippingRestUpdate' === $action ) {
    $request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
    $request->set_body_params( array( 'shipping' => array( 'address_1' => $input['street'] ) ) );
    $response = rest_do_request( $request );
    if ( $response->is_error() ) { throw new Exception( $response->as_error()->get_error_message() ); }
    $persisted = new WC_Order( $order->get_id() );
    $result = array( 'status' => $response->get_status(), 'saved' => $persisted->get_shipping_address_1() === $input['street'] );
  } else {
    $context['shippingReviewCaptureTrigger'] = empty( $input['capture'] ) ? 'completed' : 'processing';
    update_option( 'sst_cypress_v3_context', $context, false );
    SST_Settings::load_settings();
    if ( ! empty( $input['renewal'] ) ) {
      $subscription = wcs_create_subscription( array( 'order_id' => $order->get_id(), 'billing_period' => 'month', 'billing_interval' => 1 ) );
      if ( is_wp_error( $subscription ) ) { throw new Exception( $subscription->get_error_message() ); }
      $subscription->set_address( $order->get_address( 'billing' ), 'billing' );
      $subscription->set_address( $order->get_address( 'shipping' ), 'shipping' );
      $subscription->set_requires_manual_renewal( true );
      foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
        $copy = clone $item;
        $copy->set_id( 0 );
        $copy->set_order_id( $subscription->get_id() );
        $subscription->add_item( $copy );
      }
      $subscription->calculate_totals( false );
      $order = wcs_create_renewal_order( $subscription );
      if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
      if ( ! wcs_order_contains_renewal( $order ) ) { throw new Exception( 'Expected a real subscription renewal.' ); }
    }
    // Check payments in the fixture have no gateway transaction.
    $order->payment_complete();
    if ( ! empty( $input['capture'] ) && 'pending' === ( new SST_Order( $order ) )->get_taxcloud_status() ) {
      // Blocks can reach processing before this fixture enables the processing trigger.
      // Exercise the same capture path for a paid order that already reached that status.
      do_action( 'woocommerce_order_status_processing', $order->get_id(), $order );
    }
    $result = array( 'id' => $order->get_id(), 'url' => $order->get_edit_order_url(), 'paid' => $order->is_paid(),
      'hpos' => Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
  }
} elseif ( 'addressResponse' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['addressVerification'] ) || 'corrected' !== $input['outcome'] ) {
    throw new Exception( 'Address recovery requires the active fixture scenario.' );
  }
  $context['addressVerification']['outcome'] = $input['outcome'];
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = true;
} elseif ( 'addressVerificationReset' === $action ) {
  unset( $context['addressVerification'], $context['shippingReviewCaptureTrigger'] );
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = true;
} elseif ( 'addressOrderIds' === $action ) {
  if ( empty( $context['addressVerification'] ) ) { throw new Exception( 'No address verification scenario.' ); }
  $result = wc_get_orders( array( 'customer_id' => $context['customerId'], 'limit' => -1,
    'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ), 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
} elseif ( 'addressAdminOrder' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['addressVerification'] ) ) { throw new Exception( 'No address verification fixture scenario.' ); }
  wp_set_current_user( $context['adminId'] );
  SST_Settings::load_settings();
  $address = array();
  foreach ( array( 'first_name', 'last_name', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode', 'email' ) as $key ) {
    $address[ $key ] = get_user_meta( $context['customerId'], 'billing_' . $key, true );
  }
  $order = wc_create_order( array( 'customer_id' => $context['customerId'], 'status' => 'pending', 'created_via' => 'admin' ) );
  if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
  $order->set_address( $address, 'billing' ); $order->set_address( $address, 'shipping' );
  $order->add_product( wc_get_product( $context['addressProductId'] ), 1 ); $order->save();
  // Recalculate twice to catch repeated notes as well as accidental blocking.
  for ( $attempt = 0; $attempt < 2; $attempt++ ) {
    if ( ! ( new SST_Order( $order ) )->calculate_taxes() ) { throw new Exception( 'Admin address tax calculation failed.' ); }
    $order->calculate_totals( false ); $order->save();
  }
  $result = array( 'id' => $order->get_id() );
} elseif ( 'rateLimitReset' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['rateLimit'] ) ) { throw new Exception( 'No rate limit regression scenario.' ); }
  // Start each case with an empty quota. Tests exhaust it through real WC requests.
  delete_transient( 'sst_rate_limit_user_' . $context['customerId'] );
  $result = true;
} elseif ( 'rateLimitOrders' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['rateLimit'] ) ) { throw new Exception( 'No rate limit regression scenario.' ); }
  $result = array( 'placed' => array(), 'drafts' => array() );
  $orders = wc_get_orders( array( 'billing_email' => $context['username'] . ( ! empty( $input['guest'] ) ? '-guest' : '' ) . '@example.test',
    'status' => array_keys( wc_get_order_statuses() ), 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
  foreach ( $orders as $order ) {
    $result[ 'checkout-draft' === $order->get_status() ? 'drafts' : 'placed' ][] = array(
      'id' => $order->get_id(), 'status' => $order->get_status(), 'paid' => $order->is_paid() );
  }
} elseif ( 'certificateAccess' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Certificate access scenarios require fixture mode.' ); }
  if ( empty( $context['certificateAccess'] ) ) {
    $access = array( 'ownCertificateId' => wp_generate_uuid4(), 'foreignCertificateId' => wp_generate_uuid4() );
    foreach ( array( 'foreign' => 'customer', 'manager' => 'shop_manager' ) as $name => $role ) {
      $id = wp_insert_user( array( 'user_login' => $context['username'] . '-access-' . $name,
        'user_pass' => $context['password'], 'user_email' => $context['username'] . '-access-' . $name . '@example.test', 'role' => $role ) );
      if ( is_wp_error( $id ) ) { throw new Exception( $id->get_error_message() ); }
      $access[ $name . 'UserId' ] = $id;
    }
    $context['certificateAccess'] = $access;
    update_option( 'sst_cypress_v3_context', $context, false );
  }
  $access = $context['certificateAccess'];
  $foreign = get_user_by( 'id', $access['foreignUserId'] );
  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
  foreach ( array( $access['ownCertificateId'] => (string) $context['customerId'], $access['foreignCertificateId'] => $foreign->user_email ) as $id => $identity ) {
    $remote['certificates'][ $id ] = array( 'certificateId' => $id, 'customerId' => $identity,
      'singlePurchase' => false, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ),
      'customerName' => 'Cypress Access Customer', 'customerBusinessType' => 'RetailTrade',
      'reason' => 'Resale', 'reasonDescription' => 'QA resale exemption',
      'address' => array( 'line1' => '323 Washington Ave N', 'line2' => '', 'city' => 'Minneapolis', 'state' => 'MN', 'zip' => '55401', 'countryCode' => 'US' ),
      'states' => array( array( 'abbreviation' => 'MN' ) ) );
  }
  update_option( 'sst_cypress_v3_remote', $remote, false );
  update_user_meta( $context['customerId'], 'billing_email', get_user_by( 'id', $context['customerId'] )->user_email );
  SST_Certificates::delete_certificates( $context['customerId'] );
  SST_Certificates::delete_certificates( $access['foreignUserId'] );
  // Simulate a cache populated before DEV-10622; new code must ignore it.
  set_transient( '_sst_certificates_' . $context['customerId'], wp_json_encode( array(
    $access['foreignCertificateId'] => SST_Certificates::build_v1_cert_from_v3( $remote['certificates'][ $access['foreignCertificateId'] ] ),
  ) ), 3 * DAY_IN_SECONDS );
  $result = array_merge( $access, array( 'foreignEmail' => $foreign->user_email, 'adminId' => $context['adminId'],
    'managerUsername' => get_user_by( 'id', $access['managerUserId'] )->user_login, 'managerPassword' => $context['password'] ) );
} elseif ( 'certificateAccessReset' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['certificateAccess'] ) ) { throw new Exception( 'No certificate access scenario.' ); }
  update_user_meta( $context['customerId'], 'billing_email', get_user_by( 'id', $context['customerId'] )->user_email );
  SST_Certificates::delete_certificates( $context['customerId'] );
  // This fixture deliberately seeds the old prefix to test upgrade isolation.
  delete_transient( '_sst_certificates_' . $context['customerId'] );
  $result = true;
} elseif ( 'certificateOrderSave' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['certificateAccess'] ) ) { throw new Exception( 'No certificate access scenario.' ); }
  wp_set_current_user( $context['adminId'] );
  $id = wp_generate_uuid4();
  $remote = get_option( 'sst_cypress_v3_remote' );
  $certificate = $remote['certificates'][ $context['certificateAccess']['ownCertificateId'] ];
  $certificate['certificateId'] = $id;
  $certificate['customerId'] = (string) $context['adminId'];
  $remote['certificates'][ $id ] = $certificate;
  update_option( 'sst_cypress_v3_remote', $remote, false );
  SST_Certificates::delete_certificates( $context['adminId'] );
  $order = wc_create_order( array( 'customer_id' => $context['adminId'], 'status' => 'pending', 'created_via' => 'cypress-dev-10622' ) );
  if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'Admin', 'country' => 'US',
    'address_1' => '323 Washington Ave N', 'city' => 'Minneapolis', 'state' => 'MN', 'postcode' => '55401',
    'email' => get_user_by( 'id', $context['adminId'] )->user_email );
  $order->set_address( $address, 'billing' ); $order->set_address( $address, 'shipping' );
  $order->add_product( wc_get_product( $context['productId'] ), 1 );
  $order->update_meta_data( '_wootax_exempt_cert', $id );
  $order->save();
  if ( ! ( new SST_Order( $order ) )->calculate_taxes() ) { throw new Exception( 'Unable to calculate protected order fixture.' ); }
  $order->calculate_totals( false ); $order->save();
  $context['certificateAccess']['orderSaveId'] = $order->get_id();
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = array( 'id' => $order->get_id(), 'editUrl' => $order->get_edit_order_url(), 'certificateId' => $id );
} elseif ( 'certificateOrderSaveState' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['certificateAccess']['orderSaveId'] ) ) { throw new Exception( 'No order-save scenario.' ); }
  $order = wc_get_order( $context['certificateAccess']['orderSaveId'] );
  $result = array( 'certificateId' => $order->get_meta( '_wootax_exempt_cert' ), 'customerId' => $order->get_customer_id() );
} elseif ( 'checkoutExemption' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Checkout exemption security scenarios require fixture mode.' ); }
  if ( empty( $context['foreignExemptionCustomerId'] ) ) {
    $user_id = wp_insert_user( array( 'user_login' => $context['username'] . '-foreign',
      'user_pass' => wp_generate_password( 24, false ), 'user_email' => $context['username'] . '-foreign@example.test', 'role' => 'customer' ) );
    if ( is_wp_error( $user_id ) ) { throw new Exception( $user_id->get_error_message() ); }
    $context['foreignExemptionCustomerId'] = $user_id;
    $context['foreignExemptionCertificateId'] = wp_generate_uuid4();
    $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
    $remote['certificates'][ $context['foreignExemptionCertificateId'] ] = array(
      'certificateId' => $context['foreignExemptionCertificateId'], 'customerId' => 'customer-' . $user_id,
      'singlePurchase' => false, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ),
      'customerName' => 'Cypress Other Customer', 'customerBusinessType' => 'RetailTrade',
      'reason' => 'Resale', 'reasonDescription' => 'QA resale exemption',
      'address' => array( 'line1' => '323 Washington Ave N', 'line2' => '', 'city' => 'Minneapolis', 'state' => 'MN', 'zip' => '55401', 'countryCode' => 'US' ),
      'states' => array( array( 'abbreviation' => 'MN' ) ),
    );
    update_option( 'sst_cypress_v3_remote', $remote, false );
  }
  $context['checkoutExemption'] = true;
  $context['showExempt'] = true;
  update_option( 'sst_cypress_v3_context', $context, false );
  SST_Certificates::delete_certificates( $context['customerId'] );
  $result = array( 'foreignCustomerId' => $context['foreignExemptionCustomerId'], 'foreignCertificateId' => $context['foreignExemptionCertificateId'] );
} elseif ( 'checkoutExemptionState' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['checkoutExemption'] ) ) { throw new Exception( 'No checkout exemption security scenario.' ); }
  $order_ids = wc_get_orders( array( 'customer_id' => $context['customerId'], 'return' => 'ids', 'limit' => -1 ) );
  sort( $order_ids, SORT_NUMERIC );
  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array() ) );
  $certificate_ids = array_keys( $remote['certificates'] );
  sort( $certificate_ids, SORT_STRING );
  $result = array( 'orderIds' => $order_ids, 'certificateIds' => $certificate_ids );
} elseif ( 'adminExemption' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Admin exemption scenarios require fixture mode.' ); }
  wp_set_current_user( $context['adminId'] );
  if ( empty( $context['adminExemptionProductId'] ) ) {
    $product = new WC_Product_Simple();
    $product->set_name( 'Cypress DEV-10586 air filter ' . $context['run'] );
    $product->set_regular_price( '100' ); $product->set_virtual( false ); $product->set_tax_status( 'taxable' );
    $product->set_status( 'private' );
    $product->update_meta_data( '_wootax_origin_addresses', array( 'cypress-fl-origin' ) );
    $context['adminExemptionProductId'] = $product->save();
    $context['adminExemptionCertificates'] = array();
    $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
    foreach ( array( 'FL', 'NY', 'MN' ) as $state ) {
      $id = wp_generate_uuid4();
      $context['adminExemptionCertificates'][ $state ] = $id;
      $remote['certificates'][ $id ] = array(
        'certificateId' => $id, 'customerId' => 'customer-' . $context['customerId'],
        'singlePurchase' => false, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ),
        'firstName' => 'Cypress', 'lastName' => 'School', 'customerBusinessType' => 'Other',
        'reason' => 'Other', 'reasonDescription' => 'QA school exemption',
        'address' => array( 'line1' => '100 Cypress St', 'line2' => '', 'city' => 'Naples', 'state' => 'FL', 'zip' => '34109', 'countryCode' => 'US' ),
        'states' => array( array( 'abbreviation' => $state ) ),
      );
    }
    update_option( 'sst_cypress_v3_remote', $remote, false );
    SST_Certificates::delete_certificates( $context['customerId'] );
  }
  $order = wc_create_order( array( 'customer_id' => $context['customerId'], 'status' => 'pending', 'created_via' => 'cypress-dev-10586' ) );
  if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'School', 'country' => 'US',
    'address_1' => '100 Cypress St', 'city' => 'Naples', 'state' => 'FL', 'postcode' => '34109',
    'email' => $context['username'] . '@example.test' );
  $order->set_address( $address, 'billing' ); $order->set_address( $address, 'shipping' );
  $product = wc_get_product( $context['adminExemptionProductId'] );
  // The reported ten lines reproduce $4,806.45 subtotal / $288.40 line-rounded tax.
  foreach ( array( array( 2, 447.94 ), array( 1, 331.97 ), array( 1, 460.20 ), array( 1, 655.34 ), array( 1, 485.97 ),
    array( 2, 859.94 ), array( 1, 296.38 ), array( 1, 441.97 ), array( 1, 399.80 ), array( 1, 426.94 ) ) as $index => $line ) {
    $item = new WC_Order_Item_Product(); $item->set_product( $product );
    $item->set_name( 'Cypress DEV-10586 filter ' . ( $index + 1 ) ); $item->set_quantity( $line[0] );
    $item->set_subtotal( $line[1] ); $item->set_total( $line[1] ); $order->add_item( $item );
  }
  $order->calculate_totals( false ); $order->save();
  $context['adminExemptionOrderIds'][] = $order->get_id();
  update_option( 'sst_cypress_v3_context', $context, false );
  $result = array( 'id' => $order->get_id(), 'editUrl' => $order->get_edit_order_url(),
    'newOrderUrl' => \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_new_url(),
    'certificates' => $context['adminExemptionCertificates'], 'adminId' => $context['adminId'] );
} elseif ( 'certificateSecurity' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Certificate security scenarios require fixture mode.' ); }
  $scenario = $input['scenario'] ?? '';
  if ( ! in_array( $scenario, array( 'checkout', 'legacy', 'object', 'recalculation' ), true ) || ! empty( $context['certificateSecurity'] ) ) {
    throw new Exception( 'Unknown or unfinished certificate security scenario.' );
  }
  wp_set_current_user( $context['adminId'] );
  $guid = wp_generate_uuid4();
  $serialized = 'O:8:"stdClass":0:{}';
  $security = array( 'wakeups' => 0, 'orderIds' => array(), 'certificateIds' => array( $guid, $serialized ) );
  $address = array( 'first_name' => 'Cypress', 'last_name' => 'Buyer', 'country' => 'US',
    'address_1' => '323 Washington Ave N', 'address_2' => '', 'city' => 'Minneapolis', 'state' => 'MN',
    'postcode' => '55401', 'email' => $context['username'] . '@example.test', 'phone' => '6125550100' );
  $result = array( 'certificateId' => $guid, 'serializedPayload' => $serialized, 'billingAddress' => $address );
  if ( 'checkout' !== $scenario ) {
    $create_order = function( $quantity ) use ( $context, $address ) {
      $order = wc_create_order( array( 'customer_id' => $context['customerId'], 'status' => 'pending', 'created_via' => 'cypress-dev-10621' ) );
      if ( is_wp_error( $order ) ) { throw new Exception( $order->get_error_message() ); }
      $order->set_address( $address, 'billing' ); $order->set_address( $address, 'shipping' );
      $order->add_product( wc_get_product( $context['productId'] ), $quantity );
      $order->calculate_totals( false ); $order->save();
      return $order;
    };
    $order = $create_order( 1 );
    $security['orderIds'][] = $order->get_id();
    $result['orderId'] = $order->get_id(); $result['editUrl'] = $order->get_edit_order_url();
    if ( 'legacy' === $scenario ) {
      $order->update_meta_data( '_wootax_exempt_cert', serialize( new TaxCloud\ExemptionCertificateBase( $guid ) ) );
    } elseif ( 'object' === $scenario ) {
      $order->update_meta_data( '_wootax_exempt_cert', serialize( new SST_E2E_Certificate_Gadget( $context['run'] ) ) );
    } else {
      $protected = $create_order( 2 );
      $security['orderIds'][] = $protected->get_id();
      $result['protectedOrderId'] = $protected->get_id();
      $result['queryPayload'] = $guid . '&order_id=' . $protected->get_id();
      $security['certificateIds'][] = $result['queryPayload'];
      $order->update_meta_data( '_wootax_exempt_cert', $result['queryPayload'] );
    }
    $order->save();
  }
  // Return both malformed selections as customer-owned certificates. This makes
  // GUID validation necessary; ownership validation alone cannot pass the test.
  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
  foreach ( $security['certificateIds'] as $id ) {
    $remote['certificates'][ $id ] = array(
      'certificateId' => $id, 'customerId' => 'customer-' . $context['customerId'],
      'singlePurchase' => false, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ),
      'customerName' => 'Cypress Buyer', 'customerBusinessType' => 'RetailTrade',
      'reason' => 'Resale', 'reasonDescription' => 'QA resale exemption',
      'address' => array( 'line1' => $address['address_1'], 'line2' => '', 'city' => $address['city'], 'state' => 'MN', 'zip' => $address['postcode'], 'countryCode' => 'US' ),
      'states' => array( array( 'abbreviation' => 'MN' ) ),
    );
  }
  update_option( 'sst_cypress_v3_remote', $remote, false );
  $context['certificateSecurity'] = $security;
  $context['checkoutExemption'] = true; $context['showExempt'] = true;
  update_option( 'sst_cypress_v3_context', $context, false );
  SST_Certificates::delete_certificates( $context['customerId'] );
} elseif ( 'certificateSecurityState' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['certificateSecurity'] ) ) { throw new Exception( 'No certificate security scenario.' ); }
  $result = array( 'wakeups' => $context['certificateSecurity']['wakeups'], 'orders' => array() );
  foreach ( $context['certificateSecurity']['orderIds'] as $id ) {
    $order = wc_get_order( $id );
    if ( ! $order || (int) $order->get_customer_id() !== (int) $context['customerId'] ) { throw new Exception( 'Security fixture order not found.' ); }
    // Observe WC metadata without calling SST's getters or unserializing again.
    $result['orders'][ $id ] = array( 'customerId' => (int) $order->get_customer_id(),
      'tax' => (float) $order->get_total_tax(), 'total' => (float) $order->get_total(),
      'certificate' => $order->get_meta( '_wootax_exempt_cert' ), 'packages' => $order->get_meta( '_wootax_packages' ),
      'items' => array_values( array_map( function( $item ) {
        return array( 'id' => $item->get_id(), 'productId' => $item->get_product_id(),
          'quantity' => $item->get_quantity(), 'subtotal' => $item->get_subtotal(), 'total' => $item->get_total(), 'taxes' => $item->get_taxes() );
      }, $order->get_items() ) ) );
  }
} elseif ( 'certificateSecurityCleanup' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Certificate security scenarios require fixture mode.' ); }
  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array() ) );
  foreach ( $context['certificateSecurity']['certificateIds'] ?? array() as $id ) { unset( $remote['certificates'][ $id ] ); }
  update_option( 'sst_cypress_v3_remote', $remote, false );
  unset( $context['certificateSecurity'] );
  $context['checkoutExemption'] = false; $context['blocks'] = false; $context['showExempt'] = true;
  update_option( 'sst_cypress_v3_context', $context, false );
  SST_Certificates::delete_certificates( $context['customerId'] );
  $result = true;
} elseif ( 'coTax' === $action ) {
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Colorado scenarios require fixture mode.' ); }
  $category_tic = (string) ( $input['categoryTic'] ?? '' );
  $product_tic = (string) ( $input['productTic'] ?? '' );
  $state = $input['state'] ?? 'CO';
  foreach ( array( $category_tic, $product_tic ) as $tic ) {
    if ( ! in_array( $tic, array( '', '99990', '90505', '90506' ), true ) ) { throw new Exception( 'Unknown Colorado fixture TIC.' ); }
  }
  if ( ! in_array( $state, array( 'CO', 'MN' ), true ) ) { throw new Exception( 'Unknown Colorado fixture destination.' ); }
  if ( empty( $context['coCategoryId'] ) ) {
    $term = wp_insert_term( 'Cypress Colorado ' . $context['run'], 'product_cat' );
    if ( is_wp_error( $term ) ) { throw new Exception( $term->get_error_message() ); }
    $context['coCategoryId'] = $term['term_id'];
  }
  $context['coTax'] = true;
  $customer = get_user_by( 'id', $context['customerId'] );
  $customer->set_role( 'customer' );
  if ( ! empty( $input['exciseExempt'] ) ) {
    SST_Install::add_roles();
    $customer->add_role( 'excise-exempt-customer' );
  }
  if ( ! empty( $input['salesExempt'] ) ) { $customer->add_role( 'exempt-customer' ); }

  $remote = get_option( 'sst_cypress_v3_remote', array( 'certificates' => array(), 'carts' => array(), 'orders' => array() ) );
  if ( ! empty( $context['coCertificateId'] ) ) { unset( $remote['certificates'][ $context['coCertificateId'] ] ); }
  $context['coCertificateId'] = '';
  if ( ! empty( $input['salesExempt'] ) ) {
    $context['coCertificateId'] = wp_generate_uuid4();
    $remote['certificates'][ $context['coCertificateId'] ] = array(
      'certificateId' => $context['coCertificateId'], 'customerId' => 'customer-' . $context['customerId'],
      'customerName' => 'Cypress Police Department', 'customerBusinessType' => 'Other',
      'reason' => 'StateOrLocalGovernment', 'reasonDescription' => 'Police department',
      'singlePurchase' => false, 'disabledAt' => null, 'createdDate' => gmdate( 'c' ),
      'states' => array( array( 'abbreviation' => 'CO' ) ),
      'address' => array( 'line1' => '100 Cypress St', 'city' => 'Denver', 'state' => 'CO', 'zip' => '80202', 'countryCode' => 'US' ),
    );
  }
  update_option( 'sst_cypress_v3_remote', $remote, false );
  update_option( 'sst_cypress_v3_context', $context, false );
  SST_Certificates::delete_certificates( $context['customerId'] );
  ( new WC_Session_Handler() )->delete_session( $context['customerId'] );
  update_term_meta( $context['coCategoryId'], 'tic', $category_tic );
  $product = wc_get_product( $context['productId'] );
  $product->set_category_ids( array( $context['coCategoryId'] ) );
  $product->delete_meta_data( 'wootax_tic' );
  if ( '' !== $product_tic ) { $product->update_meta_data( 'wootax_tic', $product_tic ); }
  $product->save();
  // Each browser test logs in with a fresh session using this customer's address.
  $address = 'CO' === $state
    ? array( 'address_1' => '100 Cypress St', 'city' => 'Denver', 'state' => 'CO', 'postcode' => '80202' )
    : array( 'address_1' => '323 Washington Ave N', 'city' => 'Minneapolis', 'state' => 'MN', 'postcode' => '55401' );
  foreach ( array( 'billing_', 'shipping_' ) as $prefix ) {
    foreach ( $address as $key => $value ) { update_user_meta( $context['customerId'], $prefix . $key, $value ); }
  }
  $result = array( 'categoryId' => $context['coCategoryId'], 'address' => $address, 'certificateId' => $context['coCertificateId'] );
} elseif ( 'coTaxReset' === $action ) {
  if ( 'fixture' !== $context['mode'] || empty( $context['coTax'] ) ) { throw new Exception( 'No Colorado fixture scenario.' ); }
  $remote = get_option( 'sst_cypress_v3_remote', array() );
  unset( $remote['certificates'][ $context['coCertificateId'] ] );
  update_option( 'sst_cypress_v3_remote', $remote, false );
  unset( $context['coTax'], $context['coCertificateId'] );
  update_option( 'sst_cypress_v3_context', $context, false );
  ( new WP_User( $context['customerId'] ) )->set_role( 'customer' );
  SST_Certificates::delete_certificates( $context['customerId'] );
  $result = true;
} elseif ( 'coTaxState' === $action ) {
  if ( empty( $context['coCategoryId'] ) ) { throw new Exception( 'No Colorado fixture category.' ); }
  $result = array( 'categoryTic' => get_term_meta( $context['coCategoryId'], 'tic', true ),
    'productTic' => get_post_meta( $context['productId'], 'wootax_tic', true ),
    'effectiveTic' => SST_Product::get_tic( $context['productId'] ) );
} elseif ( 'records' === $action ) {
  $file = '/tmp/sst-cypress-' . $context['run'] . '/requests.ndjson';
  $result = file_exists( $file ) ? array_map( function( $line ) { return json_decode( $line, true ); }, file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : array();
} elseif ( 'clearCaches' === $action ) {
  delete_transient( 'sst_tc_v3_token_' . md5( SST_Settings::get( 'tc_id' ) . ':' . SST_Settings::get( 'tc_key' ) ) );
  delete_transient( 'sst_verified_addresses' );
  SST_Certificates::delete_certificates( $context['customerId'] );
  $result = true;
} elseif ( 'order' === $action || 'coTaxCapture' === $action ) {
  $order = wc_get_order( $input['id'] );
  $guest_order = $order && 'fixture' === $context['mode'] && ( ! empty( $context['checkoutExemption'] ) || ! empty( $context['rateLimit'] ) )
    && 0 === (int) $order->get_customer_id() && $order->get_billing_email() === $context['username'] . '-guest@example.test';
  if ( ! $order || ( (int) $order->get_customer_id() !== (int) $context['customerId'] && ! $guest_order ) ) { throw new Exception( 'This is not an order belonging to the test customer.' ); }
  if ( 'coTaxCapture' === $action ) {
    if ( 'fixture' !== $context['mode'] || empty( $context['coTax'] ) || $guest_order ) { throw new Exception( 'Capture requires a Colorado fixture customer order.' ); }
    $order->update_status( 'completed' );
  }
  $result = array( 'id' => $order->get_id(), 'customerId' => (int) $order->get_customer_id(), 'status' => $order->get_status(), 'tax' => (float) $order->get_total_tax(),
    'total' => (float) $order->get_total(), 'taxcloudStatus' => $order->get_meta( '_wootax_status' ),
    'refunded' => (float) $order->get_total_refunded(), 'remainingRefund' => (float) $order->get_remaining_refund_amount(),
    'refundIds' => array_map( function( $refund ) { return $refund->get_id(); }, $order->get_refunds() ),
    'notes' => array_map( function( $note ) { return $note->content; }, wc_get_order_notes( array( 'order_id' => $order->get_id(), 'limit' => 10 ) ) ),
    'packages' => maybe_unserialize( $order->get_meta( '_wootax_packages' ) ), 'certificate' => $order->get_meta( '_wootax_exempt_cert' ),
    'singlePurchaseCertificate' => json_decode( $order->get_meta( '_wootax_single_purchase_cert' ) ?: 'null', true ) );
  if ( isset( $context['shippingReviewCaptureTrigger'] ) ) {
    $result['shippingReview'] = $order->get_meta( '_wootax_shipping_review' );
    $result['shippingAddress'] = $order->get_shipping_address_1();
    $result['paid'] = $order->is_paid();
    $result['reviewNotes'] = array_values( array_map( function( $note ) {
      return array( 'content' => $note->content, 'customerNote' => (bool) $note->customer_note );
    }, array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), function( $note ) {
      return 0 === strpos( $note->content, 'TaxCloud capture is on hold.' ) || 0 === strpos( $note->content, 'The shipping destination changed after TaxCloud capture.' );
    } ) ) );
  }
  if ( ! empty( $context['addressVerification'] ) ) {
    $result['verification'] = $order->get_meta( '_sst_shipping_address_verification' );
    $result['verificationNotes'] = array_values( array_map( function( $note ) {
      return array( 'content' => $note->content, 'customerNote' => (bool) $note->customer_note );
    }, array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), function( $note ) {
      return 0 === strpos( $note->content, 'TaxCloud verified the shipping address:' ) || 0 === strpos( $note->content, 'TaxCloud could not verify the shipping address' );
    } ) ) );
  }
  if ( ! empty( $context['coTax'] ) ) {
    $result['fees'] = array_values( array_map( function( $fee ) {
      return array( 'name' => $fee->get_name(), 'total' => (float) $fee->get_total(), 'tax' => (float) $fee->get_total_tax() );
    }, $order->get_fees() ) );
  }
  if ( ! empty( $context['productBundles'] ) ) {
    $result['lines'] = array_values( array_map( function( $line ) {
      return array( 'id' => $line->get_id(), 'productId' => $line->get_product_id(), 'quantity' => $line->get_quantity(),
        'total' => (float) $line->get_total(), 'bundleChild' => (bool) $line->get_meta( '_bundled_by' ) );
    }, $order->get_items() ) );
  }
} elseif ( 'retryRefund' === $action ) {
  // No UI exists for resending an already-created WooCommerce refund. Exercise
  // the plugin's retry boundary with the same refund ID/idempotency key.
  if ( 'fixture' !== $context['mode'] ) { throw new Exception( 'Refund recovery simulation is fixture only.' ); }
  $order = wc_get_order( $input['id'] );
  $refund = wc_get_order( $input['refundId'] );
  if ( ! $order || (int) $order->get_customer_id() !== (int) $context['customerId'] || ! $refund instanceof WC_Order_Refund || $refund->get_parent_id() !== $order->get_id() ) {
    throw new Exception( 'Refund must belong to this run and order.' );
  }
  $result = array( 'success' => ( new SST_Order( $order ) )->do_refund( $refund ) );
} elseif ( 'clientReads' === $action ) {
  // These four methods have no WooCommerce UI caller; this is integration coverage.
  $carts = new TaxCloud_V3\Carts(); $orders = new TaxCloud_V3\Orders(); $certs = new TaxCloud_V3\Exemptions();
  $result = array();
  if ( ! empty( $input['cartId'] ) ) { $result['cart'] = $carts->get_cart( $input['cartId'] ); }
  if ( ! empty( $input['orderId'] ) ) {
    $result['order'] = $orders->get_order( $input['orderId'] );
  }
  if ( ! empty( $input['certificateId'] ) ) { $result['certificate'] = $certs->get_certificate( $input['certificateId'] ); }
  foreach ( $result as $value ) { if ( is_wp_error( $value ) ) { throw new Exception( $value->get_error_message() ); } }
} elseif ( 'clientUpdate' === $action ) {
  // Update Order has no UI caller. Complete a separate pending order; TaxCloud
  // rejects changing the completed date of an already captured order.
  $cart = $input['cart'];
  if ( $cart['customerId'] !== 'customer-' . $context['customerId'] ) { throw new Exception( 'This cart does not belong to the test customer.' ); }
  $cart['cartId'] = 'cy-v3-' . substr( $context['run'], 0, 8 ) . '-update-cart';
  $order_id = 'cy-v3-' . substr( $context['run'], 0, 8 ) . '-update-order';
  $carts = new TaxCloud_V3\Carts(); $orders = new TaxCloud_V3\Orders();
  $quote = $carts->calculate_tax( array( 'items' => array( $cart ) ) );
  if ( is_wp_error( $quote ) ) { throw new Exception( $quote->get_error_message() ); }
  $pending = $carts->create_order( $quote['items'][0]['cartId'], $order_id, false );
  if ( is_wp_error( $pending ) ) { throw new Exception( $pending->get_error_message() ); }
  $completed_date = gmdate( 'c' );
  $updated = $orders->update_order( $order_id, $completed_date );
  if ( is_wp_error( $updated ) ) { throw new Exception( $updated->get_error_message() ); }
  // Live PATCH can return the pre-update representation. Verify persisted state
  // with GET instead of assuming the PATCH body includes completedDate.
  $persisted = $orders->get_order( $order_id );
  if ( is_wp_error( $persisted ) ) { throw new Exception( $persisted->get_error_message() ); }
  $result = array( 'pendingOrder' => $pending, 'updatedOrder' => $updated,
    'persistedOrder' => $persisted, 'completedDate' => $completed_date );
} elseif ( 'cleanup' === $action ) {
  // Keep test orders for inspection. Remove only this run's disposable fixtures.
  // Certificates belong to the realtime connection, even after an import failure.
  $context['dataMover'] = false;
  update_option( 'sst_cypress_v3_context', $context, false );
  SST_Settings::load_settings();
  if ( 'live' === $context['mode'] ) {
    wp_set_current_user( $context['adminId'] );
    foreach ( SST_Certificates::get_certificates( $context['customerId'] ) as $cert ) {
      SST_Certificates::delete_certificate( $cert->getCertificateID(), $context['customerId'] );
    }
  }
  foreach ( array( 'cartClassic', 'checkoutClassic', 'cartBlock', 'checkoutBlock', 'productId' ) as $key ) { wp_trash_post( $context[ $key ] ); }
  foreach ( $context['productBundles'] ?? array() as $id ) { wp_trash_post( $id ); }
  if ( ! empty( $context['adminExemptionProductId'] ) ) { wp_trash_post( $context['adminExemptionProductId'] ); }
  if ( ! empty( $context['addressProductId'] ) ) { wp_trash_post( $context['addressProductId'] ); }
  if ( ! empty( $context['coCategoryId'] ) ) {
    wp_delete_term( $context['coCategoryId'], 'product_cat' );
    ( new WP_User( $context['customerId'] ) )->set_role( 'customer' );
    SST_Certificates::delete_certificates( $context['customerId'] );
  }
  if ( ! empty( $context['certificateAccess'] ) ) {
    ( new WP_User( $context['certificateAccess']['managerUserId'] ) )->set_role( 'customer' );
    if ( ! empty( $context['certificateAccess']['orderSaveId'] ) ) {
      $order = wc_get_order( $context['certificateAccess']['orderSaveId'] );
      if ( $order ) { $order->delete( false ); }
      SST_Certificates::delete_certificates( $context['adminId'] );
    }
    SST_Certificates::delete_certificates( $context['customerId'] );
    SST_Certificates::delete_certificates( $context['certificateAccess']['foreignUserId'] );
    // Remove the deliberately seeded legacy cache as well as the current caches.
    delete_transient( '_sst_certificates_' . $context['customerId'] );
  }
  foreach ( array( 'Realtime', 'DataImport' ) as $profile ) {
    $credentials = sst_e2e_credentials( $context );
    delete_transient( 'sst_tc_v3_token_' . md5( $credentials[ 'apiLoginID' . $profile ] . ':' . $credentials[ 'apiKey' . $profile ] ) );
  }
  // Retain the test customer with its orders; never delete existing customers.
  delete_option( 'sst_cypress_v3_context' ); delete_option( 'sst_cypress_v3_remote' );
  $result = true;
} else { throw new Exception( 'Unknown Cypress task.' ); }
echo 'SST_E2E_RESULT:' . wp_json_encode( $result );
