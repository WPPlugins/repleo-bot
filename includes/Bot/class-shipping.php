<?php
/**
 * Shipping rates for a chat order.
 *
 * A chat order has no WooCommerce session and no front-end cart, so the usual
 * `WC()->shipping()->calculate_shipping()` path is unavailable. Instead a
 * package is assembled by hand from the bot's own cart and handed to the
 * matching shipping zone, which is exactly what WooCommerce does internally
 * on the cart page.
 *
 * Two rules are deliberate:
 *
 *   • Costs are never accepted from outside. The customer picks a rate *id*;
 *     the cost is recalculated here before it reaches the order. Otherwise a
 *     forged request could set its own delivery price.
 *   • A shop with no shipping zones configured returns an empty list rather
 *     than an error, so the checkout flow simply skips the question.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Shipping {

	/**
	 * Whether this shop charges for shipping at all.
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return false;
		}

		if ( function_exists( 'wc_shipping_enabled' ) && ! wc_shipping_enabled() ) {
			return false;
		}

		return true;
	}

	/**
	 * Every rate this shop can offer for a cart.
	 *
	 * Zone matching is deliberately not trusted on its own. WooCommerce
	 * matches a zone on country, state and postcode — none of which a chat
	 * ever asks for. On a shop whose "Tehran" zone is set to cover everywhere,
	 * a customer in Baneh silently matched Tehran and was charged for a
	 * courier that does not serve them.
	 *
	 * So the matching zone is offered first, and then every other zone, and
	 * the customer picks. A human who knows their own city chooses better
	 * than a zone rule that was never given their province.
	 *
	 * @param array $lines   Cart lines: product id => quantity.
	 * @param array $profile Delivery details.
	 * @return array Rate id => array{rate: WC_Shipping_Rate, zone: string}
	 */
	public static function rates( array $lines, array $profile ) {
		if ( ! self::is_available() || empty( $lines ) ) {
			return array();
		}

		// ⚠️ Everything below runs third-party code: zone methods and the
		// woocommerce_package_rates filter both belong to whatever shipping
		// plugins the shop has installed. One of them throwing must not stop
		// a checkout — the customer would confirm their address and then get
		// nothing at all, with no payment link and no error.
		//
		// Delivery options are worth having, but they are not worth losing
		// the order over: on failure the checkout carries on without them.
		try {
			// ⚠️ Most shipping plugins read WC()->cart or WC()->session while
			// working out a price. Neither exists in a webhook or REST
			// request, so those plugins either return nothing or throw — and
			// the shop looks like it has no delivery methods at all.
			//
			// wc_load_cart() is WooCommerce's own way of making them available
			// outside a normal page load. It is exactly what the Store API
			// does before it calculates shipping.
			if ( function_exists( 'wc_load_cart' ) && ( ! isset( WC()->cart ) || null === WC()->cart ) ) {
				wc_load_cart();
			}

			return self::collect( $lines, $profile );
		} catch ( Throwable $e ) {
			Repleo_Bot_Support_Logger::warning( '[shipping] Rates could not be collected: ' . $e->getMessage() );

			return array();
		}
	}

	/**
	 * Do the actual gathering.
	 *
	 * @param array $lines   Cart lines.
	 * @param array $profile Delivery details.
	 * @return array Rate id => array{rate: WC_Shipping_Rate, zone: string}
	 */
	private static function collect( array $lines, array $profile ) {

		$package = self::build_package( $lines, $profile );

		if ( empty( $package['contents'] ) ) {
			return array();
		}

		$zones   = array();
		$matched = WC_Shipping_Zones::get_zone_matching_package( $package );

		// The matching zone goes first so the most likely choice is the one
		// the customer sees first — the chat can only show three buttons.
		if ( $matched ) {
			$zones[ (int) $matched->get_id() ] = $matched;
		}

		foreach ( (array) WC_Shipping_Zones::get_zones() as $data ) {
			$id = isset( $data['zone_id'] ) ? (int) $data['zone_id'] : 0;

			if ( isset( $zones[ $id ] ) ) {
				continue;
			}

			$zone = WC_Shipping_Zones::get_zone( $id );

			if ( $zone ) {
				$zones[ $id ] = $zone;
			}
		}

		// Zone 0 is "Rest of the world" and never appears in get_zones().
		if ( ! isset( $zones[0] ) ) {
			$rest = WC_Shipping_Zones::get_zone( 0 );

			if ( $rest ) {
				$zones[0] = $rest;
			}
		}

		$rates = array();

		foreach ( $zones as $zone ) {
			// Rates a zone produces on its own, then the same list passed
			// through the filter WooCommerce itself applies on the cart page.
			//
			// ⚠️ Without that filter most third-party shipping plugins are
			// invisible here. Plenty of them — the Iranian courier and post
			// plugins especially — never register a zone method at all; they
			// hook woocommerce_package_rates and inject their rates there. A
			// shop using one of those would be asked nothing about delivery,
			// which is exactly what happened.
			$zone_rates = array();

			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( ! is_object( $method ) || ! method_exists( $method, 'get_rates_for_package' ) ) {
					continue;
				}

				// supports('shipping-zones') is deliberately not required.
				// Some methods answer false and still return usable rates,
				// and excluding them lost real delivery options.
				foreach ( (array) $method->get_rates_for_package( $package ) as $id => $rate ) {
					$zone_rates[ $id ] = $rate;
				}
			}

			/** This filter is WooCommerce's own; third-party plugins live on it. */
			$zone_rates = (array) apply_filters( 'woocommerce_package_rates', $zone_rates, $package ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied exactly as WooCommerce does so shipping plugins can adjust the rates.

			foreach ( $zone_rates as $id => $rate ) {
				if ( isset( $rates[ $id ] ) ) {
					continue;
				}

				// A filter can put anything in this array. Anything that
				// cannot report a cost and a label is not a rate.
				if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_cost' ) || ! method_exists( $rate, 'get_label' ) ) {
					continue;
				}

				$rates[ $id ] = array(
					'rate' => $rate,
					'zone' => (string) $zone->get_zone_name(),
				);
			}
		}

		// One line per attempt, so an empty result can be explained without
		// guessing: it says which zones were seen, how many methods each one
		// offered, and what the destination looked like.
		Repleo_Bot_Support_Logger::debug(
			sprintf(
				'[shipping] %d zone(s), %d rate(s) for city "%s" (state "%s", country "%s")',
				count( $zones ),
				count( $rates ),
				isset( $profile['city'] ) ? $profile['city'] : '',
				isset( $package['destination']['state'] ) ? $package['destination']['state'] : '',
				isset( $package['destination']['country'] ) ? $package['destination']['country'] : ''
			)
		);

		/**
		 * Filter the shipping rates offered inside a chat.
		 *
		 * @param array $rates   Rate id => array{rate, zone}.
		 * @param array $lines   Cart lines.
		 * @param array $profile Delivery details.
		 */
		return apply_filters( 'repleo_bot_shipping_rates', $rates, $lines, $profile );
	}

	/**
	 * Re-find one rate by its id, so its cost can be trusted.
	 *
	 * @param array  $lines   Cart lines.
	 * @param array  $profile Delivery details.
	 * @param string $rate_id Rate id, e.g. "flat_rate:3".
	 * @return WC_Shipping_Rate|null
	 */
	public static function find_rate( array $lines, array $profile, $rate_id ) {
		$rates = self::rates( $lines, $profile );

		return isset( $rates[ $rate_id ]['rate'] ) ? $rates[ $rate_id ]['rate'] : null;
	}

	/**
	 * Work out a province code from the city the customer typed.
	 *
	 * WooCommerce matches shipping zones on the state code, and a chat only
	 * ever learns a city name. Rather than guess, the city is compared to the
	 * state names WooCommerce itself knows for the shop's country — so this
	 * works for any country without a hard-coded list.
	 *
	 * An empty return means "unknown", which is safer than a wrong province:
	 * a zone that matches nothing still leaves the other zones on offer.
	 *
	 * @param string $city    City as the customer wrote it.
	 * @param string $country Country code.
	 * @return string State code, or an empty string.
	 */
	private static function resolve_state( $city, $country ) {
		$city = trim( (string) $city );

		if ( '' === $city || '' === $country || ! function_exists( 'WC' ) ) {
			return '';
		}

		$countries = WC()->countries;

		if ( ! $countries || ! method_exists( $countries, 'get_states' ) ) {
			return '';
		}

		$states = $countries->get_states( $country );

		if ( empty( $states ) || ! is_array( $states ) ) {
			return '';
		}

		$needle = self::fold( $city );

		foreach ( $states as $code => $name ) {
			$folded = self::fold( $name );

			if ( '' === $folded ) {
				continue;
			}

			// A capital usually shares its name with its province, which is
			// what makes this work at all for a city-only address.
			if ( $folded === $needle || false !== mb_strpos( $needle, $folded ) || false !== mb_strpos( $folded, $needle ) ) {
				return (string) $code;
			}
		}

		return '';
	}

	/**
	 * Normalise a place name for comparison.
	 *
	 * Arabic and Persian letter forms differ across keyboards, and a stray
	 * zero-width joiner is invisible but breaks a match.
	 *
	 * @param string $text Raw name.
	 * @return string
	 */
	private static function fold( $text ) {
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return '';
		}

		$from = array( 'ي', 'ك', 'ة', 'أ', 'إ', 'آ', "\xE2\x80\x8C", ' ' );
		$to   = array( 'ی', 'ک', 'ه', 'ا', 'ا', 'ا', '', '' );

		return mb_strtolower( str_replace( $from, $to, $text ), 'UTF-8' );
	}

	/**
	 * Assemble the package WooCommerce expects.
	 *
	 * @param array $lines   Cart lines.
	 * @param array $profile Delivery details.
	 * @return array
	 */
	private static function build_package( array $lines, array $profile ) {
		$contents = array();
		$subtotal = 0.0;

		foreach ( $lines as $product_id => $quantity ) {
			$product = wc_get_product( $product_id );

			if ( ! $product || ! $product->needs_shipping() ) {
				continue;
			}

			$quantity = max( 1, (int) $quantity );
			$price    = (float) $product->get_price();
			$line     = $price * $quantity;
			$subtotal += $line;

			$contents[ (string) $product_id ] = array(
				'key'               => (string) $product_id,
				'product_id'        => $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(),
				'variation_id'      => $product->get_parent_id() ? $product->get_id() : 0,
				'variation'         => array(),
				'quantity'          => $quantity,
				'data'              => $product,
				'line_total'        => $line,
				'line_subtotal'     => $line,
				'line_tax'          => 0,
				'line_subtotal_tax' => 0,
			);
		}

		// Destination falls back to the shop's own base, so a shop that only
		// ships domestically still matches its zone when the customer has not
		// given a country — which is always, since the chat never asks for one.
		$base = function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array( 'country' => '', 'state' => '' );

		// ⚠️ The destination used to be the shop's own base address, so every
		// customer looked like they lived at the shop. A zone built from a
		// list of provinces then matched the wrong one — or none — and a
		// courier that only serves certain provinces returned no rate.
		//
		// The chat never asks for a province, so it is resolved from the city
		// the customer did give. When that fails the field is left empty,
		// which WooCommerce treats as "unknown" rather than "somewhere else".
		$city  = isset( $profile['city'] ) ? trim( (string) $profile['city'] ) : '';
		$state = self::resolve_state( $city, isset( $base['country'] ) ? $base['country'] : '' );

		$country = array(
			'country' => isset( $base['country'] ) ? $base['country'] : '',
			'state'   => $state,
		);

		return array(
			'contents'        => $contents,
			'contents_cost'   => $subtotal,
			'applied_coupons' => array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => array(
				'country'   => isset( $country['country'] ) ? $country['country'] : '',
				'state'     => isset( $country['state'] ) ? $country['state'] : '',
				'postcode'  => isset( $profile['postcode'] ) ? (string) $profile['postcode'] : '',
				'city'      => isset( $profile['city'] ) ? (string) $profile['city'] : '',
				'address'   => isset( $profile['address'] ) ? (string) $profile['address'] : '',
				'address_1' => isset( $profile['address'] ) ? (string) $profile['address'] : '',
				'address_2' => '',
			),
			'cart_subtotal'   => $subtotal,
		);
	}
}
