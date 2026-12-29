<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\RestApiUtil;

/**
 * SST Integration.
 *
 * WooCommerce integration for Simple Sales Tax.
 *
 * @author  Simple Sales Tax
 * @package SST
 * @since   5.0
 */
class SST_Integration extends WC_Integration {

	/**
	 * Constructor. Initialize the integration.
	 *
	 * @since 4.5
	 */
	public function __construct() {
		$this->id                 = 'wootax';
		$this->method_title       = __( 'TaxCloud for WooCommerce', 'simple-sales-tax' );
		$this->method_description = __(
			'<p>TaxCloud for WooCommerce makes sales tax easy by connecting your store with <a href="https://www.taxcloud.com" target="_blank">TaxCloud</a>. If you have trouble with TaxCloud for WooCommerce, please consult the <a href="https://wordpress.org/plugins/simple-sales-tax/#faq-header" target="_blank">FAQ</a> and the <a href="https://wordpress.org/plugins/simple-sales-tax/#installation" target="_blank">Installation Guide</a>.</p>',
			'simple-sales-tax'
		);

		// Load the settings.
		$this->init_form_fields();

		// Register action hooks.
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'preserve_data_import_disabled_settings' ) );
		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'process_admin_options' ) );
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'filter_origin_addresses' ), 20 );
		add_action( 'woocommerce_update_options_integration_' . $this->id, array( 'SST_Settings', 'load_settings' ), 15 );
		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'update_data_mover_settings' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_download_debug_report' ) );
		add_action( 'woocommerce_hide_sst_address_mismatch_notice', array( $this, 'maybe_dismiss_address_notice' ) );
	}

	/**
	 * Initialize form fields for integration settings.
	 *
	 * @since 4.5
	 */
	public function init_form_fields() {
		$this->form_fields = SST_Settings::get_form_fields();
	}

	/**
	 * Display admin options.
	 *
	 * @since 5.0
	 */
	public function admin_options() {
		wp_enqueue_script( 'sst-admin-js' );

		$this->display_errors();
		parent::admin_options();
	}

	/**
	 * Preserve settings while their fields are disabled in Data Import mode or when exemptions are disabled.
	 *
	 * @param array $settings Sanitized settings.
	 *
	 * @return array
	 */
	public function preserve_data_import_disabled_settings( $settings ) {
		$current_settings = get_option( 'woocommerce_wootax_settings', array() );

		// Preserve exemption sub-settings if exemptions are disabled
		$show_exempt = $settings['show_exempt'] ?? ( $current_settings['show_exempt'] ?? 'false' );
		if ( 'false' === $show_exempt ) {
			$exemption_sub_keys = array(
				'company_name',
				'exempt_roles',
				'restrict_exempt',
			);

			foreach ( $exemption_sub_keys as $key ) {
				if ( array_key_exists( $key, $current_settings ) ) {
					$settings[ $key ] = $current_settings[ $key ];
				}
			}
		}

		if ( empty( $settings['data_mover'] ) ) {
			return $settings;
		}

		$disabled_keys = array(
			'show_exempt',
			'company_name',
			'exempt_roles',
			'restrict_exempt',
			'force_tax_lookup',
			'enable_taxcloud_rate_limit',
			'taxcloud_rate_limit_requests',
			'taxcloud_rate_limit_scope',
			'taxcloud_rate_limit_window',
			'taxcloud_rate_limit_skip_admin',
			'show_rate_limit_notice',
		);

		foreach ( $disabled_keys as $key ) {
			if ( array_key_exists( $key, $current_settings ) ) {
				$settings[ $key ] = $current_settings[ $key ];
			}
		}

		return $settings;
	}

	/**
	 * Output HTML for field of type 'button.'
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 *
	 * @since 4.5
	 */
	public function generate_button_html( $key, $data ) {
		$field = $this->plugin_id . $this->id . '_' . $key;

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field ); ?>">
					<?php echo wp_kses_post( $data['title'] ); ?><?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text">
						<span><?php echo wp_kses_post( $data['title'] ); ?></span>
					</legend>
					<button class="wp-core-ui button button-secondary" type="button" id="<?php echo esc_attr( $data['id'] ); ?>" <?php if( $key == 'verify_settings' ): ?>data-nonce="<?php echo esc_attr( wp_create_nonce( 'sst_verify_taxcloud_nonce' ) ); ?>"<?php endif; ?>>
						<?php echo wp_kses_post( $data['label'] ); ?>
					</button>
					<?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Output HTML for field of type 'anchor.'
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 *
	 * @since 5.0
	 */
	public function generate_anchor_html( $key, $data ) {
		$field = $this->plugin_id . $this->id . '_' . $key;

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field ); ?>">
					<?php echo wp_kses_post( $data['title'] ); ?><?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text">
						<span><?php echo wp_kses_post( $data['title'] ); ?></span>
					</legend>
					<a href="<?php echo esc_url( $data['url'] ); ?>" target="_blank"
					   class="wp-core-ui button button-secondary" id="<?php echo esc_attr( $data['id'] ); ?>">
						<?php echo wp_kses_post( $data['label'] ); ?>
					</a>
					<?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Output HTML for field of type 'origin_address_select'.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 *
	 * @since 6.2
	 */
	public function generate_origin_address_select_html( $key, $data ) {
		$field            = "{$this->plugin_id}{$this->id}_{$key}";
		$origin_addresses = SST_Addresses::get_origin_addresses();
		$api_id           = SST_Settings::get( 'tc_id' );
		$api_key          = SST_Settings::get( 'tc_key' );

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field ); ?>">
					<?php echo wp_kses_post( $data['title'] ); ?><?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text">
						<span><?php echo wp_kses_post( $data['title'] ); ?></span>
					</legend>
					<?php if ( ! empty( $origin_addresses ) ): ?>
						<select id="<?php echo esc_attr( $field ); ?>" name="<?php echo esc_attr( $field ); ?>[]"
							    class="wc-enhanced-select origin-address-select" multiple="multiple"
							    data-placeholder="<?php esc_attr_e( 'Select origin addresses', 'simple-sales-tax' ); ?>">
							<?php
							foreach ( $origin_addresses as $origin_address ) {
								printf(
									'<option value="%1$s"%2$s>%3$s</option>',
									esc_attr( $origin_address->getID() ),
									selected( $origin_address->getDefault(), true, false ),
									esc_html( SST_Addresses::format( $origin_address ) )
								);
							}
							?>
						</select>
					<?php elseif ( empty( $api_id ) || empty( $api_key ) ): ?>
						<div class="notice notice-info inline sst-settings-notice">
							<p>
								<?php
								echo wp_kses_post(
									__(
										'Enter your TaxCloud API credentials and click <strong>Save changes</strong> to configure your Origin Addresses.',
										'simple-sales-tax'
									)
								);
								?>
							</p>
						</div>
					<?php else: ?>
						<div class="notice notice-warning inline sst-settings-notice">
							<p>
								<?php
								$locations_url = 'https://app.taxcloud.com/go/locations';
								echo wp_kses_post(
									sprintf(
										/* translators: %s: TaxCloud Locations page URL. */
										__(
											'No shipping origins are available. Check the <a href="%s" target="_blank" class="tc-locations-link">Locations</a> page in TaxCloud, then save your settings to refresh the address list.',
											'simple-sales-tax'
										),
										esc_url( $locations_url )
									)
								);
								?>
							</p>
						</div>
					<?php endif; ?>
					<?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	/**
	 * Validate and save default origin addresses when options are saved.
	 *
	 * @param string $key Settings field key.
	 * @param array $value Selected origin address IDs.
	 *
	 * @return array
	 * @since 6.2
	 * @throws Exception
	 */
	public function validate_default_origin_addresses_field( $key, $value ) {
		$addresses = SST_Addresses::get_origin_addresses();

		// You need addresses to have default addresses.
		if ( empty( $addresses ) ) {
			return array();
		}

		if ( empty( $value ) ) {
			throw new Exception( esc_html__( 'Please select at least one origin address.', 'simple-sales-tax' ) );
		}

		return array_map( 'sanitize_title', (array) $value );
	}

	/**
	 * Force download debug report if download button was clicked.
	 *
	 * @since 7.0
	 */
	public function maybe_download_debug_report() {
		if ( ! isset( $_GET['download_debug_report'], $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'sst_debug_report' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Generate report.
		$report         = $this->generate_debug_report();
		$report_length  = strlen( $report );
		$timestamp      = time();
		$filename       = "sst_debug_report_{$timestamp}.txt";

		// Force download.
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( "Content-Disposition: attachment; filename={$filename}" );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate' );
		header( 'Pragma: public' );
		header( "Content-Length: {$report_length}"  );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is served as a download, not rendered in browser.
		die( $report );
	}

	/**
	 * Get WC System Status Report data.
	 *
	 * @return array
	 */
	protected function get_system_status_report() {
		if ( version_compare( WC_VERSION, '9.0', '>=' ) ) {
			return wc_get_container()
				->get( RestApiUtil::class )
				->get_endpoint_data( '/wc/v3/system_status' );
		}

		return wc()->api->get_endpoint_data( '/wc/v3/system_status' );
	}

	/**
	 * Generates the debug report.
	 *
	 * @return string Report content.
	 */
	protected function generate_debug_report() {
		$settings    = wp_json_encode( $this->get_settings_for_report(), JSON_PRETTY_PRINT );
		$report      = wp_json_encode( $this->get_system_status_report(), JSON_PRETTY_PRINT );
		$request_log = $this->tail_log( 'wootax', 100 );
		$error_log   = $this->tail_log( 'fatal-errors', 100 );

		return
			"##################################\n" .
			"### System Status Report       ###\n" .
			"##################################\n\n" .
			$report . "\n\n" .

			"##################################\n" .
			"### SST Settings               ###\n" .
			"##################################\n\n" .
			$settings . "\n\n" .

			"##################################\n" .
			"### SST Request Log (last 100) ###\n" .
			"##################################\n\n" .
			$request_log . "\n\n" .

			"##################################\n" .
			"### Fatal Error Log (last 100) ###\n" .
			"##################################\n\n" .
			$error_log;
	}


	/**
	 * Get SST settings formatted for the debug report.
	 *
	 * @return array
	 */
	protected function get_settings_for_report() {
		$settings             = array();
		$excluded_field_types = array(
			'title',
			'anchor',
			'button',
		);

		foreach ( SST_Settings::get_form_fields() as $key => $field ) {
			if ( ! in_array( $field['type'], $excluded_field_types, true ) ) {
				$value            = SST_Settings::get( $key );
				$settings[ $key ] = in_array( $key, array( 'tc_id', 'tc_key' ), true ) && '' !== $value ? '[redacted]' : $value;
			}
		}

		$addresses = array();
		foreach ( SST_Settings::get( 'addresses' ) as $address ) {
			$addresses[] = json_decode( wp_unslash( $address ), true );
		}

		$settings['addresses'] = $addresses;

		return $settings;
	}

	/**
	 * Gets the last N lines of a log file.
	 *
	 * @param string $handle Log handle.
	 * @param int    $lines  Number of lines to read from end of file.
	 *
	 * @return string
	 */
	protected function tail_log( $handle, $lines = 1 ) {
		$filepath = wc_get_log_file_path( $handle );

		if ( ! file_exists( $filepath ) ) {
			return 'N/A';
		}

		return trim( implode( '', array_slice( file( $filepath ), -$lines ) ) );
	}

	/**
	 * Save origins and their default flags with the WooCommerce form. Individual
	 * update_option() calls also run this filter and should not trigger a lookup.
	 */
	public function filter_origin_addresses( $settings ) {
		if ( ! doing_action( 'woocommerce_update_options_integration_' . $this->id ) ) {
			return $settings;
		}

		return $this->with_refreshed_origins( $settings );
	}

	/** Refresh saved origins when called directly outside the settings form. */
	public function refresh_origin_address_list() {
		$settings = get_option( 'woocommerce_wootax_settings', array() );
		update_option( 'woocommerce_wootax_settings', $this->with_refreshed_origins( $settings ) );
		SST_Settings::load_settings();
	}

	/** Reconcile the submitted selection with the locations returned by TaxCloud. */
	private function with_refreshed_origins( $settings ) {
		SST_Settings::load_settings();
		// Legacy addresses must be mapped to TaxCloud IDs before they can be refreshed.
		if ( version_compare( get_option( 'wootax_version' ), '6.2', '<' ) || SST_Settings::get( 'address_mismatch', false ) ) {
			return $settings;
		}

		// Apply the same overrides as SST_Settings::get() to the pending credentials.
		$login = apply_filters( 'sst_get_option', $settings['tc_id'] ?? '', 'tc_id' );
		$key   = apply_filters( 'sst_get_option', $settings['tc_key'] ?? '', 'tc_key' );
		if ( ! $login && ! $key ) {
			$settings['addresses']                = array();
			$settings['default_origin_addresses'] = array();
			return $settings;
		}

		$api_version = apply_filters( 'sst_get_option', $settings['api_version'] ?? 'v1', 'api_version' );
		$skipped     = array();
		$addresses   = SST_Addresses::fetch_origin_addresses( $login, $key, $api_version, $skipped );
		$same_login  = $login === SST_Settings::get( 'tc_id' );
		if ( is_wp_error( $addresses ) ) {
			$refresh_error = $addresses->get_error_message();
			if ( ! $same_login || $key !== SST_Settings::get( 'tc_key' ) ) {
				WC_Admin_Settings::add_error( $refresh_error . ' ' . __( 'Settings were not saved.', 'simple-sales-tax' ) );
				return get_option( 'woocommerce_wootax_settings', array() );
			}

			$addresses = SST_Addresses::get_origin_addresses();
			if ( 'v3' === $api_version && 'v1' === sst_get_api_version() ) {
				foreach ( $addresses as $address ) {
					if ( ! SST_Addresses::origin_has_required_fields( $address->getAddress1(), $address->getCity(), $api_version ) ) {
						$settings['api_version'] = 'v1';
						$refresh_error          .= ' ' . __( 'The API version remains V1 because a saved shipping origin is missing a street address or city required by V3.', 'simple-sales-tax' );
						break;
					}
				}
			}
			WC_Admin_Settings::add_error( $refresh_error );
		} elseif ( $same_login ) {
			$saved     = array_map( 'json_decode', (array) SST_Settings::get( 'addresses', array() ) );
			$addresses = SST_Addresses::order_origin_addresses( $addresses, $saved );
		}

		$selected = (array) ( $settings['default_origin_addresses'] ?? array() );
		$defaults = $same_login ? array_values( array_intersect( $selected, array_keys( $addresses ) ) ) : array();
		$notice   = '';
		if ( $skipped ) {
			$notice = sprintf(
				/* translators: %s: Comma-separated names or IDs of TaxCloud locations. */
				__( 'Some TaxCloud locations were skipped because the selected API requires more address information: %s. Add the missing street address or city in TaxCloud and save again.', 'simple-sales-tax' ),
				implode( ', ', $skipped )
			);
		}
		if ( $selected && ! $defaults && $addresses ) {
			$reselect = __( 'Your selected shipping origins are no longer available. Select at least one origin and save again.', 'simple-sales-tax' );
			WC_Admin_Settings::add_error( trim( "$reselect $notice" ) );
		} elseif ( $notice ) {
			WC_Admin_Settings::add_message( $notice );
		}
		$default_ids = array_fill_keys( $defaults, true );
		foreach ( $addresses as $address ) {
			$address->setDefault( isset( $default_ids[ $address->getID() ] ) );
		}

		$settings['default_origin_addresses'] = $defaults;
		$settings['addresses']                = array_map( 'wp_json_encode', $addresses );
		return $settings;
	}

	/**
	 * Handles attempts to dismiss the address mismatch notice.
	 *
	 * The notice will be hidden and then the address update routine will be ran
	 * again. If there are no mismatches this time the mismatch notice will be
	 * permanently dismissed, otherwise it will  appear again with the new list
	 * of mismatched addresses.
	 */
	public function maybe_dismiss_address_notice() {
		WC_Admin_Notices::remove_notice( 'sst_address_mismatch' );

		$updater = SST_Install::init_background_updater();

		$updater->push_to_queue( 'sst_update_620_import_origin_addresses' );
		$updater->save()->dispatch();
	}

	/**
	 * Generates the integration mode HTML.
	 *
	 * @param string $key  The field key.
	 * @param array  $data The field data.
	 *
	 * @return string The integration mode HTML.
	 */
	public function generate_integration_mode_html( $key, $data ) {
		$field            = "{$this->plugin_id}{$this->id}_{$key}";
		$api_id           = SST_Settings::get( 'tc_id' );
		$api_key          = SST_Settings::get( 'tc_key' );
		$data_mover       = SST_Settings::get( 'data_mover', false );

		$integration_mode = $data_mover == false ? __( 'Real Time', 'simple-sales-tax' ) : __( 'Data Import', 'simple-sales-tax' );

		ob_start();
		?>
		
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field ); ?>">
					<?php echo wp_kses_post( $data['title'] ); ?>
					<?php if ( ! empty( $api_id ) && ! empty( $api_key ) ): ?>
						<?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?>
					<?php endif; ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text">
						<span><?php echo wp_kses_post( $data['title'] ); ?></span>
					</legend>
					<?php if ( ! empty( $api_id ) && ! empty( $api_key ) ): ?>
						<div class="d-flex">
							<input type="text"
								id="<?php echo esc_attr( $field ); ?>"
								value="<?php echo esc_attr( $integration_mode ); ?>"
								readonly="readonly"
								disabled="disabled">
								<button type="button" class="components-button is-secondary sst-update-data-mover" data-nonce="<?php echo esc_attr( wp_create_nonce( 'sst-update-data-mover-nonce' ) ); ?>">
									<span class="dashicons dashicons-update"></span>
									<?php echo wp_kses_post( __( 'Refresh', 'simple-sales-tax' ) ); ?>
								</button>
						</div>
						<div class="description">
							<p>
								<?php
								$integration_id   = SST_Settings::get( 'tc_integration_id' );
								if ( empty( $integration_id ) ) {
									$integration_id = SST_Settings::get( 'tc_connection_id' );
								}
								$integration_url = 'https://app.taxcloud.com/go/integrations';
								if ( ! empty( $integration_id ) ) {
									$integration_url .= '/' . $integration_id . '#settings';
								}
								?>
								<a href="<?php echo esc_url( $integration_url ); ?>" target="_blank" class="tc-connection-link">
									<?php echo wp_kses_post( __( 'Configure in TaxCloud', 'simple-sales-tax' ) ); ?>
								</a>
							</p>
						</div>
					<?php else: ?>
						<div class="notice notice-info inline sst-settings-notice">
							<p>
								<?php
								echo wp_kses_post(
									__(
										'Enter your TaxCloud API credentials and click <strong>Save changes</strong> to display the Integration Mode.',
										'simple-sales-tax'
									)
								);
								?>
							</p>
						</div>
					<?php endif; ?>
					<?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Updates the data mover settings.
	 */
	public function update_data_mover_settings() {
		SST_TaxCloud_V3_API::update_data_mover_settings();
	}

}
