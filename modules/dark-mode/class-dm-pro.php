<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Dark Mode Pro: the behaviour behind the Pro settings Free declares on the
 * Dark Mode screen. One class per feature group, each hooking Free's filters:
 *
 *  - Schedule   sunset / sunrise, weekdays and date ranges (an inline resolver
 *               the before-paint script calls, so there is still no flash)
 *  - Targeting  "only on" / "except on" lists of pages, posts, terms, products
 *  - Switch     twelve more styles, custom icons, tooltip, attention effect,
 *               drag, delayed appearance, auto-hide, a different switch on phones
 *  - Images     logo for dark mode, image / video replacement, inversion
 *  - Styles     colour overrides, custom CSS (dark only), custom JS hooks,
 *               the preset builder
 *  - Login      dark mode on wp-login.php
 *  - Analytics  daily usage counters, Welcome card, weekly e-mail
 *
 * Settings are read through WINGSUITE_DM_Helper (Free's defaults apply), the
 * front-end pieces hang off Free's hooks, and everything is skipped when
 * Free's dark mode is off or the page is excluded. Pro's runtime script and
 * stylesheet load only when Free's runtime does.
 */
class Wing_Suite_Pro_DM {

	const DIR = WING_SUITE_PRO_DIR . 'modules/dark-mode/';
	const HANDLE = 'wingsuite-dm-pro';

	public function __construct() {
		require_once self::DIR . 'includes/class-dm-pro-schedule.php';
		require_once self::DIR . 'includes/class-dm-pro-targeting.php';
		require_once self::DIR . 'includes/class-dm-pro-switch.php';
		require_once self::DIR . 'includes/class-dm-pro-images.php';
		require_once self::DIR . 'includes/class-dm-pro-styles.php';
		require_once self::DIR . 'includes/class-dm-pro-login.php';
		require_once self::DIR . 'includes/class-dm-pro-analytics.php';

		new Wing_Suite_Pro_DM_Schedule();
		new Wing_Suite_Pro_DM_Targeting();
		new Wing_Suite_Pro_DM_Switch();
		new Wing_Suite_Pro_DM_Images();
		new Wing_Suite_Pro_DM_Styles();
		new Wing_Suite_Pro_DM_Login();
		new Wing_Suite_Pro_DM_Analytics();

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'wingsuite_dm_config', array( $this, 'config' ), 5, 2 );
	}

	/** Pro's runtime rides along with Free's (front end, dashboard, login). */
	public function enqueue() {
		if ( ! wp_script_is( 'wingsuite-dm', 'enqueued' ) ) {
			return;
		}
		self::enqueue_runtime();
	}

	public static function enqueue_runtime() {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		Wing_Suite_Pro_Helper::script( self::HANDLE, 'modules/dark-mode/public/js/dm-pro.js', array( 'wingsuite-dm' ), array( 'strategy' => 'defer', 'in_footer' => false ) );
		Wing_Suite_Pro_Helper::style( self::HANDLE, 'modules/dark-mode/public/css/dm-pro.css', array() );
	}

	/** Common Pro keys in the browser config; feature classes add theirs. */
	public function config( $config, $context ) {
		$config['pro'] = array( 'v' => Wing_Suite_Pro::VERSION );
		return $config;
	}

	/** A setting through Free's helper (defaults applied). */
	public static function get( $key, $fallback = null ) {
		return WINGSUITE_DM_Helper::get( $key, $fallback );
	}

	public static function on( $key ) {
		return WINGSUITE_DM_Helper::on( $key );
	}

	/** Selectors from a textarea (one per line or comma), cleaned. */
	public static function selectors( $raw ) {
		$list = preg_split( '/[\r\n,]+/', wp_strip_all_tags( (string) $raw ) );
		$out  = array();
		foreach ( (array) $list as $s ) {
			$s = trim( $s );
			if ( '' !== $s && strlen( $s ) < 300 && false === strpos( $s, '{' ) && false === strpos( $s, '}' ) ) {
				$out[] = $s;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
