<?php
/**
 * REST endpoints that receive updates from Bale and Telegram.
 *
 * Both routes are public by necessity — the messenger has no WordPress
 * credentials — so authenticity is established two other ways:
 *
 *   • the URL contains a 40-character secret path segment, and
 *   • Telegram additionally echoes a secret in X-Telegram-Bot-Api-Secret-Token.
 *
 * Rotating the secret in the admin screen invalidates every old URL.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Webhook_Rest_Controller {

	const NAMESPACE_V1 = 'repleo/v1';

	/**
	 * Namespace used before version 3.6.3. Still registered so webhooks
	 * registered with an older build keep working until the store owner
	 * presses "Register webhook" again.
	 */
	const LEGACY_NAMESPACE = 'balecommerce/v1';

	/**
	 * Hook into the REST API.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes() {
		foreach ( array( self::NAMESPACE_V1, self::LEGACY_NAMESPACE ) as $namespace ) {
			$this->register_namespace( $namespace );
		}
	}

	/**
	 * Register the webhook route under one namespace.
	 *
	 * @param string $namespace REST namespace.
	 */
	private function register_namespace( $namespace ) {
		register_rest_route(
			$namespace,
			'/webhook/(?P<platform>[a-z]+)/(?P<secret>[A-Za-z0-9]{20,64})',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'platform' => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return in_array( $value, Repleo_Bot_API_Client_Factory::platforms(), true );
						},
					),
					'secret'   => array(
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Permission check: only the messenger, which knows this site's secret
	 * webhook URL (and, for Telegram, sends the secret header), gets in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		$platform = (string) $request->get_param( 'platform' );
		$secret   = (string) $request->get_param( 'secret' );

		if ( ! hash_equals( Repleo_Bot_Support_Options::webhook_secret(), $secret ) ) {
			Repleo_Bot_Support_Logger::warning( 'Webhook rejected: bad secret segment.' );

			return new WP_Error( 'repleo_bot_webhook_forbidden', __( 'Forbidden.', 'repleo-bot' ), array( 'status' => 403 ) );
		}

		if ( 'telegram' === $platform ) {
			$header = (string) $request->get_header( 'x_telegram_bot_api_secret_token' );

			if ( '' !== $header && ! hash_equals( Repleo_Bot_Support_Options::webhook_secret(), $header ) ) {
				Repleo_Bot_Support_Logger::warning( 'Webhook rejected: bad Telegram secret header.' );

				return new WP_Error( 'repleo_bot_webhook_forbidden', __( 'Forbidden.', 'repleo-bot' ), array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Build the webhook URL for a platform.
	 *
	 * @param string $platform Platform slug.
	 * @return string
	 */
	public static function url_for( $platform ) {
		return rest_url(
			self::NAMESPACE_V1 . '/webhook/' . $platform . '/' . Repleo_Bot_Support_Options::webhook_secret()
		);
	}

	/**
	 * Handle an incoming update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		// The secret was checked in permission() before this runs.
		$platform = $request->get_param( 'platform' );

		if ( ! Repleo_Bot_API_Client_Factory::is_active( $platform ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$body = $request->get_json_params();

		if ( ! is_array( $body ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Answer the messenger immediately, then keep working. Long handlers
		// otherwise cause retries and duplicate replies.
		$this->finish_request();

		try {
			( new Repleo_Bot_Webhook_Update_Dispatcher() )->dispatch( $platform, $body );
		} catch ( Throwable $e ) {
			Repleo_Bot_Support_Logger::error( 'Unhandled dispatch error: ' . $e->getMessage() );
		}

		exit;
	}

	/**
	 * Flush a 200 response and let PHP continue in the background.
	 */
	private function finish_request() {
		if ( headers_sent() ) {
			return;
		}

		$payload = wp_json_encode( array( 'ok' => true ) );

		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Length: ' . strlen( $payload ) );
		header( 'Connection: close' );

		echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON literal.

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();

			return;
		}

		if ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		flush();
	}
}
