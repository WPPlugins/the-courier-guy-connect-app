<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Compatibility
 *
 * Handles WooCommerce version/feature compatibility declarations and detects
 * third-party plugins that may conflict with TCG shipping rate injection.
 *
 * CONFLICT DETECTION:
 *   Rather than hard-blocking conflicting plugins (which would break sites that
 *   rely on both), this class:
 *     1. Detects known-conflicting shipping plugins on is_compatible() and
 *        get_compatibility_issues() so the admin sees a warning.
 *     2. Provides a filter ('tcgconnect_conflicting_plugins') so site owners can suppress
 *        false-positive warnings or add their own entries.
 *
 *   Potential conflicts with ANY shipping-rate plugin are mitigated at the hook
 *   level: TCGConnect_Shipping::filter_rates() preserves the existing $rates collection
 *   and adds TCG rates to it. Local Pickup, Flat Rate, and third-party methods
 *   therefore remain visible whenever WooCommerce considers them available.
 *
 * DEBUG LOGGING:
 *   Verbose WooCommerce feature detection is only logged when TCGCONNECT_DEBUG is true.
 *   Enable debug mode in const.php or wp-config.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - All hooks are added on an explicit action (before_woocommerce_init / init)
 *     rather than in the class constructor, so they only fire after WooCommerce is
 *     fully loaded.
 *   - The HPOS compatibility declaration uses the canonical plugin entry-point path
 *     so it can never accidentally declare compatibility for a different plugin.
 */
class TCGConnect_Compatibility {

    /**
     * FunnelKit fires its own lifecycle actions while rendering and refreshing the
     * checkout. Persist that fact so WooCommerce conditionals can keep behaving
     * like a native checkout request.
     *
     * @var bool
     */
    private static $is_funnelkit_checkout_request = false;

    /**
     * Register hooks.  Called from TCGConnect_Rates_Plugin::includes().
     */
    public static function init() {
        add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
        add_action( 'init', array( __CLASS__, 'bootstrap_funnelkit_compatibility' ), 5 );
    }

