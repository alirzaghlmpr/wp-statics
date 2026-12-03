<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Per-content analytics: everything the edit-screen metabox needs about one
 * post/page/product, gathered in one place.
 *
 * Two data sources, chosen per metric for the same reasons the rest of the
 * plugin uses them:
 *
 * - wp_wps_daily_stats (long retention, fast aggregates) for views, the
 *   channel split, the daily trend and period-over-period comparison.
 * - wp_wps_hits (raw, pruned after the retention window) for anything the
 *   rollup doesn't keep a dimension for: unique visitors, devices, referrer
 *   hosts, UTM campaigns, and engagement time (heartbeat rows).
 *
 * Raw metrics are clamped to the retention window; get_summary() reports
 * whether that happened (raw_truncated) so the UI can say so instead of
 * silently under-reporting.
 */
class WPS_Object_Stats {

    /** Range tabs offered by the metabox. Keys are stable (used in data-wps-tab). */
    const RANGES = array(
        '7d'  => array( 'label' => '۷ روز', 'days' => 7 ),
        '30d' => array( 'label' => '۳۰ روز', 'days' => 30 ),
    );

    const DEFAULT_RANGE = '30d';

    /** A visitor-day with more heartbeats than this is treated as an idle tab, not reading time. */
    const MAX_HEARTBEATS_PER_VISITOR_DAY = 60;

    const TOP_REFERRERS = 5;
    const TOP_CAMPAIGNS = 5;

    public static function get_ranges() {
        return self::RANGES;
    }

    public static function get_range_days( $range_key ) {
        return isset( self::RANGES[ $range_key ] ) ? self::RANGES[ $range_key ]['days'] : self::RANGES[ self::DEFAULT_RANGE ]['days'];
    }

    /**
     * @param bool $with_sales Fill the 'sales' key (WooCommerce products only).
     * @return array See the shape documented on the returned array below.
     */
    public static function get_summary( $object_type, $object_id, $days, $with_sales = false ) {
        global $wpdb;

        $now        = current_time( 'timestamp' );
        $end_date   = gmdate( 'Y-m-d', $now );
        $start_date = gmdate( 'Y-m-d', $now - ( ( $days - 1 ) * DAY_IN_SECONDS ) );

        // Same-length window immediately before the selected one, for the
        // "vs previous period" delta.
        $prev_end_date   = gmdate( 'Y-m-d', $now - ( $days * DAY_IN_SECONDS ) );
        $prev_start_date = gmdate( 'Y-m-d', $now - ( ( ( 2 * $days ) - 1 ) * DAY_IN_SECONDS ) );

        $views      = WPS_Rollup_Repository::get_views_total_for_object( $object_type, $object_id, $start_date, $end_date );
        $prev_views = WPS_Rollup_Repository::get_views_total_for_object( $object_type, $object_id, $prev_start_date, $prev_end_date );
        // Share-of-site denominator: every real content/home/archive view,
        // but not 404 hits — a broken URL isn't "site traffic" to compare an
        // article's share against.
        $site_views = self::get_site_views( $start_date, $end_date );

        $retention_days = self::get_retention_days();
        $raw_start_date = gmdate( 'Y-m-d', max(
            strtotime( $start_date ),
            $now - ( ( $retention_days - 1 ) * DAY_IN_SECONDS )
        ) );
        $raw_truncated  = $raw_start_date > $start_date;
        $raw_start      = $raw_start_date . ' 00:00:00';
        $raw_end        = $end_date . ' 23:59:59';

        $summary = array(
            'days'            => (int) $days,
            'start_date'      => $start_date,
            'end_date'        => $end_date,
            'prev_start_date' => $prev_start_date,
            'prev_end_date'   => $prev_end_date,
            'views'           => (int) $views,
            'prev_views'      => (int) $prev_views,
            'delta_pct'       => $prev_views > 0 ? ( ( $views - $prev_views ) / $prev_views ) * 100 : null,
            'site_views'      => (int) $site_views,
            'share_pct'       => $site_views > 0 ? ( $views / $site_views ) * 100 : 0.0,
            'visitors'        => self::get_visitors( $object_type, $object_id, $raw_start, $raw_end ),
            'avg_time_seconds' => self::get_avg_time_seconds( $object_type, $object_id, $raw_start, $raw_end ),
            'daily'           => self::get_daily_views( $object_type, $object_id, $start_date, $end_date ),
            'channels'        => WPS_Rollup_Repository::get_channel_breakdown_for_object( $object_type, $object_id, $start_date, $end_date ),
            'devices'         => self::get_device_breakdown( $object_type, $object_id, $raw_start, $raw_end ),
            'referrers'       => self::get_referrers( $object_type, $object_id, $raw_start, $raw_end ),
            'campaigns'       => self::get_campaigns( $object_type, $object_id, $raw_start, $raw_end ),
            'raw_start_date'  => $raw_start_date,
            'raw_truncated'   => $raw_truncated,
        );

        if ( $with_sales ) {
            $sales_channels = WPS_Sales_Repository::get_channel_breakdown_for_product( $object_id, $start_date, $end_date );
            $qty            = 0;
            $revenue        = 0.0;

            foreach ( $sales_channels as $row ) {
                $qty     += (int) $row->qty;
                $revenue += (float) $row->revenue;
            }

            $summary['sales'] = array(
                'qty'        => $qty,
                'revenue'    => $revenue,
                'channels'   => $sales_channels,
                'conversion' => $views > 0 ? ( $qty / $views ) * 100 : 0.0,
            );
        }

        return $summary;
    }

