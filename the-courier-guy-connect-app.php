<?php
/**
 * Plugin Name: The Courier Guy Connect App
 * Description: Adds live TCG API rates alongside WooCommerce checkout shipping methods.
 * Author: talenttcgone
 * Author URI: https://profiles.wordpress.org/talenttcgone/
 * Version: 3.0.18
 * Text Domain: the-courier-guy-connect-app
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * WC requires at least: 8.0.0
 * WC tested up to: 10.1.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WP tested up to: 7.1
 *
 * PLUGIN CONFLICT PREVENTION:
 *   - All hooks are registered inside the singleton __construct / init so they only
 *     fire after plugins_loaded, ensuring WooCommerce is fully available.
 *   - Frontend scripts are only enqueued on cart/checkout pages (classic + block).
 *   - Admin scripts are only enqueued on the TCG admin page itself.
 *   - Class names are prefixed with TCG_ to avoid collisions.
 *   - Option keys are prefixed with 'tcgconnect-'.
 *
 * DEBUG LOGGING:
 *   Verbose (info-level) logs are only emitted when TCGCONNECT_DEBUG is true, which it
 *   is not by default. To enable it on a site, add to that site's wp-config.php:
 *     define( 'TCGCONNECT_DEBUG', true );
 *   The plugin does not derive TCGCONNECT_DEBUG from WP_DEBUG.
 *   TCGCONNECT_DEBUG must be defined explicitly when you want verbose logs.
 *
 *   Verbose logs stay on the site. They are only transmitted to TCG when the
 *   administrator separately opts in under TCG App -> Diagnostics; see
 *   TCGConnect_Logger::remote_logging_enabled().
 */

defined( 'ABSPATH' ) || exit;

define( 'TCGCONNECT_PLUGIN_DIR', __DIR__ );
define( 'TCGCONNECT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TCGCONNECT_VERSION', '3.0.18' );
define( 'TCGCONNECT_CLASS_NAMESPACE', 'TCGConnect\App' );
define( 'TCGCONNECT_TRANSIENT_PREFIX', 'tcgconnect_rates_' );
define( 'TCGCONNECT_DOM_BASE_PREFIX', 'the-courier-guy-connect-app' );

require_once __DIR__ . '/includes/class-tcg-logger.php';
TCGConnect_Logger::register_fatal_error_handler();

// Move data saved by 3.0.13 and earlier (the "tcg" prefix) to the current
// names before anything reads it. Runs once; afterwards it is a single option
// read. Done at load time because TCG's inbound calls are handled before init.
require_once __DIR__ . '/includes/class-tcg-upgrade.php';
TCGConnect_Upgrade::maybe_upgrade();

