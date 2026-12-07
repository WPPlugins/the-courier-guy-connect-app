<?php

defined('ABSPATH') || exit;

/**
 * TCGConnect_API
 *
 * Handles all outbound API communication for rates retrieval and settings updates.
 *
 * CACHING STRATEGY (fastest → slowest):
 *   1. Runtime static cache  – lives for the current PHP request only.
 *   2. WC session cache      – survives across page loads for the same visitor session (TTL = tcgconnect_rates_cache_ttl).
 *   3. WordPress transients  – fallback when no WC session is available.
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - All option keys are prefixed with "tcgconnect-".
 *   - TCG's inbound calls go through the WordPress REST API (namespace
 *     tcgconnect/v1). The /tcg-api/v1/ and /api/v1/ addresses are ordinary
 *     WordPress rewrite rules onto that API, so the request runs through the
 *     normal WordPress and REST pipeline, including any security plugin.
 *   - No global functions are defined; all methods are static class members.
 *
 * DEBUG LOGGING:
 *   Verbose request/response logging is only emitted when TCGCONNECT_DEBUG is true.
 *   Error-level logs (failed requests, bad responses) are always sent to TCGConnect_Logger
 *   regardless of the debug flag – they are non-blocking (blocking=false in the
 *   logger) so they never add latency to the checkout flow.
 *
 * TODO (future): Consider moving rate fetching to a background job / REST endpoint
 *   polled by JS so the checkout page is never blocked by the external API timeout.
 */
class TCGConnect_API {

    // ---------------------------------------------------------------------------
    // In-request memory cache – avoids duplicate API calls within one page load.
    // ---------------------------------------------------------------------------
    private static $runtime_rates_cache = array();

    // ---------------------------------------------------------------------------
    // In-request credential cache – avoids repeated get_option() DB hits.
    // ---------------------------------------------------------------------------
    private static $credentials = null;

    /**
     * Bump this when the rewrite rules below change.
     * 5 = /tcg-api/v1/* and /api/v1/* map onto the REST API (3.0.17).
     */
    const SETTINGS_REWRITE_VERSION = '5';

    /** Routes TCG calls, relative to the tcgconnect/v1 REST namespace. */
    const INBOUND_ROUTES = 'settings/updatekey|orders/(?:update|delete|get|export)';

    /**
     * Marker of the .htaccess block that versions before 3.0.17 wrote. The
     * plugin no longer writes .htaccess; the marker is kept only to remove that
     * old block and to report it in Diagnostics.
     */
    const HTACCESS_MARKER = 'TCG Rates API';

    // ---------------------------------------------------------------------------
    // Public entry points
    // ---------------------------------------------------------------------------

