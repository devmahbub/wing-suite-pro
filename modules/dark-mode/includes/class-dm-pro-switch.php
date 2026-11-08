<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * The floating switch's Pro extras and the Pro switch styles.
 *
 * Free renders the switch (one markup for every style: icons, track, thumb)
 * and lists the twelve Pro styles in its pickers; this class supplies their
 * stylesheet (dm-pro.css) and, for the floating switch, the data attributes
 * the runtime (dm-pro.js) reads: tooltip, attention effect, drag, delay and
 * auto-hide. Custom icons replace the sun / moon SVGs with <img> elements on
 * the floating switch only (menus, shortcodes and blocks keep the icons).
 * A different style or size on phones is a second switch in the same
 * wrapper, shown by a media query; the runtime keeps both in step through
 * Free's sync (every [data-wingsuite-dm-switch] reflects the state).
 */
class Wing_Suite_Pro_DM_Switch {

	public function __construct() {
		add_filter( 'wingsuite_dm_floating_attributes', array( $this, 'attributes' ) );
		add_filter( 'wingsuite_dm_floating_html', array( $this, 'floating_html' ) );
		add_filter( 'wingsuite_dm_switch_icons', array( $this, 'icons' ), 10, 3 );
		add_filter( 'wingsuite_dm_switch_html', array( $this, 'mark_pro_style' ), 10, 2 );
		add_action( 'wp_footer', array( $this, 'late_style' ), 1 );
		add_action( 'admin_footer', array( $this, 'late_style' ), 1 );
	}

	/** Pro's stylesheet wherever Free's switch stylesheet is (switches render late too). */
	public function late_style() {
		if ( wp_style_is( 'wingsuite-dm-switch', 'enqueued' ) && ! wp_style_is( Wing_Suite_Pro_DM::HANDLE, 'enqueued' ) ) {
			Wing_Suite_Pro_Helper::style( Wing_Suite_Pro_DM::HANDLE, 'modules/dark-mode/public/css/dm-pro.css', array( 'wingsuite-dm-switch' ) );
		}
	}

	public function attributes( $attributes ) {
		$g = 'Wing_Suite_Pro_DM';
		$tooltip = trim( (string) $g::get( 'floating_tooltip', '' ) );
		if ( '' !== $tooltip ) {
			$attributes['data-wsdm-tooltip'] = $tooltip;
		}
		$attention = (string) $g::get( 'floating_attention', 'none' );
		if ( in_array( $attention, array( 'pulse', 'shake', 'bounce', 'glow' ), true ) ) {
			$attributes['data-wsdm-attention'] = $attention;
		}
		if ( $g::on( 'floating_draggable' ) ) {
			$attributes['data-wsdm-drag'] = '1';
		}
		$delay = (int) $g::get( 'floating_delay', 0 );
		if ( $delay > 0 ) {
			$attributes['data-wsdm-delay'] = (string) $delay;
			$attributes['class']          .= ' wingsuite-dm-floating--pending';
		}
		$autohide = (int) $g::get( 'floating_autohide', 0 );
		if ( $autohide > 0 ) {
			$attributes['data-wsdm-autohide'] = (string) $autohide;
		}
		if ( $this->mobile_variant() ) {
			$attributes['class'] .= ' wingsuite-dm-floating--dual';
		}
		return $attributes;
	}

	/** A different style or size on phones? Returns [style, size] or null. */
	private function mobile_variant() {
		$style = (string) Wing_Suite_Pro_DM::get( 'floating_mobile_style', 'inherit' );
		$size  = (string) Wing_Suite_Pro_DM::get( 'floating_mobile_size', 'inherit' );
		$style = 'inherit' !== $style && WINGSUITE_DM_Helper::style_available( $style ) ? $style : '';
		$size  = 'inherit' !== $size && isset( WINGSUITE_DM_Helper::switch_sizes()[ $size ] ) ? $size : '';
		if ( '' === $style && '' === $size ) {
			return null;
		}
		return array(
			'' !== $style ? $style : (string) Wing_Suite_Pro_DM::get( 'floating_style', 'icon' ),
			'' !== $size ? $size : (string) Wing_Suite_Pro_DM::get( 'floating_size', 'medium' ),
		);
	}

