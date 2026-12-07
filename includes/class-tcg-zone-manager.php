<?php

defined('ABSPATH') || exit;

/**
 * TCG Zone Manager
 * Handles automatic creation of shipping zones and methods for TCG.
 *
 * Strategy: Rather than creating a new dedicated "TCG Shipping Zone" that competes
 * with the merchant's existing zones (WooCommerce only applies the first matching
 * zone, so a high-priority TCG-only zone would hide all other shipping options),
 * we add the TCG shipping method to ALL existing zones plus the catch-all zone.
 * This ensures TCG rates appear alongside — not instead of — any flat rates or
 * other methods the merchant has already configured.
 */
class TCGConnect_Zone_Manager {

    const METHOD_ID = 'tcgconnect_shipping';

    /**
     * Option flag set after the first-ever zone bootstrap. Once present, plugin
     * (re)activation never touches the merchant's zone configuration again —
     * only the explicit "Fix Shipping" button does.
     */
    const BOOTSTRAP_FLAG = 'tcgconnect_shipping_zones_bootstrapped';

    // Legacy constant kept for backwards-compat (no longer used for zone creation).
    const ZONE_NAME = 'TCG Shipping Zone';

    /**
     * One-time zone bootstrap for plugin activation.
     *
     * Adds the TCG method to all zones ONLY on the first-ever activation.
     * On every later activation the merchant's zone configuration is
     * authoritative: if they removed or disabled the method, re-activating
     * the plugin must not resurrect it.
     *
     * @return bool True when methods were added during this call.
     */
    public static function maybe_bootstrap_shipping() {
        if (get_option(self::BOOTSTRAP_FLAG)) {
            return false;
        }

        // Installs that predate the bootstrap flag: saved API credentials mean
        // the plugin ran here before, so the current zone configuration is
        // whatever the merchant chose. Record the flag without touching zones.
        $already_configured = (class_exists('TCGConnect_Admin') && (TCGConnect_Admin::get_bearer_token() || TCGConnect_Admin::get_site_key()))
            || get_option('tcgconnect-api-key') || get_option('tcgconnect-site-key');

        if ($already_configured) {
            update_option(self::BOOTSTRAP_FLAG, 1, false);
            return false;
        }

        $added = self::setup_shipping_on_activation();
        update_option(self::BOOTSTRAP_FLAG, 1, false);

        return $added;
    }

    /**
     * Add TCG shipping method to every zone (including the catch-all zone 0)
     * on plugin activation. Safe to call multiple times — idempotent.
     */
    public static function setup_shipping_on_activation() {
        if (!class_exists('WC_Shipping_Zones')) {
            return false;
        }

        $added = false;

        // Named zones
        foreach (WC_Shipping_Zones::get_zones() as $zone_data) {
            $zone = new WC_Shipping_Zone($zone_data['zone_id']);
            if (self::add_tcg_method_to_zone($zone)) {
                $added = true;
            }
        }

        // Catch-all zone (zone_id = 0, "Rest of the World")
        $catch_all = new WC_Shipping_Zone(0);
        if (self::add_tcg_method_to_zone($catch_all)) {
            $added = true;
        }

        return $added;
    }

    /**
     * Add the TCG shipping method to a zone if it is not already present.
     * Returns true when the method is present and enabled after the call.
     *
     * @param WC_Shipping_Zone $zone
     * @return bool
     */
    private static function add_tcg_method_to_zone($zone) {
        $methods = $zone->get_shipping_methods();

        foreach ($methods as $method) {
            if ($method->id === self::METHOD_ID) {
                if (!$method->is_enabled()) {
                    $method->update_option('enabled', 'yes');
                    if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                        TCGConnect_Logger::log('TCG Plugin: Enabled existing TCG method in zone ' . $zone->get_id());
                    }
                }
                return true;
            }
        }

        $instance_id = $zone->add_shipping_method(self::METHOD_ID);

