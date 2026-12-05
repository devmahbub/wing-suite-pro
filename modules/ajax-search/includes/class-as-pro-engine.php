<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Hooks into Free's search engine.
 *
 *  - wingsuite_search_terms     stop words out, synonyms in (and stems when
 *                               the index answers)
 *  - wingsuite_search_post_ids  the index path (Wing_Suite_Pro_AS_Index)
 *  - wingsuite_search_sql       the posts-table path, extended: any-word
 *                               matching, exact phrase, custom fields, product
 *                               attributes, variations, brands, codes, excluded
 *                               terms, boosts, the quick filter in use
 *  - wingsuite_search_results   users as a group, the "did you mean" text
 *  - wingsuite_search_item      image source, add to cart
 *
 * Everything added to the SQL is an EXISTS (...) sub-query inside the term
 * clause, so Free's statement needs no GROUP BY and a post never repeats.
 */
class Wing_Suite_Pro_AS_Engine {

	public function __construct() {
		add_filter( 'wingsuite_search_terms', array( $this, 'terms' ), 10, 4 );
		add_filter( 'wingsuite_search_post_ids', array( $this, 'post_ids' ), 10, 6 );
		add_filter( 'wingsuite_search_sql', array( $this, 'sql' ), 10, 5 );
		add_filter( 'wingsuite_search_results', array( $this, 'results' ), 10, 4 );
		add_filter( 'wingsuite_search_item', array( $this, 'item' ), 10, 3 );
		add_action( 'pre_get_posts', array( $this, 'results_page_filter' ), 20 );
	}

	public function terms( $terms, $query, $form, $args ) {
		$index = Wing_Suite_Pro_AS_Index::ready();
		return Wing_Suite_Pro_AS_Text::expand( $terms, $index && Wing_Suite_Pro_AS::on( $form, 'stemming' ) );
	}

	public function post_ids( $ids, $form, $query, $terms, $limit, $args ) {
		if ( null !== $ids || ! Wing_Suite_Pro_AS_Index::enabled() ) {
			return $ids;
		}
		// Not complete, or built for other settings: the posts-table search answers
		// meanwhile (complete results, only slower) and a rebuild is started.
		if ( ! Wing_Suite_Pro_AS_Index::ready() ) {
			Wing_Suite_Pro_AS_Index::maybe_rebuild();
			return $ids;
		}
		Wing_Suite_Pro_AS_Index::$suggestion = '';
		return Wing_Suite_Pro_AS_Index::search( $form, $query, $terms, $limit, $args );
	}

	/* ---------------------------------------------------------------- shared lookups */

