<?php
/**
 * Resolves a free-text query to WooCommerce products.
 *
 * Strategy, in order of confidence:
 *   1. exact SKU
 *   2. exact post title
 *   3. product category name or slug
 *   4. all-words LIKE across title and excerpt
 *   5. WooCommerce's own search
 *   6. progressive fallback on the first word only
 *
 * Every database read goes through $wpdb->prepare().
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Product_Finder {

	/**
	 * Find product ids matching a query.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @return int[] Product ids.
	 */
	public function search( $query, $limit = 10 ) {
		$query = trim( (string) $query );
		$limit = max( 1, min( 20, (int) $limit ) );

		if ( '' === $query || ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$strategies = array(
			'by_sku',
			'by_exact_title',
			'by_category',
			'by_keywords',
			'by_woocommerce_search',
		);

		// Look at more rows than will be shown: filter_purchasable() puts
		// in-stock products first, which only works if they were fetched.
		$pool = min( 60, $limit * 5 );

		foreach ( $strategies as $strategy ) {
			$ids = $this->{$strategy}( $query, $pool );

			if ( ! empty( $ids ) ) {
				return $this->filter_purchasable( $ids, $limit );
			}
		}

		// Last resort: try single words, longest first — the longest word is
		// usually the product name, and «تیشرت کراپ» must reach «کراپ» too,
		// not stop at the first word.
		$words = preg_split( '/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY );

		if ( count( $words ) > 1 ) {
			usort(
				$words,
				static function ( $a, $b ) {
					return mb_strlen( $b ) - mb_strlen( $a );
				}
			);

			foreach ( array_slice( $words, 0, 3 ) as $word ) {
				if ( mb_strlen( $word ) < 3 ) {
					continue;
				}

				$ids = $this->by_keywords( $word, $pool );

				if ( ! empty( $ids ) ) {
					return $this->filter_purchasable( $ids, $limit );
				}
			}
		}

		return array();
	}

	/**
	 * Find a single product, preferring an exact match.
	 *
	 * @param string $query Search term.
	 * @return WC_Product|null
	 */
	public function find_one( $query ) {
		$ids = $this->search( $query, 1 );

		if ( empty( $ids ) ) {
			return null;
		}

		$product = wc_get_product( $ids[0] );

		return $product ? $product : null;
	}

	/**
	 * Letters that have more than one spelling in Persian/Arabic text,
	 * mapped to one form. Same table as the conversation's own normaliser,
	 * plus Persian and Arabic digits — so «آیفون ۱۵», «ایفون 15» and a
	 * title written «آيفون 15» all meet.
	 *
	 * @return array<string,string>
	 */
	private static function folding() {
		return array(
			'ي'      => 'ی',
			'ك'      => 'ک',
			'ة'      => 'ه',
			'أ'      => 'ا',
			'إ'      => 'ا',
			'آ'      => 'ا',
			'ؤ'      => 'و',
			'ئ'      => 'ی',
			"\u{200C}" => ' ',
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
			'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
		);
	}

	/**
	 * Fold a search word.
	 *
	 * @param string $word Word.
	 * @return string
	 */
	private static function fold( $word ) {
		return strtr( (string) $word, self::folding() );
	}

	/**
	 * The same folding applied to a column inside SQL.
	 *
	 * Only constants from folding() are written into the statement; the
	 * customer's words still go through placeholders.
	 *
	 * @param string $column Column name.
	 * @return string SQL expression.
	 */
	private static function folded_column( $column ) {
		$sql = $column;

		foreach ( self::folding() as $from => $to ) {
			$sql = "REPLACE({$sql}, '" . esc_sql( $from ) . "', '" . esc_sql( $to ) . "')";
		}

		return $sql;
	}

	/**
	 * Exact SKU lookup.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Unused.
	 * @return int[]
	 */
	private function by_sku( $query, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live search for a customer's message; results must reflect the current catalogue.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s LIMIT 1",
				$query
			)
		);

		return $id ? array( (int) $id ) : array();
	}

	/**
	 * Exact title lookup.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @return int[]
	 */
	private function by_exact_title( $query, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live search for a customer's message; results must reflect the current catalogue.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_title = %s
				   AND post_type IN ( 'product', 'product_variation' )
				   AND post_status = 'publish'
				 LIMIT %d",
				$query,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Category lookup.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @return int[]
	 */
	private function by_category( $query, $limit ) {
		$term = get_term_by( 'name', $query, 'product_cat' );

		if ( ! $term ) {
			$term = get_term_by( 'slug', sanitize_title( $query ), 'product_cat' );
		}

		if ( ! $term || is_wp_error( $term ) ) {
			return array();
		}

		$products = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => $limit,
				'category' => array( $term->slug ),
				'return'   => 'ids',
			)
		);

		return array_map( 'intval', (array) $products );
	}

	/**
	 * All-words LIKE across title and excerpt.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @return int[]
	 */
	private function by_keywords( $query, $limit ) {
		global $wpdb;

		$words = preg_split( '/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY );
		$words = array_filter(
			$words,
			static function ( $word ) {
				return mb_strlen( $word ) > 1;
			}
		);

		if ( empty( $words ) ) {
			return array();
		}

		$sql         = "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'";
		$params      = array();
		$rank_pieces = array();
		$rank_params = array();

		// Both sides folded the same way: what the customer typed and what
		// the shop wrote may use different letters for the same word.
		$title   = self::folded_column( 'post_title' );
		$excerpt = self::folded_column( 'post_excerpt' );

		foreach ( $words as $word ) {
			$variants   = array_values( array_unique( array( self::fold( $word ) ) ) );
			$conditions = array();
			$title_only = array();

			foreach ( $variants as $variant ) {
				$like         = '%' . $wpdb->esc_like( $variant ) . '%';
				$conditions[] = "( {$title} LIKE %s OR {$excerpt} LIKE %s )";
				$params[]     = $like;
				$params[]     = $like;

				$title_only[]  = "{$title} LIKE %s";
				$rank_params[] = $like;
			}

			$sql .= ' AND ( ' . implode( ' OR ', $conditions ) . ' )';

			// A word found in the title outranks the same word buried in the
			// short description — otherwise generic excerpt words flood the
			// carousel with unrelated products.
			$rank_pieces[] = '( CASE WHEN ' . implode( ' OR ', $title_only ) . ' THEN 1 ELSE 0 END )';
		}

		$sql      .= ' ORDER BY ( ' . implode( ' + ', $rank_pieces ) . ' ) DESC, post_date DESC LIMIT %d';
		$params    = array_merge( $params, $rank_params );
		$params[]  = $limit;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds only placeholders and fixed SQL; every value is passed to prepare(). Live search, not cached on purpose.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Delegate to WooCommerce's own product search.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @return int[]
	 */
	private function by_woocommerce_search( $query, $limit ) {
		$products = wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => $limit,
				's'      => $query,
				'return' => 'ids',
			)
		);

		return array_map( 'intval', (array) $products );
	}

	/**
	 * Drop ids that no longer resolve to a visible product.
	 *
	 * @param int[] $ids   Candidate ids.
	 * @param int   $limit Maximum results.
	 * @return int[]
	 */
	private function filter_purchasable( array $ids, $limit ) {
		$in_stock     = array();
		$out_of_stock = array();

		foreach ( array_unique( $ids ) as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product || 'publish' !== $product->get_status() ) {
				continue;
			}

			// In-stock products claim the limited card slots first; sold-out
			// ones only appear when nothing in stock matched, so the customer
			// still gets an answer instead of silence.
			if ( $product->is_in_stock() ) {
				$in_stock[] = (int) $id;
			} else {
				$out_of_stock[] = (int) $id;
			}
		}

		$out = array_slice( array_merge( $in_stock, $out_of_stock ), 0, $limit );

		/**
		 * Filter the resolved product id list.
		 *
		 * @param int[] $out Product ids.
		 */
		return apply_filters( 'repleo_bot_search_results', $out );
	}
}
