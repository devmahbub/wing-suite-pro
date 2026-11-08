<?php
/**
 * Plugin Name:          Wing Suite Pro
 * Plugin URI:           https://wingdevs.com/wing-suite
 * Description:          Pro extension for Wing Suite: sunset schedules, targeting, image replacement, premium switches and analytics for Dark Mode; a search index with synonyms and typo tolerance, custom fields, product attributes, filters, layouts and analytics for AJAX Search.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     wing-suite
 * Author:               WingDevs
 * Author URI:           https://wingdevs.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wing-suite-pro
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.2
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

// The free plugin detects Pro by checking for the Wing_Suite_Pro class, so
// this require stays at file scope: the class exists before `plugins_loaded`
// fires and anything asks. The activation check below needs it too.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-wing-suite-pro.php';

define( 'WING_SUITE_PRO_FILE', __FILE__ );
define( 'WING_SUITE_PRO_DIR', plugin_dir_path( __FILE__ ) );
define( 'WING_SUITE_PRO_URL', plugin_dir_url( __FILE__ ) );

/*
 * Activation needs the free plugin, active and recent enough. Since WordPress
 * 6.5 the `Requires Plugins` header makes WordPress refuse activation without
 * it; this check covers the version and older WordPress. Free is loaded by now
 * when it is active (single-site or network-wide), so its constant is the test.
 */
register_activation_hook( __FILE__, 'wing_suite_pro_activation_check' );
function wing_suite_pro_activation_check() {
	if ( ! defined( 'WINGSUITE_VER' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die( esc_html__( 'Wing Suite Pro needs the free Wing Suite plugin. Install and activate Wing Suite first, then activate Wing Suite Pro.', 'wing-suite-pro' ) );
	}
	if ( ! Wing_Suite_Pro::free_is_compatible() ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die( esc_html( sprintf(
			/* translators: 1: required Wing Suite version, 2: installed version */
			__( 'Wing Suite Pro needs Wing Suite %1$s or newer; version %2$s is installed. Update Wing Suite first.', 'wing-suite-pro' ),
			Wing_Suite_Pro::MIN_FREE_VERSION,
			Wing_Suite_Pro::free_version()
		) ) );
	}
	Wing_Suite_Pro::activate();
}

register_deactivation_hook( __FILE__, array( 'Wing_Suite_Pro', 'deactivate' ) );

/**
 * WooCommerce feature compatibility (custom order tables, cart and checkout
 * blocks): Pro reads products only through the WooCommerce API.
 */
function wing_suite_pro_declare_woocommerce() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'wing_suite_pro_declare_woocommerce' );

/**
 * Free missing at runtime (deleted, or deactivated while Pro stayed on): an
 * admin notice with WordPress's own install / activate screens.
 */
function wing_suite_pro_missing_free_notice() {
	if ( defined( 'WINGSUITE_VER' ) || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$plugin = 'wing-suite/wing-suite.php';
	if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
		$url   = wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . $plugin ), 'activate-plugin_' . $plugin );
		$label = __( 'Activate Wing Suite', 'wing-suite-pro' );
	} else {
		$url   = wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=wing-suite' ), 'install-plugin_wing-suite' );
		$label = __( 'Install Wing Suite', 'wing-suite-pro' );
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Wing Suite Pro is waiting for the free Wing Suite plugin, which provides the settings screens and the modules it extends.', 'wing-suite-pro' ) . ' <a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p></div>';
}
add_action( 'admin_notices', 'wing_suite_pro_missing_free_notice' );

/**
 * Free runs on plugins_loaded at 10 and loads the active modules there; Pro
 * starts at 20 so every Free class and module it extends exists.
 */
function wing_suite_pro_run() {
	if ( ! defined( 'WINGSUITE_VER' ) ) {
		return;
	}
	Wing_Suite_Pro::instance()->run();
}
add_action( 'plugins_loaded', 'wing_suite_pro_run', 20 );
