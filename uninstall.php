<?php
/**
 * Uninstall: WordPress runs this file alone when the plugin is deleted.
 * Hands over to includes/uninstall.php, which removes Pro's tables, options
 * and crons only when Free's "Delete all data on uninstall" switch is on.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
require_once __DIR__ . '/includes/uninstall.php';
