<?php
/**
 * Texts of the product-sync screen.
 *
 * Carried over word for word from the standalone "Repleo WooCommerce Smart
 * Sync" plugin (2.0.2, Iran build), which shipped its own Persian, Arabic and
 * English table keyed by the admin's language. Keeping that table, rather
 * than moving these strings to gettext, keeps the Arabic screen exactly as
 * it was — the rest of this plugin only carries a Persian map.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_I18n {

	/**
	 * Built table, per language.
	 *
	 * @var array<string,array<string,string>>|null
	 */
	private static $table = null;

	/**
	 * Translate one key for the current admin.
	 *
	 * @param string $key Text key.
	 * @return string
	 */
	public static function t( $key ) {
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
		$lang   = 'en';

		if ( 0 === strpos( (string) $locale, 'fa' ) ) {
			$lang = 'fa';
		} elseif ( 0 === strpos( (string) $locale, 'ar' ) ) {
			$lang = 'ar';
		}

		$table = self::table();

		if ( isset( $table[ $lang ][ $key ] ) ) {
			return $table[ $lang ][ $key ];
		}

		return isset( $table['en'][ $key ] ) ? $table['en'][ $key ] : $key;
	}

	/**
	 * The full table: the original one, plus the few texts the merge needed.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function table() {
		if ( null !== self::$table ) {
			return self::$table;
		}

		$legacy = array(
			'fa' => array(
				'menu_title'      => 'اتصال Repleo',
				'page_title'      => 'اتصال ووکامرس و چت آنلاین به Repleo',
				'api_token_label' => 'توکن ووکامرس (Sync Token)',
				'api_token_desc'  => 'این توکن را از پنل Repleo دریافت کنید.',
				'freq_label'      => 'بازه زمانی بروزرسانی',
				'freq_manual'     => 'دستی (غیرفعال)',
				'freq_15min'      => 'هر ۱۵ دقیقه (فقط تغییرات)',
				'freq_hourly'     => 'هر ۱ ساعت',
				'freq_12h'        => 'هر ۱۲ ساعت',
				'freq_daily'      => 'هر ۲۴ ساعت (روزانه)',
				'freq_weekly'     => 'هر ۱ هفته',
				'freq_desc'       => 'در هر اجرا فقط محصولاتی که تغییر کرده‌اند ارسال می‌شوند.',
				'widget_title'    => 'تنظیمات ویجت چت آنلاین',
				'widget_enable'   => 'فعال‌سازی ویجت چت در سایت',
				'widget_token'    => 'توکن ویجت (Widget Token)',
				'widget_desc'     => 'با زدن دکمه همگام‌سازی، این توکن می‌تواند به صورت خودکار از سرور دریافت شود.',
				'widget_mb_label' => 'فاصله از پایین صفحه (px)',
				'widget_mb_desc'  => 'اگر دکمه چت روی منوهای سایت قرار می‌گیرد، عددی مثل 20 یا 50 وارد کنید تا بالاتر بیاید.',
				'btn_save'        => 'ذخیره تنظیمات',
				'btn_sync'        => 'همگام‌سازی تغییرات',
				'btn_sync_full'   => 'همگام‌سازی کامل (بازسازی)',
				'btn_sync_full_confirm' => 'کل محصولات دوباره برای سرور ارسال می‌شوند. ادامه می‌دهید؟',
				'last_sync'       => 'آخرین همگام‌سازی',
				'never_synced'    => 'تاکنون انجام نشده',
				'msg_saved'       => 'تنظیمات ذخیره شد.',
				'msg_sync_ok'     => 'همگام‌سازی با موفقیت انجام شد.',
				'msg_sync_err'    => 'خطا در همگام‌سازی! توکن یا دسترسی سرور را بررسی کنید.',
				'msg_no_change'   => 'هیچ تغییری یافت نشد؛ نیازی به ارسال داده نبود.',
				'order_sync_label'=> 'ارسال وضعیت سفارش‌ها به Repleo',
				'order_sync_desc' => 'وقتی سفارشی «در حال انجام»، «تکمیل‌شده» یا «در انتظار بررسی» می‌شود، شمارهٔ سفارش، وضعیت قبلی و جدید، مبلغ، واحد پول و تاریخ آن به https://repleo.app فرستاده می‌شود. نام، تلفن، آدرس و ایمیل خریدار فرستاده نمی‌شود. تا این را روشن نکنید چیزی فرستاده نمی‌شود.',
				'catalog_label'   => 'ارسال محصولات به Repleo',
				'catalog_desc'    => 'محصولات منتشرشده (نام، قیمت، ویژگی‌ها، موجودی، توضیح کوتاه، لینک و آدرس تصاویر) به https://repleo.app فرستاده می‌شوند تا دستیار هوشمند بتواند دربارهٔ آن‌ها جواب بدهد. اطلاعات خریداران فرستاده نمی‌شود. ذخیرهٔ توکن فقط حساب را وصل می‌کند؛ تا این را روشن نکنید هیچ محصولی فرستاده نمی‌شود.',
				'msg_catalog_off' => 'ارسال محصولات به Repleo خاموش است. اول «ارسال محصولات به Repleo» را روشن و ذخیره کنید.',
				'optin_title'     => 'ارسال داده به Repleo حالا فقط با اجازهٔ شما روشن می‌شود',
				'optin_desc'      => 'در این نسخه، ارسال محصولات و ارسال وضعیت سفارش‌ها به https://repleo.app خاموش است تا خودتان روشنش کنید. تا آن موقع دستیار هوشمند محصولات تازه را نمی‌بیند. برای روشن کردن به تب «همگام‌سازی محصولات و چت سایت» بروید.',
				'optin_btn'       => 'رفتن به تنظیمات ارسال',
				'optin_dismiss'   => 'دیگر نشان نده',
				'instant_label'   => 'ارسال آنی تغییرات محصول',
				'instant_desc'    => 'به‌محض ویرایش محصول یا تغییر موجودی، فقط همان محصول (چند دقیقه بعد) برای سرور ارسال می‌شود.',
				'delay_label'     => 'تاخیر ارسال آنی (ثانیه)',
				'delay_desc'      => 'برای جلوگیری از فشار روی سرور، تغییرات جمع می‌شوند و بعد از این مدت یکجا ارسال می‌گردند.',
				'sec_sync'        => 'اتصال و همگام‌سازی ووکامرس',
				'sec_widget'      => 'ویجت چت آنلاین',
				'sec_status'      => 'وضعیت',
				'stat_products'   => 'محصولات منتشرشده',
				'stat_synced'     => 'همگام‌شده روی سرور',
				'stat_pending'    => 'در صف ارسال',
				'stat_mode'       => 'نوع آخرین ارسال',
				'mode_full'       => 'کامل',
				'mode_delta'      => 'فقط تغییرات',
				'mode_none'       => '—',
				'last_result'     => 'گزارش آخرین اجرا',
				'connected'       => 'متصل',
				'not_connected'   => 'توکن وارد نشده',
				'enabled'         => 'فعال',
				'disabled'        => 'غیرفعال',
				'help_delta'      => 'از نسخه ۲.۰ فقط محصولات تغییریافته ارسال می‌شوند و سرور همان ردیف را جایگزین می‌کند.',
			),
			'en' => array(
				'menu_title'      => 'Repleo Sync',
				'page_title'      => 'Repleo AI WooCommerce Sync & Chat',
				'api_token_label' => 'WooCommerce Token',
				'api_token_desc'  => 'Get this token from Repleo panel.',
				'freq_label'      => 'Auto-Sync Frequency',
				'freq_manual'     => 'Manual',
				'freq_15min'      => 'Every 15 Minutes (delta)',
				'freq_hourly'     => 'Every 1 Hour',
				'freq_12h'        => 'Every 12 Hours',
				'freq_daily'      => 'Every 24 Hours',
				'freq_weekly'     => 'Every 1 Week',
				'freq_desc'       => 'Each run only sends products that actually changed.',
				'widget_title'    => 'Live Chat Widget Settings',
				'widget_enable'   => 'Enable Live Chat Widget',
				'widget_token'    => 'Widget Token',
				'widget_desc'     => 'This can be auto-fetched when you click Manual Sync.',
				'widget_mb_label' => 'Bottom Offset (px)',
				'widget_mb_desc'  => 'If the widget overlaps other elements, enter a number like 20 or 50 to move it up.',
				'btn_save'        => 'Save Settings',
				'btn_sync'        => 'Sync Changes',
				'btn_sync_full'   => 'Full Re-Sync',
				'btn_sync_full_confirm' => 'All products will be sent to the server again. Continue?',
				'last_sync'       => 'Last sync',
				'never_synced'    => 'Never',
				'msg_saved'       => 'Settings saved.',
				'msg_sync_ok'     => 'Sync successful.',
				'msg_sync_err'    => 'Sync error! Please check the token or server access.',
				'msg_no_change'   => 'No changes found, nothing to send.',
				'order_sync_label'=> 'Send order status updates to Repleo',
				'order_sync_desc' => 'When an order becomes processing, completed or on hold, its order number, old and new status, total, currency and date are sent to https://repleo.app. The buyer\'s name, phone, address and email are not sent. Nothing is sent until you switch this on.',
				'catalog_label'   => 'Send products to Repleo',
				'catalog_desc'    => 'Your published products (name, price, attributes, stock status, short description, product link and image URLs) are sent to https://repleo.app so the AI assistant can answer questions about them. No customer data is sent. Saving the token only connects your account; no product is sent until you switch this on.',
				'msg_catalog_off' => 'Sending products to Repleo is switched off. Turn on "Send products to Repleo" and save first.',
				'optin_title'     => 'Sending data to Repleo now needs your go-ahead',
				'optin_desc'      => 'From this version, sending products and order statuses to https://repleo.app stays off until you switch it on yourself. Until then the AI assistant does not see product changes. Switch it on in the "Product sync & site chat" tab.',
				'optin_btn'       => 'Open the sending settings',
				'optin_dismiss'   => 'Don\'t show again',
				'instant_label'   => 'Instant Product Updates',
				'instant_desc'    => 'When a product or its stock changes, only that product is pushed a few moments later.',
				'delay_label'     => 'Instant push delay (seconds)',
				'delay_desc'      => 'Changes are batched and pushed after this delay to keep the site fast.',
				'sec_sync'        => 'WooCommerce Connection & Sync',
				'sec_widget'      => 'Live Chat Widget',
				'sec_status'      => 'Status',
				'stat_products'   => 'Published products',
				'stat_synced'     => 'Synced on server',
				'stat_pending'    => 'Queued',
				'stat_mode'       => 'Last push type',
				'mode_full'       => 'Full',
				'mode_delta'      => 'Delta',
				'mode_none'       => '—',
				'last_result'     => 'Last run report',
				'connected'       => 'Connected',
				'not_connected'   => 'Token missing',
				'enabled'         => 'On',
				'disabled'        => 'Off',
				'help_delta'      => 'Since v2.0 only changed products are sent and the server replaces that exact row.',
			),
			'ar' => array(
				'menu_title'      => 'مزامنة Repleo',
				'page_title'      => 'ربط ووكومرس والدردشة بـ Repleo',
				'api_token_label' => 'رمز ووكومرس',
				'api_token_desc'  => 'احصل على الرمز من لوحة Repleo.',
				'freq_label'      => 'تكرار المزامنة',
				'freq_manual'     => 'يدوي',
				'freq_15min'      => 'كل 15 دقيقة (التغييرات فقط)',
				'freq_hourly'     => 'كل ساعة',
				'freq_12h'        => 'كل 12 ساعة',
				'freq_daily'      => 'كل 24 ساعة',
				'freq_weekly'     => 'كل أسبوع',
				'freq_desc'       => 'في كل تشغيل تُرسل المنتجات المتغيّرة فقط.',
				'widget_title'    => 'إعدادات الدردشة',
				'widget_enable'   => 'تفعيل أداة الدردشة',
				'widget_token'    => 'رمز الأداة (Widget Token)',
				'widget_desc'     => 'يمكن جلب هذا الرمز تلقائيًا عند الضغط على المزامنة.',
				'widget_mb_label' => 'إزاحة من الأسفل (px)',
				'widget_mb_desc'  => 'أدخل رقمًا مثل 20 أو 50 لرفع الأداة لأعلى.',
				'btn_save'        => 'حفظ الإعدادات',
				'btn_sync'        => 'مزامنة التغييرات',
				'btn_sync_full'   => 'مزامنة كاملة',
				'btn_sync_full_confirm' => 'سيتم إرسال جميع المنتجات مرة أخرى. هل تريد المتابعة؟',
				'last_sync'       => 'آخر مزامنة',
				'never_synced'    => 'لم يتم',
				'msg_saved'       => 'تم الحفظ.',
				'msg_sync_ok'     => 'تمت المزامنة بنجاح.',
				'msg_sync_err'    => 'خطأ في المزامنة! تحقق من الرمز أو الاتصال بالخادم.',
				'msg_no_change'   => 'لا توجد تغييرات لإرسالها.',
				'order_sync_label'=> 'إرسال حالة الطلبات إلى Repleo',
				'order_sync_desc' => 'عندما يصبح الطلب قيد التنفيذ أو مكتملًا أو معلّقًا، يُرسل رقم الطلب وحالته السابقة والجديدة والمبلغ والعملة والتاريخ إلى https://repleo.app. لا يُرسل اسم المشتري أو هاتفه أو عنوانه أو بريده. لا يُرسل شيء حتى تفعّل هذا الخيار.',
				'catalog_label'   => 'إرسال المنتجات إلى Repleo',
				'catalog_desc'    => 'تُرسل منتجاتك المنشورة (الاسم والسعر والخصائص وحالة المخزون والوصف القصير ورابط المنتج وروابط الصور) إلى https://repleo.app ليتمكن المساعد الذكي من الإجابة عنها. لا تُرسل بيانات العملاء. حفظ الرمز يربط الحساب فقط؛ لا يُرسل أي منتج حتى تفعّل هذا الخيار.',
				'msg_catalog_off' => 'إرسال المنتجات إلى Repleo متوقف. فعّل «إرسال المنتجات إلى Repleo» واحفظ أولًا.',
				'optin_title'     => 'إرسال البيانات إلى Repleo يحتاج الآن إلى موافقتك',
				'optin_desc'      => 'ابتداءً من هذا الإصدار يبقى إرسال المنتجات وحالات الطلبات إلى https://repleo.app متوقفًا حتى تفعّله بنفسك. حتى ذلك الحين لا يرى المساعد الذكي تغييرات المنتجات. فعّله من تبويب «Product sync & site chat».',
				'optin_btn'       => 'فتح إعدادات الإرسال',
				'optin_dismiss'   => 'لا تعرض مرة أخرى',
				'instant_label'   => 'تحديث فوري للمنتجات',
				'instant_desc'    => 'عند تعديل منتج أو تغيّر مخزونه يُرسل هذا المنتج فقط بعد لحظات.',
				'delay_label'     => 'تأخير الإرسال الفوري (ثانية)',
				'delay_desc'      => 'تُجمَّع التغييرات وتُرسل بعد هذه المدة للحفاظ على سرعة الموقع.',
				'sec_sync'        => 'الاتصال والمزامنة',
				'sec_widget'      => 'أداة الدردشة',
				'sec_status'      => 'الحالة',
				'stat_products'   => 'المنتجات المنشورة',
				'stat_synced'     => 'المتزامنة على الخادم',
				'stat_pending'    => 'في قائمة الانتظار',
				'stat_mode'       => 'نوع آخر إرسال',
				'mode_full'       => 'كامل',
				'mode_delta'      => 'التغييرات فقط',
				'mode_none'       => '—',
				'last_result'     => 'تقرير آخر تشغيل',
				'connected'       => 'متصل',
				'not_connected'   => 'الرمز غير موجود',
				'enabled'         => 'مفعّل',
				'disabled'        => 'معطّل',
				'help_delta'      => 'منذ الإصدار 2.0 تُرسل المنتجات المتغيّرة فقط ويستبدل الخادم نفس الصف.',
			)
		);

		$added = array(
			'fa' => array(
				'tab_intro'        => 'این بخش همان کار افزونهٔ جداگانهٔ «Repleo Smart Sync» را انجام می‌دهد: محصولات ووکامرس را برای پاسخ‌گویی هوشمند به رپلئو می‌فرستد، تغییر وضعیت سفارش‌ها را گزارش می‌کند و ویجت چت را روی سایت نشان می‌دهد. دیگر لازم نیست آن افزونه را جدا نصب کنید، و توکن هم فقط یک بار در تب هوش مصنوعی وارد می‌شود.',
				'legacy_title'     => 'افزونهٔ قدیمی همگام‌سازی هنوز فعال است',
				'legacy_desc'      => 'ربات رپلئو حالا همگام‌سازی محصولات، سفارش‌ها و ویجت چت را خودش انجام می‌دهد. تا وقتی افزونهٔ «Repleo WooCommerce Smart Sync» فعال است، این بخش کاری نمی‌کند تا هیچ چیز دو بار ارسال نشود. آن افزونه را غیرفعال کنید؛ توکن، تنظیمات و وضعیت همگام‌سازی همه خودکار به همین‌جا منتقل می‌شوند و همگام‌سازی کامل دوباره لازم نیست. بعد، ارسال محصولات و سفارش‌ها را در همین تب روشن کنید.',
				'legacy_btn'       => 'رفتن به صفحهٔ افزونه‌ها',
				'woo_missing'      => 'ووکامرس فعال نیست؛ همگام‌سازی محصولات تا فعال شدن ووکامرس انجام نمی‌شود.',
				'msg_locked'       => 'یک همگام‌سازی دیگر همین حالا در حال اجراست. چند دقیقهٔ دیگر دوباره امتحان کنید.',
				'token_label'      => 'توکن رپلئو',
				'token_shared'     => 'همان توکن تب «هوش مصنوعی و اینستاگرام» است و همین‌جا هم استفاده می‌شود. برای تغییر یا تست، به آن تب بروید.',
				'token_missing'    => 'هنوز توکنی وارد نشده. در تب «هوش مصنوعی و اینستاگرام» توکن را وارد کنید و «تست اتصال» را بزنید؛ بعد اگر خواستید، «ارسال محصولات به Repleo» را همین‌جا روشن کنید.',
				'token_go'         => 'رفتن به تب هوش مصنوعی',
				'tokens_differ'    => 'توکن همگام‌سازی با توکن تب هوش مصنوعی فرق دارد. همگام‌سازی فعلاً با توکن قبلی ادامه می‌دهد؛ با زدن «تست اتصال» در تب هوش مصنوعی، هر دو یکی می‌شوند.',
			),
			'en' => array(
				'tab_intro'        => 'This section does the job of the separate "Repleo Smart Sync" plugin: it sends your WooCommerce products to Repleo for AI answers, reports order status changes, and shows the chat widget on your site. You no longer need to install that plugin.',
				'legacy_title'     => 'The old sync plugin is still active',
				'legacy_desc'      => 'Repleo Bot now syncs products, orders and the chat widget itself. While "Repleo WooCommerce Smart Sync" is active this section stays idle, so nothing is sent twice. Deactivate that plugin: the token, the settings and the sync state carry over here automatically, and no full re-sync is needed. Then switch on sending products and orders on this tab.',
				'legacy_btn'       => 'Go to Plugins',
				'woo_missing'      => 'WooCommerce is not active; products will not sync until it is.',
				'msg_locked'       => 'Another sync is running right now. Try again in a few minutes.',
				'token_label'      => 'Repleo token',
				'token_shared'     => 'This is the token from the "AI & Instagram" tab, used here as well. Change or test it on that tab.',
				'token_missing'    => 'No token yet. Enter it on the "AI & Instagram" tab and press "Test connection"; then, if you want, switch on "Send products to Repleo" here.',
				'token_go'         => 'Go to the AI tab',
				'tokens_differ'    => 'The sync token is different from the token on the AI tab. The sync keeps using the old one for now; pressing "Test connection" on the AI tab makes them the same.',
			),
			'ar' => array(
				'tab_intro'        => 'يقوم هذا القسم بعمل إضافة «Repleo Smart Sync» المنفصلة: يرسل منتجات ووكومرس إلى Repleo للرد الذكي، ويبلّغ عن تغييرات حالة الطلبات، ويعرض أداة الدردشة في موقعك. لم تعد بحاجة لتثبيت تلك الإضافة.',
				'legacy_title'     => 'إضافة المزامنة القديمة ما زالت مفعّلة',
				'legacy_desc'      => 'أصبح Repleo Bot يزامن المنتجات والطلبات وأداة الدردشة بنفسه. طالما أن «Repleo WooCommerce Smart Sync» مفعّلة يبقى هذا القسم متوقفًا حتى لا يُرسل شيء مرتين. عطّل تلك الإضافة: ينتقل الرمز والإعدادات وحالة المزامنة إلى هنا تلقائيًا ولا حاجة لمزامنة كاملة. ثم فعّل إرسال المنتجات والطلبات من هذا التبويب.',
				'legacy_btn'       => 'الذهاب إلى الإضافات',
				'woo_missing'      => 'ووكومرس غير مفعّل؛ لن تتم مزامنة المنتجات حتى يتم تفعيله.',
				'msg_locked'       => 'هناك مزامنة أخرى قيد التشغيل الآن. حاول مرة أخرى بعد بضع دقائق.',
				'token_label'      => 'رمز Repleo',
				'token_shared'     => 'هذا هو الرمز نفسه من تبويب «الذكاء الاصطناعي وإنستغرام» ويُستخدم هنا أيضًا. لتغييره أو اختباره انتقل إلى ذلك التبويب.',
				'token_missing'    => 'لا يوجد رمز بعد. أدخله في تبويب «الذكاء الاصطناعي وإنستغرام» واضغط «اختبار الاتصال»؛ ثم فعّل «إرسال المنتجات إلى Repleo» هنا إن أردت.',
				'token_go'         => 'الذهاب إلى تبويب الذكاء الاصطناعي',
				'tokens_differ'    => 'رمز المزامنة يختلف عن رمز تبويب الذكاء الاصطناعي. تستمر المزامنة بالرمز القديم حاليًا؛ الضغط على «اختبار الاتصال» في تبويب الذكاء الاصطناعي يوحّدهما.',
			),
		);

		foreach ( $added as $lang => $texts ) {
			$legacy[ $lang ] = array_merge( $texts, $legacy[ $lang ] );
		}

		self::$table = $legacy;

		return self::$table;
	}
}
