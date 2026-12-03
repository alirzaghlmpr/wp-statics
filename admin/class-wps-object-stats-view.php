<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Renders the per-content analytics metabox — the shared body behind both
 * WPS_Content_Metabox (posts/pages) and WPS_Product_Metabox (WooCommerce
 * products, plus a sales block).
 *
 * Two range tabs (7 / 30 days) are pre-rendered server-side and toggled by a
 * tiny script, deliberately avoiding a page reload: reloading an edit screen
 * would risk unsaved editor content.
 *
 * Styling lives in assets/css/wps-metabox.css, scoped under .wps-mb so it
 * never leaks into the rest of wp-admin and doesn't depend on the .wps-app
 * dashboard stylesheet (which only loads on the plugin's own screens).
 */
class WPS_Object_Stats_View {

    private static $DEVICE_LABELS = array(
        'desktop' => 'دسکتاپ',
        'mobile'  => 'موبایل',
        'tablet'  => 'تبلت',
    );

    public static function init() {
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
    }

    /** Edit screens only (post.php covers products too, they're a post type). */
    public static function enqueue_assets( $hook ) {
        if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
            return;
        }

        wp_enqueue_style(
            'wps-metabox',
            WPS_PLUGIN_URL . 'assets/css/wps-metabox.css',
            array(),
            WPS_VERSION
        );

        wp_enqueue_script(
            'wps-metabox',
            WPS_PLUGIN_URL . 'assets/js/wps-metabox.js',
            array(),
            WPS_VERSION,
            true
        );
    }

    public static function render( $object_type, $object_id, $include_sales = false ) {
        $object_id = (int) $object_id;

        if ( $object_id <= 0 ) {
            echo '<p class="wps-mb__empty">این محتوا هنوز ذخیره نشده است؛ آمار پس از انتشار در دسترس خواهد بود.</p>';
            return;
        }

        $ranges     = WPS_Object_Stats::get_ranges();
        $default    = WPS_Object_Stats::DEFAULT_RANGE;
        $today      = WPS_Object_Stats::get_views_today( $object_type, $object_id );
        $lifetime   = WPS_Object_Stats::get_lifetime_views( $object_type, $object_id );
        $summaries  = array();

        foreach ( $ranges as $key => $range ) {
            $summaries[ $key ] = WPS_Object_Stats::get_summary( $object_type, $object_id, $range['days'], $include_sales );
        }

        $uid = 'wps-mb-' . sanitize_html_class( $object_type ) . '-' . $object_id;
        ?>
        <div class="wps-mb" id="<?php echo esc_attr( $uid ); ?>" dir="rtl">
            <div class="wps-mb__bar">
                <div class="wps-mb__tabs" role="tablist" aria-label="بازه زمانی">
                    <?php foreach ( $ranges as $key => $range ) : ?>
                        <button type="button"
                                class="wps-mb__tab<?php echo $key === $default ? ' is-active' : ''; ?>"
                                data-wps-tab="<?php echo esc_attr( $key ); ?>"
                                role="tab"
                                aria-selected="<?php echo $key === $default ? 'true' : 'false'; ?>">
                            <?php echo esc_html( $range['label'] ); ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="wps-mb__chips">
                    <span class="wps-mb__chip wps-mb__chip--live"><i aria-hidden="true"></i>امروز: <?php echo esc_html( WPS_Admin_UI::number( $today ) ); ?> بازدید</span>
                    <span class="wps-mb__chip">همه‌زمان: <?php echo esc_html( WPS_Admin_UI::number( $lifetime ) ); ?> بازدید</span>
                </div>
            </div>

            <?php foreach ( $summaries as $key => $summary ) : ?>
                <div class="wps-mb__pane" data-wps-pane="<?php echo esc_attr( $key ); ?>" role="tabpanel"<?php echo $key === $default ? '' : ' hidden'; ?>>
                    <?php self::render_pane( $summary, $include_sales ); ?>
                </div>
            <?php endforeach; ?>

            <?php self::render_footer( $object_type, $include_sales ); ?>
        </div>
        <?php
    }

    private static function render_pane( array $summary, $include_sales ) {
        ?>
        <div class="wps-mb__kpis">
            <?php
            self::render_kpi( 'بازدید', WPS_Admin_UI::number( $summary['views'] ), self::delta_chip( $summary['delta_pct'] ) );
            self::render_kpi( 'بازدیدکننده یکتا', WPS_Admin_UI::number( $summary['visitors'] ) );
            self::render_kpi( 'سهم از بازدید سایت', self::percent( $summary['share_pct'], 1 ) );
            self::render_kpi( 'میانگین زمان مطالعه', self::format_seconds( $summary['avg_time_seconds'] ) );

            if ( $include_sales && isset( $summary['sales'] ) ) {
                self::render_kpi( 'فروش', WPS_Admin_UI::number( $summary['sales']['qty'] ) );
                self::render_kpi( 'درآمد', self::format_price( $summary['sales']['revenue'] ) );
                self::render_kpi( 'نرخ تبدیل', self::percent( $summary['sales']['conversion'], 1 ) );
            }
            ?>
        </div>

        <div class="wps-mb__trend">
            <?php echo self::sparkline( $summary['daily'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG built from ints. ?>
            <span class="wps-mb__trend-caption">روند بازدید روزانه<?php echo self::peak_caption( $summary['daily'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline. ?></span>
            <span class="wps-mb__trend-caption">آمار بازه هر ساعت به‌روزرسانی می‌شود؛ «امروز» در بالای همین کادر زنده است.</span>
        </div>

        <div class="wps-mb__grid">
            <?php
            self::render_channel_panel( $summary['channels'] );
            self::render_simple_panel( 'دستگاه بازدیدکنندگان', self::device_rows( $summary['devices'] ) );
            self::render_simple_panel( 'بیشترین ارجاع‌دهنده‌ها', self::referrer_rows( $summary['referrers'] ), 'ارجاع خارجی ثبت نشده است.' );

            if ( ! empty( $summary['campaigns'] ) ) {
                self::render_simple_panel( 'کمپین‌ها', self::campaign_rows( $summary['campaigns'] ) );
            }

            if ( $include_sales && isset( $summary['sales'] ) ) {
                self::render_sales_panel( $summary['sales'] );
            }
            ?>
        </div>

        <?php if ( ! empty( $summary['raw_truncated'] ) ) : ?>
            <p class="wps-mb__note">
                بازدیدکننده یکتا، دستگاه، ارجاع‌دهنده، کمپین و زمان مطالعه فقط برای بازه نگهداری داده خام در دسترس‌اند؛
                این بخش‌ها از <?php echo esc_html( self::format_date( $summary['raw_start_date'] ) ); ?> محاسبه شده‌اند.
            </p>
        <?php endif; ?>
        <?php
    }

    private static function render_kpi( $label, $value, $extra_html = '' ) {
        ?>
        <div class="wps-mb__kpi">
            <span class="wps-mb__kpi-label"><?php echo esc_html( $label ); ?></span>
            <span class="wps-mb__kpi-value"><?php echo esc_html( $value ); ?></span>
            <?php echo $extra_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped in delta_chip(). ?>
        </div>
        <?php
    }

    /** Coloured up/down chip for a period-over-period change; nothing when there's no baseline. */
    private static function delta_chip( $delta_pct ) {
        if ( null === $delta_pct ) {
            return '<span class="wps-mb__delta is-flat">دوره قبل بدون داده</span>';
        }

        $rounded  = (int) round( $delta_pct );
        $is_up    = $rounded >= 0;
        $arrow    = $is_up ? '▲' : '▼';
        $class    = $is_up ? 'is-up' : 'is-down';
        $absolute = number_format_i18n( abs( $rounded ) );

        return '<span class="wps-mb__delta ' . esc_attr( $class ) . '">' . esc_html( $arrow . ' ' . $absolute . '٪ نسبت به دوره قبل' ) . '</span>';
    }

    /** @param array<array{date:string,views:int}> $daily */
    private static function sparkline( array $daily ) {
        $width  = 320;
        $height = 56;
        $pad    = 4;

        $values = array();

        foreach ( $daily as $day ) {
            $values[] = (int) $day['views'];
        }

        if ( empty( $values ) || array_sum( $values ) === 0 ) {
            return '<div class="wps-mb__spark-empty">در این بازه بازدیدی ثبت نشده است.</div>';
        }

        $max   = max( $values );
        $count = count( $values );
        $step  = $count > 1 ? ( $width - ( 2 * $pad ) ) / ( $count - 1 ) : 0;
        $points = array();

        foreach ( $values as $i => $value ) {
            $x        = $count > 1 ? $pad + ( $i * $step ) : $width / 2;
            $y        = $height - $pad - ( ( $value / $max ) * ( $height - ( 2 * $pad ) ) );
            $points[] = round( $x, 2 ) . ',' . round( $y, 2 );
        }

        $line = implode( ' ', $points );
        $last_x = round( $count > 1 ? $width - $pad : $width / 2, 2 );
        $area = 'M ' . $pad . ',' . ( $height - $pad ) . ' L ' . $line . ' L ' . $last_x . ',' . ( $height - $pad ) . ' Z';

        return '<svg class="wps-mb__spark" viewBox="0 0 ' . $width . ' ' . $height . '" preserveAspectRatio="none" role="img" aria-label="روند بازدید روزانه">'
            . '<path class="wps-mb__spark-area" d="' . esc_attr( $area ) . '"></path>'
            . '<polyline class="wps-mb__spark-line" points="' . esc_attr( $line ) . '"></polyline>'
            . '</svg>';
    }

    /** @param array<array{date:string,views:int}> $daily */
    private static function peak_caption( array $daily ) {
        $peak = 0;

        foreach ( $daily as $day ) {
            $peak = max( $peak, (int) $day['views'] );
        }

        if ( $peak <= 0 ) {
            return '';
        }

        return ' — اوج روزانه: ' . WPS_Admin_UI::number( $peak );
    }

    /** Channel breakdown with the shared channel colours, count and a share bar. */
    private static function render_channel_panel( $rows ) {
        $items = array();
        $total = 0;

        foreach ( $rows as $row ) {
            $total += (int) $row->views;
        }

        foreach ( $rows as $row ) {
            $views   = (int) $row->views;
            $share   = $total > 0 ? ( $views / $total ) * 100 : 0;
            $items[] = array(
                'label' => WPS_Source_Classifier::get_label( $row->channel ),
                'color' => WPS_Admin_UI::channel_color( $row->channel ),
                'value' => WPS_Admin_UI::number( $views ),
                'bar'   => round( $share, 1 ),
            );
        }

        self::render_panel( 'منابع بازدید', $items, 'بازدیدی ثبت نشده است.' );
    }

    /** @param array<object{device_type:string,visitors:int}> $rows */
    private static function device_rows( $rows ) {
        $items = array();
        $total = 0;

        foreach ( $rows as $row ) {
            $total += (int) $row->visitors;
        }

        foreach ( $rows as $row ) {
            $label   = isset( self::$DEVICE_LABELS[ $row->device_type ] ) ? self::$DEVICE_LABELS[ $row->device_type ] : $row->device_type;
            $items[] = array(
                'label' => $label,
                'color' => '#0b7a85',
                'value' => WPS_Admin_UI::number( (int) $row->visitors ),
                'bar'   => $total > 0 ? round( ( (int) $row->visitors / $total ) * 100, 1 ) : 0,
            );
        }

        return $items;
    }

    /** @param array<object{referrer_host:string,visitors:int}> $rows */
    private static function referrer_rows( $rows ) {
        $items = array();
        $max   = 0;

        foreach ( $rows as $row ) {
            $max = max( $max, (int) $row->visitors );
        }

        foreach ( $rows as $row ) {
            $items[] = array(
                'label' => $row->referrer_host,
                'color' => '#6b7a90',
                'value' => WPS_Admin_UI::number( (int) $row->visitors ),
                'bar'   => $max > 0 ? round( ( (int) $row->visitors / $max ) * 100, 1 ) : 0,
            );
        }

        return $items;
    }

    /** @param array<object{utm_campaign:string,visitors:int}> $rows */
    private static function campaign_rows( $rows ) {
        $items = array();
        $max   = 0;

        foreach ( $rows as $row ) {
            $max = max( $max, (int) $row->visitors );
        }

        foreach ( $rows as $row ) {
            $items[] = array(
                'label' => $row->utm_campaign,
                'color' => '#0b7a85',
                'value' => WPS_Admin_UI::number( (int) $row->visitors ),
                'bar'   => $max > 0 ? round( ( (int) $row->visitors / $max ) * 100, 1 ) : 0,
            );
        }

        return $items;
    }

    private static function render_sales_panel( array $sales ) {
        $items = array();
        $max   = 0;

        foreach ( $sales['channels'] as $row ) {
            $max = max( $max, (int) $row->qty );
        }

        foreach ( $sales['channels'] as $row ) {
            $items[] = array(
                'label'  => WPS_Source_Classifier::get_label( $row->channel ),
                'color'  => WPS_Admin_UI::channel_color( $row->channel ),
                'value'  => WPS_Admin_UI::number( (int) $row->qty ),
                'bar'    => $max > 0 ? round( ( (int) $row->qty / $max ) * 100, 1 ) : 0,
                'suffix' => self::format_price( (float) $row->revenue ),
            );
        }

        self::render_panel( 'فروش به تفکیک منبع', $items, 'فروشی در این بازه ثبت نشده است.' );
    }

    private static function render_simple_panel( $title, array $items, $empty = 'داده‌ای برای این بازه ثبت نشده است.' ) {
        self::render_panel( $title, $items, $empty );
    }

    /**
     * @param array $items list of array{label:string,color:string,value:string,bar:float,suffix?:string}.
     */
    private static function render_panel( $title, array $items, $empty_text ) {
        ?>
        <div class="wps-mb__panel">
            <h4 class="wps-mb__panel-title"><?php echo esc_html( $title ); ?></h4>
            <?php if ( empty( $items ) ) : ?>
                <p class="wps-mb__panel-empty"><?php echo esc_html( $empty_text ); ?></p>
            <?php else : ?>
                <ul class="wps-mb__rows">
                    <?php foreach ( $items as $item ) : ?>
                        <li class="wps-mb__row">
                            <span class="wps-mb__dot" style="--c:<?php echo esc_attr( $item['color'] ); ?>"></span>
                            <span class="wps-mb__row-label" title="<?php echo esc_attr( $item['label'] ); ?>"><?php echo esc_html( $item['label'] ); ?></span>
                            <span class="wps-mb__row-value"><?php echo esc_html( $item['value'] ); ?><?php echo isset( $item['suffix'] ) ? ' <span class="wps-mb__row-sub">' . esc_html( $item['suffix'] ) . '</span>' : ''; ?></span>
                            <span class="wps-mb__row-bar" aria-hidden="true"><i style="--w:<?php echo esc_attr( max( 0, min( 100, (float) $item['bar'] ) ) ); ?>%;--c:<?php echo esc_attr( $item['color'] ); ?>"></i></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_footer( $object_type, $include_sales ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $page = ( 'product' === $object_type && $include_sales ) ? 'wp-statics-products' : 'wp-statics-pages';

        ?>
        <p class="wps-mb__foot">
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $page . '&wps_range=30d' ) ); ?>">گزارش کامل ←</a>
        </p>
        <?php
    }

    private static function percent( $value, $decimals = 0 ) {
        $value = (float) $value;

        // Whole numbers read better without a trailing ".0" in a compact card.
        if ( $decimals > 0 && floor( $value ) === $value ) {
            $decimals = 0;
        }

        return number_format_i18n( $value, $decimals ) . '٪';
    }

    private static function format_seconds( $seconds ) {
        $seconds = (int) $seconds;

        if ( $seconds <= 0 ) {
            return '—';
        }

        if ( $seconds < 60 ) {
            return number_format_i18n( $seconds ) . ' ثانیه';
        }

        return number_format_i18n( (int) round( $seconds / 60 ) ) . ' دقیقه';
    }

    private static function format_price( $amount ) {
        if ( function_exists( 'wc_price' ) ) {
            return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
        }

        return number_format_i18n( (float) $amount );
    }

    private static function format_date( $date ) {
        return mysql2date( 'Y/m/d', $date );
    }
}