	/** Tooltip bubble and the phone variant inside the wrapper. */
	public function floating_html( $html ) {
		$extra   = '';
		$tooltip = trim( (string) Wing_Suite_Pro_DM::get( 'floating_tooltip', '' ) );
		if ( '' !== $tooltip ) {
			$extra .= '<span class="wingsuite-dm-tooltip" role="tooltip">' . esc_html( $tooltip ) . '</span>';
		}
		$variant = $this->mobile_variant();
		if ( $variant ) {
			$extra .= WINGSUITE_DM_Public::switch_html( array(
				'style'   => $variant[0],
				'size'    => $variant[1],
				'context' => 'floating',
				'class'   => 'wingsuite-dm-switch--phone',
			) );
		}
		if ( '' === $extra ) {
			return $html;
		}
		// The wrapper is "<div ...>switch</div>\n": the extras go before the closing tag.
		$pos = strrpos( $html, '</div>' );
		return false === $pos ? $html : substr( $html, 0, $pos ) . $extra . substr( $html, $pos );
	}

	/** Custom icons on the floating switch; style-specific icons for the Pro styles. */
	public function icons( $icons, $style, $args ) {
		$context = isset( $args['context'] ) ? $args['context'] : '';
		if ( 'floating' === $context ) {
			$light = Wing_Suite_Pro_Helper::media_url( Wing_Suite_Pro_DM::get( 'floating_icon_light' ) );
			$dark  = Wing_Suite_Pro_Helper::media_url( Wing_Suite_Pro_DM::get( 'floating_icon_dark' ) );
			if ( $light ) {
				$icons['sun'] = '<img class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--sun wingsuite-dm-switch__icon--custom" src="' . esc_url( $light ) . '" alt="" aria-hidden="true" loading="lazy" decoding="async">';
			}
			if ( $dark ) {
				$icons['moon'] = '<img class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--moon wingsuite-dm-switch__icon--custom" src="' . esc_url( $dark ) . '" alt="" aria-hidden="true" loading="lazy" decoding="async">';
			}
			if ( $light || $dark ) {
				return $icons;
			}
		}
		if ( 'bulb' === $style ) {
			$icons['sun']  = '<svg class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--sun" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M9 18h6M10 21h4M12 3a6.5 6.5 0 0 0-3.9 11.7c.6.5.9 1.2.9 2V17h6v-.3c0-.8.3-1.5.9-2A6.5 6.5 0 0 0 12 3Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
			$icons['moon'] = '<svg class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--moon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M9 18h6M10 21h4M12 3a6.5 6.5 0 0 0-3.9 11.7c.6.5.9 1.2.9 2V17h6v-.3c0-.8.3-1.5.9-2A6.5 6.5 0 0 0 12 3Z" fill="currentColor" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 7v4M10 9h4" stroke="#fff" stroke-width="1.5" stroke-linecap="round" opacity=".7"/></svg>';
		} elseif ( 'cosmic' === $style ) {
			$icons['sun']  = '<svg class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--sun" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="5" fill="currentColor"/><g stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity=".8"><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></g></svg>';
			$icons['moon'] = '<svg class="wingsuite-dm-switch__icon wingsuite-dm-switch__icon--moon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M19 14.5A7.5 7.5 0 0 1 9.5 5a7.5 7.5 0 1 0 9.5 9.5Z" fill="currentColor"/><circle cx="5" cy="6" r="1" fill="currentColor"/><circle cx="19.5" cy="4.5" r=".8" fill="currentColor"/><circle cx="21" cy="10" r=".6" fill="currentColor"/></svg>';
		}
		return $icons;
	}

	/** Pro styles carry a marker class so the stylesheet can scope its rules. */
	public function mark_pro_style( $html, $args ) {
		$pro = WINGSUITE_DM_Helper::pro_switch_styles();
		if ( isset( $args['style'] ) && isset( $pro[ $args['style'] ] ) ) {
			$html = preg_replace( '/class="wingsuite-dm-switch /', 'class="wingsuite-dm-switch wingsuite-dm-switch--pro ', $html, 1 );
		}
		return $html;
	}
}
