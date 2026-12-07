<?php
/**
 * The Courier Guy Connect App - Environment Constants
 *
 * This file is loaded before any class includes, so constants defined here are
 * available throughout the entire plugin.
 *
 * TCGCONNECT_DEFAULT_API_ENVIRONMENT is the only runtime environment selector.
 * Set it to 'dev' for development or 'live' for production here, or define it
 * in wp-config.php before WordPress loads this plugin. Saved admin settings
 * cannot override it. ZIP packaging preserves the value configured here.
 */

defined( 'ABSPATH' ) || exit;

// Change to 'dev' for local development against the staging backend; leave as
// 'live' for anything that will be deployed to a client site.
if ( ! defined( 'TCGCONNECT_DEFAULT_API_ENVIRONMENT' ) ) {
    define( 'TCGCONNECT_DEFAULT_API_ENVIRONMENT', 'live' );
}

if ( ! defined( 'TCGCONNECT_API_URL' ) ) {
    define( 'TCGCONNECT_API_URL', TCGCONNECT_DEFAULT_API_ENVIRONMENT === 'dev' ? 'https://dev.api-tcg.co.za' : 'https://api-tcg.co.za' );
}

/**
 * Portal (TCG Connect) base URL.
 *
 * Derived from the same environment as API requests.
 */
if ( ! defined( 'TCGCONNECT_NEXUS_SITE_URL' ) ) {
    define( 'TCGCONNECT_NEXUS_SITE_URL', TCGCONNECT_DEFAULT_API_ENVIRONMENT === 'dev' ? 'https://dev.tcgconnect.co.za' : 'https://tcgconnect.co.za' );
}

/**
 * ─────────────────────────────────────────────────────────────────────────────
 * DEBUG LOGGING
 *
 * When TCGCONNECT_DEBUG is true, the plugin emits verbose info-level log entries:
 *   - Full API request payloads (rates, orders)
 *   - Full API response bodies
 *   - WooCommerce feature detection results
 *   - Locker selection session saves
 *
 * These entries are recorded in the plugin's local diagnostics buffer (WP Admin
 * → TCG App → Diagnostics). They are only transmitted to the TCG store-logging
 * endpoint when the store administrator has separately opted in via
 * WP Admin → TCG App → Diagnostics → "Send diagnostic logs to TCG"
 * (option 'tcgconnect-remote-logging-enabled', OFF by default).
 *
 * Defaults to false. To enable for a specific site, add to that site's
 * wp-config.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * DO NOT enable in production unless actively debugging an issue, and
 *    DISABLE it again afterwards to keep logs clean.
 * ─────────────────────────────────────────────────────────────────────────────
 */
if ( ! defined( 'TCGCONNECT_DEBUG' ) ) {
    define( 'TCGCONNECT_DEBUG', false );
}
