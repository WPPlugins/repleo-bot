<?php
/**
 * Builds inline keyboards.
 *
 * Callback payloads are kept under the 64-byte limit both platforms enforce,
 * using short verbs: a=add, q=quantity, r=remove, m=more images, v=view cart,
 * c=checkout, x=clear.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Keyboard_Factory {

	/**
	 * Current language.
	 *
	 * @var string
	 */
	private $lang;

	/**
	 * Constructor.
	 *
	 * @param string $lang Language code.
	 */
	public function __construct( $lang = 'fa' ) {
		$this->lang = $lang;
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
	 * Wrap rows into the platform markup shape.
	 *
	 * @param array $rows Rows of buttons.
	 * @return array|null
	 */
	public function markup( array $rows ) {
		$rows = array_values( array_filter( $rows ) );

		if ( empty( $rows ) ) {
			return null;
		}

		return array( 'inline_keyboard' => $rows );
	}

	/**
	 * A single callback button.
	 *
	 * @param string $text Label.
	 * @param string $data Callback payload.
	 * @return array
	 */
	public function button( $text, $data ) {
		return array(
			'text'          => $text,
			'callback_data' => mb_substr( $data, 0, 60 ),
		);
	}

	/**
	 * A single URL button.
	 *
	 * @param string $text Label.
	 * @param string $url  Destination.
	 * @return array
	 */
	public function link( $text, $url ) {
		return array(
			'text' => $text,
			'url'  => $url,
		);
	}

	/**
	 * Keyboard for a simple (non-variable) product.
	 *
	 * @param WC_Product $product   Product.
	 * @param bool       $has_extra Whether more images exist.
	 * @return array|null
	 */
	public function simple_product( $product, $has_extra = false ) {
		$rows = array();
		$id   = $product->get_id();

		if ( $product->is_purchasable() && $product->is_in_stock() ) {
			$rows[] = array( $this->button( $this->t( 'btn_add_to_cart' ), 'a:' . $id ) );
		}

		if ( $has_extra ) {
			$rows[] = array( $this->button( $this->t( 'btn_more_images' ), 'm:' . $id ) );
		}

		$rows[] = array( $this->link( $this->t( 'btn_product_page' ), $product->get_permalink() ) );

		return $this->markup( $rows );
	}

	/**
	 * Keyboard listing the variations of a variable product.
	 *
	 * @param WC_Product_Variable $product   Product.
	 * @param array               $rows_in   Variation rows from the presenter.
	 * @param bool                $has_extra Whether more images exist.
	 * @return array|null
	 */
	public function variations( $product, array $rows_in, $has_extra = false ) {
		$rows = array();

		foreach ( $rows_in as $row ) {
			$rows[] = array( $this->button( $row['label'], 'a:' . $row['id'] ) );
		}

		if ( $has_extra ) {
			$rows[] = array( $this->button( $this->t( 'btn_more_images' ), 'm:' . $product->get_id() ) );
		}

		$rows[] = array( $this->link( $this->t( 'btn_product_page' ), $product->get_permalink() ) );

		return $this->markup( $rows );
	}

	/**
	 * "Go to cart" prompt.
	 *
	 * @return array|null
	 */
	public function view_cart() {
		return $this->markup(
			array(
				array( $this->button( $this->t( 'btn_view_cart' ), 'v' ) ),
			)
		);
	}

	/**
	 * Full cart keyboard with per-line quantity controls.
	 *
	 * @param array $lines Array of array{id:int,label:string}.
	 * @return array|null
	 */
	public function cart( array $lines ) {
		$rows = array();

		foreach ( $lines as $line ) {
			$rows[] = array(
				$this->button( $this->t( 'btn_decrease' ), 'q:' . $line['id'] . ':-1' ),
				$this->button( $line['label'], 'noop' ),
				$this->button( $this->t( 'btn_increase' ), 'q:' . $line['id'] . ':1' ),
			);
		}

		$rows[] = array( $this->button( $this->t( 'btn_checkout' ), 'c' ) );
		$rows[] = array( $this->button( $this->t( 'btn_clear_cart' ), 'x' ) );

		return $this->markup( $rows );
	}

	/**
	 * Payment button.
	 *
	 * @param string $url Checkout payment URL.
	 * @return array|null
	 */
	public function pay( $url ) {
		return $this->markup(
			array(
				array( $this->link( $this->t( 'btn_pay_online' ), $url ) ),
			)
		);
	}


	/**
	 * Persistent reply keyboard shown under the input box.
	 *
	 * @return array
	 */
	public function main_menu() {
		return array(
			'keyboard'          => array(
				array(
					array( 'text' => $this->t( 'menu_categories' ) ),
					array( 'text' => $this->t( 'menu_cart' ) ),
				),
				array(
					array( 'text' => $this->t( 'menu_orders' ) ),
					array( 'text' => $this->t( 'menu_support' ) ),
				),
				array(
					array( 'text' => $this->t( 'menu_help' ) ),
					array( 'text' => $this->t( 'menu_close' ) ),
				),
			),
			'resize_keyboard'   => true,
			// Not persistent: the customer decides when the menu is on screen.
			'is_persistent'     => false,
			'one_time_keyboard' => false,
		);
	}

	/**
	 * Markup that dismisses the reply keyboard.
	 *
	 * @return array
	 */
	public function remove_menu() {
		return array( 'remove_keyboard' => true );
	}

	/**
	 * Inline keyboard of product categories, two per row.
	 *
	 * @param array $terms Array of array{id:int,label:string}.
	 * @return array|null
	 */
	public function categories( array $terms ) {
		$rows = array();
		$row  = array();

		foreach ( $terms as $term ) {
			$row[] = $this->button( $term['label'], 'g:' . $term['id'] );

			if ( 2 === count( $row ) ) {
				$rows[] = $row;
				$row    = array();
			}
		}

		if ( ! empty( $row ) ) {
			$rows[] = $row;
		}

		return $this->markup( $rows );
	}

	/**
	 * Brands available inside a category, two per row, with an escape hatch
	 * for customers who do not care about the brand.
	 *
	 * @param int   $term_id product_cat term id.
	 * @param array $brands  Array of array{id:int,name:string,count:int}.
	 * @return array|null
	 */
	public function brands( $term_id, array $brands ) {
		$rows = array();
		$row  = array();

		foreach ( $brands as $brand ) {
			$row[] = $this->button(
				sprintf( '%s (%d)', $brand['name'], (int) $brand['count'] ),
				'b:' . (int) $term_id . ':' . (int) $brand['id']
			);

			if ( 2 === count( $row ) ) {
				$rows[] = $row;
				$row    = array();
			}
		}

		if ( ! empty( $row ) ) {
			$rows[] = $row;
		}

		$rows[] = array( $this->button( $this->t( 'btn_all_brands' ), 'ga:' . (int) $term_id ) );

		return $this->markup( $rows );
	}

	/**
	 * Pick which saved detail to change, instead of retyping all of them.
	 *
	 * @return array|null
	 */
	public function edit_fields() {
		$rows = array(
			array(
				$this->button( $this->t( 'field_name' ), 'ef:name' ),
				$this->button( $this->t( 'field_phone' ), 'ef:phone' ),
			),
		);

		if ( Repleo_Bot_Bot_Profile_Store::wants_email() ) {
			$rows[] = array( $this->button( $this->t( 'field_email' ), 'ef:email' ) );
		}

		$rows[] = array(
			$this->button( $this->t( 'field_city' ), 'ef:city' ),
			$this->button( $this->t( 'field_address' ), 'ef:address' ),
		);

		$rows[] = array(
			$this->button( $this->t( 'field_postcode' ), 'ef:postcode' ),
			$this->button( $this->t( 'btn_edit_all' ), 'ea' ),
		);

		$rows[] = array( $this->button( $this->t( 'btn_back_to_summary' ), 'bs' ) );

		return $this->markup( $rows );
	}

	/**
	 * Confirm / edit / cancel keyboard for the checkout summary.
	 *
	 * @return array|null
	 */
	public function confirm_info() {
		return $this->markup(
			array(
				array( $this->button( $this->t( 'btn_confirm_info' ), 'ok' ) ),
				array(
					$this->button( $this->t( 'btn_edit_info' ), 'ed' ),
					$this->button( $this->t( 'btn_cancel' ), 'cx' ),
				),
			)
		);
	}

	/**
	 * Turn bare URLs found in a message into buttons, merging with any
	 * markup that already exists.
	 *
	 * @param string     $text   Message text.
	 * @param array|null $markup Existing markup.
	 * @return array|null
	 */
	public function with_extracted_links( $text, $markup = null ) {
		$urls = Repleo_Bot_AI_Directive_Parser::extract_urls( $text );

		if ( empty( $urls ) ) {
			return $markup;
		}

		$rows     = isset( $markup['inline_keyboard'] ) ? $markup['inline_keyboard'] : array();
		$existing = array();

		foreach ( $rows as $row ) {
			foreach ( $row as $button ) {
				if ( isset( $button['url'] ) ) {
					$existing[] = $button['url'];
				}
			}
		}

		$index = 1;

		foreach ( $urls as $url ) {
			if ( in_array( $url, $existing, true ) ) {
				continue;
			}

			$label  = count( $urls ) > 1 ? sprintf( '%s %d', __( 'Link', 'repleo-bot' ), $index ) : __( 'Open link', 'repleo-bot' );
			$rows[] = array( $this->link( $label, $url ) );
			$index++;
		}

		return $this->markup( $rows );
	}
}
