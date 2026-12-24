<?php
/**
 * One-time rename of data stored by versions up to 4.2.1.
 *
 * Up to 4.2.1 the plugin stored its options, transients and order meta under
 * the short "bcp_" prefix. From 4.2.2 every name uses the plugin's own
 * "repleo_bot_" prefix. This class moves the stored data of an existing
 * install to the new names once, so nothing is lost on update.
 *
 * Only the exact names and name prefixes this plugin itself used are touched
 * (listed below), never anything else that happens to start with "bcp_".
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Core_Migration {

	/**
	 * Option that records the finished migration.
	 */
	const DONE_OPTION = 'repleo_bot_data_version';

	/**
	 * Current data layout version.
	 */
	const VERSION = 2;

	/**
	 * Options the plugin stored under exact names (old name without prefix).
	 *
	 * @var string[]
	 */
	private static $options = array(
		'settings',
		'settings_schema',
		'message_log',
		'order_count',
		'ai_notice_state',
		'ai_variant',
		'ai_conn_status',
		'followup_queue',
		'store_last_call',
		'log_buffer',
		'ir_route_last',
	);

	/**
	 * Options the plugin stored under a name prefix (one per chat).
	 *
	 * @var string[]
	 */
	private static $option_prefixes = array(
		'pmirror_',
	);

	/**
	 * Transients the plugin stored (exact names and name prefixes).
	 *
	 * @var string[]
	 */
	private static $transients = array(
		'bot_usernames',
		'ir_route_down',
		'seen_',
		'sig_',
		'srate_',
		'fid_',
		'photo_url_blocked_',
		'brands_',
		'lang_',
		'rate_',
		'added_',
		'cart_',
		'profile_',
		'state_',
	);

	/**
	 * Order meta keys the plugin stored (old key without the "_bcp_" part).
	 *
	 * @var string[]
	 */
	private static $order_meta = array(
		'platform',
		'chat_id',
		'lang',
		'paid_notified',
		'admin_alerted',
	);

	/**
	 * Old scheduled hooks.
	 *
	 * @var string[]
	 */
	private static $cron_hooks = array(
		'followup_tick',
	);

	/**
	 * Run once per site, before anything reads the plugin's data.
	 */
	public static function maybe_run() {
		if ( (int) get_option( self::DONE_OPTION, 0 ) >= self::VERSION ) {
			return;
		}

		self::run();

		update_option( self::DONE_OPTION, self::VERSION, true );
	}

	/**
	 * Move every stored value to its new name. Safe to repeat: a value that
	 * already exists under the new name is kept and the old copy dropped.
	 */
	public static function run() {
		global $wpdb;

		$old = 'bcp_'; // Prefix used by versions up to 4.2.1.
		$new = 'repleo_bot_';

		// Options under exact names.
		foreach ( self::$options as $name ) {
			self::rename_option( $old . $name, $new . $name );
		}

		// Options and transients under name prefixes. Transients that are not
		// in the options table (persistent object cache) are short-lived
		// caches and are simply rebuilt.
		$like_groups = array();

		foreach ( self::$option_prefixes as $prefix ) {
			$like_groups[] = array( $old . $prefix, $new . $prefix );
		}

		foreach ( self::$transients as $name ) {
			$like_groups[] = array( '_transient_' . $old . $name, '_transient_' . $new . $name );
			$like_groups[] = array( '_transient_timeout_' . $old . $name, '_transient_timeout_' . $new . $name );
		}

		foreach ( $like_groups as $group ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time migration of this plugin's own rows.
			$names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $group[0] ) . '%'
				)
			);

			foreach ( (array) $names as $name ) {
				self::rename_option( $name, $group[1] . substr( $name, strlen( $group[0] ) ) );
			}
		}

		// Order meta: the classic posts table and, with HPOS, the orders meta table.
		$hpos_table = $wpdb->prefix . 'wc_orders_meta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$has_hpos = ( $hpos_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos_table ) ) ) );

		foreach ( self::$order_meta as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s", '_' . $new . $key, '_' . $old . $key ) );

			if ( $has_hpos ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders_meta SET meta_key = %s WHERE meta_key = %s", '_' . $new . $key, '_' . $old . $key ) );
			}
		}

		// Scheduled events under old hook names; the plugin schedules the new ones itself.
		foreach ( self::$cron_hooks as $hook ) {
			wp_clear_scheduled_hook( $old . $hook );
		}

		// 4.2.3: the second connection address is gone, and with it the
		// record of which address answered last.
		delete_option( $new . 'ir_route_last' );
		delete_transient( $new . 'ir_route_down' );

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( function_exists( 'wp_cache_flush_group' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
			wp_cache_flush_group( 'orders' );
		}
	}

	/**
	 * Rename one row of the options table.
	 *
	 * @param string $from Old name.
	 * @param string $to   New name.
	 */
	private static function rename_option( $from, $to ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$exists_old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $from ) );

		if ( ! $exists_old ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$exists_new = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $to ) );

		if ( $exists_new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->options, array( 'option_name' => $from ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->options, array( 'option_name' => $to ), array( 'option_name' => $from ) );
		}

		wp_cache_delete( $from, 'options' );
		wp_cache_delete( $to, 'options' );
	}
}
