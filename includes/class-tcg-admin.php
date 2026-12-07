<?php

defined('ABSPATH') || exit;

class TCGConnect_Admin {

    private static function mask_token($value) {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }

        return '*****';
    }

    private static function infer_legacy_api_environment() {
        $site_url = (string) get_option('tcgconnect-site-url', '');

        // Fresh install, nothing stored yet to infer from — use the const
        // default directly rather than round-tripping through TCGCONNECT_API_URL.
        if ($site_url === '') {
            return self::get_api_environment();
        }

        $site_url = strtolower(rtrim(trim($site_url), '/'));

        $host = wp_parse_url($site_url, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : $site_url;

        if ($host === 'dev.api-tcg.co.za' || strpos($host, 'dev.') === 0) {
            return 'dev';
        }

        if ($host === 'api-tcg.co.za' || strpos($host, 'api-') === 0) {
            return 'live';
        }

        return self::get_api_environment();
    }

    private static function ensure_environment_migrated() {
        if (get_option('tcgconnect-environment-credentials-migrated', '') === '1') {
            return;
        }

        // Old settings identify credential ownership only; they never select the runtime environment.
        $environment = get_option('tcgconnect-api-environment', '');
        if ($environment !== 'dev' && $environment !== 'live') {
            $environment = self::infer_legacy_api_environment();
        }

        // Pre-environment builds kept a single key in this plugin's own
        // unsuffixed option. The generic unprefixed "site-key" option of even
        // older builds is never read (it may belong to another plugin).
        $legacy_site_key = (string) get_option('tcgconnect-site-key', '');
        $legacy_bearer_token = (string) get_option('tcgconnect-api-key', '');
        $site_key_option = self::get_site_key_option($environment);
        $bearer_token_option = self::get_bearer_token_option($environment);

        if ($legacy_site_key !== '' && get_option($site_key_option, '') === '') {
            update_option($site_key_option, $legacy_site_key);
        }

        if ($legacy_bearer_token !== '' && get_option($bearer_token_option, '') === '') {
            update_option($bearer_token_option, $legacy_bearer_token);
        }

        update_option('tcgconnect-site-url', self::get_api_base_url($environment));
        update_option('tcgconnect-site-key', (string) get_option($site_key_option, ''));
        update_option('tcgconnect-api-key', (string) get_option($bearer_token_option, ''));
        update_option('tcgconnect-environment-credentials-migrated', '1');
    }

    public static function get_api_environment() {
        return defined('TCGCONNECT_DEFAULT_API_ENVIRONMENT') && TCGCONNECT_DEFAULT_API_ENVIRONMENT === 'dev' ? 'dev' : 'live';
    }

    public static function get_api_base_url($environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;

        return $environment === 'dev'
            ? 'https://dev.api-tcg.co.za'
            : 'https://api-tcg.co.za';
    }

    /**
     * Host serving the authenticated Nexus locker-data endpoint.
     *
     * The endpoint follows TCGCONNECT_DEFAULT_API_ENVIRONMENT, like rates and orders.
     * Saved site URLs cannot override the configured environment.
     *
     * @return string Base URL, no trailing slash.
     */
    public static function get_lockers_api_base_url() {
        return self::get_api_base_url();
    }

    /**
     * Full URL of the authenticated Nexus locker-data endpoint, without the
     * province and delivery_address_type query parameters appended by callers.
     *
     * @return string
     */
    public static function get_lockers_api_url() {
        return self::get_lockers_api_base_url() . '/api/v1/get-nexus-locker-data';
    }

    public static function get_portal_url($environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;

        return $environment === 'dev'
            ? 'https://dev.tcgconnect.co.za'
            : 'https://tcgconnect.co.za';
    }

    public static function get_site_key_option($environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;

        return $environment === 'live' ? 'tcgconnect-site-key-live' : 'tcgconnect-site-key-dev';
    }

    public static function get_store_ref_option($environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;

        return $environment === 'live' ? 'tcgconnect-store-ref-live' : 'tcgconnect-store-ref-dev';
    }

    /**
     * The store's PUBLIC reference, as issued by TCG.
     *
     * Distinct from the site key on purpose. The site key is a credential:
     * TCGConnect_API::rest_authorize_update_key() and the /orders/* routes accept it
     * on its own, so anything that publishes it hands over control of the
     * store's orders and connection. The store reference identifies the store
     * and authorizes nothing, which is what a customer-facing returns link
     * needs.
     *
     * Empty until TCG pushes one to /settings/updatekey; callers must handle
     * that and fall back rather than assuming it is set.
     *
     * @param string|null $environment
     * @return string
     */
    public static function get_store_ref($environment = null) {
        self::ensure_environment_migrated();
        $environment = $environment === null ? self::get_api_environment() : $environment;
        return (string) get_option(self::get_store_ref_option($environment), '');
    }

    public static function set_store_ref($store_ref, $environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;
        update_option(self::get_store_ref_option($environment), (string) $store_ref);
    }

    public static function get_bearer_token_option($environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;

        return $environment === 'live' ? 'tcgconnect-api-key-live' : 'tcgconnect-api-key-dev';
    }

    public static function get_site_key($environment = null) {
        self::ensure_environment_migrated();
        $environment = $environment === null ? self::get_api_environment() : $environment;
        return get_option(self::get_site_key_option($environment), '');
    }

    public static function get_bearer_token($environment = null) {
        self::ensure_environment_migrated();
        $environment = $environment === null ? self::get_api_environment() : $environment;
        return get_option(self::get_bearer_token_option($environment), '');
    }

    public static function set_site_key($site_key, $environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;
        update_option(self::get_site_key_option($environment), $site_key);

        if ($environment === self::get_api_environment()) {
            update_option('tcgconnect-site-key', $site_key);
        }
    }

    public static function set_bearer_token($bearer_token, $environment = null) {
        $environment = $environment === null ? self::get_api_environment() : $environment;
        update_option(self::get_bearer_token_option($environment), $bearer_token);

        if ($environment === self::get_api_environment()) {
            update_option('tcgconnect-api-key', $bearer_token);
        }
    }

    /**
     * The one check for a site key presented by TCG on an inbound call.
     *
     * Only the key stored for the ACTIVE environment is accepted (compared
     * with hash_equals()). The unsuffixed "tcgconnect-site-key" option is a
     * display/fallback copy for outbound code and is never accepted here, and
     * a key from the other environment is never accepted either.
     *
     * @param mixed $site_key
     * @return bool
     */
    public static function is_valid_site_key($site_key) {
        $site_key = is_string($site_key) ? trim($site_key) : '';
        if ($site_key === '') {
            return false;
        }
        $stored = (string) self::get_site_key(self::get_api_environment());
        return $stored !== '' && hash_equals($stored, $site_key);
    }

    
    /**
     * Suggested wording for the site's privacy policy (Settings → Privacy →
     * Policy Guide), so merchants can tell customers their order details are
     * shared with The Courier Guy.
     */
    public static function add_privacy_policy_content() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content  = '<p class="privacy-policy-tutorial">' . esc_html__('This store uses The Courier Guy Connect App to ship orders with The Courier Guy. Adapt the text below to describe which orders you share (TCG App → Home → Orders sent to TCG).', 'the-courier-guy-connect-app') . '</p>';
        $content .= '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'the-courier-guy-connect-app') . ' </strong>';
        $content .= esc_html__('To deliver your order, we share your name, email address, phone number, billing and delivery addresses, order contents and order number with our courier, The Courier Guy South Africa (Pty) Ltd, through its TCG Connect platform. At checkout, your delivery address and cart contents are sent to The Courier Guy to calculate shipping rates. If you choose delivery to a locker, kiosk or pickup point, the map is provided by OpenStreetMap, which receives your IP address when the map loads. The Courier Guy processes this information under its privacy notice: https://thecourierguy.co.za/popia', 'the-courier-guy-connect-app') . '</p>';

        wp_add_privacy_policy_content('The Courier Guy Connect App', wp_kses_post($content));
    }

    /**
     * Ask administrators of a store that was connected before the data
     * sharing terms existed to review them. Shown only on the Dashboard, the
     * Plugins screen and the WooCommerce orders screens, and only until the
     * terms are accepted. Never shown on the TCG App screen itself, which
     * carries the terms.
     */
    public static function data_terms_notice() {
        if (!current_user_can('manage_options') || !class_exists('TCGConnect_Orders') || TCGConnect_Orders::has_data_sharing_consent()) {
            return;
        }
        if ((string) self::get_site_key() === '') {
            return; // Not connected: the TCG App screen asks for the terms at connection time.
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen && isset($screen->id) ? (string) $screen->id : '';
        if (!in_array($screen_id, array('dashboard', 'plugins', 'edit-shop_order', 'woocommerce_page_wc-orders'), true)) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__('The Courier Guy Connect App: please review the data sharing terms. Until they are accepted, only orders that use TCG shipping are sent to TCG.', 'the-courier-guy-connect-app'),
            esc_url(admin_url('admin.php?page=tcgconnect-app')),
            esc_html__('Review terms', 'the-courier-guy-connect-app')
        );
    }

    public static function add_admin_menu() {
        add_menu_page(
            'TCG App',
            'TCG App',
            'manage_options',
            'tcgconnect-app',
            array(self::class, 'admin_page'),
            'dashicons-networking',
            30
        );
    }
    
    public static function admin_page() {
        try {
            $request_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
            if ($request_method === 'POST') {
                self::handle_form_submission();
            }

            $api_environment = self::get_api_environment();
            $site_key = self::get_site_key($api_environment);
            $bearer_token = self::get_bearer_token($api_environment);

            $site_url = self::get_api_base_url($api_environment);
            self::sync_active_credentials_snapshot($site_url, $site_key, $bearer_token);

            $connection_status = self::check_store_connection($site_url, $site_key, $bearer_token);
            $portal_url = self::get_portal_url($api_environment);

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection, no state change.
            $diagnostics = (isset($_GET['tab']) ? sanitize_key($_GET['tab']) : '') === 'diagnostics' ? self::get_diagnostics_data() : null;

            include TCGCONNECT_PLUGIN_DIR . '/templates/admin-page.php';
        } catch ( Throwable $e ) {
            TCGConnect_Logger::log_php_error( 'TCG admin page failed', $e->getMessage(), $e->getFile(), $e->getLine() );
            echo '<div class="notice notice-error"><p>' . esc_html__( 'TCG App could not finish loading. Check TCG App Diagnostics or the PHP error log and share the latest error with TCG support.', 'the-courier-guy-connect-app' ) . '</p></div>';
        }
    }

    /**
     * Keep the active 'tcgconnect-site-url' / 'tcgconnect-site-key' / 'tcgconnect-api-key' snapshot
     * (still read directly by a few fallback code paths) in sync with
     * whatever the currently active environment resolves to.
     *
     * Never overwrites site-key/bearer-token with an empty value: this runs
     * on every admin_page() load (and on every environment switch), and the
     * active environment's bucket can legitimately be empty (freshly
     * toggled to an environment with no credentials issued yet, or a site
     * auto-classified into the wrong bucket on its first migration). Wiping
     * the mirror in that case looks identical to "the plugin deleted my
     * bearer token" to anything still reading these snapshot option names
     * directly, even though the real per-environment option is untouched.
     */
    private static function sync_active_credentials_snapshot($site_url, $site_key, $bearer_token) {
        if (get_option('tcgconnect-site-url') !== $site_url) {
            update_option('tcgconnect-site-url', $site_url);
        }
        if ($site_key !== '' && get_option('tcgconnect-site-key') !== $site_key) {
            update_option('tcgconnect-site-key', $site_key);
        }
        if ($bearer_token !== '' && get_option('tcgconnect-api-key') !== $bearer_token) {
            update_option('tcgconnect-api-key', $bearer_token);
        }
    }

    private static function check_store_connection($site_url, $site_key, $bearer_token) {
        $result = array(
            'connected' => false,
            'status' => 'disconnected',
            'label' => 'Disconnected',
            'message' => '',
            'color' => '#FF0000',
            'response_code' => null,
        );

        if (empty($site_key) || empty($bearer_token)) {
            $result['status'] = 'missing_credentials';
            $result['label'] = 'Setup Incomplete';
            $result['color'] = '#FFA500';

            if (empty($site_key) && empty($bearer_token)) {
                $result['message'] = 'Site key and bearer token are missing.';
            } elseif (empty($site_key)) {
                $result['message'] = 'Site key is missing.';
            } else {
                $result['message'] = 'Bearer token is missing.';
            }

            return $result;
        }

        $cache_ttl = (int) apply_filters('tcgconnect_connection_check_ttl', 5 * MINUTE_IN_SECONDS);
        // Version the cache so old cached errors cannot still display Disconnected.
        $credential_hash = md5($site_url . '|' . $site_key . '|' . $bearer_token);
        $cache_key = $cache_ttl > 0 ? 'tcgconnect_conn_v2_' . $credential_hash : '';
        $confirmed_key = 'tcgconnect_conn_confirmed_' . $credential_hash;
        if ($cache_key !== '') {
            $cached = get_transient($cache_key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $endpoint = rtrim($site_url, '/') . '/api/v1/check-store-connection';
        $request_context = array('endpoint' => $endpoint);
        $reason = 'network_error';
        $retry_after = 30;
        $known_rejections = array(
            'Invalid Bearer Token.' => 'invalid_bearer_token',
            'Invalid Site Code.' => 'invalid_site_code',
            'Invalid Store Site Code.' => 'invalid_store_site_code',
            'Closed Store.' => 'closed_store',
            'Validation errors occurred.' => 'validation_error',
        );

        try {
            $response = wp_remote_post($endpoint, array(
                'timeout' => 20,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array(
                    'bearer_token' => $bearer_token,
                    'site_key' => $site_key,
                )),
            ));

            if (!is_wp_error($response)) {
                $response_code = (int) wp_remote_retrieve_response_code($response);
                $result['response_code'] = $response_code;
                $data = json_decode(wp_remote_retrieve_body($response), true);
                $valid_flag = is_array($data) && isset($data['success']) && is_bool($data['success']);
                $api_message = is_array($data) && isset($data['message']) && is_string($data['message']) ? trim($data['message']) : '';
                $rejection = isset($known_rejections[$api_message]) ? $known_rejections[$api_message] : '';
                $successful_http = $response_code >= 200 && $response_code < 300;
                $confirmed_rejection = in_array($response_code, array(401, 403), true)
                    || ($response_code === 422 && $rejection !== '');

                if (($successful_http && $valid_flag) || $confirmed_rejection) {
                    $result['connected'] = $successful_http && $data['success'] === true;
                    $result['status'] = $result['connected'] ? 'connected' : 'disconnected';
                    $result['label'] = $result['connected'] ? 'Connected' : 'Disconnected';
                    $result['color'] = $result['connected'] ? '#008000' : '#FF0000';
                    $result['message'] = $result['connected'] ? 'Connection validated successfully.'
                        : ($rejection !== '' ? $api_message : 'TCG rejected the connection. Please check the store credentials.');
                    // A different key, token, or environment must never inherit this result.
                    set_transient($confirmed_key, array('connected' => $result['connected']), DAY_IN_SECONDS);
                    TCGConnect_Logger::log('TCG Admin: Store connection verified', array_merge($request_context, array(
                        'response_code' => $response_code,
                        'connected' => $result['connected'],
                        'reason' => $result['connected'] ? 'verified' : ($rejection !== '' ? $rejection : 'connection_rejected'),
                    )), $result['connected'] ? 'info' : 'warning');
                    return self::cache_connection_result($cache_key, $cache_ttl, $result);
                }

                $reason = $response_code === 429 ? 'rate_limited'
                    : ($response_code >= 500 ? 'server_error' : 'unexpected_response');
                if ($response_code === 429) {
                    $header = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
                    $seconds = ctype_digit($header) ? (int) $header : ($header !== '' ? strtotime($header) - time() : 0);
                    $retry_after = max(30, $seconds);
                }
            }
        } catch (Throwable $e) {
            $reason = 'connection_check_exception';
        }

        // Unavailable verification is not evidence that credentials were revoked.
        $confirmed = get_transient($confirmed_key);
        $has_confirmed = is_array($confirmed) && isset($confirmed['connected']) && is_bool($confirmed['connected']);
        $result['connected'] = $has_confirmed ? $confirmed['connected'] : false;
        $result['status'] = 'verification_unavailable';
        $result['label'] = 'Verification unavailable';
        $result['color'] = '#FFA500';
        $result['message'] = 'TCG connection could not be verified right now. Please try again shortly.';
        if ($has_confirmed) {
            $result['message'] .= $confirmed['connected'] ? ' Last confirmed status: Connected.' : ' Last confirmed status: Disconnected.';
        }
        TCGConnect_Logger::log('TCG Admin: Connection verification unavailable; confirmed status unchanged', array_merge($request_context, array(
            'response_code' => $result['response_code'],
            'reason' => $reason,
            'last_confirmed_connected' => $has_confirmed ? $confirmed['connected'] : null,
        )), 'warning');
        // Retry temporary failures sooner than the normal five-minute cache.
        return self::cache_connection_result($cache_key, $cache_ttl > 0 ? $retry_after : 0, $result);
    }

    private static function cache_connection_result($cache_key, $cache_ttl, $result) {
        if (!empty($cache_key) && $cache_ttl > 0) {
            set_transient($cache_key, $result, $cache_ttl);
        }
        return $result;
    }
    
    private static function handle_form_submission() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'tcgconnect_admin_action')) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        // Diagnostic-log opt-in. The hidden companion field is what tells us the
        // consent form was the thing submitted; an unchecked box posts nothing,
        // so without it we could not distinguish "opted out" from "some other
        // form on this page was submitted" and would silently reset the choice.
        if (isset($_POST['tcgconnect_remote_logging_submitted'])) {
            $opted_in = isset($_POST['tcgconnect_remote_logging_enabled']) ? '1' : '0';
            update_option(TCGConnect_Logger::REMOTE_LOGGING_OPTION, $opted_in);
        }

        // Data sharing terms. The agreement checkbox sits on the Generate Site
        // Key form (new stores) and on a standalone form (stores connected
        // before the terms existed). Only a ticked box records acceptance.
        if (isset($_POST['tcgconnect_accept_data_terms']) && '1' === sanitize_text_field(wp_unslash($_POST['tcgconnect_accept_data_terms']))) {
            TCGConnect_Orders::record_data_sharing_consent();
        }

        // Which orders are sent. "All orders that need delivery" is only ever
        // saved from an explicit choice; anything else means TCG orders only.
        if (isset($_POST['tcgconnect_order_scope_submitted'])) {
            $scope = sanitize_key(wp_unslash($_POST['tcgconnect_order_sync_scope'] ?? 'only_tcg'));
            update_option(TCGConnect_Orders::ORDER_SYNC_SCOPE_OPTION, $scope === 'all' ? 'all' : 'only_tcg');
        }

        // "Require a phone number at checkout", same companion-field pattern.
        if (isset($_POST['tcgconnect_require_phone_submitted'])) {
            update_option(TCGConnect_Rates_Plugin::REQUIRE_PHONE_OPTION, isset($_POST['tcgconnect_require_phone']) ? '1' : '0');
        }

        if (isset($_POST['generate_token'])) {
            self::generate_token_action();
        }
    }

    public static function handle_export_post() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tcgconnect_export_orders_nonce'] ?? '')), 'tcgconnect_export_orders_action')) {
            wp_die('Security check failed');
        }

        self::export_orders_csv();
    }

    private static function normalize_date_input($raw, $end_of_day = false) {
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') {
            return '';
        }

        $tz = function_exists('wp_timezone') ? wp_timezone() : null;
        $dt = $tz ? DateTime::createFromFormat('Y-m-d', $raw, $tz) : DateTime::createFromFormat('Y-m-d', $raw);
        if (!$dt) {
            return '';
        }
        $formatted = $dt->format('Y-m-d');
        if ($formatted !== $raw) {
            return '';
        }

        if ($end_of_day) {
            $dt->setTime(23, 59, 59);
        } else {
            $dt->setTime(0, 0, 0);
        }

        return $dt->format('Y-m-d H:i:s');
    }

    private static function export_orders_csv() {
        if (!class_exists('WooCommerce')) {
            wp_die('WooCommerce is not active.');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(0);
        } elseif (function_exists('set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long-running CSV export of potentially thousands of orders.
            @set_time_limit(0);
        }

        // Nonce is verified in handle_export_post() before this method is called.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $status_raw = sanitize_text_field(wp_unslash($_POST['export_status'] ?? 'any'));
        $status = $status_raw !== '' ? sanitize_key($status_raw) : 'any';
        if (strpos($status, 'wc-') === 0) {
            $status = substr($status, 3);
        }

        $start_date = self::normalize_date_input(sanitize_text_field(wp_unslash($_POST['export_start_date'] ?? '')), false);
        $end_date = self::normalize_date_input(sanitize_text_field(wp_unslash($_POST['export_end_date'] ?? '')), true);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $query_args = array(
            'limit' => 200,
            'orderby' => 'date',
            'order' => 'DESC',
            'paginate' => true,
            'return' => 'objects',
        );

        if (!empty($status) && $status !== 'any') {
            $query_args['status'] = $status;
        }

        if (!empty($start_date) && !empty($end_date)) {
            $query_args['date_created'] = $start_date . '...' . $end_date;
        } elseif (!empty($start_date)) {
            $query_args['date_created'] = '>=' . $start_date;
        } elseif (!empty($end_date)) {
            $query_args['date_created'] = '<=' . $end_date;
        }

        $file_name = 'tcgconnect-orders-' . gmdate('Ymd-His') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $file_name);
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        if (!$output) {
            wp_die('Unable to write CSV output.');
        }

        $headers = array(
            'Order ID',
            'Order Number',
            'Order Date',
            'Status',
            'Currency',
            'Total',
            'Shipping Total',
            'Billing Name',
            'Billing Email',
            'Billing Phone',
            'Shipping Name',
            'Shipping Address 1',
            'Shipping Address 2',
            'Shipping City',
            'Shipping State',
            'Shipping Postcode',
            'Shipping Country',
            'Shipping Method',
            'Tracking Number',
            'Tracking URL',
            'TCG Service Type',
            'TCG Locker Code',
            'TCG Locker Name',
            'TCG Locker Address',
        );

        fputcsv($output, $headers);

        $page = 1;
        do {
            $query_args['page'] = $page;
            $result = wc_get_orders($query_args);
            $orders = array();
            $max_pages = 1;

            if (is_object($result)) {
                $orders = isset($result->orders) ? $result->orders : array();
                $max_pages = isset($result->max_num_pages) ? (int) $result->max_num_pages : 1;
            } elseif (is_array($result)) {
                $orders = $result;
                $max_pages = 1;
            }

            foreach ($orders as $order) {
                if (!($order instanceof WC_Order)) {
                    continue;
                }

                $order_date = $order->get_date_created();
                $order_date_str = $order_date ? $order_date->date_i18n('Y-m-d H:i:s') : '';

                $shipping_method = '';
                $methods = $order->get_shipping_methods();
                if (!empty($methods)) {
                    $method = reset($methods);
                    if ($method && method_exists($method, 'get_name')) {
                        $shipping_method = $method->get_name();
                    }
                }

                $locker_code = $order->get_meta('_tcgconnect_locker_code', true);
                $locker_name = $order->get_meta('_tcgconnect_locker_name', true);
                $locker_address = $order->get_meta('_tcgconnect_locker_address', true);
                $service_type = $order->get_meta('_tcgconnect_service_type', true);

                if (empty($locker_code) || empty($service_type)) {
                    foreach ($order->get_shipping_methods() as $item) {
                        if (empty($locker_code)) {
                            $locker_code = TCGConnect_Orders::get_shipping_item_meta($item, 'locker_code');
                        }
                        if (empty($locker_name)) {
                            $locker_name = TCGConnect_Orders::get_shipping_item_meta($item, 'locker_name');
                        }
                        if (empty($locker_address)) {
                            $locker_address = TCGConnect_Orders::get_shipping_item_meta($item, 'locker_address');
                        }
                        if (empty($service_type)) {
                            $service_type = TCGConnect_Orders::get_shipping_item_meta($item, 'service_type');
                        }
                    }
                }

                $row = array(
                    $order->get_id(),
                    $order->get_order_number(),
                    $order_date_str,
                    $order->get_status(),
                    $order->get_currency(),
                    $order->get_total(),
                    $order->get_shipping_total(),
                    trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                    $order->get_billing_email(),
                    $order->get_billing_phone(),
                    trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()),
                    $order->get_shipping_address_1(),
                    $order->get_shipping_address_2(),
                    $order->get_shipping_city(),
                    $order->get_shipping_state(),
                    $order->get_shipping_postcode(),
                    $order->get_shipping_country(),
                    $shipping_method,
                    class_exists('TCGConnect_Orders') ? TCGConnect_Orders::get_order_meta($order, '_tcgconnect_tracking_number') : $order->get_meta('tracking_number', true),
                    class_exists('TCGConnect_Orders') ? TCGConnect_Orders::get_order_meta($order, '_tcgconnect_tracking_url') : $order->get_meta('tracking_url', true),
                    $service_type,
                    $locker_code,
                    $locker_name,
                    $locker_address,
                );

                fputcsv($output, $row);
            }

            $page++;
        } while ($page <= $max_pages);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the php://output stream, not a file; WP_Filesystem does not apply.
        fclose($output);
        exit;
    }
    
    private static function generate_token_action() {
        // Connecting the store starts the data sharing the terms describe, so
        // nothing is requested from TCG until they have been accepted.
        if (!TCGConnect_Orders::has_data_sharing_consent()) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Please read and accept the data sharing terms before connecting your store.', 'the-courier-guy-connect-app') . '</p></div>';
            return;
        }

        $site_key = self::generate_unique_site_key();
        
        if (is_wp_error($site_key)) {
            echo '<div class="notice notice-error"><p>Error generating site key: ' . esc_html($site_key->get_error_message()) . '</p></div>';
            return;
        }
        
        $api_environment = self::get_api_environment();
        // Before the key is saved: the bootstrap skips stores that already
        // have credentials (i.e. a regenerated key).
        self::bootstrap_shipping_on_connect();
        self::set_site_key($site_key, $api_environment);
        self::set_bearer_token('', $api_environment);
        
        echo '<div class="notice notice-success"><p>Site key generated successfully! Use the API endpoint to get your bearer token.</p></div>';
    }
    
    
    /**
     * First connection only: add the TCG shipping method to the store's
     * existing zones, as the "Connect your store" box says. Done here, at the
     * administrator's request, rather than on activation. Later connections
     * respect the merchant's zone setup; "Add TCG to All Zones" re-adds it.
     */
    private static function bootstrap_shipping_on_connect() {
        if (class_exists('TCGConnect_Zone_Manager')) {
            TCGConnect_Zone_Manager::maybe_bootstrap_shipping();
        }
    }

    private static function generate_unique_site_key() {
        $site_url = self::get_api_base_url();
        if (empty($site_url)) {
            return new WP_Error('missing_config', 'TCG site URL not configured');
        }
        
        $url = $site_url . '/api/v1/generate-site-code';
        $headers = array(
            'Content-Type' => 'application/json',
        );
        $request_context = array(
            'url'      => $url,
            'endpoint' => $url,
            'headers'  => $headers,
        );
        
        try {
            if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                TCGConnect_Logger::log('TCG Admin: Sending generate site key request', $request_context, 'info');
            }

            $response = wp_remote_get($url, array(
                'timeout' => 20,
                'headers' => $headers,
            ));

            if (is_wp_error($response)) {
                TCGConnect_Logger::log('TCG Admin: Failed to generate site key - ' . $response->get_error_message(), $request_context, 'error');
                return new WP_Error('api_error', 'Failed to generate site key from API');
            }

            $response_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                TCGConnect_Logger::log('TCG Admin: Generate site key response received', array_merge($request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $body,
                )), 'info');
            }

            if ($response_code !== 200) {
                $api_error_message = TCGConnect_Logger::extract_api_error_message($body);
                TCGConnect_Logger::log('TCG Admin: API returned error for site key generation - HTTP ' . $response_code . ' - ' . $api_error_message, array_merge($request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $body,
                )), 'error');
                return new WP_Error('api_error', sprintf('API returned error %d: %s', $response_code, $api_error_message));
            }

            if (!is_string($body) || trim($body) === '') {
                TCGConnect_Logger::log('TCG Admin: Empty response from site key generation API', $request_context, 'error');
                return new WP_Error('invalid_response', 'Empty response from API');
            }

            $data = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE || !isset($data['site_code']) || !$data['success']) {
                TCGConnect_Logger::log('TCG Admin: Invalid response from site key generation API', array_merge($request_context, array(
                    'response_body' => $body,
                )), 'error');
                return new WP_Error('invalid_response', 'Invalid response from API');
            }

            return $data['site_code'];
        } catch (Throwable $e) {
            TCGConnect_Logger::log('TCG Admin: Exception while generating site key - ' . $e->getMessage(), $request_context, 'error');
            return new WP_Error('api_exception', 'Unexpected error while generating site key');
        }
    }
    
    
    public static function generate_token() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_nonce')) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        if (!TCGConnect_Orders::has_data_sharing_consent()) {
            wp_send_json_error(array('message' => 'Please read and accept the data sharing terms before connecting your store.'));
            return;
        }
        
        $site_key = self::generate_unique_site_key();
        
        if (is_wp_error($site_key)) {
            wp_send_json_error(array(
                'message' => 'Error generating site key: ' . $site_key->get_error_message()
            ));
            return;
        }
        
        $api_environment = self::get_api_environment();
        // Before the key is saved: the bootstrap skips stores that already
        // have credentials (i.e. a regenerated key).
        self::bootstrap_shipping_on_connect();
        self::set_site_key($site_key, $api_environment);
        self::set_bearer_token('', $api_environment);
        
        wp_send_json_success(array(
            'site_key' => $site_key, 
            'message' => 'Site key generated successfully! Use API endpoint to get bearer token.'
        ));
    }
    
    
    
    public static function repair_shipping_setup() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_nonce')) {
            wp_die('Security check failed');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }
        
        if (class_exists('TCGConnect_Zone_Manager')) {
            $result = TCGConnect_Zone_Manager::force_setup_shipping();

            if ($result['success']) {
                wp_send_json_success($result);
            } else {
                wp_send_json_error($result);
            }
        } else {
            wp_send_json_error(array('message' => 'TCG Zone Manager not available'));
        }
    }

    // ---------------------------------------------------------------------------
    // Diagnostics
    // ---------------------------------------------------------------------------

    /**
     * Assemble all data shown on the wp-admin "Diagnostics" tab. Only called
     * when that tab is actually being viewed (see admin_page()) so the
     * (potentially slow) route self-test never runs on every admin-page load —
     * it only runs on demand via ajax_run_diagnostics_self_test(), and this
     * method reads the last cached result.
     *
     * Each section is independently guarded so one failing check never blanks
     * the rest of the panel.
     *
     * @return array
     */
    public static function get_diagnostics_data() {
        $data = array();

        try {
            $api_environment = self::get_api_environment();
            $site_key        = self::get_site_key( $api_environment );
            $bearer_token    = self::get_bearer_token( $api_environment );

            // Deliberately does NOT include the resolved API base URL (dev vs
            // live backend host) — that's treated as sensitive infrastructure
            // detail and must not be displayed in wp-admin. The environment
            // name (dev/live) alone is enough for an admin to act on.
            $data['environment_credentials'] = array(
                'api_environment'  => $api_environment,
                'site_key'         => self::mask_token( $site_key ),
                'bearer_token'     => self::mask_token( $bearer_token ),
                'has_site_key'     => ! empty( $site_key ),
                'has_bearer_token' => ! empty( $bearer_token ),
            );
        } catch ( Throwable $e ) {
            $data['environment_credentials'] = array();
        }

        try {
            $data['permalink_htaccess'] = self::get_permalink_htaccess_diagnostics();
        } catch ( Throwable $e ) {
            $data['permalink_htaccess'] = array();
        }

        try {
            $last_self_test = get_transient( 'tcgconnect_last_self_test_result' );
            $data['route_self_test']       = ( is_array( $last_self_test ) && isset( $last_self_test['routes'] ) ) ? $last_self_test['routes'] : array();
            $data['outbound_reachability']  = ( is_array( $last_self_test ) && isset( $last_self_test['outbound'] ) ) ? $last_self_test['outbound'] : null;
            $data['self_test_checked_at']   = ( is_array( $last_self_test ) && isset( $last_self_test['checked_at'] ) ) ? $last_self_test['checked_at'] : null;
        } catch ( Throwable $e ) {
            $data['route_self_test']      = array();
            $data['outbound_reachability'] = null;
            $data['self_test_checked_at']  = null;
        }

        try {
            $data['conflicting_plugins'] = class_exists( 'TCGConnect_Compatibility' ) ? TCGConnect_Compatibility::get_compatibility_issues() : array();
        } catch ( Throwable $e ) {
            $data['conflicting_plugins'] = array();
        }

        try {
            $data['recent_issues'] = class_exists( 'TCGConnect_Logger' ) ? TCGConnect_Logger::get_recent_log_entries( 20 ) : array();
        } catch ( Throwable $e ) {
            $data['recent_issues'] = array();
        }

        try {
            $data['remote_logging_enabled'] = class_exists( 'TCGConnect_Logger' ) ? TCGConnect_Logger::remote_logging_enabled() : false;
        } catch ( Throwable $e ) {
            $data['remote_logging_enabled'] = false;
        }

        $data['plugin_version'] = defined( 'TCGCONNECT_VERSION' ) ? TCGCONNECT_VERSION : '';

        return $data;
    }

    /**
     * Gather permalink-structure and .htaccess-marker diagnostics.
     *
     * @return array
     */
    private static function get_permalink_htaccess_diagnostics() {
        $permalink_structure     = (string) get_option( 'permalink_structure', '' );
        $rewrite_version_current = class_exists( 'TCGConnect_API' ) ? TCGConnect_API::SETTINGS_REWRITE_VERSION : null;
        $rewrite_version_option  = get_option( 'tcgconnect_settings_update_rewrite_version' );
        $htaccess_marker_present = class_exists( 'TCGConnect_API' ) ? TCGConnect_API::is_htaccess_marker_present() : null;

        if ( ! function_exists( 'get_home_path' ) ) {
            $file_file = ABSPATH . 'wp-admin/includes/file.php';
            if ( file_exists( $file_file ) ) {
                require_once $file_file;
            }
        }

        $htaccess_writable = null;
        if ( function_exists( 'get_home_path' ) ) {
            $home_path = get_home_path();
            if ( is_string( $home_path ) && $home_path !== '' ) {
                $htaccess_file      = trailingslashit( $home_path ) . '.htaccess';
                $htaccess_writable  = file_exists( $htaccess_file ) ? wp_is_writable( $htaccess_file ) : wp_is_writable( $home_path );
            }
        }

        $server_software        = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
        $is_apache_or_litespeed = (bool) preg_match( '/apache|litespeed/i', $server_software );

        return array(
            'permalink_structure'     => $permalink_structure,
            'rewrite_version_option'  => $rewrite_version_option,
            'rewrite_version_current' => $rewrite_version_current,
            'rewrite_version_matches' => ( $rewrite_version_current !== null && (string) $rewrite_version_option === (string) $rewrite_version_current ),
            'htaccess_marker_present' => $htaccess_marker_present,
            'htaccess_writable'       => $htaccess_writable,
            'is_apache_or_litespeed'  => $is_apache_or_litespeed,
        );
    }

    /**
     * Prove basic outbound connectivity to the TCG API host. Any HTTP response
     * (even 404/403) proves DNS+TCP+TLS all work; only a WP_Error (or a definite
     * WP_HTTP_BLOCK_EXTERNAL block) counts as "unreachable".
     *
     * Messages deliberately never include the resolved host/URL itself — the
     * actual backend domain (dev vs live) is treated as sensitive
     * infrastructure detail and must not be displayed in wp-admin.
     *
     * @param string $site_url
     * @return array{status: string, message: string}
     */
    public static function check_outbound_reachability( $site_url ) {
        if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
            $host          = (string) wp_parse_url( (string) $site_url, PHP_URL_HOST );
            $accessible    = defined( 'WP_ACCESSIBLE_HOSTS' ) ? array_map( 'trim', explode( ',', WP_ACCESSIBLE_HOSTS ) ) : array();
            $host_allowed  = ( $host !== '' && in_array( $host, $accessible, true ) );

            if ( ! $host_allowed ) {
                return array(
                    'status'  => 'error',
                    'message' => 'WP_HTTP_BLOCK_EXTERNAL is enabled and the TCG API host is not listed in WP_ACCESSIBLE_HOSTS — all outbound requests to TCG are blocked at the WordPress level.',
                );
            }
        }

        if ( empty( $site_url ) ) {
            return array( 'status' => 'warning', 'message' => 'No API base URL configured.' );
        }

        $response = wp_remote_get( $site_url, array( 'timeout' => 8 ) );

        if ( is_wp_error( $response ) ) {
            return array(
                'status'  => 'error',
                // Some transport errors (e.g. cURL "could not resolve host") echo
                // the hostname back inside the error string itself — strip it so
                // the backend domain never reaches wp-admin even via an error path.
                'message' => 'Could not reach the TCG API host: ' . self::redact_host_from_message( $response->get_error_message(), $site_url ),
            );
        }

        $code = wp_remote_retrieve_response_code( $response );
        return array(
            'status'  => 'ok',
            'message' => 'Reached the TCG API host (HTTP ' . $code . ') — outbound connectivity is not blocked.',
        );
    }

    /**
     * Strip a known host out of an arbitrary message string (some transport
     * error messages, e.g. cURL's "could not resolve host", echo the hostname
     * back verbatim). Used to keep the backend domain out of wp-admin-facing
     * diagnostic text even on error paths.
     *
     * @param string $message
     * @param string $site_url
     * @return string
     */
    private static function redact_host_from_message( $message, $site_url ) {
        $host = (string) wp_parse_url( (string) $site_url, PHP_URL_HOST );
        if ( $host === '' ) {
            return (string) $message;
        }

        return str_ireplace( $host, '[hidden]', (string) $message );
    }

    /**
     * AJAX handler: re-register and flush the /tcg-api/v1/ rewrite rules on
     * demand (for example after another plugin flushed rules without ours).
     * Soft flush only: .htaccess is never written. An old block from versions
     * before 3.0.17 is removed if still there.
     */
    public static function ajax_recheck_repair_routes() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_nonce')) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        if (!class_exists('TCGConnect_API')) {
            wp_send_json_error(array('message' => 'TCG API class not available'));
            return;
        }

        delete_option( 'tcgconnect_settings_update_rewrite_version' );
        TCGConnect_API::register_rewrite_rules();
        TCGConnect_API::maybe_flush_rewrite_rules();

        wp_send_json_success(array(
            'message' => 'Rewrite rules refreshed. TCG can reach the store at /tcg-api/v1/… and /wp-json/tcgconnect/v1/….',
        ));
    }

    /**
     * AJAX handler: run the full inbound-route + outbound-reachability
     * self-test on demand and cache the result for the Diagnostics tab to
     * display (avoids re-running the — potentially slow — self-test on every
     * tab view).
     */
    public static function ajax_run_diagnostics_self_test() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_nonce')) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }

        $routes = array();
        if ( class_exists( 'TCGConnect_API' ) ) {
            $routes = array_merge( $routes, TCGConnect_API::run_route_self_test() );
        }
        if ( class_exists( 'TCGConnect_Orders' ) ) {
            $routes = array_merge( $routes, TCGConnect_Orders::run_route_self_test() );
        }

        $site_url = self::get_api_base_url( self::get_api_environment() );
        $outbound = self::check_outbound_reachability( $site_url );

        $result = array(
            'routes'     => $routes,
            'outbound'   => $outbound,
            'checked_at' => current_time( 'mysql' ),
        );

        set_transient( 'tcgconnect_last_self_test_result', $result, HOUR_IN_SECONDS );

        wp_send_json_success(array(
            'message' => 'Self-test complete.',
            'result'  => $result,
        ));
    }

    /**
     * admin-post.php handler: download the Diagnostics tab's logs — the last
     * cached self-test result (routes + outbound reachability) and the recent
     * issues ring buffer — as a JSON or Markdown file.
     *
     * URL: admin-post.php?action=tcgconnect_export_diagnostics&format=json|markdown&_wpnonce=...
     *
     * Exports the FULL local log buffer (TCGConnect_Logger::MAX_LOCAL_ENTRIES), not
     * just the 20 entries shown on the tab, so a support hand-off contains
     * everything the site still has.
     */
    public static function handle_diagnostics_export() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions' );
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'tcgconnect_export_diagnostics' ) ) {
            wp_die( 'Security check failed' );
        }

        $format = sanitize_key( wp_unslash( $_GET['format'] ?? 'json' ) );
        $format = in_array( $format, array( 'markdown', 'md' ), true ) ? 'markdown' : 'json';

        $last_self_test = get_transient( 'tcgconnect_last_self_test_result' );
        $export = array(
            'generated_at'   => current_time( 'mysql' ),
            'site'           => home_url(),
            'plugin_version' => defined( 'TCGCONNECT_VERSION' ) ? TCGCONNECT_VERSION : '',
            'self_test'      => array(
                'checked_at' => ( is_array( $last_self_test ) && isset( $last_self_test['checked_at'] ) ) ? $last_self_test['checked_at'] : null,
                'routes'     => ( is_array( $last_self_test ) && isset( $last_self_test['routes'] ) ) ? $last_self_test['routes'] : array(),
                'outbound'   => ( is_array( $last_self_test ) && isset( $last_self_test['outbound'] ) ) ? $last_self_test['outbound'] : null,
            ),
            'recent_issues'  => class_exists( 'TCGConnect_Logger' )
                ? TCGConnect_Logger::get_recent_log_entries( TCGConnect_Logger::MAX_LOCAL_ENTRIES )
                : array(),
        );

        while ( ob_get_level() ) {
            ob_end_clean();
        }

        $filename = 'tcgconnect-diagnostics-' . gmdate( 'Ymd-His' );

        nocache_headers();
        if ( $format === 'markdown' ) {
            header( 'Content-Type: text/markdown; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '.md"' );
            echo self::diagnostics_export_to_markdown( $export ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text Markdown file download, not an HTML context.
        } else {
            header( 'Content-Type: application/json; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '.json"' );
            $encoded = wp_json_encode( $export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
            echo $encoded !== false ? $encoded : '{}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file download, not an HTML context.
        }
        exit;
    }

    /**
     * Render the diagnostics export payload as a human-readable Markdown
     * document mirroring the Diagnostics tab's sections.
     *
     * @param array $export Payload assembled by handle_diagnostics_export().
     * @return string
     */
    private static function diagnostics_export_to_markdown( $export ) {
        // Keep table cells single-line and pipe-safe.
        $cell = static function ( $value ) {
            return str_replace( array( "\r", "\n", '|' ), array( ' ', ' ', '\|' ), (string) $value );
        };

        $lines   = array();
        $lines[] = '# The Courier Guy Connect App Diagnostics Export';
        $lines[] = '';
        $lines[] = '- Generated: ' . $export['generated_at'] . ' (site time)';
        $lines[] = '- Site: ' . $export['site'];
        $lines[] = '- Plugin version: ' . $export['plugin_version'];
        $lines[] = '';
        $lines[] = '## Inbound Route Self-Test';
        $lines[] = '';

        if ( empty( $export['self_test']['checked_at'] ) ) {
            $lines[] = '_Not yet run — use "Run Self-Test" on the Diagnostics tab first._';
        } else {
            $lines[] = 'Last checked: ' . $export['self_test']['checked_at'] . ' (site time)';
            $lines[] = '';
            $lines[] = '| Route | Status | Details |';
            $lines[] = '| --- | --- | --- |';
            foreach ( $export['self_test']['routes'] as $route ) {
                $details = isset( $route['message'] ) ? (string) $route['message'] : '';
                if ( ! empty( $route['http_code'] ) ) {
                    $details .= ' (HTTP ' . (int) $route['http_code'] . ')';
                }
                $lines[] = '| ' . $cell( $route['label'] ?? '' ) . ' | ' . $cell( $route['status'] ?? '' ) . ' | ' . $cell( trim( $details ) ) . ' |';
            }
        }

        $lines[] = '';
        $lines[] = '## Outbound Reachability';
        $lines[] = '';
        if ( is_array( $export['self_test']['outbound'] ) ) {
            $lines[] = ( $export['self_test']['outbound']['status'] ?? '' ) . ' — ' . ( $export['self_test']['outbound']['message'] ?? '' );
        } else {
            $lines[] = '_Not yet checked._';
        }

        $lines[] = '';
        $lines[] = '## Recent Issues';
        $lines[] = '';
        if ( empty( $export['recent_issues'] ) ) {
            $lines[] = '_No warnings or errors logged yet._';
        } else {
            $lines[] = '| Time | Level | Version | Message | Context |';
            $lines[] = '| --- | --- | --- | --- | --- |';
            foreach ( $export['recent_issues'] as $entry ) {
                // Entries buffered before version stamping was added have no version.
                $entry_version = ( isset( $entry['plugin_version'] ) && $entry['plugin_version'] !== '' ) ? $entry['plugin_version'] : '—';
                $lines[] = '| ' . $cell( $entry['timestamp'] ?? '' ) . ' | ' . $cell( strtoupper( $entry['level'] ?? '' ) ) . ' | ' . $cell( $entry_version ) . ' | ' . $cell( $entry['message'] ?? '' ) . ' | ' . $cell( $entry['context'] ?? '' ) . ' |';
            }
        }
        $lines[] = '';

        return implode( "\n", $lines );
    }
}
