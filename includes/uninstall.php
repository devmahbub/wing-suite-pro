<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
/**
 * Removes everything Pro owns, when asked: the four tables, every
 * wingsuite_pro_* option and transient, the crons. The switch is Free's
 * (Wing Suite > Modules > Advanced > Delete all data on uninstall); without it
 * a reinstall finds its analytics and index intact.
 */
function wing_suite_pro_uninstall_run() {
	global $wpdb;
	$modules = get_option( 'wingsuite_modules' );
	if ( ! is_array( $modules ) || empty( $modules['delete_data'] ) || ! in_array( $modules['delete_data'], array( 1, '1', true, 'true' ), true ) ) {
		return;
	}
	foreach ( array( 'dm_stats', 'search_log', 'search_clicks', 'search_index', 'search_vocab' ) as $name ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wingsuite_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables.
	}
	$options = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, 'wingsuite\_pro\_%', '\_transient\_wsp\_%', '\_transient\_timeout\_wsp\_%' ) );
	foreach ( (array) $options as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'wingsuite_pro_dm_prune', 'wingsuite_pro_dm_weekly', 'wingsuite_pro_search_prune', 'wingsuite_pro_search_index' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
}
wing_suite_pro_uninstall_run();
