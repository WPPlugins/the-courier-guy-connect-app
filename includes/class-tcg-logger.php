<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Logger
 *
 * Centralised, non-blocking log dispatcher for The Courier Guy Connect App.
 *
 * HOW IT WORKS:
 *   1. A JSON log entry is built with timestamp (UTC ISO-8601), level, plugin
 *      version, message, request URL, request headers, and optional context.
 *   2. The entry is stored in a local, capped ring buffer that the wp-admin
 *      Diagnostics tab reads. This always happens and never leaves the site.
 *   3. The entry is POSTed to the TCG store-logging endpoint ONLY when the store
 *      administrator has explicitly opted in (see remote_logging_enabled()).
 *      When they have, the POST is non-blocking so it never adds latency to the
 *      page that triggered it.
 *   4. If remote dispatch is off, unavailable, or credentials are missing, the
 *      entry falls back to WordPress's error_log().
 *   5. A static $is_sending flag prevents infinite recursion in case the HTTP
 *      client itself triggers another log call.
 *
 * REMOTE DISPATCH IS OPT-IN:
 *   Nothing is sent to TCG's logging endpoint unless the site administrator
 *   turns on WP Admin → TCG App → Diagnostics → "Send diagnostic logs to TCG".
 *   The setting is stored in the 'tcgconnect-remote-logging-enabled' option and is OFF
 *   by default, on fresh installs and on upgrades alike. With it off, the plugin
 *   still works exactly the same and diagnostics remain fully readable locally —
 *   only the outbound copy is withheld.
 *
 * LOG LEVELS:
 *   'error'   – always sent; something went wrong that the site owner should know.
 *   'warning' – always sent; degraded behaviour but recoverable.
 *   'info'    – only sent when TCGCONNECT_DEBUG is true; verbose operational detail.
 *
 * DEBUG LOGGING:
 *   Callers that emit 'info'-level entries MUST guard them with:
 *     if ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) { TCGConnect_Logger::log( ..., 'info' ); }
 *   This keeps production logs clean and avoids unnecessary remote HTTP calls.
 *   Enable debug logging by uncommenting in const.php or adding to wp-config.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - No global functions are defined.
 *   - The logger never throws; all paths are wrapped in try/catch.
 *   - Fallback_log() only calls the native error_log() which is always available.
 *
 * TODO (future): Add a local WC Logger channel (wc_get_logger()) as a second
 *   fallback so store owners can read TCG logs directly from WooCommerce → Status
 *   → Logs without needing server log access.
 */
class TCGConnect_Logger {

    /** Guards against re-entrant log calls during a remote dispatch attempt. */
    private static $is_sending = false;

    private static $shutdown_registered = false;
    private static $memory_reserve = null;
    private static $is_writing = false;

    /** Register before loading the remaining plugin files. */
    public static function register_fatal_error_handler() {
        if ( self::$shutdown_registered ) {
            return;
        }
        self::$shutdown_registered = true;
        // Leave enough memory to make a best-effort record after exhaustion.
        self::$memory_reserve = str_repeat( ' ', 262144 );
        register_shutdown_function( array( __CLASS__, 'capture_fatal_error' ) );
    }

    /** Capture plugin fatals without replacing WordPress recovery handling. */
    public static function capture_fatal_error() {
        $error = error_get_last();
        self::$memory_reserve = null;
        if ( ! is_array( $error ) || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
            return;
        }
        $root = str_replace( '\\', '/', dirname( __DIR__ ) ) . '/';
        $file = str_replace( '\\', '/', $error['file'] );
        $message = str_replace( '\\', '/', $error['message'] );
        if ( strpos( $file, $root ) !== 0 && strpos( $message, $root ) === false ) {
            return;
        }
        self::log_php_error( 'TCG PHP fatal error', $error['message'], $error['file'], $error['line'] );
    }

