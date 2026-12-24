<?php
/**
 * Removes every trace of the plugin when it is deleted from the plugins
 * screen. Orders and their meta are deliberately left alone — they are
 * business records, not plugin data.
 *
 * @package RepleoBot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete the plugin's data. Wrapped in a function so nothing leaks into the
 * global scope.
 */
function repleo_bot_uninstall() {
	global $wpdb;

	// Data left under the old short names by 4.2.1 and older (for example when
	// the files were replaced while the plugin was inactive): move it to the
	// current names first, so the clean-up below removes it too.
	require_once __DIR__ . '/includes/Core/class-migration.php';
	Repleo_Bot_Core_Migration::run();
	delete_option( Repleo_Bot_Core_Migration::DONE_OPTION );

	delete_option( 'repleo_bot_settings' );
	delete_option( 'repleo_bot_log_buffer' );

	// Smaller plugin options: notice bookkeeping, counters, queues, status.
	foreach ( array( 'repleo_bot_message_log', 'repleo_bot_order_count', 'repleo_bot_ai_notice_state', 'repleo_bot_ai_variant', 'repleo_bot_ai_conn_status', 'repleo_bot_followup_queue', 'repleo_bot_store_last_call', 'repleo_bot_settings_schema' ) as $repleo_bot_option ) {
		delete_option( $repleo_bot_option );
	}

	wp_clear_scheduled_hook( 'repleo_bot_followup_tick' );

	// Chat carts, language memory, rate limits and dedupe markers are transients.
	$prefixes = array( 'repleo_bot_cart_', 'repleo_bot_lang_', 'repleo_bot_rate_', 'repleo_bot_seen_', 'repleo_bot_profile_', 'repleo_bot_state_', 'repleo_bot_added_', 'repleo_bot_fid_', 'repleo_bot_photo_url_blocked_', 'repleo_bot_brands_', 'repleo_bot_sig_', 'repleo_bot_srate_' );

	foreach ( $prefixes as $prefix ) {
		$like = $wpdb->esc_like( '_transient_' . $prefix ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			)
		);

		foreach ( (array) $names as $option_name ) {
			delete_transient( str_replace( '_transient_', '', $option_name ) );
		}
	}

	// Used Store API signatures (plain option rows, see Repleo_Bot_Store_Auth).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'repleo_bot_usedsig_' ) . '%' ) );

	// Saved delivery details kept as a fallback copy (options, not transients).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$repleo_bot_mirrors = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'repleo_bot_pmirror_' ) . '%'
		)
	);

	foreach ( (array) $repleo_bot_mirrors as $repleo_bot_option ) {
		delete_option( $repleo_bot_option );
	}

	if ( is_multisite() ) {
		delete_site_option( 'repleo_bot_settings' );
	}

	// Added by this plugin alone (4.2.1), never used by the old sync plugin.
	delete_option( 'repleo_enable_catalog_sync' );
	delete_option( 'repleo_bot_sync_optin_notice' );

	delete_option( 'repleo_bot_ir_route_last' );
	delete_transient( 'repleo_bot_ir_route_down' );
	delete_transient( 'repleo_bot_bot_usernames' );

	/*
	 * Product sync data. These names are shared with the old standalone
	 * "Repleo Smart Sync" plugin on purpose (so switching to this plugin needed
	 * no re-sync). If that plugin is still installed, its token and sync state
	 * are left alone — deleting this plugin must not break that one.
	 */
	$repleo_bot_legacy_sync = false;

	if ( ! function_exists( 'get_plugins' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( function_exists( 'get_plugins' ) ) {
		foreach ( array_keys( (array) get_plugins() ) as $repleo_bot_plugin_file ) {
			if ( false !== strpos( $repleo_bot_plugin_file, 'repleo-woo-sync' ) ) {
				$repleo_bot_legacy_sync = true;
				break;
			}
		}
	}

	if ( ! $repleo_bot_legacy_sync ) {
		foreach ( array( 'repleo_auto_sync_event', 'repleo_instant_sync_event', 'repleo_full_sync_event' ) as $repleo_bot_hook ) {
			wp_clear_scheduled_hook( $repleo_bot_hook );
		}

		$repleo_bot_sync_options = array(
			'repleo_api_token',
			'repleo_sync_frequency',
			'repleo_last_sync_time',
			'repleo_last_check_time',
			'repleo_widget_token',
			'repleo_enable_widget',
			'repleo_widget_mb',
			'repleo_enable_order_sync',
			'repleo_enable_instant_sync',
			'repleo_instant_delay',
			'repleo_last_stats',
			'repleo_synced_ids',
			'repleo_dirty_queue',
			'repleo_removed_queue',
			'repleo_wa_enable',
			'repleo_wa_optin',
			'repleo_wa_optin_default',
			'repleo_wa_map',
		);

		foreach ( $repleo_bot_sync_options as $repleo_bot_option ) {
			delete_option( $repleo_bot_option );
		}

		delete_transient( 'repleo_sync_lock' );
		delete_transient( 'repleo_full_retry' );
		delete_transient( 'repleo_wa_templates' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_repleo_sync_hash','_repleo_sync_fp')" );
	}
}

repleo_bot_uninstall();
