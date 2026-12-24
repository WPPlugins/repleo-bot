<?php
/**
 * WooCommerce integration guard.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_WooCommerce_Bootstrap {

	/**
	 * Whether WooCommerce is active and loaded.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Declare compatibility with High-Performance Order Storage.
	 */
	public static function declare_compatibility() {
		add_action(
			'before_woocommerce_init',
			static function () {
				if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
						'custom_order_tables',
						REPLEO_BOT_FILE,
						true
					);
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
						'cart_checkout_blocks',
						REPLEO_BOT_FILE,
						true
					);
				}
			}
		);
	}

	/**
	 * Notice shown when WooCommerce is missing.
	 */
	public static function missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		// Only on the plugins list and this plugin's own screen.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';

		if ( ! in_array( $id, array( 'plugins', 'toplevel_page_' . Repleo_Bot_Admin_Admin::MENU_SLUG ), true ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'Repleo Bot requires WooCommerce to be installed and active.', 'repleo-bot' );
		echo '</p></div>';
	}
}