	/** Brand taxonomies of WooCommerce and the common brand plugins. */
	public static function brand_taxonomies() {
		/**
		 * The taxonomies "Search brands" covers.
		 *
		 * @param string[] $taxonomies
		 */
		return array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'wingsuite_pro_search_brand_taxonomies', array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'product_brands', 'berocket_brand' ) ) ) ) );
	}

	/** The meta keys GTIN / UPC / EAN / ISBN codes are stored under (WooCommerce's own field is read through the product). */
	public static function code_meta_keys() {
		/**
		 * The custom field keys "Search GTIN, UPC, EAN, ISBN" covers.
		 *
		 * @param string[] $keys
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'wingsuite_pro_search_code_meta_keys', array( '_wc_gtin', '_gtin', '_ean', '_upc', '_isbn', 'hwp_product_gtin', '_wpm_gtin_code' ) ) ) ) );
	}

	/** Public taxonomies whose term names find their posts: not attributes, not brands (each has its own switch). */
	public static function name_taxonomies( $types ) {
		$out    = array();
		$brands = self::brand_taxonomies();
		foreach ( get_object_taxonomies( (array) $types, 'objects' ) as $tax ) {
			if ( empty( $tax->public ) || 'post_format' === $tax->name || 0 === strpos( $tax->name, 'pa_' ) || in_array( $tax->name, $brands, true ) ) {
				continue;
			}
			$out[] = $tax->name;
		}
		return $out;
	}

	/** A quick filter row of a form by its key (f0, f1, …) → [ post_types, tt_ids ] or null. */
	public static function filter_for( $form, $key ) {
		if ( ! preg_match( '/^f(\d+)$/', (string) $key, $m ) ) {
			return null;
		}
		$rows = array_values( (array) Wing_Suite_Pro_AS::setting( $form, 'filters' ) );
		$i    = (int) $m[1];
		if ( ! isset( $rows[ $i ] ) || ! is_array( $rows[ $i ] ) ) {
			return null;
		}
		$row    = $rows[ $i ];
		$tt_ids = array();
		$tax    = isset( $row['taxonomy'] ) ? sanitize_key( $row['taxonomy'] ) : '';
		if ( $tax && taxonomy_exists( $tax ) ) {
			$slug = isset( $row['term'] ) ? sanitize_title( $row['term'] ) : '';
			if ( '' !== $slug ) {
				$term = get_term_by( 'slug', $slug, $tax );
				if ( $term && ! is_wp_error( $term ) ) {
					$tt_ids[] = (int) $term->term_taxonomy_id;
				}
			} else {
				$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => true, 'fields' => 'tt_ids' ) );
				if ( ! is_wp_error( $terms ) ) {
					$tt_ids = array_map( 'intval', (array) $terms );
				}
			}
		}
		return array(
			'post_types' => array_values( array_filter( array_map( 'sanitize_key', (array) ( isset( $row['post_types'] ) ? $row['post_types'] : array() ) ) ) ),
			'tt_ids'     => $tt_ids,
		);
	}

	/** term ids → term_taxonomy ids. */
	public static function term_taxonomy_ids( $term_ids ) {
		$out = array();
		foreach ( array_filter( array_map( 'intval', (array) $term_ids ) ) as $id ) {
			$term = get_term( $id );
			if ( $term && ! is_wp_error( $term ) ) {
				$out[] = (int) $term->term_taxonomy_id;
			}
		}
		return $out;
	}

	/** The boost rules of a form as score fragments with bindings. */
	public static function boosts( $form ) {
		global $wpdb;
		$out = array();
		foreach ( (array) Wing_Suite_Pro_AS::setting( $form, 'boost_rules' ) as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['value'] ) || '' === trim( (string) $rule['value'] ) ) {
				continue;
			}
			$points = max( -100, min( 100, (int) ( isset( $rule['boost'] ) ? $rule['boost'] : 0 ) ) );
			if ( 0 === $points ) {
				continue;
			}
			$kind  = isset( $rule['kind'] ) ? $rule['kind'] : 'post_type';
			$value = trim( (string) $rule['value'] );
			if ( 'post' === $kind ) {
				$out[] = array( 'sql' => '(CASE WHEN p.ID = %d THEN ' . $points . ' ELSE 0 END)', 'bind' => array( (int) $value ) );
			} elseif ( 'term' === $kind && false !== strpos( $value, ':' ) ) {
				list( $tax, $slug ) = explode( ':', $value, 2 );
				$term = taxonomy_exists( sanitize_key( $tax ) ) ? get_term_by( 'slug', sanitize_title( $slug ), sanitize_key( $tax ) ) : null;
				if ( $term && ! is_wp_error( $term ) ) {
					$out[] = array( 'sql' => '(CASE WHEN EXISTS (SELECT 1 FROM ' . $wpdb->term_relationships . ' btr WHERE btr.object_id = p.ID AND btr.term_taxonomy_id = %d) THEN ' . $points . ' ELSE 0 END)', 'bind' => array( (int) $term->term_taxonomy_id ) );
				}
			} else {
				$out[] = array( 'sql' => '(CASE WHEN p.post_type = %s THEN ' . $points . ' ELSE 0 END)', 'bind' => array( sanitize_key( $value ) ) );
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------- the posts-table path */

	public function sql( $parts, $form, $query, $terms, $args ) {
		global $wpdb;
		$h      = 'Wing_Suite_Pro_AS';
		$fields = $parts['fields'];
		$col    = $parts['columns'];
		$types  = $parts['types'];
		$woo    = $h::woo() && in_array( 'product', $types, true );

		if ( 'any' === $h::setting( $form, 'match_mode' ) ) {
			$parts['glue'] = 'OR';
		}

		// Extra places a term may match, each an EXISTS (...) with one LIKE binding.
		$extra = array();
		$keys  = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $h::setting( $form, 'meta_keys' ) ) as $k ) {
			$k = trim( $k );
			if ( '' !== $k ) {
				$keys[] = $k;
			}
		}
		if ( $keys ) {
			$conds = array();
			$kb    = array();
			foreach ( $keys as $k ) {
				if ( '*' === substr( $k, -1 ) ) {
					$conds[] = 'pm.meta_key LIKE %s';
					$kb[]    = $wpdb->esc_like( rtrim( $k, '*' ) ) . '%';
				} else {
					$conds[] = 'pm.meta_key = %s';
					$kb[]    = $k;
				}
			}
			$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' pm WHERE pm.post_id = p.ID AND (' . implode( ' OR ', $conds ) . ') AND pm.meta_value LIKE %s)', 'pre' => $kb );
		}
		if ( $h::on( $form, 'search_term_names' ) ) {
			$taxes = self::name_taxonomies( $types );
			if ( $taxes ) {
				$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->term_relationships . ' ntr INNER JOIN ' . $wpdb->term_taxonomy . ' ntt ON ntt.term_taxonomy_id = ntr.term_taxonomy_id AND ntt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxes ), '%s' ) ) . ') INNER JOIN ' . $wpdb->terms . ' nt ON nt.term_id = ntt.term_id WHERE ntr.object_id = p.ID AND nt.name LIKE %s)', 'pre' => $taxes );
			}
		}
		if ( $woo && $h::on( $form, 'woo_attributes' ) ) {
			$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->term_relationships . ' atr INNER JOIN ' . $wpdb->term_taxonomy . " att ON att.term_taxonomy_id = atr.term_taxonomy_id AND att.taxonomy LIKE 'pa\\_%' INNER JOIN " . $wpdb->terms . ' at ON at.term_id = att.term_id WHERE atr.object_id = p.ID AND at.name LIKE %s)', 'pre' => array() );
			$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . " pa WHERE pa.post_id = p.ID AND pa.meta_key = '_product_attributes' AND pa.meta_value LIKE %s)", 'pre' => array() );
		}
		if ( $woo && $h::on( $form, 'woo_variations' ) ) {
			$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->posts . ' v INNER JOIN ' . $wpdb->postmeta . " vm ON vm.post_id = v.ID WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish' AND (vm.meta_key = '_sku' OR vm.meta_key LIKE 'attribute\\_%') AND vm.meta_value LIKE %s)", 'pre' => array() );
		}
		if ( $woo && $h::on( $form, 'woo_brands' ) ) {
			$brand_taxes = self::brand_taxonomies();
			if ( $brand_taxes ) {
				$extra[] = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->term_relationships . ' btr INNER JOIN ' . $wpdb->term_taxonomy . ' btt ON btt.term_taxonomy_id = btr.term_taxonomy_id AND btt.taxonomy IN (' . implode( ',', array_fill( 0, count( $brand_taxes ), '%s' ) ) . ') INNER JOIN ' . $wpdb->terms . ' bt ON bt.term_id = btt.term_id WHERE btr.object_id = p.ID AND bt.name LIKE %s)', 'pre' => $brand_taxes );
			}
		}
		if ( $woo && $h::on( $form, 'woo_gtin' ) ) {
			$code_keys = array_merge( array( '_global_unique_id' ), self::code_meta_keys() );
			$extra[]   = array( 'sql' => 'EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' gm WHERE gm.post_id = p.ID AND gm.meta_key IN (' . implode( ',', array_fill( 0, count( $code_keys ), '%s' ) ) . ') AND gm.meta_value LIKE %s)', 'pre' => $code_keys );
		}

		$exact = $h::on( $form, 'exact_match' ) || ( strlen( $query ) > 2 && '"' === $query[0] && '"' === substr( $query, -1 ) );
		if ( $exact ) {
			// One clause for the whole phrase instead of one per word.
			$phrase = '%' . $wpdb->esc_like( trim( $query, '"' ) ) . '%';
			$clause = array();
			$bind   = array();
			foreach ( $fields as $f ) {
				$clause[] = $col[ $f ] . ' LIKE %s';
				$bind[]   = $phrase;
			}
			foreach ( $extra as $e ) {
				$clause[] = $e['sql'];
				$bind     = array_merge( $bind, $e['pre'], array( $phrase ) );
			}
			$parts['term_clauses'] = array( '(' . implode( ' OR ', $clause ) . ')' );
			$parts['term_bind']    = $bind;
		} elseif ( $extra ) {
			// Add the extra places to every term clause, with their bindings right after that term's.
			$clauses = array();
			$bind    = array();
			$offset  = 0;
			foreach ( $parts['term_clauses'] as $i => $clause ) {
				$own       = substr_count( $clause, '%s' );
				$term_bind = array_slice( $parts['term_bind'], $offset, $own );
				$offset   += $own;
				$more      = array();
				foreach ( WINGSUITE_AS_Engine::alternatives( $terms[ $i ] ) as $alt ) {
					$like = '%' . $wpdb->esc_like( $alt ) . '%';
					foreach ( $extra as $e ) {
						$more[]    = $e['sql'];
						$term_bind = array_merge( $term_bind, $e['pre'], array( $like ) );
					}
				}
				$clauses[] = $more ? substr( $clause, 0, -1 ) . ' OR ' . implode( ' OR ', $more ) . ')' : $clause;
				$bind      = array_merge( $bind, $term_bind );
			}
			$parts['term_clauses'] = $clauses;
			$parts['term_bind']    = $bind;
			// Score: a hit in the extra places counts as a meta match.
			foreach ( $terms as $term ) {
				foreach ( WINGSUITE_AS_Engine::alternatives( $term ) as $alt ) {
					$like = '%' . $wpdb->esc_like( $alt ) . '%';
					foreach ( $extra as $e ) {
						$parts['score'][]    = '(CASE WHEN ' . $e['sql'] . ' THEN ' . (int) $parts['weights']['meta'] . ' ELSE 0 END)';
						$parts['score_bind'] = array_merge( $parts['score_bind'], $e['pre'], array( $like ) );
					}
				}
			}
		}

		// Excluded terms.
		$tt = self::term_taxonomy_ids( (array) $h::setting( $form, 'exclude_terms' ) );
		if ( $tt ) {
			$parts['where'][]    = 'p.ID NOT IN (SELECT object_id FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $tt ), '%d' ) ) . '))';
			$parts['where_bind'] = array_merge( $parts['where_bind'], $tt );
		}
		// The quick filter in use.
		$filter = self::filter_for( $form, isset( $args['filter'] ) ? $args['filter'] : '' );
		if ( $filter ) {
			if ( ! empty( $filter['post_types'] ) ) {
				$parts['where'][]    = 'p.post_type IN (' . implode( ',', array_fill( 0, count( $filter['post_types'] ), '%s' ) ) . ')';
				$parts['where_bind'] = array_merge( $parts['where_bind'], $filter['post_types'] );
			}
			if ( ! empty( $filter['tt_ids'] ) ) {
				$parts['where'][]    = 'p.ID IN (SELECT object_id FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $filter['tt_ids'] ), '%d' ) ) . '))';
				$parts['where_bind'] = array_merge( $parts['where_bind'], $filter['tt_ids'] );
			}
		}
		// Boosts (only with a score).
		if ( ! empty( $parts['score'] ) ) {
			foreach ( self::boosts( $form ) as $boost ) {
				$parts['score'][]    = $boost['sql'];
				$parts['score_bind'] = array_merge( $parts['score_bind'], $boost['bind'] );
			}
		}
		return $parts;
	}

	/* ---------------------------------------------------------------- results */

	public function results( $result, $form, $query, $args ) {
		if ( '' !== Wing_Suite_Pro_AS_Index::$suggestion && Wing_Suite_Pro_AS_Index::$suggestion !== $query ) {
			$result['suggestion'] = Wing_Suite_Pro_AS_Index::$suggestion;
		}
		if ( Wing_Suite_Pro_AS::on( $form, 'search_users' ) && mb_strlen( $query ) >= 2 ) {
			$users = get_users( array(
				'search'         => '*' . esc_attr( $query ) . '*',
				'search_columns' => array( 'display_name', 'user_login', 'user_nicename' ),
				'number'         => 5,
				'has_published_posts' => true,
				'fields'         => array( 'ID', 'display_name' ),
			) );
			$items = array();
			foreach ( (array) $users as $u ) {
				$items[] = array(
					'id'        => (int) $u->ID,
					'kind'      => 'term',
					'type'      => 'user',
					'typeLabel' => __( 'Author', 'wing-suite-pro' ),
					'title'     => $u->display_name,
					'url'       => get_author_posts_url( (int) $u->ID ),
					'count'     => count_user_posts( (int) $u->ID, 'post', true ),
					'image'     => get_avatar_url( (int) $u->ID, array( 'size' => 64 ) ),
				);
			}
			if ( $items ) {
				$result['groups'][] = array( 'key' => 'users', 'label' => __( 'Authors', 'wing-suite-pro' ), 'items' => $items );
				$result['total']   += count( $items );
			}
		}
		// A quick filter limited to post types: term suggestions of taxonomies those
		// types do not use would contradict the tab ("Articles" listing a product category).
		$filter = self::filter_for( $form, isset( $args['filter'] ) ? $args['filter'] : '' );
		if ( $filter && ! empty( $filter['post_types'] ) ) {
			$kept = array();
			foreach ( $result['groups'] as $group ) {
				if ( 0 === strpos( (string) $group['key'], 'tax:' ) ) {
					$tax = get_taxonomy( substr( $group['key'], 4 ) );
					if ( ! $tax || ! array_intersect( (array) $tax->object_type, $filter['post_types'] ) ) {
						$result['total'] -= count( $group['items'] );
						continue;
					}
				}
				$kept[] = $group;
			}
			$result['groups'] = $kept;
			$result['total']  = max( 0, (int) $result['total'] );
		}
		if ( ! empty( $args['filter'] ) && ! empty( $result['viewAll'] ) ) {
			$result['viewAll'] = add_query_arg( 'wsf', sanitize_key( $args['filter'] ), $result['viewAll'] );
		}
		return $result;
	}

	/** The theme's results page with a quick filter (?wsf=f0): the same restriction. */
	public function results_page_filter( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() || empty( $_GET['wss'] ) || empty( $_GET['wsf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public search request.
			return;
		}
		$form = WINGSUITE_AS_Helper::form( (int) $_GET['wss'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $form ) {
			return;
		}
		$filter = self::filter_for( $form, sanitize_key( wp_unslash( $_GET['wsf'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $filter ) {
			return;
		}
		if ( ! empty( $filter['post_types'] ) ) {
			$query->set( 'post_type', $filter['post_types'] );
		}
		if ( ! empty( $filter['tt_ids'] ) ) {
			$tax_query   = (array) $query->get( 'tax_query' );
			$by_tax      = array();
			foreach ( $filter['tt_ids'] as $tt ) {
				$term = get_term_by( 'term_taxonomy_id', $tt );
				if ( $term && ! is_wp_error( $term ) ) {
					$by_tax[ $term->taxonomy ][] = (int) $term->term_id;
				}
			}
			foreach ( $by_tax as $tax => $ids ) {
				$tax_query[] = array( 'taxonomy' => $tax, 'field' => 'term_id', 'terms' => $ids );
			}
			$query->set( 'tax_query', $tax_query );
		}
	}

	/* ---------------------------------------------------------------- items */

	public function item( $item, $post, $form ) {
		$h = 'Wing_Suite_Pro_AS';
		// Image source.
		if ( array_key_exists( 'image', $item ) && '' === $item['image'] ) {
			$source = (string) $h::setting( $form, 'image_source' );
			if ( 'first' === $source && preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
				$item['image'] = esc_url_raw( $m[1] );
			} elseif ( 'gallery' === $source && $h::woo() && 'product' === $post->post_type ) {
				$product = wc_get_product( $post );
				$ids     = $product ? $product->get_gallery_image_ids() : array();
				if ( $ids ) {
					$url = wp_get_attachment_image_url( (int) $ids[0], 'woocommerce_gallery_thumbnail' );
					if ( $url ) {
						$item['image'] = $url;
					}
				}
			}
		}
		// Add to cart.
		if ( $h::woo() && 'product' === $post->post_type && $h::on( $form, 'add_to_cart' ) ) {
			$product = wc_get_product( $post );
			if ( $product && $product->is_purchasable() ) {
				if ( $product->is_type( 'simple' ) && $product->is_in_stock() ) {
					$item['cart'] = sprintf(
						'<a href="%s" data-quantity="1" data-product_id="%d" data-product_sku="%s" class="button product_type_simple add_to_cart_button ajax_add_to_cart wingsuite-search__cart-btn" rel="nofollow" aria-label="%s">%s</a>',
						esc_url( $product->add_to_cart_url() ),
						(int) $product->get_id(),
						esc_attr( $product->get_sku() ),
						esc_attr( $product->add_to_cart_description() ),
						esc_html( $product->add_to_cart_text() )
					);
				} elseif ( ! $product->is_type( 'simple' ) ) {
					$item['cart'] = '<a href="' . esc_url( get_permalink( $post ) ) . '" class="button wingsuite-search__cart-btn wingsuite-search__cart-btn--options">' . esc_html( $product->add_to_cart_text() ) . '</a>';
				}
			}
		}
		return $item;
	}
}
