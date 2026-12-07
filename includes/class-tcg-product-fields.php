<?php

defined( 'ABSPATH' ) || exit;

/**
 * TCGConnect_Product_Fields
 *
 * Adds two optional per-product inputs to the product edit screen (Shipping tab):
 *   - Warehouse Name    (meta: _tcgconnect_warehouse_name)
 *   - Warehouse Address (meta: _tcgconnect_warehouse_address)
 *
 * When at least one of them is set on a purchased product, TCGConnect_Orders forwards
 * them to the TCG API as a JSON-encoded `location` string on each
 * fulfillment_details.dimensions entry, e.g.:
 *   "location": "{\"location_name\":\"South Africa 1\",\"address\":\"46 Tin Road, Randburg\"}"
 *
 * Variations inherit the parent product's warehouse fields.
 */
class TCGConnect_Product_Fields {

    const META_WAREHOUSE_NAME    = '_tcgconnect_warehouse_name';
    const META_WAREHOUSE_ADDRESS = '_tcgconnect_warehouse_address';

    /**
     * "Ship this product in its own parcel" flag.
     *
     * The plugin never writes this one — merchants (or their other integrations)
     * set it on the product. The prefixed key is the documented name. Values
     * stored under the pre-3.0 name are moved by TCGConnect_Upgrade, and that
     * name is still read as a fallback for integrations that keep writing it.
     */
    const META_SINGLE_PARCEL = '_tcgconnect_single_parcel';

    /**
     * Should this product be shipped as its own parcel?
     *
     * @param WC_Product|null $product
     * @return bool
     */
    public static function is_single_parcel( $product ) {
        if ( ! $product || ! method_exists( $product, 'get_meta' ) ) {
            return false;
        }

        $value = $product->get_meta( self::META_SINGLE_PARCEL, true );
        if ( '' === $value || null === $value || false === $value ) {
            $value = $product->get_meta( self::legacy_single_parcel_key(), true );
        }

        return (bool) $value;
    }

    /**
     * Pre-3.0 meta name, built from the old prefix so it is clearly legacy data.
     */
    private static function legacy_single_parcel_key() {
        return 'product_single_parcel_' . ( class_exists( 'TCGConnect_Upgrade' ) ? TCGConnect_Upgrade::LEGACY_PREFIX : 'tcg' );
    }

    /**
     * Register product edit screen hooks.
     */
    public static function init() {
        add_action( 'woocommerce_product_options_shipping', array( __CLASS__, 'render_fields' ) );
        add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_fields' ) );
    }

    /**
     * Render the warehouse inputs in the product data Shipping tab.
     */
    public static function render_fields() {
        if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
            return;
        }

        woocommerce_wp_text_input( array(
            'id'          => self::META_WAREHOUSE_NAME,
            'label'       => __( 'Warehouse Name', 'the-courier-guy-connect-app' ),
            'description' => __( 'Optional. Sent to TCG as the fulfillment location name for this product.', 'the-courier-guy-connect-app' ),
            'desc_tip'    => true,
        ) );

        woocommerce_wp_text_input( array(
            'id'          => self::META_WAREHOUSE_ADDRESS,
            'label'       => __( 'Warehouse Address', 'the-courier-guy-connect-app' ),
            'description' => __( 'Optional. Sent to TCG as the fulfillment location address for this product.', 'the-courier-guy-connect-app' ),
            'desc_tip'    => true,
        ) );
    }

    /**
     * Persist the warehouse inputs when the product is saved.
     *
     * @param WC_Product $product
     */
    public static function save_fields( $product ) {
        foreach ( array( self::META_WAREHOUSE_NAME, self::META_WAREHOUSE_ADDRESS ) as $meta_key ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs on woocommerce_admin_process_product_object; WooCommerce has already verified the product-save nonce.
            $value = isset( $_POST[ $meta_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $meta_key ] ) ) : '';
            if ( $value !== '' ) {
                $product->update_meta_data( $meta_key, $value );
            } else {
                $product->delete_meta_data( $meta_key );
            }
        }
    }

    /**
     * Resolve the warehouse location for a product.
     *
     * Falls back to the parent product when the given product is a variation
     * without its own warehouse meta.
     *
     * @param WC_Product|null $product
     * @return array{location_name: string, address: string}|null  null when both fields are empty.
     */
    public static function get_warehouse_location( $product ) {
        if ( ! $product || ! method_exists( $product, 'get_meta' ) ) {
            return null;
        }

        $name    = trim( (string) $product->get_meta( self::META_WAREHOUSE_NAME, true ) );
        $address = trim( (string) $product->get_meta( self::META_WAREHOUSE_ADDRESS, true ) );

        if ( $name === '' && $address === '' && method_exists( $product, 'get_parent_id' ) ) {
            $parent_id = (int) $product->get_parent_id();
            if ( $parent_id > 0 && function_exists( 'wc_get_product' ) ) {
                $parent = wc_get_product( $parent_id );
                if ( $parent && method_exists( $parent, 'get_meta' ) ) {
                    $name    = trim( (string) $parent->get_meta( self::META_WAREHOUSE_NAME, true ) );
                    $address = trim( (string) $parent->get_meta( self::META_WAREHOUSE_ADDRESS, true ) );
                }
            }
        }

        if ( $name === '' && $address === '' ) {
            return null;
        }

        return array(
            'location_name' => $name,
            'address'       => $address,
        );
    }
}
