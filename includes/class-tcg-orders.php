<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Orders
 *
 * Handles the full order lifecycle: sending new orders to the TCG API, syncing
 * admin-side updates/status changes, and receiving inbound order updates through
 * a custom API endpoint.
 *
 * PERFORMANCE:
 *   send_order_to_api() now uses a blocking request so the plugin can inspect
 *   and log the actual API response for order creation. This adds some latency
 *   to checkout, but gives deterministic logging and prevents orders from being
 *   marked as sent before TCG has accepted them.
 *
 *   sync_order_update_to_api() / sync_order_status_change_to_api() are triggered
 *   only from the admin order-edit screen, so they remain blocking (20 s timeout)
 *   to give the admin immediate feedback.
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - All option and order-meta keys are prefixed ('tcgconnect-', '_tcgconnect_').
 *   - $is_syncing prevents recursive hooks when order->save() is called inside
 *     sync_order_update_to_api().
 *   - The custom inbound endpoint (/api/v1/orders/update) is detected early and
 *     only hooked when the current request matches, keeping all other requests
 *     free of extra work.
 *   - register_fulfilled_status() guards post_type_exists('shop_order') to be
 *     safe in HPOS-only environments and registers the TCG fulfillment states
 *     that WooCommerce does not provide by default.
 *
 * DEBUG LOGGING:
 *   Verbose logs (payload dumps) are only emitted when TCGCONNECT_DEBUG is true.
 *   Error-level logs are always written.  Enable debug logging by adding to
 *   wp-config.php or const.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * TODO (future): Consider moving order creation into an async job/queue that can
 *   still inspect/log the remote response without blocking checkout.
 */
class TCGConnect_Orders {

    /** Prevents sync_order_update_to_api from triggering itself recursively. */
    private static $is_syncing = false;

    /** Per-request credential cache (avoids repeated get_option DB hits). */
    private static $credentials = null;

    /**
     * The administrator's acceptance of the plugin's data sharing terms, saved
     * when they tick the agreement on the TCG App screen (required before the
     * store can be connected). array( 'version', 'time', 'user_id' ).
     */
    const DATA_CONSENT_OPTION = 'tcgconnect_data_sharing_consent';

    /**
     * Custom order statuses (without the "wc-" prefix). WordPress and
     * WooCommerce store statuses in 20-character columns, so "wc-" plus a
     * plugin prefix and the name must fit in 20: hence "tcgconn-". TCG's API
     * keeps using the plain names "fulfilled" and "delivered"; see
     * map_status_from_tcg() / map_status_to_tcg().
     */
    const STATUS_FULFILLED = 'tcgconn-fulfilled';
    const STATUS_DELIVERED = 'tcgconn-delivered';

    /**
     * TCG status name => WooCommerce status slug for the two custom statuses.
     *
     * @return array<string, string>
     */
    public static function get_status_map() {
        return array(
            'fulfilled' => self::STATUS_FULFILLED,
            'delivered' => self::STATUS_DELIVERED,
        );
    }

    /** Map a status name received from TCG to the WooCommerce slug. */
    public static function map_status_from_tcg( $status ) {
        $map = self::get_status_map();
        return isset( $map[ $status ] ) ? $map[ $status ] : $status;
    }

    /** Map a WooCommerce status slug to the name TCG expects. */
    public static function map_status_to_tcg( $status ) {
        if ( 'processing' === $status ) {
            return 'unfulfilled';
        }
        $found = array_search( $status, self::get_status_map(), true );
        return false !== $found ? $found : $status;
    }

    /**
     * Version of the data sharing terms shown on the TCG App screen and in
     * readme.txt. Bump it when those terms change materially: a consent given
     * to an older version no longer counts and the administrator is asked again.
     */
    const DATA_TERMS_VERSION = '2';

    /**
     * Which orders are sent: 'only_tcg' (default: only orders whose customer
     * chose a TCG shipping rate) or 'all' (also orders with other delivery
     * methods, for stores that ship those with TCG too; an explicit opt-in).
     */
    const ORDER_SYNC_SCOPE_OPTION = 'tcgconnect_order_sync_scope';

    /**
     * Order meta written once TCG knows an order was deleted on the store —
     * either because the plugin called delete-store-order, or because TCG
     * itself asked for the delete through the inbound orders/delete route.
     */
    const DELETED_AT_API_META = '_tcgconnect_deleted_at_api';

    /**
     * Order IDs whose deletion was already handled in this request. Trashing
     * or deleting one order fires several of the hooks registered in init()
     * (HPOS and the legacy posts store fire different ones), and this keeps
     * that to a single delete-store-order call.
     *
     * @var array<int, bool>
     */
    private static $handled_deletions = array();

    /**
     * True while an inbound TCG delete request is moving an order to Trash,
     * so the deletion is not echoed back to TCG.
     */
    private static $is_inbound_delete = false;

    /**
     * Namespace applied to order meta this plugin writes on behalf of TCG,
     * including the pass-through 'custom_fields' bag on inbound order updates.
     */
    const ORDER_META_PREFIX = '_tcgconnect_';

    /**
     * Prefixed order-meta key => the unprefixed key it replaced.
     *
     * These five were written under bare names ('waybill', 'tracking_number',
     * …) by versions up to 3.0.0. Bare names like those are exactly what
     * collides with other shipping/tracking plugins on the same order, so new
     * writes go to the prefixed key. Orders created before the rename still
     * hold the old key, and there is no migration pass: get_order_meta() falls
     * back to the legacy name on read, which costs one extra lookup only when
     * the prefixed key is genuinely absent, and never rewrites historical
     * orders in bulk.
     *
     * @var array<string, string>
     */
    const ORDER_META_LEGACY_KEYS = array(
        '_tcgconnect_waybill'         => 'waybill',
        '_tcgconnect_label'           => 'label',
        '_tcgconnect_tracking_number' => 'tracking_number',
        '_tcgconnect_tracking_url'    => 'tracking_url',
        '_tcgconnect_tags'            => 'tags',
    );

    /**
     * Prefix for the meta this plugin writes on shipping rates and on the
     * order's shipping line (tcgconnect_service_id, tcgconnect_locker_code, …). No leading
     * underscore, so the values stay visible on the order screen as before.
     */
    const SHIPPING_ITEM_META_PREFIX = 'tcgconnect_';

