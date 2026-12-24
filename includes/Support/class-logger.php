<?php
/**
 * Logging facade. Prefers the WooCommerce logger (rotates, respects
 * WC log retention) and falls back to a small ring buffer in the options
 * table so the admin screen always has something to show.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Support_Logger {

	const BUFFER_KEY  = 'repleo_bot_log_buffer';
	const BUFFER_SIZE = 200;
	const SOURCE      = 'repleo-bot';

	/**
	 * Severity ranking used to honour the configured log level.
	 *
	 * @var array<string,int>
	 */
	private static $levels = array(
		'debug'   => 10,
		'info'    => 20,
		'warning' => 30,
		'error'   => 40,
	);

	/**
	 * Write a debug entry.
	 *
	 * @param string $message Message.
	 * @param mixed  $context Extra data.
	 */
	public static function debug( $message, $context = array() ) {
		self::log( 'debug', $message, $context );
	}

	/**
	 * Write an info entry.
	 *
	 * @param string $message Message.
	 * @param mixed  $context Extra data.
	 */
	public static function info( $message, $context = array() ) {
		self::log( 'info', $message, $context );
	}

	/**
	 * Write a warning entry.
	 *
	 * @param string $message Message.
	 * @param mixed  $context Extra data.
	 */
	public static function warning( $message, $context = array() ) {
		self::log( 'warning', $message, $context );
	}

	/**
	 * Write an error entry.
	 *
	 * @param string $message Message.
	 * @param mixed  $context Extra data.
	 */
	public static function error( $message, $context = array() ) {
		self::log( 'error', $message, $context );
	}

	/**
	 * Core write routine.
	 *
	 * @param string $level   One of debug|info|warning|error.
	 * @param string $message Message.
	 * @param mixed  $context Extra data (redacted before writing).
	 */
	public static function log( $level, $message, $context = array() ) {
		if ( ! Repleo_Bot_Support_Options::is( 'logging_enabled' ) ) {
			return;
		}

		$min = Repleo_Bot_Support_Options::get( 'log_level', 'info' );

		if ( self::rank( $level ) < self::rank( $min ) ) {
			return;
		}

		$message = Repleo_Bot_Support_Redactor::scrub_string( (string) $message );
		$context = Repleo_Bot_Support_Redactor::scrub( $context );

		$line = $message;

		if ( ! empty( $context ) ) {
			$line .= ' ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE );
		}

		if ( function_exists( 'wc_get_logger' ) ) {
			$logger = wc_get_logger();

			if ( $logger ) {
				$logger->log( $level, $line, array( 'source' => self::SOURCE ) );
			}
		}

		self::push_buffer( $level, $line );
	}

	/**
	 * Append to the in-DB ring buffer.
	 *
	 * @param string $level Severity.
	 * @param string $line  Rendered line.
	 */
	private static function push_buffer( $level, $line ) {
		$buffer = get_option( self::BUFFER_KEY, array() );

		if ( ! is_array( $buffer ) ) {
			$buffer = array();
		}

		$buffer[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => mb_substr( $line, 0, 1000 ),
		);

		if ( count( $buffer ) > self::BUFFER_SIZE ) {
			$buffer = array_slice( $buffer, -self::BUFFER_SIZE );
		}

		update_option( self::BUFFER_KEY, $buffer, false );
	}

	/**
	 * Read the buffered entries, newest first.
	 *
	 * @param int $limit How many entries.
	 * @return array
	 */
	public static function recent( $limit = 50 ) {
		$buffer = get_option( self::BUFFER_KEY, array() );

		if ( ! is_array( $buffer ) ) {
			return array();
		}

		return array_slice( array_reverse( $buffer ), 0, $limit );
	}

	/**
	 * Empty the buffer.
	 */
	public static function clear() {
		delete_option( self::BUFFER_KEY );
	}

	/**
	 * Numeric rank of a level name.
	 *
	 * @param string $level Level name.
	 * @return int
	 */
	private static function rank( $level ) {
		return isset( self::$levels[ $level ] ) ? self::$levels[ $level ] : 20;
	}
}
