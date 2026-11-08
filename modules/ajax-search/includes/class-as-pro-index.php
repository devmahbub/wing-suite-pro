<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * The search index: one row per published post with its stemmed text in
 * four columns (title, body, meta, skus) plus the language, and a vocabulary
 * of the raw words with frequencies.
 *
 * Why an index: the posts-table LIKE search cannot match word endings or
 * typos, and custom fields, attributes and variations each cost a join per
 * term. Here everything a post can be found by is prepared once, on save
 * (and in the background for the whole site), into text that is searched
 * with one LIKE per term per column: " shoe" matches "shoe" and "shoes"
 * because both were stemmed to "shoe" when indexed and when typed.
 *
 * What goes in: title; excerpt + content; the custom fields any form lists
 * (keys or key prefixes), product attributes (global and custom), variation
 * attributes, brand terms, the names of the post's public taxonomy terms;
 * SKUs (product and variations) and GTIN-type codes in `skus`.
 *
 * Rebuilding runs in batches of 50 through WP-Cron single events that
 * chain until done, and the Settings tab's "Rebuild" button also steps the
 * job from the browser so progress does not wait for cron. The state lives
 * in one option (total, done, last_id).
 *
 * "Did you mean": for a term with no results, the vocabulary is asked for
 * words that sound alike (SOUNDEX) or share the first two letters, the
 * closest by edit distance (at most 2, 1 for short words) with the highest
 * frequency wins. Autocomplete: the most frequent words with the typed prefix.
 */
class Wing_Suite_Pro_AS_Index {

	const STATE = 'wingsuite_pro_search_index_state';
	const CRON  = 'wingsuite_pro_search_index';
	const BATCH = 50;

	/** The correction of the last search that needed one (read by the engine's results filter). */
	public static $suggestion = '';

