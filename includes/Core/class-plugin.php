<?php
/**
 * Plugin container: wires every subsystem together on init.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

final class Repleo_Bot_Core_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Repleo_Bot_Core_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Get the instance.
	 *
	 * @return Repleo_Bot_Core_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Wire everything up.
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		// Move data stored by 4.2.1 and older under the old short prefix.
		Repleo_Bot_Core_Migration::maybe_run();


		// Persian admin strings without a .mo build step.
		( new Repleo_Bot_Admin_Fa_Translations() )->register();

		Repleo_Bot_WooCommerce_Bootstrap::declare_compatibility();

		// The webhook must answer even when WooCommerce is briefly unavailable,
		// otherwise the messenger disables the endpoint after repeated failures.
		( new Repleo_Bot_Webhook_Rest_Controller() )->register();

		// The Store API is the inbound half of the Instagram integration:
		// Repleo owns that webhook, so it calls in here for catalogue and
		// cart operations. Registered next to the messenger webhook and for
		// the same reason — it must answer even mid-upgrade.
		( new Repleo_Bot_Store_Rest_Controller() )->register();

		if ( is_admin() ) {
			( new Repleo_Bot_Admin_Admin() )->register();
			( new Repleo_Bot_Admin_Deeplink() )->register();
		}

		// Usage counters feed the AI upgrade prompt. The order hook has to be
		// live outside wp-admin too, because orders are created from the
		// webhook request.
		( new Repleo_Bot_Admin_Ai_Promo() )->register();

		// Brand lists are cached per category; a product moving between
		// brands or categories has to invalidate them.
		add_action( 'save_post_product', array( 'Repleo_Bot_Bot_Brand_Finder', 'flush_cache' ) );
		add_action( 'deleted_post', array( 'Repleo_Bot_Bot_Brand_Finder', 'flush_cache' ) );
		add_action( 'edited_product_cat', array( 'Repleo_Bot_Bot_Brand_Finder', 'flush_cache' ) );

		// Abandoned-cart reminders run from cron, which is not an admin
		// request, so this registers unconditionally.
		( new Repleo_Bot_Bot_Followup() )->register();

		// Product catalogue sync, order sync and the website chat widget —
		// what the separate "Repleo Smart Sync" plugin used to do. It decides
		// on plugins_loaded whether to run, because it must stay idle while
		// that old plugin is still active.
		( new Repleo_Bot_Sync_Module() )->register();

		add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ), 20 );
	}

	/**
	 * Late bootstrap that depends on WooCommerce being present.
	 */
	public function on_plugins_loaded() {
		if ( ! Repleo_Bot_WooCommerce_Bootstrap::is_active() ) {
			add_action( 'admin_notices', array( 'Repleo_Bot_WooCommerce_Bootstrap', 'missing_notice' ) );

			return;
		}

		( new Repleo_Bot_WooCommerce_Order_Notifier() )->register();

		/**
		 * Fires once the plugin is fully initialised.
		 *
		 * @param Repleo_Bot_Core_Plugin $plugin Plugin instance.
		 */
		do_action( 'repleo_bot_loaded', $this );
	}

	/**
	 * Translations are loaded by WordPress itself (just-in-time loading for
	 * plugins hosted on WordPress.org), so nothing has to be loaded here.
	 * Kept so code calling it keeps working.
	 */
	public function load_textdomain() {}

	/**
	 * Convenience accessor for a messenger client.
	 *
	 * @param string $platform Platform slug.
	 * @return Repleo_Bot_API_Abstract_Client|null
	 */
	public function client( $platform ) {
		return Repleo_Bot_API_Client_Factory::get( $platform );
	}
}
