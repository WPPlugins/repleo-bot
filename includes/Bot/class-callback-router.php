<?php
/**
 * Maps inline-button callback payloads to conversation methods.
 *
 * Payload grammar (kept short to stay under the 64-byte limit):
 *   a:<id>          add product to cart
 *   q:<id>:<delta>  change quantity by delta
 *   r:<id>          remove line
 *   m:<id>          send more images
 *   g:<term>        show products of a category
 *   gp:<term>:<page> next page of a category's products
 *   b:<term>:<brand> show one brand inside a category
 *   bp:<term>:<brand>:<page> next page of one brand
 *   ga:<term>       show a category ignoring brands
 *   ef:<field>      change one saved checkout detail
 *   ea              re-enter every checkout detail
 *   bs              back to the checkout summary
 *   ok / ed / cx    checkout confirm / edit / cancel
 *   v               view cart
 *   c               checkout
 *   x               clear cart
 *   noop            do nothing (label buttons)
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Callback_Router {

	/**
	 * Route a callback query.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $data     Callback payload.
	 */
	public function route( $platform, $chat_id, $data ) {
		$data = trim( (string) $data );

		if ( '' === $data || 'noop' === $data ) {
			return;
		}

		$parts = explode( ':', $data );
		$verb  = array_shift( $parts );

		$conversation = new Repleo_Bot_Bot_Conversation( $platform );
		$conversation->handle_callback_context( $chat_id );

		switch ( $verb ) {
			case 'a':
				$conversation->add_to_cart( $chat_id, absint( $parts[0] ?? 0 ) );
				break;

			case 'q':
				$conversation->adjust_quantity( $chat_id, absint( $parts[0] ?? 0 ), (int) ( $parts[1] ?? 0 ) );
				break;

			case 'r':
				$conversation->adjust_quantity( $chat_id, absint( $parts[0] ?? 0 ), -99 );
				break;

			case 'm':
				$conversation->send_gallery( $chat_id, absint( $parts[0] ?? 0 ) );
				break;

			case 'v':
				$conversation->show_cart( $chat_id );
				break;

			case 'c':
				$conversation->do_checkout( $chat_id );
				break;

			case 'x':
				$conversation->clear_cart( $chat_id );
				break;

			case 'g':
				$conversation->show_category_products( $chat_id, absint( $parts[0] ?? 0 ) );
				break;

			case 'b':
				$conversation->show_brand_products(
					$chat_id,
					absint( $parts[0] ?? 0 ),
					absint( $parts[1] ?? 0 )
				);
				break;

			case 'bp':
				// Next page of one brand inside one category.
				$conversation->show_brand_products(
					$chat_id,
					absint( $parts[0] ?? 0 ),
					absint( $parts[1] ?? 0 ),
					absint( $parts[2] ?? 0 )
				);
				break;

			case 'ga':
				$conversation->show_category_products( $chat_id, absint( $parts[0] ?? 0 ), true );
				break;

			case 'gp':
				// The brand step already happened on page zero, so next
				// pages go straight to products.
				$conversation->show_category_products(
					$chat_id,
					absint( $parts[0] ?? 0 ),
					true,
					absint( $parts[1] ?? 0 )
				);
				break;

			case 'ok':
				$conversation->confirm_checkout( $chat_id );
				break;

			case 'ed':
				$conversation->edit_checkout_info( $chat_id );
				break;

			case 'ef':
				$conversation->edit_single_field( $chat_id, sanitize_key( $parts[0] ?? '' ) );
				break;

			case 'ea':
				$conversation->restart_checkout_info( $chat_id );
				break;

			case 'bs':
				$conversation->show_checkout_summary( $chat_id );
				break;

			case 'sh':
				// A rate id contains a colon of its own ("flat_rate:3"), so
				// everything after the verb is joined back together.
				$conversation->choose_shipping( $chat_id, implode( ':', $parts ) );
				break;

			case 'cx':
				$conversation->cancel_checkout( $chat_id );
				break;

			default:
				Repleo_Bot_Support_Logger::debug( 'Unknown callback verb: ' . $verb );
				break;
		}
	}
}
