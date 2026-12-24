<?php
/**
 * Abandoned-cart reminders.
 *
 * A chat cart is a transient, and transients cannot be enumerated, so the
 * plugin keeps a small registry of chats that currently hold something. A
 * five-minute cron pass walks that registry and sends at most two reminders
 * per cart: one shortly after the customer goes quiet, and one the next day.
 *
 * Two rules keep this from becoming spam. The clock restarts whenever the
 * customer says anything, so a reminder never lands in the middle of a live
 * conversation; and a cart that is emptied or checked out leaves the registry
 * immediately, so nobody is chased for an order they already placed.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Followup {

	/** Registry of carts waiting for a reminder. */
	const OPTION_QUEUE = 'repleo_bot_followup_queue';

	/** Cron hook. */
	const CRON_HOOK = 'repleo_bot_followup_tick';

	/** Custom cron interval name. */
	const CRON_SCHEDULE = 'repleo_bot_five_minutes';

	/** Reminders sent per pass, so a large registry cannot stall cron. */
	const BATCH = 25;

	/** Hard ceiling on registry size. */
	const MAX_ENTRIES = 5000;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'run' ) );

		add_action( 'repleo_bot_cart_updated', array( __CLASS__, 'on_cart_updated' ), 10, 2 );
		add_action( 'repleo_bot_cart_cleared', array( __CLASS__, 'forget' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Scheduling
	 * ------------------------------------------------------------------ */

	/**
	 * Add the five-minute interval.
	 *
	 * Five minutes is the resolution of the whole feature: a delay of 30
	 * minutes means "30 to 35 minutes", which is well inside what anyone
	 * would notice.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every five minutes (Repleo Bot)', 'repleo-bot' ),
			);
		}

		return $schedules;
	}

	/**
	 * Make sure the recurring event exists.
	 *
	 * Done on every load rather than on activation alone, so an upgrade or a
	 * cron table that was wiped by a migration repairs itself.
	 */
	public function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Remove the recurring event. Called on deactivation.
	 */
	public static function unschedule() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );

		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
			$timestamp = wp_next_scheduled( self::CRON_HOOK );
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * Whether reminders are switched on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return Repleo_Bot_Support_Options::is( 'followup_enabled' );
	}

	/**
	 * Delay before a reminder, in seconds.
	 *
	 * @param int $stage 1 or 2.
	 * @return int
	 */
	public static function delay( $stage ) {
		if ( 2 === (int) $stage ) {
			$minutes = (int) Repleo_Bot_Support_Options::get( 'followup_second_minutes', 1380 );
			$minutes = max( 10, min( 10080, $minutes ) );
		} else {
			$minutes = (int) Repleo_Bot_Support_Options::get( 'followup_first_minutes', 30 );
			$minutes = max( 5, min( 1440, $minutes ) );
		}

		return $minutes * MINUTE_IN_SECONDS;
	}

	/* ---------------------------------------------------------------------
	 * Registry
	 * ------------------------------------------------------------------ */

	/**
	 * Key for one chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return string
	 */
	private static function key( $platform, $chat_id ) {
		return md5( $platform . '|' . $chat_id );
	}

	/**
	 * Read the registry.
	 *
	 * @return array
	 */
	private static function queue() {
		$queue = get_option( self::OPTION_QUEUE, array() );

		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Write the registry.
	 *
	 * @param array $queue Registry.
	 */
	private static function save_queue( array $queue ) {
		update_option( self::OPTION_QUEUE, $queue, false );
	}

	/**
	 * A cart gained or changed contents: restart the reminder cycle.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public static function on_cart_updated( $platform, $chat_id ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		$queue = self::queue();

		// A registry that has grown past the ceiling drops its oldest
		// entries; those carts have long since expired anyway.
		if ( count( $queue ) >= self::MAX_ENTRIES ) {
			uasort(
				$queue,
				static function ( $a, $b ) {
					return (int) $a['touched'] - (int) $b['touched'];
				}
			);

			$queue = array_slice( $queue, (int) ( self::MAX_ENTRIES / 4 ), null, true );
		}

		$queue[ self::key( $platform, $chat_id ) ] = array(
			'platform' => (string) $platform,
			'chat'     => (string) $chat_id,
			'touched'  => time(),
			'stage'    => 0,
		);

		self::save_queue( $queue );
	}

	/**
	 * The customer is talking to us right now: push the reminder back rather
	 * than interrupting the conversation.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public static function touch( $platform, $chat_id ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		$queue = self::queue();
		$key   = self::key( $platform, $chat_id );

		if ( ! isset( $queue[ $key ] ) ) {
			return;
		}

		$queue[ $key ]['touched'] = time();

		self::save_queue( $queue );
	}

	/**
	 * Drop a chat from the registry.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public static function forget( $platform, $chat_id ) {
		$queue = self::queue();
		$key   = self::key( $platform, $chat_id );

		if ( ! isset( $queue[ $key ] ) ) {
			return;
		}

		unset( $queue[ $key ] );

		self::save_queue( $queue );
	}

	/* ---------------------------------------------------------------------
	 * The pass
	 * ------------------------------------------------------------------ */

	/**
	 * Send whatever reminders are due.
	 */
	public function run() {
		if ( ! self::is_enabled() ) {
			return;
		}

		$queue = self::queue();

		if ( empty( $queue ) ) {
			return;
		}

		$cart    = new Repleo_Bot_Bot_Cart_Store();
		$now     = time();
		$sent    = 0;
		$changed = false;
		$expiry  = max( 1, (int) Repleo_Bot_Support_Options::get( 'cart_lifetime_hours', 24 ) ) * HOUR_IN_SECONDS;

		foreach ( $queue as $key => $entry ) {
			if ( $sent >= self::BATCH ) {
				break;
			}

			$platform = isset( $entry['platform'] ) ? $entry['platform'] : '';
			$chat_id  = isset( $entry['chat'] ) ? $entry['chat'] : '';
			$touched  = isset( $entry['touched'] ) ? (int) $entry['touched'] : 0;
			$stage    = isset( $entry['stage'] ) ? (int) $entry['stage'] : 0;

			// Both reminders sent, or the cart outlived its transient.
			if ( $stage >= 2 || '' === $platform || '' === $chat_id || ( $now - $touched ) > $expiry ) {
				unset( $queue[ $key ] );
				$changed = true;

				continue;
			}

			$lines = $cart->get( $platform, $chat_id );

			// Emptied or expired behind our back.
			if ( empty( $lines ) ) {
				unset( $queue[ $key ] );
				$changed = true;

				continue;
			}

			$next = $stage + 1;

			if ( ( $now - $touched ) < self::delay( $next ) ) {
				continue;
			}

			// Instagram has no bot token here, so the client factory has
			// nothing for it and the reminder used to be dropped silently.
			// It can still be delivered — through Repleo, which owns that
			// channel's webhook.
			if ( ! Repleo_Bot_API_Client_Factory::is_active( $platform ) && ! Repleo_Bot_Store_Relay::handles( $platform ) ) {
				continue;
			}

			if ( $this->send( $platform, $chat_id, $lines, $next ) ) {
				$sent++;
			}

			// Whether or not the send worked, move on: a chat that blocked
			// the bot would otherwise be retried every five minutes forever.
			$queue[ $key ]['stage'] = $next;
			$changed                = true;
		}

		if ( $changed ) {
			self::save_queue( $queue );
		}

		if ( $sent ) {
			Repleo_Bot_Support_Logger::info(
				'Cart reminders sent.',
				array(
					'count' => $sent,
				)
			);
		}
	}

	/**
	 * Compose and send one reminder.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param array      $lines    Product id => quantity.
	 * @param int        $stage    1 or 2.
	 * @return bool
	 */
	private function send( $platform, $chat_id, array $lines, $stage ) {
		$client = Repleo_Bot_API_Client_Factory::get( $platform );
		$relay  = ! $client && Repleo_Bot_Store_Relay::handles( $platform );

		if ( ! $client && ! $relay ) {
			return false;
		}

		$lang = self::language_for( $platform, $chat_id );

		// Prices and any WooCommerce wording follow the reply language, the
		// same way they do during a live conversation.
		Repleo_Bot_Core_I18n::apply_wp_locale( $lang );

		$body = $this->compose( $lines, $stage, $lang );

		if ( '' === $body ) {
			Repleo_Bot_Core_I18n::restore_wp_locale();

			return false;
		}

		// Relayed channels get the same text; the buttons are rebuilt on the
		// Repleo side, because Instagram's are a different shape entirely.
		if ( $relay ) {
			$relayed = Repleo_Bot_Store_Relay::reminder( $platform, $chat_id, $body, $lang, $stage );

			Repleo_Bot_Core_I18n::restore_wp_locale();

			return $relayed;
		}

		$keyboard = ( new Repleo_Bot_Bot_Keyboard_Factory( $lang ) )->markup(
			array(
				array(
					array(
						'text'          => Repleo_Bot_Core_I18n::t( 'btn_view_cart', $lang ),
						'callback_data' => 'v',
					),
				),
				array(
					array(
						'text'          => Repleo_Bot_Core_I18n::t( 'btn_checkout', $lang ),
						'callback_data' => 'c',
					),
				),
			)
		);

		$result = $client->send_message( $chat_id, $body, $keyboard );

		Repleo_Bot_Core_I18n::restore_wp_locale();

		if ( is_wp_error( $result ) ) {
			Repleo_Bot_Support_Logger::warning(
				'Cart reminder failed.',
				array(
					'platform' => $platform,
					'error'    => $result->get_error_message(),
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Build the reminder body.
	 *
	 * @param array  $lines Product id => quantity.
	 * @param int    $stage 1 or 2.
	 * @param string $lang  Language code.
	 * @return string
	 */
	private function compose( array $lines, $stage, $lang ) {
		$rows  = array();
		$total = 0.0;

		foreach ( $lines as $product_id => $quantity ) {
			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				continue;
			}

			$price  = (float) $product->get_price();
			$amount = $price * (int) $quantity;
			$total += $amount;

			$rows[] = ( (int) $quantity > 1 )
				? sprintf( '• %s × %s', Repleo_Bot_Support_Product_Name::product( $product ), number_format_i18n( (int) $quantity ) )
				: sprintf( '• %s', Repleo_Bot_Support_Product_Name::product( $product ) );
		}

		// Every product in the cart has since been deleted or unpublished.
		if ( empty( $rows ) ) {
			return '';
		}

		$text  = Repleo_Bot_Core_I18n::t( 2 === (int) $stage ? 'followup_second' : 'followup_first', $lang );
		$text .= "\n\n" . implode( "\n", $rows );

		$suffix = trim( (string) Repleo_Bot_Support_Options::get( 'currency_suffix', '' ) );
		$amount = number_format_i18n( $total );

		$text .= "\n\n" . Repleo_Bot_Core_I18n::t( 'followup_total', $lang, '' !== $suffix ? $amount . ' ' . $suffix : $amount );

		if ( 2 === (int) $stage ) {
			$text .= "\n\n" . Repleo_Bot_Core_I18n::t( 'followup_note', $lang );
		}

		return $text;
	}

	/**
	 * Which language to write the reminder in.
	 *
	 * Mirrors the live conversation: a fixed reply language wins, otherwise
	 * the language remembered for this chat.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return string
	 */
	public static function language_for( $platform, $chat_id ) {
		$fixed = (string) Repleo_Bot_Support_Options::get( 'reply_language', 'fa' );

		if ( 'auto' !== $fixed && in_array( $fixed, Repleo_Bot_Core_I18n::languages(), true ) ) {
			return $fixed;
		}

		$stored = get_transient( Repleo_Bot_Bot_Conversation::LANG_TRANSIENT . md5( $platform . '|' . $chat_id ) );

		return ( $stored && in_array( $stored, Repleo_Bot_Core_I18n::languages(), true ) )
			? $stored
			: Repleo_Bot_Core_I18n::FALLBACK;
	}
}
