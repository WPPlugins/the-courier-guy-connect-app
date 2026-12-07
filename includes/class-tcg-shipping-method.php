<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Shipping_Method
 *
 * A proper WooCommerce shipping method that surfaces TCG rates inside the WC
 * shipping-zones system.  It delegates all address parsing, parcel building, and
 * service-name resolution to the shared helpers in TCGConnect_Shipping so there is a
 * single authoritative implementation of each piece of logic.
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - The method ID ('tcgconnect_shipping') is unique and namespace-safe.
 *   - We add the method to existing zones via TCGConnect_Zone_Manager instead of creating
 *     a competing "TCG-only" zone, so merchant-configured methods remain accessible.
 *   - The calculate_shipping() method only calls add_rate() and never modifies $rates
 *     directly; WooCommerce handles aggregation.
 *
 * DEBUG LOGGING:
 *   Error-level logs are always written.  Verbose info (request/response payloads)
 *   is only emitted when TCGCONNECT_DEBUG is true.  Enable it by adding to wp-config.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * TODO (future): expose configurable title/description fields per shipping-zone
 *   instance so merchants can customise the label shown during checkout.
 */
class TCGConnect_Shipping_Method extends WC_Shipping_Method {

    public function __construct( $instance_id = 0 ) {
        $this->id             = 'tcgconnect_shipping';
        $this->instance_id    = absint( $instance_id );
        $this->method_title   = __( 'TCG Shipping', 'the-courier-guy-connect-app' );
        $this->method_description = __( 'Dynamic shipping rates from The Courier Guy API', 'the-courier-guy-connect-app' );

        $this->supports = array(
            'shipping-zones',
            'instance-settings',
            'instance-settings-modal',
        );

        $this->init();

        $this->enabled = $this->get_option( 'enabled' );
        $this->title   = $this->get_option( 'title' );
    }

    /**
     * Initialise settings form and persist settings handler.
     */
    public function init() {
        $this->init_form_fields();
        $this->init_settings();
        add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    /**
     * Settings fields shown in the shipping-zone modal.
     */
    public function init_form_fields() {
        $this->instance_form_fields = array(
            'enabled' => array(
                'title'       => __( 'Enable/Disable', 'the-courier-guy-connect-app' ),
                'type'        => 'checkbox',
                'description' => __( 'Enable TCG shipping method.', 'the-courier-guy-connect-app' ),
                'default'     => 'yes',
            ),
            'title'   => array(
                'title'       => __( 'Method Title', 'the-courier-guy-connect-app' ),
                'type'        => 'text',
                'description' => __( 'This controls the title which the user sees during checkout.', 'the-courier-guy-connect-app' ),
                'default'     => __( 'TCG Shipping', 'the-courier-guy-connect-app' ),
                'desc_tip'    => true,
            ),
        );
    }

    /**
     * Calculate shipping rates for the given package and register them with WooCommerce.
     *
     * Delegates address/parcel building to TCGConnect_Shipping helpers to keep logic DRY.
     * Rate fetching goes through TCGConnect_API::get_rates (cached).
     *
     * @param array $package WooCommerce shipping package.
     */
    public function calculate_shipping( $package = array() ) {
        // Credential check – fast bail before any work.
        $bearer_token = class_exists( 'TCGConnect_Admin' ) ? TCGConnect_Admin::get_bearer_token() : get_option( 'tcgconnect-api-key' );
        $site_key     = class_exists( 'TCGConnect_Admin' ) ? TCGConnect_Admin::get_site_key() : get_option( 'tcgconnect-site-key' );
        $site_url     = is_callable( array( 'TCGConnect_Admin', 'get_api_base_url' ) ) ? TCGConnect_Admin::get_api_base_url() : ( defined( 'TCGCONNECT_API_URL' ) ? TCGCONNECT_API_URL : 'https://api-tcg.co.za' );

        if ( empty( $bearer_token ) || empty( $site_key ) || empty( $site_url ) ) {
            return;
        }

        // Re-use shared helpers from TCGConnect_Shipping.
        $shipping_address = TCGConnect_Shipping::get_shipping_address_from_request();
        if ( ! $shipping_address ) {
            $shipping_address = TCGConnect_Shipping::get_shipping_address_from_package( $package );
        }
        if ( ! $shipping_address ) {
            $shipping_address = TCGConnect_Shipping::get_shipping_address();
        }
        if ( ! $shipping_address ) {
            return;
        }

        $parcels = TCGConnect_Shipping::get_parcels_from_package( $package );
        if ( empty( $parcels ) ) {
            return;
        }

        $parcel_price       = TCGConnect_Shipping::get_parcel_price_from_package( $package );
        $tcgconnect_rates_response = TCGConnect_API::get_rates( $shipping_address, $parcels, $parcel_price );

        if ( is_wp_error( $tcgconnect_rates_response ) ) {
            TCGConnect_Logger::log(
                'TCG Shipping Method Error: ' . $tcgconnect_rates_response->get_error_message(),
                array(),
                'error'
            );
            return;
        }

        if ( empty( $tcgconnect_rates_response['rates'] ) ) {
            TCGConnect_Logger::log( 'TCG Shipping Method: Empty or invalid rates response.', array(
                'response_type' => gettype( $tcgconnect_rates_response ),
            ), 'warning' );
            return;
        }

        // Read selected locker once for the loop.
        $selected_locker = null;
        if ( function_exists( 'WC' ) && WC()->session ) {
            $locker = WC()->session->get( 'tcgconnect_selected_locker' );
            if ( is_array( $locker ) && ! empty( $locker['code'] ) ) {
                $selected_locker = $locker;
            }
        }

        foreach ( $tcgconnect_rates_response['rates'] as $rate_data ) {
            if ( ! isset( $rate_data['service_level'], $rate_data['rate'] ) ) {
                continue;
            }

            $service_level = $rate_data['service_level'];
            $rate_amount   = floatval( $rate_data['rate'] );

            // Resolve service identity using the shared helper.
            list( $service_id, $service_name ) = TCGConnect_Shipping::resolve_service_identity( $rate_data );

            $rate_meta = array(
                'tcgconnect_service_id'   => $service_id,
                'tcgconnect_service_code' => $service_level['code'] ?? '',
                'tcgconnect_service_type' => TCGConnect_Shipping::resolve_rate_service_type( $rate_data ),
                'tcgconnect_rate'     => true,
            );

            if ( TCGConnect_Shipping::is_locker_rate( $rate_data ) ) {
                $rate_meta['tcgconnect_is_locker_service'] = true;

                if ( $selected_locker ) {
                    $rate_meta['tcgconnect_locker_destination']       = $selected_locker['code'];
                    $rate_meta['tcgconnect_locker_code']              = $selected_locker['code'];
                    $rate_meta['tcgconnect_locker_name']              = $selected_locker['name'];
                    $rate_meta['tcgconnect_service_type']             = $selected_locker['service_type'];
                    $rate_meta['tcgconnect_currently_selected_locker'] = $selected_locker['code'] . ' - ' . $selected_locker['name'];
                }
            }

            $this->add_rate( array(
                'id'        => $service_id,
                'label'     => TCGConnect_Shipping::format_rate_label( $service_name ),
                'cost'      => $rate_amount,
                'meta_data' => $rate_meta,
            ) );
        }
    }
}
