<?php
/**
 * Authentication for the Store API.
 *
 * The Store API is the reverse of the messenger webhook: instead of a
 * messenger pushing a customer message into this site, the Repleo service
 * pulls catalogue data and pushes cart actions in. It exists because
 * Instagram cannot be served the way Bale and Telegram are — there is no bot
 * token to hold, the webhook belongs to Repleo's Meta app, and a store inside
 * Iran cannot reach graph.instagram.com at all.
 *
 * Because these routes accept no WordPress credentials, every request is
 * authenticated three ways at once:
 *
 *   • the caller presents the same Repleo service token the shop owner
 *     already pasted into the AI tab, compared with hash_equals();
 *   • the request body carries an HMAC-SHA256 signature over
 *     timestamp + route + body hash, so a leaked token alone is not enough
 *     to forge a call against a modified body;
 *   • the timestamp must be recent and its signature unused, which closes
 *     the replay window.
 *
 * Signature base string (exactly, with real newlines):
 *
 *     {timestamp}\n{route}\n{sha256_hex_of_raw_body}
 *
 * where {route} is the action segment only — "search", "cart-add" and so on.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Store_Auth {

	/** Token header, as WordPress normalises it. */
	const HEADER_TOKEN = 'x_repleo_token';

	/** Unix timestamp header. */
	const HEADER_TIMESTAMP = 'x_repleo_timestamp';

	/** Hex HMAC-SHA256 header. */
	const HEADER_SIGNATURE = 'x_repleo_signature';

	/** How far a timestamp may drift, in seconds. */
	const MAX_SKEW = 300;

	/** Transient prefix for spent signatures. */
	const NONCE_PREFIX = 'repleo_bot_usedsig_';

	/** Transient prefix for the per-minute counter. */
	const RATE_PREFIX = 'repleo_bot_srate_';

	/** Maximum accepted calls per minute. */
	const RATE_LIMIT = 240;

	/** Option holding diagnostics about the last accepted call. */
	const LAST_CALL_OPTION = 'repleo_bot_store_last_call';

	/**
	 * The shared secret.
	 *
	 * Defaults to the Repleo service token so that connecting the store
	 * needs no second credential: the shop owner pastes one token, and both
	 * directions of traffic are authenticated with it. A site that wants an
	 * independent secret can set `store_secret`.
	 *
	 * @return string
	 */
	public static function secret() {
		$override = trim( (string) Repleo_Bot_Support_Options::get( 'store_secret' ) );

		if ( '' !== $override ) {
			return $override;
		}

		return trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );
	}

	/**
	 * Whether the Store API should answer at all.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( ! Repleo_Bot_Support_Options::is( 'store_api_enabled' ) ) {
			return false;
		}

		return '' !== self::secret();
	}

	/**
	 * Build a signature. Shared by the verifier and by the admin self-test so
	 * both sides can never drift apart.
	 *
	 * @param string $secret    Shared secret.
	 * @param int    $timestamp Unix timestamp.
	 * @param string $route     Action segment.
	 * @param string $body      Raw request body.
	 * @return string Hex digest.
	 */
	public static function sign( $secret, $timestamp, $route, $body ) {
		$base = (int) $timestamp . "\n" . $route . "\n" . hash( 'sha256', (string) $body );

		return hash_hmac( 'sha256', $base, (string) $secret );
	}

	/**
	 * Verify an incoming request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $route   Action segment.
	 * @return true|WP_Error True when the caller is trusted.
	 */
	public static function verify( WP_REST_Request $request, $route ) {
		if ( ! self::is_enabled() ) {
			return new WP_Error(
				'bcp_store_disabled',
				__( 'The store connection is switched off on this site.', 'repleo-bot' ),
				array( 'status' => 403 )
			);
		}

		$secret = self::secret();

		$token     = (string) $request->get_header( self::HEADER_TOKEN );
		$timestamp = (int) $request->get_header( self::HEADER_TIMESTAMP );
		$signature = (string) $request->get_header( self::HEADER_SIGNATURE );

		if ( '' === $token || '' === $signature || ! $timestamp ) {
			return self::reject( 'Missing authentication headers.' );
		}

		/*
		 * The token check is first because it is the cheap one, but it is
		 * done with hash_equals so a wrong token cannot be discovered by
		 * timing the response.
		 */
		$expected_token = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		if ( '' === $expected_token || ! hash_equals( $expected_token, $token ) ) {
			return self::reject( 'Token rejected.' );
		}

		$drift = abs( time() - $timestamp );

		if ( $drift > self::MAX_SKEW ) {
			return self::reject( sprintf( 'Timestamp out of range (%d seconds).', $drift ) );
		}

		$body     = (string) $request->get_body();
		$expected = self::sign( $secret, $timestamp, $route, $body );

		if ( ! hash_equals( $expected, $signature ) ) {
			return self::reject( 'Signature mismatch.' );
		}

		// A signature is single-use for as long as its timestamp stays valid.
		if ( ! self::claim_signature( $signature ) ) {
			return self::reject( 'Signature already used.' );
		}

		if ( ! self::within_rate_limit() ) {
			return new WP_Error(
				'bcp_store_rate_limited',
				__( 'Too many store requests. Try again shortly.', 'repleo-bot' ),
				array( 'status' => 429 )
			);
		}

		self::remember_call( $route );

		return true;
	}

	/**
	 * Mark a signature as used, atomically.
	 *
	 * The row is written with one INSERT IGNORE on the options table's unique
	 * option_name key, so of two identical requests arriving at the same
	 * moment only one can claim it, and it cannot be evicted early the way a
	 * cached transient can. The row holds its expiry time; a row left over
	 * after that time may be claimed again (its timestamp is by then outside
	 * the accepted window anyway). Expired rows are removed now and then.
	 *
	 * @param string $signature Request signature.
	 * @return bool True when this request is the first to use it.
	 */
	private static function claim_signature( $signature ) {
		global $wpdb;

		$name    = self::NONCE_PREFIX . md5( $signature );
		$now     = time();
		$expires = $now + ( self::MAX_SKEW * 2 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic claim; the options API has no insert-if-absent.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) $expires ) );

		if ( 1 !== (int) $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$reclaimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) $expires, $name, $now ) );

			if ( 1 !== (int) $reclaimed ) {
				return false;
			}
		}

		// Clean up expired rows on roughly one request in fifty.
		if ( 0 === wp_rand( 0, 49 ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 500", $wpdb->esc_like( self::NONCE_PREFIX ) . '%', $now ) );
		}

		return true;
	}

	/**
	 * Count calls in the current minute.
	 *
	 * @return bool
	 */
	private static function within_rate_limit() {
		$key   = self::RATE_PREFIX . gmdate( 'YmdHi' );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT ) {
			return false;
		}

		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Record the last accepted call so the admin screen can prove the link
	 * is live without asking the shop owner to read a log file.
	 *
	 * @param string $route Action segment.
	 */
	private static function remember_call( $route ) {
		update_option(
			self::LAST_CALL_OPTION,
			array(
				'route' => sanitize_key( $route ),
				'time'  => time(),
			),
			false
		);
	}

	/**
	 * Read the last accepted call.
	 *
	 * @return array{route:string,time:int}|null
	 */
	public static function last_call() {
		$stored = get_option( self::LAST_CALL_OPTION );

		if ( ! is_array( $stored ) || empty( $stored['time'] ) ) {
			return null;
		}

		return array(
			'route' => isset( $stored['route'] ) ? (string) $stored['route'] : '',
			'time'  => (int) $stored['time'],
		);
	}

	/**
	 * Log and return a uniform 401.
	 *
	 * The message sent back is deliberately vague; the specific reason goes
	 * to the log where only the shop owner sees it.
	 *
	 * @param string $reason Internal reason.
	 * @return WP_Error
	 */
	private static function reject( $reason ) {
		Repleo_Bot_Support_Logger::warning( '[store] Request rejected: ' . $reason );

		return new WP_Error(
			'bcp_store_unauthorised',
			__( 'This request could not be authenticated.', 'repleo-bot' ),
			array( 'status' => 401 )
		);
	}
}
