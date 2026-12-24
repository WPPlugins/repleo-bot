<?php
/**
 * Persian translations for the admin interface.
 *
 * Delivered through the `gettext` filter instead of a compiled .mo file, so
 * the plugin needs no build step and the translations can never go stale
 * against the source strings.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_Fa_Translations {

	/**
	 * English => Persian map.
	 *
	 * @var array<string,string>|null
	 */
	private static $map = null;

	/**
	 * Register the filter when the current user runs a Persian locale.
	 */
	public function register() {
		add_filter( 'gettext_repleo-bot', array( $this, 'translate' ), 10, 3 );
	}

	/**
	 * Whether translations should apply right now.
	 *
	 * @return bool
	 */
	private function is_persian() {
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();

		return 0 === strpos( $locale, 'fa' );
	}

	/**
	 * Filter callback.
	 *
	 * @param string $translation Current translation.
	 * @param string $text        Original string.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public function translate( $translation, $text, $domain ) {
		if ( ! $this->is_persian() ) {
			return $translation;
		}

		$map = self::map();

		return isset( $map[ $text ] ) ? $map[ $text ] : $translation;
	}

	/**
	 * Build the translation table once.
	 *
	 * @return array<string,string>
	 */
	private static function map() {
		if ( null !== self::$map ) {
			return self::$map;
		}

		self::$map = array(
			// Menu & page.
			'Repleo Bot'                       => 'ربات رپلئو',
			'Repleo'                           => 'رپلئو',
			'Settings'                         => 'تنظیمات',

			// Tabs.
			'Messengers'                       => 'پیام‌رسان‌ها',
			'AI assistant'                     => 'دستیار هوش مصنوعی',

			// Reply language and the new shop behaviour controls.
			'Reply language'                   => 'زبان پاسخ‌گویی ربات',
			'Persian — always'                 => 'همیشه فارسی',
			'English — always'                 => 'همیشه انگلیسی',
			'Arabic — always'                  => 'همیشه عربی',
			'Detect from each message'         => 'تشخیص خودکار از روی پیام مشتری',
			'A fixed language is the default. Detection has to guess from one short message, and Persian shares most of its alphabet with Arabic, so a greeting like "سلام" can be read either way — one wrong guess and the whole conversation switches language.' => 'حالت پیش‌فرض، زبان ثابت است. تشخیص خودکار باید از روی یک پیام کوتاه حدس بزند و چون فارسی بیشتر الفبایش را با عربی مشترک است، پیامی مثل «سلام» به هر دو زبان قابل خواندن است — یک حدس اشتباه، کل مکالمه را به زبان دیگری می‌برد.',
			'Match WooCommerce language'       => 'هماهنگی زبان ووکامرس',
			'Order statuses, prices and invoice wording follow the reply language above.' => 'وضعیت سفارش، قیمت و متن فاکتور از همان زبان بالا پیروی می‌کند.',
			'Merge cart confirmations'         => 'ادغام پیام‌های افزودن به سبد',
			'Adding several products in a row updates one message instead of sending a new one each time.' => 'وقتی مشتری چند محصول پشت‌سرهم اضافه می‌کند، به‌جای چند پیام جدا، همان پیام قبلی به‌روزرسانی می‌شود.',
			'Offer brands inside a category'   => 'نمایش برندها داخل دسته‌بندی',

			// Abandoned-cart reminders.
			'Remind customers about an unfinished cart' => 'یادآوری سبد خرید ناتمام به مشتری',
			'Send up to two reminders to a customer who added products but did not check out.' => 'برای مشتری‌ای که محصولی به سبد اضافه کرده ولی سفارش را نهایی نکرده، حداکثر دو یادآوری فرستاده می‌شود.',
			'First reminder (minutes)'         => 'یادآوری اول (دقیقه)',
			'Counted from the moment the customer goes quiet. 5–1440.' => 'از لحظه‌ای که مشتری ساکت می‌شود شمارش می‌شود. بین ۵ تا ۱۴۴۰.',
			'Second reminder (minutes)'        => 'یادآوری دوم (دقیقه)',
			'Also counted from the last activity. 1380 is 23 hours. 10–10080.' => 'این هم از آخرین فعالیت شمارش می‌شود. عدد ۱۳۸۰ یعنی ۲۳ ساعت. بین ۱۰ تا ۱۰۰۸۰.',
			'The clock restarts every time the customer writes, so a reminder never interrupts a live conversation, and a cart that is emptied or checked out stops the reminders immediately. Timing is checked every five minutes and depends on WordPress cron, so a delay of 30 minutes means 30 to 35.' => 'هر بار که مشتری پیام می‌دهد، شمارش از نو شروع می‌شود تا یادآوری هیچ‌وقت وسط یک گفتگوی زنده نیفتد؛ و اگر سبد خالی یا سفارش نهایی شود، یادآوری‌ها بلافاصله متوقف می‌شوند. زمان‌بندی هر پنج دقیقه بررسی می‌شود و به کرون وردپرس وابسته است، پس تأخیر ۳۰ دقیقه یعنی بین ۳۰ تا ۳۵ دقیقه.',
			'Every five minutes (Repleo Bot)'  => 'هر پنج دقیقه (ربات رپلئو)',
			'No brand taxonomy is registered on this site, so this has no effect yet.' => 'روی این سایت هیچ تاکسونومی برندی ثبت نشده، بنابراین این گزینه فعلاً اثری ندارد.',

			// AI tab.
			'Optional upgrade'                 => 'ارتقای اختیاری',
			'Let the bot answer customers, not just sell to them' => 'کاری کنید ربات فقط نفروشد، جواب مشتری‌ها را هم بدهد',
			'Your bot already takes orders. Connect Repleo and it also answers the questions that arrive around them — price, stock, delivery time, order status — in Persian, Arabic or English, at any hour, without you typing.' => 'ربات شما همین حالا سفارش می‌گیرد. با اتصال به رپلئو، به سؤال‌هایی که دور همان سفارش‌ها می‌چرخد — قیمت، موجودی، زمان ارسال، پیگیری سفارش — هم به فارسی، عربی یا انگلیسی و در هر ساعتی پاسخ می‌دهد، بدون اینکه شما چیزی تایپ کنید.',
			'Create a free Repleo account'     => 'ساخت حساب رایگان رپلئو',
			'See a live demo'                  => 'مشاهده دموی زنده',
			'customer messages in the last 7 days' => 'پیام مشتری در ۷ روز گذشته',
			'orders placed through the bot'    => 'سفارش ثبت‌شده از طریق ربات',
			'Answers at 3am'                   => 'پاسخ در نیمه‌شب',
			'Customers stop waiting until you wake up, which is when most of them give up.' => 'مشتری دیگر منتظر بیدار شدن شما نمی‌ماند؛ همان انتظار است که بیشترشان را منصرف می‌کند.',
			'Knows your catalogue'             => 'محصولات شما را می‌شناسد',
			'Prices and stock come from this WooCommerce install, so it never invents an answer.' => 'قیمت و موجودی را از همین ووکامرس می‌خواند، پس هیچ‌وقت از خودش جواب نمی‌سازد.',
			'Hands hard questions to you'      => 'سؤال سخت را به شما می‌سپارد',
			'Anything it cannot answer is passed straight to you with the conversation attached.' => 'هر چیزی که نتواند پاسخ دهد، همراه با متن گفتگو مستقیم به شما ارجاع می‌شود.',
			'Reads voice notes and photos'     => 'ویس و عکس را می‌خواند',
			'Voice messages are transcribed and images — a payment receipt, a product photo — are understood.' => 'پیام صوتی به متن تبدیل می‌شود و تصویر — فیش واریزی یا عکس محصول — فهمیده می‌شود.',
			'Connection'                       => 'اتصال',
			'Test connection'                  => 'تست اتصال',
			'Connected'                        => 'متصل است',
			'Connected to Repleo.'             => 'اتصال به رپلئو برقرار شد.',
			'Enter a token first.'             => 'اول توکن را وارد کنید.',
			'That token was rejected.'         => 'این توکن پذیرفته نشد.',
			'Could not reach the Repleo service. Check that your host allows outgoing HTTPS requests.' => 'ارتباط با سرویس رپلئو برقرار نشد. بررسی کنید هاست شما اجازه‌ی درخواست خروجی HTTPS را بدهد.',
			'The Repleo service returned an unreadable response.' => 'پاسخ سرویس رپلئو قابل خواندن نبود.',
			'Enter a token above first — without one the switch has nothing to connect to.' => 'اول توکن را در فیلد بالا وارد کنید؛ بدون توکن این گزینه چیزی برای اتصال ندارد.',
			'Credit line on invoices'          => 'درج امضا در فاکتور',
			'Add a short "powered by" line to the invoice message. Off by default.' => 'یک خط کوتاه «قدرت‌گرفته از» به انتهای پیام فاکتور اضافه می‌کند. به‌صورت پیش‌فرض خاموش است.',

			// Upgrade notice.
			'Stop showing this'                => 'دیگر نشان نده',
			'Not right now'                    => 'الان نه',
			'Later'                            => 'بعداً',
			'Try it free for 7 days'           => '۷ روز رایگان امتحان می‌کنم',
			'Shop behaviour'                   => 'رفتار فروشگاه',
			'Status & logs'                    => 'وضعیت و گزارش‌ها',

			// Notices.
			'Settings saved.'                  => 'تنظیمات ذخیره شد.',
			'Log buffer cleared.'              => 'حافظهٔ گزارش‌ها پاک شد.',

			// Messengers tab.
			'Bale'                             => 'بله',
			'Telegram'                         => 'تلگرام',
			'Enabled'                          => 'فعال',
			'Accept and answer messages on this platform.' => 'دریافت و پاسخ‌گویی به پیام‌ها در این پلتفرم.',
			'Bot token'                        => 'توکن ربات',
			'Obtained from the platform\'s BotFather.' => 'از BotFather همان پلتفرم دریافت می‌شود.',
			'Webhook URL'                      => 'آدرس وبهوک',
			'Treat this URL as a secret — it contains your webhook token.' => 'این آدرس را محرمانه نگه دارید — حاوی کلید امنیتی وبهوک است.',
			'Test connection'                  => 'تست اتصال',
			'Register webhook'                 => 'ثبت وبهوک',
			'Remove webhook'                   => 'حذف وبهوک',
			'Webhook secret'                   => 'کلید امنیتی وبهوک',
			'Rotating the secret changes both webhook URLs. You must register the webhooks again afterwards.' => 'با تعویض کلید، هر دو آدرس وبهوک تغییر می‌کند و باید دوباره وبهوک‌ها را ثبت کنید.',
			'Generate a new secret'            => 'ساخت کلید جدید',

			// AI tab.
			'Repleo AI assistant'              => 'دستیار هوش مصنوعی رپلئو',
			'When this is on, customer messages are sent to the Repleo service for processing. Mention this in your privacy policy.' => 'با فعال بودن این گزینه، پیام مشتریان برای پردازش به سرویس رپلئو ارسال می‌شود. این موضوع را در سیاست حریم خصوصی سایت ذکر کنید.',
			'Enable AI replies'                => 'فعال‌سازی پاسخ هوشمند',
			'Route incoming messages through the AI service.' => 'ارسال پیام‌های دریافتی به سرویس هوش مصنوعی.',
			'Service token'                    => 'توکن سرویس',
			'Issued when you register at repleo.app.' => 'پس از ثبت‌نام در repleo.app صادر می‌شود.',
			'Timeout (seconds)'                => 'مهلت پاسخ (ثانیه)',
			'How long to wait before giving up. 5–60.' => 'حداکثر زمان انتظار برای پاسخ. بین ۵ تا ۶۰.',
			'Fall back to local search'        => 'جایگزینی با جستجوی محلی',
			'If the AI service fails, answer with the built-in keyword search instead of an error.' => 'در صورت خطای سرویس هوشمند، به‌جای پیام خطا از جستجوی کلیدواژه‌ای داخلی استفاده شود.',
			'Supported directives'             => 'دستورهای پشتیبانی‌شده',
			'The AI can embed these markers in its reply; the plugin removes them and performs the action:' => 'هوش مصنوعی می‌تواند این نشانه‌ها را در پاسخ خود بگذارد؛ افزونه آن‌ها را حذف و اجرا می‌کند:',
			'run a product search and send cards' => 'جستجوی محصول و ارسال کارت‌ها',
			'send the product gallery'         => 'ارسال گالری تصاویر محصول',
			'add the best match to the cart'   => 'افزودن بهترین نتیجه به سبد خرید',
			'show the category buttons'        => 'نمایش دکمه‌های دسته‌بندی',

			// Shop tab.
			'Conversation'                     => 'گفتگو',
			'Greeting message'                 => 'پیام خوش‌آمدگویی',
			'Sent on /start. Leave empty to use the built-in multilingual greeting.' => 'هنگام /start ارسال می‌شود. برای استفاده از پیام سه‌زبانهٔ پیش‌فرض، خالی بگذارید.',
			'Currency label override'          => 'برچسب واحد پول',
			'Optional. For example "تومان". Leave empty to use the WooCommerce format.' => 'اختیاری. مثلاً «تومان». برای استفاده از قالب ووکامرس خالی بگذارید.',
			'Search results per reply'         => 'تعداد نتایج جستجو در هر پاسخ',
			'Gallery images per reply'         => 'تعداد تصاویر گالری در هر پاسخ',
			'Cart lifetime (hours)'            => 'عمر سبد خرید (ساعت)',
			'Checkout'                         => 'تسویه حساب',
			'Collect delivery details'         => 'دریافت اطلاعات ارسال',
			'Ask for name, mobile, city, address and postcode before creating the order.' => 'پیش از ساخت سفارش، نام، موبایل، شهر، آدرس و کد پستی از مشتری پرسیده شود.',
			'Support contact'                  => 'راه‌های ارتباط با پشتیبانی',
			'Support phone number'             => 'شماره تماس پشتیبانی',
			'Shown to customers who tap "Contact support".' => 'به مشتریانی که «تماس با پشتیبانی» را می‌زنند نمایش داده می‌شود.',
			'Support chat ID'                  => 'آیدی پشتیبانی در پیام‌رسان',
			'A username on the same platform, e.g. @mystore_support.' => 'یک نام کاربری در همان پلتفرم، مثلاً @mystore_support.',
			'Notifications'                    => 'اعلان‌ها',
			'Notify on payment'                => 'اعلان هنگام پرداخت',
			'Notify on completion'             => 'اعلان هنگام تکمیل سفارش',
			'Notify on cancellation'           => 'اعلان هنگام لغو سفارش',
			'Owner chat ID'                    => 'آیدی چت مدیر',
			'Optional. Receives a message for every order placed through the bot.' => 'اختیاری. برای هر سفارش ثبت‌شده از ربات، پیامی دریافت می‌کند.',
			'Owner platform'                   => 'پلتفرم مدیر',
			'Diagnostics'                      => 'عیب‌یابی',
			'Enable logging'                   => 'فعال‌سازی گزارش‌گیری',
			'Minimum log level'                => 'حداقل سطح گزارش',
			'Debug'                            => 'اشکال‌زدایی',
			'Info'                             => 'اطلاعات',
			'Warning'                          => 'هشدار',
			'Error'                            => 'خطا',
			'Enable'                           => 'فعال',
			'Save settings'                    => 'ذخیرهٔ تنظیمات',

			// Status tab.
			'Environment'                      => 'محیط سرور',
			'WooCommerce'                      => 'ووکامرس',
			'Install and activate WooCommerce.' => 'ووکامرس را نصب و فعال کنید.',
			'PHP version'                      => 'نسخهٔ PHP',
			'PHP 7.4 or newer is required.'    => 'حداقل نسخهٔ ۷.۴ لازم است.',
			'Site over HTTPS'                  => 'سایت روی HTTPS',
			'Both platforms require an HTTPS webhook URL.' => 'هر دو پلتفرم فقط وبهوک HTTPS را می‌پذیرند.',
			'REST API reachable'               => 'دسترسی به REST API',
			'A security plugin or server rule may be blocking the REST API.' => 'احتمالاً یک افزونهٔ امنیتی یا قانون سرور، REST API را مسدود کرده است.',
			'Background response'              => 'پاسخ در پس‌زمینه',
			'Without PHP-FPM the bot still works but replies a little slower.' => 'بدون PHP-FPM ربات کار می‌کند اما کمی کندتر پاسخ می‌دهد.',
			'%s token'                         => 'توکن %s',
			'Not configured.'                  => 'تنظیم نشده است.',
			'Disabled or missing a token.'     => 'غیرفعال است یا توکن ندارد.',
			'Recent activity'                  => 'فعالیت‌های اخیر',
			'No entries yet.'                  => 'هنوز موردی ثبت نشده است.',
			'Time'                             => 'زمان',
			'Level'                            => 'سطح',
			'Message'                          => 'پیام',
			'Clear log buffer'                 => 'پاک‌کردن گزارش‌ها',
			'OK'                               => 'سالم',
			'Attention'                        => 'نیاز به بررسی',

			// AJAX / errors.
			'Working…'                         => 'در حال انجام…',
			'The request could not be completed.' => 'انجام درخواست ممکن نشد.',
			'This invalidates the current webhook URLs. Continue?' => 'با این کار آدرس‌های فعلی وبهوک بی‌اعتبار می‌شوند. ادامه می‌دهید؟',
			'Unknown platform.'                => 'پلتفرم ناشناخته.',
			'Save a valid bot token first.'    => 'ابتدا یک توکن معتبر ذخیره کنید.',
			'Webhook registered successfully with %s.' => 'وبهوک با موفقیت در %s ثبت شد.',
			'Webhook removed.'                 => 'وبهوک حذف شد.',
			'Connected to %1$s as @%2$s.'      => 'اتصال به %1$s با نام کاربری @%2$s برقرار شد.',
			'A new secret was generated. Re-register both webhooks.' => 'کلید جدید ساخته شد. وبهوک‌ها را دوباره ثبت کنید.',
			'You are not allowed to do this.'  => 'شما اجازهٔ انجام این کار را ندارید.',
			'Security check failed. Reload the page and try again.' => 'بررسی امنیتی ناموفق بود. صفحه را نوسازی و دوباره تلاش کنید.',
			'No valid token is configured for %s.' => 'برای %s توکن معتبری تنظیم نشده است.',
			'The messenger API returned an unreadable response.' => 'پاسخ دریافتی از API پیام‌رسان قابل خواندن نبود.',
			'Unknown error'                    => 'خطای ناشناخته',
			'The AI service is not configured.' => 'سرویس هوش مصنوعی پیکربندی نشده است.',
			'The AI service returned an unreadable response.' => 'پاسخ سرویس هوش مصنوعی قابل خواندن نبود.',
			'Unknown AI error'                 => 'خطای ناشناختهٔ هوش مصنوعی',
			'WooCommerce is not active.'       => 'ووکامرس فعال نیست.',
			'The cart is empty.'               => 'سبد خرید خالی است.',
			'None of the cart items can be purchased.' => 'هیچ‌یک از اقلام سبد قابل خرید نیستند.',
			'Repleo Bot requires WooCommerce to be installed and active.' => 'ربات رپلئو به نصب و فعال بودن ووکامرس نیاز دارد.',
			'Repleo Bot requires PHP 7.4 or newer.' => 'ربات رپلئو به PHP نسخهٔ ۷.۴ یا جدیدتر نیاز دارد.',
			'Plugin activation failed'         => 'فعال‌سازی افزونه ناموفق بود',
			'Chat customer'                    => 'مشتری چت',
			'Link'                             => 'لینک',
			'Open link'                        => 'باز کردن لینک',
			'Default'                          => 'پیش‌فرض',

			// Store API / Instagram.
			'Bot link' => 'لینک ربات',
			'Put this link under the product in your channel. One tap starts the bot and opens this product, ready to add to the cart.' => 'این لینک را زیر محصول در کانال خود بگذارید. با یک لمس، ربات استارت می‌شود و همین محصول باز می‌شود، آمادهٔ افزودن به سبد.',
			'Add a bot token and register the webhook, then this link appears here.' => 'توکن ربات را وارد و وب‌هوک را ثبت کنید تا این لینک اینجا ظاهر شود.',
			'When this is on, each customer message the assistant handles is sent to the Repleo service (repleo.app) to generate a reply, together with the chat ID, messenger name, reply language, your store URL and currency. Voice notes and photos are sent too if you enable that option. Nothing is sent while this is off.' => 'وقتی این گزینه روشن است، هر پیام مشتری که دستیار پاسخ می‌دهد به سرویس رپلئو (repleo.app) فرستاده می‌شود تا پاسخ ساخته شود — به‌همراه شناسهٔ چت، نام پیام‌رسان، زبان پاسخ، آدرس فروشگاه و واحد پول شما. اگر گزینهٔ درک صوت و عکس را هم روشن کنید، آن فایل‌ها نیز فرستاده می‌شوند. تا وقتی خاموش است، هیچ چیزی ارسال نمی‌شود.',
			'See the service %1$s and %2$s, and mention this in your own privacy policy.' => '%1$s و %2$s سرویس را ببینید و این موضوع را در سیاست حریم خصوصی سایت خود ذکر کنید.',
			'terms of service' => 'شرایط استفاده',
			'privacy policy' => 'سیاست حریم خصوصی',
			'Testing the connection also saves the token, so there is no need to save the settings first.' => 'زدن «تست اتصال» توکن را هم ذخیره می‌کند، پس لازم نیست اول تنظیمات را ذخیره کنید.',
			'Messages to the customer' => 'پیام‌ها به مشتری',
			'Messages to you' => 'پیام‌ها به شما',
			'When their payment arrives' => 'وقتی پرداختش انجام شد',
			'When their order is completed' => 'وقتی سفارشش تکمیل شد',
			'When their order is cancelled' => 'وقتی سفارشش لغو شد',
			'On every new order' => 'برای هر سفارش تازه',
			'Sends you the full order — items, delivery, total and the customer\'s details — however it was placed.' => 'کل سفارش را برایتان می‌فرستد — اقلام، ارسال، جمع کل و مشخصات مشتری — از هر مسیری که ثبت شده باشد.',
			'Resend the owner alert' => 'ارسال دوبارهٔ اعلان مدیر',
			'Which orders to send' => 'کدام سفارش‌ها ارسال شود',
			'All orders, including those awaiting payment' => 'همهٔ سفارش‌ها، از جمله سفارش‌های در انتظار پرداخت',
			'Only paid orders (processing or completed)' => 'فقط سفارش‌های پرداخت‌شده (در حال انجام یا تکمیل‌شده)',
			'With "Only paid orders", an order that is waiting for payment is sent to you the moment its payment arrives, not when it is placed. Orders that never get paid are not sent at all.' => 'با گزینهٔ «فقط سفارش‌های پرداخت‌شده»، سفارشی که در انتظار پرداخت است همان لحظه‌ای که پرداختش انجام شود برایتان فرستاده می‌شود، نه هنگام ثبت. سفارش‌هایی که هیچ‌وقت پرداخت نشوند اصلاً ارسال نمی‌شوند.',
			'Send a test alert' => 'ارسال پیام آزمایشی',
			'Sends one message now, using the values above, and reports exactly what the messenger answered.' => 'همین حالا یک پیام با مقادیر بالا می‌فرستد و عیناً پاسخ پیام‌رسان را گزارش می‌کند.',
			'Enter a chat ID first. Send /id to your bot to get it.' => 'اول شناسهٔ چت را وارد کنید. برای گرفتنش دستور /id را به ربات خود بفرستید.',
			'That messenger is not one this plugin supports.' => 'این افزونه از این پیام‌رسان پشتیبانی نمی‌کند.',
			'Test alert from your shop. Order notifications will arrive here.' => 'پیام آزمایشی از فروشگاه شما. اعلان سفارش‌ها به همین‌جا می‌آید.',
			'Receives a message for every order, including orders placed on the website. Send /id to your bot to get this number.' => 'برای هر سفارش — از جمله سفارش‌هایی که در خود سایت ثبت می‌شوند — یک پیام دریافت می‌کند. برای گرفتن این شماره، دستور /id را به ربات خود بفرستید.',
			'Understand voice notes and photos' => 'درک پیام صوتی و عکس',
			'Customers can send a voice message or a picture and the assistant will understand it. This costs extra service tokens per message — 100 for a voice note, 200 for an image — so it stays off until you switch it on.' => 'مشتری می‌تواند پیام صوتی یا عکس بفرستد و دستیار آن را می‌فهمد. این کار برای هر پیام توکن اضافه مصرف می‌کند — ۱۰۰ برای صوت و ۲۰۰ برای عکس — پس تا وقتی خودتان روشنش نکنید خاموش می‌ماند.',
			'AI &amp; Instagram' => 'هوش مصنوعی و اینستاگرام',
			'Answer customers everywhere they buy — including Instagram' => 'همه‌جا به مشتری جواب بدهید — از جمله اینستاگرام',
			'Your bot already takes orders on Bale and Telegram. Connect Repleo and it also answers the questions that arrive around them — price, stock, delivery time, order status — in Persian, Arabic or English, at any hour, without you typing.' => 'ربات شما همین حالا در بله و تلگرام سفارش می‌گیرد. با اتصال رپلئو، به پرسش‌هایی که دور همان سفارش‌ها می‌چرخد هم جواب می‌دهد — قیمت، موجودی، زمان ارسال، وضعیت سفارش — به فارسی، عربی یا انگلیسی، هر ساعتی از شبانه‌روز، بدون اینکه شما تایپ کنید.',
			'And it opens the one channel WooCommerce cannot reach on its own: your Instagram direct messages, where the whole purchase now happens without the customer ever leaving the chat.' => 'و کانالی را باز می‌کند که ووکامرس به‌تنهایی نمی‌تواند به آن برسد: دایرکت اینستاگرام شما، جایی که حالا کل فرآیند خرید بدون خارج شدن مشتری از چت انجام می‌شود.',
			'Sells inside Instagram DMs' => 'در دایرکت اینستاگرام می‌فروشد',
			'Product cards, cart and payment link arrive in the direct message itself. No bot token, and it works even where Instagram is blocked.' => 'کارت محصول، سبد خرید و لینک پرداخت داخل خود دایرکت می‌آید. توکن رباتی لازم نیست و حتی وقتی اینستاگرام فیلتر است کار می‌کند.',
			'Sell on Instagram — inside the direct message' => 'در اینستاگرام بفروشید — داخل خود دایرکت',
			'Most shops answer Instagram by hand, then send the customer a link and hope they come back. Most do not. With Repleo connected, the customer never leaves the chat: they ask, they see the product card, they add it to their order, and they get a payment link — all inside the DM.' => 'بیشتر فروشگاه‌ها دایرکت اینستاگرام را دستی جواب می‌دهند، بعد لینک سایت را می‌فرستند و امید دارند مشتری برگردد. بیشترشان برنمی‌گردند. با اتصال رپلئو، مشتری اصلاً از چت خارج نمی‌شود: می‌پرسد، کارت محصول را می‌بیند، به سفارشش اضافه می‌کند و لینک پرداخت می‌گیرد — همه در دایرکت.',
			'Product cards with photo, price and stock, pulled live from this shop.' => 'کارت محصول با عکس، قیمت و موجودی، مستقیم از همین فروشگاه.',
			'An "Add to order" button in the message itself, and a cart that survives between conversations.' => 'دکمهٔ «افزودن به سفارش» در خود پیام، و سبد خریدی که بین گفتگوها باقی می‌ماند.',
			'Saved delivery details, a confirmation step, and a real WooCommerce order with a payment link.' => 'آدرس ذخیره‌شده، مرحلهٔ تأیید، و یک سفارش واقعی ووکامرس با لینک پرداخت.',
			'Automatic replies to comments on your posts, turned into a direct message.' => 'پاسخ خودکار به کامنت‌های پست‌هایتان، که به دایرکت تبدیل می‌شود.',
			'No bot token to paste, and it keeps working from a shop hosted where Instagram is blocked.' => 'توکن رباتی برای وارد کردن لازم نیست، و روی فروشگاهی که اینستاگرام برایش فیلتر است هم کار می‌کند.',
			'Instagram cannot be connected from this screen: there is no token to paste, and Meta only delivers messages to Repleo. You link your account once inside the Repleo dashboard, using the same account this token belongs to, and orders then land in WooCommerce exactly like a Telegram order.' => 'اینستاگرام از این صفحه وصل نمی‌شود: توکنی برای وارد کردن وجود ندارد و متا پیام‌ها را فقط به رپلئو تحویل می‌دهد. یک بار اکانتتان را در پنل رپلئو و با همان حسابی که این توکن به آن تعلق دارد وصل می‌کنید، و از آن پس سفارش‌ها دقیقاً مثل یک سفارش تلگرام در ووکامرس ثبت می‌شوند.',
			'Connect your Instagram account' => 'اتصال اکانت اینستاگرام',
			'Allow Repleo to reach this shop' => 'اجازهٔ دسترسی رپلئو به این فروشگاه',
			'Endpoint' => 'آدرس سرویس',
			'Status' => 'وضعیت',
			'Waiting for a service token above.' => 'در انتظار توکن سرویس در بخش بالا.',
			'Switched off.' => 'خاموش است.',
			'Connected — last request %s ago.' => 'متصل — آخرین درخواست %s پیش.',
			'Ready. No request received yet.' => 'آماده است. هنوز درخواستی دریافت نشده.',
			'Repleo discovers this automatically. Shown here for support and debugging.' => 'رپلئو این آدرس را خودکار پیدا می‌کند. اینجا فقط برای پشتیبانی و عیب‌یابی نشان داده شده است.',
			'Requests are accepted only when signed with your service token, must carry a timestamp no older than five minutes, and each signature works once. Product data leaves this site only in response to such a request.' => 'درخواست‌ها فقط وقتی پذیرفته می‌شوند که با توکن سرویس شما امضا شده باشند، زمانی کمتر از پنج دقیقه داشته باشند، و هر امضا تنها یک بار کار می‌کند. اطلاعات محصولات فقط در پاسخ به چنین درخواستی از این سایت خارج می‌شود.',
			'Required for Instagram and any other channel Repleo delivers on your behalf. Turning this off stops those channels; Bale and Telegram keep working.' => 'برای اینستاگرام و هر کانال دیگری که رپلئو از طرف شما پاسخ می‌دهد لازم است. با خاموش کردن آن، این کانال‌ها متوقف می‌شوند؛ بله و تلگرام به کار خود ادامه می‌دهند.',
			'Off by default. When on, Repleo (https://repleo.app), using your token, can search your products, manage the chat cart and create orders for customers who message you on Instagram and other channels Repleo delivers on your behalf; for those orders it receives the delivery details the customer typed in the chat. Required for Instagram. Turning this off stops those channels; Bale and Telegram keep working.' => 'به‌طور پیش‌فرض خاموش است. وقتی روشن باشد، رپلئو (https://repleo.app) با توکن شما می‌تواند محصولات را جستجو کند، سبد خرید چت را مدیریت کند و برای مشتریانی که در اینستاگرام و کانال‌های دیگر رپلئو پیام می‌دهند سفارش ثبت کند؛ برای این سفارش‌ها اطلاعات ارسالی که مشتری در چت نوشته به رپلئو می‌رسد. برای اینستاگرام لازم است. با خاموش کردن آن این کانال‌ها متوقف می‌شوند؛ بله و تلگرام به کار خود ادامه می‌دهند.',
			'The store connection is switched off on this site.' => 'اتصال فروشگاه روی این سایت خاموش است.',
			'Too many store requests. Try again shortly.' => 'تعداد درخواست‌های فروشگاه زیاد است. کمی بعد دوباره تلاش کنید.',
			'This request could not be authenticated.' => 'این درخواست احراز هویت نشد.',
			'WooCommerce is not active on this site.' => 'ووکامرس روی این سایت فعال نیست.',
			'No search term was supplied.' => 'عبارت جستجویی ارسال نشد.',
			'That product no longer exists.' => 'این محصول دیگر وجود ندارد.',
			'That category no longer exists.' => 'این دسته‌بندی دیگر وجود ندارد.',
			'This product has options; add one of its variations instead.' => 'این محصول مدل‌های مختلف دارد؛ یکی از مدل‌هایش را اضافه کنید.',
			'That phone number is not valid.' => 'این شمارهٔ تماس معتبر نیست.',
			'No such order.' => 'چنین سفارشی وجود ندارد.',
			'The store could not complete that request.' => 'فروشگاه نتوانست این درخواست را انجام دهد.',
			'A chat id is required for this action.' => 'برای این دستور، شناسهٔ گفتگو لازم است.',
			'Unknown store action.' => 'دستور نامشخص فروشگاه.',

			// Product sync & site chat (merged from the Smart Sync plugin).
			'Product sync & site chat' => 'همگام‌سازی محصولات و چت سایت',
			'WhatsApp order updates'   => 'اعلان واتس‌اپ سفارش',
			'Product sync' => 'همگام‌سازی محصولات',
			'The old "Repleo Smart Sync" plugin is still active; deactivate it.' => 'افزونهٔ قدیمی «Repleo Smart Sync» هنوز فعال است؛ آن را غیرفعال کنید.',
			'Not run yet.' => 'هنوز اجرا نشده.',
			'No Repleo token yet — enter it on the AI tab.' => 'هنوز توکن رپلئو وارد نشده — آن را در تب هوش مصنوعی وارد کنید.',
			'The last sync failed.' => 'آخرین همگام‌سازی ناموفق بود.',

			// One token for the assistant and the product sync.
			'The same token is used for the product sync, order status updates and the site chat widget, so there is no need to enter it anywhere else. Saving or testing it only connects your account: nothing is sent until you switch those features on, on the "Product sync & site chat" tab.' => 'همین توکن برای همگام‌سازی محصولات، ارسال وضعیت سفارش‌ها و ویجت چت سایت هم استفاده می‌شود و لازم نیست جای دیگری واردش کنید. ذخیره یا تست آن فقط حساب را وصل می‌کند؛ تا وقتی آن قابلیت‌ها را در تب «همگام‌سازی محصولات و چت سایت» روشن نکنید چیزی فرستاده نمی‌شود.',
			'Issued when you register at %s.' => 'پس از ثبت‌نام در %s صادر می‌شود.',
			'Connected to Repleo as %s.' => 'اتصال به رپلئو برقرار شد (حساب: %s).',
			'Syncing your products with Repleo…' => 'در حال همگام‌سازی محصولات با رپلئو…',
			'Products are already in sync with Repleo.' => 'محصولات از قبل با رپلئو همگام هستند.',
			'Products synced with Repleo: %s sent.' => 'محصولات با رپلئو همگام شد: %s مورد ارسال شد.',
			'A product sync is already running; it will finish in the background.' => 'یک همگام‌سازی محصولات همین حالا در حال اجراست و در پس‌زمینه تمام می‌شود.',
			'WooCommerce is not active, so there are no products to sync.' => 'ووکامرس فعال نیست، پس محصولی برای همگام‌سازی وجود ندارد.',
			'There are no published products to sync yet.' => 'هنوز محصول منتشرشده‌ای برای همگام‌سازی وجود ندارد.',
			'The product sync did not go through. It will be retried automatically; you can also run it from the Product sync tab.' => 'همگام‌سازی محصولات انجام نشد. خودکار دوباره امتحان می‌شود؛ از تب همگام‌سازی محصولات هم می‌توانید اجرایش کنید.',
			// Strings that had no Persian text before 4.0.1.
			'%s messages in a single week. That is past the point where replying by hand is realistic. Repleo AI answers them around the clock.' => '%s پیام در یک هفته. این حجم دیگر با پاسخ دستی جواب نمی‌دهد. هوش مصنوعی رپلئو شبانه‌روز به آن‌ها پاسخ می‌دهد.',
			'%s messages in one week. At this size, automatic support stops being a nice-to-have.' => '%s پیام در یک هفته. در این حجم، پشتیبانی خودکار دیگر یک امکان اضافه نیست؛ یک ضرورت است.',
			'%s messages in seven days. Answering those by hand is hours of your week — Repleo AI can handle the repeats: price, stock, order status.' => '%s پیام در هفت روز. پاسخ دستی به این‌ها ساعت‌ها از هفتهٔ شما را می‌گیرد — هوش مصنوعی رپلئو پرسش‌های تکراری مثل قیمت، موجودی و وضعیت سفارش را جواب می‌دهد.',
			'%s messages this week — your shop is picking up. Automate the replies before the volume outgrows you.' => '%s پیام در این هفته — فروشگاهتان رونق گرفته. پیش از آنکه حجم پیام‌ها از توانتان بیشتر شود، پاسخ‌ها را خودکار کنید.',
			'Your bot handled %s messages this week. Growth means more questions; Repleo AI multiplies how many you can answer.' => 'ربات شما این هفته به %s پیام رسیدگی کرد. رشد یعنی سؤال‌های بیشتر؛ هوش مصنوعی رپلئو توان پاسخ‌گویی شما را چند برابر می‌کند.',
			'Your bot received %s customer messages this week. Did you know it could answer most of them itself?' => 'ربات شما این هفته %s پیام از مشتریان دریافت کرد. می‌دانستید می‌تواند بیشتر آن‌ها را خودش جواب دهد؟',
			'Ask for an email address' => 'پرسیدن آدرس ایمیل',
			'Without it WooCommerce cannot email the customer at all — no order confirmation, and no download links on a downloadable product.' => 'بدون ایمیل، ووکامرس هیچ ایمیلی برای مشتری نمی‌فرستد — نه تأیید سفارش و نه لینک دانلود محصولات دانلودی.',
			'No bot token is set for %s, so nothing can be sent from it.' => 'برای %s توکن ربات تنظیم نشده، پس چیزی از آن ارسال نمی‌شود.',
			'Sent. Check %s — if nothing arrived, the chat ID belongs to a different bot.' => 'ارسال شد. %s را ببینید — اگر پیامی نرسید، این شناسهٔ گفتگو مال ربات دیگری است.',
			'Optional. For example "$". Leave empty to use the WooCommerce format.' => 'اختیاری. مثلاً «$». خالی بگذارید تا قالب ووکامرس استفاده شود.',
			'Optional. For example "درهم". Leave empty to use the WooCommerce format.' => 'اختیاری. مثلاً «تومان». خالی بگذارید تا قالب ووکامرس استفاده شود.',
			'Show brand buttons after a category is picked. Detected taxonomy: %s' => 'پس از انتخاب دسته، دکمهٔ برندها نمایش داده شود. طبقه‌بندی شناسایی‌شده: %s',
			'The second reminder is set to %1$d minutes, but a cart is discarded after %2$d hours — it will never be sent. Raise the cart lifetime below, or lower this delay.' => 'یادآوری دوم روی %1$d دقیقه تنظیم شده، ولی سبد خرید بعد از %2$d ساعت پاک می‌شود — پس هیچ‌وقت ارسال نمی‌شود. ماندگاری سبد را در پایین بیشتر کنید یا این زمان را کمتر کنید.',
			'That email address is not valid.' => 'این آدرس ایمیل معتبر نیست.',
			'That file is too large to process.' => 'این فایل برای پردازش بیش از حد بزرگ است.',
			'That messenger is not configured on this site.' => 'این پیام‌رسان روی این سایت تنظیم نشده است.',
			'That platform cannot be delivered from this site.' => 'از این سایت نمی‌توان به این پلتفرم پیام فرستاد.',
			'The file could not be downloaded.' => 'فایل دانلود نشد.',
			'The messenger did not return a file path.' => 'پیام‌رسان مسیر فایل را برنگرداند.',
			'There is nothing to deliver.' => 'چیزی برای ارسال وجود ندارد.',
			'No file id was supplied.' => 'شناسهٔ فایل ارسال نشده است.',
		);

		return self::$map;
	}
}