    /** Record location and error text, without stack arguments or request data. */
    public static function log_php_error( $label, $message, $file, $line ) {
        $root = str_replace( '\\', '/', dirname( __DIR__ ) ) . '/';
        $file = str_replace( '\\', '/', $file );
        $file = strpos( $file, $root ) === 0 ? substr( $file, strlen( $root ) ) : basename( $file );
        $message = preg_split( '/\r?\n/', (string) $message )[0];
        $message = str_replace( $root, '', $message );
        self::log( $label . ': ' . substr( $message, 0, 1000 ), array(
            'source' => 'php',
            'file'   => $file,
            'line'   => (int) $line,
        ), 'error' );
    }

    /** Max entries kept in the local, always-available ring buffer (see append_to_local_buffer()). */
    const MAX_LOCAL_ENTRIES = 50;

    /** Option holding the administrator's opt-in for outbound log dispatch. */
    const REMOTE_LOGGING_OPTION = 'tcgconnect-remote-logging-enabled';

    /**
     * Has the store administrator opted in to sending diagnostic logs to TCG?
     *
     * Defaults to false — a site that has never visited the setting, and a site
     * upgrading from a version that predates it, both count as "not opted in".
     * Only an explicit '1' stored by the Diagnostics tab enables outbound
     * dispatch, so no log entry can leave the site by accident.
     *
     * @return bool
     */
    public static function remote_logging_enabled() {
        return get_option( self::REMOTE_LOGGING_OPTION, '0' ) === '1';
    }

    /**
     * Dispatch a log entry.
     *
     * @param string|mixed $message    Human-readable message.  Non-scalar values are JSON-encoded.
     * @param array        $context    Optional key-value pairs for structured context.
     * @param string       $level      'error' | 'warning' | 'info'  (default: 'info')
     */
    public static function log( $message, $context = array(), $level = 'info' ) {
        self::write( $message, $context, $level, false );
    }

    /**
     * Log an order-lifecycle event that is ALWAYS recorded, regardless of TCGCONNECT_DEBUG.
     *
     * Unlike log(), 'info'-level entries are neither dropped in production nor
     * excluded from the local diagnostics ring buffer, so the wp-admin
     * Diagnostics tab can always answer "was this order sent to TCG, and if
     * not, why?". Reserve this for one entry per order per outcome (sent /
     * skipped / failed) – routine detail still belongs in log().
     *
     * @param string|mixed $message
     * @param array        $context
     * @param string       $level
     */
    public static function log_order_event( $message, $context = array(), $level = 'info' ) {
        self::write( $message, $context, $level, true );
    }

    /**
     * Log a non-order event that is ALWAYS recorded, regardless of TCGCONNECT_DEBUG.
     *
     * Same always-record semantics as log_order_event() (see above) for events
     * that are not tied to an order — currently the inbound credential updates
     * pushed by TCG on /settings/updatekey, which are the only remote-triggerable
     * way a connected store can end up reading "Setup Incomplete". A trace that
     * only exists when TCGCONNECT_DEBUG happened to be on before the incident is no
     * trace at all, so these bypass the production info-gate.
     *
     * Reserve this for rare, high-value events — the local buffer is capped at
     * MAX_LOCAL_ENTRIES and every forced entry costs one slot that an actual
     * error could have used. Routine detail still belongs in log().
     *
     * @param string|mixed $message
     * @param array        $context
     * @param string       $level
     */
    public static function log_always( $message, $context = array(), $level = 'info' ) {
        self::write( $message, $context, $level, true );
    }

