<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Wing Suite Pro: the plugin class.
 *
 * Free declares, Pro does. Every Pro setting lives in Free's option pages
 * (locked there while this plugin is inactive); this plugin reads them through
 * Free's helpers and supplies the behaviour: renderers, scripts, stylesheets,
 * REST routes, tables, crons. Deactivating Pro leaves every setting in place
 * and every Pro feature simply stops. Free detects Pro by this class's name
 * only, so the class must keep it.
 *
 * Each module of Free has a counterpart folder here (modules/dark-mode,
 * modules/ajax-search) that loads only when Free's module is active: a module
 * switched off in Free costs nothing here either.
 */
final class Wing_Suite_Pro {

	const VERSION = '1.0.0';

	/**
	 * The oldest Wing Suite this build runs with. The hook points this plugin
	 * uses (schedule resolver, switch filters, search SQL parts, the JS
	 * extension API) shipped with that version; an older Free gets a notice
	 * and no Pro behaviour rather than half of it.
	 */
	const MIN_FREE_VERSION = '1.2.0';

	/** Option that records the schema version of Pro's tables. */
	const DB_OPTION = 'wingsuite_pro_db_version';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function free_version() {
		return defined( 'WINGSUITE_VER' ) ? (string) WINGSUITE_VER : '';
	}

	public static function free_is_compatible() {
		$version = self::free_version();
		return '' !== $version && version_compare( $version, self::MIN_FREE_VERSION, '>=' );
	}

	public static function outdated_free_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( sprintf(
			/* translators: 1: required Wing Suite version, 2: installed version */
			__( 'Wing Suite Pro needs Wing Suite %1$s or newer (version %2$s is installed). Update Wing Suite; Pro features are paused until then.', 'wing-suite-pro' ),
			self::MIN_FREE_VERSION,
			self::free_version() ? self::free_version() : '?'
		) ) . ( current_user_can( 'update_plugins' ) ? ' <a class="button" style="margin-left:6px" href="' . esc_url( self_admin_url( 'plugins.php?s=wing+suite' ) ) . '">' . esc_html__( 'Go to Plugins', 'wing-suite-pro' ) . '</a>' : '' ) . '</p></div>';
	}

	/** Activation: tables now, so the first page view does not pay for them. */
	public static function activate() {
		require_once WING_SUITE_PRO_DIR . 'includes/class-wing-suite-pro-schema.php';
		Wing_Suite_Pro_Schema::install();
	}

	/** Deactivation: crons go, tables and data stay (uninstall removes them, when asked). */
	public static function deactivate() {
		foreach ( array( 'wingsuite_pro_dm_prune', 'wingsuite_pro_dm_weekly', 'wingsuite_pro_search_prune', 'wingsuite_pro_search_index' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	public function run() {
		if ( ! self::free_is_compatible() ) {
			add_action( 'admin_notices', array( __CLASS__, 'outdated_free_notice' ) );
			return;
		}

		require_once WING_SUITE_PRO_DIR . 'includes/class-wing-suite-pro-schema.php';
		require_once WING_SUITE_PRO_DIR . 'includes/class-wing-suite-pro-helper.php';
		Wing_Suite_Pro_Schema::maybe_install();

		// The licence and the updater: before the admin split, because the
		// update check also runs on WP-Cron, which is not an admin request.
		require_once WING_SUITE_PRO_DIR . 'includes/class-wing-suite-pro-license.php';
		new Wing_Suite_Pro_License();

		if ( class_exists( 'WINGSUITE_Modules' ) ) {
			if ( WINGSUITE_Modules::is_active( 'dark-mode' ) ) {
				require_once WING_SUITE_PRO_DIR . 'modules/dark-mode/class-dm-pro.php';
				new Wing_Suite_Pro_DM();
			}
			if ( WINGSUITE_Modules::is_active( 'ajax-search' ) ) {
				require_once WING_SUITE_PRO_DIR . 'modules/ajax-search/class-as-pro.php';
				new Wing_Suite_Pro_AS();
			}
		}

		if ( is_admin() ) {
			require_once WING_SUITE_PRO_DIR . 'admin/class-wing-suite-pro-admin.php';
			new Wing_Suite_Pro_Admin();
		}
	}
}
