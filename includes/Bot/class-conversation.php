<?php
/**
 * The conversation brain: takes a normalised update and decides what to say.
 *
 * Flow for a text message:
 *   1. rate-limit the chat
 *   2. detect and remember the customer's language
 *   3. handle commands (/start, /cart, /help)
 *   4. ask the AI service if enabled — run whatever directives come back
 *   5. otherwise fall back to the local keyword classifier
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Conversation {

	const LANG_TRANSIENT = 'repleo_bot_lang_';
	const RATE_TRANSIENT = 'repleo_bot_rate_';

	/** Running "added to cart" message, so a burst of adds edits one message. */
	const ADDED_TRANSIENT = 'repleo_bot_added_';

	/** How long that message stays editable. Both platforms refuse older ones. */
	const ADDED_WINDOW = 1800;

	/**
	 * Platform slug.
	 *
	 * @var string
	 */
	private $platform;

	/**
	 * Messenger client.
	 *
	 * @var Repleo_Bot_API_Abstract_Client
	 */
	private $client;

	/**
	 * Cart storage.
	 *
	 * @var Repleo_Bot_Bot_Cart_Store
	 */
	private $cart;

	/**
	 * Product finder.
	 *
	 * @var Repleo_Bot_Bot_Product_Finder
	 */
	private $finder;

	/**
	 * Checkout service.
	 *
	 * @var Repleo_Bot_Bot_Checkout_Service
	 */
	private $checkout;

	/**
	 * Profile and checkout-state storage.
	 *
	 * @var Repleo_Bot_Bot_Profile_Store
	 */
	private $profiles;

	/**
	 * Current language.
	 *
	 * @var string
	 */
	private $lang = 'fa';

	/**
	 * Keyboard builder.
	 *
	 * @var Repleo_Bot_Bot_Keyboard_Factory
	 */
	private $keyboard;

	/**
	 * Product presenter.
	 *
	 * @var Repleo_Bot_Bot_Product_Presenter
	 */
	private $presenter;

	/**
	 * Constructor.
	 *
	 * @param string $platform Platform slug.
	 */
	public function __construct( $platform ) {
		$this->platform = $platform;
		$this->client   = Repleo_Bot_API_Client_Factory::get( $platform );
		$this->cart     = new Repleo_Bot_Bot_Cart_Store();
		$this->finder   = new Repleo_Bot_Bot_Product_Finder();
		$this->checkout = new Repleo_Bot_Bot_Checkout_Service( $this->cart );
		$this->profiles = new Repleo_Bot_Bot_Profile_Store();
	}

	/**
	 * Prepare language-dependent helpers for a chat.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Incoming text, if any.
	 */
	private function prepare( $chat_id, $text = '' ) {
		$this->lang = $this->resolve_language( $chat_id, $text );

		// WooCommerce strings (order statuses, price format) must follow the
		// same language as the rest of the reply.
		Repleo_Bot_Core_I18n::apply_wp_locale( $this->lang );

		$this->keyboard  = new Repleo_Bot_Bot_Keyboard_Factory( $this->lang );
		$this->presenter = new Repleo_Bot_Bot_Product_Presenter( $this->client, $this->keyboard, $this->lang );
	}

	/**
	 * Translate helper.
	 *
	 * @param string $key Catalogue key.
	 * @param mixed  ...$args sprintf arguments.
	 * @return string
	 */
	private function t( $key, ...$args ) {
		return Repleo_Bot_Core_I18n::t( $key, $this->lang, ...$args );
	}

	/**
	 * Send text, promoting any bare URLs to buttons.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message.
	 * @param array|null $markup  Optional keyboard.
	 */
	private function say( $chat_id, $text, $markup = null ) {
		$markup = $this->keyboard->with_extracted_links( $text, $markup );
		$this->client->send_message( $chat_id, $text, $markup );
	}

	/**
	 * Warm up language helpers for a callback query, where there is no new
	 * text to detect a language from.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function handle_callback_context( $chat_id ) {
		$this->prepare( $chat_id, '' );
	}

	/**
	 * Entry point for an incoming text message.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message body.
	 */
	public function handle_message( $chat_id, $text ) {
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return;
		}

		$this->prepare( $chat_id, $text );

		if ( $this->is_rate_limited( $chat_id ) ) {
			return;
		}

		Repleo_Bot_Admin_Ai_Promo::count_message();

		// A reminder must never arrive mid-conversation.
		Repleo_Bot_Bot_Followup::touch( $this->platform, $chat_id );

		if ( ! $this->store_available() ) {
			$this->say( $chat_id, $this->t( 'store_unavailable' ) );

			return;
		}

		if ( $this->handle_checkout_answer( $chat_id, $text ) ) {
			return;
		}

		if ( $this->handle_menu_button( $chat_id, $text ) ) {
			return;
		}

		if ( $this->handle_command( $chat_id, $text ) ) {
			return;
		}

		$ai = new Repleo_Bot_AI_Repleo_Client();

		if ( $ai->is_available() ) {
			$response = $ai->ask( $this->platform, $chat_id, $text, $this->lang );

			if ( ! is_wp_error( $response ) ) {
				$this->handle_ai_response( $chat_id, $response );

				return;
			}

			if ( ! Repleo_Bot_Support_Options::is( 'ai_fallback_local' ) ) {
				$this->say( $chat_id, $this->t( 'ai_unavailable' ) );

				return;
			}
		}

		$this->handle_locally( $chat_id, $text );
	}

	/**
	 * Entry point for a voice note or a picture.
	 *
	 * The file is downloaded here rather than linked, then handed to the AI
	 * service as bytes. Nothing else in the flow changes: whatever the
	 * assistant understands from the audio or the image is answered exactly
	 * like a typed message, directives and all.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param array      $media   Descriptor from the dispatcher.
	 */
	public function handle_media( $chat_id, array $media ) {
		$caption = isset( $media['caption'] ) ? trim( (string) $media['caption'] ) : '';

		$this->prepare( $chat_id, $caption );

		if ( $this->is_rate_limited( $chat_id ) ) {
			return;
		}

		// Off by default, because each of these costs the shop extra tokens.
		// Silence would look like a broken bot, so the customer is told.
		if ( ! Repleo_Bot_Support_Options::is( 'media_enabled' ) ) {
			$this->say( $chat_id, $this->t( 'media_disabled' ) );

			return;
		}

		$ai = new Repleo_Bot_AI_Repleo_Client();

		// Media is understood by the AI service; without it there is nothing
		// on this site that can read a picture or hear a voice note.
		if ( ! $ai->is_available() ) {
			$this->say( $chat_id, $this->t( 'media_disabled' ) );

			return;
		}

		Repleo_Bot_Admin_Ai_Promo::count_message();
		Repleo_Bot_Bot_Followup::touch( $this->platform, $chat_id );

		if ( ! $this->store_available() ) {
			$this->say( $chat_id, $this->t( 'store_unavailable' ) );

			return;
		}

		$file = $this->client->download_file( $media['file_id'] );

		if ( is_wp_error( $file ) ) {
			Repleo_Bot_Support_Logger::warning(
				'[media] Download failed: ' . $file->get_error_message(),
				array( 'platform' => $this->platform )
			);

			$this->say( $chat_id, $this->t( 'media_failed' ) );

			return;
		}

		$response = $ai->ask(
			$this->platform,
			$chat_id,
			$caption,
			$this->lang,
			array(
				'kind'  => (string) $media['kind'],
				'bytes' => $file['bytes'],
				'name'  => $file['name'],
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->say( $chat_id, $this->t( 'ai_unavailable' ) );

			return;
		}

		$this->handle_ai_response( $chat_id, $response );
	}

	/**
	 * Act on the payload of a deep link.
	 *
	 * The link a channel post carries looks like
	 * `https://ble.ir/YourBot?start=p_123`, and the messenger turns that into
	 * "/start p_123" the moment the customer taps it. So one tap both starts
	 * the bot and lands the customer on the product — no searching, no menu.
	 *
	 * Unknown payloads deliberately fall through to the normal greeting: a
	 * link that points at a deleted product should still open a working bot,
	 * not an error.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $payload Everything after "/start ".
	 * @return bool Whether the payload was recognised.
	 */
	private function open_deep_link( $chat_id, $payload ) {
		// Only a product for now, but the prefix leaves room for categories
		// and campaigns without changing the link format again.
		if ( ! preg_match( '/^p[_-]?(\d+)$/', $payload, $match ) ) {
			return false;
		}

		$product_id = absint( $match[1] );
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product || ! $product->is_visible() ) {
			return false;
		}

		// The greeting still comes first. Someone opening the bot for the
		// first time needs to know what it is before being shown a product.
		$this->send_greeting( $chat_id );

		$this->presenter->send_card( $chat_id, $product );

		Repleo_Bot_Support_Logger::debug( sprintf( '[deeplink] Product #%d opened from a link.', $product_id ) );

		return true;
	}

	/**
	 * Handle slash commands. Returns true when the message was a command.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message body.
	 * @return bool
	 */
	private function handle_command( $chat_id, $text ) {
		$command = strtolower( ltrim( $text, '/' ) );

		// A deep link arrives as "/start <payload>". Splitting it here keeps
		// every other command working exactly as before, since none of them
		// take an argument.
		$payload = '';

		if ( false !== strpos( $command, ' ' ) ) {
			list( $command, $payload ) = explode( ' ', $command, 2 );
			$payload                   = trim( $payload );
		}

		switch ( $command ) {
			case 'start':
				if ( '' !== $payload && $this->open_deep_link( $chat_id, $payload ) ) {
					return true;
				}

				$this->send_greeting( $chat_id );
				return true;

			case 'cart':
			case 'سبد':
				$this->show_cart( $chat_id );
				return true;

			case 'help':
			case 'راهنما':
				$this->say( $chat_id, $this->t( 'how_to_buy' ), $this->keyboard->view_cart() );
				return true;

			case 'menu':
			case 'منو':
				$this->open_menu( $chat_id );
				return true;

			case 'id':
				// The owner chat id is needed in the settings screen, and a
				// shop owner has no other way to discover it.
				$this->say( $chat_id, (string) $chat_id );
				return true;
		}

		return false;
	}

	/**
	 * Act on a successful AI response.
	 *
	 * @param int|string $chat_id  Chat id.
	 * @param array      $response Normalised AI response.
	 */
	private function handle_ai_response( $chat_id, array $response ) {
		if ( ! empty( $response['silent'] ) ) {
			return;
		}

		$parsed = Repleo_Bot_AI_Directive_Parser::parse( $response['reply'] );

		if ( '' !== $parsed['text'] ) {
			if ( ! empty( $response['media_url'] ) ) {
				$this->client->send_photo( $chat_id, $response['media_url'], $parsed['text'] );
			} else {
				$this->say( $chat_id, $parsed['text'] );
			}
		}

		foreach ( $parsed['actions'] as $action ) {
			$this->run_action( $chat_id, $action['type'], $action['value'] );
		}
	}

	/**
	 * Run a single directive.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $type    Action type.
	 * @param string     $value   Action argument.
	 */
	private function run_action( $chat_id, $type, $value ) {
		switch ( $type ) {
			case 'search':
				$this->search_and_present( $chat_id, $value );
				break;

			case 'image_search':
				$this->present_images( $chat_id, $value );
				break;

			case 'add_to_cart':
				$product = $this->finder->find_one( $value );

				if ( $product ) {
					$this->add_to_cart( $chat_id, $product->get_id() );
				} else {
					$this->say( $chat_id, $this->t( 'product_not_found', $value ) );
				}
				break;

			case 'view_cart':
				$this->show_cart( $chat_id );
				break;

			case 'checkout':
				$this->do_checkout( $chat_id );
				break;

			case 'how_to_buy':
				$this->say( $chat_id, $this->t( 'how_to_buy' ), $this->keyboard->view_cart() );
				break;

			case 'support':
				$this->send_support( $chat_id );
				break;

			case 'categories':
				$this->show_categories( $chat_id );
				break;
		}
	}

	/**
	 * Fall back to the local classifier.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message body.
	 */
	private function handle_locally( $chat_id, $text ) {
		$nlp      = new Repleo_Bot_AI_Local_Nlp();
		$analysis = $nlp->analyse( $text );

		switch ( $analysis['intent'] ) {
			case 'view_cart':
				$this->show_cart( $chat_id );
				break;

			case 'checkout':
				$this->do_checkout( $chat_id );
				break;

			case 'support':
				$this->send_support( $chat_id );
				break;

			case 'how_to_buy':
				$this->say( $chat_id, $this->t( 'how_to_buy' ), $this->keyboard->view_cart() );
				break;

			case 'browse_categories':
				$this->show_categories( $chat_id );
				break;

			case 'image_search':
				if ( '' === $analysis['entity'] ) {
					$this->say( $chat_id, $this->t( 'image_unclear' ) );
					break;
				}

				$this->present_images( $chat_id, $analysis['entity'] );
				break;

			case 'search_product':
			default:
				if ( '' === $analysis['entity'] ) {
					$this->say( $chat_id, $this->t( 'search_unclear' ) );
					break;
				}

				$this->search_and_present( $chat_id, $analysis['entity'] );
				break;
		}
	}

	/**
	 * Run a search and send product cards.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $query   Search term.
	 */
	public function search_and_present( $chat_id, $query ) {
		$limit = (int) Repleo_Bot_Support_Options::get( 'results_limit', 4 );
		$limit = max( 1, min( 10, $limit ) );

		$this->say( $chat_id, $this->t( 'searching_for', $query ) );

		$ids = $this->finder->search( $query, $limit );

		if ( empty( $ids ) ) {
			$this->say( $chat_id, $this->t( 'product_not_found', $query ) );

			return;
		}

		$this->say( $chat_id, $this->t( 'results_for', $query ) );

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$this->presenter->send_card( $chat_id, $product );
			}
		}

		$this->say( $chat_id, $this->t( 'checkout_prompt' ), $this->keyboard->view_cart() );
	}

	/**
	 * Send the products of one brand inside one category.
	 *
	 * @param int|string $chat_id  Chat id.
	 * @param int        $term_id  product_cat term id.
	 * @param int        $brand_id Brand term id.
	 * @param int        $page     Zero-based page.
	 */
	public function show_brand_products( $chat_id, $term_id, $brand_id, $page = 0 ) {
		$term  = get_term( (int) $term_id, 'product_cat' );
		$brand = get_term( (int) $brand_id, Repleo_Bot_Bot_Brand_Finder::taxonomy() );

		if ( ! $term || is_wp_error( $term ) || ! $brand || is_wp_error( $brand ) ) {
			$this->say( $chat_id, $this->t( 'category_empty' ) );

			return;
		}

		$limit = (int) Repleo_Bot_Support_Options::get( 'results_limit', 4 );
		$limit = max( 1, min( 10, $limit ) );
		$page  = max( 0, (int) $page );

		// One extra row tells whether a next page exists.
		$ids = Repleo_Bot_Bot_Brand_Finder::products( $term->term_id, $brand->term_id, $limit + 1, $page * $limit );

		if ( empty( $ids ) ) {
			$this->say( $chat_id, $this->t( $page > 0 ? 'no_more_products' : 'brand_empty' ) );

			return;
		}

		$has_more = count( $ids ) > $limit;
		$ids      = array_slice( $ids, 0, $limit );

		if ( 0 === $page ) {
			$this->say( $chat_id, $this->t( 'brand_products', $brand->name, $term->name ) );
		}

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$this->presenter->send_card( $chat_id, $product );
			}
		}

		if ( ! $has_more ) {
			$this->say( $chat_id, $this->t( 'checkout_prompt' ), $this->keyboard->view_cart() );

			return;
		}

		$rows   = array();
		$rows[] = array( $this->keyboard->button( $this->t( 'btn_more_products' ), 'bp:' . $term->term_id . ':' . $brand->term_id . ':' . ( $page + 1 ) ) );
		$rows[] = array( $this->keyboard->button( $this->t( 'btn_view_cart' ), 'v' ) );

		$this->say( $chat_id, $this->t( 'checkout_prompt' ), $this->keyboard->markup( $rows ) );
	}

	/**
	 * Send gallery images for the best match of a query.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $query   Search term.
	 */
	public function present_images( $chat_id, $query ) {
		$this->say( $chat_id, $this->t( 'fetching_images', $query ) );

		$product = $this->finder->find_one( $query );

		if ( ! $product ) {
			$this->say( $chat_id, $this->t( 'product_not_found', $query ) );

			return;
		}

		$this->say( $chat_id, $this->t( 'images_for', $product->get_name() ) );
		$this->presenter->send_card( $chat_id, $product );
		$this->presenter->send_gallery( $chat_id, $product->get_id() );
	}

	/**
	 * Add a product to the chat cart.
	 *
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product or variation id.
	 */
	public function add_to_cart( $chat_id, $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_purchasable() ) {
			$this->say( $chat_id, $this->t( 'generic_error' ) );

			return;
		}

		if ( ! $product->is_in_stock() ) {
			$this->say( $chat_id, $this->t( 'out_of_stock' ) );

			return;
		}

		$lines  = $this->cart->get( $this->platform, $chat_id );
		$before = isset( $lines[ $product->get_id() ] ) ? (int) $lines[ $product->get_id() ] : 0;
		$after  = $this->cart->add( $this->platform, $chat_id, $product->get_id(), 1 );
		$name   = Repleo_Bot_Support_Product_Name::product( $product );

		// Already holding everything that is in stock.
		if ( $after <= $before ) {
			$this->say(
				$chat_id,
				$this->t( 'stock_limit', number_format_i18n( max( $after, $before ) ), $name ),
				$this->keyboard->view_cart()
			);

			return;
		}

		if ( $this->merge_add_to_cart( $chat_id, $name ) ) {
			return;
		}

		$this->say(
			$chat_id,
			$this->t( 'added_to_cart', $name ),
			$this->keyboard->view_cart()
		);
	}

	/**
	 * Keep one running "added to cart" message per burst.
	 *
	 * The first product still produces the ordinary confirmation. Every
	 * product added after that rewrites the same message with the full list
	 * instead of pushing another notification, so a customer who taps five
	 * products in a row sees one tidy message rather than five.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $name    Product just added.
	 * @return bool Whether the confirmation was handled here.
	 */
	private function merge_add_to_cart( $chat_id, $name ) {
		if ( ! Repleo_Bot_Support_Options::is( 'cart_merge_messages' ) ) {
			return false;
		}

		$key   = self::ADDED_TRANSIENT . md5( $this->platform . '|' . $chat_id );
		$state = get_transient( $key );

		// Nothing to extend: remember the message we are about to send.
		if ( ! is_array( $state ) || empty( $state['message_id'] ) ) {
			$result = $this->client->send_message(
				$chat_id,
				$this->t( 'added_to_cart', $name ),
				$this->keyboard->view_cart()
			);

			$message_id = ( ! is_wp_error( $result ) && isset( $result['result']['message_id'] ) )
				? (int) $result['result']['message_id']
				: 0;

			if ( $message_id ) {
				set_transient(
					$key,
					array(
						'message_id' => $message_id,
						'names'      => array( $name ),
					),
					self::ADDED_WINDOW
				);
			}

			return true;
		}

		$names = isset( $state['names'] ) && is_array( $state['names'] ) ? $state['names'] : array();

		// Same product tapped twice: show it once, with a count.
		$names[] = $name;
		$names   = array_slice( $names, -20 );

		$text   = $this->t( 'added_to_cart_multi' ) . "\n";
		$counts = array_count_values( $names );

		foreach ( $counts as $label => $count ) {
			$text .= $count > 1
				? sprintf( "• %s ×%s\n", $label, number_format_i18n( $count ) )
				: sprintf( "• %s\n", $label );
		}

		$result = $this->client->edit_message_text(
			$chat_id,
			$state['message_id'],
			trim( $text ),
			$this->keyboard->view_cart()
		);

		// The message was deleted, is too old to edit, or the platform said
		// no — fall back to a fresh message rather than swallowing the reply.
		if ( is_wp_error( $result ) ) {
			delete_transient( $key );

			return false;
		}

		set_transient(
			$key,
			array(
				'message_id' => (int) $state['message_id'],
				'names'      => $names,
			),
			self::ADDED_WINDOW
		);

		return true;
	}

	/**
	 * Start a new confirmation message next time something is added.
	 *
	 * Called whenever the customer moves on — opening the cart, checking out
	 * or clearing it — so the running message is never resurrected later.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	private function reset_add_to_cart_message( $chat_id ) {
		delete_transient( self::ADDED_TRANSIENT . md5( $this->platform . '|' . $chat_id ) );
	}

	/**
	 * Adjust a cart line by a delta.
	 *
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 * @param int        $delta      +1 or -1.
	 */
	public function adjust_quantity( $chat_id, $product_id, $delta ) {
		$lines   = $this->cart->get( $this->platform, $chat_id );
		$current = isset( $lines[ $product_id ] ) ? $lines[ $product_id ] : 0;

		$this->cart->set_quantity( $this->platform, $chat_id, $product_id, $current + (int) $delta );

		if ( (int) $delta > 0 && $current > 0 ) {
			$lines = $this->cart->get( $this->platform, $chat_id );
			$now   = isset( $lines[ $product_id ] ) ? (int) $lines[ $product_id ] : 0;

			if ( $now <= $current ) {
				$product = wc_get_product( $product_id );

				if ( $product ) {
					$this->say( $chat_id, $this->t( 'stock_limit', number_format_i18n( max( $now, 1 ) ), Repleo_Bot_Support_Product_Name::product( $product ) ) );
				}
			}
		}

		$this->show_cart( $chat_id );
	}

	/**
	 * Render the cart.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function show_cart( $chat_id ) {
		$this->reset_add_to_cart_message( $chat_id );

		$adjusted = $this->cart->enforce_stock( $this->platform, $chat_id );
		$lines    = $this->cart->get( $this->platform, $chat_id );

		if ( empty( $lines ) ) {
			$this->say( $chat_id, $adjusted ? $this->t( 'cart_stock_adjusted' ) . "\n\n" . $this->t( 'cart_empty' ) : $this->t( 'cart_empty' ) );

			return;
		}

		$text     = $adjusted ? $this->t( 'cart_stock_adjusted' ) . "\n\n" . $this->t( 'cart_heading' ) : $this->t( 'cart_heading' );
		$total    = 0.0;
		$buttons  = array();
		$stale    = false;

		foreach ( $lines as $product_id => $quantity ) {
			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				$this->cart->remove( $this->platform, $chat_id, $product_id );
				$stale = true;
				continue;
			}

			$price      = (float) $product->get_price();
			$line_total = $price * $quantity;
			$total     += $line_total;

			$line_name = Repleo_Bot_Support_Product_Name::product( $product );

			$text .= $this->t(
				'cart_line',
				$line_name,
				$quantity,
				$this->presenter->format_price( $price )
			) . "\n";

			$buttons[] = array(
				'id'    => $product_id,
				'label' => sprintf( '%s (%d)', self::short_label( $product ), $quantity ),
			);
		}

		if ( empty( $buttons ) ) {
			$this->say( $chat_id, $this->t( 'cart_empty' ) );

			return;
		}

		$text .= $this->t( 'cart_total', $this->presenter->format_price( $total ) );

		if ( $stale ) {
			Repleo_Bot_Support_Logger::info( 'Removed unavailable products from a chat cart.' );
		}

		$this->say( $chat_id, $text, $this->keyboard->cart( $buttons ) );
	}

	/**
	 * Tell the customer the cart changed because of stock, and show it.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	private function show_cart_after_stock_change( $chat_id ) {
		if ( $this->cart->is_empty( $this->platform, $chat_id ) ) {
			$this->say( $chat_id, $this->t( 'cart_stock_adjusted' ) . "\n\n" . $this->t( 'cart_empty' ) );

			return;
		}

		$this->say( $chat_id, $this->t( 'cart_stock_adjusted' ) );
		$this->show_cart( $chat_id );
	}

	/**
	 * A cart button label that still tells two variations apart.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	private static function short_label( $product ) {
		$name = wp_strip_all_tags( (string) $product->get_name() );

		if ( $product->is_type( 'variation' ) ) {
			$full = Repleo_Bot_Support_Product_Name::product( $product );

			// The parent name is the same on every line; the attributes are
			// what the customer needs to see on a narrow button.
			if ( $full !== $name ) {
				return mb_substr( (string) preg_replace( '/^[\s—]+/u', '', mb_substr( $full, mb_strlen( $name ) ) ), 0, 22 );
			}
		}

		return mb_substr( $name, 0, 18 );
	}

	/**
	 * Empty the cart.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function clear_cart( $chat_id ) {
		$this->cart->clear( $this->platform, $chat_id );
		$this->reset_add_to_cart_message( $chat_id );
		$this->say( $chat_id, $this->t( 'cart_cleared' ) );
	}

	/**
	 * Begin checkout: collect delivery details first (unless disabled), then
	 * create the order.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function do_checkout( $chat_id ) {
		$this->reset_add_to_cart_message( $chat_id );

		// Something sold out or ran low since it was added: show the
		// corrected cart instead of taking the customer through checkout.
		if ( $this->cart->enforce_stock( $this->platform, $chat_id ) ) {
			$this->show_cart_after_stock_change( $chat_id );

			return;
		}

		if ( $this->cart->is_empty( $this->platform, $chat_id ) ) {
			$this->say( $chat_id, $this->t( 'cart_empty' ) );

			return;
		}

		if ( ! Repleo_Bot_Support_Options::is( 'checkout_collect' ) ) {
			$this->finalise_order( $chat_id, $this->profiles->get_profile( $this->platform, $chat_id ) );

			return;
		}

		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		if ( $this->profiles->is_complete( $profile ) ) {
			$this->send_summary( $chat_id, $profile, true );

			return;
		}

		$this->start_info_flow( $chat_id, $profile );
	}

	/**
	 * Create the WooCommerce order and send the payment link.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param array      $profile Delivery details.
	 */
	private function finalise_order( $chat_id, array $profile, $shipping_method = null ) {
		$order = $this->checkout->create_order( $this->platform, $chat_id, $this->lang, $profile, $shipping_method );

		if ( is_wp_error( $order ) ) {
			if ( 'bcp_stock_changed' === $order->get_error_code() ) {
				$this->show_cart_after_stock_change( $chat_id );

				return;
			}

			$message = ( 'bcp_empty_cart' === $order->get_error_code() )
				? $this->t( 'cart_empty' )
				: $this->t( 'generic_error' );

			$this->say( $chat_id, $message );

			return;
		}

		$text = $this->t(
			'invoice_created',
			$order->get_order_number(),
			$this->presenter->format_price( $order->get_total() )
		);

		// Spelled out, or the total looks larger than the cart for no reason.
		$shipping_total = (float) $order->get_shipping_total();

		if ( $shipping_total > 0 ) {
			$text .= "\n" . $this->t(
				'order_shipping_line',
				wp_strip_all_tags( (string) $order->get_shipping_method() ),
				$this->presenter->format_price( $shipping_total )
			);
		}

		// Opt-in credit line. Off by default: an unexpected footer on a
		// customer's invoice is the shop owner's call, not the plugin's.
		if ( Repleo_Bot_Support_Options::is( 'ai_signature' ) ) {
			$text .= "\n\n" . $this->t( 'powered_by' );
		}

		$this->client->send_message( $chat_id, $text, $this->keyboard->pay( $this->checkout->payment_url( $order ) ) );

		// The shop owner's alert is no longer sent from here. It is raised by
		// Repleo_Bot_WooCommerce_Order_Notifier for every order, whichever channel
		// created it — sending from both places would announce bot orders
		// twice and website orders never.
	}

	/**
	 * Send gallery images for a known product id (callback path).
	 *
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 */
	public function send_gallery( $chat_id, $product_id ) {
		$this->presenter->send_gallery( $chat_id, $product_id );
	}

	/**
	 * Send the configured greeting.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	private function send_greeting( $chat_id ) {
		$custom = trim( (string) Repleo_Bot_Support_Options::get( 'greeting_message' ) );
		$text   = '' !== $custom ? $custom : $this->t( 'greeting_default' );

		// The reply keyboard persists under the input box, giving the chat a
		// permanent menu without any extra taps.
		$this->client->send_message( $chat_id, $text, $this->keyboard->main_menu() );
	}


	/* --------------------------------------------------------------------
	 * Checkout information flow
	 * ----------------------------------------------------------------- */

	/**
	 * Kick off the question sequence, resuming at the first missing field.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param array      $profile Existing profile.
	 */
	private function start_info_flow( $chat_id, array $profile ) {
		foreach ( Repleo_Bot_Bot_Profile_Store::fields() as $field ) {
			if ( empty( $profile[ $field ] ) ) {
				$this->profiles->set_state( $this->platform, $chat_id, $field, $profile );
				$this->ask_for( $chat_id, $field );

				return;
			}
		}

		$this->send_summary( $chat_id, $profile );
	}

	/**
	 * Ask the question for a field.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $field   Field name.
	 */
	private function ask_for( $chat_id, $field ) {
		$keys = array(
			'name'     => 'ask_name',
			'phone'    => 'ask_phone',
			'email'    => 'ask_email',
			'city'     => 'ask_city',
			'address'  => 'ask_address',
			'postcode' => 'ask_postcode',
		);

		$this->say( $chat_id, $this->t( $keys[ $field ] ) );
	}

	/**
	 * Consume a message as an answer to the pending checkout question.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message.
	 * @return bool True when the message was handled here.
	 */
	private function handle_checkout_answer( $chat_id, $text ) {
		$state = $this->profiles->get_state( $this->platform, $chat_id );

		if ( null === $state ) {
			return false;
		}

		// A menu tap or command aborts the flow gracefully.
		if (
			0 === strpos( $text, '/' )
			|| '' !== Repleo_Bot_Core_I18n::match_menu( $text )
			|| Repleo_Bot_Core_I18n::is_menu_request( $text )
		) {
			$this->profiles->clear_state( $this->platform, $chat_id );

			return false;
		}

		$field = $state['step'];
		$data  = $state['data'];
		$value = sanitize_text_field( mb_substr( $text, 0, 190 ) );

		if ( 'phone' === $field ) {
			$value = Repleo_Bot_Bot_Profile_Store::normalise_phone( $value );

			if ( '' === $value ) {
				$this->say( $chat_id, $this->t( 'invalid_phone' ) );

				return true;
			}
		}

		if ( 'email' === $field ) {
			$value = Repleo_Bot_Bot_Profile_Store::normalise_email( $value );

			if ( '' === $value ) {
				$this->say( $chat_id, $this->t( 'invalid_email' ) );

				return true;
			}
		}

		if ( 'postcode' === $field && '-' === trim( $value ) ) {
			$value = '';
		}

		if ( 'postcode' !== $field && '' === trim( $value ) ) {
			$this->ask_for( $chat_id, $field );

			return true;
		}

		$data[ $field ] = $value;

		// Editing one detail should not drag the customer through the other
		// four questions again.
		if ( isset( $data['__single'] ) && $data['__single'] === $field ) {
			unset( $data['__single'] );

			$this->profiles->clear_state( $this->platform, $chat_id );
			$this->profiles->save_profile( $this->platform, $chat_id, $data );
			$this->send_summary( $chat_id, $data );

			return true;
		}

		$fields = Repleo_Bot_Bot_Profile_Store::fields();
		$index  = array_search( $field, $fields, true );
		$next   = null;

		/*
		 * ⚠️ A field that already has an answer is skipped rather than asked
		 * again. A returning customer whose address is on file but who has
		 * never given an email is missing a field in the *middle* of the
		 * list, and walking blindly to the next one would march them back
		 * through the city, address and postcode they already gave.
		 */
		if ( false !== $index ) {
			foreach ( array_slice( $fields, $index + 1 ) as $candidate ) {
				if ( empty( $data[ $candidate ] ) ) {
					$next = $candidate;

					break;
				}
			}
		}

		if ( null !== $next ) {
			$this->profiles->set_state( $this->platform, $chat_id, $next, $data );
			$this->ask_for( $chat_id, $next );

			return true;
		}

		$this->profiles->clear_state( $this->platform, $chat_id );
		$this->profiles->save_profile( $this->platform, $chat_id, $data );
		$this->send_summary( $chat_id, $data );

		return true;
	}

	/**
	 * Show the confirm/edit/cancel summary.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param array      $profile Collected details.
	 */
	private function send_summary( $chat_id, array $profile, $returning = false ) {
		$text = '';

		// A returning customer should see why they are being shown an old
		// address rather than being asked for a new one.
		if ( $returning ) {
			$text .= $this->t( 'saved_address_intro' ) . "\n\n";
		}

		$text .= $this->t(
			'checkout_summary',
			$profile['name'] ?? '—',
			$profile['phone'] ?? '—',
			$profile['city'] ?? '—',
			$profile['address'] ?? '—',
			! empty( $profile['postcode'] ) ? $profile['postcode'] : '—'
		);

		// The email line is appended rather than built into the summary, so a
		// shop that does not ask for one never sees an empty row.
		if ( Repleo_Bot_Bot_Profile_Store::wants_email() ) {
			$text .= $this->t(
				'summary_email',
				! empty( $profile['email'] ) ? $profile['email'] : '—'
			);
		}

		$this->client->send_message( $chat_id, $text, $this->keyboard->confirm_info() );
	}

	/**
	 * Callback: confirm the saved details and place the order.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function confirm_checkout( $chat_id ) {
		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		if ( ! $this->profiles->is_complete( $profile ) ) {
			$this->start_info_flow( $chat_id, $profile );

			return;
		}

		// Delivery is chosen before the order exists. Afterwards it can only
		// be changed by editing the order by hand.
		if ( $this->ask_shipping( $chat_id, $profile ) ) {
			return;
		}

		$this->finalise_order( $chat_id, $profile );
	}

	/**
	 * Offer the shop's delivery methods.
	 *
	 * Zone matching is not trusted on its own: WooCommerce matches a zone on
	 * country, state and postcode, and a chat asks for none of them. A shop
	 * whose "Tehran" zone covers everywhere would otherwise charge a Tehran
	 * courier to a customer in another province without ever asking.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param array      $profile Delivery details.
	 * @return bool True when a question was asked and checkout should pause.
	 */
	private function ask_shipping( $chat_id, array $profile ) {
		$lines = $this->cart->get( $this->platform, $chat_id );
		$rates = Repleo_Bot_Bot_Shipping::rates( $lines, $profile );

		if ( empty( $rates ) ) {
			return false;
		}

		// One method is not a choice; it is applied and shown on the invoice.
		if ( 1 === count( $rates ) ) {
			$only = array_keys( $rates );
			$this->finalise_order( $chat_id, $profile, (string) $only[0] );

			return true;
		}

		$zones = array();

		foreach ( $rates as $entry ) {
			$zones[ $entry['zone'] ] = true;
		}

		$show_zone = count( $zones ) > 1;
		$buttons   = array();

		foreach ( $rates as $id => $entry ) {
			$cost  = (float) $entry['rate']->get_cost();
			$label = wp_strip_all_tags( $entry['rate']->get_label() );

			if ( $show_zone ) {
				$label .= ' — ' . $entry['zone'];
			}

			$price = $cost > 0 ? $this->presenter->format_price( $cost ) : $this->t( 'shipping_free' );

			$buttons[] = array(
				array(
					'text'          => $label . ' — ' . $price,
					'callback_data' => 'sh:' . $id,
				),
			);
		}

		$this->say( $chat_id, $this->t( 'pick_shipping' ), array( 'inline_keyboard' => $buttons ) );

		return true;
	}

	/**
	 * Callback: a delivery method was chosen.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $rate_id Shipping rate id.
	 */
	public function choose_shipping( $chat_id, $rate_id ) {
		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		$this->finalise_order( $chat_id, $profile, (string) $rate_id );
	}

	/**
	 * Callback: restart the question flow from scratch.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function edit_checkout_info( $chat_id ) {
		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		// With nothing saved there is nothing to pick from, so fall through
		// to the original question-by-question flow.
		if ( ! $this->profiles->is_complete( $profile ) ) {
			$this->profiles->save_profile( $this->platform, $chat_id, array() );
			$this->start_info_flow( $chat_id, array() );

			return;
		}

		$this->client->send_message(
			$chat_id,
			$this->t( 'choose_field' ),
			$this->keyboard->edit_fields()
		);
	}

	/**
	 * Ask for one saved detail again, leaving the rest alone.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $field   Field name.
	 */
	public function edit_single_field( $chat_id, $field ) {
		if ( ! in_array( $field, Repleo_Bot_Bot_Profile_Store::fields(), true ) ) {
			$this->edit_checkout_info( $chat_id );

			return;
		}

		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		$profile['__single'] = $field;

		$this->profiles->set_state( $this->platform, $chat_id, $field, $profile );
		$this->ask_for( $chat_id, $field );
	}

	/**
	 * Throw the saved details away and collect them from scratch.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function restart_checkout_info( $chat_id ) {
		$this->profiles->save_profile( $this->platform, $chat_id, array() );
		$this->profiles->clear_state( $this->platform, $chat_id );
		$this->start_info_flow( $chat_id, array() );
	}

	/**
	 * Re-send the summary, e.g. after the customer backs out of editing.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function show_checkout_summary( $chat_id ) {
		$profile = $this->profiles->get_profile( $this->platform, $chat_id );

		if ( ! $this->profiles->is_complete( $profile ) ) {
			$this->start_info_flow( $chat_id, $profile );

			return;
		}

		$this->profiles->clear_state( $this->platform, $chat_id );
		$this->send_summary( $chat_id, $profile );
	}

	/**
	 * Callback: abort checkout, keep the cart.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function cancel_checkout( $chat_id ) {
		$this->profiles->clear_state( $this->platform, $chat_id );
		$this->say( $chat_id, $this->t( 'checkout_cancelled' ), $this->keyboard->view_cart() );
	}

	/* --------------------------------------------------------------------
	 * Menu, categories, orders, support
	 * ----------------------------------------------------------------- */

	/**
	 * Handle a tap on the persistent menu.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Message.
	 * @return bool True when handled.
	 */
	private function handle_menu_button( $chat_id, $text ) {
		// With the keyboard hidden there is no button to tap, so a plain
		// "menu" message brings it back.
		if ( Repleo_Bot_Core_I18n::is_menu_request( $text ) ) {
			$this->open_menu( $chat_id );

			return true;
		}

		switch ( Repleo_Bot_Core_I18n::match_menu( $text ) ) {
			case 'menu_close':
				$this->close_menu( $chat_id );
				return true;

			case 'menu_categories':
				$this->show_categories( $chat_id );
				return true;

			case 'menu_cart':
				$this->show_cart( $chat_id );
				return true;

			case 'menu_orders':
				$this->show_orders( $chat_id );
				return true;

			case 'menu_support':
				$this->send_support( $chat_id );
				return true;

			case 'menu_help':
				$this->say( $chat_id, $this->t( 'how_to_buy' ), $this->keyboard->view_cart() );
				return true;
		}

		return false;
	}

	/**
	 * Send the top-level product categories as inline buttons.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function show_categories( $chat_id ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'parent'     => 0,
				'number'     => 20,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			$this->say( $chat_id, $this->t( 'no_categories' ) );

			return;
		}

		$rows = array();

		foreach ( $terms as $term ) {
			$rows[] = array(
				'id'    => (int) $term->term_id,
				'label' => sprintf( '%s (%d)', $term->name, (int) $term->count ),
			);
		}

		$this->client->send_message(
			$chat_id,
			$this->t( 'categories_heading' ),
			$this->keyboard->categories( $rows )
		);
	}

	/**
	 * Send a few products from a category (callback path).
	 *
	 * @param int|string $chat_id     Chat id.
	 * @param int        $term_id     Category term id.
	 * @param bool       $skip_brands Skip the brand step.
	 * @param int        $page        Zero-based page of results.
	 */
	public function show_category_products( $chat_id, $term_id, $skip_brands = false, $page = 0 ) {
		$term = get_term( (int) $term_id, 'product_cat' );

		if ( ! $term || is_wp_error( $term ) ) {
			$this->say( $chat_id, $this->t( 'category_empty' ) );

			return;
		}

		// Shops that tag products with brands get a brand step first. Shops
		// that do not — or categories carrying a single brand — go straight
		// to products exactly as before.
		if ( ! $skip_brands && Repleo_Bot_Bot_Brand_Finder::is_available() ) {
			$brands = Repleo_Bot_Bot_Brand_Finder::in_category( $term->term_id );

			if ( count( $brands ) > 1 ) {
				$this->client->send_message(
					$chat_id,
					$this->t( 'choose_brand', $term->name ),
					$this->keyboard->brands( $term->term_id, $brands )
				);

				return;
			}
		}

		$limit = (int) Repleo_Bot_Support_Options::get( 'results_limit', 4 );
		$limit = max( 1, min( 10, $limit ) );
		$page  = max( 0, (int) $page );

		// One extra row tells us whether a next page exists, without a
		// second count query.
		$ids = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => $limit + 1,
				'offset'   => $page * $limit,
				'category' => array( $term->slug ),
				'orderby'  => 'popularity',
				'return'   => 'ids',
			)
		);

		if ( empty( $ids ) ) {
			$this->say( $chat_id, $this->t( $page > 0 ? 'no_more_products' : 'category_empty' ) );

			return;
		}

		$has_more = count( $ids ) > $limit;
		$ids      = array_slice( $ids, 0, $limit );

		if ( 0 === $page ) {
			$this->say( $chat_id, $this->t( 'category_products', $term->name ) );
		}

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$this->presenter->send_card( $chat_id, $product );
			}
		}

		// The next page continues from the same offset order, so the
		// customer never sees the same products twice.
		$rows = array();

		if ( $has_more ) {
			$rows[] = array( $this->keyboard->button( $this->t( 'btn_more_products' ), 'gp:' . $term->term_id . ':' . ( $page + 1 ) ) );
		}

		$rows[] = array( $this->keyboard->button( $this->t( 'btn_view_cart' ), 'v' ) );

		$this->say( $chat_id, $this->t( 'checkout_prompt' ), $this->keyboard->markup( $rows ) );
	}

	/**
	 * List the chat's recent orders.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function show_orders( $chat_id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 5,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => Repleo_Bot_Bot_Checkout_Service::META_CHAT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => (string) $chat_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		if ( empty( $orders ) ) {
			$this->say( $chat_id, $this->t( 'orders_none' ) );

			return;
		}

		$text = $this->t( 'orders_heading' );

		foreach ( $orders as $order ) {
			if ( $order->get_meta( Repleo_Bot_Bot_Checkout_Service::META_PLATFORM ) !== $this->platform ) {
				continue;
			}

			$created = $order->get_date_created();

			$text .= $this->t(
				'orders_line',
				$order->get_order_number(),
				$this->status_label( $order->get_status() ),
				$this->presenter->format_price( $order->get_total() ),
				$created ? wp_date( 'Y/m/d', $created->getTimestamp() ) : '—'
			);
		}

		$this->say( $chat_id, $text );
	}

	/**
	 * An order status in the customer's language.
	 *
	 * WooCommerce names statuses in the site's admin language, so a Persian
	 * chat on an English-language site read "Completed". Core statuses come
	 * from the bot's own catalogue; custom ones keep WooCommerce's name.
	 *
	 * @param string $status Status slug without "wc-".
	 * @return string
	 */
	private function status_label( $status ) {
		$key   = 'order_status_' . $status;
		$label = $this->t( $key );

		return $label !== $key ? $label : wc_get_order_status_name( $status );
	}

	/**
	 * Show the reply keyboard.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function open_menu( $chat_id ) {
		$this->client->send_message(
			$chat_id,
			$this->t( 'menu_opened' ),
			$this->keyboard->main_menu()
		);
	}

	/**
	 * Dismiss the reply keyboard so it stops covering the chat.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function close_menu( $chat_id ) {
		$this->client->send_message(
			$chat_id,
			$this->t( 'menu_closed' ),
			$this->keyboard->remove_menu()
		);
	}

	/**
	 * Send the configured support contact details.
	 *
	 * @param int|string $chat_id Chat id.
	 */
	public function send_support( $chat_id ) {
		$phone   = trim( (string) Repleo_Bot_Support_Options::get( 'support_phone' ) );
		$contact = trim( (string) Repleo_Bot_Support_Options::get( 'support_contact_id' ) );

		$text = $this->t( 'support_message' );

		if ( '' !== $phone ) {
			$text .= "\n\n" . $this->t( 'support_phone_line', $phone );
		}

		if ( '' !== $contact ) {
			if ( '@' !== $contact[0] && false === strpos( $contact, 'http' ) ) {
				$contact = '@' . $contact;
			}

			$text .= "\n" . $this->t( 'support_id_line', $contact );
		}

		$this->say( $chat_id, $text );
	}

	/**
	 * Detect, cache and return the chat language.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param string     $text    Incoming text.
	 * @return string
	 */
	private function resolve_language( $chat_id, $text ) {
		/*
		 * A fixed language short-circuits detection entirely. This is the
		 * default (Persian) because guessing from a single short message is
		 * unreliable — "سلام قیمت؟" carries almost no signal, and one wrong
		 * guess makes the whole conversation switch language.
		 */
		$fixed = (string) Repleo_Bot_Support_Options::get( 'reply_language', 'fa' );

		if ( 'auto' !== $fixed && in_array( $fixed, Repleo_Bot_Core_I18n::languages(), true ) ) {
			return $fixed;
		}

		$key    = self::LANG_TRANSIENT . md5( $this->platform . '|' . $chat_id );
		$stored = get_transient( $key );

		if ( '' !== trim( (string) $text ) && ! $this->is_command( $text ) ) {
			$detected = Repleo_Bot_Core_I18n::detect( $text );
			set_transient( $key, $detected, 30 * DAY_IN_SECONDS );

			return $detected;
		}

		return $stored ? $stored : Repleo_Bot_Core_I18n::FALLBACK;
	}

	/**
	 * Whether a message is a slash command.
	 *
	 * @param string $text Message.
	 * @return bool
	 */
	private function is_command( $text ) {
		return 0 === strpos( trim( $text ), '/' );
	}

	/**
	 * Throttle a chat to a sane message rate.
	 *
	 * @param int|string $chat_id Chat id.
	 * @return bool True when the message should be dropped.
	 */
	private function is_rate_limited( $chat_id ) {
		$key   = self::RATE_TRANSIENT . md5( $this->platform . '|' . $chat_id );
		$count = (int) get_transient( $key );

		/**
		 * Filter how many messages a chat may send per 10 seconds.
		 *
		 * @param int $max Maximum messages.
		 */
		$max = (int) apply_filters( 'repleo_bot_rate_limit_per_10s', 6 );

		if ( $count >= $max ) {
			Repleo_Bot_Support_Logger::debug( 'Rate limited a chat.' );

			return true;
		}

		set_transient( $key, $count + 1, 10 );

		return false;
	}

	/**
	 * Whether WooCommerce is usable right now.
	 *
	 * @return bool
	 */
	private function store_available() {
		return function_exists( 'wc_get_product' ) && function_exists( 'wc_get_products' );
	}
}
