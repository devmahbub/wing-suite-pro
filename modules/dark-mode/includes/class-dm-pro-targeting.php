<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Where dark mode is offered: everywhere (Free's behaviour), only on the
 * listed content, or everywhere except it. A page outside the rule is
 * "excluded" in Free's sense (WINGSUITE_DM_Helper::page_excluded()), so Free
 * prints nothing at all there: no config, no script, no switch. Decided per
 * request on the server, which is fine for page caches because it depends on
 * the URL only.
 *
 * Lists: pages, posts, posts in categories / with tags, WooCommerce products
 * and products in product categories. Archive pages of a listed term count as
 * that term's content; the shop page counts as products.
 */
class Wing_Suite_Pro_DM_Targeting {

	public function __construct() {
		add_filter( 'wingsuite_dm_page_excluded', array( $this, 'excluded' ) );
	}

	public function excluded( $excluded ) {
		if ( $excluded ) {
			return true;
		}
		$mode = (string) Wing_Suite_Pro_DM::get( 'target_mode', 'all' );
		if ( 'only' !== $mode && 'except' !== $mode ) {
			return false;
		}
		$matches = $this->matches();
		return 'only' === $mode ? ! $matches : $matches;
	}

	/** Does the current request fall under the lists? */
	private function matches() {
		$ids = function ( $key ) {
			return array_filter( array_map( 'intval', (array) Wing_Suite_Pro_DM::get( $key, array() ) ) );
		};
		$pages    = $ids( 'target_pages' );
		$posts    = $ids( 'target_posts' );
		$cats     = $ids( 'target_categories' );
		$tags     = $ids( 'target_tags' );
		$products = $ids( 'target_products' );
		$pcats    = $ids( 'target_product_cats' );

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( ! $post instanceof WP_Post ) {
				return false;
			}
			$id = (int) $post->ID;
			if ( in_array( $id, $pages, true ) || in_array( $id, $posts, true ) || in_array( $id, $products, true ) ) {
				return true;
			}
			if ( $cats && has_category( $cats, $post ) ) {
				return true;
			}
			if ( $tags && has_tag( $tags, $post ) ) {
				return true;
			}
			if ( $pcats && 'product' === $post->post_type && has_term( $pcats, 'product_cat', $post ) ) {
				return true;
			}
			return false;
		}
		if ( is_category() && $cats ) {
			return in_array( (int) get_queried_object_id(), $cats, true );
		}
		if ( is_tag() && $tags ) {
			return in_array( (int) get_queried_object_id(), $tags, true );
		}
		if ( is_tax( 'product_cat' ) && $pcats ) {
			return in_array( (int) get_queried_object_id(), $pcats, true );
		}
		if ( function_exists( 'is_shop' ) && is_shop() && ( $products || $pcats ) ) {
			return true;
		}
		if ( is_home() && $posts && ! is_front_page() ) {
			return true;
		}
		return false;
	}
}
