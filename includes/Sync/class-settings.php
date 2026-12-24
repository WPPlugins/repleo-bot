<?php
/**
 * The "Product sync & site chat" tab.
 *
 * Same fields, same options and the same save rules as the settings page of
 * the old standalone sync plugin, rendered inside this plugin's tabbed
 * screen. The two sync buttons submit the same form, so values typed a
 * moment ago are saved first and used by that very sync — exactly as before.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_Settings {

	/** Tab slug. */
	const TAB = 'sync';

	/**
	 * Save the tab and, when asked, run a sync. Redirects back to the tab.
	 *
	 * @param array $input Unslashed $_POST.
	 */
	public function handle_save( array $input ) {
		$notice = 'saved';

		if ( Repleo_Bot_Sync_Module::legacy_active() ) {
			$this->redirect( 'legacy' );
		}

		if ( isset( $input['repleo_sync_frequency'] ) ) {
			$this->save( $input );
		}

		$run = isset( $input['repleo_bot_sync_run'] ) ? sanitize_key( $input['repleo_bot_sync_run'] ) : '';

		if ( ( 'delta' === $run || 'full' === $run ) && ! Repleo_Bot_Sync_Module::catalog_enabled() ) {
			$this->redirect( 'catalog_off' );
		}

		if ( 'delta' === $run || 'full' === $run ) {
			if ( function_exists( 'wc_set_time_limit' ) ) {
				wc_set_time_limit( 300 );
			}

			$locked = (bool) get_transient( 'repleo_sync_lock' );
			$result = Repleo_Bot_Sync_Catalog::sync( $run );

			if ( 'nochange' === $result ) {
				$notice = 'nochange';
			} elseif ( $result ) {
				$notice = 'ok';
			} elseif ( $locked ) {
				$notice = 'locked';
			} else {
				$notice = 'error';
			}
		}

		$this->redirect( $notice );
	}

	/**
	 * Persist the fields (rules copied from the old plugin).
	 *
	 * @param array $input Unslashed $_POST.
	 */
	private function save( array $input ) {
		// The token is not on this tab any more: it is the Repleo service
		// token from the AI tab (see Repleo_Bot_Sync_Module::adopt_token()).

		$new_freq = isset( $input['repleo_sync_frequency'] ) ? sanitize_text_field( $input['repleo_sync_frequency'] ) : 'repleo_daily';
		if ( ! in_array( $new_freq, Repleo_Bot_Sync_Module::FREQUENCIES, true ) ) {
			$new_freq = 'repleo_daily';
		}

		$old_freq = get_option( 'repleo_sync_frequency', 'repleo_daily' );
		update_option( 'repleo_sync_frequency', $new_freq );
		if ( $old_freq !== $new_freq ) {
			Repleo_Bot_Sync_Module::reschedule( $new_freq );
		}

		if ( isset( $input['repleo_widget_token'] ) ) {
			update_option( 'repleo_widget_token', sanitize_text_field( $input['repleo_widget_token'] ) );
		}
		update_option( 'repleo_enable_widget', isset( $input['repleo_enable_widget'] ) ? 'yes' : 'no' );
		update_option( 'repleo_widget_mb', isset( $input['repleo_widget_mb'] ) ? intval( $input['repleo_widget_mb'] ) : 0 );
		update_option( Repleo_Bot_Sync_Module::OPT_ORDERS, isset( $input['repleo_enable_order_sync'] ) ? 'yes' : 'no' );
		update_option( Repleo_Bot_Sync_Module::OPT_CATALOG, isset( $input['repleo_enable_catalog_sync'] ) ? 'yes' : 'no' );
		update_option( 'repleo_enable_instant_sync', isset( $input['repleo_enable_instant_sync'] ) ? 'yes' : 'no' );

		$delay = isset( $input['repleo_instant_delay'] ) ? intval( $input['repleo_instant_delay'] ) : 120;
		if ( $delay < 30 ) {
			$delay = 30;
		}
		if ( $delay > 3600 ) {
			$delay = 3600;
		}
		update_option( 'repleo_instant_delay', $delay );

		// Switching the product sync on starts the periodic sync now, not on
		// the next page load; switching it off removes the scheduled run.
		Repleo_Bot_Sync_Module::ensure_scheduled();

		Repleo_Bot_Support_Logger::info( 'Settings updated on the "sync" tab.' );
	}

	/**
	 * Back to the tab with a result.
	 *
	 * @param string $notice Result key.
	 */
	private function redirect( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => Repleo_Bot_Admin_Admin::MENU_SLUG,
					'tab'      => self::TAB,
					'repleo_bot_sync' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Result notice.
	 */
	private function render_notice() {
		$notice = isset( $_GET['repleo_bot_sync'] ) ? sanitize_key( wp_unslash( $_GET['repleo_bot_sync'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		$map = array(
			'saved'    => array( 'success', 'msg_saved' ),
			'ok'       => array( 'success', 'msg_sync_ok' ),
			'nochange' => array( 'info', 'msg_no_change' ),
			'error'    => array( 'error', 'msg_sync_err' ),
			'locked'   => array( 'warning', 'msg_locked' ),
			'catalog_off' => array( 'warning', 'msg_catalog_off' ),
		);

		if ( isset( $map[ $notice ] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $map[ $notice ][0] ),
				esc_html( Repleo_Bot_Sync_I18n::t( $map[ $notice ][1] ) )
			);
		}
	}

	/**
	 * Render the tab body (inside the settings form).
	 */
	public function render() {
		$this->render_notice();

		if ( Repleo_Bot_Sync_Module::legacy_active() ) {
			echo '<div class="repleo-bot-card">';
			echo '<h2>' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_title' ) ) . '</h2>';
			echo '<p>' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_desc' ) ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_btn' ) ) . '</a></p>';
			echo '</div>';

			return;
		}

		$current_token         = get_option( 'repleo_api_token', '' );
		$current_freq          = get_option( 'repleo_sync_frequency', 'repleo_daily' );
		$last_sync             = get_option( 'repleo_last_sync_time', '' );
		$current_widget_token  = get_option( 'repleo_widget_token', '' );
		$is_widget_enabled     = get_option( 'repleo_enable_widget', 'no' );
		$current_widget_mb     = get_option( 'repleo_widget_mb', 0 );
		$is_order_sync_enabled = Repleo_Bot_Sync_Module::orders_enabled() ? 'yes' : 'no';
		$is_catalog_enabled    = Repleo_Bot_Sync_Module::catalog_enabled() ? 'yes' : 'no';
		$is_instant_enabled    = get_option( 'repleo_enable_instant_sync', 'yes' );
		$instant_delay         = (int) get_option( 'repleo_instant_delay', 120 );
		$stats                 = (array) get_option( 'repleo_last_stats', array() );
		$synced_ids            = (array) get_option( 'repleo_synced_ids', array() );
		$dirty_queue           = (array) get_option( 'repleo_dirty_queue', array() );

		$published_count = 0;
		if ( class_exists( 'WooCommerce' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$published_count = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" );
		}

		$mode_label = Repleo_Bot_Sync_I18n::t( 'mode_none' );
		if ( ! empty( $stats['mode'] ) ) {
			$mode_label = ( 'full' === $stats['mode'] ) ? Repleo_Bot_Sync_I18n::t( 'mode_full' ) : Repleo_Bot_Sync_I18n::t( 'mode_delta' );
		}

		echo '<div class="repleo-bot-card repleo-bot-sync-intro">';
		echo '<h2>' . esc_html( Repleo_Bot_Sync_I18n::t( 'page_title' ) ) . '</h2>';
		echo '<p>' . esc_html( Repleo_Bot_Sync_I18n::t( 'tab_intro' ) ) . '</p>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'help_delta' ) ) . '</p>';

		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p class="repleo-bot-sync-warning">' . esc_html( Repleo_Bot_Sync_I18n::t( 'woo_missing' ) ) . '</p>';
		}

		echo '</div>';

		// Status tiles.
		$tiles = array(
			array( 'stat_products', number_format_i18n( $published_count ), '' ),
			array( 'stat_synced', number_format_i18n( count( $synced_ids ) ), '' ),
			array( 'stat_pending', number_format_i18n( count( $dirty_queue ) ), '' ),
			array( 'stat_mode', $mode_label, 'small' ),
			array( 'last_sync', $last_sync ? $last_sync : Repleo_Bot_Sync_I18n::t( 'never_synced' ), 'small' ),
		);

		echo '<div class="repleo-bot-sync-stats">';

		foreach ( $tiles as $tile ) {
			printf(
				'<div class="repleo-bot-sync-stat"><div class="k">%1$s</div><span class="v %3$s">%2$s</span></div>',
				esc_html( Repleo_Bot_Sync_I18n::t( $tile[0] ) ),
				esc_html( $tile[1] ),
				esc_attr( $tile[2] )
			);
		}

		echo '<div class="repleo-bot-sync-stat"><div class="k">' . esc_html( Repleo_Bot_Sync_I18n::t( 'sec_status' ) ) . '</div>';

		if ( $current_token ) {
			echo '<span class="repleo-bot-sync-pill ok">● ' . esc_html( Repleo_Bot_Sync_I18n::t( 'connected' ) ) . '</span>';
		} else {
			echo '<span class="repleo-bot-sync-pill off">● ' . esc_html( Repleo_Bot_Sync_I18n::t( 'not_connected' ) ) . '</span>';
		}

		echo '</div>';
		echo '</div>';

		// Sync card.
		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html( Repleo_Bot_Sync_I18n::t( 'sec_sync' ) ) . '</h2>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'freq_desc' ) ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		// One token for everything: it is entered and tested on the AI tab.
		$ai_tab = admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=ai' );

		echo '<tr><th scope="row">' . esc_html( Repleo_Bot_Sync_I18n::t( 'token_label' ) ) . '</th><td>';

		if ( '' !== (string) $current_token ) {
			echo '<code dir="ltr">' . esc_html( Repleo_Bot_Support_Redactor::mask( (string) $current_token ) ) . '</code>';
			echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'token_shared' ) ) . '</p>';
		} else {
			echo '<p class="repleo-bot-sync-warning">' . esc_html( Repleo_Bot_Sync_I18n::t( 'token_missing' ) ) . '</p>';
		}

		if ( Repleo_Bot_Sync_Module::tokens_differ() ) {
			echo '<p class="repleo-bot-sync-warning">' . esc_html( Repleo_Bot_Sync_I18n::t( 'tokens_differ' ) ) . '</p>';
		}

		echo '<p><a class="button" href="' . esc_url( $ai_tab ) . '">' . esc_html( Repleo_Bot_Sync_I18n::t( 'token_go' ) ) . '</a></p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html( Repleo_Bot_Sync_I18n::t( 'catalog_label' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="repleo_enable_catalog_sync" value="yes" ' . checked( $is_catalog_enabled, 'yes', false ) . ' /> ' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'catalog_label' ) ) . '</label>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'catalog_desc' ) ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="repleo_sync_frequency">' . esc_html( Repleo_Bot_Sync_I18n::t( 'freq_label' ) ) . '</label></th><td>';
		echo '<select id="repleo_sync_frequency" name="repleo_sync_frequency">';

		$freqs = array(
			'manual'            => 'freq_manual',
			'repleo_15min'      => 'freq_15min',
			'repleo_hourly'     => 'freq_hourly',
			'repleo_twicedaily' => 'freq_12h',
			'repleo_daily'      => 'freq_daily',
			'repleo_weekly'     => 'freq_weekly',
		);

		foreach ( $freqs as $value => $key ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $current_freq, $value, false ),
				esc_html( Repleo_Bot_Sync_I18n::t( $key ) )
			);
		}

		echo '</select></td></tr>';

		echo '<tr><th scope="row">' . esc_html( Repleo_Bot_Sync_I18n::t( 'instant_label' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="repleo_enable_instant_sync" value="yes" ' . checked( $is_instant_enabled, 'yes', false ) . ' /> ' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'instant_desc' ) ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="repleo_instant_delay">' . esc_html( Repleo_Bot_Sync_I18n::t( 'delay_label' ) ) . '</label></th><td>';
		printf(
			'<input id="repleo_instant_delay" name="repleo_instant_delay" type="number" min="30" max="3600" step="10" value="%s" class="small-text" />',
			esc_attr( $instant_delay )
		);
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'delay_desc' ) ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html( Repleo_Bot_Sync_I18n::t( 'order_sync_label' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="repleo_enable_order_sync" value="yes" ' . checked( $is_order_sync_enabled, 'yes', false ) . ' /> ' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'order_sync_label' ) ) . '</label>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'order_sync_desc' ) ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';

		echo '<p class="repleo-bot-sync-actions">';
		printf(
			'<button type="submit" name="repleo_bot_sync_run" value="delta" class="button button-primary">%s</button> ',
			esc_html( Repleo_Bot_Sync_I18n::t( 'btn_sync' ) )
		);
		printf(
			'<button type="submit" name="repleo_bot_sync_run" value="full" class="button" data-repleo-bot-confirm="%1$s">%2$s</button>',
			esc_attr( Repleo_Bot_Sync_I18n::t( 'btn_sync_full_confirm' ) ),
			esc_html( Repleo_Bot_Sync_I18n::t( 'btn_sync_full' ) )
		);
		echo '</p>';

		if ( ! empty( $stats ) ) {
			printf(
				'<div class="repleo-bot-sync-report" dir="ltr">%1$s: status=%2$s · mode=%3$s · products=%4$d · images=%5$d · deleted=%6$d · at=%7$s</div>',
				esc_html( Repleo_Bot_Sync_I18n::t( 'last_result' ) ),
				esc_html( isset( $stats['status'] ) ? $stats['status'] : '-' ),
				esc_html( isset( $stats['mode'] ) ? $stats['mode'] : '-' ),
				(int) ( isset( $stats['sent'] ) ? $stats['sent'] : 0 ),
				(int) ( isset( $stats['images'] ) ? $stats['images'] : 0 ),
				(int) ( isset( $stats['deleted'] ) ? $stats['deleted'] : 0 ),
				esc_html( isset( $stats['time'] ) ? $stats['time'] : '-' )
			);
		}

		echo '</div>';

		// Widget card.
		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html( Repleo_Bot_Sync_I18n::t( 'sec_widget' ) ) . '</h2>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'widget_desc' ) ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html( Repleo_Bot_Sync_I18n::t( 'widget_title' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="repleo_enable_widget" value="yes" ' . checked( $is_widget_enabled, 'yes', false ) . ' /> ' .
			esc_html( Repleo_Bot_Sync_I18n::t( 'widget_enable' ) ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="repleo_widget_token">' . esc_html( Repleo_Bot_Sync_I18n::t( 'widget_token' ) ) . '</label></th><td>';
		printf(
			'<input id="repleo_widget_token" name="repleo_widget_token" type="text" class="regular-text code" dir="ltr" autocomplete="off" value="%s" placeholder="e.g. 75011d36b10e..." />',
			esc_attr( $current_widget_token )
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="repleo_widget_mb">' . esc_html( Repleo_Bot_Sync_I18n::t( 'widget_mb_label' ) ) . '</label></th><td>';
		printf(
			'<input id="repleo_widget_mb" name="repleo_widget_mb" type="number" min="0" max="500" value="%s" class="small-text" />',
			esc_attr( $current_widget_mb )
		);
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_I18n::t( 'widget_mb_desc' ) ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		echo '</div>';

		// WhatsApp order updates card: a link to its tab, as on the old plugin's page.
		$wa_on     = 'yes' === get_option( 'repleo_wa_enable', 'no' );
		$wa_mapped = Repleo_Bot_Sync_Whatsapp::mapped_count();

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html( Repleo_Bot_Sync_Whatsapp::t( 'wa_page_title' ) ) . ' ';
		printf(
			'<span class="repleo-bot-sync-pill %1$s">● %2$s</span>',
			$wa_on ? 'ok' : 'off',
			esc_html( $wa_on ? Repleo_Bot_Sync_Whatsapp::t( 'wa_on' ) : Repleo_Bot_Sync_Whatsapp::t( 'wa_off' ) )
		);
		echo '</h2>';
		echo '<p class="description">' . esc_html( Repleo_Bot_Sync_Whatsapp::t( 'wa_card_desc' ) ) . '</p>';

		if ( $wa_on && $wa_mapped > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( Repleo_Bot_Sync_Whatsapp::t( 'wa_card_active' ), $wa_mapped ) ) . '</p>';
		} elseif ( $wa_on ) {
			echo '<p class="repleo-bot-sync-warning">' . esc_html( Repleo_Bot_Sync_Whatsapp::t( 'wa_card_nomap' ) ) . '</p>';
		}

		echo '<p><a class="button button-primary" href="' . esc_url( Repleo_Bot_Sync_Whatsapp::tab_url() ) . '">' . esc_html( Repleo_Bot_Sync_Whatsapp::t( 'wa_card_btn' ) ) . '</a></p>';
		echo '</div>';
	}
}
