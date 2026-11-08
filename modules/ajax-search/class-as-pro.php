<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * AJAX Search Pro: the behaviour behind the Pro settings Free declares on the
 * search forms and the module's Settings tab.
 *
 *  - Text       tokeniser, light English stemmer, stop words, synonyms
 *  - Index      the search index table and its vocabulary, kept up to date on
 *               save, rebuilt in the background; typo tolerance, autocomplete
 *  - Engine     hooks into Free's engine: expanded terms, the index path, the
 *               extended SQL path (any-word, exact phrase, custom fields,
 *               attributes, variations, brands, GTIN, excluded terms, boosts,
 *               quick filters), users as results, image source, add to cart
 *  - Front      filter tabs and badge colours in the markup, Pro's script and
 *               stylesheet, the suggest / complete / click REST routes
 *  - Analytics  searches and clicks per day, form and term; the Search
 *               Analytics screen with CSV export; trending searches
 *
 * Settings are read through WINGSUITE_AS_Helper (form_setting(), get()),
 * so Free's defaults apply and nothing here depends on a saved row.
 */
class Wing_Suite_Pro_AS {

	const DIR    = WING_SUITE_PRO_DIR . 'modules/ajax-search/';
	const HANDLE = 'wingsuite-as-pro';
	const ROUTE  = 'wing-suite/v1';

	public function __construct() {
		require_once self::DIR . 'includes/class-as-pro-text.php';
		require_once self::DIR . 'includes/class-as-pro-index.php';
		require_once self::DIR . 'includes/class-as-pro-engine.php';
		require_once self::DIR . 'includes/class-as-pro-front.php';
		require_once self::DIR . 'includes/class-as-pro-analytics.php';

		new Wing_Suite_Pro_AS_Index();
		new Wing_Suite_Pro_AS_Engine();
		new Wing_Suite_Pro_AS_Front();
		new Wing_Suite_Pro_AS_Analytics();

		if ( is_admin() ) {
			require_once self::DIR . 'admin/class-as-pro-admin.php';
			new Wing_Suite_Pro_AS_Admin();
		}
	}

	/** A form setting through Free's helper. */
	public static function setting( $form, $key ) {
		return WINGSUITE_AS_Helper::form_setting( $form, $key );
	}

	public static function on( $form, $key ) {
		return WINGSUITE_AS_Helper::form_on( $form, $key );
	}

	public static function woo() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
	}
}
