<?php
/**
 * Activation and deactivation routines.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Core_Activator {

	/**
	 * Run on activation.
	 */
	public static function activate() {
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			deactivate_plugins( REPLEO_BOT_BASENAME );
			wp_die(
				esc_html__( 'Repleo Bot requires PHP 7.4 or newer.', 'repleo-bot' ),
				esc_html__( 'Plugin activation failed', 'repleo-bot' ),
				array( 'back_link' => true )
			);
		}

		// A fresh install starts on the current settings version, so the
		// one-time update for older sites (Repleo_Bot_Sync_Module::maybe_upgrade())
		// never runs on it: every data-sharing switch stays off until the
		// owner turns it on.
		if ( false === get_option( Repleo_Bot_Support_Options::OPTION_KEY, false ) ) {
			add_option( Repleo_Bot_Sync_Module::OPT_SCHEMA, Repleo_Bot_Sync_Module::SCHEMA, '', false );
		}

		$settings = get_option( Repleo_Bot_Support_Options::OPTION_KEY, array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( empty( $settings['webhook_secret'] ) ) {
			$settings['webhook_secret'] = wp_generate_password( 40, false, false );
		}

		/*
		 * Reply language follows the site's own language on a fresh install.
		 * Until now the default was Persian for everyone, so a shop running
		 * WordPress in English greeted its customers in Persian until the
		 * owner found the setting and changed it.
		 *
		 * Only when nothing is stored yet. Once a value exists — because the
		 * owner picked one, or because an earlier activation wrote the
		 * defaults — activation must never touch it. Plugins get deactivated
		 * and reactivated during updates and troubleshooting, and silently
		 * resetting the owner's choice every time would be worse than the
		 * wrong default ever was.
		 *
		 * Anything that is not Persian or Arabic falls to English rather than
		 * to 'auto': detection has to guess from one short message, and
		 * Persian shares most of its alphabet with Arabic, so a greeting like
		 * "سلام" can be read either way.
		 */
		if ( ! isset( $settings['reply_language'] ) ) {
			$locale = strtolower( (string) get_locale() );

			if ( 0 === strpos( $locale, 'fa' ) ) {
				$settings['reply_language'] = 'fa';
			} elseif ( 0 === strpos( $locale, 'ar' ) ) {
				$settings['reply_language'] = 'ar';
			} else {
				$settings['reply_language'] = 'en';
			}
		}

		update_option(
			Repleo_Bot_Support_Options::OPTION_KEY,
			array_merge( Repleo_Bot_Support_Options::defaults(), $settings ),
			true
		);

		Repleo_Bot_Support_Options::flush();

		// Same defaults the old sync plugin wrote on activation; add_option()
		// leaves any value that already exists alone.
		Repleo_Bot_Sync_Module::activate();

		// Routes are registered on rest_api_init; flushing makes the pretty
		// permalink available immediately after activation.
		flush_rewrite_rules();

		Repleo_Bot_Support_Logger::info( 'Plugin activated.' );
	}

	/**
	 * Run on deactivation. Settings are intentionally preserved; use the
	 * uninstall routine to remove them.
	 */
	public static function deactivate() {
		// Leave no orphaned cron event behind.
		Repleo_Bot_Bot_Followup::unschedule();

		// The sync's own cron events — kept if the old sync plugin is still
		// active, because it uses the very same events.
		Repleo_Bot_Sync_Module::deactivate();

		foreach ( Repleo_Bot_API_Client_Factory::platforms() as $platform ) {
			if ( ! Repleo_Bot_API_Client_Factory::is_active( $platform ) ) {
				continue;
			}

			$client = Repleo_Bot_API_Client_Factory::get( $platform );

			if ( $client ) {
				$client->delete_webhook();
			}
		}

		flush_rewrite_rules();

		Repleo_Bot_Support_Logger::info( 'Plugin deactivated; webhooks removed.' );
	}
}
