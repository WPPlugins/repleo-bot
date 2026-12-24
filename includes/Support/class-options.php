<?php
/**
 * Central settings accessor. All plugin settings live in a single
 * autoloaded option array to avoid dozens of DB reads per request.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Support_Options {

	const OPTION_KEY = 'repleo_bot_settings';

	/**
	 * Runtime cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values for every setting the plugin understands.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Messenger credentials.
			'bale_enabled'        => 'yes',
			'bale_token'          => '',
			'telegram_enabled'    => 'no',
			'telegram_token'      => '',

			// Shared webhook secret (regenerated on demand).
			'webhook_secret'      => '',

			// Conversation.
			'greeting_message'    => '',
			'currency_suffix'     => '',
			'results_limit'       => 4,
			'gallery_limit'       => 6,
			'cart_lifetime_hours' => 24,

			// Reply language. 'fa' by default: auto-detection mistook Persian
			// for Arabic often enough that a fixed language is the safer default.
			'reply_language'      => 'fa',
			'sync_wp_locale'      => 'yes',

			// Merge consecutive "added to cart" confirmations into one message.
			'cart_merge_messages' => 'yes',

			// Brand buttons under a category, when a brand taxonomy exists.
			'brand_browsing'      => 'yes',

			// Abandoned-cart reminders. Off until the shop owner asks for it:
			// unsolicited follow-ups are the fastest way to get a bot blocked.
			'followup_enabled'       => 'no',
			'followup_first_minutes' => 30,
			'followup_second_minutes' => 1380,

			// AI (the endpoint itself is hard-coded in the Repleo client).
			'ai_enabled'          => 'no',
			'ai_token'            => '',
			'ai_timeout'          => 25,
			'ai_fallback_local'   => 'yes',
			'ai_signature'        => 'no',

			// Store API. Lets Repleo run catalogue and cart operations against
			// this site for channels the site cannot reach itself — Instagram
			// above all. Authenticated with the AI token unless overridden.
			// Media understanding. Off by default: transcribing a voice note or
			// reading an image costs the shop extra tokens, and that is not a
			// charge to start without being asked.
			'media_enabled'       => 'no',

			// Off until the owner switches it on: saving the Repleo token only
			// connects the account, it does not open the shop to Repleo.
			'store_api_enabled'   => 'no',
			'store_secret'        => '',

			// Support contact.
			'support_phone'       => '',
			'support_contact_id'  => '',

			// Checkout information collection.
			'checkout_collect'    => 'yes',
			'checkout_email'      => 'yes',

			// Notifications.
			'notify_processing'   => 'yes',
			'notify_completed'    => 'yes',
			'notify_cancelled'    => 'yes',
			// The owner's own alert, separate from the three customer ones
			// above it. They were easy to mistake for each other.
			'notify_owner_orders' => 'yes',
			// Which orders reach the owner: 'all' (also those still awaiting
			// payment) or 'paid' (only once payment is in — processing or
			// completed). 'all' keeps the behaviour of every earlier version.
			'owner_orders_scope'  => 'all',
			'admin_chat_id'       => '',
			'admin_platform'      => 'bale',

			// Diagnostics.
			'logging_enabled'     => 'yes',
			'log_level'           => 'info',
		);
	}

	/**
	 * Get the whole settings array, merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION_KEY, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			self::$cache = array_merge( self::defaults(), $stored );
		}

		return self::$cache;
	}

	/**
	 * Read a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();

		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}

		return $default;
	}

	/**
	 * Boolean helper for the many yes/no switches.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is( $key ) {
		return 'yes' === self::get( $key );
	}

	/**
	 * Persist a partial set of changes.
	 *
	 * @param array $values Key/value pairs to merge in.
	 * @return bool
	 */
	public static function update( array $values ) {
		$merged = array_merge( self::all(), $values );
		$merged = array_intersect_key( $merged, self::defaults() );

		self::$cache = $merged;

		return update_option( self::OPTION_KEY, $merged, true );
	}

	/**
	 * Clear the runtime cache (used by tests and after imports).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Return the shared webhook secret, generating one if missing.
	 *
	 * @return string
	 */
	public static function webhook_secret() {
		$secret = self::get( 'webhook_secret' );

		if ( empty( $secret ) ) {
			$secret = self::regenerate_webhook_secret();
		}

		return $secret;
	}

	/**
	 * Generate and store a fresh webhook secret.
	 *
	 * @return string
	 */
	public static function regenerate_webhook_secret() {
		$secret = wp_generate_password( 40, false, false );
		self::update( array( 'webhook_secret' => $secret ) );

		return $secret;
	}
}
