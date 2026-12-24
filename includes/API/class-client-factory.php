<?php
/**
 * Builds and caches messenger clients.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_API_Client_Factory {

	/**
	 * Instantiated clients keyed by platform.
	 *
	 * @var array<string,Repleo_Bot_API_Abstract_Client>
	 */
	private static $clients = array();

	/**
	 * Every platform this plugin knows about.
	 *
	 * @return string[]
	 */
	public static function platforms() {
		return array( 'bale', 'telegram' );
	}

	/**
	 * Get a client for a platform.
	 *
	 * @param string $platform Platform slug.
	 * @return Repleo_Bot_API_Abstract_Client|null
	 */
	public static function get( $platform ) {
		$platform = strtolower( (string) $platform );

		if ( isset( self::$clients[ $platform ] ) ) {
			return self::$clients[ $platform ];
		}

		switch ( $platform ) {
			case 'bale':
				$client = new Repleo_Bot_API_Bale_Client( Repleo_Bot_Support_Options::get( 'bale_token' ) );
				break;

			case 'telegram':
				$client = new Repleo_Bot_API_Telegram_Client( Repleo_Bot_Support_Options::get( 'telegram_token' ) );
				break;

			default:
				return null;
		}

		self::$clients[ $platform ] = $client;

		return $client;
	}

	/**
	 * Whether a platform is switched on and holds a valid token.
	 *
	 * @param string $platform Platform slug.
	 * @return bool
	 */
	public static function is_active( $platform ) {
		if ( ! Repleo_Bot_Support_Options::is( $platform . '_enabled' ) ) {
			return false;
		}

		$client = self::get( $platform );

		return $client && $client->is_configured();
	}

	/**
	 * All active clients.
	 *
	 * @return Repleo_Bot_API_Abstract_Client[]
	 */
	public static function active_clients() {
		$active = array();

		foreach ( self::platforms() as $platform ) {
			if ( self::is_active( $platform ) ) {
				$active[ $platform ] = self::get( $platform );
			}
		}

		return $active;
	}

	/**
	 * Drop cached instances (after a settings save).
	 */
	public static function flush() {
		self::$clients = array();
	}
}
