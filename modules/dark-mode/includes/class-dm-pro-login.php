<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Dark mode on wp-login.php (login, register, lost password).
 *
 * The same pieces as the dashboard dark mode: Free's before-paint script with
 * a login config (own storage key, the chosen default, no schedule or URL
 * parameter), Free's runtime and dynamic engine, and a small switch under the
 * form. Nothing is stored server-side: a login page has no user yet.
 */
class Wing_Suite_Pro_DM_Login {

	public function __construct() {
		if ( ! Wing_Suite_Pro_DM::on( 'login_enabled' ) || ! WINGSUITE_DM_Helper::enabled() ) {
			return;
		}
		add_action( 'login_head', array( $this, 'print_head' ), 1 );
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'login_footer', array( $this, 'print_switch' ) );
	}

	private function config() {
		$config              = WINGSUITE_DM_Public::config( 'login' );
		$default             = (string) Wing_Suite_Pro_DM::get( 'login_default', 'system' );
		$config['key']       = WINGSUITE_DM_Helper::STORAGE_KEY . '_login';
		$config['mode']      = in_array( $default, array( 'light', 'dark', 'system' ), true ) ? $default : 'system';
		$config['remember']  = true;
		$config['schedule']  = array( 'on' => false );
		$config['urlParam']  = '';
		$config['trigger']   = '';
		$config['colorMode'] = 'dynamic';
		$config['exclude']   = array_values( array_unique( array_merge( (array) $config['exclude'], array( '.wingsuite-dm-switch', '#login h1 a' ) ) ) );
		return $config;
	}

	public function print_head() {
		WINGSUITE_DM_Public::print_head_for( $this->config() );
	}

	public function enqueue() {
		WINGSUITE_Helper::add_dynamic_script( WINGSUITE_DM_Public::HANDLE, 'public/js/dm-core.js', 'dark-mode', array(), array( 'strategy' => 'defer', 'in_footer' => false ) );
		WINGSUITE_Helper::add_dynamic_script( WINGSUITE_DM_Public::HANDLE . '-dynamic', 'public/js/dm-dynamic.js', 'dark-mode', array( WINGSUITE_DM_Public::HANDLE ), array( 'strategy' => 'defer', 'in_footer' => false ) );
		WINGSUITE_DM_Public::enqueue_switch_style();
		Wing_Suite_Pro_DM::enqueue_runtime();
		wp_add_inline_style( WINGSUITE_DM_Public::HANDLE . '-switch', '.wingsuite-dm-login{display:flex;justify-content:center;margin:18px 0 0}.wingsuite-dm-login .wingsuite-dm-switch{--wsdm-switch-bg:#fff;--wsdm-switch-fg:#1d2327;--wsdm-switch-bg-dark:#1d2327;--wsdm-switch-fg-dark:#fbbf24}' );
	}

	public function print_switch() {
		echo '<div class="wingsuite-dm-login">' . WINGSUITE_DM_Public::switch_html( array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built from escaped parts.
			'style'   => 'pill',
			'size'    => 'small',
			'context' => 'login',
			'label'   => __( 'Dark mode', 'wing-suite-pro' ),
		) ) . '</div>';
	}
}
