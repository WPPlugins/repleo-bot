<?php
/**
 * Renders the tabbed settings screen and sanitises submissions.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_Settings_Page {

	/**
	 * Tab definitions.
	 *
	 * @return array<string,string>
	 */
	private function tabs() {
		return array(
			'messengers' => __( 'Messengers', 'repleo-bot' ),
			'ai'         => __( 'AI &amp; Instagram', 'repleo-bot' ),
			'sync'       => __( 'Product sync & site chat', 'repleo-bot' ),
			'whatsapp'   => __( 'WhatsApp order updates', 'repleo-bot' ),
			'shop'       => __( 'Shop behaviour', 'repleo-bot' ),
			'status'     => __( 'Status & logs', 'repleo-bot' ),
		);
	}

	/**
	 * Render the page.
	 */
	public function render() {
		$tabs    = $this->tabs();
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'messengers'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$current = isset( $tabs[ $current ] ) ? $current : 'messengers';

		echo '<div class="wrap repleo-bot-wrap">';
		echo '<h1>' . esc_html__( 'Repleo Bot', 'repleo-bot' ) . '</h1>';

		$this->render_notices();

		echo '<h2 class="nav-tab-wrapper">';

		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=' . $slug ) ),
				$slug === $current ? 'nav-tab-active' : '',
				esc_html( $label )
			);
		}

		echo '</h2>';

		if ( 'status' === $current ) {
			( new Repleo_Bot_Admin_System_Status() )->render();
			echo '</div>';

			return;
		}

		// WhatsApp order updates: the page has its own forms, so it is not
		// placed inside the main settings form.
		if ( Repleo_Bot_Sync_Whatsapp::TAB === $current ) {
			Repleo_Bot_Sync_Whatsapp::render_tab();
			echo '</div>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="repleo_bot_save_settings" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $current ) . '" />';
		wp_nonce_field( Repleo_Bot_Admin_Admin::NONCE_SAVE );

		switch ( $current ) {
			case 'ai':
				$this->tab_ai();
				break;

			case 'shop':
				$this->tab_shop();
				break;

			case 'sync':
				( new Repleo_Bot_Sync_Settings() )->render();
				break;

			default:
				$this->tab_messengers();
				break;
		}

		// Nothing to save on the sync tab while the old sync plugin owns it.
		if ( 'sync' !== $current || ! Repleo_Bot_Sync_Module::legacy_active() ) {
			submit_button( __( 'Save settings', 'repleo-bot' ) );
		}

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Admin notices driven by query args.
	 */
	private function render_notices() {
		$notice = isset( $_GET['repleo_bot_notice'] ) ? sanitize_key( wp_unslash( $_GET['repleo_bot_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html__( 'Settings saved.', 'repleo-bot' ) . '</p></div>';
		}

		if ( 'logs_cleared' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html__( 'Log buffer cleared.', 'repleo-bot' ) . '</p></div>';
		}
	}

	/**
	 * Whether Bale is worth showing on this install.
	 *
	 * Bale is an Iranian messenger with a Persian-only interface, so on a
	 * site running in English or Arabic it is a card the shop owner will
	 * never use. It stays visible when the site is Persian, and also when a
	 * Bale token is already saved — hiding a channel someone has configured
	 * would look like the plugin lost it.
	 *
	 * @return bool
	 */
	private function show_bale() {
		$token = trim( (string) Repleo_Bot_Support_Options::get( 'bale_token' ) );

		if ( '' !== $token ) {
			return true;
		}

		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

		/**
		 * Filter whether the Bale channel appears in the admin.
		 *
		 * @param bool   $show   Whether to show it.
		 * @param string $locale Current admin locale.
		 */
		return (bool) apply_filters( 'repleo_bot_show_bale', 0 === strpos( (string) $locale, 'fa' ), $locale );
	}

	/**
	 * The messenger channels to offer, in display order.
	 *
	 * @return string[]
	 */
	private function messenger_platforms() {
		$platforms = array( 'telegram' );

		if ( $this->show_bale() ) {
			array_unshift( $platforms, 'bale' );
		}

		return $platforms;
	}

	/**
	 * Messengers tab.
	 */
	private function tab_messengers() {
		foreach ( $this->messenger_platforms() as $platform ) {
			$client = Repleo_Bot_API_Client_Factory::get( $platform );
			$label  = $client ? $client->label() : ucfirst( $platform );

			echo '<div class="repleo-bot-card">';
			echo '<h2>' . esc_html( $label ) . '</h2>';
			echo '<table class="form-table" role="presentation"><tbody>';

			$this->checkbox_row(
				$platform . '_enabled',
				__( 'Enabled', 'repleo-bot' ),
				__( 'Accept and answer messages on this platform.', 'repleo-bot' )
			);

			$this->text_row(
				$platform . '_token',
				__( 'Bot token', 'repleo-bot' ),
				__( 'Obtained from the platform\'s BotFather.', 'repleo-bot' ),
				'password'
			);

			echo '<tr><th scope="row">' . esc_html__( 'Webhook URL', 'repleo-bot' ) . '</th><td>';
			echo '<code class="repleo-bot-url">' . esc_html( Repleo_Bot_Webhook_Rest_Controller::url_for( $platform ) ) . '</code>';
			echo '<p class="description">' . esc_html__( 'Treat this URL as a secret — it contains your webhook token.', 'repleo-bot' ) . '</p>';
			echo '<p>';
			printf(
				'<button type="button" class="button repleo-bot-action" data-action="repleo_bot_test_connection" data-platform="%1$s">%2$s</button> ',
				esc_attr( $platform ),
				esc_html__( 'Test connection', 'repleo-bot' )
			);
			printf(
				'<button type="button" class="button button-primary repleo-bot-action" data-action="repleo_bot_set_webhook" data-platform="%1$s">%2$s</button> ',
				esc_attr( $platform ),
				esc_html__( 'Register webhook', 'repleo-bot' )
			);
			printf(
				'<button type="button" class="button repleo-bot-action" data-action="repleo_bot_delete_webhook" data-platform="%1$s">%2$s</button>',
				esc_attr( $platform ),
				esc_html__( 'Remove webhook', 'repleo-bot' )
			);
			echo '</p>';
			echo '<div class="repleo-bot-result" data-for="' . esc_attr( $platform ) . '"></div>';
			echo '</td></tr>';

			echo '</tbody></table>';
			echo '</div>';
		}

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Webhook secret', 'repleo-bot' ) . '</h2>';
		echo '<p>' . esc_html__( 'Rotating the secret changes both webhook URLs. You must register the webhooks again afterwards.', 'repleo-bot' ) . '</p>';
		printf(
			'<button type="button" class="button repleo-bot-action" data-action="repleo_bot_rotate_secret" data-confirm="1">%s</button>',
			esc_html__( 'Generate a new secret', 'repleo-bot' )
		);
		echo '<div class="repleo-bot-result" data-for="secret"></div>';
		echo '</div>';
	}

	/**
	 * AI tab.
	 */
	private function tab_ai() {
		$token     = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );
		$connected = ( 'connected' === get_option( 'repleo_bot_ai_conn_status' ) ) && '' !== $token;
		$messages  = Repleo_Bot_Admin_Ai_Promo::messages_in_window();
		$orders    = Repleo_Bot_Admin_Ai_Promo::order_count();

		/* ------------------------------------------------------------------
		 * The pitch. This tab is where an owner who is ready to upgrade comes
		 * looking, so it leads with what the assistant does rather than with
		 * a token field.
		 * --------------------------------------------------------------- */
		echo '<div class="repleo-bot-ai-hero">';
		echo '<div class="repleo-bot-ai-hero__text">';
		echo '<span class="repleo-bot-ai-eyebrow">' . esc_html__( 'Optional upgrade', 'repleo-bot' ) . '</span>';
		echo '<h2>' . esc_html__( 'Answer customers everywhere they buy — including Instagram', 'repleo-bot' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your bot already takes orders on Bale and Telegram. Connect Repleo and it also answers the questions that arrive around them — price, stock, delivery time, order status — in Persian, Arabic or English, at any hour, without you typing.', 'repleo-bot' ) . '</p>';
		echo '<p>' . esc_html__( 'And it opens the one channel WooCommerce cannot reach on its own: your Instagram direct messages, where the whole purchase now happens without the customer ever leaving the chat.', 'repleo-bot' ) . '</p>';
		echo '<p class="repleo-bot-ai-hero__actions">';
		printf(
			'<a class="button button-primary button-hero" href="%s" target="_blank" rel="noopener">%s</a> ',
			esc_url( Repleo_Bot_Admin_Ai_Promo::link( 'ai_tab', 'hero' ) ),
			esc_html__( 'Create a free Repleo account', 'repleo-bot' )
		);
		printf(
			'<a class="button button-hero" href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( Repleo_Bot_Admin_Ai_Promo::link( 'ai_tab', 'demo', 'demo/demo.php' ) ),
			esc_html__( 'See a live demo', 'repleo-bot' )
		);
		echo '</p>';
		echo '</div>';

		echo '<div class="repleo-bot-ai-hero__stats">';
		printf(
			'<div class="repleo-bot-ai-stat"><strong>%s</strong><span>%s</span></div>',
			esc_html( number_format_i18n( $messages ) ),
			esc_html__( 'customer messages in the last 7 days', 'repleo-bot' )
		);
		printf(
			'<div class="repleo-bot-ai-stat"><strong>%s</strong><span>%s</span></div>',
			esc_html( number_format_i18n( $orders ) ),
			esc_html__( 'orders placed through the bot', 'repleo-bot' )
		);
		echo '</div>';
		echo '</div>';

		$benefits = array(
			array( 'clock', __( 'Answers at 3am', 'repleo-bot' ), __( 'Customers stop waiting until you wake up, which is when most of them give up.', 'repleo-bot' ) ),
			array( 'database', __( 'Knows your catalogue', 'repleo-bot' ), __( 'Prices and stock come from this WooCommerce install, so it never invents an answer.', 'repleo-bot' ) ),
			array( 'admin-users', __( 'Hands hard questions to you', 'repleo-bot' ), __( 'Anything it cannot answer is passed straight to you with the conversation attached.', 'repleo-bot' ) ),
			array( 'microphone', __( 'Reads voice notes and photos', 'repleo-bot' ), __( 'Voice messages are transcribed and images — a payment receipt, a product photo — are understood.', 'repleo-bot' ) ),
			array( 'instagram', __( 'Sells inside Instagram DMs', 'repleo-bot' ), __( 'Product cards, cart and payment link arrive in the direct message itself. No bot token, and it works even where Instagram is blocked.', 'repleo-bot' ) ),
		);

		echo '<div class="repleo-bot-ai-benefits">';

		foreach ( $benefits as $benefit ) {
			printf(
				'<div class="repleo-bot-ai-benefit"><span class="dashicons dashicons-%1$s"></span><h3>%2$s</h3><p>%3$s</p></div>',
				esc_attr( $benefit[0] ),
				esc_html( $benefit[1] ),
				esc_html( $benefit[2] )
			);
		}

		echo '</div>';

		/* ------------------------------------------------------------------
		 * Connection.
		 * --------------------------------------------------------------- */
		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Connection', 'repleo-bot' ) . '</h2>';
		// The directory requires an in-product disclosure for third-party
		// services, next to the switch that turns them on — not only in the
		// readme, where a shop owner would never look before enabling it.
		echo '<p class="repleo-bot-privacy">';
		echo esc_html__( 'When this is on, each customer message the assistant handles is sent to the Repleo service (repleo.app) to generate a reply, together with the chat ID, messenger name, reply language, your store URL and currency. Voice notes and photos are sent too if you enable that option. Nothing is sent while this is off.', 'repleo-bot' );
		echo ' ';
		printf(
			/* translators: 1: terms of service link, 2: privacy policy link */
			esc_html__( 'See the service %1$s and %2$s, and mention this in your own privacy policy.', 'repleo-bot' ),
			'<a href="https://repleo.app/terms" target="_blank" rel="noopener">' . esc_html__( 'terms of service', 'repleo-bot' ) . '</a>',
			'<a href="https://repleo.app/privacy" target="_blank" rel="noopener">' . esc_html__( 'privacy policy', 'repleo-bot' ) . '</a>'
		);
		echo '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ai_token">' . esc_html__( 'Service token', 'repleo-bot' ) . '</label></th><td>';
		printf(
			'<input type="password" id="ai_token" name="ai_token" value="%s" class="regular-text" dir="ltr" autocomplete="off" />',
			esc_attr( $token )
		);
		printf(
			' <button type="button" class="button repleo-bot-action" data-action="repleo_bot_test_ai">%s</button>',
			esc_html__( 'Test connection', 'repleo-bot' )
		);
		printf(
			'<span id="repleo-bot-ai-status" class="repleo-bot-ai-status %1$s">%2$s</span>',
			$connected ? 'is-ok' : '',
			$connected ? esc_html__( 'Connected', 'repleo-bot' ) : ''
		);
		echo '<p class="description">';
		printf(
			/* translators: %s: link to the Repleo dashboard */
			esc_html__( 'Issued when you register at %s.', 'repleo-bot' ),
			'<a href="' . esc_url( Repleo_Bot_Admin_Ai_Promo::link( 'ai_tab', 'token' ) ) . '" target="_blank" rel="noopener">repleo.app</a>'
		);
		echo ' ' . esc_html__( 'Testing the connection also saves the token, so there is no need to save the settings first.', 'repleo-bot' );
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'The same token is used for the product sync, order status updates and the site chat widget, so there is no need to enter it anywhere else. Saving or testing it only connects your account: nothing is sent until you switch those features on, on the "Product sync & site chat" tab.', 'repleo-bot' ) . '</p>';
		echo '<p id="repleo-bot-ai-sync-status" class="repleo-bot-ai-status repleo-bot-ai-sync-status" aria-live="polite"></p>';
		echo '</td></tr>';

		$this->checkbox_row(
			'ai_enabled',
			__( 'Enable AI replies', 'repleo-bot' ),
			__( 'Route incoming messages through the AI service.', 'repleo-bot' )
		);

		if ( '' === $token ) {
			echo '<tr><th scope="row"></th><td><p class="description repleo-bot-ai-locked">' .
				esc_html__( 'Enter a token above first — without one the switch has nothing to connect to.', 'repleo-bot' ) .
				'</p></td></tr>';
		}

		$this->number_row(
			'ai_timeout',
			__( 'Timeout (seconds)', 'repleo-bot' ),
			__( 'How long to wait before giving up. 5–60.', 'repleo-bot' ),
			5,
			60
		);

		$this->checkbox_row(
			'media_enabled',
			__( 'Understand voice notes and photos', 'repleo-bot' ),
			__( 'Customers can send a voice message or a picture and the assistant will understand it. This costs extra service tokens per message — 100 for a voice note, 200 for an image — so it stays off until you switch it on.', 'repleo-bot' )
		);

		$this->checkbox_row(
			'ai_fallback_local',
			__( 'Fall back to local search', 'repleo-bot' ),
			__( 'If the AI service fails, answer with the built-in keyword search instead of an error.', 'repleo-bot' )
		);

		$this->checkbox_row(
			'ai_signature',
			__( 'Credit line on invoices', 'repleo-bot' ),
			__( 'Add a short "powered by" line to the invoice message. Off by default.', 'repleo-bot' )
		);

		echo '</tbody></table>';
		echo '</div>';

		$this->store_api_card( $token );

		echo '<div class="repleo-bot-card">';
		echo '<h3>' . esc_html__( 'Supported directives', 'repleo-bot' ) . '</h3>';
		echo '<p>' . esc_html__( 'The AI can embed these markers in its reply; the plugin removes them and performs the action:', 'repleo-bot' ) . '</p>';
		echo '<ul class="repleo-bot-list">';
		echo '<li><code>[SEARCH: query]</code> — ' . esc_html__( 'run a product search and send cards', 'repleo-bot' ) . '</li>';
		echo '<li><code>[IMAGE_SEARCH: query]</code> — ' . esc_html__( 'send the product gallery', 'repleo-bot' ) . '</li>';
		echo '<li><code>[ADD_TO_CART: product]</code> — ' . esc_html__( 'add the best match to the cart', 'repleo-bot' ) . '</li>';
		echo '<li><code>[CATEGORIES]</code> — ' . esc_html__( 'show the category buttons', 'repleo-bot' ) . '</li>';
		echo '<li><code>[VIEW_CART]</code>, <code>[CHECKOUT]</code>, <code>[HOW_TO_BUY]</code>, <code>[SUPPORT]</code></li>';
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * Shop behaviour tab.
	 */
	private function tab_shop() {
		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Conversation', 'repleo-bot' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->select_row(
			'reply_language',
			__( 'Reply language', 'repleo-bot' ),
			array(
				'fa'   => __( 'Persian — always', 'repleo-bot' ),
				'en'   => __( 'English — always', 'repleo-bot' ),
				'ar'   => __( 'Arabic — always', 'repleo-bot' ),
				'auto' => __( 'Detect from each message', 'repleo-bot' ),
			)
		);

		echo '<tr><th scope="row"></th><td><p class="description">' .
			esc_html__( 'A fixed language is the default. Detection has to guess from one short message, and Persian shares most of its alphabet with Arabic, so a greeting like "سلام" can be read either way — one wrong guess and the whole conversation switches language.', 'repleo-bot' ) .
			'</p></td></tr>';

		$this->checkbox_row(
			'sync_wp_locale',
			__( 'Match WooCommerce language', 'repleo-bot' ),
			__( 'Order statuses, prices and invoice wording follow the reply language above.', 'repleo-bot' )
		);

		$this->checkbox_row(
			'cart_merge_messages',
			__( 'Merge cart confirmations', 'repleo-bot' ),
			__( 'Adding several products in a row updates one message instead of sending a new one each time.', 'repleo-bot' )
		);

		$brand_taxonomy = Repleo_Bot_Bot_Brand_Finder::taxonomy();

		$this->checkbox_row(
			'brand_browsing',
			__( 'Offer brands inside a category', 'repleo-bot' ),
			'' !== $brand_taxonomy
				/* translators: %s: taxonomy name */
				? sprintf( __( 'Show brand buttons after a category is picked. Detected taxonomy: %s', 'repleo-bot' ), $brand_taxonomy )
				: __( 'No brand taxonomy is registered on this site, so this has no effect yet.', 'repleo-bot' )
		);

		$this->checkbox_row(
			'followup_enabled',
			__( 'Remind customers about an unfinished cart', 'repleo-bot' ),
			__( 'Send up to two reminders to a customer who added products but did not check out.', 'repleo-bot' )
		);

		$this->number_row(
			'followup_first_minutes',
			__( 'First reminder (minutes)', 'repleo-bot' ),
			__( 'Counted from the moment the customer goes quiet. 5–1440.', 'repleo-bot' ),
			5,
			1440
		);

		$this->number_row(
			'followup_second_minutes',
			__( 'Second reminder (minutes)', 'repleo-bot' ),
			__( 'Also counted from the last activity. 1380 is 23 hours. 10–10080.', 'repleo-bot' ),
			10,
			10080
		);

		echo '<tr><th scope="row"></th><td><p class="description">' .
			esc_html__( 'The clock restarts every time the customer writes, so a reminder never interrupts a live conversation, and a cart that is emptied or checked out stops the reminders immediately. Timing is checked every five minutes and depends on WordPress cron, so a delay of 30 minutes means 30 to 35.', 'repleo-bot' ) .
			'</p>';

		$lifetime = (int) Repleo_Bot_Support_Options::get( 'cart_lifetime_hours', 24 );
		$second   = (int) Repleo_Bot_Support_Options::get( 'followup_second_minutes', 1380 );

		// A cart that expires before the second reminder is due can never
		// produce one, and that is not obvious from two unrelated fields.
		if ( Repleo_Bot_Support_Options::is( 'followup_enabled' ) && $second > ( $lifetime * 60 ) ) {
			echo '<p class="description repleo-bot-followup-warning">' .
				sprintf(
					/* translators: 1: second reminder delay in minutes, 2: cart lifetime in hours */
					esc_html__( 'The second reminder is set to %1$d minutes, but a cart is discarded after %2$d hours — it will never be sent. Raise the cart lifetime below, or lower this delay.', 'repleo-bot' ),
					(int) $second,
					(int) $lifetime
				) .
				'</p>';
		}

		echo '</td></tr>';

		$this->textarea_row(
			'greeting_message',
			__( 'Greeting message', 'repleo-bot' ),
			__( 'Sent on /start. Leave empty to use the built-in multilingual greeting.', 'repleo-bot' )
		);

		// The example in the hint follows the admin's own language: a Persian
		// word sitting inside an English sentence reads like a leftover, and an
		// Arabic admin has no reason to be shown a Toman example. Three whole
		// sentences rather than one sentence with a swapped word, so the Persian
		// translation map still matches its key exactly.
		$currency_locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();

		if ( 0 === strpos( $currency_locale, 'ar' ) ) {
			$currency_hint = __( 'Optional. For example "درهم". Leave empty to use the WooCommerce format.', 'repleo-bot' );
		} elseif ( 0 === strpos( $currency_locale, 'fa' ) ) {
			$currency_hint = __( 'Optional. For example "تومان". Leave empty to use the WooCommerce format.', 'repleo-bot' );
		} else {
			$currency_hint = __( 'Optional. For example "$". Leave empty to use the WooCommerce format.', 'repleo-bot' );
		}

		$this->text_row(
			'currency_suffix',
			__( 'Currency label override', 'repleo-bot' ),
			$currency_hint
		);

		$this->number_row( 'results_limit', __( 'Search results per reply', 'repleo-bot' ), '', 1, 10 );
		$this->number_row( 'gallery_limit', __( 'Gallery images per reply', 'repleo-bot' ), '', 1, 12 );
		$this->number_row( 'cart_lifetime_hours', __( 'Cart lifetime (hours)', 'repleo-bot' ), '', 1, 720 );

		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Checkout', 'repleo-bot' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->checkbox_row(
			'checkout_collect',
			__( 'Collect delivery details', 'repleo-bot' ),
			__( 'Ask for name, mobile, city, address and postcode before creating the order.', 'repleo-bot' )
		);

		$this->checkbox_row(
			'checkout_email',
			__( 'Ask for an email address', 'repleo-bot' ),
			__( 'Without it WooCommerce cannot email the customer at all — no order confirmation, and no download links on a downloadable product.', 'repleo-bot' )
		);

		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Support contact', 'repleo-bot' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->text_row(
			'support_phone',
			__( 'Support phone number', 'repleo-bot' ),
			__( 'Shown to customers who tap "Contact support".', 'repleo-bot' )
		);

		$this->text_row(
			'support_contact_id',
			__( 'Support chat ID', 'repleo-bot' ),
			__( 'A username on the same platform, e.g. @mystore_support.', 'repleo-bot' )
		);

		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Notifications', 'repleo-bot' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		// These three are about the customer. The owner's own alert sits
		// below with its own switch — grouping them without saying so made
		// it look as if these controlled that one too.
		echo '<tr><th scope="row" colspan="2"><h3 style="margin:0">' . esc_html__( 'Messages to the customer', 'repleo-bot' ) . '</h3></th></tr>';

		$this->checkbox_row( 'notify_processing', __( 'When their payment arrives', 'repleo-bot' ), '' );
		$this->checkbox_row( 'notify_completed', __( 'When their order is completed', 'repleo-bot' ), '' );
		$this->checkbox_row( 'notify_cancelled', __( 'When their order is cancelled', 'repleo-bot' ), '' );

		echo '<tr><th scope="row" colspan="2"><h3 style="margin:16px 0 0">' . esc_html__( 'Messages to you', 'repleo-bot' ) . '</h3></th></tr>';

		$this->checkbox_row(
			'notify_owner_orders',
			__( 'On every new order', 'repleo-bot' ),
			__( 'Sends you the full order — items, delivery, total and the customer\'s details — however it was placed.', 'repleo-bot' )
		);

		// Which orders the owner alert covers. Written out here rather than
		// through select_row() because it needs a line of help under it.
		$owner_scope = 'paid' === Repleo_Bot_Support_Options::get( 'owner_orders_scope', 'all' ) ? 'paid' : 'all';

		echo '<tr><th scope="row"><label for="owner_orders_scope">' . esc_html__( 'Which orders to send', 'repleo-bot' ) . '</label></th><td>';
		echo '<select id="owner_orders_scope" name="owner_orders_scope">';

		foreach (
			array(
				'all'  => __( 'All orders, including those awaiting payment', 'repleo-bot' ),
				'paid' => __( 'Only paid orders (processing or completed)', 'repleo-bot' ),
			) as $scope_value => $scope_text
		) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $scope_value ),
				selected( $owner_scope, $scope_value, false ),
				esc_html( $scope_text )
			);
		}

		echo '</select>';
		echo '<p class="description">' . esc_html__( 'With "Only paid orders", an order that is waiting for payment is sent to you the moment its payment arrives, not when it is placed. Orders that never get paid are not sent at all.', 'repleo-bot' ) . '</p>';
		echo '</td></tr>';

		$this->text_row(
			'admin_chat_id',
			__( 'Owner chat ID', 'repleo-bot' ),
			__( 'Receives a message for every order, including orders placed on the website. Send /id to your bot to get this number.', 'repleo-bot' )
		);

		// Offering Bale here while its card is hidden would let someone pick a
		// channel they cannot configure, and the alert would silently fail.
		$owner_choices = array();

		if ( $this->show_bale() ) {
			$owner_choices['bale'] = __( 'Bale', 'repleo-bot' );
		}

		$owner_choices['telegram'] = __( 'Telegram', 'repleo-bot' );

		$this->select_row(
			'admin_platform',
			__( 'Owner platform', 'repleo-bot' ),
			$owner_choices
		);

		echo '<tr><th scope="row"></th><td>';
		printf(
			'<button type="button" class="button repleo-bot-action" data-action="repleo_bot_test_alert">%s</button>',
			esc_html__( 'Send a test alert', 'repleo-bot' )
		);
		echo ' <span class="repleo-bot-result" data-for="alert"></span>';
		echo '<p class="description">' . esc_html__( 'Sends one message now, using the values above, and reports exactly what the messenger answered.', 'repleo-bot' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Diagnostics', 'repleo-bot' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->checkbox_row( 'logging_enabled', __( 'Enable logging', 'repleo-bot' ), '' );

		$this->select_row(
			'log_level',
			__( 'Minimum log level', 'repleo-bot' ),
			array(
				'debug'   => __( 'Debug', 'repleo-bot' ),
				'info'    => __( 'Info', 'repleo-bot' ),
				'warning' => __( 'Warning', 'repleo-bot' ),
				'error'   => __( 'Error', 'repleo-bot' ),
			)
		);

		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * The Store API card.
	 *
	 * This is what makes Instagram work. Instagram has no bot token to paste
	 * here: the shop owner links their account inside the Repleo dashboard,
	 * and Repleo — which can reach Meta, and which this site cannot — calls
	 * back into these routes for product, cart and checkout operations.
	 *
	 * @param string $token The Repleo service token.
	 */
	private function store_api_card( $token ) {
		$enabled = Repleo_Bot_Support_Options::is( 'store_api_enabled' );
		$last    = Repleo_Bot_Store_Auth::last_call();
		$live    = $last && ( time() - $last['time'] ) < DAY_IN_SECONDS;

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Sell on Instagram — inside the direct message', 'repleo-bot' ) . '</h2>';
		echo '<p>' . esc_html__( 'Most shops answer Instagram by hand, then send the customer a link and hope they come back. Most do not. With Repleo connected, the customer never leaves the chat: they ask, they see the product card, they add it to their order, and they get a payment link — all inside the DM.', 'repleo-bot' ) . '</p>';

		$instagram_points = array(
			__( 'Product cards with photo, price and stock, pulled live from this shop.', 'repleo-bot' ),
			__( 'An "Add to order" button in the message itself, and a cart that survives between conversations.', 'repleo-bot' ),
			__( 'Saved delivery details, a confirmation step, and a real WooCommerce order with a payment link.', 'repleo-bot' ),
			__( 'Automatic replies to comments on your posts, turned into a direct message.', 'repleo-bot' ),
			__( 'No bot token to paste, and it keeps working from a shop hosted where Instagram is blocked.', 'repleo-bot' ),
		);

		// ul-disc is a core WordPress admin class, so this needs no new CSS.
		echo '<ul class="ul-disc">';

		foreach ( $instagram_points as $point ) {
			echo '<li>' . esc_html( $point ) . '</li>';
		}

		echo '</ul>';

		echo '<p>' . esc_html__( 'Instagram cannot be connected from this screen: there is no token to paste, and Meta only delivers messages to Repleo. You link your account once inside the Repleo dashboard, using the same account this token belongs to, and orders then land in WooCommerce exactly like a Telegram order.', 'repleo-bot' ) . '</p>';

		echo '<p class="repleo-bot-ai-hero__actions">';
		printf(
			'<a class="button button-primary button-hero" href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( Repleo_Bot_Admin_Ai_Promo::link( 'ai_tab', 'instagram' ) ),
			esc_html__( 'Connect your Instagram account', 'repleo-bot' )
		);
		echo '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->checkbox_row(
			'store_api_enabled',
			__( 'Allow Repleo to reach this shop', 'repleo-bot' ),
			__( 'Off by default. When on, Repleo (https://repleo.app), using your token, can search your products, manage the chat cart and create orders for customers who message you on Instagram and other channels Repleo delivers on your behalf; for those orders it receives the delivery details the customer typed in the chat. Required for Instagram. Turning this off stops those channels; Bale and Telegram keep working.', 'repleo-bot' )
		);

		echo '<tr><th scope="row">' . esc_html__( 'Endpoint', 'repleo-bot' ) . '</th><td>';
		printf(
			'<input type="text" class="large-text code" dir="ltr" readonly onfocus="this.select()" value="%s" />',
			esc_attr( Repleo_Bot_Store_Rest_Controller::base_url() )
		);
		echo '<p class="description">' . esc_html__( 'Repleo discovers this automatically. Shown here for support and debugging.', 'repleo-bot' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Status', 'repleo-bot' ) . '</th><td>';

		if ( '' === trim( (string) $token ) ) {
			echo '<span class="repleo-bot-ai-status">' . esc_html__( 'Waiting for a service token above.', 'repleo-bot' ) . '</span>';
		} elseif ( ! $enabled ) {
			echo '<span class="repleo-bot-ai-status">' . esc_html__( 'Switched off.', 'repleo-bot' ) . '</span>';
		} elseif ( $live ) {
			printf(
				'<span class="repleo-bot-ai-status is-ok">%s</span>',
				esc_html(
					sprintf(
						/* translators: %s: human readable time difference, e.g. "5 mins" */
						__( 'Connected — last request %s ago.', 'repleo-bot' ),
						human_time_diff( $last['time'], time() )
					)
				)
			);
		} else {
			echo '<span class="repleo-bot-ai-status">' . esc_html__( 'Ready. No request received yet.', 'repleo-bot' ) . '</span>';
		}

		echo '</td></tr>';
		echo '</tbody></table>';

		echo '<p class="repleo-bot-privacy">' . esc_html__( 'Requests are accepted only when signed with your service token, must carry a timestamp no older than five minutes, and each signature works once. Product data leaves this site only in response to such a request.', 'repleo-bot' ) . '</p>';
		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Field helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Text/password/url input row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param string $description Help text.
	 * @param string $type        Input type.
	 */
	private function text_row( $key, $label, $description = '', $type = 'text' ) {
		$value = (string) Repleo_Bot_Support_Options::get( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf(
			'<input type="%1$s" id="%2$s" name="%2$s" value="%3$s" class="regular-text" dir="ltr" autocomplete="off" />',
			esc_attr( $type ),
			esc_attr( $key ),
			esc_attr( $value )
		);

		if ( $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * Textarea row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param string $description Help text.
	 */
	private function textarea_row( $key, $label, $description = '' ) {
		$value = (string) Repleo_Bot_Support_Options::get( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf(
			'<textarea id="%1$s" name="%1$s" rows="6" class="large-text">%2$s</textarea>',
			esc_attr( $key ),
			esc_textarea( $value )
		);

		if ( $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param string $description Help text.
	 */
	private function checkbox_row( $key, $label, $description = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( $key ) . '" value="yes" ' .
			checked( 'yes', Repleo_Bot_Support_Options::get( $key ), false ) . ' /> ';
		echo esc_html( $description ? $description : __( 'Enable', 'repleo-bot' ) );
		echo '</label></td></tr>';
	}

	/**
	 * Number row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param string $description Help text.
	 * @param int    $min         Minimum.
	 * @param int    $max         Maximum.
	 */
	private function number_row( $key, $label, $description, $min, $max ) {
		echo '<tr><th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf(
			'<input type="number" id="%1$s" name="%1$s" value="%2$s" min="%3$d" max="%4$d" class="small-text" />',
			esc_attr( $key ),
			esc_attr( (string) Repleo_Bot_Support_Options::get( $key ) ),
			(int) $min,
			(int) $max
		);

		if ( $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * Select row.
	 *
	 * @param string   $key     Setting key.
	 * @param string   $label   Field label.
	 * @param string[] $choices Value => label.
	 */
	private function select_row( $key, $label, array $choices ) {
		$current = (string) Repleo_Bot_Support_Options::get( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '">';

		foreach ( $choices as $value => $text ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $text )
			);
		}

		echo '</select></td></tr>';
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	/**
	 * Sanitise and persist a submission. Only fields belonging to the
	 * submitted tab are touched, so saving one tab never wipes another.
	 *
	 * @param array $input Raw $_POST.
	 */
	public function save( array $input ) {
		$tab    = isset( $input['tab'] ) ? sanitize_key( $input['tab'] ) : 'messengers';
		$values = array();

		$checkboxes = array();
		$map        = $this->fields_for_tab( $tab );

		foreach ( $map as $key => $type ) {
			if ( 'checkbox' === $type ) {
				$checkboxes[] = $key;
				continue;
			}

			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}

			$values[ $key ] = $this->sanitise( $key, $type, wp_unslash( $input[ $key ] ) );
		}

		foreach ( $checkboxes as $key ) {
			$values[ $key ] = isset( $input[ $key ] ) ? 'yes' : 'no';
		}

		$old_token = trim( (string) Repleo_Bot_Support_Options::get( 'ai_token' ) );

		Repleo_Bot_Support_Options::update( $values );

		// One token for the assistant and the product sync: a token changed
		// here is used by the sync too, and the catalogue is sent by cron.
		if ( isset( $values['ai_token'] ) && $old_token !== $values['ai_token'] ) {
			if ( Repleo_Bot_Sync_Module::adopt_token( $values['ai_token'] ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Repleo_Bot_Sync_Catalog::HOOK_AUTO );
			}
		}

		Repleo_Bot_Support_Logger::info( 'Settings updated on the "' . $tab . '" tab.' );
	}

	/**
	 * Field map per tab.
	 *
	 * @param string $tab Tab slug.
	 * @return array<string,string>
	 */
	private function fields_for_tab( $tab ) {
		switch ( $tab ) {
			case 'ai':
				return array(
					'ai_enabled'        => 'checkbox',
					'ai_token'          => 'text',
					'ai_timeout'        => 'int',
					'ai_fallback_local' => 'checkbox',
					'ai_signature'      => 'checkbox',
					'media_enabled'     => 'checkbox',
					'store_api_enabled' => 'checkbox',
				);

			case 'shop':
				return array(
					'reply_language'      => 'key',
					'sync_wp_locale'      => 'checkbox',
					'cart_merge_messages' => 'checkbox',
					'brand_browsing'      => 'checkbox',
					'followup_enabled'        => 'checkbox',
					'followup_first_minutes'  => 'int',
					'followup_second_minutes' => 'int',
					'greeting_message'    => 'textarea',
					'currency_suffix'     => 'text',
					'results_limit'       => 'int',
					'gallery_limit'       => 'int',
					'cart_lifetime_hours' => 'int',
					'checkout_collect'    => 'checkbox',
					'checkout_email'      => 'checkbox',
					'support_phone'       => 'text',
					'support_contact_id'  => 'text',
					'notify_owner_orders' => 'checkbox',
					'owner_orders_scope'  => 'key',
					'notify_processing'   => 'checkbox',
					'notify_completed'    => 'checkbox',
					'notify_cancelled'    => 'checkbox',
					'admin_chat_id'       => 'text',
					'admin_platform'      => 'key',
					'logging_enabled'     => 'checkbox',
					'log_level'           => 'key',
				);

			default:
				$fields = array(
					'telegram_enabled' => 'checkbox',
					'telegram_token'   => 'text',
				);

				// ⚠️ A hidden checkbox posts nothing, and an absent checkbox
				// saves as off. If the Bale card is not on screen its fields
				// must stay out of this map entirely — otherwise saving the
				// tab would quietly switch off a channel the owner cannot
				// even see, and switching the site back to Persian would
				// reveal a Bale bot that had turned itself off.
				if ( $this->show_bale() ) {
					$fields = array(
						'bale_enabled' => 'checkbox',
						'bale_token'   => 'text',
					) + $fields;
				}

				return $fields;
		}
	}

	/**
	 * Sanitise one value.
	 *
	 * @param string $key   Setting key.
	 * @param string $type  Field type.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private function sanitise( $key, $type, $value ) {
		switch ( $type ) {
			case 'textarea':
				return sanitize_textarea_field( $value );

			case 'url':
				return esc_url_raw( trim( $value ) );

			case 'int':
				return absint( $value );

			case 'key':
				return sanitize_key( $value );

			default:
				return sanitize_text_field( trim( $value ) );
		}
	}
}
