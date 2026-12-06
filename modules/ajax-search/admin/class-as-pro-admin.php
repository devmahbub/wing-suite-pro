<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Admin side of AJAX Search Pro: the index status box on Free's Settings
 * tab (through the framework's sections filter: a content field, not a
 * setting), its admin-ajax actions (rebuild, step, status), the Search
 * Analytics screen under Wing Suite (registered through Free's
 * wingsuite_submenu_pages filter) and the CSV export (admin-post + nonce).
 */
class Wing_Suite_Pro_AS_Admin {

	const AJAX  = 'wingsuite_pro_search_index';
	const PAGE  = 'wingsuite_search_analytics';
	const NONCE = 'wingsuite_pro_search';

	public function __construct() {
		add_filter( 'wingsuite_core_' . WINGSUITE_AS_Helper::OPTION . '_sections', array( $this, 'sections' ) );
		add_filter( 'wingsuite_submenu_pages', array( $this, 'submenu' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( $this, 'ajax' ) );
		add_action( 'admin_post_wingsuite_pro_search_csv', array( $this, 'csv' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 25 );
		add_filter( 'wingsuite_admin_script_data', array( $this, 'script_data' ) );
	}

	public function enqueue() {
		if ( ! class_exists( 'WINGSUITE_Admin' ) || ! WINGSUITE_Admin::is_plugin_screen() ) {
			return;
		}
		Wing_Suite_Pro_Helper::script( 'wingsuite-as-pro-admin', 'modules/ajax-search/admin/js/as-pro-admin.js', array( 'wing-suite' ) );
	}

	public function script_data( $data ) {
		$data['searchIndex'] = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::AJAX,
			'nonce'  => wp_create_nonce( self::NONCE ),
			'i18n'   => array(
				'indexed'  => __( '%1$s of %2$s indexed', 'wing-suite-pro' ),
				'done'     => __( 'Index up to date: %s posts.', 'wing-suite-pro' ),
				'failed'   => __( 'The request failed. Try again.', 'wing-suite-pro' ),
				'starting' => __( 'Starting…', 'wing-suite-pro' ),
			),
		);
		return $data;
	}

	/** The status box after the "Use the search index" switch. */
	public function sections( $sections ) {
		foreach ( $sections as &$section ) {
			if ( empty( $section['fields'] ) || ! is_array( $section['fields'] ) ) {
				continue;
			}
			foreach ( $section['fields'] as $i => $field ) {
				if ( isset( $field['id'] ) && 'index_enabled' === $field['id'] ) {
					array_splice( $section['fields'], $i + 1, 0, array( array(
						'type'       => 'content',
						'class'      => 'wingsuite-as-index-box',
						'content'    => $this->box_html(),
						'dependency' => array( 'index_enabled', '==', 'true' ),
					) ) );
					break 2;
				}
			}
		}
		return $sections;
	}

	private function box_html() {
		$state = Wing_Suite_Pro_AS_Index::state();
		$count = Wing_Suite_Pro_AS_Index::count();
		$html  = '<div class="wsp-index" data-wsp-index>';
		$html .= '<span class="wsp-index__stat"><strong data-wsp-index-count>' . esc_html( number_format_i18n( $count ) ) . '</strong>' . esc_html__( 'posts indexed', 'wing-suite-pro' ) . '</span>';
		$html .= '<progress class="wsp-index__progress" max="100" value="' . ( ! empty( $state['running'] ) && $state['total'] > 0 ? (int) round( $state['done'] / $state['total'] * 100 ) : 100 ) . '"' . ( empty( $state['running'] ) ? ' hidden' : '' ) . '></progress>';
		$html .= '<button type="button" class="button" data-wsp-index-rebuild>' . esc_html__( 'Rebuild the index', 'wing-suite-pro' ) . '</button>';
		$html .= '<p class="wsp-index__note">' . esc_html__( 'The index follows your content by itself: a saved post is re-indexed at once, and a change to the post types or custom fields of a form starts a rebuild. Searches keep working while it runs.', 'wing-suite-pro' ) . '</p>';
		$note  = ! empty( $state['running'] ) ? sprintf( /* translators: 1: done, 2: total */ __( '%1$s of %2$s indexed', 'wing-suite-pro' ), number_format_i18n( $state['done'] ), number_format_i18n( $state['total'] ) ) : ( ! empty( $state['finished'] ) ? sprintf( /* translators: %s: date */ __( 'Last full rebuild: %s.', 'wing-suite-pro' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished'] ) ) : __( 'Not built yet. Every save indexes its post; press Rebuild once to index the existing content.', 'wing-suite-pro' ) );
		$html .= '<p class="wsp-index__note" data-wsp-index-note>' . esc_html( $note ) . '</p>';
		$html .= '<p class="wsp-index__note">' . esc_html__( 'A manual rebuild is only needed after an import that writes to the database directly.', 'wing-suite-pro' ) . '</p>';
		$html .= '</div>';
		return $html;
	}

	public function ajax() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'status';
		if ( 'start' === $do ) {
			$state = Wing_Suite_Pro_AS_Index::start();
		} elseif ( 'step' === $do ) {
			$state = Wing_Suite_Pro_AS_Index::run_batch();
		} else {
			$state = Wing_Suite_Pro_AS_Index::state();
		}
		$state['count'] = Wing_Suite_Pro_AS_Index::count();
		wp_send_json_success( $state );
	}

	/* ---------------------------------------------------------------- analytics screen */

	public function submenu( $pages ) {
		if ( ! WINGSUITE_AS_Helper::on( 'analytics_enabled' ) ) {
			return $pages;
		}
		$pages[] = array(
			'parent_slug' => 'wingsuite_welcome',
			'page_title'  => __( 'Search Analytics', 'wing-suite-pro' ),
			'menu_title'  => __( 'Search Analytics', 'wing-suite-pro' ),
			'capability'  => 'manage_options',
			'menu_slug'   => self::PAGE,
			'function'    => array( $this, 'screen' ),
		);
		return $pages;
	}

	private function range() {
		$days = isset( $_GET['range'] ) ? (int) $_GET['range'] : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only report filter.
		$days = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$form = isset( $_GET['form'] ) ? (int) $_GET['form'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to   = current_time( 'Y-m-d' );
		$from = gmdate( 'Y-m-d', strtotime( $to ) - ( $days - 1 ) * DAY_IN_SECONDS );
		return array( $from, $to, $form, $days );
	}

	public function screen() {
		list( $from, $to, $form_id, $days ) = $this->range();
		$r     = Wing_Suite_Pro_AS_Analytics::report( $from, $to, $form_id );
		$forms = WINGSUITE_AS_Helper::form_choices();
		$ctr   = $r['searches'] > 0 ? round( $r['clicks'] / $r['searches'] * 100 ) : 0;
		$none  = $r['searches'] > 0 ? round( $r['no_results'] / $r['searches'] * 100 ) : 0;
		$csv   = wp_nonce_url( admin_url( 'admin-post.php?action=wingsuite_pro_search_csv&range=' . $days . '&form=' . $form_id ), self::NONCE );
		?>
		<div class="wrap wsp-screen">
			<div class="wsp-screen__head">
				<h1><?php esc_html_e( 'Search Analytics', 'wing-suite-pro' ); ?> <span class="wsp-pill"><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Last %d days', 'wing-suite-pro' ), $days ) ); ?></span></h1>
				<form class="wsp-screen__filters" method="get">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
					<select name="range">
						<?php foreach ( array( 7, 30, 90 ) as $d ) : ?>
							<option value="<?php echo (int) $d; ?>" <?php selected( $days, $d ); ?>><?php echo esc_html( sprintf( /* translators: %d: days */ __( 'Last %d days', 'wing-suite-pro' ), $d ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="form">
						<option value="0"><?php esc_html_e( 'All forms', 'wing-suite-pro' ); ?></option>
						<?php foreach ( $forms as $id => $label ) : ?>
							<option value="<?php echo (int) $id; ?>" <?php selected( $form_id, (int) $id ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Apply', 'wing-suite-pro' ); ?></button>
					<a class="button" href="<?php echo esc_url( $csv ); ?>"><?php esc_html_e( 'Export CSV', 'wing-suite-pro' ); ?></a>
				</form>
			</div>
			<div class="wsp-cards wsp-cards--kpi">
				<div class="wsp-kpi"><span class="wsp-kpi__label"><?php esc_html_e( 'Searches', 'wing-suite-pro' ); ?></span><span class="wsp-kpi__value"><?php echo esc_html( number_format_i18n( $r['searches'] ) ); ?></span></div>
				<div class="wsp-kpi"><span class="wsp-kpi__label"><?php esc_html_e( 'Found nothing', 'wing-suite-pro' ); ?></span><span class="wsp-kpi__value"><?php echo (int) $none; ?>%</span><span class="wsp-muted"><?php echo esc_html( number_format_i18n( $r['no_results'] ) ); ?></span></div>
				<div class="wsp-kpi"><span class="wsp-kpi__label"><?php esc_html_e( 'Result clicks', 'wing-suite-pro' ); ?></span><span class="wsp-kpi__value"><?php echo esc_html( number_format_i18n( $r['clicks'] ) ); ?></span><span class="wsp-muted"><?php echo (int) $ctr; ?>% <?php esc_html_e( 'of searches', 'wing-suite-pro' ); ?></span></div>
				<div class="wsp-kpi"><span class="wsp-kpi__label"><?php esc_html_e( 'Distinct terms', 'wing-suite-pro' ); ?></span><span class="wsp-kpi__value"><?php echo esc_html( number_format_i18n( $r['terms'] ) ); ?></span></div>
			</div>
			<div class="wsp-card">
				<h3 class="wsp-card__title"><span><span class="dashicons dashicons-chart-area"></span> <?php esc_html_e( 'Searches per day', 'wing-suite-pro' ); ?></span></h3>
				<?php if ( $r['searches'] > 0 ) : ?>
					<?php echo $this->chart( $r['days'], $from, $to ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG from integers. ?>
					<div class="wsp-legend"><span><i style="background:#7c3aed"></i><?php esc_html_e( 'Searches', 'wing-suite-pro' ); ?></span><span><i style="background:#f59e0b"></i><?php esc_html_e( 'Found nothing', 'wing-suite-pro' ); ?></span></div>
				<?php else : ?>
					<div class="wsp-empty"><?php esc_html_e( 'No searches in this period yet.', 'wing-suite-pro' ); ?></div>
				<?php endif; ?>
			</div>
			<div class="wsp-grid-2">
				<div class="wsp-card">
					<h3 class="wsp-card__title"><span><?php esc_html_e( 'Top searches', 'wing-suite-pro' ); ?></span></h3>
					<?php $this->table( $r['top'], array( 'term' => __( 'Term', 'wing-suite-pro' ), 'searches' => __( 'Searches', 'wing-suite-pro' ), 'clicks' => __( 'Clicks', 'wing-suite-pro' ), 'ctr' => __( 'CTR', 'wing-suite-pro' ) ) ); ?>
				</div>
				<div class="wsp-card">
					<h3 class="wsp-card__title"><span><?php esc_html_e( 'Searches that found nothing', 'wing-suite-pro' ); ?></span></h3>
					<?php $this->table( $r['none'], array( 'term' => __( 'Term', 'wing-suite-pro' ), 'no_results' => __( 'Times', 'wing-suite-pro' ) ) ); ?>
					<p class="wsp-muted"><?php esc_html_e( 'Add synonyms for these under AJAX Search > Settings, or create the content people expect.', 'wing-suite-pro' ); ?></p>
				</div>
			</div>
			<div class="wsp-card">
				<h3 class="wsp-card__title"><span><?php esc_html_e( 'Most clicked results', 'wing-suite-pro' ); ?></span></h3>
				<?php
				$rows = array();
				foreach ( $r['posts'] as $p ) {
					$title  = get_the_title( (int) $p['post_id'] );
					$rows[] = array( 'term' => '<a href="' . esc_url( get_permalink( (int) $p['post_id'] ) ) . '">' . esc_html( $title ? $title : '#' . (int) $p['post_id'] ) . '</a>', 'clicks' => (int) $p['clicks'] );
				}
				$this->table( $rows, array( 'term' => __( 'Result', 'wing-suite-pro' ), 'clicks' => __( 'Clicks', 'wing-suite-pro' ) ), true );
				?>
			</div>
		</div>
		<?php
	}

	private function table( $rows, $columns, $html_first = false ) {
		if ( ! $rows ) {
			echo '<div class="wsp-empty">' . esc_html__( 'Nothing yet.', 'wing-suite-pro' ) . '</div>';
			return;
		}
		echo '<table class="wsp-table"><thead><tr>';
		$first = true;
		foreach ( $columns as $key => $label ) {
			echo '<th class="' . ( $first ? '' : 'num' ) . '">' . esc_html( $label ) . '</th>';
			$first = false;
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			$first = true;
			foreach ( $columns as $key => $label ) {
				if ( 'ctr' === $key ) {
					$v = ! empty( $row['searches'] ) ? round( (int) $row['clicks'] / (int) $row['searches'] * 100 ) . '%' : '–';
				} else {
					$v = isset( $row[ $key ] ) ? $row[ $key ] : '';
				}
				if ( $first && $html_first ) {
					echo '<td>' . wp_kses_post( $v ) . '</td>';
				} else {
					echo '<td class="' . ( $first ? '' : 'num' ) . '">' . esc_html( is_numeric( $v ) ? number_format_i18n( (int) $v ) : (string) $v ) . '</td>';
				}
				$first = false;
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private function chart( $days, $from, $to ) {
		$w      = 720;
		$h      = 150;
		$pad    = 24;
		$series = array();
		$cursor = strtotime( $from );
		$end    = strtotime( $to );
		$max    = 1;
		while ( $cursor <= $end ) {
			$d        = gmdate( 'Y-m-d', $cursor );
			$v        = isset( $days[ $d ] ) ? $days[ $d ] : array( 0, 0, 0 );
			$series[] = array( $d, (int) $v[0], (int) $v[1] );
			$max      = max( $max, (int) $v[0] );
			$cursor  += DAY_IN_SECONDS;
		}
		$n = count( $series );
		$x = function ( $i ) use ( $n, $w, $pad ) {
			return $n > 1 ? $pad + ( $w - 2 * $pad ) * $i / ( $n - 1 ) : $w / 2;
		};
		$y = function ( $v ) use ( $max, $h, $pad ) {
			return $h - $pad - ( $h - 2 * $pad ) * $v / $max;
		};
		$a = $b = '';
		$rows = '';
		foreach ( $series as $i => $p ) {
			$a    .= ( $i ? ' L' : 'M' ) . round( $x( $i ), 1 ) . ' ' . round( $y( $p[1] ), 1 );
			$b    .= ( $i ? ' L' : 'M' ) . round( $x( $i ), 1 ) . ' ' . round( $y( $p[2] ), 1 );
			$rows .= '<tr><td>' . esc_html( $p[0] ) . '</td><td>' . (int) $p[1] . '</td><td>' . (int) $p[2] . '</td></tr>';
		}
		$area = $a . ' L' . round( $x( $n - 1 ), 1 ) . ' ' . ( $h - $pad ) . ' L' . round( $x( 0 ), 1 ) . ' ' . ( $h - $pad ) . ' Z';
		$svg  = '<svg class="wsp-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr__( 'Searches per day', 'wing-suite-pro' ) . '">';
		$svg .= '<defs><linearGradient id="wspGrad" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#7c3aed" stop-opacity=".25"/><stop offset="1" stop-color="#7c3aed" stop-opacity="0"/></linearGradient></defs>';
		$svg .= '<line class="wsp-chart__grid" x1="' . $pad . '" x2="' . ( $w - $pad ) . '" y1="' . ( $h - $pad ) . '" y2="' . ( $h - $pad ) . '"/>';
		$svg .= '<path class="wsp-chart__area" d="' . $area . '"/><path class="wsp-chart__line" d="' . $a . '"/><path class="wsp-chart__line wsp-chart__line--2" d="' . $b . '"/>';
		$svg .= '<text class="wsp-chart__axis" x="' . $pad . '" y="' . ( $h - 6 ) . '">' . esc_html( gmdate( 'M j', strtotime( $from ) ) ) . '</text><text class="wsp-chart__axis" x="' . ( $w - $pad ) . '" y="' . ( $h - 6 ) . '" text-anchor="end">' . esc_html( gmdate( 'M j', strtotime( $to ) ) ) . '</text>';
		$svg .= '<text class="wsp-chart__axis" x="' . ( $w - $pad ) . '" y="' . ( $pad - 8 ) . '" text-anchor="end">' . (int) $max . '</text></svg>';
		$svg .= '<table class="screen-reader-text"><thead><tr><th>' . esc_html__( 'Day', 'wing-suite-pro' ) . '</th><th>' . esc_html__( 'Searches', 'wing-suite-pro' ) . '</th><th>' . esc_html__( 'Found nothing', 'wing-suite-pro' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
		return $svg;
	}

	public function csv() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'wing-suite-pro' ), 403 );
		}
		list( $from, $to, $form_id ) = $this->range();
		$rows = Wing_Suite_Pro_AS_Analytics::csv_rows( $from, $to, $form_id );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wing-suite-search-' . $from . '-' . $to . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, array( 'day', 'form_id', 'term', 'searches', 'no_results', 'clicks' ) );
		foreach ( $rows as $r ) {
			// A cell that starts like a formula gets a quote so spreadsheets do not run it.
			$r['term'] = preg_match( '/^[=+\-@]/', (string) $r['term'] ) ? "'" . $r['term'] : $r['term'];
			fputcsv( $out, array( $r['day'], (int) $r['form_id'], $r['term'], (int) $r['searches'], (int) $r['no_results'], (int) $r['clicks'] ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
