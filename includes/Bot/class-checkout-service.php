<?php
/**
 * Converts a chat cart into a real WooCommerce order and returns a pay link.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Checkout_Service {

	/*
	 * Note: the WP_Error codes below (bcp_empty_cart, bcp_stock_changed, …)
	 * are values, not names in the global scope. They also reach Repleo's
	 * server through the Store API, which matches on them, so they keep the
	 * spelling they had before 4.2.2.
	 */


	const META_PLATFORM = '_repleo_bot_platform';
	const META_CHAT_ID  = '_repleo_bot_chat_id';
	const META_LANG     = '_repleo_bot_lang';
	const META_NOTIFIED = '_repleo_bot_paid_notified';

	/**
	 * Cart storage.
	 *
	 * @var Repleo_Bot_Bot_Cart_Store
	 */
	private $cart;

	/**
	 * Constructor.
	 *
	 * @param Repleo_Bot_Bot_Cart_Store $cart Cart storage.
	 */
	public function __construct( Repleo_Bot_Bot_Cart_Store $cart ) {
		$this->cart = $cart;
	}

	/**
	 * Create an order from the current cart.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $lang     Language code.
	 * @param array      $profile  Delivery details collected in the chat.
	 * @return WC_Order|WP_Error
	 */
	public function create_order( $platform, $chat_id, $lang = 'fa', array $profile = array(), $shipping_method = null ) {
		if ( ! function_exists( 'wc_create_order' ) ) {
			return new WP_Error( 'bcp_no_woocommerce', __( 'WooCommerce is not active.', 'repleo-bot' ) );
		}

		$lines = $this->cart->get( $platform, $chat_id );

		if ( empty( $lines ) ) {
			return new WP_Error( 'bcp_empty_cart', __( 'The cart is empty.', 'repleo-bot' ) );
		}

		// Never create an order for more than is on the shelf: the cart is
		// brought back within stock and the customer is asked to look again.
		if ( $this->cart->enforce_stock( $platform, $chat_id ) ) {
			return new WP_Error(
				'bcp_stock_changed',
				Repleo_Bot_Core_I18n::t( 'cart_stock_adjusted', $lang ),
				array( 'status' => 409 )
			);
		}

		$order = wc_create_order();

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$added = 0;

		foreach ( $lines as $product_id => $quantity ) {
			$product = wc_get_product( $product_id );

			if ( ! $product || ! $product->is_purchasable() ) {
				continue;
			}

			$order->add_product( $product, $quantity );
			$added++;
		}

		if ( 0 === $added ) {
			$order->delete( true );

			return new WP_Error( 'bcp_no_valid_items', __( 'None of the cart items can be purchased.', 'repleo-bot' ) );
		}

		$name = isset( $profile['name'] ) ? trim( (string) $profile['name'] ) : '';

		if ( '' !== $name ) {
			$parts = preg_split( '/\s+/u', $name, 2 );
			$order->set_billing_first_name( $parts[0] );
			$order->set_billing_last_name( isset( $parts[1] ) ? $parts[1] : '' );
		} else {
			$order->set_billing_first_name( __( 'Chat customer', 'repleo-bot' ) );
			$order->set_billing_last_name( sprintf( '%s #%s', ucfirst( $platform ), $chat_id ) );
		}

		if ( ! empty( $profile['phone'] ) ) {
			$order->set_billing_phone( $profile['phone'] );
		}

		/*
		 * ⚠️ Without a billing email WooCommerce sends the customer nothing:
		 * no order confirmation, and — on a downloadable product — no message
		 * carrying the download links. The address is set here rather than
		 * left to the shop, because by the time the order exists there is no
		 * second chance to ask for it.
		 */
		if ( ! empty( $profile['email'] ) ) {
			$order->set_billing_email( $profile['email'] );
		}

		if ( ! empty( $profile['city'] ) ) {
			$order->set_billing_city( $profile['city'] );
			$order->set_shipping_city( $profile['city'] );
		}

		if ( ! empty( $profile['address'] ) ) {
			$order->set_billing_address_1( $profile['address'] );
			$order->set_shipping_address_1( $profile['address'] );
		}

		if ( ! empty( $profile['postcode'] ) ) {
			$order->set_billing_postcode( $profile['postcode'] );
			$order->set_shipping_postcode( $profile['postcode'] );
		}

		// Shipping. Until now no chat order carried a shipping line at all, so
		// every order was effectively free delivery even on shops that charge
		// for it. The rate is recalculated here rather than trusted from the
		// caller: a cost that arrives over the wire must never become an
		// order total.
		if ( null !== $shipping_method && '' !== (string) $shipping_method ) {
			$rate = Repleo_Bot_Bot_Shipping::find_rate( $lines, $profile, (string) $shipping_method );

			if ( $rate ) {
				$item = new WC_Order_Item_Shipping();
				$item->set_method_title( $rate->get_label() );
				$item->set_method_id( $rate->get_method_id() );
				$item->set_instance_id( $rate->get_instance_id() );
				$item->set_total( (float) $rate->get_cost() );
				$item->set_taxes( $rate->get_taxes() );

				$order->add_item( $item );
			}
		}

		$order->set_created_via( 'repleo_' . $platform );

		$order->update_meta_data( self::META_PLATFORM, $platform );
		$order->update_meta_data( self::META_CHAT_ID, (string) $chat_id );
		$order->update_meta_data( self::META_LANG, $lang );

		$order->calculate_totals();
		$order->save();

		/**
		 * Fires once a bot-originated order has been created.
		 *
		 * @param WC_Order $order    The order.
		 * @param string   $platform Platform slug.
		 * @param string   $chat_id  Chat id.
		 */
		do_action( 'repleo_bot_order_created', $order, $platform, $chat_id );

		$this->cart->clear( $platform, $chat_id );

		Repleo_Bot_Support_Logger::info(
			sprintf( 'Order #%d created from %s chat.', $order->get_id(), $platform )
		);

		return $order;
	}

	/**
	 * Payment URL for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public function payment_url( $order ) {
		return $order->get_checkout_payment_url();
	}
}
