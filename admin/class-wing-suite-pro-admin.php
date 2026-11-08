<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Pro admin glue: the stylesheet for Pro's admin pieces on Wing Suite screens
 * (analytics cards and screens), and the data Pro adds to Free's admin script.
 * Settings fields are Free's; nothing is declared here.
 */
class Wing_Suite_Pro_Admin {

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	public function enqueue() {
		if ( ! class_exists( 'WINGSUITE_Admin' ) || ! WINGSUITE_Admin::is_plugin_screen() ) {
			return;
		}
		Wing_Suite_Pro_Helper::style( 'wing-suite-pro-admin', 'admin/css/pro-admin.css', array( 'wing-suite' ) );
	}
}
