<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Shipping
 *
 * Adds live rates fetched from the TCG API (via TCGConnect_API::get_rates) to the
 * WooCommerce shipping rates already available for the cart/checkout package.
 *
 * HOW IT FITS IN:
 *   This class is attached to the 'woocommerce_package_rates' filter at priority 5
 *   so it runs before most other shipping plugins (which default to priority 10+).
 *   It short-circuits if the matched shipping zone has no enabled tcgconnect_shipping
 *   instance, if the API is not configured, or if no valid shipping address is
 *   available, leaving the existing rate set untouched.
 *
 * PERFORMANCE:
 *   - Rates are retrieved through TCGConnect_API::get_rates which maintains a three-layer
 *     cache (runtime → WC session → transient) so the external HTTP call only happens
 *     on the very first uncached request.
 *   - The WC session is read once and stored in a local variable to avoid multiple
 *     session lookups in the same call.
 *   - Credentials are validated inside TCGConnect_API (which caches them) so there are no
 *     extra get_option() calls here.
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - Only rates whose method ID is 'tcgconnect_shipping' or that carry the 'tcgconnect_rate' meta
 *     flag are treated as "already computed TCG rates" – this avoids interfering with
 *     rates added by other plugins.
 *   - When TCG rates are already present in the $rates array (e.g. produced by
 *     TCGConnect_Shipping_Method::calculate_shipping()) the filter returns the complete
 *     rate set immediately without making another API call, preventing double-fetches
 *     while preserving Local Pickup, Flat Rate, and third-party methods.
 *
 * DEBUG LOGGING:
 *   Verbose logging (request payloads, successful responses) is only active when
 *   TCGCONNECT_DEBUG is true. Error-level logs are always emitted.
 *   To enable debug logging add to wp-config.php or const.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * TODO (future): Consider adding an async/background fetch so the checkout page
 *   is never blocked by the API timeout.
 */
class TCGConnect_Shipping {

    /**
     * Main filter callback – adds TCG API rates to the incoming WooCommerce rates.
     * Attached to 'woocommerce_package_rates' at priority 5.
     *
     * @param WC_Shipping_Rate[] $rates   Rates produced by the active shipping method.
     * @param array              $package WooCommerce shipping package.
     * @return WC_Shipping_Rate[]
     */
    public static function filter_rates( $rates, $package ) {
        $registered_priority = current_filter() ? has_filter( current_filter(), array( __CLASS__, __FUNCTION__ ) ) : false;
        $current_priority    = is_int( $registered_priority ) ? $registered_priority : 0;

        if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
            TCGConnect_Logger::log( 'TCG Shipping: Entering rate filter', array(
                'hook'           => current_filter(),
                'priority'       => $current_priority,
                'incoming_rates' => self::describe_rates( $rates ),
            ), 'info' );
        }

