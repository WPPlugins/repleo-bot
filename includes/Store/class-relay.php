<?php
/**
 * Hands a cart reminder to Repleo for channels this site cannot deliver on.
 *
 * The abandoned-cart reminder already works for Bale and Telegram: this site
 * holds a bot token and sends the message itself. Instagram has no token, and
 * a shop hosted inside Iran cannot reach Meta at all — so the message would
 * simply never be sent, which is exactly the bug this class fixes.
 *
 * The direction here is the opposite of the Store API. There, Repleo calls in.
 * Here, this site calls out to Repleo — the same outbound path the AI
 * assistant already uses, which is known to work from inside Iran.
 *
 * Everything else stays where it is: the queue, the two reminder stages, the
 * timing, the language and the message text are all still produced by
 * Repleo_Bot_Bot_Followup. This class only carries the finished message.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Store_Relay {

	/**
	 * The Repleo endpoint that delivers relayed messages.
	 *
	 * Hard-coded for the same reason the AI endpoint is: the URL is part of
	 * the service, not a setting a shop owner should have to know.
	 */
	const ENDPOINT = 'https://repleo.app/repleo/woo-followup.php';

	/** The same service as a path, reachable through either route. */
	const PATH = '/repleo/woo-followup.php';

	/** How long to wait for Repleo, in seconds. */
	const TIMEOUT = 15;

	/**
	 * Platforms Repleo delivers on this site's behalf.
	 *
	 * @return string[]
	 */
	public static function platforms() {
		/**
		 * Filter the platforms whose messages are relayed through Repleo.
		 *
		 * @param string[] $platforms Platform slugs.
		 */
		return apply_filters( 'repleo_bot_store_relay_platforms', array( 'instagram' ) );
	}

	/**
	 * Whether a reminder for this platform can be relayed.
	 *
	 * @param string $platform Platform slug.
	 * @return bool
	 */
	public static function handles( $platform ) {
		if ( ! in_array( $platform, self::platforms(), true ) ) {
			return false;
		}

		// The same switch that governs the Store API governs this: a shop
		// owner who turns Repleo off should not keep sending through it.
		return Repleo_Bot_Store_Auth::is_enabled();
	}

	/**
	 * Send one cart reminder through Repleo.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $body     The finished reminder text.
	 * @param string     $lang     Language code.
	 * @param int        $stage    1 or 2.
	 * @return bool Whether Repleo accepted it.
	 */
	public static function reminder( $platform, $chat_id, $body, $lang, $stage ) {
		$token = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		if ( '' === $token || '' === trim( (string) $body ) ) {
			return false;
		}

		$payload = array(
			'token'    => $token,
			'kind'     => 'cart_reminder',
			'platform' => $platform,
			'chat_id'  => (string) $chat_id,
			'lang'     => $lang,
			'stage'    => (int) $stage,
			'text'     => $body,
			'site'     => home_url( '/' ),
		);

		// A reminder is a message to a customer: the second route is used
		// only when the first one surely never received it.
		$response = Repleo_Bot_Support_Route::post(
			self::endpoints(),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 2,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
			),
			Repleo_Bot_Support_Route::POLICY_SAFE
		);

		if ( is_wp_error( $response ) ) {
			Repleo_Bot_Support_Logger::warning(
				'[store] Reminder relay failed.',
				array(
					'platform' => $platform,
					'error'    => $response->get_error_message(),
				)
			);

			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $data['success'] ) ) {
			Repleo_Bot_Support_Logger::warning(
				'[store] Reminder relay rejected.',
				array(
					'platform' => $platform,
					'status'   => $code,
					'reason'   => isset( $data['error'] ) ? (string) $data['error'] : '',
				)
			);

			return false;
		}

		Repleo_Bot_Support_Logger::debug( '[store] Reminder relayed for ' . $platform );

		return true;
	}

	/**
	 * Resolve the endpoint.
	 *
	 * @return string
	 */
	private static function endpoint() {
		/**
		 * Filter the relay endpoint (developer use only).
		 *
		 * @param string $endpoint Endpoint URL.
		 */
		return apply_filters( 'repleo_bot_store_relay_endpoint', self::ENDPOINT );
	}

	/**
	 * Every URL to try, in order. A filtered endpoint is used alone.
	 *
	 * @return string[]
	 */
	private static function endpoints() {
		$endpoint = self::endpoint();

		if ( self::ENDPOINT !== $endpoint ) {
			return array( $endpoint );
		}

		return Repleo_Bot_Support_Route::urls( self::PATH );
	}
}
