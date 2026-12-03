<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Per-product analytics: the same view/engagement breakdown as
 * WPS_Content_Metabox, plus the sales block (units, revenue, conversion and
 * the sales split by traffic source).
 *
 * Normal context, low priority — the WooCommerce product-data panel also
 * lives in the normal context at high priority, so this box sits below it
 * rather than pushing the product's own fields down the screen.
 */
class WPS_Product_Metabox {

    public static function init() {
        add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
    }

    public static function register() {
        add_meta_box(
            'wps_product_stats',
            'آمار محصول (آمار سایت)',
            array( __CLASS__, 'render' ),
            'product',
            'normal',
            'low'
        );
    }

    public static function render( $post ) {
        WPS_Object_Stats_View::render( 'product', $post->ID, true );
    }
}
