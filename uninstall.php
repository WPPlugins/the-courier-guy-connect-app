<?php
/**
 * Uninstall handler for The Courier Guy Connect App.
 *
 * Runs only when the plugin is deleted from the Plugins screen (not on
 * deactivation). Removes the TCG shipping method from all zones and deletes
 * the plugin's persistent options.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Duplicate-install guard: if another copy of this plugin is still installed
// (e.g. the same plugin uploaded under a different folder name), the user is
// deleting a stale duplicate — not removing the plugin from the site. Skip all
// cleanup so the surviving copy keeps its zone setup and options.
if ( ! function_exists( 'get_plugins' ) ) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$tcgconnect_self_dir     = basename( __DIR__ );
$tcgconnect_plugin_names = array( 'The Courier Guy Connect App', 'TCG Rates', 'TCG Rates Plugin' );
foreach ( get_plugins() as $tcgconnect_basename => $tcgconnect_plugin_data ) {
    $tcgconnect_dir = dirname( $tcgconnect_basename );
    if ( $tcgconnect_dir !== '.' && $tcgconnect_dir !== $tcgconnect_self_dir
        && isset( $tcgconnect_plugin_data['Name'] ) && in_array( $tcgconnect_plugin_data['Name'], $tcgconnect_plugin_names, true ) ) {
        return;
    }
}

// Remove TCG method instances from every zone (requires WooCommerce to be active).
if ( class_exists( 'WC_Shipping_Zones' ) ) {
    require_once __DIR__ . '/includes/class-tcg-logger.php';
    require_once __DIR__ . '/includes/class-tcg-zone-manager.php';

    if ( class_exists( 'TCGConnect_Zone_Manager' ) ) {
        TCGConnect_Zone_Manager::cleanup_shipping_on_deactivation();
    }
}

delete_option( 'tcgconnect_shipping_zones_bootstrapped' );
delete_option( 'tcgconnect_settings_update_rewrite_version' );
delete_option( 'tcgconnect-remote-logging-enabled' );
delete_option( 'tcgconnect_data_sharing_consent' );
delete_option( 'tcgconnect_order_sync_scope' );
delete_option( 'tcgconnect_require_phone' );
delete_option( 'tcgconnect_schema_version' );
delete_option( 'tcgconnect_recent_log_entries' );
delete_option( 'tcgconnect-return-page-format' );
delete_option( 'tcgconnect-return-page-signature' );
delete_option( 'tcgconnect-store-ref-live' );
delete_option( 'tcgconnect-store-ref-dev' );
