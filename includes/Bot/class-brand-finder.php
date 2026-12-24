<?php
/**
 * Finds the brand taxonomy a shop uses, and the brands present inside a
 * category.
 *
 * WooCommerce has no single brand taxonomy: WooCommerce 9.6+ ships
 * `product_brand`, and before that every brand plugin invented its own. The
 * first registered candidate wins, and shops with none simply keep the old
 * behaviour of jumping straight to products.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Brand_Finder {

	/**
	 * Cache of the resolved taxonomy name for this request.
	 *
	 * @var string|null
	 */
	private static $taxonomy = null;

	/**
	 * The brand taxonomy in use, or an empty string when the shop has none.
	 *
	 * @return string
	 */
	public static function taxonomy() {
		if ( null !== self::$taxonomy ) {
			return self::$taxonomy;
		}

		$candidates = array(
			'product_brand',      // WooCommerce core (9.6+) and Perfect Brands.
			'pwb-brand',          // Perfect WooCommerce Brands (legacy slug).
			'yith_product_brand', // YITH.
			'berocket_brand',     // BeRocket.
			'pa_brand',           // Global attribute named "brand".
			'pa_brands',
			'brand',
		);

		/**
		 * Filter the brand taxonomies the bot looks for, in priority order.
		 *
		 * @param string[] $candidates Taxonomy names.
		 */
		$candidates = apply_filters( 'repleo_bot_brand_taxonomies', $candidates );

		self::$taxonomy = '';

		foreach ( $candidates as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				self::$taxonomy = $taxonomy;
				break;
			}
		}

		return self::$taxonomy;
	}

	/**
	 * Whether brand browsing can be offered at all.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return Repleo_Bot_Support_Options::is( 'brand_browsing' ) && '' !== self::taxonomy();
	}

	/**
	 * Brands that actually have published products inside a category.
	 *
	 * Counting real products matters: a brand term assigned to nothing but
	 * drafts would otherwise produce a button leading to an empty list.
	 *
	 * @param int $term_id product_cat term id.
	 * @param int $limit   Maximum number of brands to return.
	 * @return array<int,array{id:int,name:string,count:int}>
	 */
	public static function in_category( $term_id, $limit = 12 ) {
		$taxonomy = self::taxonomy();
		$term     = get_term( (int) $term_id, 'product_cat' );

		if ( '' === $taxonomy || ! $term || is_wp_error( $term ) ) {
			return array();
		}

		$cache_key = 'repleo_bot_brands_' . $term->term_id;
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$product_ids = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'posts_per_page'         => 400,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy'         => 'product_cat',
						'field'            => 'term_id',
						'terms'            => $term->term_id,
						'include_children' => true,
					),
				),
			)
		);

		if ( empty( $product_ids ) ) {
			set_transient( $cache_key, array(), HOUR_IN_SECONDS );

			return array();
		}

		$brands = array();

		foreach ( $product_ids as $product_id ) {
			$terms = wp_get_object_terms( $product_id, $taxonomy );

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $brand ) {
				if ( ! isset( $brands[ $brand->term_id ] ) ) {
					$brands[ $brand->term_id ] = array(
						'id'    => (int) $brand->term_id,
						'name'  => $brand->name,
						'count' => 0,
					);
				}

				$brands[ $brand->term_id ]['count']++;
			}
		}

		$brands = array_values( $brands );

		usort(
			$brands,
			static function ( $a, $b ) {
				if ( $a['count'] === $b['count'] ) {
					return strcmp( $a['name'], $b['name'] );
				}

				return $b['count'] - $a['count'];
			}
		);

		$brands = array_slice( $brands, 0, max( 1, (int) $limit ) );

		set_transient( $cache_key, $brands, HOUR_IN_SECONDS );

		return $brands;
	}

	/**
	 * Product ids for one brand inside one category.
	 *
	 * In-stock products come first ("instock" sorts before "onbackorder"
	 * and "outofstock"), newest first within each group.
	 *
	 * @param int $term_id  product_cat term id.
	 * @param int $brand_id Brand term id.
	 * @param int $limit    Maximum results.
	 * @param int $offset   Rows to skip (paging).
	 * @return int[]
	 */
	public static function products( $term_id, $brand_id, $limit = 4, $offset = 0 ) {
		$taxonomy = self::taxonomy();

		if ( '' === $taxonomy ) {
			return array();
		}

		return get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'posts_per_page'         => max( 1, (int) $limit ),
				'offset'                 => max( 0, (int) $offset ),
				'meta_key'               => '_stock_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'                => array(
					'meta_value' => 'ASC', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- in-stock products first, on one category page.
					'date'       => 'DESC',
					'ID'         => 'DESC',
				),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					'relation' => 'AND',
					array(
						'taxonomy'         => 'product_cat',
						'field'            => 'term_id',
						'terms'            => (int) $term_id,
						'include_children' => true,
					),
					array(
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => (int) $brand_id,
					),
				),
			)
		);
	}

	/**
	 * Clear the per-category brand cache. Hooked to product saves.
	 */
	public static function flush_cache() {
		global $wpdb;

		// The pattern carries no user input, but it is still passed through
		// prepare() with esc_like(): reviewers read the shape of a query, not
		// only its inputs, and an unprepared LIKE reads as unsafe either way.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_repleo_bot_brands_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_repleo_bot_brands_' ) . '%'
			)
		);
	}
}
