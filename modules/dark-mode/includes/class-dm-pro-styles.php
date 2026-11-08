<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Colour overrides, custom CSS and JavaScript, the preset builder.
 *
 * - Overrides become one rule per row, gated by html.wingsuite-dark and
 *   marked !important so they win over the dynamic engine's generated rules
 *   and over palette variables alike.
 * - Custom CSS is printed in the head inside a <style media="not all"> whose
 *   media attribute is flipped to "all" while the page is dark: the inline
 *   flip after Free's before-paint script means no flash, and the runtime
 *   flips it on every change. The author writes plain selectors.
 * - Custom JS is printed as two functions on window.wingsuiteDMHooks (never
 *   evaluated from data); the runtime calls them around every change with
 *   (dark, mode, source), and `after` once on load.
 * - Custom presets (name + the 16 colours) join Free's presets through its
 *   wingsuite_dm_presets filter, so they appear in the Preset picker and work
 *   in preset colour mode like the bundled ones.
 */
class Wing_Suite_Pro_DM_Styles {

	public function __construct() {
		add_filter( 'wingsuite_dm_presets', array( $this, 'presets' ) );
		add_action( 'wingsuite_dm_after_head_script', array( $this, 'print_head' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'overrides_css' ), 25 );
		add_filter( 'wingsuite_dm_config', array( $this, 'config' ), 10, 2 );
	}

	public function presets( $presets ) {
		$rows = (array) Wing_Suite_Pro_DM::get( 'custom_presets', array() );
		$keys = array();
		foreach ( WINGSUITE_DM_Helper::color_groups() as $group => $def ) {
			foreach ( $def['colors'] as $key => $label ) {
				$keys[ $key ] = $group;
			}
		}
		$base = isset( $presets['deep_nebula']['colors'] ) ? $presets['deep_nebula']['colors'] : ( reset( $presets ) ? reset( $presets )['colors'] : array() );
		$n    = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$n++;
			$name   = isset( $row['name'] ) && '' !== trim( (string) $row['name'] ) ? sanitize_text_field( $row['name'] ) : sprintf( /* translators: %d: number */ __( 'My preset %d', 'wing-suite-pro' ), $n );
			$colors = $base;
			foreach ( $keys as $key => $group ) {
				if ( ! empty( $row[ $group ][ $key ] ) ) {
					$colors[ $key ] = sanitize_text_field( $row[ $group ][ $key ] );
				}
			}
			$presets[ 'custom_' . $n ] = array( 'name' => $name, 'colors' => $colors, 'custom' => true );
		}
		return $presets;
	}

	public function config( $config, $context ) {
		if ( 'front' !== $context ) {
			return $config;
		}
		$config['customCss'] = '' !== trim( (string) Wing_Suite_Pro_DM::get( 'custom_css', '' ) );
		return $config;
	}

	/** Custom CSS and the JS hooks, printed once the mode is decided. */
	public function print_head( $config ) {
		if ( 'front' !== ( $config['context'] ?? '' ) ) {
			return;
		}
		$css = trim( (string) Wing_Suite_Pro_DM::get( 'custom_css', '' ) );
		if ( '' !== $css ) {
			$css = str_ireplace( '</style', '<\/style', wp_specialchars_decode( $css, ENT_QUOTES ) );
			echo '<style id="wingsuite-dm-custom-css" media="not all">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS written by an administrator with unfiltered_html.
			echo '<script>(function(){var s=document.getElementById("wingsuite-dm-custom-css");if(s&&document.documentElement.classList.contains("wingsuite-dark")){s.media="all";}})();</script>' . "\n";
		}
		$before = trim( (string) Wing_Suite_Pro_DM::get( 'custom_js_before', '' ) );
		$after  = trim( (string) Wing_Suite_Pro_DM::get( 'custom_js_after', '' ) );
		if ( '' !== $before || '' !== $after ) {
			$before = str_ireplace( '</script', '<\/script', wp_specialchars_decode( $before, ENT_QUOTES ) );
			$after  = str_ireplace( '</script', '<\/script', wp_specialchars_decode( $after, ENT_QUOTES ) );
			echo '<script id="wingsuite-dm-custom-js">window.wingsuiteDMHooks={before:function(dark,mode,source){' . $before . "\n},after:function(dark,mode,source){" . $after . "\n}};</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JavaScript written by an administrator with unfiltered_html.
		}
	}

	public function overrides_css() {
		if ( ! wp_script_is( 'wingsuite-dm', 'enqueued' ) ) {
			return;
		}
		$rows = (array) Wing_Suite_Pro_DM::get( 'color_overrides', array() );
		$css  = '';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['selector'] ) ) {
				continue;
			}
			$selector = trim( wp_strip_all_tags( (string) $row['selector'] ) );
			if ( '' === $selector || false !== strpos( $selector, '{' ) || false !== strpos( $selector, '}' ) ) {
				continue;
			}
			$decl = '';
			foreach ( array( 'bg' => 'background-color', 'text' => 'color', 'border' => 'border-color' ) as $key => $prop ) {
				$value = isset( $row[ $key ] ) ? self::color( $row[ $key ] ) : '';
				if ( '' !== $value ) {
					$decl .= $prop . ':' . $value . '!important;';
				}
			}
			if ( '' !== $decl ) {
				$parts = array_map( 'trim', explode( ',', $selector ) );
				$css  .= 'html.wingsuite-dark :is(' . implode( ',', $parts ) . '){' . $decl . '}';
			}
		}
		if ( '' === $css ) {
			return;
		}
		Wing_Suite_Pro_DM::enqueue_runtime();
		wp_add_inline_style( Wing_Suite_Pro_DM::HANDLE, $css );
	}

	private static function color( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%\/]+\)|hsla?\([\d\s.,%\/deg]+\)|[a-z]{3,20}|transparent)$/i', $value ) ? $value : '';
	}
}
