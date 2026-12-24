<?php
/**
 * Admin controller: menu, assets, form handling and AJAX actions.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_Admin {

	const MENU_SLUG  = 'repleo-bot';
	const NONCE_SAVE = 'repleo_bot_save_settings';
	const NONCE_AJAX = 'repleo_bot_admin_ajax';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_repleo_bot_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_repleo_bot_clear_logs', array( $this, 'handle_clear_logs' ) );

		add_action( 'wp_ajax_repleo_bot_set_webhook', array( $this, 'ajax_set_webhook' ) );
		add_action( 'wp_ajax_repleo_bot_delete_webhook', array( $this, 'ajax_delete_webhook' ) );
		add_action( 'wp_ajax_repleo_bot_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_repleo_bot_rotate_secret', array( $this, 'ajax_rotate_secret' ) );
		add_action( 'wp_ajax_repleo_bot_test_ai', array( $this, 'ajax_test_ai' ) );
		add_action( 'wp_ajax_repleo_bot_test_alert', array( $this, 'ajax_test_alert' ) );
		add_action( 'wp_ajax_repleo_bot_sync_now', array( $this, 'ajax_sync_now' ) );

		add_filter( 'plugin_action_links_' . REPLEO_BOT_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Add the settings page.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Repleo Bot', 'repleo-bot' ),
			__( 'Repleo Bot', 'repleo-bot' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' ),
			'dashicons-format-chat',
			56
		);

		// The AI tab is the whole point of the free plugin, so it gets its
		// own entry rather than hiding behind a tab nobody clicks.
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'repleo-bot' ),
			__( 'Settings', 'repleo-bot' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'AI assistant', 'repleo-bot' ),
			Repleo_Bot_Support_Options::is( 'ai_enabled' )
				? __( 'AI assistant', 'repleo-bot' )
				: __( 'AI assistant', 'repleo-bot' ) . ' <span class="repleo-bot-menu-dot">•</span>',
			'manage_options',
			'admin.php?page=' . self::MENU_SLUG . '&tab=ai',
			'__return_null'
		);

		// Product sync and the site chat widget used to be a separate plugin
		// with its own menu; this keeps them one click away.
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Product sync & site chat', 'repleo-bot' ),
			__( 'Product sync & site chat', 'repleo-bot' ),
			'manage_options',
			'admin.php?page=' . self::MENU_SLUG . '&tab=' . Repleo_Bot_Sync_Settings::TAB,
			'__return_null'
		);
	}

	/**
	 * AJAX: check whether the Repleo token is accepted.
	 *
	 * The endpoint is the same one the bot talks to, so a success here means
	 * the assistant really will work — not merely that a string was typed.
	 */
	public function ajax_test_ai() {
		$this->guard( self::NONCE_AJAX );

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.

		if ( '' === $token ) {
			update_option( 'repleo_bot_ai_conn_status', 'failed', false );

			wp_send_json_error( array( 'message' => __( 'Enter a token first.', 'repleo-bot' ) ) );
		}

		// ⚠️ The token has to be saved BEFORE the test, not after.
		//
		// Testing asks Repleo to call back into this shop, and that callback
		// is checked against the SAVED token. Saving afterwards meant the
		// first test always failed authentication — the store URL was filled
		// in, the timestamp was written, and the status stayed zero, with no
		// visible reason.
		//
		// A token that turns out to be wrong is put back, so a mistyped one
		// still cannot replace a working connection.
		$previous = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		if ( $previous !== $token ) {
			Repleo_Bot_Support_Options::update( array( 'ai_token' => $token ) );
		}

		$result = ( new Repleo_Bot_AI_Repleo_Client() )->verify_token( $token );

		if ( is_wp_error( $result ) ) {
			if ( $previous !== $token ) {
				Repleo_Bot_Support_Options::update( array( 'ai_token' => $previous ) );

				Repleo_Bot_Support_Logger::debug( '[ai] Test failed; the previous service token was restored.' );
			}

			update_option( 'repleo_bot_ai_conn_status', 'failed', false );

			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		update_option( 'repleo_bot_ai_conn_status', 'connected', false );

		if ( $previous !== $token ) {
			Repleo_Bot_Support_Logger::debug( '[ai] Service token saved from the connection test.' );
		}

		// The same token drives the product sync. A token that passed the
		// test is stored there too; products are sent only if the owner has
		// switched the product sync on (adopt_token() returns false
		// otherwise). Then the browser asks for a sync next (repleo_bot_sync_now),
		// and a cron run a minute from now is the safety net if that second
		// request never arrives.
		$sync = Repleo_Bot_Sync_Module::adopt_token( $token );

		if ( $sync ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Repleo_Bot_Sync_Catalog::HOOK_AUTO );
		}

		wp_send_json_success(
			array(
				'message' => '' !== $result
					/* translators: %s: Repleo account name */
					? sprintf( __( 'Connected to Repleo as %s.', 'repleo-bot' ), $result )
					: __( 'Connected to Repleo.', 'repleo-bot' ),
				'saved'   => true,
				'sync'    => $sync,
			)
		);
	}

	/**
	 * AJAX: sync the catalogue now (right after a successful token test).
	 *
	 * Only what changed is sent, so this is quick on a shop that is already
	 * in sync; after a new token it sends the whole catalogue once.
	 */
	public function ajax_sync_now() {
		$this->guard( self::NONCE_AJAX );

		if ( ! Repleo_Bot_Sync_Module::is_running() ) {
			wp_send_json_error( array( 'message' => __( 'The old "Repleo Smart Sync" plugin is still active; deactivate it.', 'repleo-bot' ) ) );
		}

		// Connecting the token never sends products by itself.
		if ( ! Repleo_Bot_Sync_Module::catalog_enabled() ) {
			wp_send_json_error( array( 'message' => Repleo_Bot_Sync_I18n::t( 'msg_catalog_off' ) ) );
		}

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}

		// Finish the sync even if the owner leaves the page.
		ignore_user_abort( true );

		$locked = (bool) get_transient( 'repleo_sync_lock' );
		$result = Repleo_Bot_Sync_Catalog::sync( 'delta' );
		$stats  = (array) get_option( 'repleo_last_stats', array() );

		if ( 'nochange' === $result ) {
			wp_send_json_success( array( 'message' => __( 'Products are already in sync with Repleo.', 'repleo-bot' ) ) );
		}

		if ( true === $result ) {
			wp_send_json_success(
				array(
					'message' => sprintf(
						/* translators: %s: number of products */
						__( 'Products synced with Repleo: %s sent.', 'repleo-bot' ),
						number_format_i18n( isset( $stats['sent'] ) ? (int) $stats['sent'] : 0 )
					),
				)
			);
		}

		if ( $locked ) {
			wp_send_json_success( array( 'message' => __( 'A product sync is already running; it will finish in the background.', 'repleo-bot' ) ) );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active, so there are no products to sync.', 'repleo-bot' ) ) );
		}

		$published = wp_count_posts( 'product' );

		if ( ! $published || empty( $published->publish ) ) {
			wp_send_json_success( array( 'message' => __( 'There are no published products to sync yet.', 'repleo-bot' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'The product sync did not go through. It will be retried automatically; you can also run it from the Product sync tab.', 'repleo-bot' ) ) );
	}

	/**
	 * AJAX: send the shop owner a test alert.
	 *
	 * An order alert only appears when several things line up at once: the
	 * chat id, the chosen messenger, a configured bot, and the owner having
	 * started a conversation with that bot. When nothing arrives there is no
	 * way to tell which of those failed. This sends one immediately and
	 * repeats whatever the messenger says back, verbatim.
	 */
	public function ajax_test_alert() {
		$this->guard( self::NONCE_AJAX );

		$chat_id  = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.

		if ( '' === $chat_id ) {
			wp_send_json_error( array( 'message' => __( 'Enter a chat ID first. Send /id to your bot to get it.', 'repleo-bot' ) ) );
		}

		$client = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client ) {
			wp_send_json_error( array( 'message' => __( 'That messenger is not one this plugin supports.', 'repleo-bot' ) ) );
		}

		if ( ! $client->is_configured() ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: messenger name */
						__( 'No bot token is set for %s, so nothing can be sent from it.', 'repleo-bot' ),
						$client->label()
					),
				)
			);
		}

		$result = $client->send_message( $chat_id, __( 'Test alert from your shop. Order notifications will arrive here.', 'repleo-bot' ) );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: messenger name */
					__( 'Sent. Check %s — if nothing arrived, the chat ID belongs to a different bot.', 'repleo-bot' ),
					$client->label()
				),
			)
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::MENU_SLUG );

		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'repleo-bot' ) . '</a>'
		);

		return $links;
	}

	/**
	 * Enqueue admin assets on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'repleo-bot-admin',
			REPLEO_BOT_URL . 'assets/css/admin.css',
			array(),
			REPLEO_BOT_VERSION
		);

		wp_enqueue_script(
			'repleo-bot-admin',
			REPLEO_BOT_URL . 'assets/js/admin.js',
			array(),
			REPLEO_BOT_VERSION,
			true
		);

		wp_localize_script(
			'repleo-bot-admin',
			'repleoBotAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_AJAX ),
				'i18n'    => array(
					'working' => __( 'Working…', 'repleo-bot' ),
					'failed'  => __( 'The request could not be completed.', 'repleo-bot' ),
					'confirm' => __( 'This invalidates the current webhook URLs. Continue?', 'repleo-bot' ),
					'syncing' => __( 'Syncing your products with Repleo…', 'repleo-bot' ),
				),
			)
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		( new Repleo_Bot_Admin_Settings_Page() )->render();
	}

	/**
	 * Persist the settings form.
	 */
	public function handle_save() {
		$this->guard( self::NONCE_SAVE, '_wpnonce', false );

		// The sync tab keeps its own options (the ones the old sync plugin
		// used) and may run a sync, so it has its own handler and redirect.
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().

		if ( Repleo_Bot_Sync_Settings::TAB === $tab ) {
			( new Repleo_Bot_Sync_Settings() )->handle_save( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
			exit;
		}

		$page = new Repleo_Bot_Admin_Settings_Page();
		$page->save( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().

		Repleo_Bot_API_Client_Factory::flush();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::MENU_SLUG,
					'tab'        => $tab,
					'repleo_bot_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Empty the log buffer.
	 */
	public function handle_clear_logs() {
		$this->guard( 'repleo_bot_clear_logs', '_wpnonce', false );

		Repleo_Bot_Support_Logger::clear();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::MENU_SLUG,
					'tab'        => 'status',
					'repleo_bot_notice' => 'logs_cleared',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * AJAX: register the webhook with a platform.
	 */
	public function ajax_set_webhook() {
		$this->guard( self::NONCE_AJAX );

		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.
		$client   = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client ) {
			wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'repleo-bot' ) ) );
		}

		if ( ! $client->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Save a valid bot token first.', 'repleo-bot' ) ) );
		}

		$url    = Repleo_Bot_Webhook_Rest_Controller::url_for( $platform );
		$result = $client->set_webhook( $url, Repleo_Bot_Support_Options::webhook_secret() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: platform label */
					__( 'Webhook registered successfully with %s.', 'repleo-bot' ),
					$client->label()
				),
			)
		);
	}

	/**
	 * AJAX: remove the webhook.
	 */
	public function ajax_delete_webhook() {
		$this->guard( self::NONCE_AJAX );

		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.
		$client   = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client ) {
			wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'repleo-bot' ) ) );
		}

		$result = $client->delete_webhook();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Webhook removed.', 'repleo-bot' ) ) );
	}

	/**
	 * AJAX: verify a bot token via getMe.
	 */
	public function ajax_test_connection() {
		$this->guard( self::NONCE_AJAX );

		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above.
		$client   = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( ! $client ) {
			wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'repleo-bot' ) ) );
		}

		$result = $client->get_me();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$username = isset( $result['result']['username'] ) ? $result['result']['username'] : '';

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: platform label, 2: bot username */
					__( 'Connected to %1$s as @%2$s.', 'repleo-bot' ),
					$client->label(),
					$username
				),
			)
		);
	}

	/**
	 * AJAX: rotate the webhook secret.
	 */
	public function ajax_rotate_secret() {
		$this->guard( self::NONCE_AJAX );

		Repleo_Bot_Support_Options::regenerate_webhook_secret();

		wp_send_json_success(
			array(
				'message' => __( 'A new secret was generated. Re-register both webhooks.', 'repleo-bot' ),
				'urls'    => array(
					'bale'     => Repleo_Bot_Webhook_Rest_Controller::url_for( 'bale' ),
					'telegram' => Repleo_Bot_Webhook_Rest_Controller::url_for( 'telegram' ),
				),
			)
		);
	}

	/**
	 * Capability + nonce check shared by every handler.
	 *
	 * @param string $action    Nonce action.
	 * @param string $field     Nonce field name.
	 * @param bool   $is_ajax   Whether to answer with JSON.
	 */
	private function guard( $action, $field = 'nonce', $is_ajax = true ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( $is_ajax ) {
				wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'repleo-bot' ) ), 403 );
			}

			wp_die( esc_html__( 'You are not allowed to do this.', 'repleo-bot' ) );
		}

		$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			if ( $is_ajax ) {
				wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'repleo-bot' ) ), 403 );
			}

			wp_die( esc_html__( 'Security check failed. Reload the page and try again.', 'repleo-bot' ) );
		}
	}
}
