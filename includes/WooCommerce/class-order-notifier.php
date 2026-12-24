<?php
/**
 * Sends order status updates back to the chat that placed the order.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_WooCommerce_Order_Notifier {

	/** Meta flag so an order is announced to the shop owner exactly once. */
	const META_ADMIN_ALERT = '_repleo_bot_admin_alerted';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_processing' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_cancelled' ), 10, 1 );

		// Every order, whoever placed it. Until now the shop owner was only
		// told about orders the bot itself created, so a sale made on the
		// website arrived silently.
		add_action( 'woocommerce_new_order', array( $this, 'queue_admin_alert' ), 10, 1 );

		// An order drafted in the dashboard is skipped at creation, so it is
		// picked up when it first reaches a real status instead.
		add_action( 'woocommerce_order_status_pending', array( $this, 'queue_admin_alert' ), 10, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'queue_admin_alert' ), 10, 1 );

		// A safety net. If woocommerce_new_order is missed for any reason —
		// a data store that does not fire it, a request that ends before the
		// shutdown phase — the first save that carries items still catches
		// it. The one-alert-per-order flag keeps this from repeating.
		add_action( 'woocommerce_after_order_object_save', array( $this, 'on_order_saved' ), 10, 1 );

		// A manual resend, for an order that was placed before notifications
		// were configured — and as a way to test on a real order.
		add_filter( 'woocommerce_order_actions', array( $this, 'add_resend_action' ) );
		add_action( 'woocommerce_order_action_repleo_bot_resend_alert', array( $this, 'resend_alert' ) );
	}

	/**
	 * Payment captured.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_payment_complete( $order_id ) {
		$this->notify_paid( $order_id );
	}

	/**
	 * Order moved to processing.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_processing( $order_id ) {
		if ( ! Repleo_Bot_Support_Options::is( 'notify_processing' ) ) {
			return;
		}

		$this->notify_paid( $order_id );
	}

	/**
	 * Order completed.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_completed( $order_id ) {
		if ( ! Repleo_Bot_Support_Options::is( 'notify_completed' ) ) {
			return;
		}

		$this->send( $order_id, 'order_completed' );
	}

	/**
	 * Order cancelled.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_cancelled( $order_id ) {
		if ( ! Repleo_Bot_Support_Options::is( 'notify_cancelled' ) ) {
			return;
		}

		$this->send( $order_id, 'order_cancelled' );
	}

	/**
	 * Send the payment confirmation exactly once per order.
	 *
	 * @param int $order_id Order id.
	 */
	private function notify_paid( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		if ( 'yes' === $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_NOTIFIED ) ) {
			return;
		}

		if ( ! $this->send( $order_id, 'payment_success' ) ) {
			return;
		}

		$order->update_meta_data( Repleo_Bot_Bot_Checkout_Service::META_NOTIFIED, 'yes' );
		$order->save();
	}

	/**
	 * Orders waiting for their alert, keyed by id.
	 *
	 * @var array<int,bool>
	 */
	private static $pending = array();

	/**
	 * Whether the flush hook is already attached.
	 *
	 * @var bool
	 */
	private static $flush_hooked = false;

	/**
	 * Note a new order, but do not send anything yet.
	 *
	 * `woocommerce_new_order` fires the moment the order row is created —
	 * before its line items, shipping and totals exist. Sending from there
	 * would produce an alert saying zero items and zero total. So the id is
	 * remembered and the message is built at the end of the request, when
	 * the order is complete whichever code path built it.
	 *
	 * @param int $order_id Order id.
	 */
	public function queue_admin_alert( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return;
		}

		// When the order is already complete — which is the case for every
		// status change, and for a save that follows the items being added —
		// there is nothing to wait for. Sending here means the alert no
		// longer depends on the request reaching its shutdown phase.
		$order = wc_get_order( $order_id );

		// Items alone are not enough. WooCommerce adds the lines first and
		// works out the total afterwards, so an alert sent in between reports
		// a real basket with a total of zero. Waiting for the total to exist
		// is what tells us the order is actually finished.
		if ( $order && count( $order->get_items() ) > 0 && (float) $order->get_total() > 0 ) {
			$this->send_admin_alert( $order_id );

			return;
		}

		self::$pending[ $order_id ] = true;

		if ( ! self::$flush_hooked ) {
			add_action( 'shutdown', array( $this, 'flush_admin_alerts' ), 99 );
			self::$flush_hooked = true;
		}
	}

	/**
	 * Offer "resend owner alert" in the order screen's action list.
	 *
	 * @param array $actions Existing actions.
	 * @return array
	 */
	public function add_resend_action( $actions ) {
		$actions['repleo_bot_resend_alert'] = __( 'Resend the owner alert', 'repleo-bot' );

		return $actions;
	}

	/**
	 * Run the manual resend.
	 *
	 * The one-per-order flag is cleared first: asking for it again is an
	 * explicit instruction, not an accident.
	 *
	 * @param WC_Order $order Order.
	 */
	public function resend_alert( $order ) {
		if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
			return;
		}

		self::$sending = true;
		$order->delete_meta_data( self::META_ADMIN_ALERT );
		$order->save();
		self::$sending = false;

		// Forced: a manual resend ignores the "only paid orders" choice.
		$this->send_admin_alert( $order->get_id(), true );
	}

	/**
	 * Whether an alert is being sent right now.
	 *
	 * Marking the order as announced saves it again, which fires the save
	 * hook a second time. Without this the two would call each other.
	 *
	 * @var bool
	 */
	private static $sending = false;

	/**
	 * Catch an order that was saved without the creation hook being seen.
	 *
	 * @param WC_Order $order Order.
	 */
	public function on_order_saved( $order ) {
		if ( self::$sending || ! is_a( $order, 'WC_Abstract_Order' ) ) {
			return;
		}

		$this->queue_admin_alert( $order->get_id() );
	}

	/**
	 * Send whatever was queued during this request.
	 */
	public function flush_admin_alerts() {
		$ids = array_keys( self::$pending );

		self::$pending = array();

		foreach ( $ids as $order_id ) {
			$this->send_admin_alert( $order_id );
		}
	}

	/**
	 * Tell the shop owner about a new order.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $force    Skip the "only paid orders" filter (manual resend).
	 * @return bool
	 */
	private function send_admin_alert( $order_id, $force = false ) {
		if ( self::$sending ) {
			return false;
		}

		if ( ! Repleo_Bot_Support_Options::is( 'notify_owner_orders' ) ) {
			return false;
		}

		$admin_chat = trim( (string) Repleo_Bot_Support_Options::get( 'admin_chat_id' ) );

		if ( '' === $admin_chat ) {
			Repleo_Bot_Support_Logger::debug( sprintf( '[alert] Order #%d: no owner chat ID is set.', $order_id ) );

			return false;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// One alert per order, even if several code paths save it again.
		if ( 'yes' === $order->get_meta( self::META_ADMIN_ALERT ) ) {
			return false;
		}

		// A draft is not an order yet. Opening "Add order" in the dashboard
		// creates one immediately, and announcing that would tell the shop
		// owner about a sale that has not happened.
		if ( in_array( $order->get_status(), array( 'auto-draft', 'draft', 'checkout-draft' ), true ) ) {
			Repleo_Bot_Support_Logger::debug( sprintf( '[alert] Order #%d skipped: still a draft.', $order_id ) );

			return false;
		}

		// Nothing bought, nothing to announce. This also covers the moment an
		// order row exists but its items have not been written yet.
		if ( 0 === count( $order->get_items() ) ) {
			Repleo_Bot_Support_Logger::debug( sprintf( '[alert] Order #%d skipped: no items yet.', $order_id ) );

			return false;
		}

		// The owner asked for paid orders only. An unpaid order is left
		// unmarked, so the save that moves it to processing or completed
		// runs this again and sends it then.
		if ( ! $force && 'paid' === Repleo_Bot_Support_Options::get( 'owner_orders_scope', 'all' ) && ! self::is_paid_order( $order ) ) {
			Repleo_Bot_Support_Logger::debug(
				sprintf( '[alert] Order #%d held: not paid yet (status "%s").', $order_id, $order->get_status() )
			);

			return false;
		}

		$client = Repleo_Bot_API_Client_Factory::get( Repleo_Bot_Support_Options::get( 'admin_platform', 'bale' ) );

		if ( ! $client || ! $client->is_configured() ) {
			Repleo_Bot_Support_Logger::warning(
				sprintf(
					'[alert] Order #%d: the owner messenger (%s) has no usable bot token.',
					$order_id,
					Repleo_Bot_Support_Options::get( 'admin_platform', 'bale' )
				)
			);

			return false;
		}

		self::$sending = true;
		$result        = $client->send_message( $admin_chat, $this->compose_admin_alert( $order ) );
		self::$sending = false;

		if ( is_wp_error( $result ) ) {
			Repleo_Bot_Support_Logger::warning(
				sprintf( 'Could not send the admin alert for order #%d: %s', $order_id, $result->get_error_message() )
			);

			return false;
		}

		self::$sending = true;
		$order->update_meta_data( self::META_ADMIN_ALERT, 'yes' );
		$order->save();
		self::$sending = false;

		Repleo_Bot_Support_Logger::debug( sprintf( '[alert] Order #%d announced to the shop owner.', $order_id ) );

		return true;
	}

	/**
	 * Whether the order counts as paid — processing or completed, by
	 * WooCommerce's own list of paid statuses.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @return bool
	 */
	private static function is_paid_order( $order ) {
		if ( method_exists( $order, 'is_paid' ) ) {
			return (bool) $order->is_paid();
		}

		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );

		return in_array( $order->get_status(), (array) $paid, true );
	}

	/**
	 * The order total, worked out from the lines if it is not stored yet.
	 *
	 * A zero total on an order that clearly has items means the alert caught
	 * it before WooCommerce finished its sums. Printing that zero would make
	 * the shop owner think something was free.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	private static function order_total( $order ) {
		$total = (float) $order->get_total();

		if ( $total > 0 ) {
			return $total;
		}

		$sum = 0.0;

		foreach ( $order->get_items() as $item ) {
			$sum += (float) $item->get_total();
		}

		$sum += (float) $order->get_shipping_total();

		return $sum;
	}

	/**
	 * Format an amount the way the chat does.
	 *
	 * Repleo_Bot_Bot_Product_Presenter would do this, but it is built for a live
	 * conversation and needs a messenger client and a keyboard to exist.
	 * An order alert has neither — it can be raised by a website checkout
	 * with no chat anywhere in sight.
	 *
	 * @param float|string $amount Raw amount.
	 * @return string
	 */
	private static function format_price( $amount ) {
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
	 * Build the alert body.
	 *
	 * Written to be read on a phone: what was bought, by whom, where it goes,
	 * and what it is worth — without opening a laptop.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function compose_admin_alert( $order ) {
		$lang = Repleo_Bot_Support_Options::get( 'reply_language', 'fa' );
		$lang = in_array( $lang, Repleo_Bot_Core_I18n::languages(), true ) ? $lang : Repleo_Bot_Core_I18n::FALLBACK;

		Repleo_Bot_Core_I18n::apply_wp_locale( $lang );

		$platform = (string) $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_PLATFORM );
		$source    = '' !== $platform ? $platform : Repleo_Bot_Core_I18n::t( 'admin_source_website', $lang );

		$lines = array();

		$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_heading', $lang, $order->get_order_number() );
		$lines[] = '';

		foreach ( $order->get_items() as $item ) {
			$lines[] = Repleo_Bot_Core_I18n::t(
				'admin_order_item',
				$lang,
				Repleo_Bot_Support_Product_Name::item( $item ),
				(int) $item->get_quantity(),
				self::format_price( $item->get_total() )
			);
		}

		$shipping = (float) $order->get_shipping_total();

		if ( $shipping > 0 ) {
			$lines[] = '';
			$lines[] = Repleo_Bot_Core_I18n::t(
				'order_shipping_line',
				$lang,
				wp_strip_all_tags( (string) $order->get_shipping_method() ),
				self::format_price( $shipping )
			);
		}

		$lines[] = '';
		$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_total', $lang, self::format_price( self::order_total( $order ) ) );
		$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_status', $lang, wc_get_order_status_name( $order->get_status() ) );
		$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_source', $lang, $source );

		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$phone = trim( (string) $order->get_billing_phone() );

		if ( '' !== $name || '' !== $phone ) {
			$lines[] = '';
			$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_customer', $lang, $name, $phone );
		}

		$address = trim(
			$order->get_shipping_city() . ' ' . $order->get_shipping_address_1() . ' ' . $order->get_shipping_postcode()
		);

		if ( '' === $address ) {
			$address = trim(
				$order->get_billing_city() . ' ' . $order->get_billing_address_1() . ' ' . $order->get_billing_postcode()
			);
		}

		if ( '' !== $address ) {
			$lines[] = Repleo_Bot_Core_I18n::t( 'admin_order_address', $lang, $address );
		}

		$lines[] = '';
		$lines[] = $order->get_edit_order_url();

		Repleo_Bot_Core_I18n::restore_wp_locale();

		return implode( "\n", $lines );
	}

	/**
	 * Deliver a catalogue message to the order's chat.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Catalogue key.
	 * @return bool
	 */
	private function send( $order_id, $key ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		$platform = $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_PLATFORM );
		$chat_id  = $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_CHAT_ID );
		$lang     = $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_LANG );

		if ( ! $platform || ! $chat_id ) {
			return false;
		}

		$client = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client || ! $client->is_configured() ) {
			return false;
		}

		$lang = $lang ? $lang : Repleo_Bot_Core_I18n::FALLBACK;
		$text = Repleo_Bot_Core_I18n::t( $key, $lang, $order->get_order_number() );

		$result = $client->send_message( $chat_id, $text );

		if ( is_wp_error( $result ) ) {
			Repleo_Bot_Support_Logger::warning(
				sprintf( 'Could not notify order #%d: %s', $order_id, $result->get_error_message() )
			);

			return false;
		}

		return true;
	}
}
