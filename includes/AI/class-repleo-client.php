<?php
/**
 * Client for the Repleo conversational AI service.
 *
 * The remote service receives the customer's message plus a compact catalogue
 * context and returns a reply that may contain inline directives such as
 * [SEARCH: ...]. Directive parsing lives in Repleo_Bot_AI_Directive_Parser.
 *
 * Note for store owners: when the AI is enabled, customer messages leave your
 * server and are processed by the configured endpoint. Disclose this in your
 * privacy policy.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_AI_Repleo_Client {

	/**
	 * The Repleo service endpoint. Hard-coded by design: the URL is part of
	 * the product contract, not a user setting, so it is never rendered in
	 * the admin UI. Developers can still override it with the
	 * `repleo_bot_ai_endpoint` filter.
	 */
	const ENDPOINT = 'https://repleo.app/repleo/woo-bot.php';

	/**
	 * The same service as a path, for Repleo_Bot_Support_Route.
	 */
	const PATH = '/repleo/woo-bot.php';

	/**
	 * Whether the AI layer is switched on and configured.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! Repleo_Bot_Support_Options::is( 'ai_enabled' ) ) {
			return false;
		}

		$token = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		if ( '' === $token ) {
			return false;
		}

		// Any usable address is enough (wp_http_validate_url() resolves the host).
		foreach ( $this->endpoints() as $url ) {
			if ( wp_http_validate_url( $url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ask the AI service for a reply.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat identifier.
	 * @param string     $text     Customer message.
	 * @param string     $lang     Detected language code.
	 * @return array|WP_Error Normalised response array.
	 */
	public function ask( $platform, $chat_id, $text, $lang = 'fa', array $media = array() ) {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'repleo_bot_ai_disabled', __( 'The AI service is not configured.', 'repleo-bot' ) );
		}

		$timeout  = (int) Repleo_Bot_Support_Options::get( 'ai_timeout', 25 );
		$timeout  = max( 5, min( 60, $timeout ) );

		// Understanding a voice note or a picture means a transcription or a
		// vision call before the reply is even written, so the usual text
		// timeout is not enough. Too short and the shop sees "could not
		// reach the service" while the work was actually going fine.
		if ( ! empty( $media['bytes'] ) ) {
			$timeout = max( $timeout, 60 );
		}

		$body = array(
			'token'     => Repleo_Bot_Support_Options::get( 'ai_token' ),
			'platform'  => $platform,
			'chat_id'   => (string) $chat_id,
			'text'      => $text,
			'lang'      => $lang,
			'site'      => home_url( '/' ),
			'currency'  => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'client'    => 'repleo-bot/' . REPLEO_BOT_VERSION,
		);

		// Media travels as bytes, not as a link. A messenger file URL carries
		// the bot token inside it, and Bale's file host is not reachable from
		// outside Iran — so the shop downloads and forwards the content.
		if ( ! empty( $media['bytes'] ) && ! empty( $media['kind'] ) ) {
			$body['media_type']   = (string) $media['kind'];
			$body['media_base64'] = base64_encode( $media['bytes'] );
			$body['media_name']   = isset( $media['name'] ) ? (string) $media['name'] : '';
		}

		/**
		 * Filter the payload sent to the AI service.
		 *
		 * @param array  $body     Request body.
		 * @param string $platform Platform slug.
		 * @param string $text     Customer message.
		 */
		$body = apply_filters( 'repleo_bot_ai_request_body', $body, $platform, $text );

		// Moves to the second route only when the first one surely never
		// received the message — a reply must never be produced twice.
		$response = Repleo_Bot_Support_Route::post(
			$this->endpoints(),
			array(
				'timeout'    => $timeout,
				'sslverify'  => true,
				'headers'    => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'       => wp_json_encode( $body, JSON_UNESCAPED_UNICODE ),
				'user-agent' => 'RepleoBot/' . REPLEO_BOT_VERSION,
			),
			Repleo_Bot_Support_Route::POLICY_SAFE
		);

		if ( is_wp_error( $response ) ) {
			Repleo_Bot_Support_Logger::warning( 'AI transport failure: ' . $response->get_error_message() );

			return $response;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			Repleo_Bot_Support_Logger::warning( 'AI returned an unreadable body.' );

			return new WP_Error( 'repleo_bot_ai_bad_response', __( 'The AI service returned an unreadable response.', 'repleo-bot' ) );
		}

		if ( empty( $decoded['success'] ) ) {
			$message = isset( $decoded['error'] ) ? $decoded['error'] : __( 'Unknown AI error', 'repleo-bot' );

			Repleo_Bot_Support_Logger::warning( 'AI reported an error: ' . $message );

			return new WP_Error( 'repleo_bot_ai_error', $message );
		}

		return $this->normalise( $decoded );
	}

	/**
	 * Check that a token is accepted by the service.
	 *
	 * Sent as a probe rather than a real question: `probe` tells the service
	 * this is a credential check, and the empty text means there is nothing
	 * to answer even if an older endpoint ignores the flag. Any HTTP-level
	 * rejection (401/403) is reported as a bad token; a service that simply
	 * does not recognise the probe still proves the token was accepted.
	 *
	 * @param string $token Token to check.
	 * @return string|WP_Error Account name (possibly empty) on success.
	 */
	public function verify_token( $token ) {
		$token = trim( (string) $token );

		if ( '' === $token ) {
			return new WP_Error( 'repleo_bot_ai_no_token', __( 'Enter a token first.', 'repleo-bot' ) );
		}

		// A credential check is safe to repeat, so any failure on the first
		// route moves on to the second.
		$response = Repleo_Bot_Support_Route::post(
			$this->endpoints(),
			array(
				'timeout'    => 20,
				'sslverify'  => true,
				'headers'    => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'       => wp_json_encode(
					array(
						'token'  => $token,
						'probe'  => true,
						'text'   => '',
						'site'   => home_url( '/' ),
						'client' => 'repleo-bot/' . REPLEO_BOT_VERSION,
					),
					JSON_UNESCAPED_UNICODE
				),
				'user-agent' => 'RepleoBot/' . REPLEO_BOT_VERSION,
			),
			Repleo_Bot_Support_Route::POLICY_ANY
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'repleo_bot_ai_unreachable',
				__( 'Could not reach the Repleo service. Check that your host allows outgoing HTTPS requests.', 'repleo-bot' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return new WP_Error( 'repleo_bot_ai_bad_token', __( 'That token was rejected.', 'repleo-bot' ) );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'repleo_bot_ai_bad_response',
				__( 'The Repleo service returned an unreadable response.', 'repleo-bot' )
			);
		}

		// An explicit failure that names the token is a real rejection.
		// Anything else — including "nothing to answer" — means the
		// credential passed.
		if ( empty( $decoded['success'] ) && ! empty( $decoded['error'] ) ) {
			$error = (string) $decoded['error'];

			if ( preg_match( '/token|auth|invalid|unauthor|forbidden|expired/i', $error ) ) {
				return new WP_Error( 'repleo_bot_ai_bad_token', $error );
			}
		}

		return isset( $decoded['account'] ) ? sanitize_text_field( $decoded['account'] ) : '';
	}

	/**
	 * Resolve the service endpoint.
	 *
	 * @return string
	 */
	private function endpoint() {
		/**
		 * Filter the Repleo endpoint (developer use only).
		 *
		 * @param string \$endpoint Endpoint URL.
		 */
		return apply_filters( 'repleo_bot_ai_endpoint', self::ENDPOINT );
	}

	/**
	 * Every URL to try, in order.
	 *
	 * A developer override through `repleo_bot_ai_endpoint` is used alone and as
	 * given. Otherwise the request goes to repleo.app.
	 *
	 * @return string[]
	 */
	private function endpoints() {
		$endpoint = $this->endpoint();

		if ( self::ENDPOINT !== $endpoint ) {
			return array( $endpoint );
		}

		return Repleo_Bot_Support_Route::urls( self::PATH );
	}

	/**
	 * Reduce the raw service response to the fields this plugin uses.
	 *
	 * @param array $raw Decoded response.
	 * @return array
	 */
	private function normalise( array $raw ) {
		return array(
			'reply'     => isset( $raw['reply'] ) ? (string) $raw['reply'] : '',
			'media_url' => isset( $raw['media_url'] ) ? esc_url_raw( $raw['media_url'] ) : '',
			'status'    => isset( $raw['status'] ) ? sanitize_key( $raw['status'] ) : '',
			'silent'    => isset( $raw['status'] ) && in_array( $raw['status'], array( 'debounced', 'human_mode' ), true ),
		);
	}
}
