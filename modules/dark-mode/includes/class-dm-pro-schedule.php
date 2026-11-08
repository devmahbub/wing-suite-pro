<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Schedule by the sun, on chosen weekdays and within date ranges.
 *
 * Free's before-paint script decides the mode from a fixed window. It calls
 * window.wingsuiteDMSchedule(schedule, now) when that function exists, so
 * the whole rule still runs before the first paint: this class hands the
 * extra settings to the browser and prints the resolver (dm-pro-schedule.js)
 * inline right before Free's script. The resolver answers today's window
 * (sunset to sunrise for the location, or the fixed times) or null when the
 * weekday / date rules say "no dark mode today".
 *
 * Location: a fixed "lat, lng" from the settings, or, left empty, the
 * visitor's position when the browser already granted it (never a prompt on
 * page load: the resolver asks only after the first switch click and keeps
 * the answer in localStorage).
 */
class Wing_Suite_Pro_DM_Schedule {

	public function __construct() {
		add_filter( 'wingsuite_dm_config', array( $this, 'config' ), 10, 2 );
		add_action( 'wingsuite_dm_before_head_script', array( $this, 'print_resolver' ) );
	}

	/** Whether any Pro schedule rule is in play. */
	public static function active() {
		if ( ! Wing_Suite_Pro_DM::on( 'schedule_enabled' ) ) {
			return false;
		}
		if ( Wing_Suite_Pro_DM::on( 'schedule_sun' ) ) {
			return true;
		}
		$days = (array) Wing_Suite_Pro_DM::get( 'schedule_days', array() );
		if ( count( $days ) < 7 ) {
			return true;
		}
		return '' !== trim( (string) Wing_Suite_Pro_DM::get( 'schedule_dates', '' ) );
	}

	public function config( $config, $context ) {
		if ( 'front' !== $context || empty( $config['schedule']['on'] ) || ! self::active() ) {
			return $config;
		}
		$location = array();
		if ( preg_match( '/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string) Wing_Suite_Pro_DM::get( 'schedule_location', '' ), $m ) ) {
			$location = array( 'lat' => (float) $m[1], 'lng' => (float) $m[2] );
		}
		$config['schedule']['sun']      = Wing_Suite_Pro_DM::on( 'schedule_sun' );
		$config['schedule']['location'] = $location ? $location : null;
		$config['schedule']['days']     = array_values( array_intersect( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ), (array) Wing_Suite_Pro_DM::get( 'schedule_days', array() ) ) );
		$config['schedule']['dates']    = self::date_ranges();
		return $config;
	}

	/** "MM-DD to MM-DD" lines → [[from, to], …] as "MM-DD" strings. */
	public static function date_ranges() {
		$out = array();
		foreach ( preg_split( '/[\r\n]+/', (string) Wing_Suite_Pro_DM::get( 'schedule_dates', '' ) ) as $line ) {
			if ( preg_match( '/(\d{1,2})-(\d{1,2})\s*(?:to|-|–|—)\s*(\d{1,2})-(\d{1,2})/', $line, $m ) ) {
				$out[] = array( sprintf( '%02d-%02d', (int) $m[1], (int) $m[2] ), sprintf( '%02d-%02d', (int) $m[3], (int) $m[4] ) );
			}
		}
		return $out;
	}

	public function print_resolver( $config ) {
		if ( empty( $config['schedule']['on'] ) || ! isset( $config['schedule']['sun'] ) ) {
			return;
		}
		$script = Wing_Suite_Pro_Helper::inline_script( 'modules/dark-mode/public/js/dm-pro-schedule.js' );
		if ( $script ) {
			echo '<script id="wingsuite-dm-pro-schedule">' . $script . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the plugin's own script file.
		}
	}
}
