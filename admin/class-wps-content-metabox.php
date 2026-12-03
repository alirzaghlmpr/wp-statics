<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Per-content analytics for regular posts and pages, in the edit screen.
 *
 * Registered in the normal (full-width) context rather than the sidebar:
 * the upgraded box carries a trend chart and four breakdown panels, which
 * need room to be readable — and on a news site this is the box editors
 * check every time they open an article. "pages" in the everyday sense
 * covers blog posts too, not just the literal WordPress "Page" post type.
 */
class WPS_Content_Metabox {

    public static function init() {
        add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
    }

    public static function register() {
        foreach ( array( 'post', 'page' ) as $post_type ) {
            add_meta_box(
                'wps_content_stats',
                'آمار بازدید (آمار سایت)',
                array( __CLASS__, 'render' ),
                $post_type,
                'normal',
                'high'
            );
        }
    }

    public static function render( $post ) {
        $object_type = ( 'page' === $post->post_type ) ? 'page' : 'post';

        WPS_Object_Stats_View::render( $object_type, $post->ID, false );
    }
}
