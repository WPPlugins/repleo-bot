<?php
/**
 * Trilingual string catalogue (fa / en / ar) for messages sent to end users.
 *
 * Admin-facing strings use the normal WordPress __() pipeline instead; this
 * catalogue exists because bot replies must follow the *customer's* language,
 * which has nothing to do with the site locale.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Core_I18n {

	const FALLBACK = 'fa';

	/**
	 * Supported language codes.
	 *
	 * @return string[]
	 */
	public static function languages() {
		return array( 'fa', 'en', 'ar' );
	}

	/**
	 * Translate a key into the requested language.
	 *
	 * @param string $key  Catalogue key.
	 * @param string $lang Language code.
	 * @param mixed  ...$args Optional sprintf arguments.
	 * @return string
	 */
	public static function t( $key, $lang = self::FALLBACK, ...$args ) {
		$catalogue = self::catalogue();

		if ( ! isset( $catalogue[ $key ] ) ) {
			return $key;
		}

		$entry = $catalogue[ $key ];
		$text  = isset( $entry[ $lang ] ) ? $entry[ $lang ] : $entry[ self::FALLBACK ];

		/**
		 * Filter a single outgoing bot string.
		 *
		 * @param string $text Resolved text.
		 * @param string $key  Catalogue key.
		 * @param string $lang Language code.
		 */
		$text = apply_filters( 'repleo_bot_bot_string', $text, $key, $lang );

		if ( ! empty( $args ) ) {
			$text = vsprintf( $text, $args );
		}

		return $text;
	}

	/**
	 * Guess the language of a message.
	 *
	 * Persian-specific letters win over Arabic ones, because Persian text
	 * shares most of the Arabic alphabet but Arabic never uses گ چ پ ژ.
	 *
	 * @param string $text Incoming message.
	 * @return string
	 */
	public static function detect( $text ) {
		$text = (string) $text;

		// Letters only Persian uses. One is proof enough.
		if ( preg_match( '/[گچپژکی]/u', $text ) ) {
			return 'fa';
		}

		/*
		 * Everything below is a judgement call, so it is scored rather than
		 * decided by the first match. آ and ي and ك used to short-circuit to
		 * Arabic here, which is wrong: آ is extremely common in Persian
		 * (آب، آماده، آدرس) and Persian keyboards on some devices emit the
		 * Arabic ي and ك. That single rule is what made the bot answer
		 * Persian customers in Arabic.
		 */
		$arabic  = preg_match_all( '/[ةىؤإئ]/u', $text );
		$arabic += 2 * preg_match_all( '/(?:^|\s)(?:ال|في|من|على|هذا|هذه|إلى|أن|هل|ما|لا)(?=\s|$)/u', $text );

		$persian  = preg_match_all( '/(?:^|\s)(?:است|هست|این|آن|که|رو|را|های|هایی|برای|چند|چقدر|دارید|دارین|میخوام|می‌خوام|سلام|ممنون|قیمت|موجود|سفارش)(?=\s|$)/u', $text );
		$persian += preg_match_all( '/‌/u', $text ); // Zero-width non-joiner: Persian, effectively never Arabic.

		if ( $arabic > $persian ) {
			return 'ar';
		}

		if ( preg_match( '/[\x{0600}-\x{06FF}]/u', $text ) ) {
			return self::FALLBACK;
		}

		if ( preg_match( '/[a-zA-Z]/', $text ) ) {
			return 'en';
		}

		return self::FALLBACK;
	}

	/**
	 * WordPress locale that matches a bot language.
	 *
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function locale_for( $lang ) {
		$map = array(
			'fa' => 'fa_IR',
			'en' => 'en_US',
			'ar' => 'ar',
		);

		return isset( $map[ $lang ] ) ? $map[ $lang ] : 'fa_IR';
	}

	/**
	 * Switch WordPress (and therefore WooCommerce) into the bot's language.
	 *
	 * Order statuses, currency formatting and invoice strings all come from
	 * WooCommerce translations, so they have to follow the reply language:
	 * an English bot must not answer with Persian order statuses.
	 *
	 * @param string $lang Language code.
	 * @return bool Whether a switch happened.
	 */
	public static function apply_wp_locale( $lang ) {
		if ( ! Repleo_Bot_Support_Options::is( 'sync_wp_locale' ) ) {
			return false;
		}

		if ( ! function_exists( 'switch_to_locale' ) ) {
			return false;
		}

		$locale = self::locale_for( $lang );

		if ( get_locale() === $locale ) {
			return false;
		}

		return switch_to_locale( $locale );
	}

	/**
	 * Undo apply_wp_locale().
	 */
	public static function restore_wp_locale() {
		if ( function_exists( 'restore_previous_locale' ) ) {
			restore_previous_locale();
		}
	}


	/**
	 * Match an incoming message against the persistent-menu button labels in
	 * every supported language. Returns the menu key or empty string.
	 *
	 * @param string $text Incoming message.
	 * @return string
	 */
	public static function match_menu( $text ) {
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return '';
		}

		$keys      = array( 'menu_categories', 'menu_cart', 'menu_orders', 'menu_support', 'menu_help', 'menu_close' );
		$catalogue = self::catalogue();

		foreach ( $keys as $key ) {
			foreach ( $catalogue[ $key ] as $label ) {
				if ( $text === $label ) {
					return $key;
				}

				// Match without the leading emoji as well.
				$plain = trim( preg_replace( '/^[^\p{L}\p{N}]+/u', '', $label ) );

				if ( '' !== $plain && $text === $plain ) {
					return $key;
				}
			}
		}

		return '';
	}

	/**
	 * Whether a message is asking for the menu to be shown again. Needed
	 * because once the reply keyboard is removed there is no button left to
	 * tap, so the customer types instead.
	 *
	 * @param string $text Incoming message.
	 * @return bool
	 */
	public static function is_menu_request( $text ) {
		$text = trim( mb_strtolower( (string) $text ) );

		if ( '' === $text ) {
			return false;
		}

		$words = array( 'menu', 'منو', 'منوی', 'منو ', 'کیبورد', 'دکمه', 'دکمه‌ها', 'القائمة', 'قائمة' );

		return in_array( $text, array_map( 'trim', $words ), true );
	}

	/**
	 * The catalogue itself.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function catalogue() {
		static $catalogue = null;

		if ( null !== $catalogue ) {
			return $catalogue;
		}

		$catalogue = array(
			'menu_close'          => array(
				'fa' => '✖️ بستن منو',
				'en' => '✖️ Close menu',
				'ar' => '✖️ إغلاق القائمة',
			),
			'menu_closed'         => array(
				'fa' => "منو بسته شد. هر وقت خواستید، دستور /menu را بفرستید یا فقط بنویسید «منو» تا دوباره باز شود.",
				'en' => "Menu closed. Send /menu or just type \"menu\" whenever you want it back.",
				'ar' => "تم إغلاق القائمة. أرسل /menu أو اكتب «القائمة» لإعادة فتحها.",
			),
			'menu_opened'         => array(
				'fa' => 'منو باز شد. برای بستن آن، دکمهٔ «✖️ بستن منو» را بزنید.',
				'en' => 'Menu opened. Tap "✖️ Close menu" to hide it again.',
				'ar' => 'تم فتح القائمة. اضغط «✖️ إغلاق القائمة» لإخفائها.',
			),
			'menu_categories'     => array(
				'fa' => '🗂 دسته‌بندی‌ها',
				'en' => '🗂 Categories',
				'ar' => '🗂 التصنيفات',
			),
			'menu_cart'           => array(
				'fa' => '🛒 سبد خرید',
				'en' => '🛒 My cart',
				'ar' => '🛒 سلة التسوق',
			),
			'menu_orders'         => array(
				'fa' => '📦 سفارش‌های من',
				'en' => '📦 My orders',
				'ar' => '📦 طلباتي',
			),
			'menu_support'        => array(
				'fa' => '☎️ تماس با پشتیبانی',
				'en' => '☎️ Contact support',
				'ar' => '☎️ الدعم الفني',
			),
			'menu_help'           => array(
				'fa' => 'ℹ️ راهنمای خرید',
				'en' => 'ℹ️ How to buy',
				'ar' => 'ℹ️ كيفية الشراء',
			),
			'categories_heading'  => array(
				'fa' => 'دسته‌بندی‌های فروشگاه — یکی را انتخاب کنید:',
				'en' => 'Store categories — pick one:',
				'ar' => 'تصنيفات المتجر — اختر واحداً:',
			),
			'no_categories'       => array(
				'fa' => 'هنوز دسته‌بندی‌ای در فروشگاه ثبت نشده است.',
				'en' => 'No categories have been created yet.',
				'ar' => 'لا توجد تصنيفات بعد.',
			),
			'category_products'   => array(
				'fa' => 'محصولات دستهٔ «%s»:',
				'en' => 'Products in "%s":',
				'ar' => 'منتجات تصنيف "%s":',
			),
			'category_empty'      => array(
				'fa' => 'فعلاً محصولی در این دسته موجود نیست.',
				'en' => 'There are no products in this category yet.',
				'ar' => 'لا توجد منتجات في هذا التصنيف بعد.',
			),
			'support_phone_line'  => array(
				'fa' => '📞 شماره تماس پشتیبانی: %s',
				'en' => '📞 Support phone: %s',
				'ar' => '📞 هاتف الدعم: %s',
			),
			'support_id_line'     => array(
				'fa' => '💬 گفتگوی مستقیم: %s',
				'en' => '💬 Direct chat: %s',
				'ar' => '💬 محادثة مباشرة: %s',
			),
			'orders_heading'      => array(
				'fa' => "سفارش‌های اخیر شما:\n",
				'en' => "Your recent orders:\n",
				'ar' => "طلباتك الأخيرة:\n",
			),
			'orders_line'         => array(
				'fa' => "\n🧾 سفارش %s\n   وضعیت: %s\n   مبلغ: %s\n   تاریخ: %s",
				'en' => "\n🧾 Order %s\n   Status: %s\n   Total: %s\n   Date: %s",
				'ar' => "\n🧾 الطلب %s\n   الحالة: %s\n   المبلغ: %s\n   التاريخ: %s",
			),
			'orders_none'         => array(
				'fa' => 'هنوز سفارشی از این گفتگو ثبت نشده است.',
				'en' => 'No orders have been placed from this chat yet.',
				'ar' => 'لم يتم تسجيل أي طلب من هذه المحادثة بعد.',
			),
			'ask_name'            => array(
				'fa' => 'برای صدور فاکتور، لطفاً نام و نام خانوادگی گیرنده را بنویسید:',
				'en' => 'To issue your invoice, please enter the recipient\'s full name:',
				'ar' => 'لإصدار الفاتورة، يرجى كتابة الاسم الكامل للمستلم:',
			),
			'ask_phone'           => array(
				'fa' => 'شماره موبایل خود را وارد کنید (مثال: 09123456789):',
				'en' => 'Enter your mobile number (e.g. 09123456789):',
				'ar' => 'أدخل رقم هاتفك المحمول (مثال: 09123456789):',
			),
			'invalid_phone'       => array(
				'fa' => 'شماره واردشده معتبر نیست. یک شماره موبایل صحیح وارد کنید:',
				'en' => 'That number does not look valid. Please enter a correct mobile number:',
				'ar' => 'الرقم غير صالح. يرجى إدخال رقم هاتف صحيح:',
			),
			'ask_email'           => array(
				'fa' => 'ایمیل شما؟ فاکتور و لینک دسترسی به همین آدرس ارسال می‌شود:',
				'en' => 'Your email address? The invoice and any access links go there:',
				'ar' => 'بريدك الإلكتروني؟ سترسل الفاتورة وروابط الوصول إليه:',
			),
			'invalid_email'       => array(
				'fa' => 'این ایمیل معتبر به نظر نمی‌رسد. لطفاً دوباره بنویسید:',
				'en' => 'That email does not look valid. Please type it again:',
				'ar' => 'البريد الإلكتروني غير صالح. يرجى كتابته مرة أخرى:',
			),
			'ask_city'            => array(
				'fa' => 'نام شهر محل تحویل را بنویسید:',
				'en' => 'Which city should we deliver to?',
				'ar' => 'ما هي مدينة التسليم؟',
			),
			'ask_address'         => array(
				'fa' => 'آدرس دقیق پستی را بنویسید (خیابان، کوچه، پلاک، واحد):',
				'en' => 'Enter the full delivery address (street, alley, number, unit):',
				'ar' => 'أدخل عنوان التسليم الكامل (الشارع، الزقاق، الرقم، الوحدة):',
			),
			'ask_postcode'        => array(
				'fa' => 'کد پستی را وارد کنید (برای رد شدن، خط تیره - بفرستید):',
				'en' => 'Enter the postal code (send a dash - to skip):',
				'ar' => 'أدخل الرمز البريدي (أرسل شرطة - للتخطي):',
			),
			'checkout_summary'    => array(
				'fa' => "لطفاً مشخصات ارسال را تأیید کنید:\n\n👤 نام: %s\n📱 موبایل: %s\n🏙 شهر: %s\n📍 آدرس: %s\n📮 کد پستی: %s",
				'en' => "Please confirm the delivery details:\n\n👤 Name: %s\n📱 Mobile: %s\n🏙 City: %s\n📍 Address: %s\n📮 Postcode: %s",
				'ar' => "يرجى تأكيد بيانات التسليم:\n\n👤 الاسم: %s\n📱 الجوال: %s\n🏙 المدينة: %s\n📍 العنوان: %s\n📮 الرمز البريدي: %s",
			),
			'summary_email'       => array(
				'fa' => "\n📧 ایمیل: %s",
				'en' => "\n📧 Email: %s",
				'ar' => "\n📧 البريد الإلكتروني: %s",
			),
			'btn_confirm_info'    => array(
				'fa' => '✅ تأیید و ادامهٔ پرداخت',
				'en' => '✅ Confirm & continue',
				'ar' => '✅ تأكيد ومتابعة',
			),
			'btn_edit_info'       => array(
				'fa' => '✏️ ویرایش مشخصات',
				'en' => '✏️ Edit details',
				'ar' => '✏️ تعديل البيانات',
			),
			'btn_cancel'          => array(
				'fa' => '❌ انصراف',
				'en' => '❌ Cancel',
				'ar' => '❌ إلغاء',
			),
			'checkout_cancelled'  => array(
				'fa' => 'فرایند پرداخت لغو شد. سبد خرید شما دست‌نخورده ماند.',
				'en' => 'Checkout was cancelled. Your cart is untouched.',
				'ar' => 'تم إلغاء عملية الدفع. سلتك كما هي.',
			),
			'greeting_default'    => array(
				'fa' => "سلام! به فروشگاه هوشمند ما خوش آمدید.\n\nکافی است نام محصولی را بنویسید تا برایتان پیدا کنم. مثلاً:\n• قیمت ساعت مچی\n• سبد خریدم\n• عکس کفش ورزشی",
				'en' => "Hello and welcome to our smart store.\n\nJust type a product name and I will find it for you. For example:\n• price of a wristwatch\n• show my cart\n• photos of running shoes",
				'ar' => "مرحباً بك في متجرنا الذكي.\n\nاكتب اسم المنتج وسأبحث عنه لك. مثلاً:\n• سعر الساعة\n• عرض سلة التسوق\n• صور الحذاء الرياضي",
			),
			'searching_for'       => array(
				'fa' => 'در حال جستجو برای «%s» …',
				'en' => 'Searching for "%s" …',
				'ar' => 'جارٍ البحث عن "%s" …',
			),
			'results_for'         => array(
				'fa' => 'نتایج یافت‌شده برای «%s»:',
				'en' => 'Results for "%s":',
				'ar' => 'نتائج البحث عن "%s":',
			),
			'product_not_found'   => array(
				'fa' => 'متأسفانه محصولی با عنوان «%s» در فروشگاه پیدا نکردم.',
				'en' => 'Sorry, I could not find "%s" in the store.',
				'ar' => 'عذراً، لم أتمكن من العثور على "%s" في المتجر.',
			),
			'search_unclear'      => array(
				'fa' => 'دقیقاً متوجه نشدم دنبال چه محصولی هستید. می‌شود دوباره بنویسید؟',
				'en' => 'I did not catch which product you are looking for. Could you rephrase?',
				'ar' => 'لم أفهم أي منتج تبحث عنه. هل يمكنك إعادة الصياغة؟',
			),
			'image_unclear'       => array(
				'fa' => 'عکس کدام محصول را می‌خواهید؟ لطفاً نام محصول را بنویسید.',
				'en' => 'Which product would you like to see? Please tell me the name.',
				'ar' => 'صور أي منتج تريد؟ من فضلك اذكر الاسم.',
			),
			'fetching_images'     => array(
				'fa' => 'در حال آماده‌سازی تصاویر «%s» …',
				'en' => 'Fetching images for "%s" …',
				'ar' => 'جارٍ جلب صور "%s" …',
			),
			'fetching_more'       => array(
				'fa' => 'در حال دریافت تصاویر بیشتر …',
				'en' => 'Fetching more images …',
				'ar' => 'جارٍ جلب المزيد من الصور …',
			),
			'images_for'          => array(
				'fa' => 'تصاویر «%s»',
				'en' => 'Images for "%s"',
				'ar' => 'صور "%s"',
			),
			'no_more_images'      => array(
				'fa' => 'تصویر دیگری برای این محصول ثبت نشده است.',
				'en' => 'No additional images are available for this product.',
				'ar' => 'لا توجد صور إضافية لهذا المنتج.',
			),
			'gallery_image'       => array(
				'fa' => 'گالری: %s',
				'en' => 'Gallery: %s',
				'ar' => 'المعرض: %s',
			),
			'price_label'         => array(
				'fa' => 'قیمت: %s',
				'en' => 'Price: %s',
				'ar' => 'السعر: %s',
			),
			'variant_label'       => array(
				'fa' => 'ویژگی: %s',
				'en' => 'Variant: %s',
				'ar' => 'الخيار: %s',
			),
			'product_summary'     => array(
				'fa' => "%s\n\nقیمت: %s",
				'en' => "%s\n\nPrice: %s",
				'ar' => "%s\n\nالسعر: %s",
			),
			'choose_variation'    => array(
				'fa' => "%s\n\nلطفاً یکی از گزینه‌های زیر را انتخاب کنید:",
				'en' => "%s\n\nPlease choose one of the options below:",
				'ar' => "%s\n\nيرجى اختيار أحد الخيارات التالية:",
			),
			'out_of_stock'        => array(
				'fa' => 'این محصول در حال حاضر موجود نیست.',
				'en' => 'This product is currently out of stock.',
				'ar' => 'هذا المنتج غير متوفر حالياً.',
			),
			'added_to_cart'       => array(
				'fa' => '«%s» به سبد خرید اضافه شد.',
				'en' => '"%s" was added to your cart.',
				'ar' => 'تمت إضافة "%s" إلى سلة التسوق.',
			),
			'followup_first'      => array(
				'fa' => '🛒 سبد خریدتان همچنان محفوظ است',
				'en' => '🛒 Your cart is still here',
				'ar' => '🛒 سلتك ما زالت محفوظة',
			),
			'followup_second'     => array(
				'fa' => '🛍 هنوز منتظر شماست',
				'en' => '🛍 Still waiting for you',
				'ar' => '🛍 ما زالت بانتظارك',
			),
			'followup_total'      => array(
				'fa' => 'جمع کل: %s',
				'en' => 'Total: %s',
				'ar' => 'الإجمالي: %s',
			),
			'followup_note'       => array(
				'fa' => 'موجودی محصولات با سبد خرید رزرو نمی‌شود. اگر سؤالی دارید همین‌جا بپرسید.',
				'en' => 'Items in a cart are not reserved from stock. If you have a question, just ask here.',
				'ar' => 'المنتجات في السلة غير محجوزة من المخزون. إذا كان لديك سؤال، اسأل هنا.',
			),
			'powered_by'          => array(
				'fa' => '⚡️ این ربات با «ربات رپلئو» ساخته شده — repleo.app',
				'en' => '⚡️ This bot runs on Repleo Bot — repleo.app',
				'ar' => '⚡️ هذا البوت يعمل بواسطة Repleo Bot — repleo.app',
			),
			'added_to_cart_multi' => array(
				'fa' => '🛒 به سبد خرید اضافه شد:',
				'en' => '🛒 Added to your cart:',
				'ar' => '🛒 تمت الإضافة إلى سلتك:',
			),
			'removed_from_cart'   => array(
				'fa' => 'محصول از سبد خرید حذف شد.',
				'en' => 'The product was removed from your cart.',
				'ar' => 'تمت إزالة المنتج من سلة التسوق.',
			),
			'choose_brand'        => array(
				'fa' => 'برند مورد نظرتان را در دسته «%s» انتخاب کنید:',
				'en' => 'Choose a brand in "%s":',
				'ar' => 'اختر العلامة التجارية في «%s»:',
			),
			'brand_products'      => array(
				'fa' => 'محصولات «%1$s» در دسته «%2$s»:',
				'en' => '"%1$s" products in "%2$s":',
				'ar' => 'منتجات «%1$s» في «%2$s»:',
			),
			'brand_empty'         => array(
				'fa' => 'در حال حاضر محصولی از این برند در این دسته موجود نیست.',
				'en' => 'There are no products from this brand in this category right now.',
				'ar' => 'لا توجد منتجات لهذه العلامة في هذه الفئة حالياً.',
			),
			'btn_all_brands'      => array(
				'fa' => '📦 همه‌ی برندها',
				'en' => '📦 All brands',
				'ar' => '📦 كل العلامات',
			),
			'choose_field'        => array(
				'fa' => 'کدام مورد را می‌خواهید تغییر دهید؟',
				'en' => 'Which detail would you like to change?',
				'ar' => 'أي بيان تريد تغييره؟',
			),
			'field_name'          => array(
				'fa' => 'نام',
				'en' => 'Name',
				'ar' => 'الاسم',
			),
			'field_phone'         => array(
				'fa' => 'موبایل',
				'en' => 'Mobile',
				'ar' => 'الجوال',
			),
			'field_email'         => array(
				'fa' => 'ایمیل',
				'en' => 'Email',
				'ar' => 'البريد',
			),
			'field_city'          => array(
				'fa' => 'شهر',
				'en' => 'City',
				'ar' => 'المدينة',
			),
			'field_address'       => array(
				'fa' => 'آدرس',
				'en' => 'Address',
				'ar' => 'العنوان',
			),
			'field_postcode'      => array(
				'fa' => 'کد پستی',
				'en' => 'Postcode',
				'ar' => 'الرمز البريدي',
			),
			'btn_edit_all'        => array(
				'fa' => 'همه از نو',
				'en' => 'Start over',
				'ar' => 'من البداية',
			),
			'btn_back_to_summary' => array(
				'fa' => '↩️ بازگشت',
				'en' => '↩️ Back',
				'ar' => '↩️ رجوع',
			),
			'saved_address_intro' => array(
				'fa' => 'مشخصات قبلی شما ثبت است. اگر درست است تأیید کنید، وگرنه ویرایشش کنید.',
				'en' => 'We still have your details on file. Confirm them, or edit whatever changed.',
				'ar' => 'بياناتك السابقة محفوظة. أكّدها أو عدّل ما تغيّر.',
			),
			'admin_order_heading' => array(
				'fa' => '🛒 سفارش تازه — شمارهٔ %s',
				'en' => '🛒 New order — #%s',
				'ar' => '🛒 طلب جديد — رقم %s',
			),
			'admin_order_item'    => array(
				'fa' => '• %1$s — %2$d عدد — %3$s',
				'en' => '• %1$s — %2$d × — %3$s',
				'ar' => '• %1$s — %2$d قطعة — %3$s',
			),
			'admin_order_total'   => array(
				'fa' => '💰 جمع کل: %s',
				'en' => '💰 Total: %s',
				'ar' => '💰 الإجمالي: %s',
			),
			'admin_order_status'  => array(
				'fa' => '📌 وضعیت: %s',
				'en' => '📌 Status: %s',
				'ar' => '📌 الحالة: %s',
			),
			'admin_order_source'  => array(
				'fa' => '📥 از طریق: %s',
				'en' => '📥 Placed via: %s',
				'ar' => '📥 عبر: %s',
			),
			'admin_order_customer' => array(
				'fa' => '👤 %1$s — %2$s',
				'en' => '👤 %1$s — %2$s',
				'ar' => '👤 %1$s — %2$s',
			),
			'admin_order_address' => array(
				'fa' => '📍 %s',
				'en' => '📍 %s',
				'ar' => '📍 %s',
			),
			'admin_source_website' => array(
				'fa' => 'وب‌سایت',
				'en' => 'the website',
				'ar' => 'الموقع',
			),
			'pick_shipping'       => array(
				'fa' => 'روش ارسال را انتخاب کنید:',
				'en' => 'Choose a delivery method:',
				'ar' => 'اختر طريقة التوصيل:',
			),
			'shipping_free'       => array(
				'fa' => 'رایگان',
				'en' => 'Free',
				'ar' => 'مجاناً',
			),
			'order_shipping_line' => array(
				'fa' => 'هزینهٔ ارسال (%1$s): %2$s',
				'en' => 'Delivery (%1$s): %2$s',
				'ar' => 'التوصيل (%1$s): %2$s',
			),
			'media_disabled'      => array(
				'fa' => 'فعلاً نمی‌توانم پیام صوتی یا عکس را بررسی کنم. لطفاً خواسته‌تان را بنویسید.',
				'en' => "I can't process voice notes or pictures at the moment. Please type your request.",
				'ar' => 'لا أستطيع معالجة الرسائل الصوتية أو الصور حالياً. يرجى كتابة طلبك.',
			),
			'media_failed'        => array(
				'fa' => 'متأسفانه نتوانستم این فایل را دریافت کنم. یک بار دیگر بفرستید یا خواسته‌تان را بنویسید.',
				'en' => "I couldn't receive that file. Please send it again, or type your request.",
				'ar' => 'تعذّر استلام الملف. أرسله مرة أخرى أو اكتب طلبك.',
			),
			'cart_empty'          => array(
				'fa' => 'سبد خرید شما خالی است.',
				'en' => 'Your cart is empty.',
				'ar' => 'سلة التسوق فارغة.',
			),
			'cart_heading'        => array(
				'fa' => "سبد خرید شما:\n\n",
				'en' => "Your cart:\n\n",
				'ar' => "سلة التسوق:\n\n",
			),
			'cart_line'           => array(
				'fa' => "• %s\n   تعداد: %d × %s",
				'en' => "• %s\n   Qty: %d × %s",
				'ar' => "• %s\n   الكمية: %d × %s",
			),
			'cart_total'          => array(
				'fa' => "\n\nجمع کل: %s",
				'en' => "\n\nTotal: %s",
				'ar' => "\n\nالإجمالي: %s",
			),
			'stock_limit'         => array(
				'fa' => 'از «%2$s» فقط %1$s عدد موجود است و همین تعداد در سبد خرید شماست.',
				'en' => 'Only %1$s of "%2$s" in stock, and that is already in your cart.',
				'ar' => 'المتوفر من «%2$s» هو %1$s فقط، وهذه الكمية موجودة في سلتك.',
			),
			'cart_stock_adjusted' => array(
				'fa' => 'موجودی بعضی کالاها تغییر کرده و سبد خرید شما با موجودی فعلی هماهنگ شد. لطفاً سبد را دوباره ببینید.',
				'en' => 'Stock has changed for some items, so your cart was updated to what is available. Please check it again.',
				'ar' => 'تغيّر مخزون بعض المنتجات فتم تحديث سلتك حسب المتوفر. يرجى مراجعتها مرة أخرى.',
			),
			'order_status_pending'    => array( 'fa' => 'در انتظار پرداخت', 'en' => 'Pending payment', 'ar' => 'في انتظار الدفع' ),
			'order_status_processing' => array( 'fa' => 'در حال انجام', 'en' => 'Processing', 'ar' => 'قيد التنفيذ' ),
			'order_status_on-hold'    => array( 'fa' => 'در انتظار بررسی', 'en' => 'On hold', 'ar' => 'قيد الانتظار' ),
			'order_status_completed'  => array( 'fa' => 'تکمیل شده', 'en' => 'Completed', 'ar' => 'مكتمل' ),
			'order_status_cancelled'  => array( 'fa' => 'لغو شده', 'en' => 'Cancelled', 'ar' => 'ملغي' ),
			'order_status_refunded'   => array( 'fa' => 'مسترد شده', 'en' => 'Refunded', 'ar' => 'مسترد' ),
			'order_status_failed'     => array( 'fa' => 'ناموفق', 'en' => 'Failed', 'ar' => 'فشل' ),
			'cart_cleared'        => array(
				'fa' => 'سبد خرید شما خالی شد.',
				'en' => 'Your cart has been cleared.',
				'ar' => 'تم إفراغ سلة التسوق.',
			),
			'invoice_created'     => array(
				'fa' => "فاکتور شما با موفقیت صادر شد.\n\nشماره سفارش: %s\nمبلغ قابل پرداخت: %s\n\nبرای پرداخت امن از طریق درگاه سایت، روی دکمهٔ زیر بزنید:",
				'en' => "Your invoice has been created.\n\nOrder number: %s\nAmount due: %s\n\nTap the button below to pay securely through the site gateway:",
				'ar' => "تم إصدار فاتورتك بنجاح.\n\nرقم الطلب: %s\nالمبلغ المستحق: %s\n\nاضغط على الزر أدناه للدفع بأمان عبر بوابة الموقع:",
			),
			'payment_success'     => array(
				'fa' => "پرداخت شما با موفقیت انجام شد.\n\nشماره سفارش: %s\nاز خرید شما سپاسگزاریم؛ سفارش به‌زودی پردازش می‌شود.",
				'en' => "Your payment was successful.\n\nOrder number: %s\nThank you for your purchase — your order will be processed shortly.",
				'ar' => "تمت عملية الدفع بنجاح.\n\nرقم الطلب: %s\nشكراً لتسوقك؛ ستتم معالجة طلبك قريباً.",
			),
			'order_completed'     => array(
				'fa' => "سفارش شما تکمیل شد.\n\nشماره سفارش: %s\nاز اینکه ما را انتخاب کردید ممنونیم.",
				'en' => "Your order is complete.\n\nOrder number: %s\nThank you for choosing us.",
				'ar' => "اكتمل طلبك.\n\nرقم الطلب: %s\nشكراً لاختيارك متجرنا.",
			),
			'order_cancelled'     => array(
				'fa' => "سفارش شماره %s لغو شد.\n\nاگر این کار به‌اشتباه انجام شده، با پشتیبانی تماس بگیرید.",
				'en' => "Order %s has been cancelled.\n\nIf this was not intended, please contact support.",
				'ar' => "تم إلغاء الطلب رقم %s.\n\nإذا لم يكن ذلك مقصوداً، يرجى التواصل مع الدعم.",
			),
			'admin_new_order'     => array(
				'fa' => "سفارش جدید از ربات\n\nشماره: %s\nمبلغ: %s\nپلتفرم: %s",
				'en' => "New order from the bot\n\nNumber: %s\nAmount: %s\nPlatform: %s",
				'ar' => "طلب جديد من الروبوت\n\nالرقم: %s\nالمبلغ: %s\nالمنصة: %s",
			),
			'support_message'     => array(
				'fa' => 'برای ارتباط با پشتیبانی انسانی، پیام خود را بنویسید تا همکاران ما در اولین فرصت بررسی کنند.',
				'en' => 'To reach a human agent, leave your message here and our team will review it shortly.',
				'ar' => 'للتواصل مع الدعم البشري، اترك رسالتك وسيراجعها فريقنا قريباً.',
			),
			'how_to_buy'          => array(
				'fa' => 'خرید ساده است: نام محصول را بنویسید، آن را به سبد خرید اضافه کنید و در پایان روی «تسویه حساب» بزنید.',
				'en' => 'Buying is simple: type a product name, add it to your cart, then tap "Checkout".',
				'ar' => 'الشراء بسيط: اكتب اسم المنتج، أضفه إلى السلة، ثم اضغط على "إتمام الطلب".',
			),
			'btn_add_to_cart'     => array(
				'fa' => 'افزودن به سبد خرید',
				'en' => 'Add to cart',
				'ar' => 'أضف إلى السلة',
			),
			'btn_view_cart'       => array(
				'fa' => 'مشاهدهٔ سبد خرید',
				'en' => 'View cart',
				'ar' => 'عرض السلة',
			),
			'btn_more_images'     => array(
				'fa' => 'تصاویر و رنگ‌های بیشتر',
				'en' => 'More colours & images',
				'ar' => 'المزيد من الألوان والصور',
			),
			'btn_more_products'   => array(
				'fa' => '🛍 محصولات بیشتر',
				'en' => '🛍 More products',
				'ar' => '🛍 المزيد من المنتجات',
			),
			'no_more_products'    => array(
				'fa' => 'محصول دیگری در این دسته نمانده است.',
				'en' => 'There are no more products in this category.',
				'ar' => 'لا توجد منتجات أخرى في هذا التصنيف.',
			),
			'btn_view_options'    => array(
				'fa' => 'مشاهدهٔ گزینه‌ها',
				'en' => 'View options',
				'ar' => 'عرض الخيارات',
			),
			'btn_product_page'    => array(
				'fa' => 'صفحهٔ محصول',
				'en' => 'Product page',
				'ar' => 'صفحة المنتج',
			),
			'btn_checkout'        => array(
				'fa' => 'تسویه حساب و پرداخت',
				'en' => 'Checkout & pay',
				'ar' => 'إتمام الطلب والدفع',
			),
			'btn_clear_cart'      => array(
				'fa' => 'خالی کردن سبد',
				'en' => 'Clear cart',
				'ar' => 'إفراغ السلة',
			),
			'btn_pay_online'      => array(
				'fa' => 'پرداخت آنلاین',
				'en' => 'Pay online',
				'ar' => 'الدفع عبر الإنترنت',
			),
			'btn_increase'        => array(
				'fa' => '➕',
				'en' => '➕',
				'ar' => '➕',
			),
			'btn_decrease'        => array(
				'fa' => '➖',
				'en' => '➖',
				'ar' => '➖',
			),
			'btn_remove'          => array(
				'fa' => 'حذف',
				'en' => 'Remove',
				'ar' => 'حذف',
			),
			'checkout_prompt'     => array(
				'fa' => 'برای مشاهدهٔ سبد خرید و ادامهٔ فرایند، روی دکمهٔ زیر بزنید:',
				'en' => 'Tap below to review your cart and continue:',
				'ar' => 'اضغط أدناه لمراجعة سلتك والمتابعة:',
			),
			'ai_unavailable'      => array(
				'fa' => 'ارتباط با سرویس هوشمند برقرار نشد؛ با جستجوی محلی ادامه می‌دهم.',
				'en' => 'The AI service is unreachable; continuing with local search.',
				'ar' => 'تعذّر الوصول إلى خدمة الذكاء الاصطناعي؛ سأتابع بالبحث المحلي.',
			),
			'generic_error'       => array(
				'fa' => 'مشکلی پیش آمد. لطفاً چند لحظه بعد دوباره تلاش کنید.',
				'en' => 'Something went wrong. Please try again in a moment.',
				'ar' => 'حدث خطأ ما. يرجى المحاولة مرة أخرى بعد قليل.',
			),
			'store_unavailable'   => array(
				'fa' => 'فروشگاه در حال حاضر در دسترس نیست.',
				'en' => 'The store is not available right now.',
				'ar' => 'المتجر غير متاح في الوقت الحالي.',
			),
			'rate_limited'        => array(
				'fa' => 'کمی آرام‌تر! لطفاً چند ثانیه صبر کنید.',
				'en' => 'Slow down a little — please wait a few seconds.',
				'ar' => 'تمهّل قليلاً — يرجى الانتظار بضع ثوانٍ.',
			),
		);

		return $catalogue;
	}
}
