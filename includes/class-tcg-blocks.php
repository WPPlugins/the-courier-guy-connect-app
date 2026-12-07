<?php

defined('ABSPATH') || exit;

/**
 * WooCommerce Blocks compatibility class
 * Note: Blocks integration temporarily disabled to avoid compatibility issues
 */
class TCGConnect_Blocks {
    
    public static function init() {
        // TODO: Implement proper blocks integration in future version
    }

    public static function register_blocks_integration() {
        return;
    }

    public static function register_checkout_block_integration($integration_registry) {
        return;
    }
}

/**
 * Integration class for WooCommerce Blocks
 * Note: Currently disabled - see TCGConnect_Blocks::init() for details
 */
class TCGConnect_Blocks_Integration {
    
    public function get_name() {
        return 'the-courier-guy-connect-app';
    }
    
    public function initialize() {
    }
    
    public function get_script_handles() {
        return array();
    }
    
    public function get_script_data() {
        return array(
            'tcgconnect_enabled' => class_exists('TCGConnect_Admin')
                ? !empty(TCGConnect_Admin::get_site_key()) && !empty(TCGConnect_Admin::get_bearer_token())
                : !empty(get_option('tcgconnect-site-key')) && !empty(get_option('tcgconnect-api-key'))
        );
    }
    
    public function get_editor_script_handles() {
        return array();
    }
}
