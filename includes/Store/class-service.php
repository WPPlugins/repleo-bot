<?php
/**
 * Everything the Store API can do, expressed as plain arrays.
 *
 * This class deliberately contains no HTTP and no messenger formatting. It is
 * a thin adapter over the classes the Bale and Telegram bot already uses —
 * Repleo_Bot_Bot_Product_Finder, Repleo_Bot_Bot_Cart_Store, Repleo_Bot_Bot_Profile_Store and
 * Repleo_Bot_Bot_Checkout_Service — so a cart built from Instagram behaves exactly
 * like a cart built from Telegram, and an order created from either one is an
 * ordinary WooCommerce order.
 *
 * Carts are keyed by platform + chat id, so "instagram" carts never collide
 * with "telegram" carts even for the same person.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Store_Service {

	/**
	 * Cart storage.
	 *
	 * @var Repleo_Bot_Bot_Cart_Store
	 */
	private $cart;

	/**
	 * Profile storage.
	 *
	 * @var Repleo_Bot_Bot_Profile_Store
	 */
	private $profiles;

	/**
	 * Product search.
	 *
	 * @var Repleo_Bot_Bot_Product_Finder
	 */
	private $finder;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->cart     = new Repleo_Bot_Bot_Cart_Store();
		$this->profiles = new Repleo_Bot_Bot_Profile_Store();
		$this->finder   = new Repleo_Bot_Bot_Product_Finder();
	}

	/* ---------------------------------------------------------------------
	 * Shared helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Platforms that may own a remote cart.
	 *
	 * Telegram and Bale are included so a shop can be driven through the
	 * Store API for those too — useful for testing, and for the pull-mode
	 * fallback where Repleo relays a messenger the site cannot reach.
	 *
	 * @return string[]
	 */
	public static function platforms() {
		/**
		 * Filter the platforms the Store API accepts.
		 *
		 * @param string[] $platforms Platform slugs.
		 */
		return apply_filters(
			'repleo_bot_store_platforms',
			array( 'instagram', 'whatsapp', 'telegram', 'bale', 'rubika', 'web' )
		);
	}

	/**
	 * Normalise a platform slug, falling back to Instagram.
	 *
	 * @param string $platform Raw value.
	 * @return string
	 */
	public static function normalise_platform( $platform ) {
		$platform = sanitize_key( (string) $platform );

		return in_array( $platform, self::platforms(), true ) ? $platform : 'instagram';
	}

	/**
	 * Normalise a language code.
	 *
	 * @param string $lang Raw value.
	 * @return string
	 */
	public static function normalise_lang( $lang ) {
		$lang      = sanitize_key( (string) $lang );
		$available = Repleo_Bot_Core_I18n::languages();

		if ( in_array( $lang, $available, true ) ) {
			return $lang;
		}

		$configured = sanitize_key( (string) Repleo_Bot_Support_Options::get( 'reply_language', 'fa' ) );

		return in_array( $configured, $available, true ) ? $configured : Repleo_Bot_Core_I18n::FALLBACK;
	}

	/**
	 * Whether WooCommerce is usable in this request.
	 *
	 * @return bool
	 */
	private function shop_ready() {
		return function_exists( 'wc_get_product' ) && Repleo_Bot_WooCommerce_Bootstrap::is_active();
	}

	/**
	 * Uniform "no shop" error.
	 *
	 * @return WP_Error
	 */
	private function no_shop() {
		return new WP_Error(
			'bcp_store_no_woocommerce',
			__( 'WooCommerce is not active on this site.', 'repleo-bot' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Format an amount the same way the chat cards do.
	 *
	 * @param float|string $amount Raw amount.
	 * @return string
	 */
	public function format_price( $amount ) {
		$amount = (float) $amount;
		$suffix = trim( (string) Repleo_Bot_Support_Options::get( 'currency_suffix' ) );

		if ( '' !== $suffix ) {
			return number_format_i18n( $amount ) . ' ' . $suffix;
		}

		if ( function_exists( 'wc_price' ) ) {
			return wp_strip_all_tags( html_entity_decode( wc_price( $amount ), ENT_QUOTES, 'UTF-8' ) );
		}

		return number_format_i18n( $amount );
	}

	/**
	 * Translate a catalogue string.
	 *
	 * @param string $key  Catalogue key.
	 * @param string $lang Language.
	 * @param mixed  ...$args sprintf arguments.
	 * @return string
	 */
	private function t( $key, $lang, ...$args ) {
		return Repleo_Bot_Core_I18n::t( $key, $lang, ...$args );
	}

	/**
	 * Human readable label for a variation.
	 *
	 * @param array $variation Variation array.
	 * @return string
	 */
	private function variation_label( array $variation ) {
		$names = array();

		foreach ( (array) $variation['attributes'] as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$taxonomy = str_replace( 'attribute_', '', $key );
			$term     = get_term_by( 'slug', $value, $taxonomy );

			$names[] = ( $term && ! is_wp_error( $term ) )
				? $term->name
				: urldecode( str_replace( '-', ' ', $value ) );
		}

		return empty( $names ) ? __( 'Default', 'repleo-bot' ) : implode( ' / ', $names );
	}

	/**
	 * Main image URL for a product, falling back to its parent.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $size    Image size.
	 * @return string
	 */
	private function image_url( $product, $size = 'full' ) {
		$image_id = $product->get_image_id();

		if ( ! $image_id && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent ) {
				$image_id = $parent->get_image_id();
			}
		}

		if ( ! $image_id ) {
			return '';
		}

		if ( 'full' === $size ) {
			return (string) wp_get_attachment_url( $image_id );
		}

		$src = wp_get_attachment_image_src( $image_id, $size );

		return $src ? (string) $src[0] : (string) wp_get_attachment_url( $image_id );
	}

	/**
	 * A cache-busting fingerprint for a product's main image.
	 *
	 * Repleo mirrors product pictures on its own storage before handing them
	 * to Meta — an Iranian shop is not an origin Meta can reliably fetch
	 * from. This value changes whenever the picture or the product does, and
	 * is the mirror's cache key.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private function image_version( $product ) {
		$modified = $product->get_date_modified();
		$stamp    = $modified ? $modified->getTimestamp() : 0;

		return md5( $this->image_url( $product, 'full' ) . '|' . $stamp );
	}

	/**
	 * Turn a product into the array the Repleo side renders from.
	 *
	 * `image_version` exists so Repleo can cache a mirrored copy of the
	 * picture on its own CDN — Meta has to be able to fetch product images,
	 * and a shop hosted inside Iran is not a reliable origin for that. When
	 * the version changes, the mirror is refreshed.
	 *
	 * @param WC_Product $product        Product.
	 * @param bool       $with_variations Include the variation list.
	 * @param string     $lang           Language.
	 * @return array
	 */
	public function product_payload( $product, $with_variations = true, $lang = 'fa' ) {
		$price = $product->get_price();

		$payload = array(
			'id'            => (int) $product->get_id(),
			'parent_id'     => (int) $product->get_parent_id(),
			'type'          => (string) $product->get_type(),
			'sku'           => (string) $product->get_sku(),
			'name'          => wp_strip_all_tags( $product->get_name() ),
			'summary'       => wp_strip_all_tags( wp_trim_words( $product->get_short_description(), 24, '…' ) ),
			'price'         => (float) $price,
			'price_display' => '' === $price ? '' : $this->format_price( $price ),
			'regular_price' => (float) $product->get_regular_price(),
			'sale_price'    => (float) $product->get_sale_price(),
			'on_sale'       => (bool) $product->is_on_sale(),
			'currency'      => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'in_stock'      => (bool) $product->is_in_stock(),
			'purchasable'   => (bool) $product->is_purchasable(),
			'stock_qty'     => null === $product->get_stock_quantity() ? null : (int) $product->get_stock_quantity(),
			'permalink'     => (string) $product->get_permalink(),
			'image'         => $this->image_url( $product, 'full' ),
			'image_thumb'   => $this->image_url( $product, 'woocommerce_thumbnail' ),
			'image_version' => $this->image_version( $product ),
			'gallery_count' => count( (array) $product->get_gallery_image_ids() ),
			'categories'    => array(),
			'variations'    => array(),
		);

		// Variations carry no categories of their own; they belong to the parent.
		$category_source = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms           = get_the_terms( (int) $category_source, 'product_cat' );

		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$payload['categories'][] = array(
					'id'   => (int) $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				);
			}
		}

		if ( $with_variations && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $variation ) {
				$variation_id = (int) $variation['variation_id'];
				$image        = empty( $variation['image']['url'] ) ? '' : (string) $variation['image']['url'];

				$payload['variations'][] = array(
					'id'            => $variation_id,
					'label'         => $this->variation_label( $variation ),
					'price'         => (float) $variation['display_price'],
					'price_display' => $this->format_price( $variation['display_price'] ),
					'in_stock'      => ! empty( $variation['is_in_stock'] ),
					'purchasable'   => ! empty( $variation['is_purchasable'] ),
					'image'         => '' !== $image ? $image : $payload['image'],
					'sku'           => isset( $variation['sku'] ) ? (string) $variation['sku'] : '',
				);
			}
		}

		/**
		 * Filter a product payload before it leaves the site.
		 *
		 * @param array      $payload Payload.
		 * @param WC_Product $product Product.
		 * @param string     $lang    Language.
		 */
		return apply_filters( 'repleo_bot_store_product_payload', $payload, $product, $lang );
	}

	/* ---------------------------------------------------------------------
	 * Diagnostics
	 * ------------------------------------------------------------------ */

	/**
	 * Handshake. Repleo calls this to confirm the link before showing the
	 * shop owner a green light, and to learn what the site supports.
	 *
	 * @return array
	 */
	public function ping() {
		$active = array();

		foreach ( Repleo_Bot_API_Client_Factory::platforms() as $platform ) {
			if ( Repleo_Bot_API_Client_Factory::is_active( $platform ) ) {
				$active[] = $platform;
			}
		}

		return array(
			'plugin_version'    => REPLEO_BOT_VERSION,
			'store_api_version' => Repleo_Bot_Store_Rest_Controller::API_VERSION,
			'site'              => home_url( '/' ),
			'site_name'         => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'woocommerce'       => $this->shop_ready(),
			'wc_version'        => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'currency'          => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'currency_suffix'   => (string) Repleo_Bot_Support_Options::get( 'currency_suffix' ),
			'language'          => (string) Repleo_Bot_Support_Options::get( 'reply_language', 'fa' ),
			'collect_address'   => Repleo_Bot_Support_Options::is( 'checkout_collect' ),
			'cart_lifetime'     => (int) Repleo_Bot_Support_Options::get( 'cart_lifetime_hours', 24 ),
			'results_limit'     => (int) Repleo_Bot_Support_Options::get( 'results_limit', 4 ),
			'native_messengers' => $active,
			'platforms'         => self::platforms(),
			'time'              => time(),
		);
	}

	/* ---------------------------------------------------------------------
	 * Catalogue
	 * ------------------------------------------------------------------ */

	/**
	 * Search the catalogue.
	 *
	 * @param string $query Search term.
	 * @param int    $limit Maximum results.
	 * @param string $lang  Language.
	 * @return array|WP_Error
	 */
	public function search( $query, $limit, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$query = trim( (string) $query );

		if ( '' === $query ) {
			return new WP_Error(
				'bcp_store_empty_query',
				__( 'No search term was supplied.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		// Ten is the hard ceiling on an Instagram carousel.
		$limit = max( 1, min( 10, (int) $limit ) );
		$ids   = $this->finder->search( $query, $limit );

		$products = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				continue;
			}

			$products[] = $this->product_payload( $product, true, $lang );
		}

		return array(
			'query'    => $query,
			'count'    => count( $products ),
			'products' => $products,
		);
	}

	/**
	 * Fetch one product by id.
	 *
	 * @param int    $product_id Product or variation id.
	 * @param string $lang       Language.
	 * @return array|WP_Error
	 */
	public function product( $product_id, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$product = wc_get_product( absint( $product_id ) );

		if ( ! $product ) {
			return new WP_Error(
				'bcp_store_no_product',
				__( 'That product no longer exists.', 'repleo-bot' ),
				array( 'status' => 404 )
			);
		}

		return array( 'product' => $this->product_payload( $product, true, $lang ) );
	}

	/**
	 * Gallery or variation images for a product.
	 *
	 * @param int    $product_id Product id.
	 * @param int    $limit      Maximum images.
	 * @param string $lang       Language.
	 * @return array|WP_Error
	 */
	public function images( $product_id, $limit, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$product = wc_get_product( absint( $product_id ) );

		if ( ! $product ) {
			return new WP_Error(
				'bcp_store_no_product',
				__( 'That product no longer exists.', 'repleo-bot' ),
				array( 'status' => 404 )
			);
		}

		$configured = (int) Repleo_Bot_Support_Options::get( 'gallery_limit', 6 );
		$limit      = $limit ? (int) $limit : $configured;
		$limit      = max( 1, min( 10, $limit ) );

		$images = array();
		$seen   = array();

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $variation ) {
				if ( count( $images ) >= $limit ) {
					break;
				}

				$url = empty( $variation['image']['url'] ) ? '' : (string) $variation['image']['url'];

				if ( '' === $url || in_array( $url, $seen, true ) ) {
					continue;
				}

				$seen[]   = $url;
				$images[] = array(
					'url'           => $url,
					'product_id'    => (int) $variation['variation_id'],
					'label'         => $this->variation_label( $variation ),
					'price'         => (float) $variation['display_price'],
					'price_display' => $this->format_price( $variation['display_price'] ),
					'in_stock'      => ! empty( $variation['is_in_stock'] ),
				);
			}
		} else {
			foreach ( (array) $product->get_gallery_image_ids() as $attachment_id ) {
				if ( count( $images ) >= $limit ) {
					break;
				}

				$url = wp_get_attachment_url( $attachment_id );

				if ( ! $url || in_array( $url, $seen, true ) ) {
					continue;
				}

				$seen[]   = $url;
				$images[] = array(
					'url'           => (string) $url,
					'product_id'    => (int) $product->get_id(),
					'label'         => wp_strip_all_tags( $product->get_name() ),
					'price'         => (float) $product->get_price(),
					'price_display' => $this->format_price( $product->get_price() ),
					'in_stock'      => (bool) $product->is_in_stock(),
				);
			}
		}

		return array(
			'product_id' => (int) $product->get_id(),
			'name'       => wp_strip_all_tags( $product->get_name() ),
			'count'      => count( $images ),
			'images'     => $images,
		);
	}

	/**
	 * Product categories, optionally the children of one parent.
	 *
	 * @param int $parent Parent term id, 0 for top level.
	 * @param int $limit  Maximum terms.
	 * @return array|WP_Error
	 */
	public function categories( $parent, $limit ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$limit = max( 1, min( 30, (int) $limit ) );

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'parent'     => absint( $parent ),
				'number'     => $limit,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$out = array();

		foreach ( $terms as $term ) {
			$thumbnail_id = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );

			$out[] = array(
				'id'       => (int) $term->term_id,
				'name'     => $term->name,
				'slug'     => $term->slug,
				'count'    => (int) $term->count,
				'parent'   => (int) $term->parent,
				'image'    => $thumbnail_id ? (string) wp_get_attachment_url( $thumbnail_id ) : '',
				'link'     => (string) get_term_link( $term ),
				'children' => (int) count( get_term_children( $term->term_id, 'product_cat' ) ),
			);
		}

		return array(
			'parent'     => absint( $parent ),
			'count'      => count( $out ),
			'categories' => $out,
		);
	}

	/**
	 * Brands under a category, when a brand taxonomy exists.
	 *
	 * @param int $category_id Category term id.
	 * @return array|WP_Error
	 */
	public function brands( $category_id ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		if ( ! Repleo_Bot_Support_Options::is( 'brand_browsing' ) || ! Repleo_Bot_Bot_Brand_Finder::is_available() ) {
			return array(
				'available'   => false,
				'category_id' => absint( $category_id ),
				'brands'      => array(),
			);
		}

		$brands = Repleo_Bot_Bot_Brand_Finder::in_category( absint( $category_id ) );

		return array(
			'available'   => ! empty( $brands ),
			'category_id' => absint( $category_id ),
			'taxonomy'    => Repleo_Bot_Bot_Brand_Finder::taxonomy(),
			'brands'      => array_values( (array) $brands ),
		);
	}

	/**
	 * Products inside a category.
	 *
	 * Text search cannot answer "what else do you sell?" — there is no search
	 * term. This lets the chat offer the catalogue by category instead, which
	 * is how a customer browses a shop they have not decided on yet.
	 *
	 * @param int    $category_id Category term id, 0 for the whole shop.
	 * @param int    $limit       Maximum products.
	 * @param string $orderby     'popularity', 'date' or 'price'.
	 * @param string $lang        Language.
	 * @param int    $offset      Rows to skip, for "more products" paging.
	 * @return array|WP_Error
	 */
	public function category_products( $category_id, $brand_id, $limit, $orderby, $lang, $offset = 0 ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$offset = max( 0, (int) $offset );

		$limit = max( 1, min( 10, (int) $limit ) );

		// A brand narrows a category, so the brand finder answers this one —
		// it already knows which taxonomy this particular shop uses for
		// brands, and there is more than one convention in the wild.
		if ( absint( $brand_id ) ) {
			$ids      = Repleo_Bot_Bot_Brand_Finder::products( absint( $category_id ), absint( $brand_id ), $limit );
			$products = array();

			foreach ( (array) $ids as $id ) {
				$product = wc_get_product( $id );

				if ( ! $product || ! $product->is_visible() ) {
					continue;
				}

				$products[] = $this->product_payload( $product, true, $lang );
			}

			return array(
				'category_id' => absint( $category_id ),
				'brand_id'    => absint( $brand_id ),
				'count'       => count( $products ),
				'offset'      => $offset,
				'has_more'    => false,
				'products'    => $products,
			);
		}

		$args = array(
			'status'  => 'publish',
			'limit'   => $limit + 1,
			'offset'  => $offset,
			'return'  => 'objects',
			'orderby' => in_array( $orderby, array( 'popularity', 'date', 'price', 'rand' ), true ) ? $orderby : 'popularity',
			'order'   => 'DESC',
		);

		if ( 'popularity' === $args['orderby'] ) {
			$args['orderby']  = 'meta_value_num';
			$args['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed by WooCommerce.
		}

		if ( absint( $category_id ) ) {
			$term = get_term( absint( $category_id ), 'product_cat' );

			if ( ! $term || is_wp_error( $term ) ) {
				return new WP_Error(
					'bcp_store_no_category',
					__( 'That category no longer exists.', 'repleo-bot' ),
					array( 'status' => 404 )
				);
			}

			$args['category'] = array( $term->slug );
		}

		$found    = wc_get_products( $args );
		$products = array();

		foreach ( (array) $found as $product ) {
			if ( ! $product->is_visible() ) {
				continue;
			}

			$products[] = $this->product_payload( $product, true, $lang );
		}

		// The extra row fetched above only signals that a next page exists;
		// it is never returned.
		$has_more = count( $products ) > $limit;
		$products = array_slice( $products, 0, $limit );

		return array(
			'category_id' => absint( $category_id ),
			'brand_id'    => 0,
			'count'       => count( $products ),
			'offset'      => $offset,
			'has_more'    => $has_more,
			'products'    => $products,
		);
	}

	/**
	 * Find a brand by the words a customer used, and return its products.
	 *
	 * Plain text search cannot answer "what do you have from brand X?".
	 * WooCommerce searches titles and descriptions, so a brand name only
	 * matches when it happens to appear in the product title — and when it
	 * does, it also drags in every unrelated product whose title shares a
	 * word. Both failures were visible in the same conversation.
	 *
	 * @param string $brand Brand name as the customer wrote it.
	 * @param string $query Optional product term to narrow within the brand.
	 * @param int    $limit Maximum products.
	 * @param string $lang  Language.
	 * @return array|WP_Error
	 */
	public function brand_products( $brand, $query, $limit, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$taxonomy = Repleo_Bot_Bot_Brand_Finder::taxonomy();

		if ( '' === $taxonomy ) {
			return array(
				'available' => false,
				'brand'     => null,
				'count'     => 0,
				'products'  => array(),
			);
		}

		$term = $this->match_brand( $taxonomy, $brand );

		if ( ! $term ) {
			return array(
				'available' => true,
				'brand'     => null,
				'count'     => 0,
				'products'  => array(),
			);
		}

		$limit = max( 1, min( 10, (int) $limit ) );

		$args = array(
			'status'   => 'publish',
			'limit'    => $limit,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- bounded by limit.
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => (int) $term->term_id,
				),
			),
		);

		$query = trim( (string) $query );

		if ( '' !== $query ) {
			$args['s'] = $query;
		}

		$found    = wc_get_products( $args );
		$products = array();

		foreach ( (array) $found as $product ) {
			if ( ! $product->is_visible() ) {
				continue;
			}

			$products[] = $this->product_payload( $product, true, $lang );
		}

		// A term inside the brand that matches nothing is worse than no term:
		// the customer asked for a brand and would get silence. Fall back to
		// the whole brand rather than returning empty.
		if ( empty( $products ) && '' !== $query ) {
			unset( $args['s'] );
			$found = wc_get_products( $args );

			foreach ( (array) $found as $product ) {
				if ( ! $product->is_visible() ) {
					continue;
				}

				$products[] = $this->product_payload( $product, true, $lang );
			}
		}

		return array(
			'available' => true,
			'brand'     => array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
				'slug' => $term->slug,
			),
			'count'     => count( $products ),
			'products'  => $products,
		);
	}

	/**
	 * Resolve a brand term from free text.
	 *
	 * Customers rarely type a brand exactly: "اویشو" against a term stored as
	 * "OYSHO", or the other way round. So an exact match is tried first, then
	 * a partial one, then each word of the phrase on its own.
	 *
	 * @param string $taxonomy Brand taxonomy.
	 * @param string $brand    Raw text.
	 * @return WP_Term|null
	 */
	private function match_brand( $taxonomy, $brand ) {
		$brand = trim( (string) $brand );

		if ( '' === $brand ) {
			return null;
		}

		$exact = get_term_by( 'name', $brand, $taxonomy );

		if ( $exact && ! is_wp_error( $exact ) ) {
			return $exact;
		}

		$exact = get_term_by( 'slug', sanitize_title( $brand ), $taxonomy );

		if ( $exact && ! is_wp_error( $exact ) ) {
			return $exact;
		}

		$candidates = array( $brand );

		foreach ( preg_split( '/[\s،,\-\/]+/u', $brand, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) >= 3 ) {
				$candidates[] = $word;
			}
		}

		foreach ( array_unique( $candidates ) as $candidate ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'search'     => $candidate,
					'number'     => 1,
				)
			);

			if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
				return $terms[0];
			}
		}

		return null;
	}

	/* ---------------------------------------------------------------------
	 * Cart
	 * ------------------------------------------------------------------ */

	/**
	 * Build the cart payload for a chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language.
	 * @return array
	 */
	public function cart_payload( $platform, $chat_id, $lang ) {
		$lines = $this->cart->get( $platform, $chat_id );

		$items    = array();
		$subtotal = 0.0;
		$count    = 0;
		$stale    = array();

		foreach ( $lines as $product_id => $quantity ) {
			$product = wc_get_product( $product_id );

			if ( ! $product || 'publish' !== $product->get_status() ) {
				$stale[] = (int) $product_id;
				continue;
			}

			$price = (float) $product->get_price();
			$total = $price * (int) $quantity;

			$items[] = array(
				'id'                 => (int) $product_id,
				'name'               => Repleo_Bot_Support_Product_Name::product( $product ),
				'quantity'           => (int) $quantity,
				'price'              => $price,
				'price_display'      => $this->format_price( $price ),
				'line_total'         => $total,
				'line_total_display' => $this->format_price( $total ),
				'in_stock'           => (bool) $product->is_in_stock(),
				'image'              => $this->image_url( $product, 'woocommerce_thumbnail' ),
				'permalink'          => (string) $product->get_permalink(),
			);

			$subtotal += $total;
			$count    += (int) $quantity;
		}

		// A product deleted since it was added would otherwise sit in the
		// cart forever, silently breaking checkout.
		if ( ! empty( $stale ) ) {
			foreach ( $stale as $product_id ) {
				$this->cart->remove( $platform, $chat_id, $product_id );
			}
		}

		$profile = $this->profiles->get_profile( $platform, $chat_id );

		return array(
			'platform'         => $platform,
			'chat_id'          => (string) $chat_id,
			'empty'            => empty( $items ),
			'lines'            => count( $items ),
			'quantity'         => $count,
			'subtotal'         => $subtotal,
			'subtotal_display' => $this->format_price( $subtotal ),
			'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'items'            => $items,
			'text'             => $this->cart_text( $items, $subtotal, $lang ),
			'has_profile'      => $this->profiles->is_complete( $profile ),
			'collect_address'  => Repleo_Bot_Support_Options::is( 'checkout_collect' ),
		);
	}

	/**
	 * Render the invoice as the text the customer sees, using the same
	 * catalogue strings the messenger bot uses so wording stays identical
	 * across every channel.
	 *
	 * @param array  $items    Cart items.
	 * @param float  $subtotal Subtotal.
	 * @param string $lang     Language.
	 * @return string
	 */
	private function cart_text( array $items, $subtotal, $lang ) {
		if ( empty( $items ) ) {
			return $this->t( 'cart_empty', $lang );
		}

		$text = $this->t( 'cart_heading', $lang );

		foreach ( $items as $item ) {
			// The unit price is shown, not the line total — this is the
			// wording the Bale and Telegram invoice already uses, and the
			// two must not diverge.
			$text .= $this->t(
				'cart_line',
				$lang,
				$item['name'],
				$item['quantity'],
				$item['price_display']
			) . "\n";
		}

		$text .= $this->t( 'cart_total', $lang, $this->format_price( $subtotal ) );

		return $text;
	}

	/**
	 * Add a product to the cart.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 * @param int        $quantity   Quantity.
	 * @param string     $lang       Language.
	 * @return array|WP_Error
	 */
	public function cart_add( $platform, $chat_id, $product_id, $quantity, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$product = wc_get_product( absint( $product_id ) );

		if ( ! $product || 'publish' !== $product->get_status() ) {
			return new WP_Error(
				'bcp_store_no_product',
				__( 'That product no longer exists.', 'repleo-bot' ),
				array( 'status' => 404 )
			);
		}

		if ( $product->is_type( 'variable' ) ) {
			return new WP_Error(
				'bcp_store_needs_variation',
				__( 'This product has options; add one of its variations instead.', 'repleo-bot' ),
				array( 'status' => 409 )
			);
		}

		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return new WP_Error(
				'bcp_store_out_of_stock',
				$this->t( 'out_of_stock', $lang ),
				array( 'status' => 409 )
			);
		}

		$lines        = $this->cart->get( $platform, $chat_id );
		$before       = isset( $lines[ $product->get_id() ] ) ? (int) $lines[ $product->get_id() ] : 0;
		$new_quantity = $this->cart->add( $platform, $chat_id, $product->get_id(), $quantity );
		$name         = Repleo_Bot_Support_Product_Name::product( $product );
		$limited      = $new_quantity < $before + max( 1, absint( $quantity ) );

		$payload                    = $this->cart_payload( $platform, $chat_id, $lang );
		$payload['added']           = array(
			'id'       => (int) $product->get_id(),
			'name'     => $name,
			'quantity' => (int) $new_quantity,
		);
		// Asked for more than is in stock: the cart holds what there is, and
		// the message says so instead of confirming the full amount.
		$payload['limited']         = $limited;
		$payload['added_message']   = $limited
			? $this->t( 'stock_limit', $lang, number_format_i18n( $new_quantity ), $name )
			: $this->t( 'added_to_cart', $lang, $name );

		return $payload;
	}

	/**
	 * Set an explicit quantity; zero removes the line.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 * @param int        $quantity   Quantity.
	 * @param string     $lang       Language.
	 * @return array|WP_Error
	 */
	public function cart_set( $platform, $chat_id, $product_id, $quantity, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$this->cart->set_quantity( $platform, $chat_id, absint( $product_id ), (int) $quantity );

		return $this->cart_payload( $platform, $chat_id, $lang );
	}

	/**
	 * Remove one line.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 * @param string     $lang       Language.
	 * @return array|WP_Error
	 */
	public function cart_remove( $platform, $chat_id, $product_id, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$this->cart->remove( $platform, $chat_id, absint( $product_id ) );

		return $this->cart_payload( $platform, $chat_id, $lang );
	}

	/**
	 * Empty the cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language.
	 * @return array
	 */
	public function cart_clear( $platform, $chat_id, $lang ) {
		$this->cart->clear( $platform, $chat_id );

		$payload          = $this->cart_payload( $platform, $chat_id, $lang );
		$payload['text']  = $this->t( 'cart_cleared', $lang );

		return $payload;
	}

	/**
	 * Read the cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language.
	 * @return array|WP_Error
	 */
	public function cart_view( $platform, $chat_id, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		return $this->cart_payload( $platform, $chat_id, $lang );
	}

	/* ---------------------------------------------------------------------
	 * Profile
	 * ------------------------------------------------------------------ */

	/**
	 * Read the saved delivery details for a chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array
	 */
	public function profile_get( $platform, $chat_id ) {
		$profile = $this->profiles->get_profile( $platform, $chat_id );

		return array(
			'profile'  => $profile,
			'complete' => $this->profiles->is_complete( $profile ),
			'fields'   => Repleo_Bot_Bot_Profile_Store::fields(),
		);
	}

	/**
	 * Save delivery details for a chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param array      $input    Field values.
	 * @return array|WP_Error
	 */
	public function profile_save( $platform, $chat_id, array $input ) {
		$existing = $this->profiles->get_profile( $platform, $chat_id );
		$profile  = array();

		foreach ( Repleo_Bot_Bot_Profile_Store::fields() as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$profile[ $field ] = sanitize_text_field( (string) $input[ $field ] );
			} elseif ( isset( $existing[ $field ] ) ) {
				$profile[ $field ] = $existing[ $field ];
			} else {
				$profile[ $field ] = '';
			}
		}

		if ( '' !== $profile['phone'] ) {
			$normalised = Repleo_Bot_Bot_Profile_Store::normalise_phone( $profile['phone'] );

			if ( '' === $normalised ) {
				return new WP_Error(
					'bcp_store_bad_phone',
					__( 'That phone number is not valid.', 'repleo-bot' ),
					array( 'status' => 400 )
				);
			}

			$profile['phone'] = $normalised;
		}

		if ( isset( $profile['email'] ) && '' !== $profile['email'] ) {
			$normalised_email = Repleo_Bot_Bot_Profile_Store::normalise_email( $profile['email'] );

			if ( '' === $normalised_email ) {
				return new WP_Error(
					'bcp_store_bad_email',
					__( 'That email address is not valid.', 'repleo-bot' ),
					array( 'status' => 400 )
				);
			}

			$profile['email'] = $normalised_email;
		}

		$this->profiles->save_profile( $platform, $chat_id, $profile );

		return $this->profile_get( $platform, $chat_id );
	}

	/**
	 * Forget the saved delivery details.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array
	 */
	public function profile_forget( $platform, $chat_id ) {
		$this->profiles->forget_profile( $platform, $chat_id );

		return $this->profile_get( $platform, $chat_id );
	}

	/* ---------------------------------------------------------------------
	 * Shipping
	 * ------------------------------------------------------------------ */

	/**
	 * Shipping choices for this chat's cart and saved address.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language.
	 * @return array|WP_Error
	 */
	public function shipping_methods( $platform, $chat_id, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$lines   = $this->cart->get( $platform, $chat_id );
		$profile = $this->profiles->get_profile( $platform, $chat_id );

		if ( empty( $lines ) ) {
			return array(
				'available' => false,
				'methods'   => array(),
			);
		}

		$rates   = Repleo_Bot_Bot_Shipping::rates( $lines, $profile );
		$methods = array();

		$zones = array();

		foreach ( $rates as $entry ) {
			$zones[ $entry['zone'] ] = true;
		}

		// The zone name is only worth showing when there is more than one to
		// tell apart; otherwise it is noise on every button.
		$show_zone = count( $zones ) > 1;

		foreach ( $rates as $id => $entry ) {
			$rate = $entry['rate'];
			$cost = (float) $rate->get_cost();
			$name = wp_strip_all_tags( $rate->get_label() );

			$methods[] = array(
				'id'           => (string) $id,
				'label'        => $show_zone ? $name . ' — ' . $entry['zone'] : $name,
				'zone'         => (string) $entry['zone'],
				'cost'         => $cost,
				'cost_display' => $cost > 0 ? $this->format_price( $cost ) : '',
				'free'         => $cost <= 0,
			);
		}

		return array(
			'available' => Repleo_Bot_Bot_Shipping::is_available(),
			'count'     => count( $methods ),
			'methods'   => $methods,
		);
	}

	/* ---------------------------------------------------------------------
	 * Checkout
	 * ------------------------------------------------------------------ */

	/**
	 * Turn the cart into a WooCommerce order and return a payment link.
	 *
	 * When address collection is on and the profile is incomplete, no order
	 * is created: the response says which fields are missing so the Repleo
	 * side can ask for them and call back.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language.
	 * @param array      $input    Profile fields supplied with the request.
	 * @return array|WP_Error
	 */
	public function checkout( $platform, $chat_id, $lang, array $input, $shipping_method = null ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		if ( $this->cart->is_empty( $platform, $chat_id ) ) {
			return new WP_Error(
				'bcp_store_empty_cart',
				$this->t( 'cart_empty', $lang ),
				array( 'status' => 409 )
			);
		}

		if ( ! empty( $input ) ) {
			$saved = $this->profile_save( $platform, $chat_id, $input );

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		$profile = $this->profiles->get_profile( $platform, $chat_id );

		if ( Repleo_Bot_Support_Options::is( 'checkout_collect' ) && ! $this->profiles->is_complete( $profile ) ) {
			$missing = array();

			foreach ( Repleo_Bot_Bot_Profile_Store::required_fields() as $field ) {
				if ( empty( $profile[ $field ] ) ) {
					$missing[] = $field;
				}
			}

			return array(
				'needs_profile' => true,
				'missing'       => $missing,
				'profile'       => $profile,
				'prompts'       => $this->profile_prompts( $missing, $lang ),
				'cart'          => $this->cart_payload( $platform, $chat_id, $lang ),
			);
		}

		$service = new Repleo_Bot_Bot_Checkout_Service( $this->cart );
		$order   = $service->create_order( $platform, $chat_id, $lang, $profile, $shipping_method );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$this->profiles->clear_state( $platform, $chat_id );

		$pay_url = $service->payment_url( $order );

		/**
		 * Fires after the Store API creates an order.
		 *
		 * @param WC_Order $order    Order.
		 * @param string   $platform Platform slug.
		 * @param string   $chat_id  Chat id.
		 */
		do_action( 'repleo_bot_store_order_created', $order, $platform, (string) $chat_id );

		return array(
			'needs_profile' => false,
			'order'         => array(
				'id'            => (int) $order->get_id(),
				'number'        => (string) $order->get_order_number(),
				'status'        => (string) $order->get_status(),
				'total'         => (float) $order->get_total(),
				'total_display' => $this->format_price( $order->get_total() ),
				'currency'      => (string) $order->get_currency(),
				'shipping'      => (float) $order->get_shipping_total(),
				'shipping_display' => (float) $order->get_shipping_total() > 0
					? $this->format_price( $order->get_shipping_total() )
					: '',
				'shipping_label' => wp_strip_all_tags( (string) $order->get_shipping_method() ),
				'pay_url'       => (string) $pay_url,
				'created_at'    => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : '',
			),
			'text'          => $this->t(
				'invoice_created',
				$lang,
				$order->get_order_number(),
				$this->format_price( $order->get_total() )
			),
			'profile'       => $profile,
		);
	}

	/**
	 * The question to ask for each missing profile field, in the customer's
	 * language, reusing the messenger bot's own wording.
	 *
	 * @param array  $missing Missing field names.
	 * @param string $lang    Language.
	 * @return array<string,string>
	 */
	private function profile_prompts( array $missing, $lang ) {
		$map = array(
			'name'     => 'ask_name',
			'phone'    => 'ask_phone',
			'email'    => 'ask_email',
			'city'     => 'ask_city',
			'address'  => 'ask_address',
			'postcode' => 'ask_postcode',
		);

		$prompts = array();

		foreach ( $missing as $field ) {
			if ( isset( $map[ $field ] ) ) {
				$prompts[ $field ] = $this->t( $map[ $field ], $lang );
			}
		}

		return $prompts;
	}

	/**
	 * Look up an order that belongs to this chat.
	 *
	 * The platform and chat id must match the order's own metadata, so one
	 * customer can never read another customer's order by guessing a number.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param int        $order_id Order id.
	 * @param string     $lang     Language.
	 * @return array|WP_Error
	 */
	public function order_status( $platform, $chat_id, $order_id, $lang ) {
		if ( ! $this->shop_ready() ) {
			return $this->no_shop();
		}

		$order = wc_get_order( absint( $order_id ) );

		if ( ! $order ) {
			return new WP_Error(
				'bcp_store_no_order',
				__( 'No such order.', 'repleo-bot' ),
				array( 'status' => 404 )
			);
		}

		$order_platform = (string) $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_PLATFORM );
		$order_chat     = (string) $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_CHAT_ID );

		if ( $order_platform !== $platform || ! hash_equals( $order_chat, (string) $chat_id ) ) {
			return new WP_Error(
				'bcp_store_no_order',
				__( 'No such order.', 'repleo-bot' ),
				array( 'status' => 404 )
			);
		}

		return array(
			'order' => array(
				'id'            => (int) $order->get_id(),
				'number'        => (string) $order->get_order_number(),
				'status'        => (string) $order->get_status(),
				'status_label'  => function_exists( 'wc_get_order_status_name' )
					? wc_get_order_status_name( $order->get_status() )
					: (string) $order->get_status(),
				'total'         => (float) $order->get_total(),
				'total_display' => $this->format_price( $order->get_total() ),
				'paid'          => (bool) $order->is_paid(),
				'pay_url'       => $order->needs_payment() ? (string) $order->get_checkout_payment_url() : '',
				'created_at'    => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : '',
			),
		);
	}

	/**
	 * The most recent orders for a chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param int        $limit    Maximum orders.
	 * @return array|WP_Error
	 */
	public function orders( $platform, $chat_id, $limit ) {
		if ( ! $this->shop_ready() || ! function_exists( 'wc_get_orders' ) ) {
			return $this->no_shop();
		}

		$limit = max( 1, min( 10, (int) $limit ) );

		$found = wc_get_orders(
			array(
				'limit'      => $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array(  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by limit.
					'relation' => 'AND',
					array(
						'key'   => Repleo_Bot_Bot_Checkout_Service::META_PLATFORM,
						'value' => $platform,
					),
					array(
						'key'   => Repleo_Bot_Bot_Checkout_Service::META_CHAT_ID,
						'value' => (string) $chat_id,
					),
				),
			)
		);

		$out = array();

		foreach ( (array) $found as $order ) {
			$out[] = array(
				'id'            => (int) $order->get_id(),
				'number'        => (string) $order->get_order_number(),
				'status'        => (string) $order->get_status(),
				'status_label'  => function_exists( 'wc_get_order_status_name' )
					? wc_get_order_status_name( $order->get_status() )
					: (string) $order->get_status(),
				'total'         => (float) $order->get_total(),
				'total_display' => $this->format_price( $order->get_total() ),
				'paid'          => (bool) $order->is_paid(),
				'pay_url'       => $order->needs_payment() ? (string) $order->get_checkout_payment_url() : '',
				'created_at'    => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : '',
			);
		}

		return array(
			'count'  => count( $out ),
			'orders' => $out,
		);
	}
}
