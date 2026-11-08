<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Search analytics: what people search for, what finds nothing, what they
 * click.
 *
 * Privacy contract: rows are per day, form and term (searches, no-result
 * searches, clicks) and per day, form and clicked post. No visitor
 * identifier, address, user agent or page is stored; a term is stored as
 * typed, trimmed to 100 characters. Terms are lower-cased and hashed for the
 * unique key. Rows older than the retention window go daily.
 *
 * Also the source of "trending" suggestions (the most searched terms of
 * the last 30 days that found something); without analytics the trending
 * list falls back to Free's popular-terms counters.
 */
class Wing_Suite_Pro_AS_Analytics {

	const CRON_PRUNE = 'wingsuite_pro_search_prune';

	public function __construct() {
		add_action( self::CRON_PRUNE, array( __CLASS__, 'prune' ) );
		if ( ! WINGSUITE_AS_Helper::on( 'analytics_enabled' ) ) {
			return;
		}
		add_action( 'wingsuite_search_performed', array( __CLASS__, 'log' ), 10, 4 );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_PRUNE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PRUNE );
		}
	}

	public static function log( $query, $result, $form, $args ) {
		global $wpdb;
		// A corrected typo is logged as the term that found the results, so
		// trending lists show "shirt", not "shrit".
		$term = ! empty( $result['suggestion'] ) ? (string) $result['suggestion'] : (string) $query;
		$term = mb_substr( trim( $term ), 0, 100 );
		if ( '' === $term ) {
			return;
		}
		$none = empty( $result['total'] ) ? 1 : 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Wing_Suite_Pro_Schema::table( 'search_log' ) . ' (day, form_id, term, term_hash, searches, no_results, clicks) VALUES (%s, %d, %s, %s, 1, %d, 0) ON DUPLICATE KEY UPDATE searches = searches + 1, no_results = no_results + %d', current_time( 'Y-m-d' ), (int) $form['__group_id'], $term, md5( mb_strtolower( $term, 'UTF-8' ) ), $none, $none ) );
	}

	public static function click( $form_id, $query, $post_id ) {
		global $wpdb;
		$term = mb_substr( trim( (string) $query ), 0, 100 );
		$day  = current_time( 'Y-m-d' );
		if ( '' !== $term ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Wing_Suite_Pro_Schema::table( 'search_log' ) . ' (day, form_id, term, term_hash, searches, no_results, clicks) VALUES (%s, %d, %s, %s, 0, 0, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1', $day, (int) $form_id, $term, md5( mb_strtolower( $term, 'UTF-8' ) ) ) );
		}
		if ( $post_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Wing_Suite_Pro_Schema::table( 'search_clicks' ) . ' (day, form_id, post_id, clicks) VALUES (%s, %d, %d, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1', $day, (int) $form_id, (int) $post_id ) );
		}
	}

	public static function prune() {
		global $wpdb;
		$days  = max( 7, (int) WINGSUITE_AS_Helper::get( 'analytics_retention', 90 ) );
		$limit = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		foreach ( array( 'search_log', 'search_clicks' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Wing_Suite_Pro_Schema::table( $t ), $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		}
	}

	/** Trending terms for a form (0 = every form): the most searched that found results, last 30 days. */
	public static function trending( $form_id, $count ) {
		global $wpdb;
		$out = array();
		if ( WINGSUITE_AS_Helper::on( 'analytics_enabled' ) ) {
			$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
			$sql  = 'SELECT term, SUM(searches) s, SUM(no_results) n FROM ' . Wing_Suite_Pro_Schema::table( 'search_log' ) . ' WHERE day >= %s' . ( $form_id > 0 ? ' AND form_id = %d' : '' ) . ' GROUP BY term_hash, term HAVING s > n ORDER BY s DESC LIMIT %d';
			$bind = $form_id > 0 ? array( $from, (int) $form_id, (int) $count ) : array( $from, (int) $count );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
			$out = (array) $wpdb->get_col( $wpdb->prepare( $sql, $bind ) );
		}
		if ( ! $out ) {
			$stats = WINGSUITE_AS_Helper::stats();
			$out   = array_slice( array_keys( (array) $stats['terms'] ), 0, (int) $count );
		}
		return array_values( array_map( 'strval', $out ) );
	}

	/* ---------------------------------------------------------------- reports */

	/** Totals, series and tables for a day range and an optional form. */
	public static function report( $from, $to, $form_id = 0 ) {
		global $wpdb;
		$log    = Wing_Suite_Pro_Schema::table( 'search_log' );
		$clicks = Wing_Suite_Pro_Schema::table( 'search_clicks' );
		$where  = 'day BETWEEN %s AND %s' . ( $form_id > 0 ? ' AND form_id = %d' : '' );
		$bind   = $form_id > 0 ? array( $from, $to, (int) $form_id ) : array( $from, $to );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own tables, placeholders bound.
		$totals = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(searches),0) searches, COALESCE(SUM(no_results),0) no_results, COALESCE(SUM(clicks),0) clicks, COUNT(DISTINCT term_hash) terms FROM {$log} WHERE {$where}", $bind ), ARRAY_A );
		$days   = $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(searches) searches, SUM(no_results) no_results, SUM(clicks) clicks FROM {$log} WHERE {$where} GROUP BY day ORDER BY day ASC", $bind ), ARRAY_A );
		$top    = $wpdb->get_results( $wpdb->prepare( "SELECT term, SUM(searches) searches, SUM(no_results) no_results, SUM(clicks) clicks FROM {$log} WHERE {$where} GROUP BY term_hash, term ORDER BY searches DESC LIMIT 25", $bind ), ARRAY_A );
		$none   = $wpdb->get_results( $wpdb->prepare( "SELECT term, SUM(no_results) no_results FROM {$log} WHERE {$where} AND no_results > 0 GROUP BY term_hash, term ORDER BY no_results DESC LIMIT 25", $bind ), ARRAY_A );
		$posts  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, SUM(clicks) clicks FROM {$clicks} WHERE {$where} GROUP BY post_id ORDER BY clicks DESC LIMIT 25", $bind ), ARRAY_A );
		// phpcs:enable
		$by_day = array();
		foreach ( (array) $days as $d ) {
			$by_day[ $d['day'] ] = array( (int) $d['searches'], (int) $d['no_results'], (int) $d['clicks'] );
		}
		return array(
			'searches'   => (int) $totals['searches'],
			'no_results' => (int) $totals['no_results'],
			'clicks'     => (int) $totals['clicks'],
			'terms'      => (int) $totals['terms'],
			'days'       => $by_day,
			'top'        => (array) $top,
			'none'       => (array) $none,
			'posts'      => (array) $posts,
		);
	}

	/** Every log row of a range as CSV lines (for the export). */
	public static function csv_rows( $from, $to, $form_id = 0 ) {
		global $wpdb;
		$where = 'day BETWEEN %s AND %s' . ( $form_id > 0 ? ' AND form_id = %d' : '' );
		$bind  = $form_id > 0 ? array( $from, $to, (int) $form_id ) : array( $from, $to );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, form_id, term, searches, no_results, clicks FROM ' . Wing_Suite_Pro_Schema::table( 'search_log' ) . " WHERE {$where} ORDER BY day ASC, searches DESC", $bind ), ARRAY_A );
	}
}
