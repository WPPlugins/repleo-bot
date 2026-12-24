<?php
/**
 * Sends a request to Repleo (https://repleo.app).
 *
 * Holds the address of Repleo's service and the rule for trying the next
 * address of a list (a list has more than one entry only when a developer
 * filter adds one):
 *
 *   • Idempotent calls (token check) move on after any failure.
 *   • Calls that make Repleo do something visible — write a reply, send a
 *     message to a customer — move on only when it is certain the request
 *     never arrived: DNS, connect, TLS handshake, or a page that is not
 *     Repleo's own answer. A read timeout or a 504 means Repleo may already
 *     be working on it, and sending it again could answer the customer twice.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Support_Route {


	/** Repleo's service. */
	const HOST_MAIN = 'https://repleo.app';

	/** Retry policy: move on after any failure. */
	const POLICY_ANY = 'any';

	/** Retry policy: move on only when the request surely never arrived. */
	const POLICY_SAFE = 'safe';

	/**
	 * Hosts to try, in order.
	 *
	 * @return string[]
	 */
	public static function hosts() {
		return array( self::HOST_MAIN );
	}

	/**
	 * Full URLs for one path, in the order they should be tried.
	 *
	 * @param string $path Path starting with a slash, e.g. /repleo/woo-bot.php.
	 * @return string[]
	 */
	public static function urls( $path ) {
		$path = '/' . ltrim( (string) $path, '/' );
		$urls = array();

		foreach ( self::hosts() as $host ) {
			$urls[] = $host . $path;
		}

		return $urls;
	}

	/**
	 * POST to the first route that answers.
	 *
	 * @param string[] $urls   URLs in order (from urls(), or a single filtered URL).
	 * @param array    $args   wp_remote_post() arguments.
	 * @param string   $policy POLICY_ANY or POLICY_SAFE.
	 * @return array|WP_Error The response that was accepted, or the last error.
	 */
	public static function post( array $urls, array $args, $policy = self::POLICY_SAFE ) {
		$urls     = array_values( array_filter( $urls ) );
		$last     = new WP_Error( 'repleo_bot_route_none', 'No route.' );
		$count    = count( $urls );

		foreach ( $urls as $index => $url ) {
			$response = wp_remote_post( $url, $args );
			$is_last  = ( $index === $count - 1 );

			$retry = self::should_retry( $response, $policy );

			if ( ! $retry || $is_last ) {
				return $response;
			}

			Repleo_Bot_Support_Logger::warning(
				'[route] Moving to the next Repleo address.',
				array(
					'url'   => $url,
					'error' => is_wp_error( $response )
						? $response->get_error_message()
						: 'HTTP ' . (int) wp_remote_retrieve_response_code( $response ),
				)
			);

			$last = $response;
		}

		return $last;
	}

	/**
	 * Whether a response justifies trying the next route.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $policy   Retry policy.
	 * @return bool
	 */
	public static function should_retry( $response, $policy ) {
		if ( self::POLICY_ANY === $policy ) {
			if ( is_wp_error( $response ) ) {
				return true;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			// A JSON body below 500 is Repleo's own answer — including a
			// rejected token — and the other route would say the same.
			if ( $code < 500 && self::is_json( $response ) ) {
				return false;
			}

			return true;
		}

		if ( is_wp_error( $response ) ) {
			return self::is_unreachable( $response );
		}

		return self::is_cdn_page( $response );
	}

	/**
	 * A transport error that happened before the request could reach Repleo.
	 *
	 * @param array|WP_Error $response Response.
	 * @return bool
	 */
	public static function is_unreachable( $response ) {
		if ( ! is_wp_error( $response ) ) {
			return false;
		}

		$message = (string) $response->get_error_message();

		// "Operation timed out after N ms with 0 bytes received" is NOT here
		// on purpose: by then the request was sent and may be in progress.
		$patterns = array(
			'Could not resolve',
			'Resolving timed out',
			'Connection timed out after',
			'Failed to connect',
			'Couldn\'t connect',
			'Connection refused',
			'Network is unreachable',
			'No route to host',
			'SSL_connect',
			'SSL connect error',
			'SSL connection timeout',
			'SSL certificate',
			'certificate verify',
			'handshake',
			'A valid URL was not provided',
		);

		foreach ( $patterns as $pattern ) {
			if ( false !== stripos( $message, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A page served by something in front of Repleo, not by Repleo.
	 *
	 * Repleo always answers in JSON. An HTML or empty body means a CDN error
	 * page, a block page or a missing path — the request did not get through.
	 * 500 and 504 stay put: the request reached Repleo (or may have).
	 *
	 * @param array $response Response.
	 * @return bool
	 */
	public static function is_cdn_page( $response ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( in_array( $code, array( 500, 504 ), true ) ) {
			return false;
		}

		return ! self::is_json( $response );
	}

	/**
	 * Whether the body decodes to a JSON object or array.
	 *
	 * @param array $response Response.
	 * @return bool
	 */
	private static function is_json( $response ) {
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $decoded );
	}
}
