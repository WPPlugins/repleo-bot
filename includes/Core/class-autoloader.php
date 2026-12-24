<?php
/**
 * Simple PSR-style autoloader mapping Repleo_Bot_<Dir>_<Class-Name> to
 * includes/<Dir>/class-<class-name>.php
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Core_Autoloader {

	/**
	 * Directory segments that must keep a specific casing on disk.
	 *
	 * @var array<string,string>
	 */
	private static $dir_map = array(
		'core'        => 'Core',
		'support'     => 'Support',
		'api'         => 'API',
		'ai'          => 'AI',
		'webhook'     => 'Webhook',
		'store'       => 'Store',
		'bot'         => 'Bot',
		'woocommerce' => 'WooCommerce',
		'admin'       => 'Admin',
		'sync'        => 'Sync',
	);

	/**
	 * Register the autoloader.
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Attempt to load a class.
	 *
	 * @param string $class Fully qualified class name.
	 */
	public static function load( $class ) {
		if ( 0 !== strpos( $class, 'Repleo_Bot_' ) ) {
			return;
		}

		$parts = explode( '_', substr( $class, 11 ) );

		if ( count( $parts ) < 2 ) {
			return;
		}

		$dir_key = strtolower( array_shift( $parts ) );

		if ( ! isset( self::$dir_map[ $dir_key ] ) ) {
			return;
		}

		$directory = self::$dir_map[ $dir_key ];
		$filename  = 'class-' . strtolower( implode( '-', $parts ) ) . '.php';
		$path      = REPLEO_BOT_PATH . 'includes/' . $directory . '/' . $filename;

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
