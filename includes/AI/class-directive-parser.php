<?php
/**
 * Extracts action directives from an AI reply.
 *
 * The AI is instructed to embed machine-readable markers in its prose, e.g.
 *
 *   "بله، این مدل موجود است. [SEARCH: ساعت مچی چرمی]"
 *
 * This parser pulls those markers out, returning the clean prose plus a list
 * of actions for the conversation handler to run.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_AI_Directive_Parser {

	/**
	 * Directives that carry an argument.
	 *
	 * @var array<string,string>
	 */
	private static $with_argument = array(
		'SEARCH'       => 'search',
		'IMAGE_SEARCH' => 'image_search',
		'ADD_TO_CART'  => 'add_to_cart',
	);

	/**
	 * Bare flag directives.
	 *
	 * @var array<string,string>
	 */
	private static $flags = array(
		'VIEW_CART'  => 'view_cart',
		'CHECKOUT'   => 'checkout',
		'HOW_TO_BUY' => 'how_to_buy',
		'CATEGORIES' => 'categories',
		'SUPPORT'    => 'support',
	);

	/**
	 * Parse an AI reply.
	 *
	 * @param string $reply Raw reply text.
	 * @return array{text:string,actions:array<int,array{type:string,value:string}>}
	 */
	public static function parse( $reply ) {
		$reply   = (string) $reply;
		$actions = array();

		foreach ( self::$with_argument as $marker => $type ) {
			$pattern = '/\[\s*' . preg_quote( $marker, '/' ) . '\s*:\s*(.+?)\s*\]/iu';

			if ( preg_match_all( $pattern, $reply, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$value = trim( $match[1] );

					if ( '' === $value ) {
						continue;
					}

					$actions[] = array(
						'type'  => $type,
						'value' => $value,
					);
				}

				$reply = preg_replace( $pattern, '', $reply );
			}
		}

		foreach ( self::$flags as $marker => $type ) {
			$pattern = '/\[\s*' . preg_quote( $marker, '/' ) . '\s*\]/iu';

			if ( preg_match( $pattern, $reply ) ) {
				$actions[] = array(
					'type'  => $type,
					'value' => '',
				);

				$reply = preg_replace( $pattern, '', $reply );
			}
		}

		$reply = preg_replace( "/\n{3,}/", "\n\n", (string) $reply );
		$reply = trim( $reply );

		return array(
			'text'    => $reply,
			'actions' => $actions,
		);
	}

	/**
	 * Pull bare URLs out of a message so they can become inline buttons.
	 *
	 * Bale and Telegram both render naked links poorly inside captions; a
	 * button is friendlier and keeps the caption short.
	 *
	 * @param string $text Message text.
	 * @return string[] Unique URLs.
	 */
	public static function extract_urls( $text ) {
		if ( ! preg_match_all( '#https?://[^\s<>"\']+#i', (string) $text, $matches ) ) {
			return array();
		}

		$urls = array_map(
			static function ( $url ) {
				return rtrim( $url, '.,;:!؟)' );
			},
			$matches[0]
		);

		return array_values( array_unique( array_filter( $urls, 'wp_http_validate_url' ) ) );
	}
}
