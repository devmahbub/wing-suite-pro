<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Small shared helpers: asset enqueueing with file-time versions (a `.min`
 * sibling is served when a release build produced one and SCRIPT_DEBUG is
 * off), inline script files, the device class and a visitor-free rate limit.
 */
class Wing_Suite_Pro_Helper {

	/** The URL of an asset, `.min` when available and wanted. */
	public static function asset( $rel ) {
		$debug = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
		if ( ! $debug && preg_match( '/\.(js|css)$/', $rel ) ) {
			$min = preg_replace( '/\.(js|css)$/', '.min.$1', $rel );
			if ( file_exists( WING_SUITE_PRO_DIR . $min ) ) {
				$rel = $min;
			}
		}
		return WING_SUITE_PRO_URL . $rel;
	}

	public static function version( $rel ) {
		$file = WING_SUITE_PRO_DIR . $rel;
		return Wing_Suite_Pro::VERSION . '.' . ( file_exists( $file ) ? (int) filemtime( $file ) : 0 );
	}

	public static function style( $handle, $rel, $deps = array() ) {
		wp_enqueue_style( $handle, self::asset( $rel ), $deps, self::version( $rel ) );
	}

	public static function script( $handle, $rel, $deps = array(), $args = array( 'strategy' => 'defer', 'in_footer' => true ) ) {
		wp_enqueue_script( $handle, self::asset( $rel ), $deps, self::version( $rel ), $args );
	}

	/**
	 * A script file's source for inline printing, header comment removed.
	 */
	public static function inline_script( $rel ) {
		static $cache = array();
		if ( ! isset( $cache[ $rel ] ) ) {
			$file = WING_SUITE_PRO_DIR . $rel;
			$min  = preg_replace( '/\.js$/', '.min.js', $file );
			if ( ( ! defined( 'SCRIPT_DEBUG' ) || ! SCRIPT_DEBUG ) && file_exists( $min ) ) {
				$file = $min;
			}
			$src = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$src = trim( (string) preg_replace( '#^\s*/\*.*?\*/\s*#s', '', $src ) );
			$cache[ $rel ] = trim( (string) preg_replace( '#^\s*/\*\*.*?\*/\s*#s', '', $src ) );
		}
		return $cache[ $rel ];
	}

	/** 'mobile' or 'desktop' from a value the browser sent; never from the UA string server-side. */
	public static function device( $value ) {
		return 'mobile' === $value ? 'mobile' : 'desktop';
	}

	/**
	 * Sliding one-minute budget per client for the public POST routes. The key
	 * hashes the address with a rotating salt and is never stored with the data.
	 */
	public static function allowed( $bucket, $limit = 60 ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'wsp_rl_' . md5( $bucket . '|' . $ip . '|' . gmdate( 'Y-m-d' ) . '|' . wp_salt( 'nonce' ) . '|' . gmdate( 'Hi' ) );
		$n   = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, 90 );
		return true;
	}

	/** An attachment URL from a Wingcore media field value (array with url/id) or a URL string. */
	public static function media_url( $value ) {
		if ( is_array( $value ) ) {
			if ( ! empty( $value['url'] ) ) {
				return (string) $value['url'];
			}
			if ( ! empty( $value['id'] ) ) {
				return (string) wp_get_attachment_url( (int) $value['id'] );
			}
			return '';
		}
		return is_string( $value ) ? $value : '';
	}
}
