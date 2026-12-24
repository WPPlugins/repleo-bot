<?php
/**
 * Links that open a product inside the bot.
 *
 * A channel post is a dead end: the customer sees a product, wants it, and has
 * to go and find the bot, start it, and search for what they just looked at.
 * Most of them do not. A deep link collapses that into one tap — the bot
 * starts and the product card is already there, with its buy button.
 *
 * The link is built from the bot's own username, which is read from the
 * messenger once and cached, so the shop owner never has to type it.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_Deeplink {

	/** Where the resolved usernames live. */
	const CACHE_KEY = 'repleo_bot_bot_usernames';

	/** How long a username is trusted, in seconds. */
	const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Register the product-screen additions.
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 20, 2 );
	}

	/**
	 * The bot's public username on a platform.
	 *
	 * @param string $platform Platform slug.
	 * @return string Empty when the bot is not configured or unreachable.
	 */
	public static function username( $platform ) {
		$cache = get_transient( self::CACHE_KEY );
		$cache = is_array( $cache ) ? $cache : array();

		if ( isset( $cache[ $platform ] ) ) {
			return (string) $cache[ $platform ];
		}

		$name   = '';
		$client = Repleo_Bot_API_Client_Factory::get( $platform );

		if ( $client && $client->is_configured() ) {
			$info = $client->get_me();

			if ( ! is_wp_error( $info ) && ! empty( $info['result']['username'] ) ) {
				$name = (string) $info['result']['username'];
			}
		}

		$cache[ $platform ] = $name;
		set_transient( self::CACHE_KEY, $cache, self::CACHE_TTL );

		return $name;
	}

	/**
	 * Build the link that opens one product.
	 *
	 * @param string $platform   Platform slug.
	 * @param int    $product_id Product id.
	 * @return string Empty when the bot's username is unknown.
	 */
	public static function product_link( $platform, $product_id ) {
		$username = self::username( $platform );

		if ( '' === $username ) {
			return '';
		}

		$base = ( 'bale' === $platform ) ? 'https://ble.ir/' : 'https://t.me/';

		return $base . $username . '?start=p_' . absint( $product_id );
	}

	/**
	 * Add the meta box to the product editor.
	 */
	public function add_meta_box() {
		add_meta_box(
			'repleo_bot_deeplink',
			__( 'Bot link', 'repleo-bot' ),
			array( $this, 'render_meta_box' ),
			'product',
			'side',
			'default'
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post $post Product post.
	 */
	public function render_meta_box( $post ) {
		$found = false;

		foreach ( array( 'bale', 'telegram' ) as $platform ) {
			$link = self::product_link( $platform, $post->ID );

			if ( '' === $link ) {
				continue;
			}

			$found = true;

			printf(
				'<p style="margin:0 0 4px"><strong>%s</strong></p>',
				esc_html( 'bale' === $platform ? __( 'Bale', 'repleo-bot' ) : __( 'Telegram', 'repleo-bot' ) )
			);

			printf(
				'<input type="text" readonly onfocus="this.select()" value="%s" style="width:100%%;direction:ltr;font-family:monospace;font-size:11px;margin-bottom:12px" />',
				esc_attr( $link )
			);
		}

		if ( ! $found ) {
			echo '<p class="description">' . esc_html__( 'Add a bot token and register the webhook, then this link appears here.', 'repleo-bot' ) . '</p>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'Put this link under the product in your channel. One tap starts the bot and opens this product, ready to add to the cart.', 'repleo-bot' ) . '</p>';
	}

	/**
	 * Add the products-list column.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns['repleo_bot_link'] = __( 'Bot link', 'repleo-bot' );

		return $columns;
	}

	/**
	 * Render the products-list column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product id.
	 */
	public function render_column( $column, $post_id ) {
		if ( 'repleo_bot_link' !== $column ) {
			return;
		}

		// Bale first: it is the channel most of these posts live in.
		foreach ( array( 'bale', 'telegram' ) as $platform ) {
			$link = self::product_link( $platform, $post_id );

			if ( '' !== $link ) {
				printf(
					'<input type="text" readonly onfocus="this.select()" value="%s" style="width:100%%;direction:ltr;font-size:11px" />',
					esc_attr( $link )
				);

				return;
			}
		}

		echo '&mdash;';
	}
}
