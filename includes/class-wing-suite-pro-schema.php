<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Pro's tables, created on activation and checked on every load against a
 * version option (in-place updates never fire the activation hook). The
 * version is recorded only once every table is verified, so a failed CREATE
 * is retried on the next load. Free never touches these tables.
 *
 *  - {prefix}wingsuite_dm_stats: Dark Mode usage, one row per day and device
 *    class with four counters. No visitor data at all (see the Analytics class).
 *  - {prefix}wingsuite_search_log: AJAX Search analytics, one row per day,
 *    form and term with searches / no-result searches / clicks.
 *  - {prefix}wingsuite_search_clicks: clicks per result (day, form, post).
 *  - {prefix}wingsuite_search_vocab: distinct indexed words with frequencies
 *    ("did you mean", autocomplete).
 *  - {prefix}wingsuite_search_index: the search index (one row per post:
 *    one tokenised column per source the forms can switch on or off, language).
 */
class Wing_Suite_Pro_Schema {

	const DB_VERSION = 3;

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'wingsuite_' . $name;
	}

	public static function maybe_install() {
		if ( (int) get_option( Wing_Suite_Pro::DB_OPTION, 0 ) >= self::DB_VERSION ) {
			return;
		}
		self::install();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		dbDelta( 'CREATE TABLE ' . self::table( 'dm_stats' ) . " (
			day date NOT NULL,
			device varchar(10) NOT NULL DEFAULT 'desktop',
			views_light int unsigned NOT NULL DEFAULT 0,
			views_dark int unsigned NOT NULL DEFAULT 0,
			to_dark int unsigned NOT NULL DEFAULT 0,
			to_light int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day, device)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'search_log' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			day date NOT NULL,
			form_id bigint unsigned NOT NULL DEFAULT 0,
			term varchar(100) NOT NULL DEFAULT '',
			term_hash char(32) NOT NULL,
			searches int unsigned NOT NULL DEFAULT 0,
			no_results int unsigned NOT NULL DEFAULT 0,
			clicks int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY day_form_term (day, form_id, term_hash),
			KEY day (day)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'search_clicks' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			day date NOT NULL,
			form_id bigint unsigned NOT NULL DEFAULT 0,
			post_id bigint unsigned NOT NULL DEFAULT 0,
			clicks int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY day_form_post (day, form_id, post_id),
			KEY day (day)
		) $charset;" );

		// Version 3 gave the index one column per source (see the index class). It
		// is a cache of the posts: the old table is dropped and rebuilt, not altered.
		if ( (int) get_option( Wing_Suite_Pro::DB_OPTION, 0 ) < 3 ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( 'search_index' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		}
		dbDelta( 'CREATE TABLE ' . self::table( 'search_index' ) . " (
			post_id bigint unsigned NOT NULL,
			post_type varchar(20) NOT NULL DEFAULT '',
			lang varchar(10) NOT NULL DEFAULT '',
			title text NOT NULL,
			excerpt text NOT NULL,
			content longtext NOT NULL,
			fields text NOT NULL,
			terms text NOT NULL,
			attrs text NOT NULL,
			brands text NOT NULL,
			variations text NOT NULL,
			skus text NOT NULL,
			codes text NOT NULL,
			indexed_at datetime NOT NULL,
			PRIMARY KEY  (post_id),
			KEY post_type (post_type),
			KEY lang (lang)
		) $charset;" );

		// Vocabulary of the indexed text: one row per distinct word with its
		// frequency, for "did you mean" and autocomplete (prefix and sound lookups).
		dbDelta( 'CREATE TABLE ' . self::table( 'search_vocab' ) . " (
			word varchar(64) NOT NULL,
			freq int unsigned NOT NULL DEFAULT 0,
			sound varchar(10) NOT NULL DEFAULT '',
			PRIMARY KEY  (word),
			KEY sound (sound),
			KEY freq (freq)
		) $charset;" );

		if ( self::verify() ) {
			update_option( Wing_Suite_Pro::DB_OPTION, self::DB_VERSION, false );
		}
	}

	/** The tables Pro owns. */
	public static function tables() {
		return array( 'dm_stats', 'search_log', 'search_clicks', 'search_index', 'search_vocab' );
	}

	/** Every table there? */
	public static function verify() {
		global $wpdb;
		foreach ( self::tables() as $name ) {
			$table = self::table( $name );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return false;
			}
		}
		return true;
	}

	/** Drops every Pro table (uninstall only). */
	public static function drop() {
		global $wpdb;
		foreach ( self::tables() as $name ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables.
		}
		delete_option( Wing_Suite_Pro::DB_OPTION );
	}
}
