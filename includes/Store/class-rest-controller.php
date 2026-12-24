<?php
/**
 * REST routes that let the Repleo service drive this shop.
 *
 * One route per action under repleo/v1/store/, all POST, all authenticated by
 * Repleo_Bot_Store_Auth. The action segment is part of the signed material, so a
 * signature minted for "search" cannot be replayed against "checkout".
 *
 * Every response uses the same envelope:
 *
 *     { "success": true,  "action": "search", "data": { ... } }
 *     { "success": false, "action": "search", "code": "...", "error": "..." }
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Store_Rest_Controller {

	/*
	 * Note: the Store API error codes (bcp_store_disabled, bcp_store_empty_cart,
	 * …) are part of the API contract with Repleo's server, which matches on
	 * them, so they keep the spelling they had before 4.2.2. They are values,
	 * not names in the global scope.
	 */


	const NAMESPACE_V1 = 'repleo/v1';

	/**
	 * Contract version. Bumped when a response shape changes in a way the
	 * Repleo side must notice; ping() reports it during the handshake.
	 */
	const API_VERSION = 1;

	/**
	 * Service layer.
	 *
	 * @var Repleo_Bot_Store_Service|null
	 */
	private $service = null;

	/**
	 * Every action this controller answers.
	 *
	 * @return string[]
	 */
	public static function actions() {
		return array(
			'ping',
			'search',
			'product',
			'images',
			'categories',
			'category-products',
			'brands',
			'brand-products',
			'cart-view',
			'cart-add',
			'cart-set',
			'cart-remove',
			'cart-clear',
			'profile',
			'profile-save',
			'profile-forget',
			'checkout',
			'shipping-methods',
			'order',
			'orders',
			'notify',
		);
	}

	/**
	 * Hook into the REST API.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'shape_denied' ), 10, 3 );
	}

	/**
	 * Permission check for every Store API route.
	 *
	 * Only Repleo, holding this site's token and signing each request with
	 * it (see Repleo_Bot_Store_Auth::verify()), gets through — and only while the
	 * owner has "Allow Repleo to reach this shop" switched on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		return Repleo_Bot_Store_Auth::verify( $request, (string) $request->get_param( 'action' ) );
	}

	/**
	 * Keep a refused call in the Store API's own answer format
	 * ({success:false, action, code, error}) that Repleo reads, instead of the
	 * generic REST error body.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function shape_denied( $response, $handler, $request ) {
		if ( ! is_wp_error( $response ) || ! is_array( $handler ) || ! isset( $handler['permission_callback'] ) ) {
			return $response;
		}

		$callback = $handler['permission_callback'];

		if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) || $callback[0] !== $this || 'permission' !== $callback[1] ) {
			return $response;
		}

		return $this->error( (string) $request->get_param( 'action' ), $response );
	}

	/**
	 * Register one route per action.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/store/(?P<action>[a-z-]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'action' => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return in_array( $value, self::actions(), true );
						},
					),
				),
			)
		);
	}

	/**
	 * Base URL shown in the admin screen.
	 *
	 * @return string
	 */
	public static function base_url() {
		return rest_url( self::NAMESPACE_V1 . '/store/' );
	}

	/**
	 * Lazily build the service.
	 *
	 * @return Repleo_Bot_Store_Service
	 */
	private function service() {
		if ( null === $this->service ) {
			$this->service = new Repleo_Bot_Store_Service();
		}

		return $this->service;
	}

	/**
	 * Handle a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		// Authenticated in permission() before this runs.
		$action = (string) $request->get_param( 'action' );

		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();

		/**
		 * Fires for every authenticated Store API call.
		 *
		 * @param string $action Action segment.
		 * @param array  $body   Request body.
		 */
		do_action( 'repleo_bot_store_request', $action, $body );

		try {
			$result = $this->dispatch( $action, $body );
		} catch ( Throwable $e ) {
			Repleo_Bot_Support_Logger::error( sprintf( '[store] %s threw: %s', $action, $e->getMessage() ) );

			return $this->error(
				$action,
				new WP_Error(
					'bcp_store_exception',
					__( 'The store could not complete that request.', 'repleo-bot' ),
					array( 'status' => 500 )
				)
			);
		}

		if ( is_wp_error( $result ) ) {
			Repleo_Bot_Support_Logger::warning(
				sprintf( '[store] %s failed: %s', $action, $result->get_error_message() )
			);

			return $this->error( $action, $result );
		}

		Repleo_Bot_Support_Logger::debug( sprintf( '[store] %s ok', $action ) );

		/**
		 * Filter a successful Store API payload.
		 *
		 * @param array  $result Response data.
		 * @param string $action Action segment.
		 * @param array  $body   Request body.
		 */
		$result = apply_filters( 'repleo_bot_store_response', $result, $action, $body );

		return new WP_REST_Response(
			array(
				'success' => true,
				'action'  => $action,
				'data'    => $result,
			),
			200
		);
	}

	/**
	 * Route one action to the service.
	 *
	 * @param string $action Action segment.
	 * @param array  $body   Request body.
	 * @return array|WP_Error
	 */
	private function dispatch( $action, array $body ) {
		$service = $this->service();

		$platform = Repleo_Bot_Store_Service::normalise_platform( isset( $body['platform'] ) ? $body['platform'] : '' );
		$lang     = Repleo_Bot_Store_Service::normalise_lang( isset( $body['lang'] ) ? $body['lang'] : '' );
		$chat_id  = isset( $body['chat_id'] ) ? $this->clean_chat_id( $body['chat_id'] ) : '';

		// Everything that touches a cart, a profile or an order needs to know
		// whose conversation it belongs to.
		$needs_chat = array(
			'cart-view',
			'cart-add',
			'cart-set',
			'cart-remove',
			'cart-clear',
			'profile',
			'profile-save',
			'profile-forget',
			'checkout',
			'shipping-methods',
			'order',
			'orders',
		);

		if ( in_array( $action, $needs_chat, true ) && '' === $chat_id ) {
			return new WP_Error(
				'bcp_store_no_chat_id',
				__( 'A chat id is required for this action.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		switch ( $action ) {
			case 'ping':
				return $service->ping();

			case 'search':
				return $service->search(
					isset( $body['query'] ) ? $body['query'] : '',
					isset( $body['limit'] ) ? $body['limit'] : Repleo_Bot_Support_Options::get( 'results_limit', 4 ),
					$lang
				);

			case 'product':
				return $service->product(
					isset( $body['product_id'] ) ? $body['product_id'] : 0,
					$lang
				);

			case 'images':
				return $service->images(
					isset( $body['product_id'] ) ? $body['product_id'] : 0,
					isset( $body['limit'] ) ? $body['limit'] : 0,
					$lang
				);

			case 'categories':
				return $service->categories(
					isset( $body['parent'] ) ? $body['parent'] : 0,
					isset( $body['limit'] ) ? $body['limit'] : 20
				);

			case 'category-products':
				return $service->category_products(
					isset( $body['category_id'] ) ? $body['category_id'] : 0,
					isset( $body['brand_id'] ) ? $body['brand_id'] : 0,
					isset( $body['limit'] ) ? $body['limit'] : 8,
					isset( $body['orderby'] ) ? $body['orderby'] : 'popularity',
					$lang,
					isset( $body['offset'] ) ? $body['offset'] : 0
				);

			case 'brand-products':
				return $service->brand_products(
					isset( $body['brand'] ) ? $body['brand'] : '',
					isset( $body['query'] ) ? $body['query'] : '',
					isset( $body['limit'] ) ? $body['limit'] : 8,
					$lang
				);

			case 'brands':
				return $service->brands( isset( $body['category_id'] ) ? $body['category_id'] : 0 );

			case 'cart-view':
				return $service->cart_view( $platform, $chat_id, $lang );

			case 'cart-add':
				return $service->cart_add(
					$platform,
					$chat_id,
					isset( $body['product_id'] ) ? $body['product_id'] : 0,
					isset( $body['quantity'] ) ? $body['quantity'] : 1,
					$lang
				);

			case 'cart-set':
				return $service->cart_set(
					$platform,
					$chat_id,
					isset( $body['product_id'] ) ? $body['product_id'] : 0,
					isset( $body['quantity'] ) ? $body['quantity'] : 0,
					$lang
				);

			case 'cart-remove':
				return $service->cart_remove(
					$platform,
					$chat_id,
					isset( $body['product_id'] ) ? $body['product_id'] : 0,
					$lang
				);

			case 'cart-clear':
				return $service->cart_clear( $platform, $chat_id, $lang );

			case 'profile':
				return $service->profile_get( $platform, $chat_id );

			case 'profile-save':
				return $service->profile_save(
					$platform,
					$chat_id,
					isset( $body['profile'] ) && is_array( $body['profile'] ) ? $body['profile'] : array()
				);

			case 'profile-forget':
				return $service->profile_forget( $platform, $chat_id );

			case 'shipping-methods':
				return $service->shipping_methods( $platform, $chat_id, $lang );

			case 'checkout':
				return $service->checkout(
					$platform,
					$chat_id,
					$lang,
					isset( $body['profile'] ) && is_array( $body['profile'] ) ? $body['profile'] : array(),
					isset( $body['shipping_method'] ) ? $body['shipping_method'] : null
				);

			case 'order':
				return $service->order_status(
					$platform,
					$chat_id,
					isset( $body['order_id'] ) ? $body['order_id'] : 0,
					$lang
				);

			case 'orders':
				return $service->orders(
					$platform,
					$chat_id,
					isset( $body['limit'] ) ? $body['limit'] : 5
				);

			case 'notify':
				return $this->notify( $body, $chat_id );
		}

		return new WP_Error(
			'bcp_store_unknown_action',
			__( 'Unknown store action.', 'repleo-bot' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Deliver a message written by a human operator in the Repleo panel.
	 *
	 * Why this route exists: when the assistant answers, the reply travels
	 * back down the same HTTP request the shop opened, and this site sends it
	 * with its own bot token. An operator typing in the Repleo panel has no
	 * such request to answer — and Repleo does not hold this shop's Telegram
	 * or Bale token, so it cannot reach the customer on its own. The chat
	 * lives inside this site's bot, so the message has to be handed back here
	 * to be delivered.
	 *
	 * Nothing about the conversation state is touched: the assistant is
	 * already silenced on the Repleo side while an operator is in the chat.
	 *
	 * @param array  $body    Request body.
	 * @param string $chat_id Sanitised chat id.
	 * @return array|WP_Error
	 */
	private function notify( array $body, $chat_id ) {
		$platform = strtolower( trim( (string) ( isset( $body['platform'] ) ? $body['platform'] : '' ) ) );

		// Deliberately not normalise_platform(): that one falls back to
		// Instagram, which this site cannot send on at all.
		if ( ! in_array( $platform, Repleo_Bot_API_Client_Factory::platforms(), true ) ) {
			return new WP_Error(
				'bcp_store_bad_platform',
				__( 'That platform cannot be delivered from this site.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $chat_id ) {
			return new WP_Error(
				'bcp_store_no_chat_id',
				__( 'A chat id is required for this action.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		$text       = trim( (string) ( isset( $body['text'] ) ? $body['text'] : '' ) );
		$media_url  = isset( $body['media_url'] ) ? esc_url_raw( (string) $body['media_url'] ) : '';
		$media_type = strtolower( trim( (string) ( isset( $body['media_type'] ) ? $body['media_type'] : '' ) ) );

		if ( '' === $text && '' === $media_url ) {
			return new WP_Error(
				'bcp_store_empty_message',
				__( 'There is nothing to deliver.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		$client = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client || ! $client->is_configured() ) {
			return new WP_Error(
				'bcp_store_platform_unconfigured',
				__( 'That messenger is not configured on this site.', 'repleo-bot' ),
				array( 'status' => 400 )
			);
		}

		if ( '' !== $media_url ) {
			$is_photo = in_array( $media_type, array( 'image', 'photo', 'jpg', 'jpeg', 'png', 'webp' ), true );

			if ( $is_photo ) {
				$result = $client->send_photo( $chat_id, $media_url, $text );
			} else {
				// Voice, video and documents have no dedicated helper here, so
				// the customer gets the link rather than nothing at all.
				$result = $client->send_message(
					$chat_id,
					'' !== $text ? $text . "\n" . $media_url : $media_url
				);
			}
		} else {
			$result = $client->send_message( $chat_id, $text );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'sent'     => true,
			'platform' => $platform,
		);
	}

	/**
	 * Sanitise a chat id.
	 *
	 * Instagram-scoped ids are long numeric strings, so this must not be cast
	 * to int on a 32-bit build; it stays a string of safe characters.
	 *
	 * @param mixed $chat_id Raw value.
	 * @return string
	 */
	private function clean_chat_id( $chat_id ) {
		$chat_id = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $chat_id );

		return (string) mb_substr( (string) $chat_id, 0, 64 );
	}

	/**
	 * Build an error response.
	 *
	 * @param string   $action Action segment.
	 * @param WP_Error $error  Error.
	 * @return WP_REST_Response
	 */
	private function error( $action, WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;

		return new WP_REST_Response(
			array(
				'success' => false,
				'action'  => $action,
				'code'    => $error->get_error_code(),
				'error'   => $error->get_error_message(),
			),
			$status
		);
	}
}