    /**
     * Read TCG meta from a shipping rate or shipping line item.
     *
     * Versions up to 3.0.11 wrote these keys unprefixed ('service_code',
     * 'locker_code', …). New writes use SHIPPING_ITEM_META_PREFIX; older
     * orders are read through the bare key as a fallback, with no migration.
     *
     * @param object $item Shipping item or rate with get_meta().
     * @param string $key  Unprefixed key, e.g. 'service_code'.
     * @return mixed '' when absent.
     */
    public static function get_shipping_item_meta( $item, $key ) {
        if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
            return '';
        }
        $value = $item->get_meta( self::SHIPPING_ITEM_META_PREFIX . $key, true );
        if ( null !== $value && '' !== $value && false !== $value ) {
            return $value;
        }
        $legacy = $item->get_meta( $key, true );
        return null === $legacy ? '' : $legacy;
    }

    /**
     * Read one of this plugin's order meta values, falling back to the
     * unprefixed key an older version would have written.
     *
     * @param WC_Order|mixed $order
     * @param string         $key   Prefixed key, e.g. '_tcgconnect_waybill'.
     * @return string
     */
    public static function get_order_meta( $order, $key ) {
        if ( ! $order || ! method_exists( $order, 'get_meta' ) ) {
            return '';
        }

        $value = $order->get_meta( $key, true );
        if ( ! empty( $value ) ) {
            return (string) $value;
        }

        if ( isset( self::ORDER_META_LEGACY_KEYS[ $key ] ) ) {
            $legacy = $order->get_meta( self::ORDER_META_LEGACY_KEYS[ $key ], true );
            if ( ! empty( $legacy ) ) {
                return (string) $legacy;
            }
        }

        return '';
    }

    /**
     * Determine if current context is the admin order edit screen
     */
    private static function is_admin_order_edit_context() {
        if (!is_admin()) { return false; }
        if (wp_doing_ajax()) { return false; }

        $ref = wp_get_referer();
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';

        // Classic orders edit uses post.php?action=edit&post={id}
        $is_classic_edit = (
            (is_string($ref) && strpos($ref, 'post.php') !== false && strpos($ref, 'action=edit') !== false) ||
            (is_string($uri) && strpos($uri, 'post.php') !== false && strpos($uri, 'action=edit') !== false)
        );

        // HPOS orders screen uses wc-orders page
        $is_hpos_edit = (
            (is_string($ref) && strpos($ref, 'wc-orders') !== false) ||
            (is_string($uri) && strpos($uri, 'wc-orders') !== false)
        );

        // As a fallback, inspect current screen id if available
        if (!$is_classic_edit && !$is_hpos_edit && function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen) {
                $id = isset($screen->id) ? $screen->id : '';
                if (in_array($id, array('shop_order', 'woocommerce_page_wc-orders', 'post'), true)) {
                    return true;
                }
            }
        }

        return $is_classic_edit || $is_hpos_edit;
    }

    /**
     * Determine whether the order uses TCG shipping.
     *
     * Use the shipping method's provenance, not its label or generic service
     * metadata, which other shipping plugins or an earlier selection may set.
     */
    private static function order_uses_tcg_shipping($order) {
        if (!($order instanceof WC_Order)) {
            return false;
        }

        $shipping_methods = $order->get_shipping_methods();
        foreach ($shipping_methods as $shipping_method) {
            if (method_exists($shipping_method, 'get_method_id') && $shipping_method->get_method_id() === 'tcgconnect_shipping') {
                return true;
            }
            if (method_exists($shipping_method, 'get_meta') && $shipping_method->get_meta('tcgconnect_rate', true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Has an administrator accepted the current data sharing terms?
     */
    public static function has_data_sharing_consent() {
        $consent = get_option( self::DATA_CONSENT_OPTION, array() );
        return is_array( $consent )
            && ! empty( $consent['time'] )
            && isset( $consent['version'] )
            && (string) $consent['version'] === self::DATA_TERMS_VERSION;
    }

    /**
     * Record that the current administrator accepted the data sharing terms.
     */
    public static function record_data_sharing_consent() {
        update_option( self::DATA_CONSENT_OPTION, array(
            'version' => self::DATA_TERMS_VERSION,
            'time'    => gmdate( 'c' ),
            'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
        ), false );
    }

    /**
     * 'only_tcg' (default) or 'all'. Only an administrator's explicit choice
     * on the TCG App screen sets 'all'.
     */
    public static function get_order_sync_scope() {
        return 'all' === (string) get_option( self::ORDER_SYNC_SCOPE_OPTION, 'only_tcg' ) ? 'all' : 'only_tcg';
    }

    /**
     * Shipping method IDs where the customer collects the order themselves.
     * Those orders need no courier, so they are never sent to TCG, even with
     * "all orders that need delivery" chosen.
     */
    const COLLECTION_METHOD_IDS = array( 'local_pickup', 'pickup_location', 'local_pickup_plus' );

    /**
     * Does the order need to be delivered? False for orders with no shipping
     * line (virtual or downloadable products) and for orders collected by the
     * customer (Local Pickup).
     *
     * @param WC_Order $order
     */
    public static function order_needs_delivery( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_shipping_methods' ) ) {
            return false;
        }
        $methods = $order->get_shipping_methods();
        if ( empty( $methods ) ) {
            return false;
        }
        foreach ( $methods as $method ) {
            $method_id = method_exists( $method, 'get_method_id' ) ? (string) $method->get_method_id() : '';
            if ( ! in_array( $method_id, self::COLLECTION_METHOD_IDS, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Are orders that do NOT use a TCG shipping rate sent to TCG?
     *
     * Only when an administrator accepted the current data sharing terms AND
     * chose "All orders that need delivery" (off by default). Even then, orders
     * collected by the customer are never sent (see order_needs_delivery()).
     */
    public static function all_orders_sync_enabled() {
        return self::has_data_sharing_consent() && 'all' === self::get_order_sync_scope();
    }

    /**
     * May this order's data be shared with TCG at all?
     *
     * Yes when it uses a TCG shipping rate, when it has already been sent to
     * TCG, or when the administrator opted in to sending all orders. Used by
     * the outbound create call and by the inbound orders/get and
     * orders/export routes, so TCG never receives a non-TCG order unless the
     * store chose that.
     *
     * @param WC_Order|mixed $order
     */
    public static function order_may_be_shared_with_tcg( $order ) {
        if ( ! class_exists( 'WC_Order' ) || ! ( $order instanceof WC_Order ) ) {
            return false;
        }
        if ( $order->get_meta( 'tcgconnect_api_sent', true ) ) {
            return true;
        }
        if ( self::order_uses_tcg_shipping( $order ) ) {
            return true;
        }
        return self::all_orders_sync_enabled() && self::order_needs_delivery( $order );
    }

    /**
     * Read the same remote order settings used by Shopify. Missing settings
     * and lookup failures preserve the existing send behavior, as in Shopify.
     */
    private static function get_store_order_settings( $order_id, $creds ) {
        try {
            $response = wp_remote_post( rtrim( $creds['site_url'], '/' ) . '/api/v1/ecommerce-get-store-setting', array(
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $creds['bearer_token'],
                    'site-code'     => $creds['site_key'],
                ),
                'body' => wp_json_encode( array(
                    'fulfillment_details_id' => (string) $order_id,
                'settings'              => array( 'create_tcg_only_orders', 'shipping_exclusions', 'store_order_status_filter' ),
                ) ),
                'timeout'  => 10,
                'blocking' => true,
            ) );

            if ( is_wp_error( $response ) ) {
                throw new RuntimeException( 'Store setting request failed' );
            }
            $status = wp_remote_retrieve_response_code( $response );
            $raw    = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( $status < 200 || $status >= 300 || ! is_array( $raw ) ) {
                throw new RuntimeException( 'Invalid store setting response' );
            }

            // The API supports a settings map, nested rows, or top-level rows.
            $settings = isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : $raw;
            $values = array();
            foreach ( array( 'create_tcg_only_orders', 'shipping_exclusions', 'store_order_status_filter' ) as $key ) {
                $values[ $key ] = $settings[ $key ] ?? null;
                foreach ( $settings as $row ) {
                    if ( is_array( $row ) && ( $row['setting'] ?? '' ) === $key ) {
                        $values[ $key ] = $row['value'] ?? null;
                        break;
                    }
                }
            }

            $value = $values['create_tcg_only_orders'];
            $values['create_tcg_only_orders'] = true === $value || 1 === $value || ( is_string( $value ) && in_array( strtolower( trim( $value ) ), array( 'true', '1' ), true ) );
            $exclusions = $values['shipping_exclusions'];
            if ( is_string( $exclusions ) ) {
                $exclusions = json_decode( $exclusions );
            }
            $values['shipping_exclusions'] = array();
            if ( is_array( $exclusions ) && array_values( $exclusions ) === $exclusions ) {
                foreach ( $exclusions as $entry ) {
                    if ( is_string( $entry ) && trim( $entry ) !== '' ) {
                        $values['shipping_exclusions'][] = trim( $entry );
                    }
                }
            }
            $status_filter = $values['store_order_status_filter'];
            if ( is_string( $status_filter ) ) {
                $status_filter = json_decode( $status_filter, true );
            }
            $statuses = is_array( $status_filter ) ? ( $status_filter['wordpress_order_status'] ?? array() ) : array();
            $values['wordpress_order_status'] = array();
            if ( is_array( $statuses ) && array_values( $statuses ) === $statuses ) {
                foreach ( $statuses as $status ) {
                    if ( is_string( $status ) && trim( $status ) !== '' ) {
                        $values['wordpress_order_status'][] = strtolower( trim( $status ) );
                    }
                }
            }
            return $values;
        } catch ( Throwable $error ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Store settings unavailable; preserving existing order sync behavior', array(
                'order_id' => $order_id,
                'error'    => $error->getMessage(),
            ), 'warning' );
            return array( 'create_tcg_only_orders' => false, 'shipping_exclusions' => array(), 'wordpress_order_status' => array() );
        }
    }

    /** Match any selected shipping title using Shopify's case-insensitive substring rule. */
    private static function order_matches_shipping_exclusions( $order, $settings ) {
        foreach ( $order->get_shipping_methods() as $shipping_method ) {
            $title = (string) $shipping_method->get_method_title();
            foreach ( $settings['shipping_exclusions'] as $exclusion ) {
                if ( false !== stripos( $title, $exclusion ) ) {
                    TCGConnect_Logger::log_order_event( 'TCG Orders: Order sync skipped because the shipping method matches shipping_exclusions', array(
                        'order_id' => $order->get_id(),
                    ), 'info' );
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Initialize order hooks
     */
    public static function init() {
        add_action('woocommerce_new_order', array(__CLASS__, 'send_order_to_api_from_new_order_hook'), 10, 2);
        add_action('woocommerce_checkout_order_created', array(__CLASS__, 'send_order_to_api_from_checkout_order_created'), 30, 1);
        add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'send_order_to_api_from_checkout_order_processed'), 10, 3);
        // WooCommerce Blocks/Store API checkout does NOT fire woocommerce_checkout_order_created
        // or woocommerce_checkout_order_processed at all — it fires its own, separate action at
        // the equivalent point in its flow (order fully built incl. shipping, status just set to
        // 'pending', payment not yet attempted). Without this, any store using the block-based
        // checkout never had its orders pushed to TCG during checkout, regardless of status.
        add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'send_order_to_api_from_store_api'), 10, 1);
        // Sync updates to external API when order objects are saved or status changes
        add_action('woocommerce_after_order_object_save', array(__CLASS__, 'sync_order_update_to_api'), 20, 2);
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'sync_order_status_change_to_api'), 20, 4);
        // Safety-net: guarantee the order still reaches TCG even if the checkout-time
        // send attempts failed and the order later changes status outside of wp-admin
        // (e.g. an async payment-gateway webhook), where sync_order_status_change_to_api
        // above is deliberately a no-op.
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'ensure_order_sent_on_status_change'), 20, 4);
        // Tell TCG when an order is moved to Trash or permanently deleted.
        // HPOS fires the woocommerce_* hooks; the legacy posts store (and
        // trashing from the classic orders list) fires the core post hooks.
        // notify_order_deleted() de-duplicates, so one order makes one call.
        add_action('woocommerce_before_trash_order', array(__CLASS__, 'notify_order_deleted_from_wc_hook'), 10, 2);
        add_action('woocommerce_trash_order', array(__CLASS__, 'notify_order_deleted_from_wc_hook'), 10, 1);
        add_action('woocommerce_before_delete_order', array(__CLASS__, 'notify_order_deleted_from_wc_hook'), 10, 2);
        add_action('wp_trash_post', array(__CLASS__, 'notify_order_deleted_from_post_hook'), 10, 1);
        add_action('before_delete_post', array(__CLASS__, 'notify_order_deleted_from_post_hook'), 10, 1);

        // TCG's calls arrive through the WordPress REST API only (the
        // /tcg-api/v1/ and /api/v1/ addresses are rewritten to it by
        // TCGConnect_API::register_rewrite_rules()), so every security,
        // maintenance and access-control plugin hooked into WordPress or its
        // REST API applies to them as to any other request.
        add_action('rest_api_init', array(__CLASS__, 'register_rest_routes'));
        add_action('init', array(__CLASS__, 'register_fulfilled_status'));
        add_filter('wc_order_statuses', array(__CLASS__, 'add_fulfilled_status_to_list'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_admin_assets'));
        add_action('woocommerce_admin_order_actions_end', array(__CLASS__, 'render_order_actions_buttons'));
        add_action('woocommerce_admin_order_data_after_shipping_address', array(__CLASS__, 'render_tracking_number'));
        add_action('add_meta_boxes', array(__CLASS__, 'register_documents_meta_box'));
    }
    
    // -------------------------------------------------------------------------
    // Credential helper
    // -------------------------------------------------------------------------

    /**
     * Load and cache API credentials for the current request.
     *
     * @return array|null  null when any required credential is missing.
     */
    private static function get_credentials() {
        if ( self::$credentials !== null ) {
            return self::$credentials;
        }

        $site_url     = is_callable( array( 'TCGConnect_Admin', 'get_api_base_url' ) ) ? TCGConnect_Admin::get_api_base_url() : ( defined( 'TCGCONNECT_API_URL' ) ? TCGCONNECT_API_URL : 'https://api-tcg.co.za' );
        $site_key     = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_site_key() : (string) get_option( 'tcgconnect-site-key', '' );
        $bearer_token = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_bearer_token() : (string) get_option( 'tcgconnect-api-key', '' );

        if ( empty( $site_url ) || empty( $site_key ) || empty( $bearer_token ) ) {
            return null; // Do not cache – config may be added in the same request.
        }

        self::$credentials = compact( 'site_url', 'site_key', 'bearer_token' );
        return self::$credentials;
    }

    // -------------------------------------------------------------------------
    // Order creation
    // -------------------------------------------------------------------------

    /**
     * Send a new order to the TCG API.
     *
     * Reached via the small send_order_to_api_from_*() wrapper methods below,
     * one per hook, hooked to 'woocommerce_new_order', 'woocommerce_checkout_order_created',
     * and 'woocommerce_checkout_order_processed' for CLASSIC/shortcode checkout.
     * The wrappers exist only to label each entry point with a $source string
     * for diagnostics — they carry no other logic.
     *
     * IMPORTANT: none of those 3 hooks fire for WooCommerce Blocks/Store API
     * checkout — Blocks fires its own separate 'woocommerce_store_api_checkout_order_processed'
     * action instead, at the equivalent point in its own flow. That hook is
     * wired to send_order_to_api_from_store_api() below, which calls back into
     * this same method. Do not assume this method alone covers block-based
     * checkout; both entry points are required.
     *
     * @param int      $order_id    WooCommerce order ID.
     * @param mixed    $posted_data Posted checkout data (classic checkout only).
     * @param WC_Order|null $order  Order object when already available.
     * @param string   $source      Label identifying which hook/caller triggered this
     *                              attempt (e.g. 'woocommerce_checkout_order_processed',
     *                              'status_change:pending->processing', 'manual_resend').
     *                              Purely diagnostic — recorded in the Diagnostics log and
     *                              on the order so a duplicate-send race can be traced back
     *                              to the two callers that raced, not just "it happened".
     */
    public static function send_order_to_api( $order_id, $posted_data = null, $order = null, $source = 'unknown' ) {
        if ( ! $order ) {
            $order = wc_get_order( $order_id );
        }

        if ( ! $order ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order NOT sent – order could not be loaded', array(
                'order_id' => is_scalar( $order_id ) ? $order_id : 0,
            ), 'warning' );
            return;
        }

        // Some hooks pass the order object as the first argument – normalise to
        // a numeric ID so every log entry below is traceable.
        $order_id = $order->get_id();

        // Idempotency guard – don't re-send an order that was already dispatched.
        // (Deliberately not logged: the create hooks fire several times per
        // checkout, and this skip is the normal case after the first send.)
        if ( $order->get_meta( 'tcgconnect_api_sent', true ) ) {
            return;
        }

        // By default only orders whose customer chose a TCG shipping rate are
        // sent. Other orders only when the administrator accepted the terms and
        // chose "All orders that need delivery" (never Local Pickup), or when
        // they press "Send to TCG" on the order. Checked before any remote
        // call, so an order that is not sent causes no request at all. Not
        // logged outside debug mode: these hooks fire several times per order.
        $tcgconnect_may_send = 'manual_resend' === $source
            || self::order_uses_tcg_shipping( $order )
            || ( self::all_orders_sync_enabled() && self::order_needs_delivery( $order ) );
        if ( ! $tcgconnect_may_send ) {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Order not sent – it does not use TCG shipping and all-order sync is not enabled', array(
                    'order_id' => $order_id,
                    'source'   => $source,
                ), 'info' );
            }
            return;
        }

        // Defer orders that have no line items yet (e.g. woocommerce_new_order
        // firing for a Store API draft or an admin-created order before items
        // are attached). Sending now would push an empty dimensions array AND
        // set tcgconnect_api_sent, blocking the later send that has the real items.
        if ( count( $order->get_items() ) === 0 ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order send deferred – no line items on the order yet (a later checkout hook or status change will retry)', array(
                'order_id' => $order_id,
            ), 'info' );
            return;
        }

        // Atomic claim – multiple checkout hooks (and the status-change safety
        // net) can all call this method for the same order within milliseconds
        // of each other, sometimes handing us a different WC_Order PHP instance
        // for the same underlying order, or from two genuinely overlapping HTTP
        // requests (double form submission, a payment gateway retrying its
        // webhook, etc). The tcgconnect_api_sent meta check above is a plain
        // read-then-write and isn't safe against either: two calls can both pass
        // it before either has persisted the flag, so both send.
        //
        // NOTE: add_option() is NOT a safe atomic test-and-set for this — since
        // WP 6.4 its INSERT uses "ON DUPLICATE KEY UPDATE", so it can silently
        // succeed (upsert) for two callers racing at the DB level; the "does it
        // already exist" check happens earlier, via a plain cached read. That's
        // enough for two calls in the same PHP process (the case above), but not
        // for two separate PHP processes. try_acquire_send_claim() below goes
        // straight to $wpdb with INSERT IGNORE, which really is atomic against
        // wp_options' UNIQUE key on option_name.
        $claim_ttl = 30; // seconds – comfortably longer than the 15s HTTP timeout below.
        $claim_key = self::try_acquire_send_claim( $order_id, $claim_ttl );
        if ( ! $claim_key ) {
            // This IS the duplicate-send race, caught: $source is the trigger that
            // lost it. Whatever trigger actually wins is recorded in the success
            // log/order note below — compare the two across a few orders to see
            // which pair of hooks/requests is actually racing on this store.
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order send skipped – another in-flight request already claimed this order (duplicate-send attempt caught)', array(
                'order_id' => $order_id,
                'source'   => $source,
            ), 'warning' );
            return;
        }

        $creds = self::get_credentials();
        if ( ! $creds ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order NOT sent – plugin is not configured (missing site URL, site key or bearer token)', array(
                'order_id' => $order_id,
            ), 'warning' );
            $order->add_order_note( 'TCG: order was NOT sent to TCG – the plugin is missing its API configuration (site URL / site key / bearer token).' );
            self::release_send_claim( $claim_key );
            return;
        }

        $settings = self::get_store_order_settings( $order_id, $creds );
        if ( ! empty( $settings['wordpress_order_status'] ) && ! in_array( strtolower( $order->get_status() ), $settings['wordpress_order_status'], true ) ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order creation skipped because its status is not allowed by wordpress_order_status', array(
                'order_id' => $order_id,
                'wc_status' => $order->get_status(),
            ), 'info' );
            self::release_send_claim( $claim_key );
            return;
        }
        if ( self::order_matches_shipping_exclusions( $order, $settings ) ) {
            self::release_send_claim( $claim_key );
            return;
        }
        if ( $settings['create_tcg_only_orders'] && ! self::order_uses_tcg_shipping( $order ) ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order not created at TCG: create_tcg_only_orders is enabled and the selected shipping method is not from TCG', array(
                'order_id' => $order_id,
                'source'   => $source,
            ), 'info' );
            self::release_send_claim( $claim_key );
            return;
        }

        $order_data = self::format_order_data( $order );
        $url        = rtrim( $creds['site_url'], '/' ) . '/api/v1/orders';
        $headers    = array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $creds['bearer_token'],
            'site-code'     => $creds['site_key'],
        );
        $request_context = array(
            'url'     => $url,
            'headers' => $headers,
        );

        // Always ship the exact create payload to the TCG logging endpoint so
        // the TCG side can inspect what this store attempted to send.
        TCGConnect_Logger::log_order_event( 'TCG Orders: Dispatching order to API', array_merge( $request_context, array(
            'order_id' => $order_id,
            'source'   => $source,
            'payload'  => $order_data,
        ) ), 'info' );

        try {
            $response = wp_remote_post( $url, array(
                'body'     => wp_json_encode( $order_data ),
                'headers'  => $headers,
                'timeout'  => 15,
                'blocking' => true,
            ) );

            if ( is_wp_error( $response ) ) {
                TCGConnect_Logger::log( 'TCG Orders: Failed to dispatch order to API', array_merge( $request_context, array(
                    'order_id' => $order_id,
                    'source'   => $source,
                    'error'    => $response->get_error_message(),
                ) ), 'error' );
                $order->add_order_note( 'TCG: failed to send order to TCG – ' . $response->get_error_message() . ' (will retry on the next status change).' );
                self::release_send_claim( $claim_key );
                return;
            }

            $response_code = wp_remote_retrieve_response_code( $response );
            $response_body = wp_remote_retrieve_body( $response );

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Create order response received', array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                    'wc_status'     => $order->get_status(),
                    'sent_status'   => 'unfulfilled',
                ) ), 'info' );
            }

            if ( $response_code < 200 || $response_code >= 300 ) {
                $api_error = TCGConnect_Logger::extract_api_error_message( $response_body );
                TCGConnect_Logger::log( 'TCG Orders: Create order API error – HTTP ' . $response_code . ' – ' . $api_error, array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'source'        => $source,
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                    'wc_status'     => $order->get_status(),
                    'sent_status'   => 'unfulfilled',
                ) ), 'error' );
                $order->add_order_note( sprintf(
                    'TCG: failed to send order to TCG (HTTP %d) – %s (will retry on the next status change).',
                    $response_code,
                    substr( $api_error, 0, 200 )
                ) );
                self::release_send_claim( $claim_key );
                return;
            }

            $order->update_meta_data( 'tcgconnect_api_sent', true );
            $order->update_meta_data( 'tcgconnect_api_sent_date', current_time( 'mysql' ) );
            $order->update_meta_data( 'tcgconnect_api_sent_source', $source );
            $order->save();
            self::release_send_claim( $claim_key );

            // Source is recorded on the order note (not just the Diagnostics log)
            // so "which trigger actually wins" is visible right on the order,
            // even after the Diagnostics ring buffer has rolled past that entry.
            $order->add_order_note( sprintf( 'TCG: order sent to TCG successfully (HTTP %d, via %s).', $response_code, $source ) );
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order created at TCG successfully', array(
                'order_id'      => $order_id,
                'source'        => $source,
                'response_code' => $response_code,
                'wc_status'     => $order->get_status(),
            ), 'info' );

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Order dispatched successfully', array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $response_code,
                    'wc_status'     => $order->get_status(),
                    'sent_status'   => 'unfulfilled',
                ) ), 'info' );
            }

        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG Orders: Exception dispatching order – ' . $e->getMessage(), array_merge( $request_context, array(
                'order_id' => $order_id,
                'source'   => $source,
            ) ), 'error' );
            $order->add_order_note( 'TCG: failed to send order to TCG – unexpected error: ' . $e->getMessage() );
            self::release_send_claim( $claim_key );
        }
    }

    /**
     * Thin wrappers, one per hook, that exist only to label each entry point
     * for the 'source' diagnostic (see send_order_to_api()'s $source param) —
     * so a caught duplicate-send attempt in the Diagnostics log records which
     * two triggers actually raced, not just that a race happened.
     */

    public static function send_order_to_api_from_new_order_hook( $order_id, $order = null ) {
        // 'woocommerce_new_order' passes ($order_id, $order) — note $order
        // arrives in the 2nd position here, not the 3rd (posted_data).
        self::send_order_to_api( $order_id, null, $order, 'woocommerce_new_order' );
    }

    public static function send_order_to_api_from_checkout_order_created( $order ) {
        if ( ! ( $order instanceof WC_Order ) ) {
            return;
        }
        self::send_order_to_api( $order->get_id(), null, $order, 'woocommerce_checkout_order_created' );
    }

    public static function send_order_to_api_from_checkout_order_processed( $order_id, $posted_data, $order ) {
        self::send_order_to_api( $order_id, $posted_data, $order, 'woocommerce_checkout_order_processed' );
    }

    /**
     * Try to atomically claim the right to send this order, so that two
     * near-simultaneous calls for the same order (different hooks, different
     * WC_Order instances, or two genuinely overlapping HTTP requests) can't
     * both win. Talks to $wpdb directly rather than using add_option(), which
     * since WP 6.4 upserts via "ON DUPLICATE KEY UPDATE" and is therefore not
     * a safe test-and-set against two processes racing at the DB level.
     *
     * @param int $order_id
     * @param int $ttl  Seconds after which an unreleased claim is considered
     *                  abandoned (the process that made it crashed/timed out)
     *                  and can be taken over.
     * @return string|false  The claim's option_name on success, false if another
     *                        (non-stale) claim already holds it.
     */
    private static function try_acquire_send_claim( $order_id, $ttl ) {
        global $wpdb;

        $claim_key = 'tcgconnect_sending_order_' . $order_id;
        $now       = time();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This atomic INSERT is a synchronization primitive; caching or add_option() would allow duplicate sends under concurrent checkout hooks.
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $claim_key,
            (string) $now
        ) );

        if ( $inserted ) {
            return $claim_key;
        }

        // A claim already exists – only take it over if it's old enough that
        // its owner must have crashed or timed out before releasing it. The
        // WHERE clause makes this step atomic too: it only affects a row (and
        // therefore only returns true) if the stored timestamp is still stale
        // by the time MySQL evaluates it, so two callers racing to steal the
        // same stale claim can't both win.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This conditional UPDATE atomically transfers an expired claim; a cached read followed by an option write is race-prone.
        $stolen = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            (string) $now,
            $claim_key,
            $now - $ttl
        ) );

        return $stolen ? $claim_key : false;
    }

    /**
     * Release a claim acquired via try_acquire_send_claim().
     *
     * @param string $claim_key
     */
    private static function release_send_claim( $claim_key ) {
        delete_option( $claim_key );
    }

    /**
     * Callback for WooCommerce Blocks/Store API's own checkout-processed hook.
     *
     * 'woocommerce_store_api_checkout_order_processed' passes only the order
     * object (no separate order_id/posted_data args, unlike the classic-checkout
     * hooks) — it fires after the block-based checkout has fully built the order
     * (line items, shipping, addresses) and just set its status to 'pending',
     * before payment is attempted, which is the direct block-checkout equivalent
     * of 'woocommerce_checkout_order_processed'.
     *
     * @param WC_Order $order
     */
    public static function send_order_to_api_from_store_api( $order ) {
        if ( ! ( $order instanceof WC_Order ) ) {
            return;
        }

        self::send_order_to_api( $order->get_id(), null, $order, 'woocommerce_store_api_checkout_order_processed' );
    }

    /**
     * Format order data for the TCG API create/update payload.
     *
     * Mirrors webhooks.orders.create.tsx:
     *   - Each dimension entry carries `status: "unfulfilled"`, `sku`, and a JSON
     *     `description` string, matching the Shopify details array shape.
     *   - Phone falls back to "0000000000" when absent (same as the Shopify webhook).
     *   - `shipping_service_code` is included alongside `shipping_method`.
     *   - `type` follows the destination in the selected TCG service code.
     */
    private static function format_order_data($order) {
        $shipping_methods = $order->get_shipping_methods();
        $shipping_title   = '';
        $service_id       = null;
        $service_code     = null;
        $locker_destination = null;
        $locker_name      = null;
        $service_type     = $order->get_meta( '_tcgconnect_service_type', true ) ?: '';

        $shipping_method = reset( $shipping_methods );
        if ( $shipping_method ) {
            $service_id         = self::get_shipping_item_meta( $shipping_method, 'service_id' ) ?? null;
            $service_code       = self::get_shipping_item_meta( $shipping_method, 'service_code' ) ?? null;
            $locker_destination = self::get_shipping_item_meta( $shipping_method, 'locker_destination' ) ?? null;
            $locker_name        = self::get_shipping_item_meta( $shipping_method, 'locker_name' ) ?? null;
            if ( ! $service_type ) {
                $service_type = self::get_shipping_item_meta( $shipping_method, 'service_type' ) ?: '';
            }
            $shipping_title = $shipping_method->get_method_title();
        }

        $delivery_location_type = self::get_delivery_location_service_type( $shipping_title );

        // Fallbacks if shipping item meta is not yet populated.
        if ( $delivery_location_type && empty( $locker_destination ) ) {
            $locker_destination = $order->get_meta( '_tcgconnect_locker_code', true ) ?: null;
        }
        if ( $delivery_location_type && empty( $locker_name ) ) {
            $locker_name = $order->get_meta( '_tcgconnect_locker_name', true ) ?: null;
        }
        if ( $delivery_location_type ) {
            $service_type = $delivery_location_type;
        } elseif ( empty( $service_type ) ) {
            $service_type = $order->get_meta( '_tcgconnect_service_type', true ) ?: '';
        }
        if ( $delivery_location_type && ( empty( $locker_destination ) || empty( $service_type ) || empty( $locker_name ) ) && function_exists( 'WC' ) && WC()->session ) {
            $sel = WC()->session->get( 'tcgconnect_selected_locker' );
            if ( $sel && is_array( $sel ) ) {
                if ( empty( $locker_destination ) && ! empty( $sel['code'] ) ) {
                    $locker_destination = $sel['code'];
                }
                if ( empty( $service_type ) && ! empty( $sel['service_type'] ) ) {
                    $service_type = $sel['service_type'];
                }
                if ( empty( $locker_name ) && ! empty( $sel['name'] ) ) {
                    $locker_name = $sel['name'];
                }
            }
        }

        // Keep delivery-location metadata scoped to matching shipping methods.
        if ( ! $delivery_location_type ) {
            $locker_destination = null;
            $locker_name        = null;
        }
        $resolved_type = self::resolve_payload_service_type( $service_code );
        $shipping_service_name = self::resolve_delivery_service_name( $shipping_title, $delivery_location_type, $locker_name );

        // Build dimensions – each parcel gets sku, JSON description, and status.
        $dimensions = array();
        foreach ( $order->get_items() as $item ) {
            // Re-resolve the product via the item's variation/product IDs when
            // get_product() fails, so variations and re-saved products still
            // provide their real dimensions instead of the generic defaults.
            $product      = self::resolve_item_product( $item->get_product(), $item );
            $quantity     = (int) $item->get_quantity();
            $is_single    = false;

            if ( $product && method_exists( $product, 'get_meta' ) ) {
                $is_single = TCGConnect_Product_Fields::is_single_parcel( $product );
            }

            $sku_value = self::resolve_item_sku( $product, $item );
            $dims      = self::resolve_item_dimensions( $product );

            $dimension = array(
                'product_name'    => $product ? $product->get_name() : ( method_exists( $item, 'get_name' ) ? $item->get_name() : 'Product' ),
                'sku'             => $sku_value ?? '-',
                'length'          => $dims['length'],
                'width'           => $dims['width'],
                'height'          => $dims['height'],
                'weight'          => $dims['weight'],
                'is_single_parcel' => $is_single,
                'description'     => self::build_dimension_description( $product, $item ),
                'status'          => 'unfulfilled',
            );

            // Attach the product's warehouse location only when the merchant
            // filled in at least one of the two optional product fields.
            $location = self::build_dimension_location( $product, $item );
            if ( $location !== null ) {
                $dimension['location'] = $location;
            }

            $dimensions = array_merge( $dimensions, array_fill( 0, max( 1, $quantity ), $dimension ) );
        }

        // Phone: fall back to "0000000000" when neither shipping nor billing phone is set
        // (mirrors the explicit fallback in webhooks.orders.create.tsx).
        $phone = ! empty( $order->get_shipping_phone() )
            ? $order->get_shipping_phone()
            : $order->get_billing_phone();
        if ( empty( trim( (string) $phone ) ) ) {
            $phone = '0000000000';
        }

        $delivery_details = array(
            'shipping_name'    => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
            'shipping_address' => $order->get_address( 'shipping' ),
            'notes'            => $order->get_customer_note(),
            'phone'            => $phone,
            'email'            => $order->get_billing_email(),
            'type'             => $resolved_type,
        );
        // Keep phone consistent inside the nested shipping_address sub-object too.
        if ( empty( $delivery_details['shipping_address']['phone'] ) ) {
            $delivery_details['shipping_address']['phone'] = $phone;
        }

        $fulfillment_details = array(
            'id'                   => $order->get_id(),
            'status'               => 'unfulfilled',
            'platform'             => 'woocommerce',
            'type'                 => $resolved_type,
            'shipping_service_name' => $shipping_service_name,
            'shipping_method'      => $service_code ?: null,
            'shipping_service_code' => $service_code ?: null,  // null when there's no genuine TCG service (e.g. a flat-rate method matched by name)
            'shipping_method_id'   => $service_id ? (int) $service_id : null,
            'locker_destination'   => $locker_destination ? (string) $locker_destination : null,
            'dimensions'           => $dimensions,
            'total'                => array(
                'subtotal' => (string) $order->get_subtotal(),
                'shipping' => (string) $order->get_shipping_total(),
                'amount'   => (string) $order->get_total(),
                'currency' => $order->get_currency(),
            ),
            'created' => array( 'date' => $order->get_date_created()->format( 'c' ) ),
        );

        return array(
            'delivery_details'    => $delivery_details,
            'fulfillment_details' => $fulfillment_details,
        );
    }

    /**
     * Resolve a shipping method name to a canonical fulfillment type by
     * keyword (mirrors TCGConnect_Shipping::get_delivery_location_service_type();
     * this copy only runs if that class somehow isn't loaded yet).
     *
     * @param string $service_name
     * @return string|null
     */
    private static function get_delivery_location_service_type( $service_name ) {
        if ( class_exists( 'TCGConnect_Shipping' ) && method_exists( 'TCGConnect_Shipping', 'get_delivery_location_service_type' ) ) {
            return TCGConnect_Shipping::get_delivery_location_service_type( $service_name );
        }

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
     * Resolve fulfillment type from the destination in service_level.code,
     * saved as service_code on the selected WooCommerce shipping item.
     *
     * @param string|null $service_code
     * @return string
     */
    private static function resolve_payload_service_type( $service_code ) {
        if ( ! preg_match( '/^[DKPL]2([DKPL])/i', trim( (string) $service_code ), $route ) ) {
            return 'residential';
        }

        $destination_types = array(
            'D' => 'residential',
            'L' => 'locker',
            'P' => 'pickup point',
            'K' => 'kiosk',
        );
        return $destination_types[ strtoupper( $route[1] ) ];
    }

    /**
     * Build the TCG payload's shipping_service_name, enriching the generic
     * "Deliver to Locker"/"Deliver to Kiosk"/"Deliver to Pickup Point" title
     * with the specific location the customer picked (e.g. "Deliver to The
     * Marc Locker"). Falls back to the plain shipping title when the method
     * isn't a locker/kiosk/pickup-point delivery, or the location name isn't
     * known yet.
     *
     * @param string      $shipping_title
     * @param string|null $delivery_location_type 'locker' | 'kiosk' | 'pickup point' | null
     * @param string|null $locker_name
     * @return string
     */
    private static function resolve_delivery_service_name( $shipping_title, $delivery_location_type, $locker_name ) {
        if ( $delivery_location_type && ! empty( $locker_name ) ) {
            return 'Deliver to ' . $locker_name . ' ' . ucwords( $delivery_location_type );
        }
        return $shipping_title;
    }

    /**
     * Build a JSON encoded description payload for each dimension entry.
     *
     * @param WC_Product|null $product
     * @param WC_Order_Item_Product|null $item
     * @return string
     */
    private static function build_dimension_description($product, $item) {
        if (!$product && $item && function_exists('wc_get_product')) {
            $lookup_id = 0;
            if (method_exists($item, 'get_variation_id')) {
                $lookup_id = (int) $item->get_variation_id();
            }
            if (!$lookup_id && method_exists($item, 'get_product_id')) {
                $lookup_id = (int) $item->get_product_id();
            }
            if ($lookup_id > 0) {
                $product = wc_get_product($lookup_id);
            }
        }

        $details = array();

        $description_text = self::extract_product_description($product);
        if ($description_text === '' && $product instanceof WC_Product_Variation) {
            $parent_id = $product->get_parent_id();
            if ($parent_id && function_exists('wc_get_product')) {
                $parent = wc_get_product($parent_id);
                $description_text = self::extract_product_description($parent);
            }
        }

        if ($description_text === '' && $item && method_exists($item, 'get_name')) {
            $description_text = trim(wp_strip_all_tags($item->get_name()));
        }

        if ($description_text !== '') {
            $details['description'] = $description_text;
        }

        $attribute_aliases = self::collect_attribute_aliases($item, $product);

        if ($item && method_exists($item, 'get_variation_attributes')) {
            $variation_attributes = array_filter((array) $item->get_variation_attributes());
            self::append_attribute_collection($details, $variation_attributes, $product);
        }

        self::append_order_item_meta_attributes($details, $item, $product, $attribute_aliases);

        if ($product instanceof WC_Product_Variation && method_exists($product, 'get_attributes')) {
            $product_attributes = $product->get_attributes();
            self::append_attribute_collection($details, $product_attributes, $product);
        }

        if (empty($details)) {
            return '{}';
        }

        $encoded = wp_json_encode($details);
        if (false === $encoded) {
            $encoded = '{}';
        }

        return $encoded;
    }

    /**
     * Build the JSON encoded warehouse location string for a dimension entry.
     *
     * Reads the optional Warehouse Name / Warehouse Address product fields
     * (see TCGConnect_Product_Fields) and returns them as a JSON string, e.g.:
     *   {"location_name":"South Africa 1","address":"46 Tin Road, Randburg"}
     *
     * @param WC_Product|null $product
     * @param WC_Order_Item_Product|null $item  Used to resolve the product when it is missing.
     * @return string|null  null when the product has no warehouse fields set.
     */
    private static function build_dimension_location($product, $item = null) {
        if (!class_exists('TCGConnect_Product_Fields')) {
            return null;
        }

        $product  = self::resolve_item_product($product, $item);
        $location = TCGConnect_Product_Fields::get_warehouse_location($product);
        if ($location === null) {
            return null;
        }

        $encoded = wp_json_encode($location);
        return (false === $encoded) ? null : $encoded;
    }

    /**
     * Merge normalized attributes into the detail payload.
     *
     * @param array $details
     * @param array $attributes
     * @param WC_Product|null $product
     * @return void
     */
    private static function append_attribute_collection(&$details, $attributes, $product) {
        if (empty($attributes) || !is_array($attributes)) {
            return;
        }

        foreach ($attributes as $attribute_key => $attribute_value) {
            if (is_object($attribute_value)) {
                if (method_exists($attribute_value, 'get_name')) {
                    $attribute_key = 'attribute_' . $attribute_value->get_name();
                }
                if (method_exists($attribute_value, 'get_options')) {
                    $attribute_value = $attribute_value->get_options();
                } else {
                    continue;
                }
            }

            if (!self::is_attribute_meta_key($attribute_key)) {
                continue;
            }

            self::add_attribute_detail($details, $attribute_key, $attribute_value, $product);
        }
    }

    /**
     * Include variant attributes stored as order item meta data.
     *
     * @param array $details
     * @param WC_Order_Item_Product|null $item
     * @param WC_Product|null $product
     * @param array $attribute_aliases
     * @return void
     */
    private static function append_order_item_meta_attributes(&$details, $item, $product, $attribute_aliases = array()) {
        if (!$item || !method_exists($item, 'get_meta_data')) {
            return;
        }

        $meta_data = $item->get_meta_data();
        if (empty($meta_data)) {
            return;
        }

        foreach ($meta_data as $meta) {
            if (!is_object($meta) || empty($meta->key)) {
                continue;
            }
            $key = $meta->key;
            $is_attribute_key = self::is_attribute_meta_key($key);

            if (!$is_attribute_key && !empty($attribute_aliases)) {
                $normalized_meta_key = self::normalize_attribute_key($key);
                if ($normalized_meta_key && isset($attribute_aliases[$normalized_meta_key])) {
                    $is_attribute_key = true;
                }
            }

            if (!$is_attribute_key) {
                continue;
            }
            $value = $meta->value;
            if ($value === '' || $value === null) {
                continue;
            }

            self::add_attribute_detail($details, $key, $value, $product);
        }
    }

    /**
     * Normalize a single attribute entry and append it to the detail payload.
     *
     * @param array $details
     * @param string $raw_key
     * @param mixed $raw_value
     * @param WC_Product|null $product
     * @return void
     */
    private static function add_attribute_detail(&$details, $raw_key, $raw_value, $product) {
        if (is_array($raw_value)) {
            $flattened = array();
            foreach ($raw_value as $entry) {
                if (is_scalar($entry)) {
                    $flattened[] = (string) $entry;
                }
            }
            $raw_value = implode(', ', $flattened);
        }

        if (is_object($raw_value)) {
            return;
        }

        $value = (string) $raw_value;
        if ($value === '') {
            return;
        }

        $taxonomy = '';
        if (strpos($raw_key, 'attribute_') === 0) {
            $taxonomy = substr($raw_key, strlen('attribute_'));
        } elseif (strpos($raw_key, 'pa_') === 0) {
            $taxonomy = $raw_key;
        }

        $label = '';
        if (!empty($taxonomy) && function_exists('wc_attribute_label')) {
            $label = wc_attribute_label($taxonomy, $product);
        }

        if (empty($label)) {
            $label = str_replace(array('attribute_', 'pa_'), '', $raw_key);
        }

        if (empty($label)) {
            $label = $raw_key;
        }

        $normalized_key = self::normalize_attribute_key($label);
        if (empty($normalized_key)) {
            $normalized_key = self::normalize_attribute_key($raw_key);
        }

        if (!empty($taxonomy) && taxonomy_exists($taxonomy)) {
            $term = get_term_by('slug', $value, $taxonomy);
            if ($term && !is_wp_error($term)) {
                $value = $term->name;
            }
        }

        if (function_exists('wc_clean')) {
            $value = wc_clean($value);
        } elseif (function_exists('sanitize_text_field')) {
            $value = sanitize_text_field($value);
        }

        if ($value === '') {
            return;
        }

        if (!array_key_exists($normalized_key, $details)) {
            $details[$normalized_key] = $value;
        }
    }

    /**
     * Determine if a metadata key corresponds to a product attribute.
     *
     * @param string $key
     * @return bool
     */
    private static function is_attribute_meta_key($key) {
        if (!is_string($key) || $key === '') {
            return false;
        }

        return (strpos($key, 'attribute_') === 0 || strpos($key, 'pa_') === 0);
    }

    /**
     * Gather normalized attribute aliases for the given item/product context.
     *
     * @param WC_Order_Item_Product|null $item
     * @param WC_Product|null $product
     * @return array
     */
    private static function collect_attribute_aliases($item, $product) {
        $aliases = array();

        $add_alias = function($key) use (&$aliases) {
            $normalized = self::normalize_attribute_key($key);
            if ($normalized !== '') {
                $aliases[$normalized] = true;
            }
        };

        if ($item && method_exists($item, 'get_variation_attributes')) {
            foreach ((array) $item->get_variation_attributes() as $key => $value) {
                $add_alias($key);
                $trimmed = str_replace(array('attribute_', 'pa_'), '', $key);
                if ($trimmed !== $key) {
                    $add_alias($trimmed);
                }

                $taxonomy = $key;
                if (strpos($key, 'attribute_') === 0) {
                    $taxonomy = substr($key, strlen('attribute_'));
                }

                if (function_exists('wc_attribute_label')) {
                    $label = wc_attribute_label($taxonomy, $product);
                    if (!empty($label)) {
                        $add_alias($label);
                    }
                }
            }
        }

        if ($product && method_exists($product, 'get_attributes')) {
            foreach ((array) $product->get_attributes() as $key => $attribute) {
                if (is_object($attribute) && method_exists($attribute, 'get_name')) {
                    $name = $attribute->get_name();
                    $add_alias($name);
                    $add_alias('attribute_' . $name);
                    $trimmed = str_replace(array('attribute_', 'pa_'), '', $name);
                    if ($trimmed !== $name) {
                        $add_alias($trimmed);
                    }
                    if (function_exists('wc_attribute_label')) {
                        $label = wc_attribute_label($name, $product);
                        if (!empty($label)) {
                            $add_alias($label);
                        }
                    }
                } else {
                    $add_alias($key);
                }
            }
        }

        return $aliases;
    }

    /**
     * Normalize an attribute key/label into a slug-like identifier.
     *
     * @param string $key
     * @return string
     */
    private static function normalize_attribute_key($key) {
        if (!is_string($key)) {
            return '';
        }

        $key = strtolower(trim(wp_strip_all_tags($key)));
        $key = preg_replace('/[^a-z0-9]+/i', '_', $key);
        return trim($key, '_');
    }

    /**
     * Resolve a usable product object for an order item.
     *
     * Falls back to loading the variation (preferred) or parent product by ID
     * when the item no longer returns a product object directly.
     *
     * @param WC_Product|false|null $product  Result of $item->get_product().
     * @param WC_Order_Item_Product|null $item
     * @return WC_Product|null
     */
    private static function resolve_item_product($product, $item) {
        if ($product) {
            return $product;
        }

        if (!$item || !function_exists('wc_get_product')) {
            return null;
        }

        $lookup_id = 0;
        if (method_exists($item, 'get_variation_id')) {
            $lookup_id = (int) $item->get_variation_id();
        }
        if (!$lookup_id && method_exists($item, 'get_product_id')) {
            $lookup_id = (int) $item->get_product_id();
        }

        if ($lookup_id > 0) {
            $resolved = wc_get_product($lookup_id);
            if ($resolved) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Resolve the parcel dimensions + weight for a product, field by field.
     *
     * Each of length/width/height/weight is read independently: a set value is
     * used as-is, an empty one falls back to the parent product (variations),
     * and only then to the generic defaults (10 × 10 × 5 cm, 0.5 kg). This
     * avoids the all-or-nothing has_dimensions() gate that discarded a real
     * weight when no dimensions were set, and sent literal zeros for unset
     * fields when only some dimensions were set.
     *
     * @param WC_Product|null $product
     * @return array{length: float, width: float, height: float, weight: float}
     */
    private static function resolve_item_dimensions($product) {
        $values = array('length' => 0.0, 'width' => 0.0, 'height' => 0.0, 'weight' => 0.0);

        $read = function ($prod) use (&$values) {
            if (!$prod) {
                return;
            }
            foreach (array_keys($values) as $field) {
                if ($values[$field] > 0) {
                    continue;
                }
                $getter = 'get_' . $field;
                if (method_exists($prod, $getter)) {
                    $values[$field] = (float) $prod->$getter();
                }
            }
        };

        $read($product);

        // Variation fallback: inherit any still-missing field from the parent.
        if ($product && method_exists($product, 'get_parent_id') && min($values) <= 0) {
            $parent_id = (int) $product->get_parent_id();
            if ($parent_id > 0 && function_exists('wc_get_product')) {
                $read(wc_get_product($parent_id));
            }
        }

        if ($values['length'] <= 0) { $values['length'] = 10.0; }
        if ($values['width']  <= 0) { $values['width']  = 10.0; }
        if ($values['height'] <= 0) { $values['height'] = 5.0; }
        if ($values['weight'] <= 0) { $values['weight'] = 0.5; }

        return $values;
    }

    /**
     * Resolve a reliable SKU for the given product/item pair.
     *
     * @param WC_Product|null $product
     * @param WC_Order_Item_Product|null $item
     * @return string
     */
    private static function resolve_item_sku($product, $item) {
        if ($product && method_exists($product, 'get_sku')) {
            $sku = $product->get_sku();
            if (!empty($sku)) {
                return $sku;
            }
        }

        $variation_id = ($item && method_exists($item, 'get_variation_id')) ? (int) $item->get_variation_id() : 0;
        $product_id   = ($item && method_exists($item, 'get_product_id')) ? (int) $item->get_product_id() : 0;

        if ($variation_id > 0 && function_exists('wc_get_product')) {
            $variation_product = wc_get_product($variation_id);
            if ($variation_product && method_exists($variation_product, 'get_sku')) {
                $sku = $variation_product->get_sku();
                if (!empty($sku)) {
                    return $sku;
                }
            }
        }

        if ($product_id > 0 && function_exists('wc_get_product')) {
            $parent_product = wc_get_product($product_id);
            if ($parent_product && method_exists($parent_product, 'get_sku')) {
                $sku = $parent_product->get_sku();
                if (!empty($sku)) {
                    return $sku;
                }
            }
        }

        return '-';
    }

    /**
     * Extract short or full description text from a product.
     *
     * @param WC_Product|null $product
     * @return string
     */
    private static function extract_product_description($product) {
        if (!$product) {
            return '';
        }

        $description = '';
        if (method_exists($product, 'get_short_description')) {
            $description = trim(wp_strip_all_tags($product->get_short_description()));
        }
        if ($description === '' && method_exists($product, 'get_description')) {
            $description = trim(wp_strip_all_tags($product->get_description()));
        }

        return $description;
    }

    /**
     * Operational WooCommerce status tags that map directly to TCG order statuses.
     * Mirrors OPERATIONAL_TAG_STATUSES in webhooks.orders.updated.tsx.
     */
    private static $OPERATIONAL_TAG_STATUSES = array(
        'on-hold', 'on_hold',
        'in-progress', 'in_progress',
        'processing',
        'ready', 'ready-to-ship', 'ready_to_ship',
        'packed',
        'awaiting-collection', 'awaiting_collection',
    );

    /**
     * Resolve the single order-level status string to send to TCG.
     *
     * Priority: WC fulfillment/status → order meta tags → null.
     * Mirrors resolveOrderStatus() in webhooks.orders.updated.tsx.
     *
     * @param WC_Order $order
     * @param string[] $tag_list  Normalised (lowercase, trimmed) tag slugs.
     * @return string|null
     */
    private static function resolve_tcg_order_status( $order, array $tag_list ) {
        $wc_status = self::map_status_to_tcg( strtolower( $order->get_status() ) );

        // Map WC statuses that have a direct TCG equivalent.
        if ( in_array( $wc_status, array( 'fulfilled', 'completed' ), true ) ) {
            return 'fulfilled';
        }
        if ( $wc_status === 'cancelled' || $wc_status === 'refunded' ) {
            return 'cancelled';
        }
        if ( $wc_status === 'on-hold' ) {
            return 'on-hold';
        }
        // Check order meta tags for operational states (mirrors Shopify tag logic).
        foreach ( $tag_list as $tag ) {
            if ( in_array( $tag, self::$OPERATIONAL_TAG_STATUSES, true ) ) {
                return self::map_status_to_tcg( $tag );
            }
        }

        // Partial fulfillment.
        if ( $wc_status === 'partial' ) {
            return 'partial';
        }

        return $wc_status !== '' ? $wc_status : null;
    }

    /**
     * Derive the per-item fulfillment status for the TCG details array.
     *
     * Mirrors getLineItemFulfillmentStatus() in webhooks.orders.updated.tsx.
     *
     * @param WC_Order_Item_Product $item
     * @param WC_Order              $order
     * @param string[]              $tag_list
     * @return string
     */
    private static function resolve_item_fulfillment_status( $item, $order, array $tag_list ) {
        $wc_status = self::map_status_to_tcg( strtolower( $order->get_status() ) );

        if ( in_array( $wc_status, array( 'fulfilled', 'completed' ), true ) ) {
            return 'fulfilled';
        }
        if ( $wc_status === 'partial' ) {
            return 'partial';
        }

        // If a merchant operational tag is set, forward it.
        foreach ( $tag_list as $tag ) {
            if ( in_array( $tag, self::$OPERATIONAL_TAG_STATUSES, true ) ) {
                return self::map_status_to_tcg( $tag );
            }
        }

        return $wc_status !== '' ? $wc_status : 'unfulfilled';
    }

    /**
     * Build the tags list from order meta + WC order status tags.
     *
     * Returns an array of two items: [ $tag_list (array), $normalised_string (string) ].
     *
     * @param WC_Order $order
     * @return array{ 0: string[], 1: string }
     */
    private static function build_order_tags( $order ) {
        $raw = self::get_order_meta( $order, '_tcgconnect_tags' );
        $tag_list = array_values( array_unique( array_filter(
            array_map( 'strtolower', array_map( 'trim', explode( ',', $raw ) ) )
        ) ) );
        $normalised = implode( ',', array_map( 'trim', explode( ',', $raw ) ) );
        // Strip leading/trailing commas from empty segments.
        $normalised = trim( $normalised, ',' );
        return array( $tag_list, $normalised );
    }

    /**
     * Build payload for order update (PUT).
     *
     * Mirrors the payload assembled in webhooks.orders.updated.tsx:
     *   - shipping_address_* fields
     *   - details[] with per-item sku, description, status, location
     *   - tags (normalised comma-separated)
     *   - status (resolved order-level status, when available)
     *   - tracking[] array (when tracking meta exists)
     *   - fulfillment_details_type
     *
     * @param WC_Order $order
     * @return array
     */
    private static function build_order_update_payload( $order ) {
        // ── Address ───────────────────────────────────────────────────────────
        $phone = ! empty( $order->get_shipping_phone() )
            ? $order->get_shipping_phone()
            : $order->get_billing_phone();
        if ( empty( trim( (string) $phone ) ) ) {
            $phone = '0000000000';
        }

        // ── Shipping method / locker ──────────────────────────────────────────
        $shipping_methods   = $order->get_shipping_methods();
        $locker_destination = '';
        $service_type       = $order->get_meta( '_tcgconnect_service_type', true ) ?: '';
        $shipping_title     = '';
        $service_code       = '';

        if ( ! empty( $shipping_methods ) ) {
            $first = reset( $shipping_methods );
            if ( $first ) {
                $shipping_title = $first->get_method_title();
                $service_code = self::get_shipping_item_meta( $first, 'service_code' );
                if ( self::get_delivery_location_service_type( $shipping_title ) ) {
                    $locker_destination = self::get_shipping_item_meta( $first, 'locker_destination' ) ?: '';
                }
                if ( ! $service_type ) {
                    $service_type = self::get_shipping_item_meta( $first, 'service_type' ) ?: '';
                }
            }
        }
        $service_type = self::resolve_payload_service_type( $service_code );

        // ── Tags + order-level status ─────────────────────────────────────────
        list( $tag_list, $normalised_tags ) = self::build_order_tags( $order );
        $order_status = self::resolve_tcg_order_status( $order, $tag_list );

        // ── Per-item details ──────────────────────────────────────────────────
        $details = array();
        foreach ( $order->get_items() as $item ) {
            $product  = self::resolve_item_product( $item->get_product(), $item );
            $quantity = max( 1, (int) $item->get_quantity() );

            $is_single = false;
            if ( $product && method_exists( $product, 'get_meta' ) ) {
                $is_single = TCGConnect_Product_Fields::is_single_parcel( $product );
            }

            $sku         = self::resolve_item_sku( $product, $item );
            $item_status = self::resolve_item_fulfillment_status( $item, $order, $tag_list );
            $description = self::build_dimension_description( $product, $item );
            $dims        = self::resolve_item_dimensions( $product );

            $entry = array(
                'product_name'    => $product ? $product->get_name() : ( method_exists( $item, 'get_name' ) ? $item->get_name() : '' ),
                'length'          => $dims['length'],
                'width'           => $dims['width'],
                'height'          => $dims['height'],
                'weight'          => $dims['weight'],
                'is_single_parcel' => $is_single,
                'sku'             => $sku ?? '-',
                'description'     => $description,
                'status'          => $item_status,
                'location'        => self::build_dimension_location( $product, $item )
                    ?: wp_json_encode( array( 'location_name' => '', 'address' => '' ) ),
            );

            for ( $i = 0; $i < $quantity; $i++ ) {
                $details[] = $entry;
            }
        }

        // ── Tracking ─────────────────────────────────────────────────────────
        $tracking = array();
        $tracking_number = self::get_order_meta( $order, '_tcgconnect_tracking_number' );
        $tracking_url    = self::get_order_meta( $order, '_tcgconnect_tracking_url' );
        $waybill         = self::get_order_meta( $order, '_tcgconnect_waybill' );
        $resolved_tn     = $tracking_number ?: $waybill;
        if ( $resolved_tn ) {
            $tracking[] = array(
                'tracking_number' => $resolved_tn,
                'tracking_url'    => $tracking_url ?: $waybill ?: null,
            );
        }

        // ── Assemble final payload ────────────────────────────────────────────
        $payload = array(
            'shipping_address_first_name' => $order->get_shipping_first_name(),
            'shipping_address_last_name'  => $order->get_shipping_last_name(),
            'shipping_address_company'    => $order->get_shipping_company(),
            'shipping_address_address_1'  => $order->get_shipping_address_1(),
            'shipping_address_address_2'  => $order->get_shipping_address_2(),
            'shipping_address_city'       => $order->get_shipping_city(),
            'shipping_address_state'      => $order->get_shipping_state(),
            'shipping_address_postcode'   => $order->get_shipping_postcode(),
            'shipping_address_country'    => $order->get_shipping_country(),
            'phone'              => $phone,
            'email'              => $order->get_billing_email(),
            'notes'              => $order->get_customer_note(),
            'locker_destination' => $locker_destination ?: null,
            'details'            => $details,
            'tags'               => $normalised_tags,
            'fulfillment_details_type' => $service_type,
        );

        // Attach resolved status only when there is one to send.
        if ( $order_status !== null ) {
            $payload['status'] = $order_status;
        }

        // Attach tracking array only when tracking data is available.
        if ( ! empty( $tracking ) ) {
            $payload['tracking'] = $tracking;
        }

        return $payload;
    }

    /**
     * Sync order changes to the TCG API when an admin saves an order.
     *
     * Intentionally BLOCKING (admin context) so the admin sees any error feedback
     * immediately.  It will NOT run on frontend order saves.
     *
     * Mirrors the behaviour of webhooks.orders.updated.tsx:
     *   - Skips if a suppress-until timestamp stored in order meta is still in
     *     the future (set by api.v1.orders.update to prevent feedback loops).
     *   - Diffs the resolved status + tags against the last-synced values stored
     *     in `_tcgconnect_sync_meta` order meta and skips if nothing meaningful changed.
     *   - Persists `_tcgconnect_sync_meta` (status + tags + timestamp) after a successful
     *     sync so future calls can diff against it.
     *   - Calls the cancel endpoint when the order is cancelled.
     *
     * @param WC_Order $order
     * @param mixed    $data_store  Unused – present for WooCommerce hook compat.
     * @param bool     $force       Bypass the admin-edit-context gate for a
     *                              deliberate, manual, one-off trigger (e.g. the
     *                              "Resend to TCG" button, which runs via AJAX
     *                              and would otherwise be silently skipped by
     *                              is_admin_order_edit_context()'s wp_doing_ajax()
     *                              check). Does NOT bypass the suppress-window,
     *                              meaningful-change diff, or cancellation checks
     *                              below — those still apply unchanged.
     */
    public static function sync_order_update_to_api( $order, $data_store = null, $force = false ) {
        if ( self::$is_syncing ) { return; }
        if ( ! ( $order instanceof WC_Order ) ) { return; }
        if ( ! $force && ! self::is_admin_order_edit_context() ) { return; }

        $order_id = $order->get_id();
        if ( ! $order_id ) { return; }

        // A trashed order is reported through notify_order_deleted() instead;
        // never PUT 'trash' as an order status.
        if ( 'trash' === $order->get_status() ) { return; }

        // Updates and cancellations are only for orders TCG already has.
        if ( ! $order->get_meta( 'tcgconnect_api_sent', true ) ) { return; }

        $creds = self::get_credentials();
        if ( ! $creds ) { return; }

        // ── Suppress check (mirrors _suppress_orders_updated_until in Shopify) ──
        $suppress_until = (string) $order->get_meta( '_tcgconnect_suppress_update_until', true );
        if ( $suppress_until ) {
            $suppress_ts = strtotime( $suppress_until );
            if ( $suppress_ts && $suppress_ts > time() ) {
                if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                    TCGConnect_Logger::log( 'TCG Orders: Update suppressed until ' . $suppress_until, array( 'order_id' => $order_id ), 'info' );
                }
                return;
            }
        }

        $settings = self::get_store_order_settings( $order_id, $creds );
        if ( self::order_matches_shipping_exclusions( $order, $settings ) ) {
            return;
        }

        // ── Resolve current status + tags ─────────────────────────────────────
        list( $tag_list, $normalised_tags ) = self::build_order_tags( $order );
        $current_tags_sorted = implode( ',', array_unique( array_filter( $tag_list ) ) );
        sort( $tag_list );
        $current_tags_sorted = implode( ',', $tag_list );

        $order_status = self::resolve_tcg_order_status( $order, $tag_list );

        // ── Cancellation path ─────────────────────────────────────────────────
        $is_cancelled = in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true );
        if ( $is_cancelled ) {
            $already_cancelled = ( $order->get_meta( '_tcgconnect_cancelled_at_api', true ) === '1' );
            if ( ! $already_cancelled ) {
                self::cancel_order_at_api( $order, $creds );
            }
            return;
        }

        // ── Diff against last synced state (mirrors hasOrderStatusChange / hasTagChanges) ──
        $sync_meta_raw = $order->get_meta( '_tcgconnect_sync_meta', true );
        $sync_meta     = is_array( $sync_meta_raw ) ? $sync_meta_raw : array();

        $previous_status = strtolower( (string) ( $sync_meta['status'] ?? '' ) );
        $previous_tags   = isset( $sync_meta['tags'] ) ? (string) $sync_meta['tags'] : null;

        $has_status_change = ( $order_status !== null ) &&
            ( $order_status !== $previous_status || $current_tags_sorted !== (string) ( $sync_meta['tags_sorted'] ?? '' ) );
        $has_tag_change    = ( $previous_tags === null ) || ( $current_tags_sorted !== (string) ( $sync_meta['tags_sorted'] ?? '' ) );

        // Always sync when tracking data is present.
        $tracking_number = self::get_order_meta( $order, '_tcgconnect_tracking_number' ) ?: self::get_order_meta( $order, '_tcgconnect_waybill' );
        $has_tracking    = ! empty( $tracking_number );

        if ( ! $has_tracking && ! $has_status_change && ! $has_tag_change ) {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Update skipped (no meaningful changes)', array(
                    'order_id'          => $order_id,
                    'has_tracking'      => $has_tracking,
                    'has_status_change' => $has_status_change,
                    'has_tag_change'    => $has_tag_change,
                ), 'info' );
            }
            return;
        }

        // ── Build and send payload ────────────────────────────────────────────
        $url     = trailingslashit( $creds['site_url'] ) . 'api/v1/orders/' . $order_id;
        $headers = array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $creds['bearer_token'],
            'site-code'     => $creds['site_key'],
        );
        $request_context = array(
            'url'     => $url,
            'headers' => $headers,
        );

        $payload = self::build_order_update_payload( $order );

        // Always ship the exact update payload to the TCG logging endpoint so
        // the TCG side can inspect what this store attempted to send.
        TCGConnect_Logger::log_order_event( 'TCG Orders: Update payload', array_merge( $request_context, array(
            'order_id' => $order_id,
            'payload'  => $payload,
        ) ), 'info' );

        self::$is_syncing = true;
        try {
            $response = wp_remote_request( $url, array(
                'method'  => 'PUT',
                'body'    => wp_json_encode( $payload ),
                'headers' => $headers,
                'timeout' => 20,
            ) );

            if ( is_wp_error( $response ) ) {
                TCGConnect_Logger::log( 'TCG Orders: Update sync failed – ' . $response->get_error_message(), array_merge( $request_context, array(
                    'order_id' => $order_id,
                ) ), 'error' );
                return;
            }

            $code = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Update sync response received', array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $code,
                    'response_body' => $body,
                ) ), 'info' );
            }

            if ( ! is_string( $body ) || trim( $body ) === '' ) {
                TCGConnect_Logger::log( 'TCG Orders: Empty response body from update sync', array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $code,
                ) ), 'warning' );
            }

            if ( $code < 200 || $code >= 300 ) {
                TCGConnect_Logger::log( 'TCG Orders: Update sync error – HTTP ' . $code . ' – ' . TCGConnect_Logger::extract_api_error_message( $body ), array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $code,
                    'response_body' => $body,
                ) ), 'error' );
            } else {
                // Persist _sync_meta so subsequent saves can diff.
                $new_sync_meta = array(
                    'status'       => $order_status ?? $previous_status,
                    'tags'         => $normalised_tags,
                    'tags_sorted'  => $current_tags_sorted,
                    'updated_at'   => gmdate( 'c' ),
                );
                $order->update_meta_data( '_tcgconnect_sync_meta', $new_sync_meta );
                $order->save_meta_data();

                if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                    TCGConnect_Logger::log( 'TCG Orders: Update sync succeeded', array_merge( $request_context, array(
                        'order_id'      => $order_id,
                        'response_code' => $code,
                    ) ), 'info' );
                }
            }

        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG Orders: Exception during update sync – ' . $e->getMessage(), array_merge( $request_context, array(
                'order_id' => $order_id,
            ) ), 'error' );
        } finally {
            self::$is_syncing = false;
        }
    }

    /**
     * Send a cancellation request to the TCG API for a WooCommerce order.
     *
     * Mirrors the cancel path in webhooks.orders.updated.tsx
     * (client.cancelOrderShipment).
     *
     * @param WC_Order $order
     * @param array    $creds
     */
    private static function cancel_order_at_api( $order, $creds ) {
        $order_id = $order->get_id();
        $url      = trailingslashit( $creds['site_url'] ) . 'api/v1/orders/' . $order_id . '/cancel';
        $headers  = array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $creds['bearer_token'],
            'site-code'     => $creds['site_key'],
        );
        $request_context = array(
            'url'     => $url,
            'headers' => $headers,
        );
        $payload = array( 'order_id' => $order_id );

        if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
            TCGConnect_Logger::log( 'TCG Orders: Sending cancellation to API', array_merge( $request_context, array(
                'order_id' => $order_id,
                'payload'  => $payload,
            ) ), 'info' );
        }

        self::$is_syncing = true;
        try {
            $response = wp_remote_post( $url, array(
                'body'    => wp_json_encode( $payload ),
                'headers' => $headers,
                'timeout' => 20,
            ) );

            if ( is_wp_error( $response ) ) {
                TCGConnect_Logger::log( 'TCG Orders: Cancel request failed – ' . $response->get_error_message(), array_merge( $request_context, array(
                    'order_id' => $order_id,
                ) ), 'error' );
                return;
            }

            $code = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG Orders: Cancel response received', array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $code,
                    'response_body' => $body,
                ) ), 'info' );
            }

            if ( $code >= 200 && $code < 300 ) {
                $order->update_meta_data( '_tcgconnect_cancelled_at_api', '1' );
                $order->update_meta_data( '_tcgconnect_cancelled_at',     gmdate( 'c' ) );
                $order->save_meta_data();

                if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                    TCGConnect_Logger::log( 'TCG Orders: Cancel succeeded', array_merge( $request_context, array( 'order_id' => $order_id ) ), 'info' );
                }
            } else {
                TCGConnect_Logger::log( 'TCG Orders: Cancel API error – HTTP ' . $code . ' – ' . TCGConnect_Logger::extract_api_error_message( $body ), array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'response_code' => $code,
                    'response_body' => $body,
                ) ), 'error' );
            }
        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG Orders: Exception during cancel – ' . $e->getMessage(), array_merge( $request_context, array(
                'order_id' => $order_id,
            ) ), 'error' );
        } finally {
            self::$is_syncing = false;
        }
    }

    // -------------------------------------------------------------------------
    // Order deletion → TCG
    // -------------------------------------------------------------------------

    /**
     * Callback for woocommerce_before_trash_order, woocommerce_trash_order and
     * woocommerce_before_delete_order. Their arguments differ between
     * WooCommerce versions and data stores (an ID, an order, or both in either
     * order), so whichever argument is an order wins, otherwise the first
     * argument is treated as the order ID.
     *
     * @param int|WC_Order $first
     * @param mixed        $second
     */
    public static function notify_order_deleted_from_wc_hook( $first, $second = null ) {
        if ( ! class_exists( 'WC_Order' ) ) {
            return;
        }

        $order = null;
        if ( $first instanceof WC_Order ) {
            $order = $first;
        } elseif ( $second instanceof WC_Order ) {
            $order = $second;
        } elseif ( is_numeric( $first ) && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( (int) $first );
        }

        self::notify_order_deleted( $order, (string) current_filter() );
    }

    /**
     * Callback for the core wp_trash_post and before_delete_post actions,
     * which are what the legacy posts order store and the classic orders list
     * fire. Anything that is not a shop order is ignored.
     *
     * @param int $post_id
     */
    public static function notify_order_deleted_from_post_hook( $post_id ) {
        if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'wc_get_order' ) || ! function_exists( 'get_post_type' ) ) {
            return;
        }
        if ( 'shop_order' !== get_post_type( $post_id ) ) {
            return;
        }

        self::notify_order_deleted( wc_get_order( (int) $post_id ), (string) current_filter() );
    }

    /**
     * Tell TCG that an order was deleted on the store (moved to Trash or
     * permanently deleted), at most once per order.
     *
     * Skipped when:
     *  - the order was never sent to TCG ('tcgconnect_api_sent' not set), since TCG
     *    has nothing to delete;
     *  - TCG has already been told, or TCG itself requested the delete
     *    (DELETED_AT_API_META);
     *  - the delete is being performed by TCG's inbound orders/delete call
     *    in this very request.
     *
     * @param WC_Order|mixed $order
     * @param string         $source Hook that triggered the call, for diagnostics.
     */
    public static function notify_order_deleted( $order, $source = 'unknown' ) {
        if ( ! class_exists( 'WC_Order' ) || ! ( $order instanceof WC_Order ) ) {
            return;
        }

        $order_id = (int) $order->get_id();
        if ( $order_id <= 0 || isset( self::$handled_deletions[ $order_id ] ) ) {
            return;
        }
        self::$handled_deletions[ $order_id ] = true;

        if ( self::$is_inbound_delete ) {
            return;
        }
        if ( '' !== (string) $order->get_meta( self::DELETED_AT_API_META, true ) ) {
            return;
        }
        if ( ! $order->get_meta( 'tcgconnect_api_sent', true ) ) {
            return;
        }

        $creds = self::get_credentials();
        if ( ! $creds ) {
            TCGConnect_Logger::log_order_event( 'TCG Orders: Order deleted on the store but not reported to TCG – API credentials are missing', array(
                'order_id' => $order_id,
                'source'   => $source,
            ), 'warning' );
            return;
        }

        self::delete_order_at_api( $order, $creds, $source );
    }

    /**
     * POST {api}/api/v1/delete-store-order with the same order ID that the
     * create call sends as fulfillment_details.id.
     *
     * @param WC_Order $order
     * @param array    $creds  From get_credentials().
     * @param string   $source Hook that triggered the call, for diagnostics.
     * @return bool True when TCG accepted the delete.
     */
    private static function delete_order_at_api( $order, $creds, $source = 'unknown' ) {
        $order_id = (int) $order->get_id();
        $url      = trailingslashit( $creds['site_url'] ) . 'api/v1/delete-store-order';
        $payload  = array( 'order_id' => $order_id );
        $request_context = array(
            'url'     => $url,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer *****',
                'site-code'     => '*****',
            ),
            'payload' => $payload,
        );

        self::$is_syncing = true;
        try {
            $response = wp_remote_post( $url, array(
                'body'    => wp_json_encode( $payload ),
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $creds['bearer_token'],
                    'site-code'     => $creds['site_key'],
                ),
                'timeout' => 15,
            ) );

            if ( is_wp_error( $response ) ) {
                TCGConnect_Logger::log( 'TCG Orders: Delete order request failed – ' . $response->get_error_message(), array_merge( $request_context, array(
                    'order_id' => $order_id,
                    'source'   => $source,
                ) ), 'error' );
                return false;
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );

            if ( $code < 200 || $code >= 300 ) {
                TCGConnect_Logger::log( 'TCG Orders: Delete order API error – HTTP ' . $code . ' – ' . TCGConnect_Logger::extract_api_error_message( $body ), array_merge( $request_context, array(
                    'order_id'      => $order_id,
                    'source'        => $source,
                    'response_code' => $code,
                    'response_body' => $body,
                ) ), 'error' );
                return false;
            }

            // The order may be about to disappear (permanent delete); on a
            // trash this keeps a later permanent delete from calling TCG again.
            $order->update_meta_data( self::DELETED_AT_API_META, gmdate( 'c' ) );
            $order->save_meta_data();

            TCGConnect_Logger::log_order_event( 'TCG Orders: Order deletion sent to TCG (HTTP ' . $code . ', via ' . $source . ')', array(
                'order_id'      => $order_id,
                'source'        => $source,
                'response_code' => $code,
            ), 'info' );
            return true;
        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG Orders: Exception sending order deletion – ' . $e->getMessage(), array_merge( $request_context, array(
                'order_id' => $order_id,
                'source'   => $source,
            ) ), 'error' );
            return false;
        } finally {
            self::$is_syncing = false;
        }
    }

    /**
     * Ensure status-change events also trigger a sync in case the save hook does not fire.
     *
     * @param int      $order_id
     * @param string   $old_status
     * @param string   $new_status
     * @param WC_Order $order
     */
    public static function sync_order_status_change_to_api( $order_id, $old_status, $new_status, $order ) {
        if ( ! self::is_admin_order_edit_context() ) { return; }
        if ( ! ( $order instanceof WC_Order ) ) {
            $order = wc_get_order( $order_id );
        }
        if ( $order ) {
            self::sync_order_update_to_api( $order );
        }
    }

    /**
     * Safety-net: make sure an order that uses TCG shipping reaches TCG at
     * least once, no matter which status it is in or how it got there.
     *
     * The 3 checkout-time hooks (woocommerce_new_order / _checkout_order_created /
     * _checkout_order_processed) all fire in a single request while the order
     * is still in a pre-payment status (usually "pending") — if that attempt
     * fails for any reason, nothing else retries it automatically, because
     * sync_order_status_change_to_api() (above) only performs UPDATES and is
     * deliberately gated to is_admin_order_edit_context(). That gate means an
     * order that later reaches "processing" via something other than a real
     * wp-admin page load — e.g. an async payment-gateway webhook/IPN — never
     * triggers anything at all today, so a failed initial send is never
     * recovered unless an admin happens to open and re-save the order.
     *
     * This hook runs on every status transition, admin-triggered or not, and
     * simply calls the CREATE path again. send_order_to_api() is idempotent
     * (it bails immediately once 'tcgconnect_api_sent' is set, and again if
     * credentials aren't configured), so calling it here is always safe and
     * cheap — it only actually dispatches when the order genuinely hasn't
     * been sent yet, regardless of what status it is in when that happens.
     *
     * @param int      $order_id
     * @param string   $old_status
     * @param string   $new_status
     * @param WC_Order $order
     */
    public static function ensure_order_sent_on_status_change( $order_id, $old_status, $new_status, $order ) {
        // Don't newly create an order at TCG for something that's already a
        // dead end — format_order_data() has no concept of these statuses and
        // would otherwise report a cancelled/failed order as "unfulfilled".
        if ( in_array( $new_status, array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
            return;
        }

        if ( ! ( $order instanceof WC_Order ) ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order ) {
            return;
        }

        self::send_order_to_api( $order_id, null, $order, "status_change:{$old_status}->{$new_status}" );
    }

    /**
     * Register orders endpoints under the WordPress REST API.
     *
     * POST /wp-json/tcgconnect/v1/orders/update
     * POST /wp-json/tcgconnect/v1/orders/delete
     * POST /wp-json/tcgconnect/v1/orders/get
     * GET|POST /wp-json/tcgconnect/v1/orders/export
     */
    public static function register_rest_routes() {
        register_rest_route( 'tcgconnect/v1', '/orders/update', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'rest_handle_order_update' ),
            'permission_callback' => array( __CLASS__, 'rest_authorize_order_request' ),
        ) );

        register_rest_route( 'tcgconnect/v1', '/orders/delete', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'rest_handle_order_delete' ),
            'permission_callback' => array( __CLASS__, 'rest_authorize_order_delete' ),
        ) );

        register_rest_route( 'tcgconnect/v1', '/orders/get', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'rest_handle_order_get' ),
            'permission_callback' => array( __CLASS__, 'rest_authorize_order_request' ),
        ) );

        register_rest_route( 'tcgconnect/v1', '/orders/export', array(
            'methods'             => 'GET, POST',
            'callback'            => array( __CLASS__, 'rest_handle_order_export' ),
            'permission_callback' => array( __CLASS__, 'rest_authorize_order_request' ),
        ) );
    }

    /**
     * Authorize REST order requests with the TCG site key.
     *
     * @param WP_REST_Request $request REST request.
     * @return true|WP_Error
     */
    public static function rest_authorize_order_request( $request ) {
        $params = method_exists( $request, 'get_params' ) ? $request->get_params() : array();
        $json   = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : array();
        $params = is_array( $params ) ? $params : array();
        if ( is_array( $json ) ) {
            $params = array_merge( $params, $json );
        }

        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';

        return self::authorize_site_key_request(
            self::sanitize_request_data( $params ),
            $authorization,
            false
        );
    }

    /**
     * Authorize REST order deletion using a strict Bearer header only.
     *
     * @param WP_REST_Request $request REST request.
     * @return true|WP_Error
     */
    public static function rest_authorize_order_delete( $request ) {
        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';

        return self::authorize_site_key_request( array(), $authorization, true );
    }

    /**
     * Run a loopback self-test against the 3 order-update route variants.
     *
     * Delegates request execution + response interpretation to TCGConnect_API's shared
     * helpers (send_self_test_request() / interpret_self_test_response()) so
     * there is a single authoritative definition of "does this look like our
     * own response", shared by both classes' inbound routes.
     *
     * @return array[] List of { label, status, message, http_code }.
     */
    public static function run_route_self_test() {
        if ( ! class_exists( 'TCGConnect_API' ) ) {
            return array();
        }

        $legacy_enabled = class_exists( 'TCGConnect_Compatibility' ) ? TCGConnect_Compatibility::should_enable_legacy_api_routes() : true;

        $routes = array();

        if ( $legacy_enabled ) {
            $routes[] = array(
                'label' => 'Order update — legacy (/api/v1/orders/update)',
                'url'   => home_url( '/api/v1/orders/update' ),
            );
        } else {
            $routes[] = array(
                'label'   => 'Order update — legacy (/api/v1/orders/update)',
                'skipped' => 'Legacy /api/v1/orders/* route intentionally disabled (FunnelKit Funnel Builder detected).',
            );
        }

        $routes[] = array(
            'label' => 'Order update — preferred (/tcg-api/v1/orders/update)',
            'url'   => home_url( '/tcg-api/v1/orders/update' ),
        );
        $routes[] = array(
            'label' => 'Order update — REST (/wp-json/tcgconnect/v1/orders/update)',
            'url'   => rest_url( 'tcgconnect/v1/orders/update' ),
        );

        $results = array();
        foreach ( $routes as $route ) {
            if ( isset( $route['skipped'] ) ) {
                $results[] = array(
                    'label'     => $route['label'],
                    'status'    => 'skipped',
                    'message'   => $route['skipped'],
                    'http_code' => null,
                );
                continue;
            }

            $response  = TCGConnect_API::send_self_test_request( $route['url'] );
            $results[] = array_merge(
                array( 'label' => $route['label'] ),
                TCGConnect_API::interpret_self_test_response( $response )
            );
        }

        return $results;
    }

    /**
     * REST callback: POST /wp-json/tcgconnect/v1/orders/update
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function rest_handle_order_update( $request ) {
        $data   = $request->get_json_params();
        $data   = is_array( $data ) ? self::sanitize_request_data( $data ) : array();
        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';
        $result = self::update_order_custom( $data, $authorization );

        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response(
                array( 'error' => $result->get_error_message() ),
                $result->get_error_data()['status'] ?? 500
            );
        }

        return new WP_REST_Response( $result, 200 );
    }

    /**
     * REST callback: POST /wp-json/tcgconnect/v1/orders/delete
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function rest_handle_order_delete( $request ) {
        $data   = $request->get_json_params();
        $data   = is_array( $data ) ? self::sanitize_request_data( $data ) : array();
        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';
        $result = self::delete_order_custom( $data, $authorization );

        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response(
                array( 'error' => $result->get_error_message() ),
                $result->get_error_data()['status'] ?? 500
            );
        }

        return new WP_REST_Response( $result, 200 );
    }

    /**
     * REST callback: POST /wp-json/tcgconnect/v1/orders/get
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function rest_handle_order_get( $request ) {
        $payload = $request->get_json_params();
        $payload = is_array( $payload ) ? self::sanitize_request_data( $payload ) : array();
        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';
        $result  = self::handle_order_get_request( $payload, $authorization );

        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response(
                array( 'error' => $result->get_error_message() ),
                $result->get_error_data()['status'] ?? 500
            );
        }

        return new WP_REST_Response( $result, 200 );
    }

    /**
     * REST callback: GET|POST /wp-json/tcgconnect/v1/orders/export
     *
     * Streams a CSV response directly; exits after output.
     *
     * @param WP_REST_Request $request
     * @return void
     */
    public static function rest_handle_order_export( $request ) {
        // Query-string and body parameters, already parsed by the REST API.
        $params = method_exists( $request, 'get_params' ) ? $request->get_params() : array();
        $params = is_array( $params ) ? self::sanitize_request_data( $params ) : array();
        $authorization = method_exists( $request, 'get_header' )
            ? sanitize_text_field( (string) $request->get_header( 'authorization' ) )
            : '';
        self::handle_order_export_request( $params, $authorization );
        exit;
    }

    // =========================================================================
    // /api/v1/orders/get
    // =========================================================================

    /**
     * Retrieve a single WooCommerce order in the same shape as the Shopify
     * api.v1.orders.get endpoint (delivery_details + fulfillment_details).
     *
     * Request body (JSON):
     *   site_code  – Bearer token / site key for authentication (or Authorization header)
     *   order_id   – WooCommerce order ID (numeric)
     *
     * @return array|WP_Error
     */
    private static function handle_order_get_request( $payload = null, $authorization = '' ) {
        // Called from the REST API with the parsed JSON body.
        $payload = is_array( $payload ) ? $payload : array();

        // Authenticate via Authorization header (Bearer <site_code>) or body field.
        $site_code = self::resolve_site_code_from_request( $payload ?? array(), $authorization );
        if ( empty( $site_code ) ) {
            return new WP_Error( 'missing_site_code', 'site_code is required', array( 'status' => 400 ) );
        }

        // Only the key stored for the active environment is accepted.
        if ( ! class_exists( 'TCGConnect_Admin' ) || ! TCGConnect_Admin::is_valid_site_key( $site_code ) ) {
            return new WP_Error( 'invalid_site_code', 'Invalid site_code provided', array( 'status' => 401 ) );
        }

        $order_id = isset( $payload['order_id'] ) ? absint( $payload['order_id'] ) : 0;
        if ( ! $order_id ) {
            $order_id = isset( $payload['orderId'] ) ? absint( $payload['orderId'] ) : 0;
        }
        if ( ! $order_id ) {
            return new WP_Error( 'missing_order_id', 'order_id is required', array( 'status' => 400 ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', 'Order not found', array( 'status' => 404 ) );
        }

        if ( ! self::order_may_be_shared_with_tcg( $order ) ) {
            return new WP_Error( 'order_not_shared', 'This order does not use TCG shipping and the store has not enabled sharing all orders with TCG.', array( 'status' => 403 ) );
        }

        return self::format_order_get_response( $order );
    }

    /**
     * Format a WooCommerce order into the delivery_details + fulfillment_details
     * response shape used by the Shopify api.v1.orders.get endpoint.
     *
     * @param WC_Order $order
     * @return array
     */
    private static function format_order_get_response( $order ) {
        // --- shipping method metadata ---
        $shipping_methods  = $order->get_shipping_methods();
        $shipping_method   = ! empty( $shipping_methods ) ? reset( $shipping_methods ) : null;
        $service_id        = $shipping_method ? (int) self::get_shipping_item_meta( $shipping_method, 'service_id' ) : null;
        $service_code      = $shipping_method ? (string) self::get_shipping_item_meta( $shipping_method, 'service_code' ) : '';
        $locker_destination = $shipping_method ? (string) self::get_shipping_item_meta( $shipping_method, 'locker_destination' ) : '';
        $locker_name       = $shipping_method ? (string) self::get_shipping_item_meta( $shipping_method, 'locker_name' ) : '';
        $service_type      = $order->get_meta( '_tcgconnect_service_type', true ) ?: '';
        if ( ! $service_type && $shipping_method ) {
            $service_type = (string) self::get_shipping_item_meta( $shipping_method, 'service_type' );
        }
        $shipping_title = $shipping_method ? $shipping_method->get_method_title() : '';
        $delivery_location_type = self::get_delivery_location_service_type( $shipping_title );
        if ( $delivery_location_type ) {
            $service_type = $delivery_location_type;
        } else {
            $locker_destination = '';
            $locker_name        = '';
        }
        if ( $delivery_location_type && empty( $locker_destination ) ) {
            $locker_destination = (string) $order->get_meta( '_tcgconnect_locker_code', true );
        }
        if ( $delivery_location_type && empty( $locker_name ) ) {
            $locker_name = (string) $order->get_meta( '_tcgconnect_locker_name', true );
        }
        $resolved_type = self::resolve_payload_service_type( $service_code );
        $shipping_service_name = self::resolve_delivery_service_name( $shipping_title, $delivery_location_type, $locker_name );

        // --- fulfillments (tracking info) ---
        $fulfillments_out = array();
        $tracking_number  = self::get_order_meta( $order, '_tcgconnect_tracking_number' );
        $tracking_url     = self::get_order_meta( $order, '_tcgconnect_tracking_url' );
        $waybill          = self::get_order_meta( $order, '_tcgconnect_waybill' );
        if ( $tracking_number || $tracking_url || $waybill ) {
            $fulfillments_out[] = array(
                'id'              => 'primary',
                'status'          => $order->get_status(),
                'tracking_number' => $tracking_number ?: $waybill,
                'tracking_url'    => $tracking_url ?: $waybill,
            );
        }

        // --- line items / dimensions ---
        $dimensions = array();
        foreach ( $order->get_items() as $item ) {
            $product      = self::resolve_item_product( $item->get_product(), $item );
            $quantity     = (int) $item->get_quantity();
            $is_single    = false;
            if ( $product && method_exists( $product, 'get_meta' ) ) {
                $is_single = TCGConnect_Product_Fields::is_single_parcel( $product );
            }

            $dims   = self::resolve_item_dimensions( $product );
            $length = $dims['length'];
            $width  = $dims['width'];
            $height = $dims['height'];
            $weight = $dims['weight'];
            $sku    = self::resolve_item_sku( $product, $item );
            $name   = $product ? $product->get_name() : ( method_exists( $item, 'get_name' ) ? $item->get_name() : '' );

            $dimension = array(
                'length'          => round( $length, 2 ),
                'width'           => round( $width,  2 ),
                'height'          => round( $height, 2 ),
                'weight'          => round( $weight, 2 ),
                'description'     => wp_json_encode( array( 'product_name' => $name, 'sku' => $sku ?? '-' ) ),
                'is_single_parcel' => $is_single,
                'location'        => self::build_dimension_location( $product, $item )
                    ?: wp_json_encode( array( 'location_name' => '', 'address' => '' ) ),
            );

            for ( $i = 0; $i < max( 1, $quantity ); $i++ ) {
                $dimensions[] = $dimension;
            }
        }

        // --- delivery details ---
        $phone = $order->get_shipping_phone() ?: $order->get_billing_phone();

        $delivery_details = array(
            'shipping_name'    => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
            'shipping_address' => array(
                'first_name' => $order->get_shipping_first_name(),
                'last_name'  => $order->get_shipping_last_name(),
                'company'    => $order->get_shipping_company(),
                'address1'   => $order->get_shipping_address_1(),
                'address2'   => $order->get_shipping_address_2(),
                'city'       => $order->get_shipping_city(),
                'province'   => $order->get_shipping_state(),
                'country'    => $order->get_shipping_country(),
                'zip'        => $order->get_shipping_postcode(),
                'phone'      => $phone,
            ),
            'notes'  => $order->get_customer_note(),
            'phone'  => $phone,
            'email'  => $order->get_billing_email(),
            'type'   => $resolved_type,
        );

        // --- fulfillment details ---
        $fulfillment_details = array(
            'id'                   => $order->get_id(),
            'status'               => $order->get_status(),
            'platform'             => 'woocommerce',
            'type'                 => $resolved_type,
            'shipping_service_name' => $shipping_service_name,
            'shipping_method'      => $service_code ?: null,
            'shipping_method_id'   => $service_id ?: null,
            'locker_destination'   => $locker_destination ?: null,
            'fulfillments'         => $fulfillments_out,
            'dimensions'           => $dimensions,
            'total'                => array(
                'subtotal' => number_format( (float) $order->get_subtotal(), 2, '.', '' ),
                'shipping' => number_format( (float) $order->get_shipping_total(), 2, '.', '' ),
                'amount'   => number_format( (float) $order->get_total(), 2, '.', '' ),
                'currency' => $order->get_currency(),
            ),
        );

        return array(
            'delivery_details'    => $delivery_details,
            'fulfillment_details' => $fulfillment_details,
        );
    }

    // =========================================================================
    // /api/v1/orders/export
    // =========================================================================

    /**
     * Stream a CSV export of WooCommerce orders matching optional filter params.
     *
     * Mirrors the Shopify api.v1.orders.export endpoint.
     *
     * Query / body params (all optional):
     *   site_code          – authentication (or Authorization header)
     *   limit / max_orders – max rows (default 500, hard cap 5000)
     *   status             – WC order status slug(s), comma-separated
     *   email              – filter by billing email
     *   created_from / created_at_min  – ISO date lower bound (order created)
     *   created_to   / created_at_max  – ISO date upper bound
     *
     * Streams CSV directly to the response; large result sets are paged
     * internally using WC order queries so memory stays bounded.
     */
    private static function handle_order_export_request( $body_override = null, $authorization = '' ) {
        // Parse params from query string (GET) or JSON body (POST).
        $params = self::parse_export_params( $body_override );

        // Authenticate.
        $site_code = self::resolve_site_code_from_request( $params, $authorization );
        if ( empty( $site_code ) ) {
            self::send_api_response( array( 'error' => 'site_code is required' ), 400 );
            return;
        }
        // Only the key stored for the active environment is accepted.
        if ( ! class_exists( 'TCGConnect_Admin' ) || ! TCGConnect_Admin::is_valid_site_key( $site_code ) ) {
            self::send_api_response( array( 'error' => 'Invalid site_code provided' ), 401 );
            return;
        }

        // Limits.
        $max_export = 5000;
        $page_size  = 100;
        $raw_limit  = isset( $params['limit'] ) ? (int) $params['limit']
                    : ( isset( $params['max_orders'] ) ? (int) $params['max_orders'] : 500 );
        $export_limit = max( 1, min( $max_export, $raw_limit ) );

        // Build WC query args.
        $query_args = array(
            'limit'   => $page_size,
            'orderby' => 'date',
            'order'   => 'DESC',
            'return'  => 'objects',
        );

        // Status filter.
        if ( ! empty( $params['status'] ) ) {
            $statuses = array_filter( array_map( 'trim', explode( ',', (string) $params['status'] ) ) );
            if ( ! empty( $statuses ) ) {
                $query_args['status'] = $statuses;
            }
        }

        // Email filter.
        if ( ! empty( $params['email'] ) ) {
            $query_args['billing_email'] = sanitize_email( (string) $params['email'] );
        }

        // Date filters.
        $created_from = self::normalise_export_date(
            $params['created_from'] ?? $params['created_at_min'] ?? null
        );
        $created_to = self::normalise_export_date(
            $params['created_to'] ?? $params['created_at_max'] ?? null
        );
        if ( $created_from ) {
            $query_args['date_created'] = '>=' . $created_from;
        }
        if ( $created_to ) {
            // Append upper bound; WC supports date_created as a range string like "2024-01-01...2024-12-31"
            if ( isset( $query_args['date_created'] ) ) {
                $query_args['date_created'] = ltrim( $query_args['date_created'], '>=' ) . '...' . $created_to;
            } else {
                $query_args['date_created'] = '<=' . $created_to;
            }
        }

        // CSV headers row.
        $csv_headers = array(
            'Order ID', 'Order Number', 'Status', 'Created At', 'Email', 'Phone',
            'Billing Name', 'Billing Street', 'Billing City', 'Billing State', 'Billing Postcode', 'Billing Country',
            'Shipping Name', 'Shipping Street', 'Shipping Address 1', 'Shipping Address 2',
            'Shipping City', 'Shipping State', 'Shipping Postcode', 'Shipping Country',
            'Subtotal', 'Shipping Total', 'Total', 'Currency',
            'Payment Method', 'Shipping Method', 'Lineitem quantity', 'Lineitem name',
            'Lineitem SKU', 'Lineitem price', 'Notes',
        );

        $timestamp = gmdate( 'Y-m-d_H-i-s' );
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="orders-export-' . $timestamp . '.csv"' );

        $out            = fopen( 'php://output', 'w' );
        $exported_count = 0;
        $headers_done   = false;
        $page           = 1;

        while ( $exported_count < $export_limit ) {
            // Fixed page size: orders skipped below would otherwise shift the
            // page offsets and repeat or miss orders.
            $query_args['limit']    = $page_size;
            $query_args['page']     = $page;

            $orders = wc_get_orders( $query_args );

            if ( empty( $orders ) ) {
                break;
            }

            if ( ! $headers_done ) {
                fputcsv( $out, $csv_headers );
                $headers_done = true;
            }

            foreach ( $orders as $order ) {
                if ( ! ( $order instanceof WC_Order ) ) {
                    continue;
                }

                // Same rule as outbound order sync: non-TCG orders are not
                // exported unless the store opted in to sending all orders.
                if ( ! self::order_may_be_shared_with_tcg( $order ) ) {
                    continue;
                }

                $billing_name    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
                $billing_street  = trim( $order->get_billing_address_1() . ( $order->get_billing_address_2() ? ', ' . $order->get_billing_address_2() : '' ) );
                $shipping_name   = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
                $shipping_street = trim( $order->get_shipping_address_1() . ( $order->get_shipping_address_2() ? ', ' . $order->get_shipping_address_2() : '' ) );

                $shipping_methods = $order->get_shipping_methods();
                $shipping_method  = ! empty( $shipping_methods ) ? reset( $shipping_methods ) : null;
                $shipping_title   = $shipping_method ? $shipping_method->get_method_title() : '';

                $base_row = array(
                    $order->get_id(),
                    $order->get_order_number(),
                    $order->get_status(),
                    $order->get_date_created() ? $order->get_date_created()->format( 'c' ) : '',
                    $order->get_billing_email(),
                    $order->get_billing_phone(),
                    $billing_name,
                    $billing_street,
                    $order->get_billing_city(),
                    $order->get_billing_state(),
                    $order->get_billing_postcode(),
                    $order->get_billing_country(),
                    $shipping_name,
                    $shipping_street,
                    $order->get_shipping_address_1(),
                    $order->get_shipping_address_2(),
                    $order->get_shipping_city(),
                    $order->get_shipping_state(),
                    $order->get_shipping_postcode(),
                    $order->get_shipping_country(),
                    number_format( (float) $order->get_subtotal(), 2, '.', '' ),
                    number_format( (float) $order->get_shipping_total(), 2, '.', '' ),
                    number_format( (float) $order->get_total(), 2, '.', '' ),
                    $order->get_currency(),
                    $order->get_payment_method_title(),
                    $shipping_title,
                    '',  // Lineitem quantity – filled per item below
                    '',  // Lineitem name
                    '',  // Lineitem SKU
                    '',  // Lineitem price
                    $order->get_customer_note(),
                );

                $line_items = $order->get_items();
                if ( empty( $line_items ) ) {
                    fputcsv( $out, $base_row );
                } else {
                    foreach ( $line_items as $item ) {
                        $product  = $item->get_product();
                        $row      = $base_row;
                        $row[26]  = $item->get_quantity();
                        $row[27]  = $item->get_name();
                        $row[28]  = $product ? $product->get_sku() : '';
                        $row[29]  = number_format( (float) $item->get_total() / max( 1, (int) $item->get_quantity() ), 2, '.', '' );
                        fputcsv( $out, $row );
                    }
                }

                $exported_count++;

                if ( $exported_count >= $export_limit ) {
                    break;
                }
            }

            if ( count( $orders ) < $query_args['limit'] ) {
                break;
            }

            $page++;
        }

        // Emit headers row even for zero results.
        if ( ! $headers_done ) {
            fputcsv( $out, $csv_headers );
        }

        fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /**
     * Normalise a date string to Y-m-d for use in WC order queries.
     *
     * @param mixed $value
     * @return string  Empty string when value is invalid or absent.
     */
    private static function normalise_export_date( $value ) {
        if ( empty( $value ) ) {
            return '';
        }
        $ts = strtotime( (string) $value );
        if ( ! $ts ) {
            return '';
        }
        return gmdate( 'Y-m-d', $ts );
    }

    /**
     * Parse export request parameters from query string (GET) or JSON body (POST).
     *
     * @return array
     */
    private static function parse_export_params( $body_override = null ) {
        $params = array();

        // Parameters come from the REST request (query string and JSON body,
        // parsed by the REST API); nothing is read from superglobals here.
        if ( is_array( $body_override ) ) {
            foreach ( $body_override as $key => $value ) {
                $params[ sanitize_key( $key ) ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
            }
        }

        return $params;
    }


    /**
     * Extract the site_code from the Authorization header (Bearer <token>) or
     * from a request parameter array.
     *
     * @param array $params
     * @return string
     */
    private static function resolve_site_code_from_request( $params, $authorization = '' ) {
        // Prefer Authorization header.
        $auth_header = sanitize_text_field( (string) $authorization );
        if ( '' === $auth_header && isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
            $auth_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
        } elseif ( '' === $auth_header && function_exists( 'getallheaders' ) ) {
            foreach ( getallheaders() as $name => $value ) {
                if ( strcasecmp( $name, 'Authorization' ) === 0 ) {
                    $auth_header = sanitize_text_field( (string) $value );
                    break;
                }
            }
        }

        if ( $auth_header ) {
            if ( preg_match( '/Bearer\s+(\S+)/i', $auth_header, $matches ) ) {
                return sanitize_text_field( $matches[1] );
            }
            return sanitize_text_field( trim( $auth_header ) );
        }

        // Fall back to body / query-string params.
        return sanitize_text_field( (string) ( $params['site_code'] ?? $params['siteCode'] ?? '' ) );
    }

    /**
     * Recursively sanitize decoded request values while preserving scalar types.
     *
     * @param mixed $value Request value.
     * @return mixed
     */
    private static function sanitize_request_data( $value ) {
        if ( is_array( $value ) ) {
            $sanitized = array();
            foreach ( $value as $key => $item ) {
                $sanitized[ $key ] = self::sanitize_request_data( $item );
            }
            return $sanitized;
        }

        if ( is_string( $value ) ) {
            return sanitize_text_field( $value );
        }

        return is_scalar( $value ) || null === $value ? $value : '';
    }

    /**
     * Validate a request against the configured TCG site key.
     *
     * @param array  $params         Sanitized request parameters.
     * @param string $authorization Optional Authorization header.
     * @param bool   $strict_bearer  Require an Authorization: Bearer header.
     * @return true|WP_Error
     */
    private static function authorize_site_key_request( $params, $authorization = '', $strict_bearer = false ) {
        $site_key = $strict_bearer
            ? self::resolve_bearer_site_key_from_request( $authorization )
            : self::resolve_site_code_from_request( $params, $authorization );

        if ( '' === $site_key ) {
            return new WP_Error(
                'tcgconnect_rest_missing_site_key',
                $strict_bearer ? 'Authorization: Bearer <site-key> is required.' : 'site_code is required',
                array( 'status' => 401 )
            );
        }

        // Only the key stored for the active environment is accepted.
        if ( ! class_exists( 'TCGConnect_Admin' ) || ! TCGConnect_Admin::is_valid_site_key( $site_key ) ) {
            return new WP_Error(
                'tcgconnect_rest_invalid_site_key',
                'Invalid site key provided.',
                array( 'status' => 401 )
            );
        }

        return true;
    }

    /**
     * Extract a site key from a strict Authorization: Bearer <site-key> header.
     *
     * Unlike the read/export endpoints, order deletion intentionally does not
     * accept credentials in the request body.
     *
     * @return string Empty string when the header is absent or malformed.
     */
    private static function resolve_bearer_site_key_from_request( $authorization = '' ) {
        $auth_header = sanitize_text_field( (string) $authorization );
        if ( '' === $auth_header && isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
            $auth_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
        } elseif ( '' === $auth_header && function_exists( 'getallheaders' ) ) {
            foreach ( getallheaders() as $name => $value ) {
                if ( strcasecmp( $name, 'Authorization' ) === 0 ) {
                    $auth_header = sanitize_text_field( (string) $value );
                    break;
                }
            }
        }

        if ( preg_match( '/^Bearer\s+(\S+)$/i', trim( $auth_header ), $matches ) ) {
            return sanitize_text_field( $matches[1] );
        }

        return '';
    }
    
    /**
     * Emit a JSON API response with the given HTTP status code.
     *
     * @param mixed $data
     * @param int   $status_code
     */
    private static function send_api_response( $data, $status_code = 200 ) {
        http_response_code( $status_code );
        header( 'Content-Type: application/json' );
        echo wp_json_encode( $data );
    }
    
    /**
     * Move a WooCommerce order to Trash using its fulfillment order ID.
     *
     * Authentication is mandatory and is accepted only through
     * Authorization: Bearer <site-key>.
     *
     * @param array  $data          Request payload.
     * @param string $authorization Optional REST Authorization header.
     * @return array|WP_Error
     */
    public static function delete_order_custom( $data, $authorization = '' ) {
        $data     = is_array( $data ) ? self::sanitize_request_data( $data ) : array();
        $site_key = self::resolve_bearer_site_key_from_request( $authorization );
        if ( '' === $site_key ) {
            return new WP_Error(
                'missing_authorization',
                'Authorization: Bearer <site-key> is required.',
                array( 'status' => 401 )
            );
        }

        // Only the key stored for the active environment is accepted.
        if ( ! class_exists( 'TCGConnect_Admin' ) || ! TCGConnect_Admin::is_valid_site_key( $site_key ) ) {
            return new WP_Error(
                'invalid_site_key',
                'Invalid site key provided.',
                array( 'status' => 401 )
            );
        }

        $raw_fulfillment_order_id = is_array( $data ) && isset( $data['fulfillment_order_id'] )
            ? $data['fulfillment_order_id']
            : null;
        if (
            ! is_scalar( $raw_fulfillment_order_id )
            || ! preg_match( '/^[1-9][0-9]*$/', trim( (string) $raw_fulfillment_order_id ) )
        ) {
            return new WP_Error(
                'invalid_fulfillment_order_id',
                'Valid fulfillment_order_id is required.',
                array( 'status' => 400 )
            );
        }

        $fulfillment_order_id = (int) $raw_fulfillment_order_id;
        if ( ! $fulfillment_order_id ) {
            return new WP_Error(
                'invalid_fulfillment_order_id',
                'Valid fulfillment_order_id is required.',
                array( 'status' => 400 )
            );
        }

        $order = wc_get_order( $fulfillment_order_id );
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', 'Order not found.', array( 'status' => 404 ) );
        }

        // false is WooCommerce's recoverable delete mode: move to Trash rather
        // than permanently deleting the order, regardless of its current status.
        // TCG asked for this delete, so mark it as already known at TCG and
        // keep notify_order_deleted() from echoing it back.
        self::$is_inbound_delete = true;
        try {
            if ( is_callable( array( $order, 'update_meta_data' ) ) && is_callable( array( $order, 'save_meta_data' ) ) ) {
                $order->update_meta_data( self::DELETED_AT_API_META, gmdate( 'c' ) );
                $order->save_meta_data();
            }
            $order->delete( false );
        } finally {
            self::$is_inbound_delete = false;
        }

        return array(
            'success'              => true,
            'message'              => 'Order moved to trash successfully.',
            'fulfillment_order_id' => $fulfillment_order_id,
        );
    }

    /**
     * Update order via custom API
     */
    public static function update_order_custom($data, $authorization = '') {
        $data = is_array( $data ) ? self::sanitize_request_data( $data ) : array();
        $authorization_result = self::authorize_site_key_request( $data, $authorization, false );
        if ( is_wp_error( $authorization_result ) ) {
            TCGConnect_Logger::log(
                'TCG Orders: /orders/update request rejected because it did not carry a valid site key.',
                array(
                    'order_id'          => $data['order_id'] ?? null,
                    'site_code_present' => '' !== self::resolve_site_code_from_request( $data, $authorization ),
                ),
                'warning'
            );
            return $authorization_result;
        }

        if (empty($data['order_id']) || !is_numeric($data['order_id'])) {
            return new WP_Error('invalid_order_id', 'Valid order_id is required.', array('status' => 400));
        }

        $order_id = (int) $data['order_id'];
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('invalid_order', 'Order not found.', array('status' => 404));
        }
        
        $new_status = ! empty( $data['status'] )
            ? sanitize_text_field( $data['status'] )
            : '';

        // TCG reports final-mile delivery separately from its general order
        // status. Treat that explicit signal as authoritative so a payload such
        // as { status: "fulfilled", fulfillment_status: "delivered" } visibly
        // moves the WooCommerce order to Delivered.
        $fulfillment_status = ! empty( $data['fulfillment_status'] )
            ? strtolower( sanitize_text_field( $data['fulfillment_status'] ) )
            : '';
        if ( 'delivered' === $fulfillment_status ) {
            $new_status = 'delivered';
        }

        // TCG sends "fulfilled" / "delivered"; this plugin's statuses are prefixed.
        $new_status = self::map_status_from_tcg( $new_status );

        if ( '' !== $new_status ) {
            $valid_statuses = wc_get_order_statuses();
            $new_status_key = 'wc-' . $new_status;
            
            if (array_key_exists($new_status_key, $valid_statuses)) {
                $order->update_status($new_status);
            } else {
                return new WP_Error('invalid_status', 'Invalid order status.', array('status' => 400));
            }
        }
        
        if (!empty($data['billing']) && is_array($data['billing'])) {
            $billing_data = array_map('sanitize_text_field', $data['billing']);
            $order->set_address($billing_data, 'billing');
        }
        
        if (!empty($data['shipping']) && is_array($data['shipping'])) {
            $shipping_data = array_map('sanitize_text_field', $data['shipping']);
            $order->set_address($shipping_data, 'shipping');
        }
        
        if (!empty($data['custom_fields']) && is_array($data['custom_fields'])) {
            foreach ($data['custom_fields'] as $key => $value) {
                $raw_key = is_string($key) ? $key : '';
                $key_lc = strtolower($raw_key);
                $normalized_key = sanitize_key($raw_key);
                $meta_key = $normalized_key ?: sanitize_text_field($raw_key);
                $value_str = is_scalar($value) ? (string) $value : '';

                if (false !== strpos($key_lc, 'waybill')) {
                    $order->update_meta_data(self::ORDER_META_PREFIX . 'waybill', esc_url_raw($value_str));
                    continue;
                }

                if (false !== strpos($key_lc, 'label')) {
                    $order->update_meta_data(self::ORDER_META_PREFIX . 'label', esc_url_raw($value_str));
                    continue;
                }

                if (false !== strpos($key_lc, 'tracking')) {
                    if (false !== strpos($key_lc, 'tracking_url') || false !== strpos($key_lc, 'trackingurl')) {
                        $order->update_meta_data(self::ORDER_META_PREFIX . 'tracking_url', esc_url_raw($value_str));
                    } else {
                        $order->update_meta_data(self::ORDER_META_PREFIX . 'tracking_number', sanitize_text_field($value_str));
                    }
                    continue;
                }

                // Anything else in the custom_fields bag is an arbitrary key
                // chosen by the remote caller. Confining it to this plugin's own
                // '_tcgconnect_cf_' namespace keeps a remote payload from writing (or
                // overwriting) meta that belongs to WordPress core, WooCommerce,
                // or another plugin on the same order.
                $order->update_meta_data(self::ORDER_META_PREFIX . 'cf_' . $meta_key, sanitize_text_field($value_str));
            }
        }
        // Stamp a suppress-until timestamp so sync_order_update_to_api skips the
        // echo-back that would otherwise be triggered by $order->save() below.
        // Mirrors _suppress_orders_updated_until in the Shopify app.
        // 30-second window is ample; the save hook fires synchronously.
        $suppress_until = gmdate( 'c', time() + 30 );
        $order->update_meta_data( '_tcgconnect_suppress_update_until', $suppress_until );

        $order->save();

        if (isset($data['send_details']) && ($data['send_details'] === true || $data['send_details'] === 'true')) {
            self::send_order_details_to_customer($order);
        }

        return array(
            'success' => true,
            'message' => 'Order updated successfully.',
            'order_id' => $order_id
        );
    }

    public static function register_fulfilled_status() {
        if (!post_type_exists('shop_order')) {
            return;
        }

        register_post_status('wc-' . self::STATUS_FULFILLED, array(
            'label' => _x('Fulfilled', 'Order status', 'the-courier-guy-connect-app'),
            'public' => true,
            'exclude_from_search' => false,
            'show_in_admin_status_list' => true,
            'show_in_admin_all_list' => true,
            /* translators: %s: number of orders with the Fulfilled status. */
            'label_count' => _n_noop('Fulfilled <span class="count">(%s)</span>', 'Fulfilled <span class="count">(%s)</span>', 'the-courier-guy-connect-app'),
        ));

        register_post_status('wc-' . self::STATUS_DELIVERED, array(
            'label' => _x('Delivered', 'Order status', 'the-courier-guy-connect-app'),
            'public' => true,
            'exclude_from_search' => false,
            'show_in_admin_status_list' => true,
            'show_in_admin_all_list' => true,
            /* translators: %s: number of orders with the Delivered status. */
            'label_count' => _n_noop('Delivered <span class="count">(%s)</span>', 'Delivered <span class="count">(%s)</span>', 'the-courier-guy-connect-app'),
        ));
    }

    public static function add_fulfilled_status_to_list($statuses) {
        $new_statuses = array();
        foreach ($statuses as $key => $label) {
            $new_statuses[$key] = $label;
            if ('wc-completed' === $key) {
                $new_statuses['wc-' . self::STATUS_FULFILLED] = _x('Fulfilled', 'Order status', 'the-courier-guy-connect-app');
                $new_statuses['wc-' . self::STATUS_DELIVERED] = _x('Delivered', 'Order status', 'the-courier-guy-connect-app');
            }
        }

        if (!isset($new_statuses['wc-' . self::STATUS_FULFILLED])) {
            $new_statuses['wc-' . self::STATUS_FULFILLED] = _x('Fulfilled', 'Order status', 'the-courier-guy-connect-app');
        }

        if (!isset($new_statuses['wc-' . self::STATUS_DELIVERED])) {
            $new_statuses['wc-' . self::STATUS_DELIVERED] = _x('Delivered', 'Order status', 'the-courier-guy-connect-app');
        }

        return $new_statuses;
    }

    public static function add_order_documents_column($columns) {
        if (!is_array($columns)) {
            return $columns;
        }

        $new_columns = array();
        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;
            if ('order_status' === $key) {
                $new_columns['tcgconnect_documents'] = __('Documents', 'the-courier-guy-connect-app');
            }
        }

        if (!isset($new_columns['tcgconnect_documents'])) {
            $new_columns['tcgconnect_documents'] = __('Documents', 'the-courier-guy-connect-app');
        }

        return $new_columns;
    }

    public static function render_order_documents_column($column, $post_id) {
        if ('tcgconnect_documents' !== $column) {
            return;
        }

        $order = wc_get_order($post_id);
        if (!$order) {
            return;
        }

        echo self::get_documents_buttons_markup($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    public static function add_hpos_order_documents_column($columns) {
        if (!is_array($columns)) {
            return $columns;
        }

        $reordered = array();
        $inserted = false;
        foreach ($columns as $key => $label) {
            $reordered[$key] = $label;
            if (!$inserted && in_array($key, array('status', 'order_actions', 'actions'), true)) {
                $reordered['tcgconnect_documents'] = __('Documents', 'the-courier-guy-connect-app');
                $inserted = true;
            }
        }

        if (!$inserted) {
            $reordered['tcgconnect_documents'] = __('Documents', 'the-courier-guy-connect-app');
        }

        return $reordered;
    }

    public static function render_hpos_order_documents_column($order) {
        if (!($order instanceof WC_Order)) {
            return;
        }

        echo self::get_documents_buttons_markup($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    public static function enqueue_admin_assets() {
        if (!is_admin()) {
            return;
        }

        if (!function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $screen_id = isset($screen->id) ? $screen->id : '';
        $is_classic_order_screen = ($screen_id === 'edit-shop_order');
        $is_classic_order_edit_screen = ($screen_id === 'shop_order');
        $is_hpos_orders_screen = ($screen_id === 'woocommerce_page_wc-orders');

        $is_order_list = $is_classic_order_screen || $is_hpos_orders_screen;

        $order_id = 0;
        $is_order_edit = false;

        if ($is_classic_order_screen || $is_classic_order_edit_screen) {
            if (isset($_GET['post'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $order_id = absint($_GET['post']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $is_order_edit = (bool) $order_id;
            }
        }

        if ($is_hpos_orders_screen) {
            $action = isset($_GET['action']) ? sanitize_key($_GET['action']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen detection.
            if ('edit' === $action && isset($_GET['id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $order_id = absint($_GET['id']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $is_order_edit = (bool) $order_id;
            }
        }

        if (!$is_order_list && !$is_order_edit) {
            return;
        }

        $handle = 'tcgconnect-admin-order-actions';
        $src = TCGCONNECT_PLUGIN_URL . 'assets/admin-order-actions.js';
        wp_enqueue_style(
            $handle,
            TCGCONNECT_PLUGIN_URL . 'assets/admin-order-actions.css',
            array(),
            self::get_asset_version('assets/admin-order-actions.css')
        );
        wp_register_script($handle, $src, array('jquery'), self::get_asset_version('assets/admin-order-actions.js'), true);

        $documents = array(
            'waybill' => '',
            'label' => '',
            'status' => '',
            'tracking_number' => '',
        );
        $uses_tcg_shipping = false;
        $already_sent_to_tcg = false;

        if ($is_order_edit && $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $documents = self::get_order_document_meta($order);
                // Resend is available for every order now that sending no longer
                // depends on the chosen shipping method.
                $uses_tcg_shipping = true;
                $already_sent_to_tcg = (bool) $order->get_meta('tcgconnect_api_sent', true);
            }
        }

        wp_localize_script($handle, 'tcgconnectOrderDocs', array(
            'isOrderList' => $is_order_list,
            'isOrderEdit' => $is_order_edit,
            'documents' => $documents,
            'orderId' => $order_id,
            'usesTcgShipping' => $uses_tcg_shipping,
            'alreadySentToTcg' => $already_sent_to_tcg,
            'resendNonce' => wp_create_nonce('tcgconnect_nonce'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'labels' => array(
                'waybill' => __('Waybill', 'the-courier-guy-connect-app'),
                'label' => __('Label', 'the-courier-guy-connect-app'),
            ),
            'messages' => array(
                'printFallback' => __('Your browser blocked the new tab. Allow pop-ups for this site, or right-click the button and open the document in a new tab.', 'the-courier-guy-connect-app'),
            ),
        ));

        wp_enqueue_script($handle);
    }

    public static function render_order_actions_buttons($order) {
        if (!($order instanceof WC_Order)) {
            return;
        }

        $markup = self::get_documents_buttons_markup($order) . self::get_resend_button_markup($order);
        if (empty($markup)) {
            return;
        }

        echo '<div class="tcgconnect-order-actions-inline">' . $markup . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Render the manual "Send/Resend to TCG" button markup for a single order.
     *
     * Unlike the waybill/label buttons (gated to 'fulfilled' status), this
     * button shows for any order regardless of status — its purpose is
     * recovering from a failed initial send, which by definition means the
     * order is likely not in a normal downstream status.
     *
     * @param WC_Order $order
     * @return string
     */
    private static function get_resend_button_markup($order) {
        if (!($order instanceof WC_Order)) {
            return '';
        }

        $order_id = $order->get_id();
        $label = $order->get_meta('tcgconnect_api_sent', true)
            ? __('Resend Update to TCG', 'the-courier-guy-connect-app')
            : __('Send to TCG', 'the-courier-guy-connect-app');

        return sprintf(
            '<button type="button" class="button button-small tcgconnect-resend-order" data-order-id="%1$d">%2$s</button>',
            (int) $order_id,
            esc_html( $label )
        );
    }

    /**
     * AJAX handler for the manual "Send/Resend to TCG" button.
     *
     * Decides create-vs-update based on the tcgconnect_api_sent meta flag:
     *   - Not yet sent  → calls send_order_to_api() (unmodified create path).
     *   - Already sent  → calls sync_order_update_to_api() with $force = true
     *     (bypasses only the admin-edit-context gate; the suppress-window,
     *     meaningful-change diff, and cancellation checks all still apply).
     */
    public static function ajax_resend_order_to_api() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'tcgconnect_nonce' ) ) {
            wp_die( 'Security check failed' );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Insufficient permissions' ) );
            return;
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => 'Missing or invalid order ID' ) );
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found' ) );
            return;
        }

        $creds = self::get_credentials();
        if ( ! $creds ) {
            wp_send_json_error( array( 'message' => 'TCG API is not configured (missing site URL, site key, or bearer token). Configure it on the TCG App Home tab first.' ) );
            return;
        }

        $already_sent = (bool) $order->get_meta( 'tcgconnect_api_sent', true );

        if ( ! $already_sent ) {
            // CREATE path — reuses send_order_to_api() completely unmodified.
            self::send_order_to_api( $order_id, null, $order, 'manual_resend' );

            // Re-fetch to see whether the create attempt actually succeeded
            // (send_order_to_api sets tcgconnect_api_sent=true only on a real 2xx response).
            $order    = wc_get_order( $order_id );
            $now_sent = $order ? (bool) $order->get_meta( 'tcgconnect_api_sent', true ) : false;

            if ( $now_sent ) {
                wp_send_json_success( array( 'message' => 'Order sent to TCG successfully (created).' ) );
            } else {
                wp_send_json_error( array( 'message' => 'Attempt to create the order at TCG failed. Check the Diagnostics tab / recent issues for details.' ) );
            }
            return;
        }

        // UPDATE path — force-bypasses only the admin-edit-context gate; all
        // other existing safety logic (suppression window, meaningful-change
        // diff, cancellation handling) still applies unchanged.
        self::sync_order_update_to_api( $order, null, true );

        wp_send_json_success( array( 'message' => 'Order update re-sent to TCG (or already fully in sync — no changes were needed).' ) );
    }

    private static function get_documents_buttons_markup($order) {
        if (!($order instanceof WC_Order)) {
            return '';
        }

        if (self::STATUS_FULFILLED !== $order->get_status()) {
            return '';
        }

        $docs = self::get_order_document_meta($order);
        $waybill = $docs['waybill'];
        $label = $docs['label'];

        if (empty($waybill) && empty($label)) {
            return '';
        }

        $buttons = array();

        if (!empty($waybill)) {
            $buttons[] = sprintf(
                '<a href="%1$s" class="button button-small tcgconnect-print-doc" data-print-url="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
                esc_url($waybill),
                esc_html__('Waybill', 'the-courier-guy-connect-app')
            );
        }

        if (!empty($label)) {
            $buttons[] = sprintf(
                '<a href="%1$s" class="button button-small tcgconnect-print-doc" data-print-url="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
                esc_url($label),
                esc_html__('Label', 'the-courier-guy-connect-app')
            );
        }

        if (empty($buttons)) {
            return '';
        }

        return '<div class="tcgconnect-documents-actions">' . implode(' ', $buttons) . '</div>';
    }

    public static function render_tracking_number($order) {
        if (!($order instanceof WC_Order)) {
            return;
        }

        $tracking = sanitize_text_field(self::get_order_meta($order, '_tcgconnect_tracking_number'));
        $tracking_url = esc_url_raw(self::get_order_meta($order, '_tcgconnect_tracking_url'));

        if (empty($tracking)) {
            return;
        }

        echo '<p class="form-field"><strong>' . esc_html__('Tracking number:', 'the-courier-guy-connect-app') . '</strong> ';
        
        if (!empty($tracking_url)) {
            echo '<a href="' . esc_url($tracking_url) . '" target="_blank" class="tcgconnect-tracking-link">' . esc_html($tracking) . '</a>';
        } else {
            echo esc_html($tracking);
        }
        
        echo '</p>';
    }

    public static function register_documents_meta_box() {
        add_meta_box(
            'tcgconnect-fulfillment-documents',
            __('Fulfillment Documents', 'the-courier-guy-connect-app'),
            array(__CLASS__, 'render_documents_meta_box'),
            'shop_order',
            'side',
            'default'
        );
    }

    public static function render_documents_meta_box($post) {
        $order = ($post instanceof WC_Order) ? $post : wc_get_order($post->ID ?? $post);
        if (!($order instanceof WC_Order)) {
            echo '<p>' . esc_html__('Order not available.', 'the-courier-guy-connect-app') . '</p>';
            return;
        }

        $docs = self::get_order_document_meta($order);

        if (self::STATUS_FULFILLED !== $docs['status'] && 'wc-' . self::STATUS_FULFILLED !== $docs['status']) {
            echo '<p>' . esc_html__('Documents appear once the order is marked Fulfilled.', 'the-courier-guy-connect-app') . '</p>';
            return;
        }

        if (empty($docs['waybill']) && empty($docs['label'])) {
            echo '<p>' . esc_html__('No documents available yet for this order.', 'the-courier-guy-connect-app') . '</p>';
            return;
        }

        echo '<p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        if (!empty($docs['waybill'])) {
            printf(
                '<a class="button button-secondary tcgconnect-print-doc" data-print-url="%1$s" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> ',
                esc_url($docs['waybill']),
                esc_html__('Waybill', 'the-courier-guy-connect-app')
            );
        }

        if (!empty($docs['label'])) {
            printf(
                '<a class="button button-secondary tcgconnect-print-doc" data-print-url="%1$s" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
                esc_url($docs['label']),
                esc_html__('Label', 'the-courier-guy-connect-app')
            );
        }
        echo '</p>';

        if (!empty($docs['tracking_number'])) {
            echo '<p><strong>' . esc_html__('Tracking number:', 'the-courier-guy-connect-app') . '</strong> ';
            
            if (!empty($docs['tracking_url'])) {
                echo '<a href="' . esc_url($docs['tracking_url']) . '" target="_blank" class="tcgconnect-tracking-link">' . esc_html($docs['tracking_number']) . '</a>';
            } else {
                echo esc_html($docs['tracking_number']);
            }
            
            echo '</p>';
        }
    }

    private static function get_asset_version($relative_path) {
        $path = TCGCONNECT_PLUGIN_DIR . '/' . ltrim($relative_path, '/');
        if (file_exists($path)) {
            $mtime = filemtime($path);
            if ($mtime) {
                return TCGCONNECT_VERSION . '-' . $mtime;
            }
        }

        return TCGCONNECT_VERSION;
    }

    private static function get_order_document_meta($order = null, $args = array()) {
        $defaults = array(
            'status_only' => false,
        );
        $args = wp_parse_args($args, $defaults);

        $result = array(
            'waybill' => '',
            'label' => '',
            'status' => '',
            'tracking_number' => '',
            'tracking_url' => '',
        );

        if (!($order instanceof WC_Order)) {
            return $result;
        }

        $status = $order->get_status();
        $result['status'] = $status;

        if ($args['status_only']) {
            return $result;
        }

        // Prefixed keys first — those are what this plugin writes now. The bare
        // names after them are read-only fallbacks for orders stored before the
        // rename (see ORDER_META_LEGACY_KEYS) and for the handful of alternate
        // spellings TCG has used over time.
        $meta_map = array(
            'waybill' => array('_tcgconnect_waybill', 'waybill', 'waybill_url', 'tcgconnect_waybill'),
            'label' => array('_tcgconnect_label', 'label', 'label_url', 'tcgconnect_label'),
            'tracking_number' => array('_tcgconnect_tracking_number', 'tracking_number', 'tracking', 'trackingnumber'),
            'tracking_url' => array('_tcgconnect_tracking_url', 'tracking_url', 'tracking_link', 'trackingurl'),
        );

        foreach ($meta_map as $key => $meta_keys) {
            foreach ($meta_keys as $meta_key) {
                $value = $order->get_meta($meta_key, true);
                if (!empty($value)) {
                    if (in_array($key, array('waybill', 'label', 'tracking_url'), true)) {
                        $result[$key] = esc_url_raw($value);
                    } else {
                        $result[$key] = sanitize_text_field($value);
                    }
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Send order details to customer via email
     */
    private static function send_order_details_to_customer($order) {
        try {
            $mailer = WC()->mailer();
            $email = $mailer->emails['WC_Email_Customer_Processing_Order'];
            
            if (method_exists($email, 'trigger')) {
                $email->trigger($order->get_id(), $order);
                return true;
            } else {
                TCGConnect_Logger::log('TCG Orders: Email trigger method not found');
                return false;
            }
        } catch (Throwable $e) {
            TCGConnect_Logger::log('TCG Orders: Error sending customer email - ' . $e->getMessage());
            return false;
        }
    }
}
