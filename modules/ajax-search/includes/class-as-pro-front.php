<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Front-end pieces: the quick-filter tabs and badge colours in a form's
 * markup, the per-form config the script needs, Pro's script and
 * stylesheet (loaded only when Free's are), and three small REST routes:
 *
 *  GET  /search/suggest?form=ID        trending searches + the form's own list
 *  GET  /search/complete?form=ID&q=    autocomplete words from the index
 *  POST /search/click                  a result was clicked (analytics)
 *
 * The routes are public like Free's search route: no nonce (cacheable
 * pages, no session), a per-client rate limit, nothing about the visitor
 * stored. Recent searches never reach the server: the script keeps them in
 * the visitor's browser.
 */
class Wing_Suite_Pro_AS_Front {

	public function __construct() {
		add_filter( 'wingsuite_search_form_html', array( $this, 'markup' ), 10, 3 );
		add_filter( 'wingsuite_search_js_config', array( $this, 'js_config' ), 10, 2 );
		add_filter( 'wingsuite_search_frontend_data', array( $this, 'frontend_data' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_footer', array( $this, 'enqueue' ), 1 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function enqueue() {
		if ( ! wp_script_is( 'wingsuite-as', 'enqueued' ) || wp_script_is( Wing_Suite_Pro_AS::HANDLE, 'enqueued' ) ) {
			return;
		}
		Wing_Suite_Pro_Helper::script( Wing_Suite_Pro_AS::HANDLE, 'modules/ajax-search/public/js/as-pro.js', array( 'wingsuite-as' ) );
		Wing_Suite_Pro_Helper::style( Wing_Suite_Pro_AS::HANDLE, 'modules/ajax-search/public/css/as-pro.css', array( 'wingsuite-as' ) );
	}

	/** The filter tabs of a form: [ { key, label } ], the "All" tab first. */
	public static function filters( $form ) {
		$rows = array_values( (array) Wing_Suite_Pro_AS::setting( $form, 'filters' ) );
		$out  = array();
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
			if ( '' === $label ) {
				continue;
			}
			$out[] = array( 'key' => 'f' . $i, 'label' => $label );
		}
		if ( ! $out ) {
			return array();
		}
		$all = trim( (string) Wing_Suite_Pro_AS::setting( $form, 'filters_all_label' ) );
		array_unshift( $out, array( 'key' => '', 'label' => '' !== $all ? $all : __( 'All', 'wing-suite-pro' ) ) );
		return $out;
	}

	public function markup( $html, $form, $args ) {
		// Badge colours as variables on the root.
		if ( Wing_Suite_Pro_AS::woo() ) {
			$colors = (array) Wing_Suite_Pro_AS::setting( $form, 'badge_colors' );
			$vars   = '';
			foreach ( array( 'sale_bg', 'sale_text', 'out_bg', 'out_text' ) as $key ) {
				if ( ! empty( $colors[ $key ] ) && preg_match( '/^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%\/]+\)|[a-z]{3,20})$/i', $colors[ $key ] ) ) {
					$vars .= '--wss-' . str_replace( '_', '-', $key ) . ':' . $colors[ $key ] . ';';
				}
			}
			if ( '' !== $vars ) {
				$html = preg_replace( '/(<div class="wingsuite-search[^"]*" style=")/', '$1' . esc_attr( $vars ), $html, 1 );
			}
		}
		// Filter tabs between the form and the panel.
		$filters = self::filters( $form );
		if ( $filters ) {
			$tabs = '<div class="wingsuite-search__filters" role="tablist" aria-label="' . esc_attr__( 'Search in', 'wing-suite-pro' ) . '">';
			foreach ( $filters as $i => $f ) {
				$tabs .= '<button type="button" class="wingsuite-search__filter' . ( 0 === $i ? ' is-active' : '' ) . '" role="tab" aria-selected="' . ( 0 === $i ? 'true' : 'false' ) . '" data-wss-filter="' . esc_attr( $f['key'] ) . '">' . esc_html( $f['label'] ) . '</button>';
			}
			$tabs .= '</div>';
			$pos   = strpos( $html, '<div class="wingsuite-search__panel"' );
			if ( false !== $pos ) {
				$html = substr( $html, 0, $pos ) . $tabs . substr( $html, $pos );
				$html = preg_replace( '/(<div class="wingsuite-search )/', '$1wingsuite-search--has-filters ', $html, 1 );
			}
		}
		return $html;
	}

	public function js_config( $config, $form ) {
		$h = 'Wing_Suite_Pro_AS';
		$config['filters'] = self::filters( $form );
		if ( $h::on( $form, 'suggestions' ) ) {
			$custom = array();
			foreach ( preg_split( '/[\r\n]+/', (string) $h::setting( $form, 'suggestions_custom' ) ) as $line ) {
				$line = trim( $line );
				if ( '' !== $line ) {
					$custom[] = $line;
				}
			}
			$config['suggest'] = array(
				'sources' => array_values( (array) $h::setting( $form, 'suggestions_source' ) ),
				'custom'  => array_slice( $custom, 0, 12 ),
				'count'   => max( 1, min( 12, (int) $h::setting( $form, 'suggestions_count' ) ) ),
				'i18n'    => array(
					'trending' => __( 'Trending', 'wing-suite-pro' ),
					'recent'   => __( 'Your recent searches', 'wing-suite-pro' ),
					'custom'   => __( 'Try', 'wing-suite-pro' ),
					'clear'    => __( 'Clear', 'wing-suite-pro' ),
				),
			);
		}
		$config['autocomplete'] = $h::on( $form, 'autocomplete' ) && Wing_Suite_Pro_AS_Index::enabled();
		$config['track']        = WINGSUITE_AS_Helper::on( 'analytics_enabled' );
		return $config;
	}

	public function frontend_data( $data ) {
		$data['pro'] = array(
			'suggest'  => esc_url_raw( rest_url( Wing_Suite_Pro_AS::ROUTE . '/search/suggest' ) ),
			'complete' => esc_url_raw( rest_url( Wing_Suite_Pro_AS::ROUTE . '/search/complete' ) ),
			'click'    => esc_url_raw( rest_url( Wing_Suite_Pro_AS::ROUTE . '/search/click' ) ),
		);
		return $data;
	}

	public function routes() {
		register_rest_route( Wing_Suite_Pro_AS::ROUTE, '/search/suggest', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'suggest' ),
			'permission_callback' => '__return_true',
			'args'                => array( 'form' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ) ),
		) );
		register_rest_route( Wing_Suite_Pro_AS::ROUTE, '/search/complete', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'complete' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'form' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'q'    => array( 'type' => 'string', 'required' => true ),
			),
		) );
		register_rest_route( Wing_Suite_Pro_AS::ROUTE, '/search/click', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'click' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'form' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'q'    => array( 'type' => 'string', 'required' => true ),
				'post' => array( 'type' => 'integer', 'required' => false ),
			),
		) );
	}

	public function suggest( WP_REST_Request $request ) {
		$form = WINGSUITE_AS_Helper::form( (int) $request['form'] );
		if ( ! $form || ! WINGSUITE_AS_Helper::form_active( $form ) || ! Wing_Suite_Pro_AS::on( $form, 'suggestions' ) ) {
			return new WP_Error( 'wingsuite_search_form', __( 'This search form is not available.', 'wing-suite' ), array( 'status' => 404 ) );
		}
		if ( ! Wing_Suite_Pro_Helper::allowed( 'suggest', 30 ) ) {
			return new WP_REST_Response( null, 429 );
		}
		$count    = max( 1, min( 12, (int) Wing_Suite_Pro_AS::setting( $form, 'suggestions_count' ) ) );
		$trending = Wing_Suite_Pro_AS_Analytics::trending( (int) $form['__group_id'], $count );
		$response = rest_ensure_response( array( 'trending' => $trending ) );
		if ( ! is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'public, max-age=900' );
		}
		return $response;
	}

	public function complete( WP_REST_Request $request ) {
		$form = WINGSUITE_AS_Helper::form( (int) $request['form'] );
		if ( ! $form || ! WINGSUITE_AS_Helper::form_active( $form ) || ! Wing_Suite_Pro_AS::on( $form, 'autocomplete' ) || ! Wing_Suite_Pro_AS_Index::enabled() ) {
			return new WP_Error( 'wingsuite_search_form', __( 'This search form is not available.', 'wing-suite' ), array( 'status' => 404 ) );
		}
		if ( ! Wing_Suite_Pro_Helper::allowed( 'complete', 120 ) ) {
			return new WP_REST_Response( null, 429 );
		}
		$q     = WINGSUITE_AS_Engine::normalize( (string) $request['q'] );
		$words = preg_split( '/\s+/u', $q );
		$last  = (string) end( $words );
		$head  = trim( mb_substr( $q, 0, mb_strlen( $q ) - mb_strlen( $last ) ) );
		$out   = array();
		foreach ( Wing_Suite_Pro_AS_Index::complete( $last, 6 ) as $w ) {
			$out[] = trim( $head . ' ' . $w );
		}
		$response = rest_ensure_response( array( 'q' => $q, 'items' => $out ) );
		if ( ! is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'public, max-age=300' );
		}
		return $response;
	}

	public function click( WP_REST_Request $request ) {
		if ( ! WINGSUITE_AS_Helper::on( 'analytics_enabled' ) ) {
			return new WP_REST_Response( null, 204 );
		}
		if ( ! Wing_Suite_Pro_Helper::allowed( 'click', 60 ) ) {
			return new WP_REST_Response( null, 429 );
		}
		Wing_Suite_Pro_AS_Analytics::click( (int) $request['form'], WINGSUITE_AS_Engine::normalize( (string) $request['q'] ), (int) $request['post'] );
		return new WP_REST_Response( null, 204 );
	}
}