    /**
     * Live count for today, straight from raw hits. Deliberately raw: the
     * rollup only refreshes hourly, and "how is this article doing right
     * now" is the one number editors check most on a news site.
     */
    public static function get_views_today( $object_type, $object_id ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_hits';
        $today = current_time( 'Y-m-d' );

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT visitor_token) FROM $table
             WHERE object_type = %s AND object_id = %d AND hit_type = 'view'
               AND created_at >= %s AND created_at <= %s",
            $object_type,
            $object_id,
            $today . ' 00:00:00',
            $today . ' 23:59:59'
        ) );
    }

    /** Lifetime views from the rollup — kept indefinitely, unlike raw hits. */
    public static function get_lifetime_views( $object_type, $object_id ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_daily_stats';

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(views), 0) FROM $table WHERE object_type = %s AND object_id = %d",
            $object_type,
            $object_id
        ) );
    }

    /** @return array<array{date:string,views:int}> every day in the range, zero-filled, date asc. */
    private static function get_daily_views( $object_type, $object_id, $start_date, $end_date ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_daily_stats';

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT stat_date, SUM(views) AS views FROM $table
             WHERE object_type = %s AND object_id = %d AND stat_date BETWEEN %s AND %s
             GROUP BY stat_date
             ORDER BY stat_date ASC",
            $object_type,
            $object_id,
            $start_date,
            $end_date
        ) );

        $by_date = array();

        foreach ( $rows as $row ) {
            $by_date[ $row->stat_date ] = (int) $row->views;
        }

        $daily = array();

        for ( $t = strtotime( $start_date ); $t <= strtotime( $end_date ); $t += DAY_IN_SECONDS ) {
            $date    = gmdate( 'Y-m-d', $t );
            $daily[] = array(
                'date'  => $date,
                'views' => isset( $by_date[ $date ] ) ? $by_date[ $date ] : 0,
            );
        }

        return $daily;
    }

    private static function get_site_views( $start_date, $end_date ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_daily_stats';

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(views), 0) FROM $table
             WHERE object_type <> '404' AND stat_date BETWEEN %s AND %s",
            $start_date,
            $end_date
        ) );
    }

    private static function get_visitors( $object_type, $object_id, $start, $end ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_hits';

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT visitor_token) FROM $table
             WHERE object_type = %s AND object_id = %d AND hit_type = 'view'
               AND created_at BETWEEN %s AND %s",
            $object_type,
            $object_id,
            $start,
            $end
        ) );
    }

    /** @return array<object{device_type:string,visitors:int}> */
    private static function get_device_breakdown( $object_type, $object_id, $start, $end ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_hits';

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT device_type, COUNT(DISTINCT visitor_token) AS visitors FROM $table
             WHERE object_type = %s AND object_id = %d AND hit_type = 'view'
               AND created_at BETWEEN %s AND %s
             GROUP BY device_type
             ORDER BY visitors DESC",
            $object_type,
            $object_id,
            $start,
            $end
        ) );
    }

    /** @return array<object{referrer_host:string,visitors:int}> top external referrers. */
    private static function get_referrers( $object_type, $object_id, $start, $end ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_hits';

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT referrer_host, COUNT(DISTINCT visitor_token) AS visitors FROM $table
             WHERE object_type = %s AND object_id = %d AND hit_type = 'view'
               AND referrer_host IS NOT NULL AND referrer_host <> ''
               AND created_at BETWEEN %s AND %s
             GROUP BY referrer_host
             ORDER BY visitors DESC
             LIMIT %d",
            $object_type,
            $object_id,
            $start,
            $end,
            self::TOP_REFERRERS
        ) );
    }

    /** @return array<object{utm_campaign:string,visitors:int}> */
    private static function get_campaigns( $object_type, $object_id, $start, $end ) {
        global $wpdb;

        $table = $wpdb->prefix . 'wps_hits';

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT utm_campaign, COUNT(DISTINCT visitor_token) AS visitors FROM $table
             WHERE object_type = %s AND object_id = %d AND hit_type = 'view'
               AND utm_campaign IS NOT NULL AND utm_campaign <> ''
               AND created_at BETWEEN %s AND %s
             GROUP BY utm_campaign
             ORDER BY visitors DESC
             LIMIT %d",
            $object_type,
            $object_id,
            $start,
            $end,
            self::TOP_CAMPAIGNS
        ) );
    }

    /**
     * Estimated average time on page, from heartbeat rows (the tracker fires
     * one per minute while the tab is visible). Averaged per visitor-day,
     * which is the unit visitor_token actually identifies — it rotates daily
     * by design, so a cross-day per-visitor average isn't available.
     *
     * Capped per visitor-day so a forgotten background tab doesn't inflate
     * the average; rows with zero heartbeats simply don't contribute.
     */
    private static function get_avg_time_seconds( $object_type, $object_id, $start, $end ) {
        global $wpdb;

        $table    = $wpdb->prefix . 'wps_hits';
        $interval = (int) ( WPS_Frontend::HEARTBEAT_INTERVAL_MS / 1000 );

        if ( $interval < 1 ) {
            return 0;
        }

        $avg = $wpdb->get_var( $wpdb->prepare(
            "SELECT AVG(secs) FROM (
                SELECT visitor_token, DATE(created_at) AS visit_day,
                       LEAST(COUNT(*), %d) * %d AS secs
                FROM $table
                WHERE object_type = %s AND object_id = %d AND hit_type = 'heartbeat'
                  AND created_at BETWEEN %s AND %s
                GROUP BY visitor_token, DATE(created_at)
            ) AS per_visitor_day",
            self::MAX_HEARTBEATS_PER_VISITOR_DAY,
            $interval,
            $object_type,
            $object_id,
            $start,
            $end
        ) );

        return (int) round( (float) $avg );
    }

    private static function get_retention_days() {
        $settings = get_option( WPS_Activator::SETTINGS_OPTION, array() );
        $days     = isset( $settings['retention_days'] ) ? (int) $settings['retention_days'] : 35;

        return max( 1, $days );
    }
}
