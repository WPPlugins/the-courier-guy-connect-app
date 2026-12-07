<?php
/**
 * Table names are passed to $wpdb->prepare() with the %i identifier
 * placeholder (WordPress 6.2+, which WooCommerce 8.0 already requires).
 *
 * One-time data migration for 3.0.14, which renamed every identifier from the
 * three-letter "tcg" prefix to "tcgconnect" (WordPress.org review: prefixes
 * must be longer than four characters).
 *
 * What moves, in one pass, guarded by tcgconnect_schema_version:
 *   - the plugin's options (credentials, settings, logs, Return page state);
 *   - order meta, product meta and the Return page marker, in wp_postmeta and,
 *     when HPOS is in use, wc_orders_meta;
 *   - TCG meta on order shipping lines (wc_order_itemmeta) and the shipping
 *     method ID, in shipping zones, their settings and existing orders;
 *   - the custom order statuses Fulfilled and Delivered, on orders that were
 *     sent to TCG.
 *
 * Only keys this plugin is known to have written are renamed: the old names
 * are listed explicitly below rather than matched by prefix, so data another
 * plugin happens to store under a "tcg" name is never touched. The old names
 * are built from LEGACY_PREFIX at runtime and exist here only to find data
 * written by earlier versions.
 */

defined( 'ABSPATH' ) || exit;

class TCGConnect_Upgrade {

    /** Option holding the data schema version this site has been migrated to. */
    const SCHEMA_OPTION = 'tcgconnect_schema_version';

    /** 1 = identifiers renamed from "tcg" to "tcgconnect" (3.0.14). */
    const SCHEMA_VERSION = 1;

    /** Prefix used by versions up to 3.0.13. */
    const LEGACY_PREFIX = 'tcg';

    /** Prefix used from 3.0.14. */
    const PREFIX = 'tcgconnect';

    /** Option suffixes written by earlier versions as "tcg-<suffix>". */
    const DASH_OPTIONS = array(
        'site-key', 'site-key-live', 'site-key-dev',
        'api-key', 'api-key-live', 'api-key-dev',
        'store-ref-live', 'store-ref-dev',
        'site-url', 'api-environment', 'environment-credentials-migrated',
        'remote-logging-enabled', 'return-page-signature', 'return-page-format',
    );

    /** Option suffixes written by earlier versions as "tcg_<suffix>". */
    const UNDERSCORE_OPTIONS = array(
        'recent_log_entries', 'shipping_zones_bootstrapped', 'settings_update_rewrite_version',
        'return_page_id', 'data_sharing_consent', 'order_sync_scope',
    );

    /** Order meta suffixes written as "tcg_<suffix>" (visible meta). */
    const ORDER_META_PLAIN = array( 'api_sent', 'api_sent_date', 'api_sent_source' );

    /** Order, product and page meta suffixes written as "_tcg_<suffix>". */
    const HIDDEN_META = array(
        'locker_code', 'locker_name', 'locker_address', 'service_type',
        'waybill', 'label', 'tracking_number', 'tracking_url', 'tags',
        'sync_meta', 'suppress_update_until', 'cancelled_at_api', 'cancelled_at', 'deleted_at_api',
        'warehouse_name', 'warehouse_address', 'single_parcel',
        'generated_return_page',
    );

    /** Shipping-line meta suffixes written as "tcg_<suffix>". */
    const ITEM_META = array(
        'service_id', 'service_code', 'service_type', 'rate',
        'locker_destination', 'locker_code', 'locker_name', 'locker_address',
        'is_locker_service', 'currently_selected_locker',
    );

    /**
     * Old status slug => new status slug (both with the "wc-" prefix). The new
     * slugs are 20 characters, the most WordPress and WooCommerce store.
     */
    const STATUS_MAP = array(
        'wc-fulfilled' => 'wc-tcgconn-fulfilled',
        'wc-delivered' => 'wc-tcgconn-delivered',
    );

