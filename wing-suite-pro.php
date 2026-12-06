<?php
/**
 * Plugin Name:          Wing Suite Pro
 * Plugin URI:           https://wingdevs.com/wing-suite
 * Description:          Pro extension for Wing Suite: sunset schedules, targeting, image replacement, premium switches and analytics for Dark Mode; a search index with synonyms and typo tolerance, custom fields, product attributes, filters, layouts and analytics for AJAX Search.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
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

/*
 * Licensing and updates come from wingdevs.com (Easy Digital Downloads +
 * Software Licensing), see includes/class-wing-suite-pro-license.php. The
 * store URL can be pointed at a staging copy with the WINGSUITE_PRO_STORE_URL
 * constant in wp-config.php; everything else about the licence is in that class.
 */
if ( ! defined( 'WINGSUITE_PRO_STORE_URL' ) ) {
	define( 'WINGSUITE_PRO_STORE_URL', 'https://wingdevs.com' );
}
define( 'WING_SUITE_PRO_DIR', plugin_dir_path( __FILE__ ) );
define( 'WING_SUITE_PRO_URL', plugin_dir_url( __FILE__ ) );

/*
 * Activation never fails. Without the free plugin (or with one too old) Pro
 * activates and waits: a persistent admin notice says it is not working yet
 * and offers the one click that fixes it (install, activate or update Wing
 * Suite). That is kinder than WordPress's dependency screen, which stops the
 * activation with an error and no way forward, and it is why this plugin
 * declares no "Requires Plugins" header: the header would also block bulk
 * and command-line activation in the wrong order. Deactivating Wing Suite
 * while Pro is active is safe for the same reason: Pro pauses and says so.
 */
register_activation_hook( __FILE__, 'wing_suite_pro_activate' );
function wing_suite_pro_activate() {
	if ( defined( 'WINGSUITE_VER' ) && Wing_Suite_Pro::free_is_compatible() ) {
		Wing_Suite_Pro::activate();
	}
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
 * Wing Suite missing or inactive: Pro is paused. A persistent notice on every
 * admin screen (for users who can fix it) with WordPress's own nonce-protected
 * install / activate links; the Plugins row repeats it.
 */
function wing_suite_pro_free_action() {
	$plugin = 'wing-suite/wing-suite.php';
	if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
		return array(
			'url'   => wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin ) ), 'activate-plugin_' . $plugin ),
			'label' => __( 'Activate Wing Suite', 'wing-suite-pro' ),
			'cap'   => 'activate_plugins',
		);
	}
	return array(
		'url'   => wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=wing-suite' ), 'install-plugin_wing-suite' ),
		'label' => __( 'Install Wing Suite', 'wing-suite-pro' ),
		'cap'   => 'install_plugins',
	);
}

function wing_suite_pro_missing_free_notice() {
	if ( defined( 'WINGSUITE_VER' ) ) {
		return;
	}
	$action = wing_suite_pro_free_action();
	if ( ! current_user_can( $action['cap'] ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Wing Suite Pro is not working yet.', 'wing-suite-pro' ) . '</strong> ' . esc_html__( 'It needs the free Wing Suite plugin, which provides the modules and settings screens it extends.', 'wing-suite-pro' ) . ' <a class="button button-primary" style="margin-left:6px" href="' . esc_url( $action['url'] ) . '">' . esc_html( $action['label'] ) . '</a></p></div>';
}
add_action( 'admin_notices', 'wing_suite_pro_missing_free_notice' );
add_action( 'network_admin_notices', 'wing_suite_pro_missing_free_notice' );

/** The same message in Pro's row of the Plugins screen, and a hint in Wing Suite's row. */
function wing_suite_pro_row_meta( $meta, $file ) {
	if ( plugin_basename( WING_SUITE_PRO_FILE ) === $file && ! defined( 'WINGSUITE_VER' ) ) {
		$action = wing_suite_pro_free_action();
		$meta[] = '<strong>' . esc_html__( 'Paused: needs Wing Suite.', 'wing-suite-pro' ) . '</strong>' . ( current_user_can( $action['cap'] ) ? ' <a href="' . esc_url( $action['url'] ) . '">' . esc_html( $action['label'] ) . '</a>' : '' );
	} elseif ( 'wing-suite/wing-suite.php' === $file && defined( 'WINGSUITE_VER' ) ) {
		$meta[] = esc_html__( 'Required by Wing Suite Pro', 'wing-suite-pro' );
	}
	return $meta;
}
add_filter( 'plugin_row_meta', 'wing_suite_pro_row_meta', 10, 2 );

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
