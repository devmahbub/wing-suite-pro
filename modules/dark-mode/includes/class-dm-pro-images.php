<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Different files in dark mode: the logo, image / video replacements and
 * inverted images.
 *
 * Replacements are pairs (light file → dark file) and / or a selector. They
 * reach the browser in the config (`replace`) and a small inline script
 * (dm-pro-head.js), printed right after Free's before-paint script, swaps
 * `src`, `srcset`, `<source>` and `poster` as the elements are parsed while
 * the page is dark, so even the first paint shows the dark file. The runtime
 * (dm-pro.js) swaps back and forth on every mode change through the same
 * function (window.wingsuiteDMSwap). Any element with a `data-wsdm-dark-src`
 * attribute is swapped too; the custom logo gets that attribute here, and
 * theme authors can add it by hand.
 *
 * Inversion is plain CSS (filter: invert + hue-rotate) on the listed
 * selectors, so black line art reads white on dark without touching colours.
 */
class Wing_Suite_Pro_DM_Images {

	public function __construct() {
		add_filter( 'wingsuite_dm_config', array( $this, 'config' ), 10, 2 );
		add_action( 'wingsuite_dm_after_head_script', array( $this, 'print_swapper' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'invert_css' ), 25 );
		add_filter( 'get_custom_logo', array( $this, 'logo' ), 20 );
	}

	/** The replacement pairs: [ { light, dark, selector } ] with URLs. */
	public static function replacements() {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out  = array();
		$rows = (array) Wing_Suite_Pro_DM::get( 'image_replacements', array() );
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$dark = Wing_Suite_Pro_Helper::media_url( isset( $row['dark'] ) ? $row['dark'] : null );
			if ( '' === $dark ) {
				continue;
			}
			$light    = Wing_Suite_Pro_Helper::media_url( isset( $row['light'] ) ? $row['light'] : null );
			$selector = isset( $row['selector'] ) ? trim( wp_strip_all_tags( (string) $row['selector'] ) ) : '';
			if ( '' === $light && '' === $selector ) {
				continue;
			}
			$out[] = array( 'light' => $light, 'dark' => $dark, 'selector' => $selector );
		}
		/**
		 * Image / video replacements for dark mode.
		 *
		 * @param array $out [ [ light => url, dark => url, selector => css ] ]
		 */
		$out = apply_filters( 'wingsuite_dm_replacements', $out );
		return $out;
	}

	public function config( $config, $context ) {
		if ( 'front' !== $context ) {
			return $config;
		}
		$pairs = array_merge( self::replacements(), self::logo_pairs() );
		if ( $pairs ) {
			$config['replace'] = $pairs;
		}
		return $config;
	}

	/**
	 * The dark logo as replacement pairs. Themes print their logo in three
	 * ways, so there are three hooks: WordPress's own markup gets a data
	 * attribute (logo() below); any image that uses the Site Identity logo file
	 * is matched by its path; and the logo containers of themes with their own
	 * markup (Blocksy, Kadence, GeneratePress, Astra, block themes) are matched
	 * by selector.
	 */
	public static function logo_pairs() {
		$dark = Wing_Suite_Pro_Helper::media_url( Wing_Suite_Pro_DM::get( 'logo_dark' ) );
		if ( '' === $dark ) {
			return array();
		}
		$pairs = array();
		$light = (int) get_theme_mod( 'custom_logo' ) ? (string) wp_get_attachment_url( (int) get_theme_mod( 'custom_logo' ) ) : '';
		if ( '' !== $light ) {
			$pairs[] = array( 'light' => $light, 'dark' => $dark, 'selector' => '' );
		}
		/**
		 * Selectors of the site logo image in themes that do not use
		 * get_custom_logo(). The first image of each match gets the dark logo.
		 *
		 * @param string[] $selectors
		 */
		$selectors = (array) apply_filters( 'wingsuite_pro_dm_logo_selectors', array(
			'img.custom-logo',
			'.custom-logo-link img',
			'.site-logo-container img',
			'.site-logo img',
			'.site-branding img',
			'.ast-site-identity img',
			'.wp-block-site-logo img',
			'.header-logo img',
			'.logo img',
		) );
		$selectors = array_values( array_filter( array_map( 'trim', $selectors ) ) );
		if ( $selectors ) {
			$pairs[] = array( 'light' => '', 'dark' => $dark, 'selector' => implode( ',', $selectors ) );
		}
		return $pairs;
	}

	public function print_swapper( $config ) {
		if ( ( 'front' !== ( $config['context'] ?? '' ) ) || empty( $config['replace'] ) ) {
			return;
		}
		$script = Wing_Suite_Pro_Helper::inline_script( 'modules/dark-mode/public/js/dm-pro-head.js' );
		if ( $script ) {
			echo '<script id="wingsuite-dm-pro-head">' . $script . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the plugin's own script file.
		}
	}

	/** The dark logo rides on the custom logo as a data attribute the swapper honours. */
	public function logo( $html ) {
		$dark = Wing_Suite_Pro_Helper::media_url( Wing_Suite_Pro_DM::get( 'logo_dark' ) );
		if ( '' === $dark || false === strpos( $html, '<img' ) || false !== strpos( $html, 'data-wsdm-dark-src' ) ) {
			return $html;
		}
		return preg_replace( '/<img\b/', '<img data-wsdm-dark-src="' . esc_url( $dark ) . '"', $html, 1 );
	}

	public function invert_css() {
		if ( ! wp_script_is( 'wingsuite-dm', 'enqueued' ) ) {
			return;
		}
		$selectors = Wing_Suite_Pro_DM::selectors( Wing_Suite_Pro_DM::get( 'image_invert', '' ) );
		if ( ! $selectors ) {
			return;
		}
		$css = 'html.wingsuite-dark :is(' . implode( ',', $selectors ) . '){filter:invert(1) hue-rotate(180deg)}';
		Wing_Suite_Pro_DM::enqueue_runtime();
		wp_add_inline_style( Wing_Suite_Pro_DM::HANDLE, $css );
	}
}