    /**
     * Run the migration once. Cheap on every later request: one autoloaded
     * option read. Never prints anything and never contacts a remote server.
     */
    public static function maybe_upgrade() {
        if ( (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA_VERSION ) {
            return;
        }

        $lock = self::PREFIX . '_upgrade_lock';
        if ( get_transient( $lock ) ) {
            return;
        }
        set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

        try {
            // Nothing to move on a fresh install, or where only another
            // plugin's "tcg" data exists: migrate only when this plugin's own
            // earlier versions demonstrably ran here.
            if ( ! self::has_legacy_install() ) {
                update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
                return;
            }

            self::migrate_options();
            self::migrate_meta();
            self::migrate_shipping_method();
            self::migrate_order_statuses();

            if ( function_exists( 'wp_cache_flush' ) ) {
                // Renamed meta keys and statuses would otherwise be served stale
                // from a persistent object cache. Runs once.
                wp_cache_flush();
            }

            update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
        } catch ( Throwable $e ) {
            if ( class_exists( 'TCGConnect_Logger' ) ) {
                TCGConnect_Logger::log_always( 'TCG Upgrade: data migration failed – ' . $e->getMessage(), array(), 'error' );
            }
        } finally {
            delete_transient( $lock );
        }
    }

    /**
     * Option names only this plugin's earlier versions wrote (every install
     * that ran 3.0 or later has at least one). Their presence is what proves
     * the "tcg" data on this site is ours.
     *
     * @return string[]
     */
    public static function get_legacy_markers() {
        return array(
            self::LEGACY_PREFIX . '_settings_update_rewrite_version',
            self::LEGACY_PREFIX . '_shipping_zones_bootstrapped',
            self::LEGACY_PREFIX . '-environment-credentials-migrated',
        );
    }

    /**
     * Did an earlier version of this plugin run on this site?
     */
    public static function has_legacy_install() {
        foreach ( self::get_legacy_markers() as $marker ) {
            if ( null !== get_option( $marker, null ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Old option name => new option name.
     *
     * @return array<string, string>
     */
    public static function get_option_map() {
        $map = array();
        foreach ( self::DASH_OPTIONS as $suffix ) {
            $map[ self::LEGACY_PREFIX . '-' . $suffix ] = self::PREFIX . '-' . $suffix;
        }
        foreach ( self::UNDERSCORE_OPTIONS as $suffix ) {
            $map[ self::LEGACY_PREFIX . '_' . $suffix ] = self::PREFIX . '_' . $suffix;
        }
        // The unprefixed "site-key" option of pre-3.0 builds is deliberately
        // NOT imported: a generic name may belong to another plugin, and
        // adopting it as this plugin's credential would let whoever knows it
        // call the store's order routes. Such (very old) stores generate a new
        // site key on the TCG App screen instead.
        return $map;
    }

    /**
     * Old meta key => new meta key, for wp_postmeta and wc_orders_meta.
     *
     * @return array<string, string>
     */
    public static function get_meta_map() {
        $map = array();
        foreach ( self::ORDER_META_PLAIN as $suffix ) {
            $map[ self::LEGACY_PREFIX . '_' . $suffix ] = self::PREFIX . '_' . $suffix;
        }
        foreach ( self::HIDDEN_META as $suffix ) {
            $map[ '_' . self::LEGACY_PREFIX . '_' . $suffix ] = '_' . self::PREFIX . '_' . $suffix;
        }
        // Product "single parcel" flag from before 3.0.
        $map[ 'product_single_parcel_' . self::LEGACY_PREFIX ] = '_' . self::PREFIX . '_single_parcel';
        return $map;
    }

    /**
     * Old shipping-line meta key => new key.
     *
     * @return array<string, string>
     */
    public static function get_item_meta_map() {
        $map = array();
        foreach ( self::ITEM_META as $suffix ) {
            $map[ self::LEGACY_PREFIX . '_' . $suffix ] = self::PREFIX . '_' . $suffix;
        }
        return $map;
    }

    private static function migrate_options() {
        foreach ( self::get_option_map() as $old => $new ) {
            $value = get_option( $old, null );
            if ( null === $value ) {
                continue;
            }
            if ( null === get_option( $new, null ) ) {
                // Log entries can be large and are only read on the Diagnostics tab.
                $autoload = ( self::PREFIX . '_recent_log_entries' ) !== $new;
                update_option( $new, $value, $autoload );
            }
            delete_option( $old );
        }

        // 3.0.13 stored the "TCG-shipped orders only" choice as "<legacy>_only".
        $scope_option = self::PREFIX . '_order_sync_scope';
        if ( self::LEGACY_PREFIX . '_only' === get_option( $scope_option, '' ) ) {
            update_option( $scope_option, 'only_tcg' );
        }

        global $wpdb;

        // Short-lived order-send claim rows from the old version.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of this plugin's own claim rows during upgrade.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM %i WHERE option_name LIKE %s",
            $wpdb->options,
            $wpdb->esc_like( self::LEGACY_PREFIX . '_sending_order_' ) . '%'
        ) );
    }

    private static function migrate_meta() {
        global $wpdb;

        $tables = array( $wpdb->postmeta );
        $hpos_meta = $wpdb->prefix . 'wc_orders_meta';
        if ( self::table_exists( $hpos_meta ) ) {
            $tables[] = $hpos_meta;
        }

        foreach ( $tables as $table ) {
            foreach ( self::get_meta_map() as $old => $new ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename of this plugin's own meta keys; the table name comes from $wpdb.
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s', $table, $new, $old ) );
            }
        }

        // Pass-through custom fields from TCG ("_tcg_cf_<name>") on orders.
        $old_cf = '_' . self::LEGACY_PREFIX . '_cf_';
        $new_cf = '_' . self::PREFIX . '_cf_';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename limited to shop orders.
        $wpdb->query( $wpdb->prepare(
            "UPDATE %i pm INNER JOIN %i p ON p.ID = pm.post_id
             SET pm.meta_key = CONCAT( %s, SUBSTRING( pm.meta_key, %d ) )
             WHERE pm.meta_key LIKE %s AND p.post_type IN ( 'shop_order', 'shop_order_placehold' )",
            $wpdb->postmeta,
            $wpdb->posts,
            $new_cf,
            strlen( $old_cf ) + 1,
            $wpdb->esc_like( $old_cf ) . '%'
        ) );
        if ( self::table_exists( $hpos_meta ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename in the WooCommerce orders meta table.
            $wpdb->query( $wpdb->prepare(
                'UPDATE %i SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s',
                $hpos_meta,
                $new_cf,
                strlen( $old_cf ) + 1,
                $wpdb->esc_like( $old_cf ) . '%'
            ) );
        }

        $item_meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
        if ( self::table_exists( $item_meta ) ) {
            foreach ( self::get_item_meta_map() as $old => $new ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename of this plugin's shipping-line meta.
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s', $item_meta, $new, $old ) );
            }
        }
    }

    private static function migrate_shipping_method() {
        global $wpdb;

        $old_id = self::LEGACY_PREFIX . '_shipping';
        $new_id = self::PREFIX . '_shipping';

        $zone_methods = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        if ( self::table_exists( $zone_methods ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename of this plugin's shipping method ID in WooCommerce's zone table.
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET method_id = %s WHERE method_id = %s', $zone_methods, $new_id, $old_id ) );
        }

        // Instance settings: woocommerce_<id>_<instance>_settings.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time lookup of this plugin's shipping method settings.
        $names = $wpdb->get_col( $wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s',
            $wpdb->options,
            $wpdb->esc_like( 'woocommerce_' . $old_id . '_' ) . '%'
        ) );
        foreach ( (array) $names as $name ) {
            $new_name = 'woocommerce_' . $new_id . substr( $name, strlen( 'woocommerce_' . $old_id ) );
            if ( null === get_option( $new_name, null ) ) {
                update_option( $new_name, get_option( $name ) );
            }
            delete_option( $name );
        }

        // Shipping lines on existing orders.
        $item_meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
        if ( self::table_exists( $item_meta ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename of this plugin's method ID on order shipping lines.
            $wpdb->query( $wpdb->prepare( "UPDATE %i SET meta_value = %s WHERE meta_key = 'method_id' AND meta_value = %s", $item_meta, $new_id, $old_id ) );
        }
    }

    /**
     * Move orders this plugin set to Fulfilled / Delivered to the new status
     * slugs. Only orders that were sent to TCG are touched, so an identically
     * named status from another plugin keeps its orders.
     */
    private static function migrate_order_statuses() {
        global $wpdb;

        $sent_key = self::PREFIX . '_api_sent';
        $orders   = $wpdb->prefix . 'wc_orders';
        $has_hpos = self::table_exists( $orders ) && self::table_exists( $wpdb->prefix . 'wc_orders_meta' );

        foreach ( self::STATUS_MAP as $old => $new ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time status migration for orders this plugin manages.
            $wpdb->query( $wpdb->prepare(
                "UPDATE %i p INNER JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = %s
                 SET p.post_status = %s
                 WHERE p.post_status = %s AND p.post_type IN ( 'shop_order', 'shop_order_placehold' )",
                $wpdb->posts,
                $wpdb->postmeta,
                $sent_key,
                $new,
                $old
            ) );

            if ( $has_hpos ) {
                $orders_meta = $wpdb->prefix . 'wc_orders_meta';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time status migration in the WooCommerce orders table.
                $wpdb->query( $wpdb->prepare(
                    'UPDATE %i o INNER JOIN %i om ON om.order_id = o.id AND om.meta_key = %s
                     SET o.status = %s
                     WHERE o.status = %s',
                    $orders,
                    $orders_meta,
                    $sent_key,
                    $new,
                    $old
                ) );
            }
        }
    }

    private static function table_exists( $table ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check before a one-time migration.
        return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    }
}