    /**
     * Extract the human-readable error message from a TCG API response body.
     *
     * Pulls the conventional JSON error fields ('message', 'error', plus any
     * field-level 'errors' bag) so log entries and diagnostics show WHY a
     * request failed (e.g. "Rates disabled.") instead of only the HTTP status
     * code. Falls back to the raw (tag-stripped, truncated) body for non-JSON
     * responses. Never returns an empty string.
     *
     * @param mixed $response_body Raw response body.
     * @return string
     */
    public static function extract_api_error_message( $response_body ) {
        if ( ! is_string( $response_body ) || trim( $response_body ) === '' ) {
            return 'No response body';
        }

        $decoded = json_decode( $response_body, true );

        if ( is_array( $decoded ) ) {
            $parts = array();

            foreach ( array( 'message', 'error', 'error_message', 'detail' ) as $field ) {
                if ( isset( $decoded[ $field ] ) && is_scalar( $decoded[ $field ] ) && trim( (string) $decoded[ $field ] ) !== '' ) {
                    $parts[] = trim( (string) $decoded[ $field ] );
                    break;
                }
            }

            // Field-level validation bag (e.g. 422 responses): errors => { field: [msg, ...] }.
            if ( isset( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
                foreach ( $decoded['errors'] as $field_errors ) {
                    foreach ( (array) $field_errors as $field_error ) {
                        if ( is_scalar( $field_error ) && trim( (string) $field_error ) !== '' ) {
                            $parts[] = trim( (string) $field_error );
                        }
                    }
                }
            }

            if ( ! empty( $parts ) ) {
                return substr( implode( ' | ', array_unique( $parts ) ), 0, 500 );
            }
        }

        $plain = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $response_body ) ) );
        return $plain !== '' ? substr( $plain, 0, 300 ) : 'No response body';
    }

    /**
     * Shared implementation for log() / log_order_event().
     *
     * @param string|mixed $message
     * @param array        $context
     * @param string       $level
     * @param bool         $always_record  Bypass the production info-gate and force
     *                                     the entry into the local diagnostics buffer.
     */
    private static function write( $message, $context, $level, $always_record ) {
        if ( self::$is_writing ) {
            return;
        }
        self::$is_writing = true;
        try {
            self::dispatch( $message, $context, $level, $always_record );
        } catch ( Throwable $e ) {
            // Logging must not turn a recoverable application error into a fatal.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort logger failure record.
            error_log( 'TCG Logger could not record an entry: ' . $e->getMessage() . '; original message: ' . ( is_scalar( $message ) ? (string) $message : 'Non-scalar log message' ) );
        } finally {
            self::$is_writing = false;
        }
    }

    /**
     * Mask credentials anywhere in a log context before it is stored, written
     * to error_log() or (when opted in) sent: Authorization headers, the
     * bearer token / API key, and the site code or site key.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function redact_secrets( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        foreach ( $value as $key => $item ) {
            $normalised = is_string( $key ) ? strtolower( str_replace( array( '-', '_', ' ' ), '', $key ) ) : '';
            if ( in_array( $normalised, array( 'authorization', 'bearertoken', 'apikey', 'sitecode', 'sitekey', 'token', 'password' ), true ) ) {
                if ( is_scalar( $item ) && '' !== (string) $item ) {
                    $value[ $key ] = ( 0 === stripos( (string) $item, 'bearer ' ) ) ? 'Bearer *****' : '*****';
                }
                continue;
            }
            if ( is_array( $item ) ) {
                $value[ $key ] = self::redact_secrets( $item );
            }
        }
        return $value;
    }

    private static function dispatch( $message, $context, $level, $always_record ) {
        // Normalise level.
        $valid_levels = array( 'error', 'warning', 'info' );
        $level = ( is_string( $level ) && in_array( $level, $valid_levels, true ) ) ? $level : 'info';

        // Skip info-level entries when not in debug mode to keep production quiet.
        if ( $level === 'info' && ! $always_record && ! ( defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG ) ) {
            return;
        }

        $message_text = is_scalar( $message ) ? (string) $message : wp_json_encode( $message );
        if ( $message_text === false || $message_text === null ) {
            $message_text = 'Unable to encode log message.';
        }

        $context_data = is_array( $context ) ? $context : array( 'context' => $context );
        $context_data = self::redact_secrets( $context_data );

        $entry = array(
            'timestamp'      => gmdate( 'c' ),
            'level'          => $level,
            'plugin_version' => self::plugin_version(),
            'message'        => $message_text,
        );
        if ( ! empty( $context_data ) ) {
            $entry['context'] = $context_data;
        }

        // Always-available local record, independent of remote dispatch success/
        // failure/credentials — see append_to_local_buffer().
        self::append_to_local_buffer( $entry, $always_record );

        // Outbound dispatch is opt-in. Without an explicit opt-in the entry stays
        // on this site: the local buffer above already has it, and error_log()
        // keeps a server-side copy for anyone with log access.
        if ( ! self::remote_logging_enabled() ) {
            self::fallback_log( $entry );
            return;
        }

        // Retrieve endpoint configuration.
        $site_url  = is_callable( array( 'TCGConnect_Admin', 'get_api_base_url' ) ) ? (string) TCGConnect_Admin::get_api_base_url() : (string) get_option( 'tcgconnect-site-url', '' );
        $site_code = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_site_key() : (string) get_option( 'tcgconnect-site-key', '' );

        if ( empty( $site_url ) && defined( 'TCGCONNECT_API_URL' ) ) {
            $site_url = TCGCONNECT_API_URL;
        }

        // Fall back to error_log when remote endpoint is not configured or we are
        // already in the middle of a send attempt (re-entrancy guard).
        if ( empty( $site_url ) || empty( $site_code ) || self::$is_sending ) {
            self::fallback_log( $entry );
            return;
        }

        $endpoint = rtrim( $site_url, '/' ) . '/api/v1/ecommerce-api/store-logging';
        $headers  = array( 'Content-Type' => 'application/json' );

        if ( isset( $context_data['url'] ) && is_string( $context_data['url'] ) && $context_data['url'] !== '' ) {
            $entry['url'] = $context_data['url'];
        } elseif ( isset( $context_data['endpoint'] ) && is_string( $context_data['endpoint'] ) && $context_data['endpoint'] !== '' ) {
            $entry['url'] = $context_data['endpoint'];
        }

        if ( isset( $context_data['headers'] ) && is_array( $context_data['headers'] ) ) {
            $entry['headers'] = $context_data['headers'];
        }

        $encoded  = wp_json_encode( $entry );
        $payload  = array(
            'site_code' => $site_code,
            'platform'  => 'woocommerce',
            'message'   => ( $encoded !== false ) ? $encoded : $message_text,
        );

        try {
            self::$is_sending = true;

            $response = wp_remote_post( $endpoint, array(
                'timeout'  => 5,
                'blocking' => false, // Non-blocking: never adds latency to the page.
                'headers'  => $headers,
                'body'     => wp_json_encode( $payload ),
            ) );

            if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
                self::fallback_log( $entry );
            }

            self::$is_sending = false;

        } catch ( Throwable $e ) {
            self::$is_sending = false;
            self::fallback_log( array(
                'timestamp' => gmdate( 'c' ),
                'level'     => 'error',
                'message'   => 'TCG Logger exception: ' . $e->getMessage(),
                'context'   => $entry,
            ) );
        }
    }

    /**
     * Plugin version stamped onto every log entry.
     *
     * Every entry carries it — remote, error_log fallback and the local
     * diagnostics buffer alike — so a log line read weeks later (or in a TCG
     * support thread) says which build produced it without having to ask the
     * store owner what they had installed at the time.
     *
     * @return string
     */
    private static function plugin_version() {
        return defined( 'TCGCONNECT_VERSION' ) ? (string) TCGCONNECT_VERSION : 'unknown';
    }

    /**
     * Write an entry to the PHP error log when remote dispatch is unavailable.
     *
     * @param array $entry
     */
    private static function fallback_log( $entry ) {
        if ( function_exists( 'error_log' ) ) {
            $encoded = wp_json_encode( $entry );
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Deliberate last-resort fallback when remote log dispatch is unavailable.
            error_log( 'TCG Logger: ' . ( $encoded !== false ? $encoded : 'Unable to encode fallback log entry.' ) );
        }
    }

    /**
     * Append an entry to the local, always-available ring buffer read by the
     * wp-admin Diagnostics tab. Independent of remote dispatch success/failure —
     * this is the one guaranteed-visible record of what the plugin has logged,
     * even before site-key/bearer-token are configured (when remote dispatch is
     * impossible) or when the remote endpoint itself is unreachable.
     *
     * @param array $entry
     * @param bool  $force_info  Keep 'info' entries too (order-lifecycle events
     *                           logged via log_order_event()).
     */
    private static function append_to_local_buffer( $entry, $force_info = false ) {
        // Only error/warning are kept locally — 'info' entries are already gated
        // to TCGCONNECT_DEBUG-only at the top of write(), and would otherwise fill the
        // capped buffer with routine detail that crowds out actionable issues.
        // Order-lifecycle events ($force_info) are the exception: they are the
        // record Diagnostics needs to answer whether an order reached TCG.
        if ( ! isset( $entry['level'] ) || ( $entry['level'] === 'info' && ! $force_info ) ) {
            return;
        }

        $buffer = get_option( 'tcgconnect_recent_log_entries', array() );
        if ( ! is_array( $buffer ) ) {
            $buffer = array();
        }

        // Trim context to keep each stored entry small; the message string alone
        // carries the essential information for a quick diagnostics read.
        $context_summary = '';
        if ( ! empty( $entry['context'] ) && is_array( $entry['context'] ) ) {
            if ( isset( $entry['context']['order_id'] ) ) {
                $context_summary = 'order_id=' . $entry['context']['order_id'];
            } elseif ( isset( $entry['context']['endpoint'] ) ) {
                // Keep only the path — never the backend host/domain, which is
                // considered sensitive infrastructure detail (dev vs live
                // backend) and must not surface in the wp-admin diagnostics UI.
                $context_summary = (string) wp_parse_url( (string) $entry['context']['endpoint'], PHP_URL_PATH );
            } elseif ( isset( $entry['context']['reason'] ) ) {
                // Unhandled JS promise rejection (window 'unhandledrejection'
                // listeners in admin-script.js / checkout-script.js) — this is
                // the one detail that actually explains what went wrong; without
                // it the stored message alone ("Unhandled ... promise rejection")
                // is not actionable.
                $context_summary = 'reason=' . substr( (string) $entry['context']['reason'], 0, 200 );
            } elseif ( isset( $entry['context']['file'] ) ) {
                // Unhandled JS error (window 'error' listeners) — file:line.
                $context_summary = trim(
                    (string) $entry['context']['file'] .
                    ( isset( $entry['context']['line'] ) ? ':' . $entry['context']['line'] : '' )
                );
            }

            // Note which script produced a frontend-logged entry, when present,
            // so it's clear at a glance whether this came from admin-script.js,
            // checkout-script.js, etc. (see TCGConnect_Rates_Plugin::handle_frontend_log()).
            if ( ! empty( $entry['context']['source'] ) ) {
                $context_summary = trim( '[' . $entry['context']['source'] . '] ' . $context_summary );
            }
        }

        $buffer[] = array(
            'timestamp'      => isset( $entry['timestamp'] ) ? $entry['timestamp'] : gmdate( 'c' ),
            'level'          => $entry['level'],
            'plugin_version' => isset( $entry['plugin_version'] ) ? $entry['plugin_version'] : self::plugin_version(),
            'message'        => isset( $entry['message'] ) ? $entry['message'] : '',
            'context'        => $context_summary,
        );

        // Keep only the most recent MAX_LOCAL_ENTRIES.
        if ( count( $buffer ) > self::MAX_LOCAL_ENTRIES ) {
            $buffer = array_slice( $buffer, -self::MAX_LOCAL_ENTRIES );
        }

        update_option( 'tcgconnect_recent_log_entries', $buffer, false );
    }

    /**
     * Retrieve recent locally-buffered log entries for wp-admin diagnostics.
     * Most-recent-first.
     *
     * @param int $limit
     * @return array[]
     */
    public static function get_recent_log_entries( $limit = 20 ) {
        $buffer = get_option( 'tcgconnect_recent_log_entries', array() );
        if ( ! is_array( $buffer ) ) {
            return array();
        }

        $buffer = array_reverse( $buffer );

        $limit = max( 1, min( self::MAX_LOCAL_ENTRIES, (int) $limit ) );
        return array_slice( $buffer, 0, $limit );
    }
}
