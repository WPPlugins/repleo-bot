<?php
/**
 * Plugin Name:       Repleo Bot | ربات رپلئو
 * Plugin URI:        https://repleo.app
 * Description:       اتصال هوشمند ووکامرس به بله، تلگرام و اینستاگرام؛ جستجوی محصول، دسته‌بندی‌ها، سبد خرید، دریافت اطلاعات ارسال، پرداخت و اعلان سفارش داخل چت — با دستیار هوش مصنوعی رپلئو. همراه با همگام‌سازی هوشمند محصولات و سفارش‌ها، ویجت چت سایت و اعلان واتس‌اپ وضعیت سفارش (جایگزین افزونهٔ Repleo Smart Sync). نسخهٔ بین‌المللی.
 * Version:           4.2.4
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Repleo
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       repleo-bot
 * Domain Path:       /languages
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

define( 'REPLEO_BOT_VERSION', '4.2.4' );
define( 'REPLEO_BOT_FILE', __FILE__ );
define( 'REPLEO_BOT_PATH', plugin_dir_path( __FILE__ ) );
define( 'REPLEO_BOT_URL', plugin_dir_url( __FILE__ ) );
define( 'REPLEO_BOT_BASENAME', plugin_basename( __FILE__ ) );

require_once REPLEO_BOT_PATH . 'includes/Core/class-autoloader.php';
Repleo_Bot_Core_Autoloader::register();

register_activation_hook( __FILE__, array( 'Repleo_Bot_Core_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Repleo_Bot_Core_Activator', 'deactivate' ) );

/**
 * Main plugin accessor.
 *
 * @return Repleo_Bot_Core_Plugin
 */
function repleo_bot() {
	return Repleo_Bot_Core_Plugin::instance();
}

repleo_bot()->boot();
