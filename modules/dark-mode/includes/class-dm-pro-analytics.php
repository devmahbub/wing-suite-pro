<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Dark mode usage analytics.
 *
 * Privacy contract (keep it when extending): the only thing stored is four
 * counters per day and device class (desktop / mobile): page views in light,
 * page views in dark, switches to dark, switches to light. No address, no
 * user agent, no user id, no cookie, no page URL. The browser sends one
 * beacon per page view and one per switch (POST wing-suite/v1/dm/event, no
 * nonce: the route is public and cache-safe; a rotating-hash rate limit
 * keeps scripts from inflating the numbers). Rows older than the retention
 * window are pruned daily; a weekly e-mail compares the last seven days with
 * the seven before. The Welcome screen shows the last 30 days.
 */
class Wing_Suite_Pro_DM_Analytics {

	const ROUTE   = 'wing-suite/v1';
	const CRON_PRUNE  = 'wingsuite_pro_dm_prune';
	const CRON_WEEKLY = 'wingsuite_pro_dm_weekly';

	public function __construct() {
		add_action( self::CRON_PRUNE, array( $this, 'prune' ) );
		add_action( self::CRON_WEEKLY, array( $this, 'weekly_email' ) );

		if ( ! Wing_Suite_Pro_DM::on( 'analytics_enabled' ) ) {
			return;
		}
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'wingsuite_dm_config', array( $this, 'config' ), 10, 2 );
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( 'wingsuite_welcome_after_modules', array( $this, 'welcome_card' ) );
	}

	public function config( $config, $context ) {
		if ( 'front' === $context ) {
			$config['analytics'] = esc_url_raw( rest_url( self::ROUTE . '/dm/event' ) );
		}
		return $config;
	}

	public function schedule() {
		if ( ! wp_next_scheduled( self::CRON_PRUNE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PRUNE );
		}
		if ( Wing_Suite_Pro_DM::on( 'analytics_email' ) ) {
			if ( ! wp_next_scheduled( self::CRON_WEEKLY ) ) {
				// Next Monday 08:00 site time.
				$next = strtotime( 'next monday 08:00', current_time( 'timestamp' ) ) - ( (int) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site-local arithmetic on purpose.
				wp_schedule_event( $next, 'weekly', self::CRON_WEEKLY );
			}
		} elseif ( wp_next_scheduled( self::CRON_WEEKLY ) ) {
			wp_clear_scheduled_hook( self::CRON_WEEKLY );
		}
	}

	public function routes() {
		register_rest_route( self::ROUTE, '/dm/event', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'record' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'ev'     => array( 'type' => 'string', 'required' => true, 'enum' => array( 'view', 'toggle' ) ),
				'dark'   => array( 'type' => 'boolean', 'required' => true ),
				'device' => array( 'type' => 'string', 'required' => false ),
			),
		) );
	}

	public function record( WP_REST_Request $request ) {
		if ( ! Wing_Suite_Pro_Helper::allowed( 'dm', 30 ) ) {
			return new WP_REST_Response( null, 429 );
		}
		global $wpdb;
		$device = Wing_Suite_Pro_Helper::device( (string) $request['device'] );
		$dark   = (bool) $request['dark'];
		$column = 'view' === $request['ev'] ? ( $dark ? 'views_dark' : 'views_light' ) : ( $dark ? 'to_dark' : 'to_light' );
		$table  = Wing_Suite_Pro_Schema::table( 'dm_stats' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; the column name is one of four literals chosen above.
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (day, device, {$column}) VALUES (%s, %s, 1) ON DUPLICATE KEY UPDATE {$column} = {$column} + 1", $table, current_time( 'Y-m-d' ), $device ) );
		return new WP_REST_Response( null, 204 );
	}

	public function prune() {
		global $wpdb;
		$days = max( 7, (int) Wing_Suite_Pro_DM::get( 'analytics_retention', 90 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Wing_Suite_Pro_Schema::table( 'dm_stats' ), gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
	}

	/**
	 * Totals for a day range: [ views_light, views_dark, to_dark, to_light, by_device{...}, days{ day => [light, dark] } ].
	 */
	public static function totals( $from, $to ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, device, views_light, views_dark, to_dark, to_light FROM %i WHERE day BETWEEN %s AND %s ORDER BY day ASC', Wing_Suite_Pro_Schema::table( 'dm_stats' ), $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, small.
		$out  = array( 'views_light' => 0, 'views_dark' => 0, 'to_dark' => 0, 'to_light' => 0, 'by_device' => array(), 'days' => array() );
		foreach ( (array) $rows as $r ) {
			foreach ( array( 'views_light', 'views_dark', 'to_dark', 'to_light' ) as $k ) {
				$out[ $k ] += (int) $r[ $k ];
				if ( ! isset( $out['by_device'][ $r['device'] ] ) ) {
					$out['by_device'][ $r['device'] ] = array( 'views_light' => 0, 'views_dark' => 0, 'to_dark' => 0, 'to_light' => 0 );
				}
				$out['by_device'][ $r['device'] ][ $k ] += (int) $r[ $k ];
			}
			if ( ! isset( $out['days'][ $r['day'] ] ) ) {
				$out['days'][ $r['day'] ] = array( 0, 0 );
			}
			$out['days'][ $r['day'] ][0] += (int) $r['views_light'];
			$out['days'][ $r['day'] ][1] += (int) $r['views_dark'];
		}
		$views             = $out['views_light'] + $out['views_dark'];
		$out['views']      = $views;
		$out['dark_share'] = $views > 0 ? round( $out['views_dark'] / $views * 100 ) : 0;
		return $out;
	}

	/** The Welcome screen card: last 30 days. */
	public function welcome_card() {
		$to    = current_time( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d', strtotime( $to ) - 29 * DAY_IN_SECONDS );
		$prev  = self::totals( gmdate( 'Y-m-d', strtotime( $from ) - 30 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', strtotime( $from ) - DAY_IN_SECONDS ) );
		$t     = self::totals( $from, $to );
		$delta = function ( $now, $before ) {
			if ( $before <= 0 ) {
				return '';
			}
			$pct = round( ( $now - $before ) / $before * 100 );
			return '<span class="wsp-kpi__delta wsp-kpi__delta--' . ( $pct >= 0 ? 'up' : 'down' ) . '">' . ( $pct >= 0 ? '+' : '' ) . (int) $pct . '%</span>';
		};
		echo '<h2 class="ws-h2"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> ' . esc_html__( 'Dark Mode usage', 'wing-suite-pro' ) . ' <span class="ws-pill ws-pill--violet">' . esc_html__( 'Last 30 days', 'wing-suite-pro' ) . '</span></h2>';
		echo '<div class="wsp-cards"><div class="wsp-card" style="grid-column:1/-1">';
		if ( $t['views'] <= 0 ) {
			echo '<div class="wsp-empty">' . esc_html__( 'No page views counted yet. Numbers appear as soon as visitors load pages with dark mode on.', 'wing-suite-pro' ) . '</div>';
		} else {
			echo '<div class="wsp-kpis" style="grid-template-columns:repeat(4,minmax(0,1fr))">';
			echo '<div class="wsp-kpi"><span class="wsp-kpi__label">' . esc_html__( 'Page views', 'wing-suite-pro' ) . '</span><span class="wsp-kpi__value">' . esc_html( number_format_i18n( $t['views'] ) ) . $delta( $t['views'], $prev['views'] ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- delta markup built above.
			echo '<div class="wsp-kpi"><span class="wsp-kpi__label">' . esc_html__( 'Viewed in dark mode', 'wing-suite-pro' ) . '</span><span class="wsp-kpi__value">' . (int) $t['dark_share'] . '%' . $delta( $t['dark_share'], $prev['dark_share'] ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="wsp-kpi"><span class="wsp-kpi__label">' . esc_html__( 'Switched to dark', 'wing-suite-pro' ) . '</span><span class="wsp-kpi__value">' . esc_html( number_format_i18n( $t['to_dark'] ) ) . $delta( $t['to_dark'], $prev['to_dark'] ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="wsp-kpi"><span class="wsp-kpi__label">' . esc_html__( 'Switched to light', 'wing-suite-pro' ) . '</span><span class="wsp-kpi__value">' . esc_html( number_format_i18n( $t['to_light'] ) ) . $delta( $t['to_light'], $prev['to_light'] ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</div>';
			echo $this->chart( $t['days'], $from, $to ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built from integers.
			echo '<div class="wsp-legend"><span><i style="background:#7c3aed"></i>' . esc_html__( 'Dark views', 'wing-suite-pro' ) . '</span><span><i style="background:#f59e0b"></i>' . esc_html__( 'Light views', 'wing-suite-pro' ) . '</span>';
			foreach ( $t['by_device'] as $device => $d ) {
				$v = $d['views_light'] + $d['views_dark'];
				echo '<span class="wsp-muted">' . esc_html( 'mobile' === $device ? __( 'Phones', 'wing-suite-pro' ) : __( 'Desktop', 'wing-suite-pro' ) ) . ': ' . esc_html( number_format_i18n( $v ) ) . ' (' . ( $v ? (int) round( $d['views_dark'] / $v * 100 ) : 0 ) . '% ' . esc_html__( 'dark', 'wing-suite-pro' ) . ')</span>';
			}
			echo '</div>';
		}
		echo '</div></div>';
	}

	/** Two-line SVG chart of daily views, with a screen-reader table. */
	private function chart( $days, $from, $to ) {
		$w = 720;
		$h = 140;
		$pad = 24;
		$series = array();
		$cursor = strtotime( $from );
		$end    = strtotime( $to );
		$max    = 1;
		while ( $cursor <= $end ) {
			$d        = gmdate( 'Y-m-d', $cursor );
			$v        = isset( $days[ $d ] ) ? $days[ $d ] : array( 0, 0 );
			$series[] = array( $d, (int) $v[0], (int) $v[1] );
			$max      = max( $max, (int) $v[0], (int) $v[1] );
			$cursor  += DAY_IN_SECONDS;
		}
		$n   = count( $series );
		$x   = function ( $i ) use ( $n, $w, $pad ) {
			return $n > 1 ? $pad + ( $w - 2 * $pad ) * $i / ( $n - 1 ) : $w / 2;
		};
		$y   = function ( $v ) use ( $max, $h, $pad ) {
			return $h - $pad - ( $h - 2 * $pad ) * $v / $max;
		};
		$dark = $light = '';
		$rows = '';
		foreach ( $series as $i => $p ) {
			$dark  .= ( $i ? ' L' : 'M' ) . round( $x( $i ), 1 ) . ' ' . round( $y( $p[2] ), 1 );
			$light .= ( $i ? ' L' : 'M' ) . round( $x( $i ), 1 ) . ' ' . round( $y( $p[1] ), 1 );
			$rows  .= '<tr><td>' . esc_html( $p[0] ) . '</td><td>' . (int) $p[1] . '</td><td>' . (int) $p[2] . '</td></tr>';
		}
		$area = $dark . ' L' . round( $x( $n - 1 ), 1 ) . ' ' . ( $h - $pad ) . ' L' . round( $x( 0 ), 1 ) . ' ' . ( $h - $pad ) . ' Z';
		$svg  = '<svg class="wsp-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr__( 'Daily page views in dark and light mode', 'wing-suite-pro' ) . '">';
		$svg .= '<defs><linearGradient id="wspGrad" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#7c3aed" stop-opacity=".25"/><stop offset="1" stop-color="#7c3aed" stop-opacity="0"/></linearGradient></defs>';
		$svg .= '<line class="wsp-chart__grid" x1="' . $pad . '" x2="' . ( $w - $pad ) . '" y1="' . ( $h - $pad ) . '" y2="' . ( $h - $pad ) . '"/>';
		$svg .= '<path class="wsp-chart__area" d="' . $area . '"/><path class="wsp-chart__line" d="' . $dark . '"/><path class="wsp-chart__line wsp-chart__line--2" d="' . $light . '"/>';
		$svg .= '<text class="wsp-chart__axis" x="' . $pad . '" y="' . ( $h - 6 ) . '">' . esc_html( gmdate( 'M j', strtotime( $from ) ) ) . '</text><text class="wsp-chart__axis" x="' . ( $w - $pad ) . '" y="' . ( $h - 6 ) . '" text-anchor="end">' . esc_html( gmdate( 'M j', strtotime( $to ) ) ) . '</text>';
		$svg .= '<text class="wsp-chart__axis" x="' . ( $w - $pad ) . '" y="' . ( $pad - 8 ) . '" text-anchor="end">' . (int) $max . '</text>';
		$svg .= '</svg>';
		$svg .= '<table class="screen-reader-text"><thead><tr><th>' . esc_html__( 'Day', 'wing-suite-pro' ) . '</th><th>' . esc_html__( 'Light views', 'wing-suite-pro' ) . '</th><th>' . esc_html__( 'Dark views', 'wing-suite-pro' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
		return $svg;
	}

	/** Monday mail: last week against the week before. */
	public function weekly_email() {
		if ( ! Wing_Suite_Pro_DM::on( 'analytics_enabled' ) || ! Wing_Suite_Pro_DM::on( 'analytics_email' ) ) {
			return;
		}
		$to_addr = sanitize_email( (string) Wing_Suite_Pro_DM::get( 'analytics_email_to', '' ) );
		if ( ! is_email( $to_addr ) ) {
			$to_addr = get_option( 'admin_email' );
		}
		$today = current_time( 'Y-m-d' );
		$t     = self::totals( gmdate( 'Y-m-d', strtotime( $today ) - 7 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', strtotime( $today ) - DAY_IN_SECONDS ) );
		$p     = self::totals( gmdate( 'Y-m-d', strtotime( $today ) - 14 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', strtotime( $today ) - 8 * DAY_IN_SECONDS ) );
		$line  = function ( $label, $now, $before, $suffix = '' ) {
			$d = $before > 0 ? sprintf( ' (%+d%%)', round( ( $now - $before ) / $before * 100 ) ) : '';
			return sprintf( "%s: %s%s%s\n", $label, number_format_i18n( $now ), $suffix, $d );
		};
		$body  = sprintf( /* translators: %s: site name */ __( 'Dark Mode on %s, last 7 days (change against the week before):', 'wing-suite-pro' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . "\n\n";
		$body .= $line( __( 'Page views', 'wing-suite-pro' ), $t['views'], $p['views'] );
		$body .= $line( __( 'Viewed in dark mode', 'wing-suite-pro' ), $t['dark_share'], $p['dark_share'], '%' );
		$body .= $line( __( 'Switched to dark', 'wing-suite-pro' ), $t['to_dark'], $p['to_dark'] );
		$body .= $line( __( 'Switched to light', 'wing-suite-pro' ), $t['to_light'], $p['to_light'] );
		$body .= "\n" . __( 'The full 30-day picture is on the Wing Suite Welcome screen.', 'wing-suite-pro' ) . "\n" . admin_url( 'admin.php?page=wingsuite_welcome' ) . "\n";
		wp_mail( $to_addr, sprintf( /* translators: %s: site name */ __( '[%s] Dark Mode weekly report', 'wing-suite-pro' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $body );
	}
}