        // Respect the merchant's shipping-zone configuration: when the zone that
        // matches this package has no enabled tcgconnect_shipping instance (method
        // disabled or removed), leave the rate set completely untouched.
        if ( ! self::is_tcg_enabled_for_package( $package ) ) {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Shipping: TCG method disabled for matched zone – skipping rate injection', array(
                    'priority' => $current_priority,
                ), 'info' );
            }
            return $rates;
        }

        // If TCG rates are already present (produced by TCGConnect_Shipping_Method), the
        // normal WooCommerce aggregation has already done the work. Return the
        // complete set so Local Pickup, Flat Rate, and other methods stay visible.
        $existing_tcg = self::extract_existing_tcg_rates( $rates );
        if ( ! empty( $existing_tcg ) ) {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Shipping: Reusing existing TCG rates alongside other methods', array(
                    'priority'       => $current_priority,
                    'existing_tcg'   => self::describe_rates( $existing_tcg ),
                    'outgoing_rates' => self::describe_rates( $rates ),
                ), 'info' );
            }
            return $rates;
        }

        // Quick credential check – TCGConnect_API::get_rates will also validate, but we
        // can bail early here without building the parcel list.
        $bearer_token = class_exists( 'TCGConnect_Admin' ) ? TCGConnect_Admin::get_bearer_token() : get_option( 'tcgconnect-api-key' );
        $site_key     = class_exists( 'TCGConnect_Admin' ) ? TCGConnect_Admin::get_site_key() : get_option( 'tcgconnect-site-key' );
        $site_url     = is_callable( array( 'TCGConnect_Admin', 'get_api_base_url' ) ) ? TCGConnect_Admin::get_api_base_url() : ( defined( 'TCGCONNECT_API_URL' ) ? TCGCONNECT_API_URL : 'https://api-tcg.co.za' );

        if ( empty( $bearer_token ) || empty( $site_key ) || empty( $site_url ) ) {
            return $rates;
        }

        $shipping_address = self::get_shipping_address_from_request();
        if ( ! $shipping_address ) {
            $shipping_address = self::get_shipping_address_from_package( $package );
        }
        if ( ! $shipping_address ) {
            $shipping_address = self::get_shipping_address();
        }
        if ( ! $shipping_address ) {
            return $rates;
        }

        $parcels           = self::get_parcels_from_package( $package );
        $parcels_from_cart = false;
        if ( empty( $parcels ) ) {
            $parcels           = self::get_parcels_from_cart();
            $parcels_from_cart = true;
        }
        if ( empty( $parcels ) ) {
            return $rates;
        }

        $parcel_price = $parcels_from_cart
            ? self::get_parcel_price_from_cart()
            : self::get_parcel_price_from_package( $package );

        $tcgconnect_rates_response = TCGConnect_API::get_rates( $shipping_address, $parcels, $parcel_price );

        if ( is_wp_error( $tcgconnect_rates_response ) ) {
            TCGConnect_Logger::log( 'TCG Shipping Error: ' . $tcgconnect_rates_response->get_error_message(), array(), 'error' );
            return $rates;
        }

        if (
            ! is_array( $tcgconnect_rates_response ) ||
            empty( $tcgconnect_rates_response['rates'] )
        ) {
            TCGConnect_Logger::log( 'TCG Shipping: Empty or invalid rates response.', array(
                'response_type' => gettype( $tcgconnect_rates_response ),
            ), 'warning' );
            return $rates;
        }

        // Read selected locker from session once for the whole loop.
        $selected_locker = self::get_selected_locker();

        $new_rates = array();
        foreach ( $tcgconnect_rates_response['rates'] as $rate_data ) {
            if ( ! isset( $rate_data['service_level'], $rate_data['rate'] ) ) {
                continue;
            }

            $service_level = $rate_data['service_level'];
            $rate_amount   = $rate_data['rate'];

            list( $service_id, $service_name ) = self::resolve_service_identity( $rate_data );

            $rate = new WC_Shipping_Rate(
                $service_id,
                self::format_rate_label( $service_name ),
                $rate_amount,
                array(),
                'tcgconnect_shipping'
            );

            $rate->add_meta_data( 'tcgconnect_service_id',   $service_id );
            $rate->add_meta_data( 'tcgconnect_service_code',  $service_level['code'] ?? '' );
            $rate->add_meta_data( 'tcgconnect_rate',      true );
            $rate->add_meta_data( 'tcgconnect_service_type',  self::resolve_rate_service_type( $rate_data ) );

            if ( self::is_locker_rate( $rate_data ) ) {
                $rate->add_meta_data( 'tcgconnect_is_locker_service', true );

                if ( $selected_locker && ! empty( $selected_locker['code'] ) ) {
                    $rate->add_meta_data( 'tcgconnect_locker_destination',      $selected_locker['code'] );
                    $rate->add_meta_data( 'tcgconnect_locker_code',             $selected_locker['code'] );
                    $rate->add_meta_data( 'tcgconnect_locker_name',             $selected_locker['name'] );
                    $rate->add_meta_data( 'tcgconnect_service_type',            $selected_locker['service_type'] );
                    $rate->add_meta_data( 'tcgconnect_currently_selected_locker', $selected_locker['code'] . ' - ' . $selected_locker['name'] );
                }
            }

            $new_rates[ $service_id ] = $rate;
        }

        // The fallback injection path is additive too. This path is used when the
        // registered TCG method did not already add its rates, but the matched zone
        // still has an enabled TCG instance. Preserve every rate WooCommerce and
        // other plugins calculated, then append the live TCG services.
        $combined_rates = is_array( $rates ) ? $rates : array();
        foreach ( $new_rates as $rate_id => $rate ) {
            $combined_rates[ $rate_id ] = $rate;
        }

        $outgoing_rates = ! empty( $new_rates ) ? $combined_rates : $rates;

        if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
            TCGConnect_Logger::log( 'TCG Shipping: Returning filtered rates', array(
                'priority'       => $current_priority,
                'outgoing_rates' => self::describe_rates( $outgoing_rates ),
            ), 'info' );
        }

        return $outgoing_rates;
    }

    /**
     * Whether the shipping zone matching this package has an enabled tcgconnect_shipping
     * method instance.
     *
     * WooCommerce only runs TCGConnect_Shipping_Method::calculate_shipping() for enabled
     * zone instances, but the woocommerce_package_rates filter fires for every
     * package regardless — so this check is what keeps filter_rates honouring the
     * merchant's zone configuration (disabled/removed method = no TCG rates).
     *
     * @param array $package WooCommerce shipping package.
     * @return bool
     */
    public static function is_tcg_enabled_for_package( $package ) {
        if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
            return false;
        }

        $zone = WC_Shipping_Zones::get_zone_matching_package( $package );
        if ( ! is_object( $zone ) || ! method_exists( $zone, 'get_shipping_methods' ) ) {
            return false;
        }

        // true = enabled instances only, so the zone-screen toggle is respected.
        foreach ( $zone->get_shipping_methods( true ) as $method ) {
            if ( isset( $method->id ) && 'tcgconnect_shipping' === $method->id ) {
                return true;
            }
        }

        return false;
    }

    // -------------------------------------------------------------------------
    // Shared helpers (also used by TCGConnect_Shipping_Method to avoid code duplication)
    // -------------------------------------------------------------------------

    /**
     * Build the shipping address array from the current WC customer/session data.
     *
     * @return array|null  null when address is incomplete (filter should not run).
     */
    public static function get_shipping_address() {
        $shipping = array();

        if ( function_exists( 'WC' ) && WC()->customer ) {
            $shipping = WC()->customer->get_shipping();
        }

        // Fallback to raw session data when the customer object doesn't have an address yet.
        if ( empty( $shipping ) && function_exists( 'WC' ) && WC()->session ) {
            $customer_data = WC()->session->get( 'customer' );
            if ( ! empty( $customer_data ) ) {
                $shipping = array(
                    'address_1' => $customer_data['shipping_address_1'] ?? '',
                    'address_2' => $customer_data['shipping_address_2'] ?? '',
                    'city'      => $customer_data['shipping_city']      ?? '',
                    'postcode'  => $customer_data['shipping_postcode']  ?? '',
                    'state'     => $customer_data['shipping_state']     ?? '',
                    'country'   => $customer_data['shipping_country']   ?? '',
                );
            }
        }

        if ( empty( $shipping['address_1'] ) || empty( $shipping['city'] ) ) {
            return null;
        }

        $country_name = self::resolve_country_name( $shipping['country'] ?? '' );

        return array(
            'company'        => '',
            'address_1'      => $shipping['address_1'] ?? '',
            'address_2'      => $shipping['address_2'] ?? '',
            'street_address' => $shipping['address_1'] ?? '',
            'city'           => $shipping['city']       ?? '',
            'postcode'       => $shipping['postcode']   ?? '',
            'state'          => $shipping['state']      ?? '',
            'country'        => $country_name,
            'entered_address' => implode( ', ', array_filter( array(
                $shipping['address_1'] ?? '',
                $shipping['address_2'] ?? '',
                $shipping['city']      ?? '',
                $shipping['postcode']  ?? '',
                $country_name,
            ) ) ),
        );
    }

    /**
     * Build the shipping address array from a WooCommerce package destination.
     *
     * @param array $package WooCommerce shipping package.
     * @return array|null
     */
    public static function get_shipping_address_from_package( $package ) {
        $dest = $package['destination'] ?? array();

        if ( empty( $dest['address_1'] ) || empty( $dest['city'] ) ) {
            return null;
        }

        $country_name = self::resolve_country_name( $dest['country'] ?? '' );

        return array(
            'company'        => '',
            'address_1'      => $dest['address_1'] ?? '',
            'address_2'      => $dest['address_2'] ?? '',
            'street_address' => $dest['address_1'] ?? '',
            'city'           => $dest['city']       ?? '',
            'postcode'       => $dest['postcode']   ?? '',
            'state'          => $dest['state']      ?? '',
            'country'        => $country_name,
            'entered_address' => implode( ', ', array_filter( array(
                $dest['address_1'] ?? '',
                $dest['address_2'] ?? '',
                $dest['city']      ?? '',
                $dest['postcode']  ?? '',
                $country_name,
            ) ) ),
        );
    }

    /**
     * Build the shipping address directly from the active checkout request payload.
     *
     * FunnelKit often refreshes checkout with the latest address still present only
     * in the posted AJAX data, before WC customer/package objects are fully synced.
     *
     * @return array|null
     */
    public static function get_shipping_address_from_request() {
        $posted = self::get_posted_checkout_fields();
        if ( empty( $posted ) ) {
            return null;
        }

        $ship_to_different = self::posted_field_is_truthy( $posted, array(
            'ship_to_different_address',
            'ship_to_different_address_bool',
        ) );

        $use_shipping = $ship_to_different || ! empty( $posted['shipping_address_1'] ) || ! empty( $posted['shipping_city'] );
        $prefix       = $use_shipping ? 'shipping_' : 'billing_';

        $address_1 = self::posted_field( $posted, array( $prefix . 'address_1', $prefix . 'address1' ) );
        $address_2 = self::posted_field( $posted, array( $prefix . 'address_2', $prefix . 'address2' ) );
        $city      = self::posted_field( $posted, array( $prefix . 'city' ) );
        $postcode  = self::posted_field( $posted, array( $prefix . 'postcode', $prefix . 'post_code' ) );
        $state     = self::posted_field( $posted, array( $prefix . 'state' ) );
        $country   = self::posted_field( $posted, array( $prefix . 'country' ) );

        if ( $address_1 === '' || $city === '' ) {
            return null;
        }

        $country_name = self::resolve_country_name( $country );

        return array(
            'company'         => '',
            'address_1'       => $address_1,
            'address_2'       => $address_2,
            'street_address'  => $address_1,
            'city'            => $city,
            'postcode'        => $postcode,
            'state'           => $state,
            'country'         => $country_name,
            'entered_address' => implode( ', ', array_filter( array(
                $address_1,
                $address_2,
                $city,
                $postcode,
                $country_name,
            ) ) ),
        );
    }

    /**
     * Build a parcel list from WC cart items.
     *
     * @return array
     */
    public static function get_parcels_from_cart() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            return array();
        }

        $parcels = array();

        try {
            foreach ( WC()->cart->get_cart() as $cart_item ) {
                if ( ! isset( $cart_item['data'] ) || ! is_object( $cart_item['data'] ) ) {
                    continue;
                }
                $parcels = array_merge( $parcels, self::parcels_from_product( $cart_item['data'], (int) ( $cart_item['quantity'] ?? 1 ) ) );
            }
        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG Shipping: Error building parcel list from cart – ' . $e->getMessage(), array(), 'error' );
            return array();
        }

        return $parcels;
    }

    /**
     * Build a parcel list from a WooCommerce package contents array.
     *
     * @param array $package
     * @return array
     */
    public static function get_parcels_from_package( $package ) {
        $contents = $package['contents'] ?? array();
        $parcels  = array();

        foreach ( $contents as $item ) {
            if ( ! isset( $item['data'] ) || ! is_object( $item['data'] ) ) {
                continue;
            }
            $parcels = array_merge( $parcels, self::parcels_from_product( $item['data'], (int) ( $item['quantity'] ?? 1 ) ) );
        }

        return $parcels;
    }

    /**
     * Return the cart item total, excluding shipping, from the active WC cart.
     *
     * @return float
     */
    public static function get_parcel_price_from_cart() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            return 0.0;
        }

        return self::normalise_parcel_price( WC()->cart->get_cart_contents_total() );
    }

    /**
     * Return the package item total, excluding shipping.
     *
     * @param array $package
     * @return float
     */
    public static function get_parcel_price_from_package( $package ) {
        if ( isset( $package['contents_cost'] ) && is_numeric( $package['contents_cost'] ) ) {
            return self::normalise_parcel_price( $package['contents_cost'] );
        }

        $total    = 0.0;
        $contents = $package['contents'] ?? array();

        foreach ( $contents as $item ) {
            if ( isset( $item['line_total'] ) && is_numeric( $item['line_total'] ) ) {
                $total += (float) $item['line_total'];
                continue;
            }

            if ( ! isset( $item['data'] ) || ! is_object( $item['data'] ) ) {
                continue;
            }

            $quantity = (int) ( $item['quantity'] ?? 1 );
            if ( method_exists( $item['data'], 'get_price' ) ) {
                $total += (float) $item['data']->get_price() * max( 1, $quantity );
            }
        }

        return self::normalise_parcel_price( $total );
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Format a parcel price as a numeric value for the API payload.
     *
     * @param mixed $price
     * @return float
     */
    private static function normalise_parcel_price( $price ) {
        $decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
        return round( max( 0, (float) $price ), $decimals );
    }

    /**
     * Convert a single WC_Product + quantity into one-or-more parcel entries.
     *
     * @param WC_Product $product
     * @param int        $quantity
     * @return array
     */
    private static function parcels_from_product( $product, $quantity ) {
        $length = floatval( $product->get_length()  ?: 10.0 );
        $width  = floatval( $product->get_width()   ?: 10.0 );
        $height = floatval( $product->get_height()  ?: 5.0 );
        $weight = floatval( $product->get_weight()  ?: 0.5 );

        $is_single_parcel = false;
        if ( method_exists( $product, 'get_meta' ) ) {
            $is_single_parcel = TCGConnect_Product_Fields::is_single_parcel( $product );
        }

        $parcel = array(
            'submitted_length_cm' => $length,
            'submitted_width_cm'  => $width,
            'submitted_height_cm' => $height,
            'submitted_weight_kg' => $weight,
            'parcel_description'  => 'Standard Package',
            'is_single_parcel'    => $is_single_parcel,
        );

        return array_fill( 0, max( 1, $quantity ), $parcel );
    }

    /**
     * Resolve the human-readable service name and canonical ID for a rate entry.
     *
     * Locker/Kiosk/Pickup Point specialisation is driven by the presence and
     * type of $rate_data['destination']. Rates without a destination keep the
     * API service-level ID and name as normal shipping methods.
     *
     * @param array $rate_data
     * @return array [ int $service_id, string $service_name ]
     */
    public static function resolve_service_identity( $rate_data ) {
        $service_level = ( ! empty( $rate_data['service_level'] ) && is_array( $rate_data['service_level'] ) ) ? $rate_data['service_level'] : array();
        $service_id   = $service_level['id']   ?? 0;
        $service_name = $service_level['name'] ?? '';

        if ( self::is_locker_rate( $rate_data ) ) {
            $service_type = self::resolve_rate_service_type( $rate_data );

            if ( $service_type === 'kiosk' ) {
                return array( 66, 'Deliver to Kiosk' );
            }
            if ( $service_type === 'pickup point' ) {
                return array( 67, 'Deliver to Pickup Point' );
            }
            return array( 35, 'Deliver to Locker' );
        }

        return array( (int) $service_id, (string) $service_name );
    }

    /**
     * Prefix customer-facing TCG rate names without duplicating existing branding.
     *
     * @param string $service_name Service name returned by the rate resolver.
     * @return string
     */
    public static function format_rate_label( $service_name ) {
        $service_name = trim( (string) $service_name );

        if ( preg_match( '/^TCG\b/i', $service_name ) ) {
            return 'TCG' . substr( $service_name, 3 );
        }

        return trim( 'TCG ' . $service_name );
    }

    /**
     * Resolve a canonical service type for a rate payload.
     *
     * A non-empty destination identifies a terminal-delivery rate. Rates
     * without a destination remain residential, regardless of is_locker,
     * service_type, or service-level naming.
     *
     * @param array $rate_data
     * @return string
     */
    public static function resolve_rate_service_type( $rate_data ) {
        if ( empty( $rate_data['destination'] ) || ! is_array( $rate_data['destination'] ) ) {
            return 'residential';
        }

        $destination = ( ! empty( $rate_data['destination'] ) && is_array( $rate_data['destination'] ) ) ? $rate_data['destination'] : array();

        foreach ( array( $destination['locker_type'] ?? '', $destination['type'] ?? '' ) as $destination_type ) {
            $destination_type = strtolower( preg_replace( '/\s+/', ' ', trim( str_replace( array( '_', '-' ), ' ', (string) $destination_type ) ) ) );

            if (
                in_array( $destination_type, array( 'pickup', 'point' ), true ) ||
                ( strpos( $destination_type, 'pickup' ) !== false && strpos( $destination_type, 'point' ) !== false )
            ) {
                return 'pickup point';
            }

            if ( strpos( $destination_type, 'kiosk' ) !== false ) {
                return 'kiosk';
            }

            if ( strpos( $destination_type, 'locker' ) !== false ) {
                return 'locker';
            }
        }

        $service_type = strtolower( preg_replace( '/\s+/', ' ', trim( str_replace( array( '_', '-' ), ' ', (string) ( $rate_data['service_type'] ?? '' ) ) ) ) );

        if (
            in_array( $service_type, array( 'pickup', 'point' ), true ) ||
            ( strpos( $service_type, 'pickup' ) !== false && strpos( $service_type, 'point' ) !== false )
        ) {
            return 'pickup point';
        }

        if ( strpos( $service_type, 'kiosk' ) !== false ) {
            return 'kiosk';
        }

        if ( strpos( $service_type, 'locker' ) !== false ) {
            return 'locker';
        }

        $service_level   = ( ! empty( $rate_data['service_level'] ) && is_array( $rate_data['service_level'] ) ) ? $rate_data['service_level'] : array();
        $name_based_type = self::get_delivery_location_service_type( $service_level['name'] ?? '' );

        if ( $name_based_type ) {
            return $name_based_type;
        }

        return 'locker';
    }

    /**
     * Determine whether a rate represents a locker-style destination.
     *
     * @param array $rate_data
     * @return bool
     */
    public static function is_locker_rate( $rate_data ) {
        return in_array( self::resolve_rate_service_type( $rate_data ), array( 'locker', 'kiosk', 'pickup point' ), true );
    }

    /**
     * Return true for any shipping method name containing a locker/kiosk/
     * pickup-point keyword, whether it's a TCG-generated rate or a
     * merchant-named flat-rate method.
     *
     * @param string $service_name
     * @return bool
     */
    public static function is_delivery_location_service_name( $service_name ) {
        return self::get_delivery_location_service_type( $service_name ) !== null;
    }

    /**
     * Resolve a shipping method name to a canonical fulfillment type by
     * keyword, matching TCG's own "Deliver to X" rates and any other
     * shipping method (e.g. a flat rate) whose title merely contains the
     * keyword. Checked in priority order kiosk > pickup point > locker.
     * "pickup point" must match the full two-word phrase — WooCommerce's
     * built-in "Local Pickup" method is unrelated and must NOT match on
     * "pickup" alone.
     *
     * @param string $service_name
     * @return string|null
     */
    public static function get_delivery_location_service_type( $service_name ) {
        $normalised = strtolower( preg_replace( '/\s+/', ' ', trim( (string) $service_name ) ) );

        if ( $normalised === '' ) {
            return null;
        }

        if ( strpos( $normalised, 'kiosk' ) !== false ) {
            return 'kiosk';
        }

        if ( strpos( $normalised, 'pickup point' ) !== false ) {
            return 'pickup point';
        }

        if ( strpos( $normalised, 'locker' ) !== false ) {
            return 'locker';
        }

        return null;
    }

    /**
     * Return the human-readable country name for a two-letter ISO country code.
     *
     * @param string $country_code
     * @return string
     */
    private static function resolve_country_name( $country_code ) {
        if ( empty( $country_code ) || ! function_exists( 'WC' ) || ! WC()->countries ) {
            return '';
        }
        $countries = WC()->countries->get_countries();
        return $countries[ $country_code ] ?? '';
    }

    /**
     * Read and normalise checkout fields from POST payloads used by WooCommerce and FunnelKit.
     *
     * @return array
     */
    private static function get_posted_checkout_fields() {
        $sources = array();

        foreach ( array( 'post_data', 'posted_data', 'wfacp_posted_data', 'data' ) as $key ) {
            if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw payload may be a JSON or urlencoded string; every field is sanitized after parsing in flatten_posted_checkout_array().
                $sources[] = wp_unslash( $_POST[ $key ] );
            }
        }

        if ( ! empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $sources[] = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        }

        foreach ( $sources as $source ) {
            $parsed = self::normalise_posted_checkout_source( $source );
            if ( ! empty( $parsed ) ) {
                return $parsed;
            }
        }

        return array();
    }

    /**
     * Convert one posted checkout source into a flat associative array.
     *
     * @param mixed $source
     * @return array
     */
    private static function normalise_posted_checkout_source( $source ) {
        if ( is_array( $source ) ) {
            return self::flatten_posted_checkout_array( $source );
        }

        if ( ! is_string( $source ) || trim( $source ) === '' ) {
            return array();
        }

        $decoded = json_decode( $source, true );
        if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
            return self::flatten_posted_checkout_array( $decoded );
        }

        $parsed = array();
        parse_str( $source, $parsed );
        if ( ! empty( $parsed ) && is_array( $parsed ) ) {
            return self::flatten_posted_checkout_array( $parsed );
        }

        return array();
    }

    /**
     * Flatten nested posted checkout arrays into top-level scalar keys.
     *
     * @param array $data
     * @return array
     */
    private static function flatten_posted_checkout_array( $data ) {
        $flat = array();

        foreach ( $data as $key => $value ) {
            if ( is_array( $value ) ) {
                foreach ( $value as $child_key => $child_value ) {
                    if ( ! is_array( $child_value ) ) {
                        $flat[ sanitize_key( $key . '_' . $child_key ) ] = is_scalar( $child_value ) ? sanitize_text_field( (string) $child_value ) : '';
                    }
                }
                continue;
            }

            if ( is_scalar( $value ) ) {
                $flat[ sanitize_key( (string) $key ) ] = sanitize_text_field( (string) $value );
            }
        }

        return $flat;
    }

    /**
     * Return the first non-empty posted field from a key list.
     *
     * @param array $posted
     * @param array $keys
     * @return string
     */
    private static function posted_field( $posted, $keys ) {
        foreach ( $keys as $key ) {
            $normalised_key = sanitize_key( $key );
            if ( isset( $posted[ $normalised_key ] ) ) {
                $value = is_string( $posted[ $normalised_key ] ) ? trim( $posted[ $normalised_key ] ) : '';
                if ( $value !== '' ) {
                    return $value;
                }
            }
        }

        return '';
    }

    /**
     * Determine whether a posted field should be treated as enabled/true.
     *
     * @param array $posted
     * @param array $keys
     * @return bool
     */
    private static function posted_field_is_truthy( $posted, $keys ) {
        $truthy = array( '1', 'true', 'yes', 'on' );

        foreach ( $keys as $key ) {
            $value = strtolower( self::posted_field( $posted, array( $key ) ) );
            if ( in_array( $value, $truthy, true ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the currently selected locker from the WC session (single read per call).
     *
     * @return array|null
     */
    private static function get_selected_locker() {
        if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            return null;
        }
        $locker = WC()->session->get( 'tcgconnect_selected_locker' );
        return ( is_array( $locker ) && ! empty( $locker['code'] ) ) ? $locker : null;
    }

    /**
     * Scan $rates and return only the entries that were produced by the TCG shipping method.
     *
     * @param WC_Shipping_Rate[] $rates
     * @return WC_Shipping_Rate[]
     */
    private static function extract_existing_tcg_rates( $rates ) {
        if ( empty( $rates ) || ! is_array( $rates ) ) {
            return array();
        }

        $tcgconnect_rates = array();
        foreach ( $rates as $rate_id => $rate ) {
            if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_method_id' ) ) {
                continue;
            }
            if ( $rate->get_method_id() === 'tcgconnect_shipping' ) {
                $tcgconnect_rates[ $rate_id ] = $rate;
                continue;
            }
            // Also capture rates created with 'tcgconnect_rate' meta (e.g. older method instances).
            if ( method_exists( $rate, 'get_meta_data' ) ) {
                foreach ( $rate->get_meta_data() as $meta_item ) {
                    if (
                        is_object( $meta_item ) &&
                        method_exists( $meta_item, 'get_data' )
                    ) {
                        $meta = $meta_item->get_data();
                        if ( ! empty( $meta['key'] ) && $meta['key'] === 'tcgconnect_rate' ) {
                            $tcgconnect_rates[ $rate_id ] = $rate;
                            break;
                        }
                    }
                }
            }
        }

        return $tcgconnect_rates;
    }

    /**
     * Return a compact description of the current rate set for debug logging.
     *
     * @param array $rates
     * @return array
     */
    private static function describe_rates( $rates ) {
        if ( empty( $rates ) || ! is_array( $rates ) ) {
            return array();
        }

        $summary = array();

        foreach ( $rates as $rate_id => $rate ) {
            if ( ! is_object( $rate ) ) {
                continue;
            }

            $summary[] = array(
                'rate_key'   => (string) $rate_id,
                'id'         => method_exists( $rate, 'get_id' ) ? $rate->get_id() : '',
                'method_id'  => method_exists( $rate, 'get_method_id' ) ? $rate->get_method_id() : '',
                'label'      => method_exists( $rate, 'get_label' ) ? $rate->get_label() : '',
                'cost'       => method_exists( $rate, 'get_cost' ) ? $rate->get_cost() : '',
            );
        }

        return $summary;
    }
}
