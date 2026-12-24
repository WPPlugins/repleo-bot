<?php
/**
 * Product and order-line names that always say which variation it is.
 *
 * WooCommerce only puts a variation's attributes into its name when every
 * value is a single word and there are at most two of them. «256 گیگابایت /
 * آبی» therefore comes back as just the parent name, and a cart or an owner
 * alert could not tell the customer's colour or size apart. These helpers
 * add whatever the name leaves out.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Support_Product_Name {

	/**
	 * Name of a product, with the variation's attributes when the name
	 * does not already carry them.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	public static function product( $product ) {
		$name = wp_strip_all_tags( (string) $product->get_name() );

		if ( ! $product->is_type( 'variation' ) || ! function_exists( 'wc_get_formatted_variation' ) ) {
			return $name;
		}

		$extra = trim( wp_strip_all_tags( (string) wc_get_formatted_variation( $product, true, false, true ) ) );

		return '' === $extra ? $name : $name . ' — ' . $extra;
	}

	/**
	 * Name of an order line, with its variation attributes when missing.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return string
	 */
	public static function item( $item ) {
		$name = wp_strip_all_tags( (string) $item->get_name() );

		if ( ! is_callable( array( $item, 'get_variation_id' ) ) || ! $item->get_variation_id() || ! is_callable( array( $item, 'get_formatted_meta_data' ) ) ) {
			return $name;
		}

		$values = array();

		foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
			$value = trim( wp_strip_all_tags( (string) $meta->display_value ) );

			if ( '' !== $value && false === mb_strpos( $name, $value ) ) {
				$values[] = $value;
			}
		}

		return empty( $values ) ? $name : $name . ' — ' . implode( ', ', $values );
	}
}
