<?php
/**
 * Wires the product sync, order sync and chat widget into the plugin.
 *
 * These used to be a second plugin, "Repleo WooCommerce Smart Sync". They now
 * live here, so a shop installs one plugin instead of two.
 *
 * While the old plugin is still active, this module stays completely idle:
 * both would otherwise push the same catalogue, report every order twice and
 * print the widget loader twice. The old plugin is detected by what it
 * defines, so any of its builds (Iran, khanehshalvar, v4, v5) is recognised.
 * As soon as it is deactivated, this module takes over with the very same
 * options, post meta and cron hooks — nothing has to be entered again and no
 * full re-sync is triggered.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_Module {

	/** Option: send the product catalogue to Repleo (opt-in, off by default). */
	const OPT_CATALOG = 'repleo_enable_catalog_sync';

	/** Option: send order status changes to Repleo (opt-in, off by default). */
	const OPT_ORDERS = 'repleo_enable_order_sync';

	/** Option: which settings version this site has run. */
	const OPT_SCHEMA = 'repleo_bot_settings_schema';

	/**
	 * Set for a site updated from a version that sent data once a token was
	 * saved, until its owner turns the sending on or dismisses the notice.
	 */
	const OPT_OPTIN_NOTICE = 'repleo_bot_sync_optin_notice';

	/** Current settings version (4.2.1: data sharing became opt-in). */
	const SCHEMA = 2;

	/** Allowed sync frequencies (cron schedule names kept from the old plugin). */
	const FREQUENCIES = array( 'manual', 'repleo_15min', 'repleo_hourly', 'repleo_twicedaily', 'repleo_daily', 'repleo_weekly' );

	/**
	 * Whether hooks were registered in this request.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Register the bootstrap.
	 */
	public function register() {
		// The old plugin loads after this one (plugins load alphabetically),
		// so it can only be detected once every plugin file is in.
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 5 );
	}

	/**
	 * Whether the old standalone sync plugin is active in this request.
	 *
	 * @return bool
	 */
	public static function legacy_active() {
		if ( function_exists( 'repleo_sync_products_to_ai' )
			|| function_exists( 'repleo_inject_chat_widget' )
			|| defined( 'REPLEO_SYNC_VERSION' ) ) {
			return true;
		}

		// A build that renamed its functions is still recognised by its
		// folder name — as long as its file is really there (WordPress keeps
		// a deleted plugin in the list until the plugins screen is opened).
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $active as $plugin ) {
			$plugin = (string) $plugin;

			if ( false !== strpos( $plugin, 'repleo-woo-sync' ) && defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the sync is live in this request.
	 *
	 * @return bool
	 */
	public static function is_running() {
		return self::$running;
	}

	/**
	 * Whether the owner switched on sending the product catalogue to Repleo.
	 *
	 * Saving the Repleo token only connects the account; nothing is sent
	 * until this switch is turned on, on the "Product sync" tab.
	 *
	 * @return bool
	 */
	public static function catalog_enabled() {
		return 'yes' === get_option( self::OPT_CATALOG, 'no' );
	}

	/**
	 * Whether the owner switched on sending order status changes to Repleo.
	 *
	 * @return bool
	 */
	public static function orders_enabled() {
		return 'yes' === get_option( self::OPT_ORDERS, 'no' );
	}

	/**
	 * One-time settings update for sites that ran a version before 4.2.1.
	 *
	 * Before 4.2.1 the catalogue and order sync ran as soon as a token was
	 * entered. Since 4.2.1 both are separate switches that are off on a new
	 * install. A shop that was already sending data keeps doing exactly
	 * what its owner set up — the owner had entered the token and was using
	 * the sync — so its switches are written as "on" once, and only when it
	 * really had a token. A new install, or a site without a token, starts
	 * with everything off. Runs once; the owner can switch either off at
	 * any time on the "Product sync" tab.
	 */
	public static function maybe_upgrade() {
		if ( (int) get_option( self::OPT_SCHEMA, 0 ) >= self::SCHEMA ) {
			return;
		}

		$token = trim( (string) get_option( 'repleo_api_token', '' ) );

		/*
		 * A site updated from a version that sent data as soon as a token was
		 * saved: nothing is switched on for it. Its owner gets a one-time
		 * notice on this plugin's screen saying that sending is now off until
		 * they turn it on themselves.
		 */
		if ( '' !== $token && false !== get_option( Repleo_Bot_Support_Options::OPTION_KEY, false ) && false === get_option( self::OPT_CATALOG, false ) ) {
			add_option( self::OPT_OPTIN_NOTICE, 'yes', '', false );
		}

		update_option( self::OPT_SCHEMA, self::SCHEMA, false );
	}

	/**
	 * Register everything, unless the old plugin is doing the job.
	 */
	public static function boot() {
		self::maybe_upgrade();

		add_action( 'admin_init', array( __CLASS__, 'migrate_token' ) );

		if ( self::legacy_active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'legacy_notice' ) );

			return;
		}

		self::$running = true;

		add_action( 'admin_notices', array( __CLASS__, 'optin_notice' ) );
		add_action( 'admin_post_repleo_bot_dismiss_sync_notice', array( __CLASS__, 'dismiss_optin_notice' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_intervals' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );

		Repleo_Bot_Sync_Catalog::register();
		Repleo_Bot_Sync_Orders::register();
		Repleo_Bot_Sync_Widget::register();
		Repleo_Bot_Sync_Whatsapp::register();

		// A bookmark to the old plugin's settings page lands on the new tab
		// instead of "Sorry, you are not allowed to access this page".
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_old_page' ) );
	}

	/**
	 * Send admin.php?page=repleo-sync-settings to the new tab.
	 */
	public static function redirect_old_page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( 'repleo-sync-settings' === $page ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=' . Repleo_Bot_Sync_Settings::TAB ) );
			exit;
		}

		// The old plugin's WhatsApp page.
		if ( Repleo_Bot_Sync_Whatsapp::OLD_PAGE === $page ) {
			wp_safe_redirect( Repleo_Bot_Sync_Whatsapp::tab_url() );
			exit;
		}
	}

	/**
	 * Use the Repleo service token for the product sync as well.
	 *
	 * One Repleo token serves both the assistant and the catalogue sync, so
	 * the owner enters it once, on the AI tab. A different token is usually
	 * a different Repleo account that has none of these products yet, so
	 * the record of what was already sent is dropped and the next sync sends
	 * the whole catalogue.
	 *
	 * @param string $token Service token ('' disconnects the sync too).
	 * @return bool Whether this plugin should sync now (false while the old
	 *              sync plugin runs things, without a token, or without WooCommerce).
	 */
	public static function adopt_token( $token ) {
		$token = sanitize_text_field( trim( (string) $token ) );
		$old   = (string) get_option( 'repleo_api_token', '' );

		if ( $old !== $token ) {
			update_option( 'repleo_api_token', $token );

			if ( '' !== $token ) {
				delete_option( 'repleo_synced_ids' );
			}

			Repleo_Bot_Support_Logger::info( '' === $token ? '[sync] Sync token cleared with the service token.' : '[sync] Sync token set from the service token.' );
		}

		// Saving a token only connects the account. The catalogue goes up
		// only once the owner has switched the product sync on.
		if ( '' === $token || self::legacy_active() || ! self::catalog_enabled() ) {
			return false;
		}

		self::ensure_scheduled();

		return class_exists( 'WooCommerce' );
	}

	/**
	 * Give an existing sync-only install the same token on the AI tab.
	 *
	 * A shop that used the old sync plugin has its token in the sync option
	 * only. Copying it across once means the AI tab is already filled in
	 * instead of asking for a token the owner already gave. Only when the AI
	 * tab is empty — a token typed there is never replaced.
	 */
	public static function migrate_token() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$sync = trim( (string) get_option( 'repleo_api_token', '' ) );

		if ( '' === $sync || '' !== trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) ) ) {
			return;
		}

		Repleo_Bot_Support_Options::update( array( 'ai_token' => $sync ) );
		Repleo_Bot_Support_Logger::info( '[sync] Service token filled in from the existing sync token.' );
	}

	/**
	 * Whether the sync token differs from the AI tab's token.
	 *
	 * @return bool
	 */
	public static function tokens_differ() {
		$sync = trim( (string) get_option( 'repleo_api_token', '' ) );
		$ai   = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		return '' !== $sync && '' !== $ai && $sync !== $ai;
	}

	/**
	 * Cron intervals (same names and lengths as the old plugin).
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function add_cron_intervals( $schedules ) {
		$schedules['repleo_15min']      = array( 'interval' => 900, 'display' => 'Repleo 15 Minutes' );
		$schedules['repleo_hourly']     = array( 'interval' => 3600, 'display' => 'Repleo 1 Hour' );
		$schedules['repleo_twicedaily'] = array( 'interval' => 43200, 'display' => 'Repleo 12 Hours' );
		$schedules['repleo_daily']      = array( 'interval' => 86400, 'display' => 'Repleo 24 Hours' );
		$schedules['repleo_weekly']     = array( 'interval' => 604800, 'display' => 'Repleo 1 Week' );

		return $schedules;
	}

	/**
	 * The stored frequency, validated.
	 *
	 * @return string
	 */
	public static function frequency() {
		$freq = (string) get_option( 'repleo_sync_frequency', 'repleo_daily' );

		return in_array( $freq, self::FREQUENCIES, true ) ? $freq : 'repleo_daily';
	}

	/**
	 * Keep the periodic sync scheduled.
	 *
	 * The old plugin removes this event when it is deactivated, and a cron
	 * table can be wiped by a migration; checking on every load repairs both
	 * without the owner having to save anything. Nothing is scheduled until
	 * a sync token exists, because every run would end immediately anyway.
	 */
	public static function ensure_scheduled() {
		$freq = self::frequency();

		if ( 'manual' === $freq ) {
			return;
		}

		if ( '' === (string) get_option( 'repleo_api_token', '' ) ) {
			return;
		}

		// Nothing is scheduled while the product sync is switched off.
		if ( ! self::catalog_enabled() ) {
			wp_clear_scheduled_hook( Repleo_Bot_Sync_Catalog::HOOK_AUTO );

			return;
		}

		if ( ! wp_next_scheduled( Repleo_Bot_Sync_Catalog::HOOK_AUTO ) ) {
			wp_schedule_event( time(), $freq, Repleo_Bot_Sync_Catalog::HOOK_AUTO );
		}
	}

	/**
	 * Replace the periodic event after the frequency changed.
	 *
	 * @param string $freq New frequency.
	 */
	public static function reschedule( $freq ) {
		wp_clear_scheduled_hook( Repleo_Bot_Sync_Catalog::HOOK_AUTO );

		if ( 'manual' !== $freq && self::catalog_enabled() && '' !== (string) get_option( 'repleo_api_token', '' ) ) {
			wp_schedule_event( time(), $freq, Repleo_Bot_Sync_Catalog::HOOK_AUTO );
		}
	}

	/**
	 * Defaults written on activation (same as the old plugin's activation).
	 */
	public static function activate() {
		add_option( 'repleo_enable_instant_sync', 'yes' );
		add_option( 'repleo_instant_delay', 120 );
	}

	/**
	 * Remove the sync's cron events on deactivation — unless the old plugin
	 * is active and still relies on them.
	 */
	public static function deactivate() {
		if ( self::legacy_active() ) {
			return;
		}

		wp_clear_scheduled_hook( Repleo_Bot_Sync_Catalog::HOOK_AUTO );
		wp_clear_scheduled_hook( Repleo_Bot_Sync_Catalog::HOOK_INSTANT );
		wp_clear_scheduled_hook( Repleo_Bot_Sync_Catalog::HOOK_FULL );

		// Same as the old plugin: the template cache is useless once off.
		delete_transient( 'repleo_wa_templates' );
	}

	/**
	 * Ask the owner to deactivate the old plugin.
	 */
	public static function legacy_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';

		// Only where it is relevant: the plugins list and this plugin's own screen.
		if ( ! in_array( $id, array( 'plugins', 'toplevel_page_' . Repleo_Bot_Admin_Admin::MENU_SLUG ), true ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_title' ) ) . '</strong></p><p>' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_desc' ) ) . '</p>';

		if ( 'plugins' !== $id ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_btn' ) ) . '</a></p>';
		}

		echo '</div>';
	}

	/**
	 * One-time notice for sites updated from a version that sent data as soon
	 * as a token was saved. Shown only on this plugin's own screen, until the
	 * owner switches the sending on or dismisses it.
	 */
	public static function optin_notice() {
		if ( 'yes' !== get_option( self::OPT_OPTIN_NOTICE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( self::catalog_enabled() || self::orders_enabled() ) {
			delete_option( self::OPT_OPTIN_NOTICE );

			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'toplevel_page_' . Repleo_Bot_Admin_Admin::MENU_SLUG !== (string) $screen->id ) {
			return;
		}

		$tab     = admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=' . Repleo_Bot_Sync_Settings::TAB );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=repleo_bot_dismiss_sync_notice' ), 'repleo_bot_dismiss_sync_notice' );

		echo '<div class="notice notice-info"><p><strong>' . esc_html( Repleo_Bot_Sync_I18n::t( 'optin_title' ) ) . '</strong></p><p>' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'optin_desc' ) ) . '</p><p><a class="button button-primary" href="' . esc_url( $tab ) . '">' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'optin_btn' ) ) . '</a> <a class="button" href="' . esc_url( $dismiss ) . '">' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'optin_dismiss' ) ) . '</a></p></div>';
	}

	/**
	 * Dismiss the notice above for good.
	 */
	public static function dismiss_optin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'repleo-bot' ) );
		}

		check_admin_referer( 'repleo_bot_dismiss_sync_notice' );
		delete_option( self::OPT_OPTIN_NOTICE );

		wp_safe_redirect( admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG ) );
		exit;
	}
}