if ( file_exists( plugin_dir_path( __FILE__ ) . 'const.php' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'const.php';
}

if ( ! defined( 'TCGCONNECT_DEBUG' ) ) {
    define( 'TCGCONNECT_DEBUG', false );
}

class TCGConnect_Rates_Plugin {

    /**
     * Content format of the generated Return page.
     *
     * Bumped when create_return_page() starts producing different markup, so
     * maybe_upgrade_return_page() knows a site is still serving the old version.
     * 1 = iframe embed (removed), 2 = link to the TCG Connect returns form,
     * 3 = link only by public store reference; the site key is never published,
     * 4 = renamed marker class (tcgconnect-return-page).
     */
    const RETURN_PAGE_FORMAT = 4;

    /**
     * Post meta set on the page this plugin generated, so it never mistakes a
     * merchant's own page for one it may rewrite.
     */
    const RETURN_PAGE_META = '_tcgconnect_generated_return_page';

    private static $instance = null;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function get_site_hash() {
        static $hash = null;

        if ( null !== $hash ) {
            return $hash;
        }

        $site_identity = get_site_url() . '|' . get_bloginfo( 'name' );
        $salt          = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : NONCE_SALT;
        $hash          = substr( md5( $site_identity . '|' . $salt ), 0, 10 );

        return $hash;
    }

    public static function get_dom_prefix() {
        return TCGCONNECT_DOM_BASE_PREFIX . '-' . self::get_site_hash();
    }

    public static function get_dom_token( $suffix ) {
        $suffix = trim( (string) $suffix );
        $suffix = trim( $suffix, '-_' );

        return self::get_dom_prefix() . ( $suffix !== '' ? '-' . $suffix : '' );
    }

    public static function get_transient_key( $suffix ) {
        return TCGCONNECT_TRANSIENT_PREFIX . ltrim( (string) $suffix, '_' );
    }

    public static function get_checkout_dom_config() {
        return array(
            'prefix'                  => self::get_dom_prefix(),
            'modal_id'                => self::get_dom_token( 'modal' ),
            'map_id'                  => self::get_dom_token( 'map' ),
            'map_style_id'            => self::get_dom_token( 'map-modal-css' ),
            'spinner_style_id'        => self::get_dom_token( 'spinner-css' ),
            'search_input_id'         => self::get_dom_token( 'search-input' ),
            'locker_list_id'          => self::get_dom_token( 'locker-list' ),
            'shipping_notice_id'      => self::get_dom_token( 'shipping-selection-notice' ),
            'selected_locker_class'   => self::get_dom_token( 'selected-locker' ),
            'loading_indicator_class' => self::get_dom_token( 'loading-indicator' ),
            'modal_class'             => self::get_dom_token( 'modal' ),
            'modal_content_class'     => self::get_dom_token( 'modal-content' ),
            'close_class'             => self::get_dom_token( 'modal-close' ),
            'map_container_class'     => self::get_dom_token( 'map-container' ),
            'map_sidebar_class'       => self::get_dom_token( 'map-sidebar' ),
            'map_canvas_class'        => self::get_dom_token( 'map-canvas' ),
            'locker_item_class'       => self::get_dom_token( 'locker-item' ),
            'locker_name_class'       => self::get_dom_token( 'locker-name' ),
            'locker_address_class'    => self::get_dom_token( 'locker-address' ),
        );
    }

    public static function register_class_aliases() {
        $aliases = array(
            'TCGConnect_Rates_Plugin'     => TCGCONNECT_CLASS_NAMESPACE . '\\Plugin',
            'TCGConnect_Logger'           => TCGCONNECT_CLASS_NAMESPACE . '\\Logger',
            'TCGConnect_Compatibility'    => TCGCONNECT_CLASS_NAMESPACE . '\\Compatibility',
            'TCGConnect_Admin'            => TCGCONNECT_CLASS_NAMESPACE . '\\Admin',
            'TCGConnect_API'              => TCGCONNECT_CLASS_NAMESPACE . '\\Api',
            'TCGConnect_Shipping'         => TCGCONNECT_CLASS_NAMESPACE . '\\Shipping',
            'TCGConnect_Blocks'           => TCGCONNECT_CLASS_NAMESPACE . '\\Blocks',
            'TCGConnect_Blocks_Integration' => TCGCONNECT_CLASS_NAMESPACE . '\\Blocks_Integration',
            'TCGConnect_Shipping_Method'  => TCGCONNECT_CLASS_NAMESPACE . '\\Shipping_Method',
            'TCGConnect_Zone_Manager'     => TCGCONNECT_CLASS_NAMESPACE . '\\Zone_Manager',
            'TCGConnect_Orders'           => TCGCONNECT_CLASS_NAMESPACE . '\\Orders',
            'TCGConnect_Product_Fields'   => TCGCONNECT_CLASS_NAMESPACE . '\\Product_Fields',
        );

        foreach ( $aliases as $legacy_class => $alias_class ) {
            if ( class_exists( $legacy_class, false ) && ! class_exists( $alias_class, false ) ) {
                class_alias( $legacy_class, $alias_class );
            }
        }
    }
    
    private function __construct() {
        add_action('plugins_loaded', array($this, 'init'));
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
    }
    
    public function init() {
        $this->includes();

        if (!$this->is_woocommerce_compatible()) {
            add_action('admin_notices', array($this, 'woocommerce_compatibility_notice'));
            return;
        }
        
        $this->init_hooks();
        $this->init_default_options();

        if ( is_admin() ) {
            // Post writes need the constants and globals initialized after plugins_loaded.
            add_action( 'admin_init', array( $this, 'maybe_upgrade_return_page' ) );
        }

        $this->register_shipping_method();
    }

    /**
     * Bring an existing Return page up to date when what it should contain has
     * changed underneath it.
     *
     * Two things trigger that, and neither runs activation hooks:
     *   - a plugin UPDATE, which does not re-run activate(), so a site that
     *     generated its page under an older version would otherwise keep
     *     serving the old iframe embed forever; and
     *   - TCG pushing a store reference to /settings/updatekey, after which the
     *     link should stop carrying the site code (see get_return_url()).
     *
     * A signature of the URL and format is stored alongside the page, so the
     * common case costs one autoloaded option read and nothing else. A page the
     * merchant has rewritten by hand is left alone — see return_page_is_generated().
     */
    public function maybe_upgrade_return_page() {
        $signature = $this->get_return_page_signature();

        if ( (string) get_option( 'tcgconnect-return-page-signature', '' ) === $signature ) {
            return;
        }

        // Only the page this plugin created (by stored ID) is ever touched.
        // When no store reference exists yet, the page is rewritten without a
        // link: older versions put the site key in that link, and it must not
        // stay published.
        $page = $this->get_stored_return_page();
        if ( $page && $this->return_page_is_ours( $page ) ) {
            $this->write_return_page( $page, false );
            return;
        }

        // No page, or one the merchant has taken over. Record the signature
        // so this stops re-checking on every admin request.
        update_option( 'tcgconnect-return-page-signature', $signature );
    }

    /**
     * The page whose ID this plugin stored when it created it, if it still
     * exists as a page and is not in the Trash.
     *
     * @return WP_Post|null
     */
    private function get_stored_return_page() {
        $page_id = (int) get_option( 'tcgconnect_return_page_id', 0 );
        if ( $page_id <= 0 ) {
            return null;
        }
        $page = get_post( $page_id );
        if ( ! $page || ( isset( $page->post_type ) && 'page' !== $page->post_type ) || ( isset( $page->post_status ) && 'trash' === $page->post_status ) ) {
            return null;
        }
        return $page;
    }

    /**
     * True while the stored page still holds content this plugin generated.
     * Once a merchant rewrites it, it is theirs and is never overwritten.
     */
    private function return_page_is_ours( $page ) {
        return $this->return_page_is_generated( (string) $page->post_content );
    }

    /**
     * Does this page content still look like something this plugin generated?
     *
     * True for the old iframe embed and for any generated link, both of which
     * point at the portal's /return-order form. False once a merchant has
     * replaced the content with their own, at which point overwriting it would
     * be destroying their work.
     */
    private function return_page_is_generated( $content ) {
        return stripos( $content, '<iframe' ) !== false
            || stripos( $content, '/return-order' ) !== false
            || stripos( $content, 'tcgconnect-return-page' ) !== false
            // Marker class written by 3.0.13, before the prefix change.
            || stripos( $content, 'class="' . ( class_exists( 'TCGConnect_Upgrade' ) ? TCGConnect_Upgrade::LEGACY_PREFIX : 'tcg' ) . '-return-page"' ) !== false;
    }

    /**
     * Fingerprint of what create_return_page() would produce right now.
     */
    private function get_return_page_signature() {
        return md5( self::RETURN_PAGE_FORMAT . '|' . $this->get_return_url() );
    }

    /**
     * URL of the TCG Connect returns form for this store, or '' when TCG has
     * not issued a store reference yet.
     *
     * Only the store reference is ever used. It is a public identifier that
     * authorizes nothing. The site key is a credential (the inbound TCG routes
     * accept it), so it is never placed in a customer-facing link; versions
     * before 3.0.13 did that as a fallback, and maybe_upgrade_return_page()
     * removes such links.
     */
    private function get_return_url() {
        $store_ref = class_exists( 'TCGConnect_Admin' ) ? (string) TCGConnect_Admin::get_store_ref() : '';
        if ( '' === $store_ref ) {
            return '';
        }

        $portal = class_exists( 'TCGConnect_Admin' )
            ? TCGConnect_Admin::get_portal_url()
            : ( defined( 'TCGCONNECT_NEXUS_SITE_URL' ) ? TCGCONNECT_NEXUS_SITE_URL : 'https://tcgconnect.co.za' );

        return $portal . '/return-order?store=' . rawurlencode( $store_ref );
    }
    
    private function is_woocommerce_compatible() {
        if (!class_exists('WooCommerce')) {
            return false;
        }
        
        if (defined('WC_VERSION') && version_compare(WC_VERSION, '8.0.0', '<')) {
            return false;
        }
        
        if (class_exists('TCGConnect_Compatibility')) {
            return TCGConnect_Compatibility::is_compatible();
        }
        
        return true;
    }
    
    private function includes() {
        $files = array(
            '/includes/class-tcg-logger.php',
            '/includes/class-tcg-compatibility.php',
            '/includes/class-tcg-admin.php',
            '/includes/class-tcg-api.php',
            '/includes/class-tcg-shipping.php',
            '/includes/class-tcg-blocks.php',
            '/includes/class-tcg-shipping-method.php',
            '/includes/class-tcg-zone-manager.php',
            '/includes/class-tcg-orders.php',
            '/includes/class-tcg-product-fields.php'
        );
        
        foreach ($files as $file) {
            // TCGConnect_Shipping_Method extends WC_Shipping_Method at file scope, so loading it
            // without WooCommerce is a site-wide fatal. init() shows the compatibility
            // notice instead.
            if ($file === '/includes/class-tcg-shipping-method.php' && !class_exists('WC_Shipping_Method')) {
                continue;
            }

            $file_path = TCGCONNECT_PLUGIN_DIR . $file;
            if (file_exists($file_path)) {
                require_once $file_path;
            } else {
                if (class_exists('TCGConnect_Logger')) {
                    TCGConnect_Logger::log('The Courier Guy Connect App: Missing file ' . $file_path);
                } elseif (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort fallback when the plugin logger itself is missing.
                    error_log('The Courier Guy Connect App: Missing file ' . $file_path);
                }
            }
        }
        
        if (class_exists('TCGConnect_Compatibility')) {
            TCGConnect_Compatibility::init();
        }
        
        if (class_exists('TCGConnect_Blocks')) {
            TCGConnect_Blocks::init();
        }
        
        if (class_exists('TCGConnect_Orders')) {
            TCGConnect_Orders::init();
        }

        if (class_exists('TCGConnect_Product_Fields')) {
            TCGConnect_Product_Fields::init();
        }

        if (class_exists('TCGConnect_API')) {
            TCGConnect_API::register_routes();
        }

        self::register_class_aliases();
    }
    
    private function init_hooks() {
        add_action('before_woocommerce_init', array($this, 'declare_hpos_compatibility'));
        add_action('admin_notices', array($this, 'duplicate_installation_notice'));
        add_action('admin_menu', array('TCGConnect_Admin', 'add_admin_menu'));
        add_action('admin_init', array('TCGConnect_Admin', 'add_privacy_policy_content'));
        add_action('admin_notices', array('TCGConnect_Admin', 'data_terms_notice'));
        add_action('admin_post_tcgconnect_export_orders', array('TCGConnect_Admin', 'handle_export_post'));
        add_action('admin_post_tcgconnect_export_diagnostics', array('TCGConnect_Admin', 'handle_diagnostics_export'));
        
        add_action('wp_ajax_tcgconnect_generate_token', array('TCGConnect_Admin', 'generate_token'));
        add_action('wp_ajax_tcgconnect_repair_shipping', array('TCGConnect_Admin', 'repair_shipping_setup'));
        add_action('wp_ajax_tcgconnect_create_return_page', array($this, 'ajax_create_return_page'));
        add_action('wp_ajax_tcgconnect_recheck_repair_routes', array('TCGConnect_Admin', 'ajax_recheck_repair_routes'));
        add_action('wp_ajax_tcgconnect_run_diagnostics_self_test', array('TCGConnect_Admin', 'ajax_run_diagnostics_self_test'));
        add_action('wp_ajax_tcgconnect_resend_order_to_api', array('TCGConnect_Orders', 'ajax_resend_order_to_api'));
        
        add_action('wp_ajax_tcgconnect_save_locker_selection', array($this, 'save_locker_selection'));
        add_action('wp_ajax_nopriv_tcgconnect_save_locker_selection', array($this, 'save_locker_selection'));
        add_action('wp_ajax_tcgconnect_clear_locker_selection', array($this, 'clear_locker_selection'));
        add_action('wp_ajax_nopriv_tcgconnect_clear_locker_selection', array($this, 'clear_locker_selection'));
        add_action('wp_ajax_tcgconnect_get_lockers', array($this, 'get_lockers_data'));
        add_action('wp_ajax_nopriv_tcgconnect_get_lockers', array($this, 'get_lockers_data'));
        add_action('wp_ajax_tcgconnect_frontend_log', array($this, 'handle_frontend_log'));
        add_action('wp_ajax_nopriv_tcgconnect_frontend_log', array($this, 'handle_frontend_log'));
        
        add_filter('woocommerce_package_rates', array('TCGConnect_Shipping', 'filter_rates'), 5, 2);
        add_filter('woocommerce_package_rates', array('TCGConnect_Shipping', 'filter_rates'), PHP_INT_MAX, 2);
        
        add_action('admin_enqueue_scripts', array($this, 'admin_scripts'));
        add_action('wp_enqueue_scripts', array($this, 'frontend_scripts'));
        
        add_action('woocommerce_checkout_create_order', array($this, 'save_locker_selection_to_order'), 10, 2);
        add_action('woocommerce_checkout_create_order_shipping_item', array($this, 'add_locker_meta_to_shipping_item'), 10, 4);
        // Finalize locker meta on the created order after all items are attached
        add_action('woocommerce_checkout_order_created', array($this, 'finalize_locker_meta_on_order'), 20, 1);

        // Make phone required and remove "(optional)" hints (classic checkout),
        // only while the "Require a phone number at checkout" setting is on.
        // WooCommerce's own phone field setting is never changed.
        add_filter('woocommerce_default_address_fields', array($this, 'require_phone_field'), 25, 1);
        add_filter('woocommerce_checkout_fields', array($this, 'ensure_checkout_phone_required'), 25, 1);
    }
    
    private function register_shipping_method() {
        add_filter('woocommerce_shipping_methods', array($this, 'add_tcg_shipping_method'));
    }
    
    public function add_tcg_shipping_method($methods) {
        $methods['tcgconnect_shipping'] = 'TCGConnect_Shipping_Method';
        return $methods;
    }
    
    private function init_default_options() {
        if (get_option('tcgconnect-site-url') === false) {
            update_option('tcgconnect-site-url', defined('TCGCONNECT_API_URL') ? TCGCONNECT_API_URL : 'https://api-tcg.co.za');
        }
    }
    
    public function admin_scripts($hook) {
        if ($hook !== 'toplevel_page_tcgconnect-app') {
            return;
        }
        
        wp_enqueue_script('jquery');
        wp_enqueue_style('tcgconnect-admin-style', TCGCONNECT_PLUGIN_URL . 'assets/admin-style.css', array(), $this->get_asset_version('assets/admin-style.css'));
        wp_enqueue_script('tcgconnect-admin-script', TCGCONNECT_PLUGIN_URL . 'assets/admin-script.js', array('jquery'), $this->get_asset_version('assets/admin-script.js'), true);
        
        wp_localize_script('tcgconnect-admin-script', 'tcgconnect_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('tcgconnect_nonce'),
            'namespace' => self::get_dom_prefix(),
        ));

        wp_add_inline_script(
            'tcgconnect-admin-script',
            'window.TCGConnectPlugin = window.TCGConnectPlugin || {}; window.TCGConnectPlugin.admin = window.TCGConnectPlugin.admin || window.tcgconnect_ajax || {};',
            'before'
        );
    }
    
    public function frontend_scripts() {
        $ctx = $this->get_cart_checkout_context();

        if ( ! $ctx['is_cart_or_checkout'] ) {
            return;
        }

        $this->enqueue_wp_sanitize_polyfill();
        wp_enqueue_script( 'jquery' );

        wp_enqueue_script(
            'tcgconnect-checkout-script',
            TCGCONNECT_PLUGIN_URL . 'assets/checkout-script.js',
            array( 'jquery' ),
            $this->get_asset_version( 'assets/checkout-script.js' ),
            true
        );

        wp_localize_script( 'tcgconnect-checkout-script', 'tcgconnect_checkout_ajax', array(
            'ajax_url'           => admin_url( 'admin-ajax.php' ),
            'nonce'              => wp_create_nonce( 'tcgconnect_checkout_nonce' ),
            'locker_api_url'     => TCGConnect_Admin::get_lockers_api_url(),
            'is_blocks_checkout' => $ctx['has_checkout_block'],
            'is_funnelkit_checkout' => $ctx['is_funnelkit_checkout'],
            'debug'              => defined( 'TCGCONNECT_DEBUG' ) && TCGCONNECT_DEBUG,
            'plugin_url'         => TCGCONNECT_PLUGIN_URL,
            'namespace'          => self::get_dom_prefix(),
            'dom'                => self::get_checkout_dom_config(),
        ) );

        wp_add_inline_script(
            'tcgconnect-checkout-script',
            'window.TCGConnectPlugin = window.TCGConnectPlugin || {}; window.TCGConnectPlugin.checkout = window.TCGConnectPlugin.checkout || window.tcgconnect_checkout_ajax || {}; window.TCGConnectPlugin.state = window.TCGConnectPlugin.state || {};',
            'before'
        );

        // WooCommerce Blocks checkout filter that marks the phone field required.
        if ( self::phone_required() && ( $ctx['is_checkout'] || $ctx['has_checkout_block'] ) ) {
            wp_enqueue_script(
                'tcgconnect-blocks-filters',
                TCGCONNECT_PLUGIN_URL . 'assets/blocks-checkout-filters.js',
                array(),
                $this->get_asset_version( 'assets/blocks-checkout-filters.js' ),
                true
            );
        }
    }

    /**
     * WooCommerce Blocks on some stacks expects window.wp.sanitize.sanitizeHTML.
     * Provide a minimal fallback shim when the sanitize package is unavailable.
     */
    private function enqueue_wp_sanitize_polyfill() {
        $shim = "(function(){window.wp=window.wp||{};window.wp.sanitize=window.wp.sanitize||{};if(typeof window.wp.sanitize.sanitizeHTML!=='function'){window.wp.sanitize.sanitizeHTML=function(input){if(input===null||input===undefined){return '';}return String(input);};}})();";
        wp_register_script('tcgconnect-wp-sanitize-polyfill', '', array(), TCGCONNECT_VERSION, false);
        wp_enqueue_script('tcgconnect-wp-sanitize-polyfill');
        wp_add_inline_script('tcgconnect-wp-sanitize-polyfill', $shim, 'before');
    }

    /**
     * Return context flags for the current page (cart / checkout / block variants).
     *
     * Centralises the repeated is_checkout / is_cart / has_block logic so it lives
     * in one place and is computed at most once per request (simple inline cache).
     *
     * @return array {
     *   bool is_checkout         Classic checkout page.
     *   bool is_cart             Classic cart page.
     *   bool has_checkout_block  Page contains woocommerce/checkout block.
     *   bool has_cart_block      Page contains woocommerce/cart block.
     *   bool is_cart_or_checkout Any of the above is true.
     * }
     */
    private function get_cart_checkout_context() {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache;
        }

        $is_checkout = function_exists( 'is_checkout' ) && is_checkout();
        $is_cart     = function_exists( 'is_cart' )     && is_cart();

        $has_checkout_block = false;
        $has_cart_block     = false;
        $is_funnelkit_checkout = class_exists( 'TCGConnect_Compatibility' ) && TCGConnect_Compatibility::is_funnelkit_checkout_context();

        // Only call has_block() when needed (it queries the post content).
        if ( ! $is_checkout && ! $is_cart && ! $is_funnelkit_checkout && is_singular() ) {
            $has_checkout_block = has_block( 'woocommerce/checkout' );
            $has_cart_block     = has_block( 'woocommerce/cart' );
        }

        $cache = array(
            'is_checkout'         => $is_checkout,
            'is_cart'             => $is_cart,
            'is_funnelkit_checkout' => $is_funnelkit_checkout,
            'has_checkout_block'  => $has_checkout_block,
            'has_cart_block'      => $has_cart_block,
            'is_cart_or_checkout' => $is_checkout || $is_cart || $is_funnelkit_checkout || $has_checkout_block || $has_cart_block,
        );

        return $cache;
    }

    private function get_asset_version($relative_path) {
        $path = TCGCONNECT_PLUGIN_DIR . '/' . ltrim($relative_path, '/');
        $base_version = TCGCONNECT_VERSION;

        if (file_exists($path)) {
            $mtime = filemtime($path);
            if ($mtime) {
                return $base_version . '-' . $mtime;
            }
        }

        return $base_version;
    }
    
    public function save_locker_selection() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_checkout_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }
        
        $locker_code = sanitize_text_field(wp_unslash($_POST['locker_code'] ?? ''));
        $locker_name = sanitize_text_field(wp_unslash($_POST['locker_name'] ?? ''));
        $locker_address = sanitize_text_field(wp_unslash($_POST['locker_address'] ?? ''));
        $service_type = sanitize_text_field(wp_unslash($_POST['service_type'] ?? ''));
        $service_type = strtolower($service_type);
        
        if (empty($locker_code)) {
            wp_send_json_error('Locker code is required');
            return;
        }
        
        
        if (function_exists('WC') && WC()->session) {
            WC()->session->set('tcgconnect_selected_locker', array(
                'code' => $locker_code,
                'name' => $locker_name,
                'address' => $locker_address,
                'service_type' => $service_type
            ));

            if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                TCGConnect_Logger::log('TCG Plugin: Selected locker saved in session.');
            }
        }
        
        wp_send_json_success(array(
            'message' => 'Locker selection saved',
            'locker' => array(
                'code' => $locker_code,
                'name' => $locker_name,
                'address' => $locker_address,
                'service_type' => $service_type
            )
        ));
    }
    
    public function get_lockers_data() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_checkout_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }
        
        $bearer_token = class_exists( 'TCGConnect_Admin' )
            ? (string) TCGConnect_Admin::get_bearer_token()
            : (string) get_option( 'tcgconnect-api-key', '' );
        if ( $bearer_token === '' ) {
            wp_send_json_error( 'TCG API bearer token is missing' );
            return;
        }

        $api_url = TCGConnect_Admin::get_lockers_api_url();
        if ( isset( $_POST['delivery_address_type'] ) ) {
            $posted_type = sanitize_text_field( wp_unslash( $_POST['delivery_address_type'] ) );
        } elseif ( isset( $_POST['type'] ) ) {
            $posted_type = sanitize_text_field( wp_unslash( $_POST['type'] ) );
        } else {
            $posted_type = '';
        }

        $delivery_address_type = TCGConnect_API::normalise_locker_delivery_address_type( $posted_type );
        if ( $delivery_address_type === '' ) {
            wp_send_json_error( 'A valid delivery address type is required' );
            return;
        }

        $province = isset( $_POST['province'] )
            ? sanitize_text_field( wp_unslash( $_POST['province'] ) )
            : '';

        // Cached checkout assets or custom checkout layouts may not expose the
        // province field to JavaScript. Fall back to the current WC customer.
        if ( $province === '' && function_exists( 'WC' ) && WC()->customer ) {
            $province = (string) WC()->customer->get_shipping_state();
            if ( $province === '' && method_exists( WC()->customer, 'get_billing_state' ) ) {
                $province = (string) WC()->customer->get_billing_state();
            }
        }

        $province = TCGConnect_API::normalise_locker_province( $province );
        if ( $province === '' ) {
            wp_send_json_error( 'Province is required to load pickup points' );
            return;
        }

        $api_url = add_query_arg( array(
            'province'              => $province,
            'delivery_address_type' => $delivery_address_type,
        ), $api_url );
        
        $cache_ttl = (int) apply_filters('tcgconnect_lockers_cache_ttl', 10 * MINUTE_IN_SECONDS);
        $cache_key = self::get_transient_key( 'lockers_' . md5( $api_url . '|' . $bearer_token ) );
        if ($cache_ttl > 0) {
            $cached = get_transient($cache_key);
            if ($cached !== false) {
                wp_send_json_success($cached);
                return;
            }
        }

        try {
            $headers = array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $bearer_token,
            );
            $request_context = array(
                'url'      => $api_url,
                'endpoint' => $api_url,
                'headers'  => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer *****',
                ),
                'province'              => $province,
                'delivery_address_type' => $delivery_address_type,
            );

            if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                TCGConnect_Logger::log('TCG Lockers: Sending lockers request', $request_context, 'info');
            }

            $response = wp_remote_get($api_url, array(
                'timeout' => 30,
                'headers' => $headers,
            ));

            if (is_wp_error($response)) {
                TCGConnect_Logger::log('TCG Lockers: Request failed - ' . $response->get_error_message(), $request_context, 'error');
                wp_send_json_error('Failed to fetch lockers data: ' . $response->get_error_message());
                return;
            }

            $response_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            if (defined('TCGCONNECT_DEBUG') && TCGCONNECT_DEBUG) {
                TCGConnect_Logger::log('TCG Lockers: Lockers response received', array_merge($request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $body,
                )), 'info');
            }

            if ($response_code !== 200) {
                TCGConnect_Logger::log('TCG Lockers: API returned non-200 response', array_merge($request_context, array(
                    'response_code' => $response_code,
                    'response_body' => $body,
                )), 'error');
                wp_send_json_error('API returned error: ' . $response_code);
                return;
            }

            if (!is_string($body) || trim($body) === '') {
                TCGConnect_Logger::log('TCG Lockers: Empty response body', $request_context, 'warning');
                wp_send_json_error('Empty response from API');
                return;
            }

            $data = json_decode($body, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                TCGConnect_Logger::log('TCG Lockers: Invalid JSON response', array_merge($request_context, array(
                    'json_error' => json_last_error_msg(),
                    'response_body' => $body,
                )), 'error');
                wp_send_json_error('Invalid JSON response from API');
                return;
            }

            if ( ! is_array( $data ) || ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                TCGConnect_Logger::log('TCG Lockers: Response payload has no data array', array_merge($request_context, array(
                    'decoded_type' => gettype($data),
                )), 'warning');
            }

            $lockers = TCGConnect_API::normalise_nexus_locker_data( $data, $delivery_address_type );

            if ( empty( $lockers ) ) {
                TCGConnect_Logger::log('TCG Lockers: API returned empty lockers list', $request_context, 'warning');
            }

            if ($cache_ttl > 0) {
                set_transient($cache_key, $lockers, $cache_ttl);
            }

            wp_send_json_success($lockers);
        } catch (Throwable $e) {
            TCGConnect_Logger::log('TCG Lockers: Exception while fetching lockers', array_merge($request_context, array(
                'error' => $e->getMessage(),
            )), 'error');
            wp_send_json_error('An error occurred while fetching lockers data.');
        }
    }

    public function handle_frontend_log() {
        $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
        $valid_nonce = wp_verify_nonce($nonce, 'tcgconnect_checkout_nonce') || wp_verify_nonce($nonce, 'tcgconnect_nonce');
        if (!$valid_nonce) {
            wp_send_json_error(array('message' => 'Invalid nonce'));
            return;
        }

        $message = isset($_POST['message']) && is_string($_POST['message'])
            ? trim(sanitize_textarea_field(wp_unslash($_POST['message'])))
            : '';
        if ($message === '') {
            wp_send_json_error(array('message' => 'Message is required'));
            return;
        }

        $level = isset($_POST['level']) && is_string($_POST['level'])
            ? strtolower(sanitize_text_field(wp_unslash($_POST['level'])))
            : 'error';
        if (!in_array($level, array('info', 'warning', 'error'), true)) {
            $level = 'error';
        }

        $context = array();
        $context_raw = isset($_POST['context']) && is_string($_POST['context'])
            ? sanitize_textarea_field(wp_unslash($_POST['context']))
            : '';
        if ($context_raw !== '') {
            $decoded = json_decode($context_raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $context = map_deep($decoded, 'sanitize_text_field');
            } else {
                $context = array('raw_context' => $context_raw);
            }
        }

        $context['source'] = sanitize_text_field(wp_unslash($_POST['source'] ?? 'frontend'));
        $context['user_agent'] = sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $context['request_uri'] = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));

        TCGConnect_Logger::log('Frontend: ' . substr($message, 0, 3000), $context, $level);

        wp_send_json_success(array('message' => 'Logged'));
    }
    
    private function tcgconnect_delivery_location_service_type($service_name) {
        if (class_exists('TCGConnect_Shipping') && method_exists('TCGConnect_Shipping', 'get_delivery_location_service_type')) {
            return TCGConnect_Shipping::get_delivery_location_service_type($service_name);
        }

        $normalised = strtolower(preg_replace('/\s+/', ' ', trim((string) $service_name)));
        if ($normalised === '') {
            return null;
        }
        if (strpos($normalised, 'kiosk') !== false) {
            return 'kiosk';
        }
        if (strpos($normalised, 'pickup point') !== false) {
            return 'pickup point';
        }
        if (strpos($normalised, 'locker') !== false) {
            return 'locker';
        }

        return null;
    }

    private function tcgconnect_shipping_item_uses_delivery_location($item) {
        if (!$item || !method_exists($item, 'get_method_title')) {
            return false;
        }

        return $this->tcgconnect_delivery_location_service_type($item->get_method_title()) !== null;
    }

    public function clear_locker_selection() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_checkout_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }
        
        if (function_exists('WC') && WC()->session) {
            WC()->session->__unset('tcgconnect_selected_locker');
        }
        
        wp_send_json_success(array('message' => 'Locker selection cleared'));
    }
    
    public function save_locker_selection_to_order($order, $data) {
        $selected_locker = null;
        if (function_exists('WC') && WC()->session) {
            $selected_locker = WC()->session->get('tcgconnect_selected_locker');
        }
        
        if ($selected_locker && !empty($selected_locker['code'])) {
            $has_delivery_location_shipping = false;
            foreach ($order->get_shipping_methods() as $shipping_method) {
                if ($this->tcgconnect_shipping_item_uses_delivery_location($shipping_method)) {
                    $has_delivery_location_shipping = true;
                    break;
                }
            }

            if (!$has_delivery_location_shipping) {
                return;
            }

            $order->update_meta_data('_tcgconnect_locker_code', $selected_locker['code']);
            $order->update_meta_data('_tcgconnect_locker_name', $selected_locker['name']);
            $order->update_meta_data('_tcgconnect_locker_address', $selected_locker['address']);
            if (!empty($selected_locker['service_type'])) {
                $order->update_meta_data('_tcgconnect_service_type', strtolower($selected_locker['service_type']));
            }
            $shipping_methods = $order->get_shipping_methods();
            foreach ($shipping_methods as $shipping_method) {
                if (!$this->tcgconnect_shipping_item_uses_delivery_location($shipping_method)) {
                    continue;
                }
                if ($shipping_method->get_method_id() === 'tcgconnect_shipping' ||
                    $shipping_method->get_instance_id() === 'locker') {

                    $shipping_method->update_meta_data('tcgconnect_locker_destination', $selected_locker['code']);
                    $shipping_method->update_meta_data('tcgconnect_locker_code', $selected_locker['code']);
                    $shipping_method->update_meta_data('tcgconnect_locker_name', $selected_locker['name']);
                    if (!empty($selected_locker['service_type'])) {
                        $shipping_method->update_meta_data('tcgconnect_service_type', strtolower($selected_locker['service_type']));
                    }
                
                }
            }
        }
    }

    // Ensure shipping item meta is populated at creation time
    public function add_locker_meta_to_shipping_item($item, $package_key, $package, $order) {
        $selected_locker = null;
        if (function_exists('WC') && WC()->session) {
            $selected_locker = WC()->session->get('tcgconnect_selected_locker');
        }
        if (!$selected_locker || empty($selected_locker['code'])) {
            return;
        }
        if (method_exists($item, 'get_method_id') && $item->get_method_id() !== 'tcgconnect_shipping') {
            return;
        }
        if (!$this->tcgconnect_shipping_item_uses_delivery_location($item)) {
            return;
        }
        $item->update_meta_data('tcgconnect_locker_destination', $selected_locker['code']);
        $item->update_meta_data('tcgconnect_locker_code', $selected_locker['code']);
        $item->update_meta_data('tcgconnect_locker_name', $selected_locker['name']);
        if (!empty($selected_locker['service_type'])) {
            $item->update_meta_data('tcgconnect_service_type', strtolower($selected_locker['service_type']));
        }
    }

    // Ensure meta exists on all shipping items even if session was set late
    public function finalize_locker_meta_on_order($order) {
        $selected_locker = null;
        if (function_exists('WC') && WC()->session) {
            $selected_locker = WC()->session->get('tcgconnect_selected_locker');
        }
        if (!$selected_locker || empty($selected_locker['code'])) {
            return;
        }
        foreach ($order->get_shipping_methods() as $item) {
            if (method_exists($item, 'get_method_id') && $item->get_method_id() !== 'tcgconnect_shipping') {
                continue;
            }
            if (!$this->tcgconnect_shipping_item_uses_delivery_location($item)) {
                continue;
            }
            if (!$item->get_meta('tcgconnect_locker_code', true) && !$item->get_meta('locker_code', true)) {
                $item->update_meta_data('tcgconnect_locker_destination', $selected_locker['code']);
                $item->update_meta_data('tcgconnect_locker_code', $selected_locker['code']);
                $item->update_meta_data('tcgconnect_locker_name', $selected_locker['name']);
                if (!empty($selected_locker['service_type'])) {
                    $item->update_meta_data('tcgconnect_service_type', strtolower($selected_locker['service_type']));
                }
            }
        }
        $order->save();
    }
    
    /**
     * Create or update the Return page. Only runs when an administrator asks
     * for it from the TCG App screen; activation never creates a page.
     *
     * The page links out to the TCG Connect return-order form rather than
     * embedding it (an iframe was used before 3.0.6 and was removed).
     *
     * Rules:
     *  - Needs a store reference from TCG. Without one there is nothing safe
     *    to link to, so nothing is created.
     *  - Only the page this plugin created (stored ID + marker) is updated.
     *    Pages with the same title are never looked up or overwritten; a new
     *    page gets its own unique slug from WordPress.
     *  - A generated page the merchant has since rewritten is left alone.
     *
     * @return int|WP_Error Page ID, or an error explaining why nothing was written.
     */
    public function create_return_page() {
        if ( '' === $this->get_return_url() ) {
            return new WP_Error(
                'tcgconnect_no_store_ref',
                __( 'TCG has not issued a store reference for this store yet, so there is no returns form to link to. Connect the store in TCG Connect, then try again.', 'the-courier-guy-connect-app' )
            );
        }

        $page = $this->get_stored_return_page();
        if ( $page && ! $this->return_page_is_ours( $page ) ) {
            return new WP_Error(
                'tcgconnect_return_page_edited',
                __( 'Your Return page has been edited, so it was not overwritten. Edit it yourself, or delete it and create it again here.', 'the-courier-guy-connect-app' )
            );
        }

        return $this->write_return_page( $page, true );
    }

    /**
     * Content of the generated Return page for a given returns URL. With no
     * URL (no store reference yet) the page explains that returns are handled
     * by the store for now, and contains no link at all.
     */
    private function get_return_page_content( $return_url ) {
        if ( '' === $return_url ) {
            return '<p class="tcgconnect-return-page">' . esc_html__( 'Online returns are not available for this store yet. Please contact us to arrange a return.', 'the-courier-guy-connect-app' ) . '</p>';
        }

        $page_content  = '<p class="tcgconnect-return-page">' . esc_html__( 'Need to send an order back? Returns for this store are handled by The Courier Guy through the TCG Connect returns portal.', 'the-courier-guy-connect-app' ) . '</p>';
        $page_content .= '<p>' . esc_html__( 'Selecting the button below opens the TCG Connect returns form on tcgconnect.co.za, where you can book your return and arrange collection. You will be leaving this website.', 'the-courier-guy-connect-app' ) . '</p>';
        $page_content .= '<p><a class="button" href="' . esc_url( $return_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Start a return on TCG Connect', 'the-courier-guy-connect-app' ) . '</a></p>';
        return $page_content;
    }

    /**
     * Write the generated content to $page (existing, ours) or to a new page.
     *
     * @param WP_Post|null $page
     * @param bool         $publish True when an administrator asked for the
     *                              page; background upgrades keep its status.
     * @return int|WP_Error
     */
    private function write_return_page( $page, $publish ) {
        $page_data = array(
            'post_content' => $this->get_return_page_content( $this->get_return_url() ),
        );

        if ( $page ) {
            $page_data['ID'] = $page->ID;
            if ( $publish ) {
                $page_data['post_status'] = 'publish';
            }
            $page_id = wp_update_post( $page_data, true );
        } else {
            $page_data['post_title']  = __( 'Returns', 'the-courier-guy-connect-app' );
            $page_data['post_status'] = 'publish';
            $page_data['post_type']   = 'page';
            $page_id = wp_insert_post( $page_data, true );
        }

        if ( is_wp_error( $page_id ) ) {
            TCGConnect_Logger::log( 'TCG Plugin: Failed to create/update Return page - ' . $page_id->get_error_message(), array(), 'error' );
            return $page_id;
        }

        if ( function_exists( 'update_post_meta' ) ) {
            update_post_meta( $page_id, self::RETURN_PAGE_META, '1' );
        }

        // Store the page ID, plus a fingerprint of what was just written so
        // maybe_upgrade_return_page() knows when it goes stale.
        update_option( 'tcgconnect_return_page_id', $page_id );
        update_option( 'tcgconnect-return-page-signature', $this->get_return_page_signature() );

        return $page_id;
    }
    
    /**
     * AJAX handler for manual Return page creation
     */
    public function ajax_create_return_page() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'tcgconnect_nonce')) {
            wp_send_json_error(array('message' => 'Security check failed'));
            return;
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
            return;
        }
        
        $page_id = $this->create_return_page();

        if (is_wp_error($page_id)) {
            wp_send_json_error(array('message' => $page_id->get_error_message()));
            return;
        }
        
        if ($page_id) {
            $page_url = get_permalink($page_id);
            wp_send_json_success(array(
                'message' => 'Return page created/updated successfully!',
                'page_id' => $page_id,
                'page_url' => $page_url
            ));
        } else {
            wp_send_json_error(array('message' => 'Failed to create Return page'));
        }
    }
    
    public function activate() {
        // WooCommerce is declared in the Requires Plugins header, so WordPress
        // 6.5+ will not activate the plugin without it. On older versions the
        // plugin stays inert and init() shows an admin notice; activation
        // itself prints nothing and stops nothing.
        if (!class_exists('WooCommerce')) {
            return;
        }
        
        add_action('before_woocommerce_init', array($this, 'declare_hpos_compatibility'));
        
        $this->init_default_options();
        
        $this->includes();

        // Register the /tcg-api/v1/ rewrite rules (database only; .htaccess
        // is not written) so they work right after activation.
        if ( class_exists( 'TCGConnect_API' ) ) {
            TCGConnect_API::register_rewrite_rules();
            flush_rewrite_rules( false );
        }
        
        $this->register_shipping_method();
        
        // Shipping zones are NOT changed on activation. The TCG method is added
        // to the store's zones when the administrator connects the store
        // (TCGConnect_Admin::generate_token_action()), or with "Add TCG to All
        // Zones" on the TCG App screen.

        // The Return page is NOT created here. It is created only when an
        // administrator presses "Create Return Page" on the TCG App screen,
        // and never over an existing page.
    }
    
    public function deactivate() {
        $this->includes();

        if ( class_exists( 'TCGConnect_API' ) ) {
            TCGConnect_API::remove_htaccess_rules();
            delete_option( 'tcgconnect_settings_update_rewrite_version' );
        }

        // Zone method instances are intentionally left in place: WooCommerce
        // ignores instances whose method class is not registered, so they are
        // inert while the plugin is inactive, and the merchant's zone
        // configuration survives a deactivate/reactivate cycle unchanged.
        // Full removal happens in uninstall.php when the plugin is deleted.
    }

    /** Option behind "Require a phone number at checkout" on the TCG App screen. */
    const REQUIRE_PHONE_OPTION = 'tcgconnect_require_phone';

    /**
     * Should the checkout phone field be required? On by default because TCG
     * needs a number to reach the recipient. This only affects checkout while
     * the plugin is active and the setting is on; WooCommerce's own
     * "Phone field" setting is never read or written here.
     */
    public static function phone_required() {
        return '0' !== (string) get_option( self::REQUIRE_PHONE_OPTION, '1' );
    }

    /**
     * Force phone to be required in the default address fields and strip "(optional)" text.
     */
    public function require_phone_field($fields) {
        if (!self::phone_required()) {
            return $fields;
        }
        if (isset($fields['phone'])) {
            $fields['phone']['required'] = true;
            if (!isset($fields['phone']['class']) || !is_array($fields['phone']['class'])) {
                $fields['phone']['class'] = array();
            }
            $fields['phone']['class'] = array_values(array_unique(array_diff($fields['phone']['class'], array('optional', 'hidden'))));
            if (!in_array('validate-required', $fields['phone']['class'], true)) {
                $fields['phone']['class'][] = 'validate-required';
            }
            $label = isset($fields['phone']['label']) && is_string($fields['phone']['label'])
                ? $fields['phone']['label']
                : __('Phone', 'the-courier-guy-connect-app');
            $label = preg_replace('/\\s*\\(.*optional.*\\)/i', '', $label);
            $label = trim($label);
            $fields['phone']['label'] = $label !== '' ? $label : __('Phone', 'the-courier-guy-connect-app');
        }
        return $fields;
    }

    /**
     * Ensure checkout phone fields (billing/shipping) are required and cleanly labelled.
     */
    public function ensure_checkout_phone_required($fields) {
        if (!self::phone_required()) {
            return $fields;
        }
        foreach (array('billing', 'shipping') as $section) {
            $key = $section . '_phone';
            if (isset($fields[$section][$key])) {
                $fields[$section][$key]['required'] = true;
                if (!isset($fields[$section][$key]['class']) || !is_array($fields[$section][$key]['class'])) {
                    $fields[$section][$key]['class'] = array();
                }
                $fields[$section][$key]['class'] = array_values(array_unique(array_diff($fields[$section][$key]['class'], array('optional', 'hidden'))));
                if (!in_array('validate-required', $fields[$section][$key]['class'], true)) {
                    $fields[$section][$key]['class'][] = 'validate-required';
                }
                $label = isset($fields[$section][$key]['label']) && is_string($fields[$section][$key]['label'])
                    ? $fields[$section][$key]['label']
                    : __('Phone', 'the-courier-guy-connect-app');
                $label = preg_replace('/\\s*\\(.*optional.*\\)/i', '', $label);
                $label = trim($label);
                $fields[$section][$key]['label'] = $label !== '' ? $label : __('Phone', 'the-courier-guy-connect-app');
            }
        }
        return $fields;
    }
    
    public function declare_hpos_compatibility() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        }
    }
    
    /**
     * Warn admins when more than one copy of this plugin is installed.
     *
     * Duplicates appear when an uploaded zip unpacks to a different folder
     * name than the installed copy (WordPress only offers its
     * "Replace current with uploaded" flow for matching folder names).
     * The stale copy then lingers — and if it stays ACTIVE while the new
     * upload sits inactive, the site keeps running the old code.
     * Shown only on the Plugins screen and the TCG admin page.
     */
    public function duplicate_installation_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = ($screen && isset($screen->id)) ? $screen->id : '';
        if (!in_array($screen_id, array('plugins', 'plugins-network', 'toplevel_page_tcgconnect-app'), true)) {
            return;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $this_basename = plugin_basename(__FILE__);
        // Match the current display name plus legacy names so older copies are still detected.
        $known_names   = array('The Courier Guy Connect App', 'TCG Rates', 'TCG Rates Plugin');
        $duplicates    = array();

        foreach (get_plugins() as $basename => $data) {
            if ($basename === $this_basename) {
                continue;
            }
            $same_main_file = basename($basename) === basename($this_basename);
            $same_name      = isset($data['Name']) && in_array($data['Name'], $known_names, true);
            if ($same_main_file || $same_name) {
                $duplicates[$basename] = isset($data['Version']) ? $data['Version'] : '?';
            }
        }

        if (empty($duplicates)) {
            return;
        }

        $running_dir = dirname($this_basename);
        ?>
        <div class="notice notice-warning">
            <p><strong><?php esc_html_e('The Courier Guy Connect App: duplicate installation detected.', 'the-courier-guy-connect-app'); ?></strong></p>
            <p>
                <?php
                printf(
                    /* translators: 1: folder name, 2: version */
                    esc_html__('The copy currently running is in folder %1$s (version %2$s). The following extra copies are also installed:', 'the-courier-guy-connect-app'),
                    '<code>' . esc_html($running_dir) . '</code>',
                    esc_html(TCGCONNECT_VERSION)
                );
                ?>
            </p>
            <ul style="list-style: disc; padding-left: 20px;">
                <?php foreach ($duplicates as $basename => $version) : ?>
                    <li>
                        <code><?php echo esc_html(dirname($basename)); ?></code>
                        (<?php
                        /* translators: %s: installed plugin version number. */
                        echo esc_html(sprintf(__('version %s', 'the-courier-guy-connect-app'), $version)); ?><?php
                        if (is_plugin_active($basename)) {
                            echo ', <strong>' . esc_html__('active', 'the-courier-guy-connect-app') . '</strong>';
                        }
                        ?>)
                    </li>
                <?php endforeach; ?>
            </ul>
            <p><?php esc_html_e('Keep only one copy: deactivate and delete the others from the Plugins screen. Your TCG settings are stored in the database and are kept when a duplicate copy is deleted.', 'the-courier-guy-connect-app'); ?></p>
        </div>
        <?php
    }

    public function woocommerce_compatibility_notice() {
        $issues = array();
        
        if (class_exists('TCGConnect_Compatibility')) {
            $issues = TCGConnect_Compatibility::get_compatibility_issues();
        } else {
            if (!class_exists('WooCommerce')) {
                $issues[] = 'WooCommerce is not installed or activated';
            } elseif (defined('WC_VERSION') && version_compare(WC_VERSION, '8.0.0', '<')) {
                $issues[] = 'WooCommerce version ' . WC_VERSION . ' is too old. Minimum required: 8.0.0';
            }
        }
        
        if (!empty($issues)) {
            ?>
            <div class="notice notice-error">
                <p><strong><?php esc_html_e('The Courier Guy Connect App Compatibility Issues:', 'the-courier-guy-connect-app'); ?></strong></p>
                <ul>
                    <?php foreach ($issues as $issue): ?>
                        <li><?php echo esc_html($issue); ?></li>
                    <?php endforeach; ?>
                </ul>
                <p><?php esc_html_e('Please resolve these issues to use The Courier Guy Connect App.', 'the-courier-guy-connect-app'); ?></p>
            </div>
            <?php
        }
    }
}

TCGConnect_Rates_Plugin::register_class_aliases();
TCGConnect_Rates_Plugin::get_instance();
