<?php
/**
 * Keyword intent classifier used when the AI service is off or unreachable.
 *
 * It is deliberately simple: normalise the text, score it against a small
 * keyword table per intent, and treat whatever is left over as the product
 * the customer is asking about.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_AI_Local_Nlp {

	/**
	 * Classify a message.
	 *
	 * @param string $text Customer message.
	 * @return array{intent:string,entity:string}
	 */
	public function analyse( $text ) {
		$normalised = $this->normalise( $text );
		$words      = preg_split( '/\s+/u', $normalised, -1, PREG_SPLIT_NO_EMPTY );

		if ( empty( $words ) ) {
			return array(
				'intent' => 'search_product',
				'entity' => '',
			);
		}

		$keywords = $this->keywords();
		$scores   = array_fill_keys( array_keys( $keywords ), 0 );

		$scores['search_product'] = 0;
		$entities                 = array();
		$stop_words               = $this->stop_words();

		foreach ( $words as $word ) {
			$matched = false;

			foreach ( $keywords as $intent => $list ) {
				if ( in_array( $word, $list, true ) ) {
					$scores[ $intent ] += 2;
					$matched            = true;
				}
			}

			if ( $matched ) {
				continue;
			}

			if ( in_array( $word, $stop_words, true ) || mb_strlen( $word ) < 2 ) {
				continue;
			}

			$entities[]               = $word;
			$scores['search_product'] += 1;
		}

		$intent = 'search_product';
		$best   = 0;

		foreach ( $scores as $candidate => $score ) {
			if ( $score > $best ) {
				$best   = $score;
				$intent = $candidate;
			}
		}

		// An explicit image request still needs a product name to work with.
		if ( 'image_search' === $intent && empty( $entities ) ) {
			$intent = 'image_search';
		}

		return array(
			'intent' => $intent,
			'entity' => implode( ' ', $entities ),
		);
	}

	/**
	 * Normalise Arabic/Persian character variants and strip punctuation.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function normalise( $text ) {
		$text = mb_strtolower( (string) $text );

		$replacements = array(
			'ي' => 'ی',
			'ك' => 'ک',
			'ة' => 'ه',
			'أ' => 'ا',
			'إ' => 'ا',
			'آ' => 'ا',
			'ؤ' => 'و',
			'ئ' => 'ی',
			'‌' => ' ',
		);

		$text = strtr( $text, $replacements );
		$text = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text );

		return trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
	}

	/**
	 * Intent keyword table.
	 *
	 * @return array<string,string[]>
	 */
	private function keywords() {
		$table = array(
			'view_cart'    => array( 'سبد', 'سبدم', 'خریدام', 'خریدم', 'کارت', 'cart', 'basket', 'سله', 'سلة', 'التسوق' ),
			'checkout'     => array( 'تسویه', 'پرداخت', 'فاکتور', 'حساب', 'checkout', 'pay', 'payment', 'invoice', 'الدفع', 'فاتورة' ),
			'support'      => array( 'پشتیبانی', 'کمک', 'مشکل', 'خراب', 'تماس', 'ادمین', 'انسان', 'support', 'help', 'admin', 'human', 'agent', 'دعم', 'مساعدة', 'مشكلة' ),
			'image_search' => array( 'عکس', 'تصویر', 'تصاویر', 'رنگبندی', 'رنگ', 'رنگها', 'ببینم', 'عکسشو', 'photo', 'photos', 'image', 'images', 'picture', 'colour', 'color', 'صورة', 'صور', 'لون', 'الوان' ),
			'browse_categories' => array( 'دسته', 'دسته‌بندی', 'دستهبندی', 'دسته‌بندیها', 'محصولات', 'محصولا', 'کاتالوگ', 'منو', 'دارید', 'داری', 'دارین', 'موجوده', 'موجودی', 'لیست', 'اجناس', 'کالاها', 'categories', 'category', 'catalog', 'products', 'menu', 'التصنيفات', 'تصنيفات', 'منتجات', 'قائمة' ),
			'how_to_buy'   => array( 'چجوری', 'چطور', 'نحوه', 'روند', 'راهنما', 'how', 'guide', 'كيف', 'طريقة' ),
		);

		/**
		 * Filter the local intent keyword table.
		 *
		 * @param array $table Intent => keywords.
		 */
		return apply_filters( 'repleo_bot_local_nlp_keywords', $table );
	}

	/**
	 * Words that never help identify a product.
	 *
	 * @return string[]
	 */
	private function stop_words() {
		$words = array(
			'میخوام', 'میخواستم', 'خواستم', 'چنده', 'قیمت', 'دنبال', 'هستم',
			'برای', 'از', 'یه', 'یک', 'چی', 'کنم', 'بدم', 'لطفا', 'سلام', 'ممنون', 'بگو',
			'هست', 'میشه', 'اون', 'این', 'رو', 'را', 'به', 'با', 'در', 'که', 'و', 'تا',
			'want', 'price', 'do', 'you', 'have', 'looking', 'for', 'a', 'an', 'the',
			'what', 'is', 'how', 'much', 'please', 'show', 'me', 'i', 'my', 'can',
			'اريد', 'بكم', 'سعر', 'هل', 'يوجد', 'عندكم', 'ابحث', 'عن', 'ما', 'كم', 'من', 'فضلك',
		);

		/**
		 * Filter the stop-word list used by the local classifier.
		 *
		 * @param string[] $words Stop words.
		 */
		return apply_filters( 'repleo_bot_local_nlp_stop_words', $words );
	}
}