    /**
     * Register the custom API route handler (called from TCGConnect_Rates_Plugin::includes).
     */
    public static function register_routes() {
        add_action( 'init', array( __CLASS__, 'register_rewrite_rules' ) );
        add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 20 );
        add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
    }

    /**
     * Register the settings update endpoint under the WordPress REST API.
     * URL: POST /wp-json/tcgconnect/v1/settings/updatekey
     */
    public static function register_rest_routes() {
        register_rest_route( 'tcgconnect/v1', '/settings/updatekey', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'rest_handle_update_key' ),
            'permission_callback' => array( __CLASS__, 'rest_authorize_update_key' ),
        ) );
    }

    /**
     * Authorize REST bearer-token updates with the store's site key.
     *
     * The endpoint is called by TCG Connect rather than a logged-in WordPress
     * user, so its permission check uses the integration credential instead of
     * a WordPress capability.
     *
     * @param WP_REST_Request $request REST request.
     * @return true|WP_Error
     */
    public static function rest_authorize_update_key( $request ) {
        $authentication = self::get_settings_authentication( $request );
        $site_key       = $authentication['site_key'];

        if ( '' === $site_key ) {
            self::log_rest_authentication_failure( $request, $authentication, 'missing', 401 );
            return new WP_Error(
                'tcgconnect_rest_missing_site_key',
                'Send the store site key in the site-key header or Authorization: Bearer <site-key>',
                array( 'status' => 401 )
            );
        }

        // Only the key stored for the active environment is accepted.
        if ( ! class_exists( 'TCGConnect_Admin' ) || ! TCGConnect_Admin::is_valid_site_key( $site_key ) ) {
            self::log_rest_authentication_failure( $request, $authentication, 'invalid', 401 );
            return new WP_Error(
                'tcgconnect_rest_invalid_site_key',
                'Invalid site key provided in header',
                array( 'status' => 401 )
            );
        }

        return true;
    }

    /**
     * REST API callback for POST /wp-json/tcgconnect/v1/settings/updatekey.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function rest_handle_update_key( $request ) {
        $data   = $request->get_json_params();
        $data   = is_array( $data ) ? self::sanitize_request_data( $data ) : array();
        $result = self::update_bearer_token( $data, '', $request );

        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response(
                array( 'status' => 'error', 'error' => $result->get_error_message() ),
                $result->get_error_data()['status'] ?? 500
            );
        }

        return new WP_REST_Response( $result, 200 );
    }

    /**
     * Give TCG's calls their short addresses by mapping them onto the REST API:
     *
     *   /tcg-api/v1/<route>  →  /wp-json/tcgconnect/v1/<route>
     *   /api/v1/<route>      →  same (legacy; order routes only when
     *                           TCGConnect_Compatibility allows them)
     *
     * These are plain WordPress rewrite rules to index.php?rest_route=…, the
     * same mechanism core uses for /wp-json/. The request is then served by
     * the REST API with each route's permission_callback, after WordPress and
     * every plugin have loaded, so site protections apply as usual.
     */
    public static function register_rewrite_rules() {
        $target = 'index.php?rest_route=/tcgconnect/v1/$matches[1]';

        add_rewrite_rule( '^tcg-api/v1/(' . self::INBOUND_ROUTES . ')/?$', $target, 'top' );
        add_rewrite_rule( '^api/v1/(' . ( self::legacy_order_routes_enabled() ? self::INBOUND_ROUTES : 'settings/updatekey' ) . ')/?$', $target, 'top' );
    }

    private static function legacy_order_routes_enabled() {
        return class_exists( 'TCGConnect_Compatibility' ) ? TCGConnect_Compatibility::should_enable_legacy_api_routes() : true;
    }

    /** What the stored rules were built from; a change triggers one flush. */
    private static function get_rewrite_signature() {
        return self::SETTINGS_REWRITE_VERSION . ( self::legacy_order_routes_enabled() ? '' : '-nolegacy' );
    }

    /**
     * Flush rewrite rules once after this plugin version changes its routes.
     * A soft flush: WordPress stores the rules in the database and the
     * server's .htaccess is not touched. A block written by an older version
     * is removed at the same time.
     */
    public static function maybe_flush_rewrite_rules() {
        $signature = self::get_rewrite_signature();
        if ( get_option( 'tcgconnect_settings_update_rewrite_version' ) === $signature ) {
            return;
        }

        self::remove_htaccess_rules();
        flush_rewrite_rules( false );
        update_option( 'tcgconnect_settings_update_rewrite_version', $signature, false );
    }

    /**
     * Remove the .htaccess block written by versions before 3.0.17, if present.
     *
     * @return bool
     */
    public static function remove_htaccess_rules() {
        if ( ! function_exists( 'insert_with_markers' ) ) {
            $misc_file = ABSPATH . 'wp-admin/includes/misc.php';
            if ( file_exists( $misc_file ) ) {
                require_once $misc_file;
            }
        }

        if ( ! function_exists( 'get_home_path' ) ) {
            $file_file = ABSPATH . 'wp-admin/includes/file.php';
            if ( file_exists( $file_file ) ) {
                require_once $file_file;
            }
        }

        if ( ! function_exists( 'insert_with_markers' ) || ! function_exists( 'get_home_path' ) ) {
            return false;
        }

        // Only touch .htaccess when an older version actually left its block
        // there; otherwise the file is never opened for writing.
        if ( true !== self::is_htaccess_marker_present() ) {
            return false;
        }

        return insert_with_markers(
            trailingslashit( get_home_path() ) . '.htaccess',
            self::HTACCESS_MARKER,
            array()
        );
    }

    /**
     * Check whether this plugin's marked .htaccess block is currently present.
     * Read-only check, used before removing the old block and in Diagnostics.
     *
     * @return bool|null  true/false when determinable, null when the environment
     *                     can't tell (e.g. get_home_path()/.htaccess unavailable —
     *                     expected and NOT an error on Nginx).
     */
    public static function is_htaccess_marker_present() {
        if ( ! function_exists( 'get_home_path' ) ) {
            $file_file = ABSPATH . 'wp-admin/includes/file.php';
            if ( file_exists( $file_file ) ) {
                require_once $file_file;
            }
        }

        if ( ! function_exists( 'get_home_path' ) ) {
            return null;
        }

        $home_path = get_home_path();
        if ( ! is_string( $home_path ) || $home_path === '' ) {
            return null;
        }

        $htaccess_file = trailingslashit( $home_path ) . '.htaccess';
        if ( ! file_exists( $htaccess_file ) || ! is_readable( $htaccess_file ) ) {
            return null;
        }

        $contents = file_get_contents( $htaccess_file );
        if ( ! is_string( $contents ) ) {
            return null;
        }

        return strpos( $contents, '# BEGIN ' . self::HTACCESS_MARKER ) !== false;
    }

    // ---------------------------------------------------------------------------
    // Bearer token update
    // ---------------------------------------------------------------------------

    /**
     * Validate the incoming site-key and persist the new bearer token.
     *
     * Every outcome is logged (see log_key_update_*() below). This endpoint is
     * the only remote-triggerable path that can empty a store's bearer token,
     * and an empty bearer token is precisely what makes wp-admin -> TCG App
     * report "Setup Incomplete" (TCGConnect_Admin::check_store_connection()) — so when
     * a connected store reverts to that state, the answer to "what did it, and
     * what did TCG actually send?" has to be sitting in Diagnostics already.
     *
     * @param array  $data          Decoded request body.
     * @param string $authorization Optional Authorization header.
     * @param WP_REST_Request|null $request Optional REST request.
     * @return array|WP_Error
     */
    public static function update_bearer_token( $data, $authorization = '', $request = null ) {
        // The Diagnostics self-test probes all three settings routes on every
        // run with no credentials at all (see send_self_test_request()). Logging
        // those would fill the capped diagnostics buffer with rejections that
        // look exactly like real failed traffic — the self-test reports its own
        // result in its own panel, so stay silent for it.
        $is_self_test = self::is_self_test_payload( $data );
        $authentication  = self::get_settings_authentication( $request, $authorization );
        $site_key_header = $authentication['site_key'];
        $log_context     = array(
            'endpoint'       => self::get_request_path(),
            'authentication' => $authentication['summary'],
        );

        if ( empty( $site_key_header ) ) {
            if ( ! $is_self_test ) {
                TCGConnect_Logger::log(
                    'TCG Settings: /settings/updatekey REJECTED (HTTP 400) — no usable site-key or Authorization header was visible to the plugin. Stored bearer token unchanged. Body fields received: ' . self::describe_payload_fields( $data ) . '. ' . $authentication['summary'],
                    $log_context,
                    'warning'
                );
            }
            return new WP_Error( 'missing_site_key_header', 'Send the store site key in the site-key header or Authorization: Bearer <site-key>', array( 'status' => 400 ) );
        }

        // The token is only ever stored for the active environment, and only
        // after the key stored for that environment has matched.
        $environment     = TCGConnect_Admin::get_api_environment();
        $stored_site_key = (string) TCGConnect_Admin::get_site_key( $environment );
        if ( '' === $stored_site_key ) {
            if ( ! $is_self_test ) {
                TCGConnect_Logger::log(
                    'TCG Settings: /settings/updatekey REJECTED (HTTP 400) — no site key is configured on this store yet, so there is nothing to validate the request against. Stored bearer token unchanged. ' . $authentication['summary'],
                    $log_context,
                    'warning'
                );
            }
            return new WP_Error( 'no_site_key', 'No site key configured. Generate a site key first.', array( 'status' => 400 ) );
        }

        if ( ! TCGConnect_Admin::is_valid_site_key( $site_key_header ) ) {
            if ( ! $is_self_test ) {
                TCGConnect_Logger::log(
                    'TCG Settings: /settings/updatekey REJECTED (HTTP 401) — the site key sent does not match the one stored for this store. Stored bearer token unchanged. Regenerating the site code in wp-admin without re-pasting it into TCG Connect produces exactly this. ' . $authentication['summary'],
                    $log_context,
                    'warning'
                );
            }
            return new WP_Error( 'invalid_site_key', 'Invalid site key provided in header', array( 'status' => 401 ) );
        }

        // A settings payload ALWAYS carries an api_key field — even a deliberate
        // disconnect sends api_key: "". A body without the field at all is not a
        // settings payload, so there is nothing to store and the stored token
        // must survive untouched.
        //
        // Reading the absent field as '' and storing it is how a correctly-signed
        // /orders/update payload delivered to this route (order_id, status,
        // parcels, custom_fields, …) silently revoked a live store's credentials:
        // it cleared the bearer token, wp-admin dropped to "Setup Incomplete",
        // and every rates/order call after it failed. Missing field -> 400.
        if ( ! is_array( $data ) || ! array_key_exists( 'api_key', $data ) ) {
            if ( ! $is_self_test ) {
                TCGConnect_Logger::log(
                    'TCG Settings: /settings/updatekey REJECTED (HTTP 400) — the request carried no api_key field at all, so there was nothing to store and the stored bearer token is UNCHANGED.'
                        . ( self::looks_like_order_update_payload( $data )
                            ? ' This body is an order update that was delivered to the settings route — it belongs on /tcg-api/v1/orders/update, and no order was updated by this request.'
                            : '' )
                        . ' Body fields received: ' . self::describe_payload_fields( $data ) . '. ' . $authentication['summary'],
                    $log_context,
                    'warning'
                );
            }
            return new WP_Error( 'missing_api_key', 'api_key field is required', array( 'status' => 400 ) );
        }

        $bearer_token = sanitize_text_field( $data['api_key'] );

        if ( ! $is_self_test ) {
            self::log_accepted_key_update( $bearer_token, $environment, $data, $log_context );
        }

        if ( class_exists( 'TCGConnect_Admin' ) ) {
            TCGConnect_Admin::set_bearer_token( $bearer_token, $environment );
        } else {
            update_option( 'tcgconnect-api-key', $bearer_token );
        }

        self::maybe_store_store_ref( $data, $environment );

        // Bust the in-request credential cache so subsequent calls use the new token.
        self::$credentials = null;

        return array(
            'success'      => true,
            'message'      => 'Bearer token updated successfully',
            'bearer_token' => $bearer_token,
        );
    }

    /**
     * Store the public store reference when TCG sends one.
     *
     * Optional and additive: a payload without 'store_ref' leaves whatever is
     * stored untouched, so this route behaves exactly as before for backends
     * that do not send it yet. Only a non-empty value is stored — clearing the
     * reference is not something a settings push should do by omission, and an
     * empty one would silently drop the Return page back to publishing the site
     * code.
     *
     * Once stored, TCGConnect_Rates_Plugin::get_return_url() starts building the
     * returns link from it and maybe_upgrade_return_page() rewrites the page on
     * the next wp-admin request. Nothing else has to happen, and no plugin
     * release is required, for a store to stop exposing its site key.
     *
     * @param array  $data        Decoded request body.
     * @param string $environment Environment bucket resolved from the site key.
     */
    private static function maybe_store_store_ref( $data, $environment ) {
        if ( ! is_array( $data ) || ! array_key_exists( 'store_ref', $data ) ) {
            return;
        }

        if ( ! is_scalar( $data['store_ref'] ) ) {
            return;
        }

        $store_ref = sanitize_text_field( (string) $data['store_ref'] );

        if ( '' === $store_ref || ! class_exists( 'TCGConnect_Admin' ) ) {
            return;
        }

        $previous = (string) TCGConnect_Admin::get_store_ref( $environment );

        if ( hash_equals( $previous, $store_ref ) ) {
            return;
        }

        TCGConnect_Admin::set_store_ref( $store_ref, $environment );

        TCGConnect_Logger::log_always(
            sprintf(
                'TCG Settings: stored a public store reference for the %s environment. The Return page will be rebuilt to link with ?store= instead of publishing this store\'s site code.',
                $environment !== '' ? $environment : 'unmatched/legacy'
            ),
            array( 'endpoint' => self::get_request_path() ),
            'info'
        );
    }

    /**
     * Record what an authenticated key update actually did to the stored token.
     *
     * Written as one self-contained sentence because the wp-admin Diagnostics
     * buffer keeps the message string and drops structured context
     * (TCGConnect_Logger::append_to_local_buffer()) — anything not in the message is
     * not in front of whoever is reading the tab.
     *
     * A request that clears a live token is logged as a warning: it is
     * indistinguishable, from the merchant's side, from "the plugin lost its
     * connection by itself". Everything else is info, forced into the buffer via
     * log_always() so it is there on production sites with TCGCONNECT_DEBUG off.
     *
     * @param string $bearer_token The sanitised token about to be stored ('' clears it).
     * @param string $environment  Environment bucket resolved from the site key.
     * @param array  $data         Decoded request body.
     * @param array  $log_context
     */
    private static function log_accepted_key_update( $bearer_token, $environment, $data, $log_context ) {
        $previous_token = class_exists( 'TCGConnect_Admin' )
            ? (string) TCGConnect_Admin::get_bearer_token( $environment )
            : (string) get_option( 'tcgconnect-api-key', '' );

        $environment_label = $environment !== '' ? $environment : 'unmatched/legacy';
        $fields            = self::describe_payload_fields( $data );

        if ( $bearer_token === '' ) {
            TCGConnect_Logger::log(
                sprintf(
                    'TCG Settings: /settings/updatekey ACCEPTED but carried no usable api_key value — the bearer token for the %s environment %s. Until a new token is pushed this store reads "Setup Incomplete" in wp-admin and can neither fetch rates nor send orders. Body fields received: %s.',
                    $environment_label,
                    $previous_token !== '' ? 'HAS BEEN CLEARED' : 'was already empty and stays empty',
                    $fields
                ) . ' ' . $log_context['authentication'],
                $log_context,
                'warning'
            );
            return;
        }

        if ( $previous_token === '' ) {
            $outcome = 'SET for the first time';
        } elseif ( hash_equals( $previous_token, $bearer_token ) ) {
            $outcome = 'RE-SENT UNCHANGED';
        } else {
            $outcome = 'REPLACED';
        }

        TCGConnect_Logger::log_always(
            sprintf(
                'TCG Settings: /settings/updatekey ACCEPTED — bearer token for the %s environment %s (new token length %d chars). Body fields received: %s.',
                $environment_label,
                $outcome,
                strlen( $bearer_token ),
                $fields
            ) . ' ' . $log_context['authentication'],
            $log_context,
            'info'
        );
    }

    /**
     * List the top-level field NAMES of a request body for logging.
     *
     * Names only, never values: the point is to make a renamed or missing field
     * on the calling side visible (e.g. 'bearer_token' arriving where 'api_key'
     * is expected) without putting credential material into a log that gets
     * shipped to the TCG store-logging endpoint and pasted into support threads.
     *
     * @param mixed $data
     * @return string
     */
    private static function describe_payload_fields( $data ) {
        if ( ! is_array( $data ) || empty( $data ) ) {
            return '(none)';
        }

        $fields = array();
        foreach ( array_keys( $data ) as $key ) {
            if ( count( $fields ) >= 12 ) {
                $fields[] = '(+more)';
                break;
            }

            $clean = substr( preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $key ), 0, 40 );
            if ( $clean !== '' ) {
                $fields[] = $clean;
            }
        }

        return empty( $fields ) ? '(none)' : implode( ', ', $fields );
    }

    /**
     * Detect an inbound /orders/update body that was delivered to this route.
     *
     * Names the actual mistake in the log line instead of leaving "no api_key"
     * to be interpreted: the two endpoints take unrelated payloads, so a body
     * carrying the order_id that TCGConnect_Orders::update_order_custom() requires,
     * plus any of its optional fields, can only have come from the order-update
     * caller pointed at the wrong URL. Diagnostics keeps the message and drops
     * structured context, so this has to be in the sentence to be seen at all.
     *
     * @param mixed $data
     * @return bool
     */
    private static function looks_like_order_update_payload( $data ) {
        if ( ! is_array( $data ) || ! isset( $data['order_id'] ) ) {
            return false;
        }

        $order_update_fields = array(
            'status',
            'parcels',
            'custom_fields',
            'shipping_address',
            'collection_address',
            'send_details',
            'order_from',
            'billing',
            'shipping',
        );

        foreach ( $order_update_fields as $field ) {
            if ( array_key_exists( $field, $data ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect the Diagnostics loopback probe (see send_self_test_request()).
     *
     * @param mixed $data
     * @return bool
     */
    private static function is_self_test_payload( $data ) {
        return is_array( $data ) && ! empty( $data['__tcgconnect_self_test'] );
    }

    // ---------------------------------------------------------------------------
    // Rate fetching
    // ---------------------------------------------------------------------------

    /**
     * Fetch shipping rates from the TCG API for the given address and parcel list.
     *
     * Results are cached in three layers (runtime → session → transient) to
     * minimise blocking API calls during checkout.
     *
     * @param array $destination_address Shipping address fields.
     * @param array $items               Parcel dimension/weight entries.
     * @param float $parcel_price        Total parcel value excluding shipping.
     * @return array|WP_Error            Normalised response array with a 'rates' key, or WP_Error on failure.
     */
    public static function get_rates( $destination_address, $items = array(), $parcel_price = 0 ) {
        $creds = self::get_credentials();

        if ( is_wp_error( $creds ) ) {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG API: Missing configuration for rates API', array(), 'warning' );
            }
            return $creds;
        }

        $cache_enabled = (bool) apply_filters( 'tcgconnect_enable_rate_cache', true );
        $cache_ttl     = (int)  apply_filters( 'tcgconnect_rates_cache_ttl',   5 * MINUTE_IN_SECONDS );
        $cache_key     = '';

        if ( $cache_enabled && $cache_ttl > 0 ) {
            $cache_key = self::build_rates_cache_key( $creds, $destination_address, $items, $parcel_price );
            $cached    = self::get_cached_rates( $cache_key );
            if ( $cached !== null ) {
                return $cached;
            }
        }

        // FunnelKit and some checkout customisers can refresh shipping before
        // address_2 is fully synced into the request/customer objects. Do not
        // suppress TCG rates in that state; instead fall back to city/state so
        // the API can still resolve live rates.
        $address_2 = (string) (
            $destination_address['address_2']  ??
            $destination_address['address2']   ??
            $destination_address['local_area'] ??
            ''
        );
        if ( trim( $address_2 ) === '' ) {
            $fallback_local_area = (string) (
                $destination_address['city']  ??
                $destination_address['state'] ??
                ''
            );
            if ( $fallback_local_area !== '' ) {
                $destination_address['address_2'] = $fallback_local_area;
                $destination_address['local_area'] = $fallback_local_area;
            }

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log(
                    'TCG API: address_2 empty; falling back to city/state for rates request.',
                    array(
                        'destination' => $destination_address,
                        'fallback_local_area' => $fallback_local_area,
                    ),
                    'warning'
                );
            }
        }

        $url     = rtrim( $creds['site_url'], '/' ) . '/api/v1/account-store/rates';
        $body    = array(
            'shipping_address' => $destination_address,
            'parcel_price'     => (float) $parcel_price,
            'parcels'          => $items,
        );
        $headers = array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $creds['bearer_token'],
            'site-code'     => $creds['site_key'],
        );
        $request_context = array(
            'url'      => $url,
            'endpoint' => $url,
            'headers'  => $headers,
            'payload'  => $body,
        );

        try {
            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG API: Sending rates request', $request_context, 'info' );
            }

            $response = wp_remote_post( $url, array(
                'body'    => wp_json_encode( $body ),
                'headers' => $headers,
                'timeout' => 15, // Reduced from 20 – fail faster on stalled connections.
            ) );

            if ( is_wp_error( $response ) ) {
                TCGConnect_Logger::log( 'TCG API Error (get_rates): ' . $response->get_error_message(), $request_context, 'error' );
                return new WP_Error( 'api_error', 'Failed to get rates from TCG API' );
            }

            $response_code = wp_remote_retrieve_response_code( $response );
            $response_body = wp_remote_retrieve_body( $response );

            if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) {
                TCGConnect_Logger::log( 'TCG API: Rates response received', array_merge( $request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                ) ), 'info' );
            }

            if ( $response_code !== 200 ) {
                $api_error = TCGConnect_Logger::extract_api_error_message( $response_body );
                TCGConnect_Logger::log( 'TCG API Error (get_rates): HTTP ' . $response_code . ' – ' . $api_error, array_merge( $request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                ) ), 'error' );
                return new WP_Error( 'api_error', sprintf( 'TCG API returned error %d: %s', $response_code, $api_error ) );
            }

            if ( ! is_string( $response_body ) || trim( $response_body ) === '' ) {
                TCGConnect_Logger::log( 'TCG API Error (get_rates): Empty response body', $request_context, 'error' );
                return new WP_Error( 'invalid_response', 'Empty response from TCG API' );
            }

            $data = json_decode( $response_body, true );
            if ( json_last_error() !== JSON_ERROR_NONE ) {
                TCGConnect_Logger::log( 'TCG API Error (get_rates): Invalid JSON response', array_merge( $request_context, array(
                    'json_error'    => json_last_error_msg(),
                    'response_body' => $response_body,
                ) ), 'error' );
                return new WP_Error( 'invalid_response', 'Invalid JSON response from TCG API' );
            }

            // Normalise the response so callers always receive array( 'rates' => [...] ).
            $data = self::normalise_rates_response( $data, $request_context );

            if ( $cache_enabled && $cache_ttl > 0 && $cache_key !== '' ) {
                self::set_cached_rates( $cache_key, $data, $cache_ttl );
            }

            return $data;

        } catch ( Throwable $e ) {
            TCGConnect_Logger::log( 'TCG API Exception (get_rates): ' . $e->getMessage(), $request_context, 'error' );
            return new WP_Error( 'api_exception', 'Unexpected error while fetching rates' );
        }
    }

    /**
     * Normalize checkout delivery-location labels for the Nexus locker endpoint.
     *
     * @param mixed $type Selected delivery address type.
     * @return string Empty string when the value is not a supported type.
     */
    public static function normalise_locker_delivery_address_type( $type ) {
        $type = strtolower( trim( preg_replace( '/[\s_-]+/', ' ', (string) $type ) ) );

        if ( in_array( $type, array( 'pickup', 'point', 'pickup point' ), true ) ) {
            return 'pickup point';
        }

        return in_array( $type, array( 'locker', 'kiosk' ), true ) ? $type : '';
    }

    /**
     * Convert WooCommerce's South African state code into the province name
     * expected by /api/v1/get-nexus-locker-data.
     *
     * Full province names are accepted too, including the common ZA- prefix on
     * state codes emitted by some checkout implementations.
     *
     * @param mixed $province Province name or WooCommerce state code.
     * @return string
     */
    public static function normalise_locker_province( $province ) {
        $province = trim( (string) $province );
        if ( $province === '' ) {
            return '';
        }

        $province_map = array(
            'EC'  => 'Eastern Cape',
            'FS'  => 'Free State',
            'GP'  => 'Gauteng',
            'KZN' => 'KwaZulu-Natal',
            'LP'  => 'Limpopo',
            'MP'  => 'Mpumalanga',
            'NC'  => 'Northern Cape',
            'NW'  => 'North West',
            'WC'  => 'Western Cape',
        );

        $code = strtoupper( preg_replace( '/^ZA[-_]/i', '', $province ) );
        if ( isset( $province_map[ $code ] ) ) {
            return $province_map[ $code ];
        }

        foreach ( $province_map as $province_name ) {
            if ( strcasecmp( $province, $province_name ) === 0 ) {
                return $province_name;
            }
        }

        return $province;
    }

    /**
     * Convert the Nexus response into the stable record shape used by the
     * checkout map and locker-selection session payload.
     *
     * @param mixed  $payload               Decoded Nexus API response.
     * @param string $delivery_address_type Selected locker/kiosk/pickup type.
     * @return array
     */
    public static function normalise_nexus_locker_data( $payload, $delivery_address_type ) {
        $delivery_address_type = self::normalise_locker_delivery_address_type( $delivery_address_type );
        $records = is_array( $payload ) && isset( $payload['data'] ) && is_array( $payload['data'] )
            ? $payload['data']
            : array();
        $lockers = array();

        foreach ( $records as $record ) {
            if ( ! is_array( $record ) ) {
                continue;
            }

            $code = isset( $record['pickup_point_id'] ) && is_scalar( $record['pickup_point_id'] )
                ? trim( (string) $record['pickup_point_id'] )
                : '';
            if ( $code === '' ) {
                continue;
            }

            $address_data = isset( $record['address'] ) && is_array( $record['address'] )
                ? $record['address']
                : array();
            $address = isset( $address_data['entered_address'] ) && is_scalar( $address_data['entered_address'] )
                ? trim( (string) $address_data['entered_address'] )
                : '';

            if ( $address === '' ) {
                $address_parts = array();
                foreach ( array( 'street_address', 'local_area', 'city', 'code', 'zone', 'country' ) as $field ) {
                    if ( isset( $address_data[ $field ] ) && is_scalar( $address_data[ $field ] ) ) {
                        $value = trim( (string) $address_data[ $field ] );
                        if ( $value !== '' && ! in_array( $value, $address_parts, true ) ) {
                            $address_parts[] = $value;
                        }
                    }
                }
                $address = implode( ', ', $address_parts );
            }

            $latitude = $record['lat'] ?? ( $address_data['lat'] ?? null );
            $longitude = $record['lng'] ?? ( $address_data['lng'] ?? null );

            $lockers[] = array(
                'code'      => $code,
                'name'      => isset( $record['name'] ) && is_scalar( $record['name'] ) ? trim( (string) $record['name'] ) : '',
                'address'   => $address,
                'latitude'  => is_numeric( $latitude ) ? (float) $latitude : null,
                'longitude' => is_numeric( $longitude ) ? (float) $longitude : null,
                'type'      => array( 'name' => $delivery_address_type ),
            );
        }

        return $lockers;
    }

    // ---------------------------------------------------------------------------
    // Credential helpers
    // ---------------------------------------------------------------------------

    /**
     * Load and cache API credentials for the current request.
     * Prevents repeated get_option() DB queries when multiple rate calls happen.
     *
     * @return array|WP_Error
     */
    private static function get_credentials() {
        if ( self::$credentials !== null ) {
            return self::$credentials;
        }

        $site_url     = is_callable( array( 'TCGConnect_Admin', 'get_api_base_url' ) ) ? TCGConnect_Admin::get_api_base_url() : ( defined( 'TCGCONNECT_API_URL' ) ? TCGCONNECT_API_URL : 'https://api-tcg.co.za' );
        $site_key     = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_site_key() : (string) get_option( 'tcgconnect-site-key', '' );
        $bearer_token = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_bearer_token() : (string) get_option( 'tcgconnect-api-key', '' );

        if ( empty( $site_url ) || empty( $site_key ) || empty( $bearer_token ) ) {
            // Return error but do NOT cache – config may be fixed within the same request (unlikely but safe).
            return new WP_Error( 'missing_config', 'TCG API configuration incomplete' );
        }

        self::$credentials = compact( 'site_url', 'site_key', 'bearer_token' );
        return self::$credentials;
    }

    /**
     * Invalidate the in-request credential cache (e.g. after update_bearer_token).
     */
    public static function flush_credentials_cache() {
        self::$credentials = null;
    }

    // ---------------------------------------------------------------------------
    // Response normalisation
    // ---------------------------------------------------------------------------

    /**
     * Ensure the decoded API response always has the shape array( 'rates' => [...] ).
     *
     * @param mixed  $data     json_decode result.
     * @param array $request_context Request URL and headers for logging context.
     * @return array
     */
    private static function normalise_rates_response( $data, $request_context ) {
        if ( $data === null ) {
            TCGConnect_Logger::log( 'TCG API Warning (get_rates): Null JSON payload', $request_context, 'warning' );
            return array( 'rates' => array() );
        }

        if ( is_array( $data ) && ! isset( $data['rates'] ) ) {
            // Top-level list → wrap it.
            if ( array_values( $data ) === $data ) {
                $data = array( 'rates' => $data );
            } else {
                $data['rates'] = array();
            }
        }

        if ( ! isset( $data['rates'] ) || ! is_array( $data['rates'] ) ) {
            TCGConnect_Logger::log( 'TCG API Warning (get_rates): Missing/invalid rates field', array_merge( $request_context, array(
                'decoded_type' => gettype( $data ),
            ) ), 'warning' );
            $data['rates'] = array();
        }

        if ( empty( $data['rates'] ) ) {
            TCGConnect_Logger::log( 'TCG API Warning (get_rates): Empty rates returned', $request_context, 'warning' );
        } else {
            foreach ( $data['rates'] as $index => $rate ) {
                if ( ! is_array( $rate ) ) {
                    continue;
                }

                $data['rates'][ $index ]['service_type'] = self::normalise_rate_service_type( $rate );
            }
        }

        return $data;
    }

    /**
     * Derive the canonical service type for a single rate entry.
     *
     * A non-empty destination identifies a terminal-delivery rate. Its
     * locker_type/type selects Locker, Kiosk, or Pickup Point. Rates without a
     * destination remain normal residential shipping methods.
     *
     * @param array $rate
     * @return string
     */
    private static function normalise_rate_service_type( $rate ) {
        $service_level = ( ! empty( $rate['service_level'] ) && is_array( $rate['service_level'] ) ) ? $rate['service_level'] : array();
        if ( empty( $rate['destination'] ) || ! is_array( $rate['destination'] ) ) {
            return 'residential';
        }

        $destination_types = array(
            $rate['destination']['locker_type'] ?? '',
            $rate['destination']['type'] ?? '',
        );

        foreach ( $destination_types as $destination_type ) {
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

        $check = strtolower( implode( ' ', array_filter( array(
            $service_level['description'] ?? '',
            $service_level['name'] ?? '',
            $service_level['code'] ?? '',
        ) ) ) );

        if ( strpos( $check, 'kiosk' ) !== false ) {
            return 'kiosk';
        }

        if ( strpos( $check, 'pickup' ) !== false && strpos( $check, 'point' ) !== false ) {
            return 'pickup point';
        }

        return 'locker';
    }

    // ---------------------------------------------------------------------------
    // Cache helpers
    // ---------------------------------------------------------------------------

    /**
     * Build a stable, namespaced cache key from credentials + request parameters.
     *
     * @param array $creds
     * @param array $destination_address
     * @param array $items
     * @param float $parcel_price
     * @return string
     */
    private static function build_rates_cache_key( $creds, $destination_address, $items, $parcel_price = 0 ) {
        $currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
        $payload  = array(
            'site_url'    => $creds['site_url'],
            'site_key'    => $creds['site_key'],
            'bearer'      => $creds['bearer_token'],
            'currency'    => $currency,
            'destination'  => $destination_address,
            'parcel_price' => (float) $parcel_price,
            'items'        => $items,
        );
        return 'tcgconnect_rates_' . md5( wp_json_encode( $payload ) );
    }

    /**
     * Retrieve cached rates (runtime → session → transient).
     *
     * @param string $cache_key
     * @return array|null  null if no valid cache entry exists.
     */
    private static function get_cached_rates( $cache_key ) {
        // 1. Runtime cache (fastest – no I/O).
        if ( isset( self::$runtime_rates_cache[ $cache_key ] ) ) {
            return self::$runtime_rates_cache[ $cache_key ];
        }

        // 2. WC session cache.
        if ( function_exists( 'WC' ) && WC()->session ) {
            $cache = WC()->session->get( 'tcgconnect_rates_cache', array() );
            if ( isset( $cache[ $cache_key ] ) && is_array( $cache[ $cache_key ] ) ) {
                $entry = $cache[ $cache_key ];
                if ( isset( $entry['expires'] ) && $entry['expires'] >= time() && array_key_exists( 'data', $entry ) ) {
                    self::$runtime_rates_cache[ $cache_key ] = $entry['data'];
                    return $entry['data'];
                }
                // Evict stale entry to keep session tidy.
                unset( $cache[ $cache_key ] );
                WC()->session->set( 'tcgconnect_rates_cache', $cache );
            }
            return null;
        }

        // 3. Transient fallback.
        $cached = get_transient( $cache_key );
        if ( $cached !== false ) {
            self::$runtime_rates_cache[ $cache_key ] = $cached;
            return $cached;
        }

        return null;
    }

    /**
     * Persist rates to all available cache layers.
     *
     * @param string $cache_key
     * @param array  $data
     * @param int    $ttl  Seconds.
     */
    private static function set_cached_rates( $cache_key, $data, $ttl ) {
        self::$runtime_rates_cache[ $cache_key ] = $data;

        if ( function_exists( 'WC' ) && WC()->session ) {
            $cache = WC()->session->get( 'tcgconnect_rates_cache', array() );
            if ( ! is_array( $cache ) ) {
                $cache = array();
            }
            $cache[ $cache_key ] = array(
                'expires' => time() + (int) $ttl,
                'data'    => $data,
            );
            WC()->session->set( 'tcgconnect_rates_cache', $cache );
            return;
        }

        set_transient( $cache_key, $data, (int) $ttl );
    }

    // ---------------------------------------------------------------------------
    // Utility helpers
    // ---------------------------------------------------------------------------

    /**
     * Resolve settings credentials consistently for REST and custom routes.
     * The explicit site-key header takes precedence over Authorization.
     * Only fixed source names and presence flags enter diagnostic summaries.
     *
     * @param WP_REST_Request|null $request Optional REST request.
     * @param string $authorization Optional caller-supplied Authorization header.
     * @return array
     */
    private static function get_settings_authentication( $request = null, $authorization = '' ) {
        $headers = function_exists( 'getallheaders' ) ? getallheaders() : array();
        $candidates = array();
        foreach ( array( 'site-key' => 'SITE_KEY', 'authorization' => 'AUTHORIZATION' ) as $name => $server_name ) {
            if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
                $candidates[ 'REST ' . $name ] = $request->get_header( $name );
            }
            if ( 'authorization' === $name ) {
                $candidates['supplied Authorization'] = $authorization;
            }
            foreach ( array( 'HTTP_', 'REDIRECT_HTTP_' ) as $prefix ) {
                $source = $prefix . $server_name;
                $candidates[ $source ] = isset( $_SERVER[ $source ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $source ] ) ) : '';
            }
            foreach ( (array) $headers as $header_name => $value ) {
                if ( 0 === strcasecmp( (string) $header_name, $name ) ) {
                    $candidates[ 'getallheaders ' . $name ] = $value;
                }
            }
        }

        $site_key = '';
        $selected = 'none';
        $presence = array();
        foreach ( $candidates as $source => $value ) {
            $value = is_string( $value ) ? trim( $value ) : '';
            $presence[] = $source . '=' . ( '' !== $value ? 'present' : 'absent' );
            if ( '' === $value || 'none' !== $selected ) {
                continue;
            }
            $selected = $source;
            if ( false !== stripos( $source, 'authorization' ) && preg_match( '/^Bearer\s+(\S+)$/i', $value, $matches ) ) {
                $value = $matches[1];
            }
            $site_key = sanitize_text_field( $value );
        }

        return array(
            'site_key' => $site_key,
            'summary'  => 'Authentication headers: ' . implode( ', ', $presence ) . '. Selected source: ' . $selected . '.',
        );
    }

    /** Record REST permission failures in the plugin diagnostics, without secrets. */
    private static function log_rest_authentication_failure( $request, $authentication, $reason, $status ) {
        $data = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : array();
        if ( self::is_self_test_payload( $data ) ) {
            return;
        }
        TCGConnect_Logger::log(
            'TCG Settings: /settings/updatekey REJECTED (HTTP ' . $status . ') - '
                . ( 'missing' === $reason ? 'no usable site-key or Authorization header was visible to the plugin.' : 'the site key sent does not match the configured store site key.' )
                . ' Stored bearer token unchanged. ' . $authentication['summary'],
            array( 'endpoint' => self::get_request_path() ),
            'warning'
        );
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
     * Return the current request path without the query string.
     *
     * @return string
     */
    private static function get_request_path() {
        if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
            return '';
        }

        return (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
    }

    // ---------------------------------------------------------------------------
    // Diagnostics: inbound-route self-test
    // ---------------------------------------------------------------------------

    /**
     * Run a loopback self-test against the 3 settings-update route variants.
     *
     * Follows WordPress core's own WP_Site_Health loopback-request pattern
     * (sslverify via the https_local_ssl_verify filter, short timeout) so
     * results are consistent with what Site Health itself would report for a
     * loopback failure. Unlike core, no session cookies are forwarded — see
     * send_self_test_request().
     *
     * Sends a deliberately invalid/absent site-key so the request can never
     * "succeed" for real — the goal is only to prove the request reached this
     * plugin's own validation code, see interpret_self_test_response().
     *
     * @return array[] List of { label, status, message, http_code }.
     */
    public static function run_route_self_test() {
        $routes = array(
            array(
                'label' => 'Settings update — legacy (/api/v1/settings/updatekey)',
                'url'   => home_url( '/api/v1/settings/updatekey' ),
            ),
            array(
                'label' => 'Settings update — preferred (/tcg-api/v1/settings/updatekey)',
                'url'   => home_url( '/tcg-api/v1/settings/updatekey' ),
            ),
            array(
                'label' => 'Settings update — REST (/wp-json/tcgconnect/v1/settings/updatekey)',
                'url'   => rest_url( 'tcgconnect/v1/settings/updatekey' ),
            ),
        );

        $results = array();
        foreach ( $routes as $route ) {
            $response = self::send_self_test_request( $route['url'] );
            $results[] = array_merge(
                array( 'label' => $route['label'] ),
                self::interpret_self_test_response( $response )
            );
        }

        return $results;
    }

    /**
     * Perform the loopback request shared by all TCG route self-tests.
     *
     * NO COOKIES ARE FORWARDED. The administrator's WordPress session cookies
     * (wordpress_logged_in_*, wordpress_sec_*, …) are authentication secrets and
     * are never read, copied, logged, or transmitted by this plugin. Beyond the
     * obvious security reason, forwarding them would also make this test lie:
     * the routes under test are called by TCG's own servers with no session at
     * all, so an anonymous request is the only one that reproduces what a real
     * inbound call sees. A force-login or membership plugin that would swallow
     * a real TCG callback must be visible here, and it only is when the
     * loopback request is anonymous too.
     *
     * @param string $url
     * @return array|WP_Error
     */
    public static function send_self_test_request( $url ) {
        return wp_remote_post( $url, array(
            'timeout'   => 8,
            'blocking'  => true,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback filter, applied exactly as WP_Site_Health does; not a hook this plugin defines.
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
            'cookies'   => array(),
            'headers'   => array(
                'Content-Type'  => 'application/json',
                'Cache-Control' => 'no-cache',
            ),
            'body'      => wp_json_encode( array( '__tcgconnect_self_test' => true ) ),
        ) );
    }

    /**
     * Interpret a self-test response, distinguishing "reached our plugin and was
     * correctly rejected for lacking real credentials" (ok) from "never reached
     * our plugin at all" (error — likely rewrite/htaccess issue) from "reached
     * something else that intercepted the request" (error — likely a security/
     * firewall/REST-blocking plugin) from "loopback itself is broken" (warning —
     * hosting/environment limitation, not evidence either way).
     *
     * Every TCG route answers through the REST API (WP_REST_Response or a
     * WP_Error from its permission callback), a JSON object containing at least one of
     * 'success', 'error', or a 'status' of 'success'/'error' — nothing else on
     * the site could plausibly produce that exact shape, so its presence proves
     * the request reached our own code, regardless of the specific HTTP status
     * or message text returned.
     *
     * @param array|WP_Error $response
     * @return array{status: string, message: string, http_code: int|null}
     */
    public static function interpret_self_test_response( $response ) {
        if ( is_wp_error( $response ) ) {
            return array(
                'status'    => 'warning',
                'message'   => 'Could not verify (loopback request failed): ' . $response->get_error_message(),
                'http_code' => null,
            );
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        $body      = wp_remote_retrieve_body( $response );
        $decoded   = ( is_string( $body ) && $body !== '' ) ? json_decode( $body, true ) : null;

        $is_our_json = is_array( $decoded ) && (
            array_key_exists( 'success', $decoded ) ||
            array_key_exists( 'error', $decoded ) ||
            ( isset( $decoded['code'] ) && is_string( $decoded['code'] ) && strpos( $decoded['code'], 'tcgconnect_' ) === 0 ) ||
            ( isset( $decoded['status'] ) && in_array( $decoded['status'], array( 'success', 'error' ), true ) )
        );

        if ( $is_our_json ) {
            return array(
                'status'    => 'ok',
                'message'   => 'Route reachable — received a TCG API response' . ( $http_code ? " (HTTP {$http_code})." : '.' ) . ' Authentication header delivery was not tested.',
                'http_code' => $http_code,
            );
        }

        if ( (int) $http_code === 404 ) {
            return array(
                'status'    => 'error',
                'message'   => 'Route not reachable — request returned a generic 404, not a TCG API response. Likely cause: permalink/.htaccess/rewrite rules need repair.',
                'http_code' => $http_code,
            );
        }

        return array(
            'status'    => 'error',
            'message'   => 'Route intercepted by another plugin/service before reaching TCG (response was not TCG\'s own JSON). Check REST API restriction / firewall plugins.',
            'http_code' => $http_code,
        );
    }
}