    /**
     * Declare High-Performance Order Storage (HPOS / custom order tables) compatibility.
     */
    public static function declare_compatibility() {
        if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                plugin_basename( dirname( __DIR__ ) . '/the-courier-guy-connect-app.php' ),
                true
            );
        }
    }

    /**
     * Return true when the environment meets minimum requirements.
     *
     * @return bool
     */
    public static function is_compatible() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return false;
        }

        if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.0.0', '<' ) ) {
            return false;
        }

        if ( function_exists( 'wc_shipping_enabled' ) && ! wc_shipping_enabled() ) {
            return false;
        }

        return true;
    }

    /**
     * Detect whether FunnelKit Funnel Builder / Checkout is active.
     *
     * FunnelKit can render checkout forms on non-standard pages via shortcodes,
     * so TCG needs a positive way to identify that environment.
     *
     * @return bool
     */
    public static function is_funnelkit_builder_active() {
        static $active = null;

        if ( null !== $active ) {
            return $active;
        }

        $active = false;

        if ( defined( 'WFACP_VERSION' ) || defined( 'FKB_VERSION' ) ) {
            $active = true;
        }

        if ( ! $active && ( class_exists( 'WFACP_Core' ) || class_exists( 'WFACP_Common' ) ) ) {
            $active = true;
        }

        if ( ! $active && function_exists( 'is_plugin_active' ) ) {
            $plugin_files = array(
                'funnel-builder/funnel-builder.php',
                'funnel-builder-pro/funnel-builder-pro.php',
                'woofunnels-upstroke-one-click-upsell/woofunnels-upstroke-one-click-upsell.php',
            );

            foreach ( $plugin_files as $plugin_file ) {
                if ( is_plugin_active( $plugin_file ) ) {
                    $active = true;
                    break;
                }
            }
        }

        return $active;
    }

    /**
     * Detect whether the current frontend request is rendering a FunnelKit checkout.
     *
     * FunnelKit documentation confirms checkout forms can be embedded on custom
     * pages using shortcodes, so relying on is_checkout() alone is not sufficient.
     *
     * @return bool
     */
    public static function is_funnelkit_checkout_context() {
        if ( self::$is_funnelkit_checkout_request ) {
            return true;
        }

        if ( is_admin() || ! self::is_funnelkit_builder_active() ) {
            return false;
        }

        if ( self::request_looks_like_funnelkit_checkout() ) {
            return true;
        }

        if ( is_singular() ) {
            $post = get_queried_object();
            if ( $post instanceof WP_Post && is_string( $post->post_content ) && $post->post_content !== '' ) {
                if ( has_shortcode( $post->post_content, 'wfacp_forms' ) || has_shortcode( $post->post_content, 'wfacp_form' ) ) {
                    return true;
                }
            }
        }

        return (bool) apply_filters( 'tcgconnect_is_funnelkit_checkout_context', false );
    }

    /**
     * Install compatibility shims for FunnelKit checkout pages and AJAX refreshes.
     *
     * FunnelKit uses its own page loader and AJAX requests, so WooCommerce
     * conditionals such as is_checkout() can otherwise evaluate false even though
     * shipping methods are being recalculated for checkout.
     */
    public static function bootstrap_funnelkit_compatibility() {
        if ( ! self::is_funnelkit_builder_active() ) {
            return;
        }

        if ( self::request_looks_like_funnelkit_checkout() ) {
            self::$is_funnelkit_checkout_request = true;
        }

        add_action( 'wfacp_after_checkout_page_found', array( __CLASS__, 'mark_funnelkit_checkout_request' ) );
        add_action( 'wfacp_before_process_checkout_template_loader', array( __CLASS__, 'mark_funnelkit_checkout_request' ) );
        add_action( 'wfacp_checkout_page_found', array( __CLASS__, 'mark_funnelkit_checkout_request' ) );

        add_filter( 'woocommerce_is_checkout', array( __CLASS__, 'force_checkout_state_for_funnelkit' ), 20 );
        add_filter( 'option_woocommerce_checkout_page_id', array( __CLASS__, 'filter_checkout_page_id_for_funnelkit' ), 20 );
        add_filter( 'pre_option_woocommerce_checkout_page_id', array( __CLASS__, 'filter_checkout_page_id_for_funnelkit' ), 20 );
    }

    /**
     * Mark the current request as a FunnelKit checkout request.
     */
    public static function mark_funnelkit_checkout_request() {
        self::$is_funnelkit_checkout_request = true;
    }

    /**
     * Force WooCommerce checkout conditionals on FunnelKit checkout requests.
     *
     * @param bool $is_checkout
     * @return bool
     */
    public static function force_checkout_state_for_funnelkit( $is_checkout ) {
        if ( $is_checkout || ! self::is_funnelkit_builder_active() ) {
            return $is_checkout;
        }

        return self::request_looks_like_funnelkit_checkout() || self::$is_funnelkit_checkout_request;
    }

    /**
     * FunnelKit may render checkout on a non-native page. Returning the active page
     * ID keeps WooCommerce internals aligned with the page users are actually on.
     *
     * @param mixed $checkout_page_id
     * @return mixed
     */
    public static function filter_checkout_page_id_for_funnelkit( $checkout_page_id ) {
        if ( ! self::is_funnelkit_builder_active() ) {
            return $checkout_page_id;
        }

        if ( ! self::request_looks_like_funnelkit_checkout() && ! self::$is_funnelkit_checkout_request ) {
            return $checkout_page_id;
        }

        $page_id = self::detect_funnelkit_checkout_page_id();
        if ( $page_id > 0 ) {
            return $page_id;
        }

        return $checkout_page_id;
    }

    /**
     * Detect whether the current request is part of FunnelKit checkout rendering or
     * checkout refresh AJAX.
     *
     * @return bool
     */
    private static function request_looks_like_funnelkit_checkout() {
        if ( ! self::is_funnelkit_builder_active() ) {
            return false;
        }

        if ( isset( $_GET['wfacp_id'] ) || isset( $_GET['wfacp_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return true;
        }

        $request_keys = array(
            'wfacp_id',
            'wfacp_key',
            'wfacp_nonce',
            'action',
            'wc-ajax',
        );

        foreach ( $request_keys as $request_key ) {
            $value = '';
            if ( isset( $_REQUEST[ $request_key ] ) && is_string( $_REQUEST[ $request_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $value = sanitize_text_field( wp_unslash( $_REQUEST[ $request_key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            }
            if ( stripos( $value, 'wfacp' ) !== false ) {
                return true;
            }
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        if ( stripos( $request_uri, 'wfacp' ) !== false ) {
            return true;
        }

        $referer = wp_get_referer();
        if ( is_string( $referer ) && stripos( $referer, 'wfacp' ) !== false ) {
            return true;
        }

        return false;
    }

    /**
     * Resolve the current FunnelKit checkout page ID when available.
     *
     * @return int
     */
    private static function detect_funnelkit_checkout_page_id() {
        if ( function_exists( 'get_queried_object_id' ) ) {
            $page_id = absint( get_queried_object_id() );
            if ( $page_id > 0 ) {
                return $page_id;
            }
        }

        if ( class_exists( 'WFACP_Common' ) ) {
            if ( method_exists( 'WFACP_Common', 'get_page_id' ) ) {
                $page_id = absint( WFACP_Common::get_page_id() );
                if ( $page_id > 0 ) {
                    return $page_id;
                }
            }

            if ( method_exists( 'WFACP_Common', 'get_checkout_page_id' ) ) {
                $page_id = absint( WFACP_Common::get_checkout_page_id() );
                if ( $page_id > 0 ) {
                    return $page_id;
                }
            }
        }

        if ( isset( $_REQUEST['post_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $page_id = absint( wp_unslash( $_REQUEST['post_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( $page_id > 0 ) {
                return $page_id;
            }
        }

        return 0;
    }

    /**
     * Determine whether the legacy bare /api/v1/* aliases should remain enabled.
     *
     * These routes are left on by default for backwards compatibility, but they
     * are disabled automatically when FunnelKit is active to avoid route clashes
     * with other plugins that also use generic /api/v1 namespaces.
     *
     * @return bool
     */
    public static function should_enable_legacy_api_routes() {
        $default = ! self::is_funnelkit_builder_active();
        return (bool) apply_filters( 'tcgconnect_enable_legacy_api_routes', $default );
    }

    /**
     * Return a list of human-readable compatibility issues for admin display.
     *
     * @return string[]
     */
    public static function get_compatibility_issues() {
        $issues = array();

        if ( ! class_exists( 'WooCommerce' ) ) {
            $issues[] = 'WooCommerce is not installed or activated.';
        }

        if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.0.0', '<' ) ) {
            $issues[] = 'WooCommerce ' . WC_VERSION . ' is too old. Minimum required: 8.0.0.';
        }

        if ( function_exists( 'wc_shipping_enabled' ) && ! wc_shipping_enabled() ) {
            $issues[] = 'WooCommerce shipping is disabled.';
        }

        $conflicting = self::check_conflicting_plugins();

        if ( ! empty( $conflicting['shipping'] ) ) {
            $issues[] = 'Potentially conflicting shipping plugins detected: ' . implode( ', ', $conflicting['shipping'] ) . '. '
                . 'TCG rates may not display correctly alongside these plugins. '
                . 'Test checkout thoroughly and contact TCG support if you see duplicate or missing rates.';
        }

        if ( ! empty( $conflicting['security'] ) ) {
            $issues[] = 'Security/firewall plugins detected: ' . implode( ', ', $conflicting['security'] ) . '. '
                . 'If TCG order push or the bearer-token handshake silently stops working, check that plugin\'s REST API / firewall rules allow requests to /wp-json/tcgconnect/v1/*, /api/v1/*, and /tcg-api/v1/*.';
        }

        if ( ! empty( $conflicting['caching'] ) ) {
            $issues[] = 'Caching plugins detected: ' . implode( ', ', $conflicting['caching'] ) . '. '
                . 'Ensure this plugin\'s .htaccess rules are not being overwritten by cache/rewrite-rule regeneration; use "Recheck & Repair Routes" on the Diagnostics tab if inbound routes stop responding after a cache plugin update.';
        }

        if ( ! empty( $conflicting['rest_blocking'] ) ) {
            $issues[] = 'REST API restriction plugins detected: ' . implode( ', ', $conflicting['rest_blocking'] ) . '. '
                . 'Confirm /wp-json/tcgconnect/v1/* routes remain accessible; TCG automatically requests an exemption for its own routes, but some plugins block earlier in the request lifecycle.';
        }

        return $issues;
    }

    /**
     * Detect plugins known to interfere with TCG's checkout, connectivity, or
     * inbound-route reliability, grouped by conflict category.
     *
     * Each category's list can be extended via its own filter:
     *   add_filter( 'tcgconnect_conflicting_plugins',    function( $plugins ) { ... } ); // shipping
     *   add_filter( 'tcgconnect_security_plugins',       function( $plugins ) { ... } );
     *   add_filter( 'tcgconnect_caching_plugins',        function( $plugins ) { ... } );
     *   add_filter( 'tcgconnect_rest_blocking_plugins',  function( $plugins ) { ... } );
     * Each filter receives/returns an associative array of plugin_file => plugin_name.
     *
     * @return array{shipping?: string[], security?: string[], caching?: string[], rest_blocking?: string[]}
     *   Only non-empty categories are present in the returned array.
     */
    public static function check_conflicting_plugins() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            // is_plugin_active is only available on admin pages; skip quietly on frontend.
            return array();
        }

        /**
         * Shipping-rate plugins that typically add their own 'woocommerce_package_rates'
         * filters at various priorities and may override or remove TCG rates.
         */
        $shipping_plugins = apply_filters( 'tcgconnect_conflicting_plugins', array(
            'woocommerce-shipping-zones/woocommerce-shipping-zones.php' => 'WooCommerce Shipping Zones',
            'flexible-shipping/flexible-shipping.php'                   => 'Flexible Shipping',
            'woo-extra-flat-rate/woo-extra-flat-rate.php'               => 'Extra Flat Rate',
        ) );

        /**
         * Security/firewall plugins that may block inbound requests to TCG's
         * settings/order-update routes (rewrite rules, REST API, or raw firewall rules).
         */
        $security_plugins = apply_filters( 'tcgconnect_security_plugins', array(
            'wordfence/wordfence.php'                             => 'Wordfence Security',
            'sucuri-scanner/sucuri.php'                            => 'Sucuri Security',
            'better-wp-security/better-wp-security.php'           => 'iThemes / Solid Security',
            'all-in-one-wp-security-and-firewall/wp-security.php' => 'All In One WP Security',
            'wp-cerber/wp-cerber.php'                              => 'WP Cerber Security',
        ) );

        /**
         * Caching plugins that may regenerate .htaccess (silently wiping TCG's
         * inbound-route rewrite rules) or cache stale shipping-rate/checkout responses.
         */
        $caching_plugins = apply_filters( 'tcgconnect_caching_plugins', array(
            'wp-rocket/wp-rocket.php'             => 'WP Rocket',
            'w3-total-cache/w3-total-cache.php'   => 'W3 Total Cache',
            'wp-super-cache/wp-cache.php'          => 'WP Super Cache',
            'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
            'sg-cachepress/sg-cachepress.php'      => 'SG Optimizer',
        ) );

        /**
         * Plugins that can restrict/disable the WordPress REST API site-wide,
         * potentially blocking the /wp-json/tcgconnect/v1/* routes before they're reached.
         */
        $rest_blocking_plugins = apply_filters( 'tcgconnect_rest_blocking_plugins', array(
            'disable-rest-api/disable-rest-api.php'             => 'Disable REST API',
            'wp-rest-api-controller/wp-rest-api-controller.php' => 'WP REST API Controller',
        ) );

        $found = array();

        foreach ( $shipping_plugins as $plugin_file => $plugin_name ) {
            if ( is_plugin_active( $plugin_file ) ) {
                $found['shipping'][] = $plugin_name;
            }
        }
        foreach ( $security_plugins as $plugin_file => $plugin_name ) {
            if ( is_plugin_active( $plugin_file ) ) {
                $found['security'][] = $plugin_name;
            }
        }
        foreach ( $caching_plugins as $plugin_file => $plugin_name ) {
            if ( is_plugin_active( $plugin_file ) ) {
                $found['caching'][] = $plugin_name;
            }
        }
        foreach ( $rest_blocking_plugins as $plugin_file => $plugin_name ) {
            if ( is_plugin_active( $plugin_file ) ) {
                $found['rest_blocking'][] = $plugin_name;
            }
        }

        return $found;
    }
}
