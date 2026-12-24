<?php
/**
 * Real-time order status sync to Repleo.
 *
 * Ported unchanged from the standalone sync plugin: on processing, completed
 * or on-hold, the order summary is posted to Repleo without waiting for an
 * answer, so checkout is never slowed down. Only while the owner has switched
 * "Send order status updates to Repleo" on.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_Orders {

	/**
	 * Register the hook.
	 */
	public static function register() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync_single_order' ), 10, 4 );
	}

	/**
	 * Endpoints, in the old plugin's order.
	 *
	 * @return array<int,array{url:string,timeout:int}>
	 */
	public static function endpoints() {
		$endpoints = array();

		$endpoints[] = array(
			'url'     => Repleo_Bot_Support_Route::HOST_MAIN . Repleo_Bot_Sync_Catalog::PATH_ORDERS,
			'timeout' => 5,
		);

		/**
		 * Filter the order sync endpoints (developer use only).
		 *
		 * @param array $endpoints List of url/timeout pairs.
		 */
		return apply_filters( 'repleo_bot_sync_order_endpoints', $endpoints );
	}

	/**
	 * Send one status change.
	 *
	 * @param int      $order_id   Order id.
	 * @param string   $old_status Previous status.
	 * @param string   $new_status New status.
	 * @param WC_Order $order      Order.
	 */
	public static function sync_single_order( $order_id, $old_status, $new_status, $order ) {
		// Off until the owner switches it on ("Send order status updates to Repleo").
		if ( ! Repleo_Bot_Sync_Module::orders_enabled() ) {
			return;
		}

		$allowed_statuses = array( 'processing', 'completed', 'on-hold' );
		if ( ! in_array( $new_status, $allowed_statuses ) ) { // phpcs:ignore WordPress.PHP.StrictInArray -- same check as the original plugin.
			return;
		}

		$api_token = get_option( 'repleo_api_token', '' );
		if ( empty( $api_token ) ) {
			return;
		}

		if ( ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

			if ( ! $order ) {
				return;
			}
		}

		$order_data = array(
			'order_id'     => $order_id,
			'old_status'   => $old_status,
			'new_status'   => $new_status,
			'total'        => $order->get_total(),
			'currency'     => $order->get_currency(),
			'date_created' => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : current_time( 'mysql' ),
		);

		foreach ( self::endpoints() as $endpoint ) {
			wp_remote_post(
				$endpoint['url'],
				array(
					'method'   => 'POST',
					'timeout'  => $endpoint['timeout'],
					'blocking' => false,
					'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
					'body'     => wp_json_encode(
						array(
							'token'      => $api_token,
							'order_data' => $order_data,
						)
					),
				)
			);
		}
	}
}
