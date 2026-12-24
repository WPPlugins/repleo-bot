<?php
/**
 * Per-chat cart storage.
 *
 * A chat is not a logged-in WordPress session, so the native WooCommerce cart
 * is unusable here. Carts are kept as transients keyed by platform + chat id,
 * holding product/variation ids mapped to quantities.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Cart_Store {

	const PREFIX = 'repleo_bot_cart_';

	/**
	 * Build the transient key for a chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return string
	 */
	private function key( $platform, $chat_id ) {
		return self::PREFIX . md5( $platform . '|' . $chat_id );
	}

	/**
	 * Cart lifetime in seconds.
	 *
	 * @return int
	 */
	private function lifetime() {
		$hours = (int) Repleo_Bot_Support_Options::get( 'cart_lifetime_hours', 24 );
		$hours = max( 1, min( 720, $hours ) );

		return $hours * HOUR_IN_SECONDS;
	}

	/**
	 * Read a cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array<int,int> Product id => quantity.
	 */
	public function get( $platform, $chat_id ) {
		$cart = get_transient( $this->key( $platform, $chat_id ) );

		if ( ! is_array( $cart ) ) {
			return array();
		}

		$clean = array();

		foreach ( $cart as $product_id => $quantity ) {
			$product_id = absint( $product_id );
			$quantity   = absint( $quantity );

			if ( $product_id && $quantity ) {
				$clean[ $product_id ] = $quantity;
			}
		}

		return $clean;
	}

	/**
	 * Overwrite a cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param array      $cart     Product id => quantity.
	 */
	public function save( $platform, $chat_id, array $cart ) {
		if ( empty( $cart ) ) {
			$this->clear( $platform, $chat_id );

			return;
		}

		set_transient( $this->key( $platform, $chat_id ), $cart, $this->lifetime() );

		/**
		 * Fires after a cart is written with contents.
		 *
		 * @param string     $platform Platform slug.
		 * @param int|string $chat_id  Chat id.
		 * @param array      $cart     Product id => quantity.
		 */
		do_action( 'repleo_bot_cart_updated', $platform, $chat_id, $cart );
	}

	/**
	 * Add a quantity of a product.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product or variation id.
	 * @param int        $quantity   Quantity to add.
	 * @return int New quantity for that line.
	 */
	public function add( $platform, $chat_id, $product_id, $quantity = 1 ) {
		$product_id = absint( $product_id );
		$quantity   = max( 1, absint( $quantity ) );
		$cart       = $this->get( $platform, $chat_id );

		$current = isset( $cart[ $product_id ] ) ? $cart[ $product_id ] : 0;
		$wanted  = $this->cap( $product_id, $current + $quantity );

		if ( $wanted < 1 ) {
			unset( $cart[ $product_id ] );
		} else {
			$cart[ $product_id ] = $wanted;
		}

		$this->save( $platform, $chat_id, $cart );

		return $wanted;
	}

	/**
	 * The most of a product one order may hold.
	 *
	 * WooCommerce's own rule: the stock count when stock is managed and
	 * backorders are off, one for "sold individually", otherwise no limit.
	 * Without this a customer could tap + past the shelf, and the order
	 * would be created anyway with stock going negative.
	 *
	 * @param int $product_id Product or variation id.
	 * @param int $quantity   Wanted quantity.
	 * @return int Allowed quantity (0 when nothing can be bought).
	 */
	public function cap( $product_id, $quantity ) {
		$quantity = min( 99, max( 0, (int) $quantity ) );
		$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			return $quantity;
		}

		if ( ! $product->is_in_stock() ) {
			return 0;
		}

		$max = (int) $product->get_max_purchase_quantity();

		if ( $max > 0 ) {
			$quantity = min( $quantity, $max );
		}

		return $quantity;
	}

	/**
	 * Bring every line back within what is in stock right now.
	 *
	 * Stock can change between adding a product and checking out (another
	 * customer, the website, the shop owner). Called before the cart is
	 * shown and before an order is created.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array<int,array{0:int,1:int}> Changed lines: id => [old, new].
	 */
	public function enforce_stock( $platform, $chat_id ) {
		$cart    = $this->get( $platform, $chat_id );
		$changed = array();

		foreach ( $cart as $product_id => $quantity ) {
			$allowed = $this->cap( $product_id, $quantity );

			if ( $allowed === (int) $quantity ) {
				continue;
			}

			$changed[ $product_id ] = array( (int) $quantity, $allowed );

			if ( $allowed < 1 ) {
				unset( $cart[ $product_id ] );
			} else {
				$cart[ $product_id ] = $allowed;
			}
		}

		if ( $changed ) {
			$this->save( $platform, $chat_id, $cart );
		}

		return $changed;
	}

	/**
	 * Set an explicit quantity; zero removes the line.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 * @param int        $quantity   Desired quantity.
	 */
	public function set_quantity( $platform, $chat_id, $product_id, $quantity ) {
		$product_id = absint( $product_id );
		$quantity   = (int) $quantity;
		$cart       = $this->get( $platform, $chat_id );

		if ( $quantity > 0 ) {
			$quantity = $this->cap( $product_id, $quantity );
		}

		if ( $quantity < 1 ) {
			unset( $cart[ $product_id ] );
		} else {
			$cart[ $product_id ] = $quantity;
		}

		$this->save( $platform, $chat_id, $cart );
	}

	/**
	 * Remove a line entirely.
	 *
	 * @param string     $platform   Platform slug.
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 */
	public function remove( $platform, $chat_id, $product_id ) {
		$this->set_quantity( $platform, $chat_id, $product_id, 0 );
	}

	/**
	 * Empty a cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public function clear( $platform, $chat_id ) {
		delete_transient( $this->key( $platform, $chat_id ) );

		/**
		 * Fires after a cart is emptied, including on checkout.
		 *
		 * @param string     $platform Platform slug.
		 * @param int|string $chat_id  Chat id.
		 */
		do_action( 'repleo_bot_cart_cleared', $platform, $chat_id );
	}

	/**
	 * Whether a cart has any lines.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return bool
	 */
	public function is_empty( $platform, $chat_id ) {
		return array() === $this->get( $platform, $chat_id );
	}
}