        if ($instance_id) {
            $method = WC_Shipping_Zones::get_shipping_method($instance_id);
            if ($method) {
                $method->update_option('enabled', 'yes');
                $method->update_option('title', 'TCG Shipping');
                if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                    TCGConnect_Logger::log('TCG Plugin: Added TCG method to zone ' . $zone->get_id() . ' (instance ' . $instance_id . ')');
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Check whether the TCG method exists and is enabled in at least one zone.
     * Also returns per-zone details for the admin UI.
     *
     * @return array {
     *   zone_count      int   Number of zones that have TCG method enabled
     *   missing_zones   array Zone names/IDs where TCG method is absent or disabled
     *   needs_repair    bool  True when at least one zone is missing or has TCG disabled
     *   zones           array Detailed per-zone status
     * }
     */
    public static function get_zone_info() {
        if (!class_exists('WC_Shipping_Zones')) {
            return array(
                'zone_count'    => 0,
                'missing_zones' => array(),
                'needs_repair'  => true,
                'zones'         => array(),
            );
        }

        $zones_status  = array();
        $zone_count    = 0;
        $missing_zones = array();

        $all_zones = WC_Shipping_Zones::get_zones();
        // Append catch-all zone
        $all_zones[] = array(
            'zone_id'   => 0,
            'zone_name' => 'Rest of the World (catch-all)',
        );

        foreach ($all_zones as $zone_data) {
            $zone       = new WC_Shipping_Zone($zone_data['zone_id']);
            $methods    = $zone->get_shipping_methods();
            $tcgconnect_exists  = false;
            $tcgconnect_enabled = false;

            foreach ($methods as $method) {
                if ($method->id === self::METHOD_ID) {
                    $tcgconnect_exists  = true;
                    $tcgconnect_enabled = $method->is_enabled();
                    break;
                }
            }

            $entry = array(
                'zone_id'     => $zone_data['zone_id'],
                'zone_name'   => $zone_data['zone_name'],
                'tcgconnect_exists'  => $tcgconnect_exists,
                'tcgconnect_enabled' => $tcgconnect_enabled,
            );

            $zones_status[] = $entry;

            if ($tcgconnect_exists && $tcgconnect_enabled) {
                $zone_count++;
            } else {
                $missing_zones[] = $zone_data['zone_name'];
            }
        }

        return array(
            'zone_count'    => $zone_count,
            'missing_zones' => $missing_zones,
            'needs_repair'  => $zone_count === 0,
            'zones'         => $zones_status,
        );
    }

    /**
     * Force-add the TCG method to all zones (idempotent repair action).
     * Called by the "Fix Shipping" button in the admin UI.
     *
     * @return array { success: bool, message: string, zone_info: array }
     */
    public static function force_setup_shipping() {
        $repair_lock_key = class_exists( 'TCGConnect_Rates_Plugin' )
            ? TCGConnect_Rates_Plugin::get_transient_key( 'shipping_repair_lock' )
            : 'tcgconnect_rates_shipping_repair_lock';

        // Prevent a second concurrent call from doing anything
        if (get_transient($repair_lock_key)) {
            return array(
                'success' => false,
                'message' => 'A repair is already in progress. Please wait a moment and refresh.',
            );
        }

        set_transient($repair_lock_key, 1, 30);

        try {
            if (!class_exists('WC_Shipping_Zones')) {
                delete_transient($repair_lock_key);
                return array('success' => false, 'message' => 'WooCommerce shipping zones are not available.');
            }

            $errors = array();

            // Named zones
            foreach (WC_Shipping_Zones::get_zones() as $zone_data) {
                $zone = new WC_Shipping_Zone($zone_data['zone_id']);
                if (!self::add_tcg_method_to_zone($zone)) {
                    $errors[] = $zone_data['zone_name'];
                }
            }

            // Catch-all zone
            $catch_all = new WC_Shipping_Zone(0);
            if (!self::add_tcg_method_to_zone($catch_all)) {
                $errors[] = 'Rest of the World (catch-all)';
            }

            // Bust WooCommerce's shipping zone transient so changes are live immediately
            WC_Cache_Helper::invalidate_cache_group('shipping');

            // Explicit merchant action counts as the bootstrap having happened,
            // so later re-activations keep respecting their configuration.
            update_option(self::BOOTSTRAP_FLAG, 1, false);

            $zone_info = self::get_zone_info();

            delete_transient($repair_lock_key);

            if (!empty($errors)) {
                return array(
                    'success'   => false,
                    'message'   => 'Could not add TCG method to some zones: ' . implode(', ', $errors),
                    'zone_info' => $zone_info,
                );
            }

            return array(
                'success'   => true,
                'message'   => 'TCG Shipping method added to all shipping zones successfully.',
                'zone_info' => $zone_info,
            );

        } catch (Throwable $e) {
            delete_transient($repair_lock_key);
            TCGConnect_Logger::log('TCG Plugin: Error in force_setup_shipping: ' . $e->getMessage());
            return array('success' => false, 'message' => 'Error: ' . $e->getMessage());
        }
    }

    /**
     * Remove TCG shipping method from all zones on plugin deactivation.
     */
    public static function cleanup_shipping_on_deactivation() {
        if (!class_exists('WC_Shipping_Zones')) {
            return;
        }

        $all_zones   = WC_Shipping_Zones::get_zones();
        $all_zones[] = array('zone_id' => 0, 'zone_name' => 'Rest of the World');

        foreach ($all_zones as $zone_data) {
            $zone    = new WC_Shipping_Zone($zone_data['zone_id']);
            $methods = $zone->get_shipping_methods();

            foreach ($methods as $method) {
                if ($method->id === self::METHOD_ID) {
                    $zone->delete_shipping_method($method->get_instance_id());
                    if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                        TCGConnect_Logger::log('TCG Plugin: Removed TCG method from zone ' . $zone_data['zone_id']);
                    }
                }
            }
        }
    }

    /**
     * Legacy helper kept so any external code referencing get_tcg_zone() doesn't break.
     * Returns false — the plugin no longer manages a dedicated TCG zone.
     *
     * @deprecated Use get_zone_info() instead.
     * @return false
     */
    public static function get_tcg_zone() {
        return false;
    }
}
