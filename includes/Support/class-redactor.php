<?php
/**
 * Strips bot tokens and other credentials out of anything headed for a log
 * file. Never log a raw request body without passing it through here first.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Support_Redactor {

	/**
	 * Keys whose values must never be written to a log.
	 *
	 * @var string[]
	 */
	private static $sensitive_keys = array(
		'token',
		'bale_token',
		'telegram_token',
		'ai_token',
		'webhook_secret',
		'secret',
		'authorization',
		'password',
		'api_key',
	);

	/**
	 * Redact a scalar, array or object recursively.
	 *
	 * @param mixed $data Anything.
	 * @return mixed
	 */
	public static function scrub( $data ) {
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}

		if ( is_array( $data ) ) {
			$clean = array();

			foreach ( $data as $key => $value ) {
				if ( is_string( $key ) && in_array( strtolower( $key ), self::$sensitive_keys, true ) ) {
					$clean[ $key ] = self::mask( (string) $value );
					continue;
				}

				$clean[ $key ] = self::scrub( $value );
			}

			return $clean;
		}

		if ( is_string( $data ) ) {
			return self::scrub_string( $data );
		}

		return $data;
	}

	/**
	 * Remove bot tokens embedded in URLs, e.g. /bot123456:AA.../sendMessage
	 *
	 * @param string $text Text to clean.
	 * @return string
	 */
	public static function scrub_string( $text ) {
		$text = preg_replace( '#/bot\d+:[A-Za-z0-9_\-]+#', '/bot***REDACTED***', $text );
		$text = preg_replace( '#\b\d{6,}:[A-Za-z0-9_\-]{20,}\b#', '***REDACTED***', $text );

		return (string) $text;
	}

	/**
	 * Mask a value, keeping just enough to identify it.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function mask( $value ) {
		$length = strlen( $value );

		if ( $length <= 6 ) {
			return str_repeat( '*', max( $length, 3 ) );
		}

		return substr( $value, 0, 3 ) . str_repeat( '*', 8 ) . substr( $value, -2 );
	}
}