	public function __construct() {
		add_action( self::CRON, array( __CLASS__, 'run_batch' ) );
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'delete' ) );
		add_action( 'trashed_post', array( __CLASS__, 'delete' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'index_post' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'index_post' ) );
	}

	public static function enabled() {
		return WINGSUITE_AS_Helper::on( 'index_enabled' );
	}

	public static function table() {
		return Wing_Suite_Pro_Schema::table( 'search_index' );
	}

	public static function vocab_table() {
		return Wing_Suite_Pro_Schema::table( 'search_vocab' );
	}

	/* ---------------------------------------------------------------- writing */

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'product_variation' === $post->post_type ) {
			$post_id = (int) $post->post_parent;
			$post    = $post_id ? get_post( $post_id ) : null;
			if ( ! $post ) {
				return;
			}
		}
		if ( 'publish' !== $post->post_status ) {
			self::delete( $post_id );
			return;
		}
		self::index_post( $post_id );
	}

	/** The post types the index covers: every form's types, products included. */
	public static function post_types() {
		$types = array( 'post', 'page' );
		foreach ( WINGSUITE_AS_Helper::forms() as $form ) {
			$types = array_merge( $types, (array) WINGSUITE_AS_Helper::form_setting( $form, 'post_types' ) );
		}
		if ( Wing_Suite_Pro_AS::woo() ) {
			$types[] = 'product';
		}
		$public = get_post_types( array( 'public' => true ), 'names' );
		return array_values( array_unique( array_intersect( $types, array_keys( $public ) ) ) );
	}

	/** The custom field keys any form searches (patterns with a trailing *). */
	public static function meta_patterns() {
		$keys = array();
		foreach ( WINGSUITE_AS_Helper::forms() as $form ) {
			foreach ( preg_split( '/[\r\n,]+/', (string) WINGSUITE_AS_Helper::form_setting( $form, 'meta_keys' ) ) as $k ) {
				$k = trim( $k );
				if ( '' !== $k && '_' !== $k[0] ) {
					$keys[] = $k;
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * (Re)index one post. Returns true when a row was written.
	 */
	public static function index_post( $post_id ) {
		global $wpdb;
		$post = get_post( (int) $post_id );
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password || ! in_array( $post->post_type, self::post_types(), true ) ) {
			self::delete( $post_id );
			return false;
		}
		$text   = 'Wing_Suite_Pro_AS_Text';
		$title  = $text::tokens( get_the_title( $post ) );
		$body   = $text::tokens( $post->post_excerpt . ' ' . strip_shortcodes( $post->post_content ) );
		$meta   = array();
		$skus   = array();

		// Custom fields.
		$patterns = self::meta_patterns();
		if ( $patterns ) {
			$all = get_post_meta( $post->ID );
			foreach ( (array) $all as $key => $values ) {
				foreach ( $patterns as $p ) {
					if ( $key === $p || ( '*' === substr( $p, -1 ) && 0 === strpos( $key, rtrim( $p, '*' ) ) ) ) {
						foreach ( (array) $values as $v ) {
							if ( is_string( $v ) && '' !== $v && ! is_serialized( $v ) ) {
								$meta = array_merge( $meta, $text::tokens( $v, 500 ) );
							}
						}
						break;
					}
				}
			}
		}
		// Public taxonomy terms (categories, tags, brands, attributes).
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
			if ( empty( $tax->public ) && 0 !== strpos( $tax->name, 'pa_' ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $tax->name );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $t ) {
					$meta = array_merge( $meta, $text::tokens( $t->name, 20 ) );
				}
			}
		}
		// WooCommerce: SKU, custom attributes, variations, codes.
		if ( Wing_Suite_Pro_AS::woo() && 'product' === $post->post_type ) {
			$product = wc_get_product( $post );
			if ( $product ) {
				if ( $product->get_sku() ) {
					$skus[] = mb_strtolower( $product->get_sku(), 'UTF-8' );
				}
				foreach ( $product->get_attributes() as $attribute ) {
					if ( is_object( $attribute ) && method_exists( $attribute, 'is_taxonomy' ) && ! $attribute->is_taxonomy() ) {
						$meta = array_merge( $meta, $text::tokens( $attribute->get_name() . ' ' . implode( ' ', (array) $attribute->get_options() ), 100 ) );
					}
				}
				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $child_id ) {
						$v = wc_get_product( $child_id );
						if ( ! $v ) {
							continue;
						}
						if ( $v->get_sku() ) {
							$skus[] = mb_strtolower( $v->get_sku(), 'UTF-8' );
						}
						foreach ( (array) $v->get_attributes() as $value ) {
							$meta = array_merge( $meta, $text::tokens( (string) $value, 20 ) );
						}
						$code = method_exists( $v, 'get_global_unique_id' ) ? $v->get_global_unique_id() : '';
						if ( $code ) {
							$skus[] = mb_strtolower( $code, 'UTF-8' );
						}
					}
				}
				$code = method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : '';
				if ( $code ) {
					$skus[] = mb_strtolower( $code, 'UTF-8' );
				}
				foreach ( array( '_wc_gtin', '_gtin', '_ean', '_upc', '_isbn', 'hwp_product_gtin', '_wpm_gtin_code' ) as $key ) {
					$v = get_post_meta( $post->ID, $key, true );
					if ( is_string( $v ) && '' !== $v ) {
						$skus[] = mb_strtolower( $v, 'UTF-8' );
					}
				}
			}
		}

		$row = array(
			'post_id'    => (int) $post->ID,
			'post_type'  => $post->post_type,
			'lang'       => self::post_language( $post->ID ),
			'title'      => $text::indexed( $title ),
			'body'       => $text::indexed( $body ),
			'meta'       => $text::indexed( array_values( array_unique( $meta ) ) ),
			'skus'       => $skus ? ' ' . implode( ' ', array_unique( $skus ) ) . ' ' : '',
			'indexed_at' => current_time( 'mysql', true ),
		);
		/**
		 * The index row of a post before it is written.
		 *
		 * @param array   $row
		 * @param WP_Post $post
		 */
		$row = apply_filters( 'wingsuite_pro_search_index_row', $row, $post );
		$wpdb->replace( self::table(), $row, array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		self::vocab_add( array_slice( array_unique( array_merge( $title, $body, $meta ) ), 0, 500 ) );
		return true;
	}

	public static function delete( $post_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
	}

	private static function post_language( $post_id ) {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$l = pll_get_post_language( $post_id, 'slug' );
			return is_string( $l ) ? $l : '';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$d = apply_filters( 'wpml_post_language_details', null, $post_id );
			return is_array( $d ) && ! empty( $d['language_code'] ) ? (string) $d['language_code'] : '';
		}
		return '';
	}

	/** Count words into the vocabulary (never decremented; a rebuild starts fresh). */
	private static function vocab_add( $words ) {
		global $wpdb;
		$words = array_values( array_filter( array_unique( array_map( 'strval', $words ) ), function ( $w ) {
			return mb_strlen( $w ) >= 3 && mb_strlen( $w ) <= 64 && ! is_numeric( $w );
		} ) );
		if ( ! $words ) {
			return;
		}
		$values = array();
		$bind   = array();
		foreach ( $words as $w ) {
			$values[] = '(%s, 1, SOUNDEX(%s))';
			$bind[]   = $w;
			$bind[]   = $w;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders bound above; own table.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::vocab_table() . ' (word, freq, sound) VALUES ' . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE freq = freq + 1', $bind ) );
	}

	/* ---------------------------------------------------------------- rebuild */

	public static function state() {
		$s = get_option( self::STATE );
		return is_array( $s ) ? $s : array( 'total' => 0, 'done' => 0, 'last_id' => 0, 'running' => false, 'finished' => 0 );
	}

	/** Start a full rebuild: empty the tables, count the work, schedule the first batch. */
	public static function start() {
		global $wpdb;
		$types = self::post_types();
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$wpdb->query( 'TRUNCATE TABLE ' . self::vocab_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$total = 0;
		if ( $types ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders bound.
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', $types ) );
		}
		update_option( self::STATE, array( 'total' => $total, 'done' => 0, 'last_id' => 0, 'running' => $total > 0, 'finished' => $total > 0 ? 0 : time() ), false );
		if ( $total > 0 ) {
			wp_schedule_single_event( time(), self::CRON );
		}
		return self::state();
	}

	/** One batch; reschedules itself until done. Returns the state. */
	public static function run_batch() {
		global $wpdb;
		$state = self::state();
		if ( empty( $state['running'] ) ) {
			return $state;
		}
		$types = self::post_types();
		if ( ! $types ) {
			$state['running']  = false;
			$state['finished'] = time();
			update_option( self::STATE, $state, false );
			return $state;
		}
		$bind   = $types;
		$bind[] = (int) $state['last_id'];
		$bind[] = self::BATCH;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders bound.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND ID > %d ORDER BY ID ASC LIMIT %d', $bind ) );
		foreach ( (array) $ids as $id ) {
			self::index_post( (int) $id );
			$state['last_id'] = (int) $id;
			$state['done']++;
		}
		if ( count( $ids ) < self::BATCH ) {
			$state['running']  = false;
			$state['finished'] = time();
			$state['done']     = max( $state['done'], $state['total'] );
		} else {
			wp_schedule_single_event( time() + 5, self::CRON );
		}
		update_option( self::STATE, $state, false );
		return $state;
	}

	public static function count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table.
	}

	/* ---------------------------------------------------------------- searching */

	/**
	 * The ranked post ids from the index (Free's wingsuite_search_post_ids
	 * pre-filter). $terms are Free's terms after the engine expanded them
	 * (stop words, synonyms, stems). Sets self::$suggestion when a typo was
	 * corrected to get these results.
	 */
	public static function search( $form, $query, $terms, $limit, $args, $allow_fuzzy = true ) {
		global $wpdb;
		$h       = 'WINGSUITE_AS_Helper';
		$weights = WINGSUITE_AS_Engine::weights( $form );
		$types   = $h::form_post_types( $form );
		$exact   = $h::form_on( $form, 'exact_match' ) || ( strlen( $query ) > 2 && '"' === $query[0] && '"' === substr( $query, -1 ) );
		$any     = 'any' === $h::form_setting( $form, 'match_mode' );
		$fields  = (array) $h::form_setting( $form, 'search_in' );
		$fields  = array_values( array_intersect( array( 'title', 'content', 'excerpt' ), $fields ) );
		if ( ! $fields ) {
			$fields = array( 'title', 'content' );
		}
		$cols = array( 'i.title' => $weights['title'] );
		if ( in_array( 'content', $fields, true ) || in_array( 'excerpt', $fields, true ) ) {
			$cols['i.body'] = max( $weights['content'], in_array( 'excerpt', $fields, true ) ? $weights['excerpt'] : 0 );
		}
		$cols['i.meta'] = $weights['meta'];
		$cols['i.skus'] = $weights['sku'];
		// Quick filter: a subset of post types and / or a term.
		$filter = Wing_Suite_Pro_AS_Engine::filter_for( $form, isset( $args['filter'] ) ? $args['filter'] : '' );
		if ( $filter && ! empty( $filter['post_types'] ) ) {
			$types = array_values( array_intersect( $types, (array) $filter['post_types'] ) );
			if ( ! $types ) {
				$types = (array) $filter['post_types'];
			}
		}

		$sql   = 'SELECT i.post_id FROM ' . self::table() . ' i INNER JOIN ' . $wpdb->posts . ' p ON p.ID = i.post_id';
		$bind  = array();
		$where = array( "p.post_status = 'publish'" );
		$where[] = 'i.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
		$bind    = array_merge( $bind, $types );
		$lang    = isset( $args['lang'] ) ? sanitize_key( $args['lang'] ) : '';
		if ( '' !== $lang ) {
			$where[] = "(i.lang = %s OR i.lang = '')";
			$bind[]  = $lang;
		}
		$score = array();
		if ( $exact ) {
			$phrase  = Wing_Suite_Pro_AS_Text::indexed( Wing_Suite_Pro_AS_Text::tokens( trim( $query, '"' ) ) );
			$like    = '%' . $wpdb->esc_like( rtrim( $phrase ) ) . '%';
			$clauses = array();
			foreach ( $cols as $col => $w ) {
				$clauses[] = $col . ' LIKE %s';
				$bind[]    = $like;
				$score[]   = '(CASE WHEN ' . $col . ' LIKE %s THEN ' . (int) ( $w * 2 ) . ' ELSE 0 END)';
			}
			$where[] = '(' . implode( ' OR ', $clauses ) . ')';
		} else {
			$term_clauses = array();
			foreach ( $terms as $term ) {
				$alts   = WINGSUITE_AS_Engine::alternatives( $term );
				$clause = array();
				foreach ( $alts as $alt ) {
					$like = '% ' . $wpdb->esc_like( Wing_Suite_Pro_AS_Text::stem( mb_strtolower( $alt, 'UTF-8' ) ) ) . '%';
					foreach ( $cols as $col => $w ) {
						$clause[] = $col . ' LIKE %s';
						$bind[]   = $like;
						$score[]  = '(CASE WHEN ' . $col . ' LIKE %s THEN ' . (int) $w . ' ELSE 0 END)';
					}
				}
				if ( $clause ) {
					$term_clauses[] = '(' . implode( ' OR ', $clause ) . ')';
				}
			}
			if ( $term_clauses ) {
				$where[] = '(' . implode( $any ? ' OR ' : ' AND ', $term_clauses ) . ')';
			}
		}
		// Exact title first.
		$title_sql = ' ' . implode( ' ', array_map( array( 'Wing_Suite_Pro_AS_Text', 'stem' ), Wing_Suite_Pro_AS_Text::tokens( trim( $query, '"' ) ) ) ) . ' ';
		array_unshift( $score, '(CASE WHEN i.title = %s THEN 200 ELSE 0 END)' );
		$score_bind = array( $title_sql );
		// The score binds: the same LIKE patterns in the same order as the WHERE clauses above.
		$where_like = array();
		foreach ( $bind as $b ) {
			if ( is_string( $b ) && false !== strpos( $b, '%' ) ) {
				$where_like[] = $b;
			}
		}
		$score_bind = array_merge( $score_bind, $where_like );

		// Exclusions, visibility, stock.
		$excluded = array_filter( array_map( 'intval', preg_split( '/[\s,]+/', (string) $h::form_setting( $form, 'exclude_ids' ) ) ) );
		if ( $excluded ) {
			$where[] = 'p.ID NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%d' ) ) . ')';
			$bind    = array_merge( $bind, $excluded );
		}
		$tt_excluded = Wing_Suite_Pro_AS_Engine::term_taxonomy_ids( (array) $h::form_setting( $form, 'exclude_terms' ) );
		if ( $tt_excluded ) {
			$where[] = 'p.ID NOT IN (SELECT object_id FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $tt_excluded ), '%d' ) ) . '))';
			$bind    = array_merge( $bind, $tt_excluded );
		}
		if ( $filter && ! empty( $filter['tt_ids'] ) ) {
			$where[] = 'p.ID IN (SELECT object_id FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $filter['tt_ids'] ), '%d' ) ) . '))';
			$bind    = array_merge( $bind, $filter['tt_ids'] );
		}
		if ( Wing_Suite_Pro_AS::woo() && in_array( 'product', $types, true ) ) {
			$hidden = get_term_by( 'slug', 'exclude-from-search', 'product_visibility' );
			if ( $hidden && ! is_wp_error( $hidden ) ) {
				$where[] = 'p.ID NOT IN (SELECT object_id FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id = %d)';
				$bind[]  = (int) $hidden->term_taxonomy_id;
			}
			if ( $h::form_on( $form, 'woo_hide_out_of_stock' ) ) {
				$where[] = "p.ID NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_stock_status' AND meta_value = 'outofstock')";
			}
		}
		// Boosts.
		foreach ( Wing_Suite_Pro_AS_Engine::boosts( $form ) as $boost ) {
			$score[]      = $boost['sql'];
			$score_bind   = array_merge( $score_bind, $boost['bind'] );
		}

		$sql .= ' WHERE ' . implode( ' AND ', $where );
		if ( 'date' === $h::form_setting( $form, 'order' ) ) {
			$sql .= ' ORDER BY p.post_date DESC';
			$all_bind = $bind;
		} else {
			$sql .= ' ORDER BY (' . implode( ' + ', $score ) . ') DESC, p.post_date DESC';
			$all_bind = array_merge( $bind, $score_bind );
		}
		$sql       .= ' LIMIT %d';
		$all_bind[] = (int) $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders bound above; own table.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $all_bind ) ) );

		// Typo tolerance: nothing found, correct the words and try once more.
		if ( ! $ids && $allow_fuzzy && ! $exact && $h::form_on( $form, 'fuzzy' ) ) {
			$corrected = self::correct( $terms );
			if ( $corrected ) {
				$again = self::search( $form, $corrected['query'], $corrected['terms'], $limit, $args, false );
				if ( $again ) {
					self::$suggestion = $corrected['query'];
					return $again;
				}
			}
		}
		return $ids;
	}

	/** Correct the terms through the vocabulary; null when nothing changed. */
	private static function correct( $terms ) {
		global $wpdb;
		$changed = false;
		$out     = array();
		$words   = array();
		foreach ( $terms as $term ) {
			$word = is_array( $term ) ? (string) reset( $term ) : (string) $term;
			$word = mb_strtolower( $word, 'UTF-8' );
			$best = '';
			if ( mb_strlen( $word ) >= 3 ) {
				$prefix = '%' === $word ? '' : mb_substr( $word, 0, 2 );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT word, freq FROM ' . self::vocab_table() . ' WHERE sound = SOUNDEX(%s) OR word LIKE %s ORDER BY freq DESC LIMIT 60', $word, $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A );
				$max  = mb_strlen( $word ) < 5 ? 1 : 2;
				$best_d = 99;
				$best_f = 0;
				foreach ( (array) $rows as $r ) {
					if ( $r['word'] === $word ) {
						$best = '';
						break; // the word exists: not a typo, no correction
					}
					$d = levenshtein( $word, $r['word'] );
					if ( $d <= $max && ( $d < $best_d || ( $d === $best_d && (int) $r['freq'] > $best_f ) ) ) {
						$best   = $r['word'];
						$best_d = $d;
						$best_f = (int) $r['freq'];
					}
				}
			}
			if ( '' !== $best && $best !== $word ) {
				$changed = true;
				$out[]   = $best;
				$words[] = $best;
			} else {
				$out[]   = $term;
				$words[] = $word;
			}
		}
		if ( ! $changed ) {
			return null;
		}
		return array( 'terms' => Wing_Suite_Pro_AS_Text::expand( $out, true ), 'query' => implode( ' ', $words ) );
	}

	/** Autocomplete: the most frequent indexed words starting with the prefix. */
	public static function complete( $prefix, $limit = 6 ) {
		global $wpdb;
		$prefix = mb_strtolower( trim( (string) $prefix ), 'UTF-8' );
		if ( mb_strlen( $prefix ) < 2 ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, placeholders bound.
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT word FROM ' . self::vocab_table() . ' WHERE word LIKE %s AND word <> %s ORDER BY freq DESC LIMIT %d', $wpdb->esc_like( $prefix ) . '%', $prefix, (int) $limit ) );
	}
}
