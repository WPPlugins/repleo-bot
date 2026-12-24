<?php
/**
 * Turns WooCommerce products into chat messages.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Product_Presenter {

	/**
	 * Messenger client.
	 *
	 * @var Repleo_Bot_API_Abstract_Client
	 */
	private $client;

	/**
	 * Keyboard builder.
	 *
	 * @var Repleo_Bot_Bot_Keyboard_Factory
	 */
	private $keyboard;

	/**
	 * Language code.
	 *
	 * @var string
	 */
	private $lang;

	/**
	 * Constructor.
	 *
	 * @param Repleo_Bot_API_Abstract_Client  $client   Messenger client.
	 * @param Repleo_Bot_Bot_Keyboard_Factory $keyboard Keyboard builder.
	 * @param string                   $lang     Language code.
	 */
	public function __construct( $client, $keyboard, $lang ) {
		$this->client   = $client;
		$this->keyboard = $keyboard;
		$this->lang     = $lang;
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
	 * Format a price for chat display.
	 *
	 * @param float|string $amount Raw amount.
	 * @return string
	 */
	public function format_price( $amount ) {
		$amount = (float) $amount;
		$text   = function_exists( 'wc_price' )
			? wp_strip_all_tags( html_entity_decode( wc_price( $amount ), ENT_QUOTES, 'UTF-8' ) )
			: number_format_i18n( $amount );

		$suffix = trim( (string) Repleo_Bot_Support_Options::get( 'currency_suffix' ) );

		if ( '' !== $suffix ) {
			$text = number_format_i18n( $amount ) . ' ' . $suffix;
		}

		return $text;
	}

	/**
	 * Send a product card.
	 *
	 * @param int|string $chat_id Chat id.
	 * @param WC_Product $product Product.
	 */
	public function send_card( $chat_id, $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$this->send_variable_card( $chat_id, $product );

			return;
		}

		$caption = $this->t(
			'product_summary',
			$product->get_name(),
			$this->format_price( $product->get_price() )
		);

		if ( ! $product->is_in_stock() ) {
			$caption .= "\n\n" . $this->t( 'out_of_stock' );
		}

		$has_extra = ! empty( $product->get_gallery_image_ids() );
		$markup    = $this->keyboard->simple_product( $product, $has_extra );
		$image     = $this->main_image_url( $product );

		if ( $image ) {
			$this->client->send_photo( $chat_id, $image, $caption, $markup );
		} else {
			$this->client->send_message( $chat_id, $caption, $markup );
		}
	}

	/**
	 * Send a variable product with one button per variation.
	 *
	 * @param int|string          $chat_id Chat id.
	 * @param WC_Product_Variable $product Product.
	 */
	private function send_variable_card( $chat_id, $product ) {
		$rows      = array();
		$main      = $this->main_image_url( $product );
		$has_extra = ! empty( $product->get_gallery_image_ids() );

		foreach ( $product->get_available_variations() as $variation ) {
			$label = $this->variation_label( $variation );
			$price = $this->format_price( $variation['display_price'] );

			// A variation photo that differs from the card's main image is
			// worth a "more images" button too.
			if ( ! $has_extra && ! empty( $variation['image']['url'] ) && $variation['image']['url'] !== $main ) {
				$has_extra = true;
			}

			$rows[] = array(
				'id'    => (int) $variation['variation_id'],
				'label' => sprintf( '%s — %s', $label, $price ),
			);
		}

		$caption = $this->t( 'choose_variation', $product->get_name() );

		if ( empty( $rows ) ) {
			$caption = $this->t( 'out_of_stock' );
			$markup  = null;
		} else {
			$markup = $this->keyboard->variations( $product, $rows, $has_extra );
		}

		$image = $this->main_image_url( $product );

		if ( $image ) {
			$this->client->send_photo( $chat_id, $image, $caption, $markup );
		} else {
			$this->client->send_message( $chat_id, $caption, $markup );
		}
	}

	/**
	 * Send gallery or variation images for a product.
	 *
	 * @param int|string $chat_id    Chat id.
	 * @param int        $product_id Product id.
	 */
	public function send_gallery( $chat_id, $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return;
		}

		// حداکثر ۵ عکسِ دیگر — عکس اصلی که روی خود کارت بوده دوباره
		// فرستاده نمی‌شود.
		$limit = (int) Repleo_Bot_Support_Options::get( 'gallery_limit', 6 );
		$limit = max( 1, min( 5, $limit ) );

		$this->client->send_message( $chat_id, $this->t( 'fetching_more' ) );

		$sent = 0;
		$seen = array();
		$main = $this->main_image_url( $product );

		if ( $main ) {
			$seen[] = $main;
		}

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $variation ) {
				if ( $sent >= $limit ) {
					break;
				}

				$url = empty( $variation['image']['url'] ) ? '' : $variation['image']['url'];

				if ( ! $url || in_array( $url, $seen, true ) ) {
					continue;
				}

				$seen[]  = $url;
				$caption = $this->t( 'variant_label', $this->variation_label( $variation ) )
					. "\n" . $this->t( 'price_label', $this->format_price( $variation['display_price'] ) );

				$markup = $this->keyboard->markup(
					array(
						array( $this->keyboard->button( $this->t( 'btn_add_to_cart' ), 'a:' . (int) $variation['variation_id'] ) ),
					)
				);

				$this->client->send_photo( $chat_id, $url, $caption, $markup );
				$sent++;
			}
		}

		// Gallery images run for every product type: variable products often
		// keep extra photos in the gallery too, and a variable product whose
		// variations all share one photo would otherwise answer with nothing.
		foreach ( $product->get_gallery_image_ids() as $attachment_id ) {
			if ( $sent >= $limit ) {
				break;
			}

			$url = wp_get_attachment_url( $attachment_id );

			if ( ! $url || in_array( $url, $seen, true ) ) {
				continue;
			}

			$seen[]  = $url;
			$caption = $this->t( 'gallery_image', $product->get_name() );

			// The parent id of a variable product cannot be added to the
			// cart directly; its variation photos above already carry the
			// add buttons.
			$markup = $product->is_type( 'variable' )
				? null
				: $this->keyboard->markup(
					array(
						array( $this->keyboard->button( $this->t( 'btn_add_to_cart' ), 'a:' . $product->get_id() ) ),
					)
				);

			$this->client->send_photo( $chat_id, $url, $caption, $markup );
			$sent++;
		}

		if ( 0 === $sent ) {
			$this->client->send_message( $chat_id, $this->t( 'no_more_images' ) );
		}
	}

	/**
	 * Human readable label for a variation's attributes.
	 *
	 * @param array $variation Variation array from WooCommerce.
	 * @return string
	 */
	public function variation_label( array $variation ) {
		$names = array();

		foreach ( (array) $variation['attributes'] as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$taxonomy = str_replace( 'attribute_', '', $key );
			$term     = get_term_by( 'slug', $value, $taxonomy );

			$names[] = ( $term && ! is_wp_error( $term ) )
				? $term->name
				: urldecode( str_replace( '-', ' ', $value ) );
		}

		return empty( $names ) ? __( 'Default', 'repleo-bot' ) : implode( ' / ', $names );
	}

	/**
	 * Main image URL for a product, falling back to its parent.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function main_image_url( $product ) {
		$image_id = $product->get_image_id();

		if ( ! $image_id && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent ) {
				$image_id = $parent->get_image_id();
			}
		}

		return $image_id ? (string) wp_get_attachment_url( $image_id ) : '';
	}
}
