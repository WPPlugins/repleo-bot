<?php
/**
 * WhatsApp order updates (international build).
 *
 * Carried over from the standalone "Repleo WooCommerce Smart Sync" plugin
 * (2.1.0, international build) with the same behaviour, the same options
 * (repleo_wa_enable, repleo_wa_map), the same transient and the same requests
 * to Repleo (repleo/woo_wa.php). A shop moving from that plugin keeps its
 * templates and mapping.
 *
 * Consent: the checkbox at checkout is always shown and never ticked in
 * advance. The buyer's answer is stored under this plugin's own order meta
 * key (CONSENT_META), and a message goes only to an order whose value there
 * is exactly 'yes'. Consent records of older versions and of the old sync
 * plugin (_repleo_wa_optin, where the box could be ticked in advance) are
 * not trusted, so orders placed before this version get no messages.
 *
 * Only the shell changed: the page lives on its own tab of the Repleo Bot
 * screen, and it runs only while the old sync plugin is inactive — that
 * plugin would otherwise send every WhatsApp update a second time.
 *
 * Every function body below is the original, renamed only (repleo_wa_x() →
 * self::x(), repleo_get_text() → self::t()).
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Files, WordPress.WhiteSpace, Generic.WhiteSpace, Squiz, PEAR, Universal, Generic.Formatting, Generic.ControlStructures, WordPress.Arrays, NormalizedArrays, WordPress.NamingConventions.ValidVariableName -- formatting only: kept byte-for-byte with the original plugin.

class Repleo_Bot_Sync_Whatsapp {

    /** Repleo endpoint (same as the original plugin). */
    const ENDPOINT = 'https://repleo.app/repleo/woo_wa.php';

    /** Settings-screen tab. */
    const TAB = 'whatsapp';

    /** Order meta holding the buyer's own answer to the consent checkbox. */
    const CONSENT_META = '_repleo_bot_wa_consent';

    /** The page slug of the original plugin (old bookmarks land on the tab). */
    const OLD_PAGE = 'repleo-wa-templates';

    /**
     * Register the hooks (same hooks and priorities as the original plugin).
     */
    public static function register() {
        add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'optin_field' ) );
        add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_optin' ) );
        // Priority 20: after the order sync (10), which stays untouched.
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_change' ), 20, 4 );
    }

    /**
     * URL of this tab.
     *
     * @return string
     */
    public static function tab_url() {
        return admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=' . self::TAB );
    }

    /**
     * URL of the product-sync tab (the original page's "back to settings").
     *
     * @return string
     */
    public static function sync_tab_url() {
        return admin_url( 'admin.php?page=' . Repleo_Bot_Admin_Admin::MENU_SLUG . '&tab=' . Repleo_Bot_Sync_Settings::TAB );
    }

    /**
     * Number of statuses linked to a template (for the card on the sync tab).
     *
     * @return int
     */
    public static function mapped_count() {
        $n = 0;
        foreach ( self::map() as $cfg ) { if ( ! empty( $cfg['template'] ) ) { $n++; } }
        return $n;
    }

    /**
     * Texts, picked by the admin's language exactly like the original plugin.
     *
     * @param string $key Text key.
     * @return string
     */
    public static function t( $key ) {
        static $translations = null;
        if ( null === $translations ) {
            $translations = array (
          'fa' => 
          array (
            'btn_save' => 'ذخیره تنظیمات',
            'msg_saved' => 'تنظیمات ذخیره شد.',
            'wa_card_desc' => 'با هر تغییر وضعیت سفارش، یک تمپلیت تأییدشدهٔ واتس‌اپ برای مشتری می‌رود و در پنل گفتگوهای رپلئو هم ثبت می‌شود.',
            'wa_card_btn' => 'تنظیم اعلان‌های واتس‌اپ',
            'wa_card_active' => 'برای %d وضعیت سفارش تنظیم شده است.',
            'wa_card_nomap' => 'روشن است ولی هنوز هیچ وضعیتی به تمپلیت وصل نشده — پس چیزی ارسال نمی‌شود.',
            'wa_on' => 'روشن',
            'wa_off' => 'خاموش',
            'wa_stat_state' => 'وضعیت',
            'wa_stat_wa' => 'واتس‌اپ رسمی',
            'wa_stat_approved' => 'تمپلیت تأییدشده',
            'wa_stat_mapped' => 'وضعیت‌های وصل‌شده',
            'wa_connected' => 'وصل',
            'wa_not_connected' => 'وصل نیست',
            'wa_pending_short' => 'در انتظار',
            'wa_settings_sub' => 'تا وقتی این را روشن نکنید هیچ پیامی از سایت نمی‌رود.',
            'wa_map_sub' => 'برای هر وضعیت، یک تمپلیت انتخاب کنید و مشخص کنید هر متغیر چه داده‌ای بگیرد.',
            'wa_list_sub' => 'همان تمپلیت‌هایی که در حساب واتس‌اپ رسمی شما هستند. تا وقتی متا تأیید نکند قابل استفاده نیستند.',
            'wa_not_official_hint' => 'در پنل رپلئو، بخش کانال‌ها، واتس‌اپ رسمی را وصل کنید.',
            'wa_off_hint' => 'اعلان‌های واتس‌اپ خاموش است و تا روشنش نکنید هیچ چیزی از این صفحه به رپلئو فرستاده نمی‌شود. برای دیدن تمپلیت‌ها، آن را روشن و ذخیره کنید.',
            'wa_back' => 'بازگشت به تنظیمات',
            'wa_page_title' => 'اعلان واتس‌اپ سفارش',
            'wa_menu_title' => 'واتس‌اپ سفارش‌ها',
            'wa_intro' => 'با هر تغییر وضعیت سفارش، یک تمپلیت تأییدشدهٔ واتس‌اپ برای مشتری فرستاده می‌شود. پیام در پنل گفتگوهای رپلئو هم ثبت می‌شود و اگر مشتری جواب بدهد، دستیار هوشمند خودش ادامه می‌دهد.',
            'wa_sec_settings' => 'تنظیمات',
            'wa_sec_map' => 'کدام وضعیت، کدام تمپلیت',
            'wa_sec_list' => 'تمپلیت‌های شما',
            'wa_sec_new' => 'ساخت تمپلیت تازه',
            'wa_enable' => 'فعال‌سازی',
            'wa_enable_desc' => 'ارسال اعلان واتس‌اپ با تغییر وضعیت سفارش',
            'wa_optin' => 'رضایت مشتری',
            'wa_optin_desc' => 'در صفحهٔ تسویه یک چک‌باکس رضایت بدون تیک نشان داده می‌شود. فقط برای خریدارانی که خودشان تیک بزنند پیام واتس‌اپ فرستاده می‌شود. (این چک‌باکس در فرم تسویهٔ کلاسیک ووکامرس نمایش داده می‌شود؛ سفارش بدون رضایت هیچ پیامی نمی‌گیرد.)',
            'wa_data_desc' => 'برای هر پیام، شمارهٔ تلفن صورت‌حساب و نام خریدار، شماره و وضعیت سفارش و متغیرهایی که برای تمپلیت انتخاب کرده‌اید به https://repleo.app فرستاده می‌شود و رپلئو پیام را از حساب واتس‌اپ رسمی متصل شما ارسال می‌کند.',
            'wa_optin_label' => 'وضعیت سفارشم را در واتس‌اپ دریافت کنم',
            'wa_col_status' => 'وضعیت سفارش',
            'wa_col_template' => 'تمپلیت',
            'wa_col_vars' => 'متغیرها، به ترتیب',
            'wa_col_name' => 'نام',
            'wa_col_lang' => 'زبان',
            'wa_col_state' => 'وضعیت تأیید',
            'wa_col_cat' => 'دسته',
            'wa_col_body' => 'متن',
            'wa_col_header' => 'سرتیتر',
            'wa_col_footer' => 'پاورقی',
            'wa_none' => '— هیچ‌کدام —',
            'wa_vars_short' => 'متغیر',
            'wa_need_vars' => 'این تمپلیت %d متغیر دارد؛ دقیقاً همان تعداد را به ترتیب انتخاب کنید.',
            'wa_pick_data' => 'کدام داده؟',
            'wa_no_vars' => 'این تمپلیت متغیری ندارد.',
            'wa_no_approved' => 'هنوز تمپلیت تأییدشده‌ای ندارید. پایین‌تر یکی بسازید و منتظر تأیید متا بمانید.',
            'wa_no_templates' => 'تمپلیتی پیدا نشد.',
            'wa_refresh' => 'به‌روزرسانی فهرست',
            'wa_create' => 'ارسال برای تأیید متا',
            'wa_created' => 'تمپلیت ساخته شد و در انتظار تأیید متاست.',
            'wa_create_failed' => 'ساخت تمپلیت ناموفق بود.',
            'wa_new_desc' => 'متن باید ثابت باشد؛ جاهای متغیر را با {{1}}، {{2}} و … بگذارید. تأیید متا از چند دقیقه تا ۲۴ ساعت طول می‌کشد.',
            'wa_name_rule' => 'فقط حروف کوچک انگلیسی، رقم و زیرخط.',
            'wa_cat_hint' => 'اعلان سفارش معمولاً UTILITY است و ارزان‌تر. اگر کد تخفیف بگذارید متا خودش آن را MARKETING می‌کند.',
            'wa_body_ph' => 'سلام {{1}}، سفارش {{2}} شما ثبت شد.',
            'wa_body_hint' => 'حداکثر ۱۰۲۴ کاراکتر. متغیر در سرتیتر پذیرفته نمی‌شود.',
            'wa_err_token' => 'توکن رپلئو تنظیم نشده یا معتبر نیست.',
            'wa_err_server' => 'پاسخ سرور رپلئو قابل خواندن نبود.',
            'wa_err_perm' => 'دسترسی ندارید.',
            'wa_not_official' => 'واتس‌اپ رسمی در پنل رپلئو وصل نیست. این بخش فقط با واتس‌اپ رسمی کار می‌کند.',
            'wa_order_note' => 'اعلان واتس‌اپ با تمپلیت «%1$s» برای وضعیت «%2$s» فرستاده شد.',
            'wa_var_order' => 'شمارهٔ سفارش',
            'wa_var_name' => 'نام مشتری',
            'wa_var_total' => 'مبلغ',
            'wa_var_status' => 'وضعیت',
            'wa_var_date' => 'تاریخ',
            'wa_var_shop' => 'نام فروشگاه',
            'wa_var_tracking' => 'کد رهگیری',
            'wa_var_items' => 'تعداد اقلام',
          ),
          'en' => 
          array (
            'btn_save' => 'Save Settings',
            'msg_saved' => 'Settings saved.',
            'wa_card_desc' => 'When an order changes status, an approved WhatsApp template goes to the customer and is recorded in your Repleo chats.',
            'wa_card_btn' => 'Set up WhatsApp updates',
            'wa_card_active' => 'Configured for %d order statuses.',
            'wa_card_nomap' => 'It is on, but no status is linked to a template yet — so nothing is sent.',
            'wa_on' => 'On',
            'wa_off' => 'Off',
            'wa_stat_state' => 'State',
            'wa_stat_wa' => 'Official WhatsApp',
            'wa_stat_approved' => 'Approved templates',
            'wa_stat_mapped' => 'Statuses mapped',
            'wa_connected' => 'Connected',
            'wa_not_connected' => 'Not connected',
            'wa_pending_short' => 'pending',
            'wa_settings_sub' => 'Nothing is sent from your website until you switch this on.',
            'wa_map_sub' => 'Pick a template for each status, then say what data each variable should carry.',
            'wa_list_sub' => 'These are the templates on your official WhatsApp account. They cannot be used until Meta approves them.',
            'wa_not_official_hint' => 'Connect official WhatsApp in the Channels section of your Repleo panel.',
            'wa_off_hint' => 'WhatsApp updates are off, and nothing is sent to Repleo from this page until you switch them on. Switch them on and save to load your templates.',
            'wa_back' => 'Back to settings',
            'wa_page_title' => 'WhatsApp order updates',
            'wa_menu_title' => 'WhatsApp orders',
            'wa_intro' => 'When an order changes status, an approved WhatsApp template is sent to the customer. The message is also recorded in your Repleo chats, and if the customer replies your AI assistant takes over.',
            'wa_sec_settings' => 'Settings',
            'wa_sec_map' => 'Which status sends which template',
            'wa_sec_list' => 'Your templates',
            'wa_sec_new' => 'Create a template',
            'wa_enable' => 'Enable',
            'wa_enable_desc' => 'Send a WhatsApp update when an order changes status',
            'wa_optin' => 'Customer consent',
            'wa_optin_desc' => 'An unticked consent checkbox is shown at checkout. Only buyers who tick it themselves get WhatsApp messages. (The checkbox appears on the classic WooCommerce checkout form; an order without consent gets no message.)',
            'wa_data_desc' => 'For each message, the buyer\'s billing phone number and name, the order number and status, and the template values you picked are sent to https://repleo.app, which sends the message from your connected official WhatsApp account.',
            'wa_optin_label' => 'Send me order updates on WhatsApp',
            'wa_col_status' => 'Order status',
            'wa_col_template' => 'Template',
            'wa_col_vars' => 'Variables, in order',
            'wa_col_name' => 'Name',
            'wa_col_lang' => 'Language',
            'wa_col_state' => 'Approval',
            'wa_col_cat' => 'Category',
            'wa_col_body' => 'Body',
            'wa_col_header' => 'Header',
            'wa_col_footer' => 'Footer',
            'wa_none' => '— none —',
            'wa_vars_short' => 'vars',
            'wa_need_vars' => 'This template has %d variables; pick exactly that many, in order.',
            'wa_pick_data' => 'which data?',
            'wa_no_vars' => 'This template has no variables.',
            'wa_no_approved' => 'You have no approved templates yet. Create one below and wait for Meta to review it.',
            'wa_no_templates' => 'No templates found.',
            'wa_refresh' => 'Refresh list',
            'wa_create' => 'Submit to Meta',
            'wa_created' => 'Template created and waiting for Meta approval.',
            'wa_create_failed' => 'Could not create the template.',
            'wa_new_desc' => 'The text is fixed; use {{1}}, {{2}} and so on for the parts that change. Meta review takes minutes to 24 hours.',
            'wa_name_rule' => 'Lowercase letters, digits and underscores only.',
            'wa_cat_hint' => 'An order update is usually UTILITY, which is cheaper. Add a discount code and Meta will reclassify it as MARKETING.',
            'wa_body_ph' => 'Hi {{1}}, your order {{2}} is confirmed.',
            'wa_body_hint' => 'Up to 1024 characters. A variable in the header is not accepted.',
            'wa_err_token' => 'The Repleo token is missing or not valid.',
            'wa_err_server' => 'The Repleo server response could not be read.',
            'wa_err_perm' => 'You do not have permission.',
            'wa_not_official' => 'Official WhatsApp is not connected in Repleo. This section only works with official WhatsApp.',
            'wa_order_note' => 'WhatsApp update sent with template "%1$s" for status "%2$s".',
            'wa_var_order' => 'Order number',
            'wa_var_name' => 'Customer name',
            'wa_var_total' => 'Total',
            'wa_var_status' => 'Status',
            'wa_var_date' => 'Date',
            'wa_var_shop' => 'Shop name',
            'wa_var_tracking' => 'Tracking code',
            'wa_var_items' => 'Item count',
          ),
          'ar' => 
          array (
            'btn_save' => 'حفظ الإعدادات',
            'msg_saved' => 'تم الحفظ.',
            'wa_card_desc' => 'عند تغيّر حالة الطلب يُرسل قالب واتساب معتمد للعميل ويُسجَّل في محادثات ريبليو.',
            'wa_card_btn' => 'إعداد إشعارات واتساب',
            'wa_card_active' => 'مضبوط لـ %d من حالات الطلب.',
            'wa_card_nomap' => 'مفعّل لكن لم تُربط أي حالة بقالب — لذا لا يُرسل شيء.',
            'wa_on' => 'مفعّل',
            'wa_off' => 'متوقف',
            'wa_stat_state' => 'الحالة',
            'wa_stat_wa' => 'واتساب الرسمي',
            'wa_stat_approved' => 'قوالب معتمدة',
            'wa_stat_mapped' => 'الحالات المربوطة',
            'wa_connected' => 'متصل',
            'wa_not_connected' => 'غير متصل',
            'wa_pending_short' => 'قيد المراجعة',
            'wa_settings_sub' => 'لن تُرسل أي رسالة من موقعك حتى تُفعّل هذا.',
            'wa_map_sub' => 'اختر قالباً لكل حالة، ثم حدّد البيانات التي يحملها كل متغير.',
            'wa_list_sub' => 'هذه قوالب حسابك على واتساب الرسمي. لا يمكن استخدامها قبل اعتماد ميتا.',
            'wa_not_official_hint' => 'اربط واتساب الرسمي من قسم القنوات في لوحة ريبليو.',
            'wa_off_hint' => 'تحديثات واتساب متوقفة، ولا يُرسل شيء إلى ريبليو من هذه الصفحة حتى تفعّلها. فعّلها واحفظ لعرض القوالب.',
            'wa_back' => 'العودة إلى الإعدادات',
            'wa_page_title' => 'إشعارات واتساب للطلبات',
            'wa_menu_title' => 'واتساب الطلبات',
            'wa_intro' => 'عند تغيّر حالة الطلب يُرسل قالب واتساب معتمد للعميل. تُسجّل الرسالة أيضاً في محادثات ريبليو، وإن رد العميل يتولى المساعد الذكي المتابعة.',
            'wa_sec_settings' => 'الإعدادات',
            'wa_sec_map' => 'أي حالة ترسل أي قالب',
            'wa_sec_list' => 'قوالبك',
            'wa_sec_new' => 'إنشاء قالب',
            'wa_enable' => 'تفعيل',
            'wa_enable_desc' => 'إرسال إشعار واتساب عند تغيّر حالة الطلب',
            'wa_optin' => 'موافقة العميل',
            'wa_optin_desc' => 'يظهر في صفحة الدفع مربع موافقة غير محدد. لا تُرسل رسائل واتساب إلا للمشترين الذين يحددونه بأنفسهم. (يظهر المربع في نموذج الدفع الكلاسيكي لووكومرس؛ الطلب بدون موافقة لا يتلقى أي رسالة.)',
            'wa_data_desc' => 'لكل رسالة يُرسل رقم هاتف الفوترة واسم المشتري ورقم الطلب وحالته وقيم القالب التي اخترتها إلى https://repleo.app، الذي يرسل الرسالة من حساب واتساب الرسمي المتصل.',
            'wa_optin_label' => 'أرسلوا لي تحديثات الطلب على واتساب',
            'wa_col_status' => 'حالة الطلب',
            'wa_col_template' => 'القالب',
            'wa_col_vars' => 'المتغيرات بالترتيب',
            'wa_col_name' => 'الاسم',
            'wa_col_lang' => 'اللغة',
            'wa_col_state' => 'الاعتماد',
            'wa_col_cat' => 'الفئة',
            'wa_col_body' => 'النص',
            'wa_col_header' => 'العنوان',
            'wa_col_footer' => 'التذييل',
            'wa_none' => '— لا شيء —',
            'wa_vars_short' => 'متغير',
            'wa_need_vars' => 'هذا القالب فيه %d متغيرات؛ اختر العدد نفسه بالترتيب.',
            'wa_pick_data' => 'أي بيانات؟',
            'wa_no_vars' => 'هذا القالب بلا متغيرات.',
            'wa_no_approved' => 'لا توجد قوالب معتمدة بعد. أنشئ واحداً أدناه وانتظر مراجعة ميتا.',
            'wa_no_templates' => 'لم يتم العثور على قوالب.',
            'wa_refresh' => 'تحديث القائمة',
            'wa_create' => 'إرسال إلى ميتا',
            'wa_created' => 'أُنشئ القالب وهو بانتظار اعتماد ميتا.',
            'wa_create_failed' => 'تعذر إنشاء القالب.',
            'wa_new_desc' => 'النص ثابت؛ استخدم {{1}} و{{2}} للأجزاء المتغيرة. تستغرق مراجعة ميتا من دقائق إلى ٢٤ ساعة.',
            'wa_name_rule' => 'أحرف إنجليزية صغيرة وأرقام وشرطة سفلية فقط.',
            'wa_cat_hint' => 'إشعار الطلب عادةً UTILITY وهو أرخص. إن أضفت كود خصم ستعيد ميتا تصنيفه إلى MARKETING.',
            'wa_body_ph' => 'مرحباً {{1}}، تم تأكيد طلبك {{2}}.',
            'wa_body_hint' => 'حتى ١٠٢٤ حرفاً. لا يُقبل متغير في العنوان.',
            'wa_err_token' => 'رمز ريبليو مفقود أو غير صالح.',
            'wa_err_server' => 'تعذرت قراءة رد خادم ريبليو.',
            'wa_err_perm' => 'ليس لديك صلاحية.',
            'wa_not_official' => 'واتساب الرسمي غير متصل في ريبليو. هذا القسم يعمل مع واتساب الرسمي فقط.',
            'wa_order_note' => 'أُرسل إشعار واتساب بالقالب «%1$s» للحالة «%2$s».',
            'wa_var_order' => 'رقم الطلب',
            'wa_var_name' => 'اسم العميل',
            'wa_var_total' => 'الإجمالي',
            'wa_var_status' => 'الحالة',
            'wa_var_date' => 'التاريخ',
            'wa_var_shop' => 'اسم المتجر',
            'wa_var_tracking' => 'رمز التتبع',
            'wa_var_items' => 'عدد الأصناف',
          ),
        );
        }
        $locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
        $lang = 'en';
        if ( strpos( $locale, 'fa' ) === 0 ) $lang = 'fa';
        elseif ( strpos( $locale, 'ar' ) === 0 ) $lang = 'ar';
        return isset( $translations[$lang][$key] ) ? $translations[$lang][$key] : ( isset( $translations['en'][$key] ) ? $translations['en'][$key] : $key );
    }

    /**
     * The tab body (rendered outside the main settings form, because the
     * page has its own forms). While the old plugin is active it owns this.
     */
    public static function render_tab() {
        if ( Repleo_Bot_Sync_Module::legacy_active() ) {
            echo '<div class="repleo-bot-card">';
            echo '<h2>' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_title' ) ) . '</h2>';
            echo '<p>' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_desc' ) ) . '</p>';
            echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html( Repleo_Bot_Sync_I18n::t( 'legacy_btn' ) ) . '</a></p>';
            echo '</div>';
            return;
        }
        self::render_page();
    }

public static function statuses() {
    return array( 'processing', 'completed', 'on-hold', 'cancelled', 'refunded' );
}

public static function vars() {
    return array(
        'order_number'  => self::t( 'wa_var_order' ),
        'customer_name' => self::t( 'wa_var_name' ),
        'order_total'   => self::t( 'wa_var_total' ),
        'order_status'  => self::t( 'wa_var_status' ),
        'order_date'    => self::t( 'wa_var_date' ),
        'shop_name'     => self::t( 'wa_var_shop' ),
        'tracking'      => self::t( 'wa_var_tracking' ),
        'items_count'   => self::t( 'wa_var_items' ),
    );
}

public static function map() {
    $m = get_option( 'repleo_wa_map', array() );
    return is_array( $m ) ? $m : array();
}

public static function call( $action, $args = array(), $timeout = 20 ) {
    $token = get_option( 'repleo_api_token', '' );
    if ( empty( $token ) ) {
        return array( 'success' => false, 'error' => self::t( 'wa_err_token' ) );
    }
    $res = wp_remote_post( self::ENDPOINT, array(
        'method'  => 'POST',
        'timeout' => $timeout,
        'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
        'body'    => wp_json_encode( array_merge( array( 'token' => $token, 'action' => $action ), $args ) ),
    ) );
    if ( is_wp_error( $res ) ) {
        return array( 'success' => false, 'error' => $res->get_error_message() );
    }
    $json = json_decode( wp_remote_retrieve_body( $res ), true );
    if ( ! is_array( $json ) ) {
        return array( 'success' => false, 'error' => self::t( 'wa_err_server' ) );
    }
    return $json;
}

public static function templates( $force = false ) {
    if ( ! $force ) {
        $cached = get_transient( 'repleo_wa_templates' );
        if ( is_array( $cached ) ) { return $cached; }
    }
    $r = self::call( 'templates_list' );
    if ( ! empty( $r['success'] ) && isset( $r['templates'] ) ) {
        set_transient( 'repleo_wa_templates', $r['templates'], 300 );
        return $r['templates'];
    }
    return array();
}

/**
 * Consent checkbox at checkout.
 *
 * Always shown while WhatsApp updates are on, and never ticked in advance:
 * a buyer gets WhatsApp messages only after ticking it themselves.
 */
public static function optin_field() {
    if ( get_option( 'repleo_wa_enable', 'no' ) !== 'yes' ) return;
    woocommerce_form_field( 'repleo_wa_optin', array(
        'type'    => 'checkbox',
        'class'   => array( 'form-row', 'repleo-wa-optin' ),
        'label'   => self::t( 'wa_optin_label' ),
        'default' => 0,
    ), 0 );
}

/**
 * Record the buyer's answer on the order: 'yes' only when they ticked it.
 *
 * @param int $order_id Order id.
 */
public static function save_optin( $order_id ) {
    if ( get_option( 'repleo_wa_enable', 'no' ) !== 'yes' ) return;
    // WooCommerce verified the checkout nonce before this hook runs.
    $yes = ( isset( $_POST['repleo_wa_optin'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['repleo_wa_optin'] ) ) ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $order = wc_get_order( $order_id );
    if ( $order ) { $order->update_meta_data( self::CONSENT_META, $yes ); $order->save(); }
}

public static function value( $key, $order ) {
    switch ( $key ) {
        case 'order_number':
            return (string) $order->get_order_number();
        case 'customer_name':
            $n = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            return $n !== '' ? $n : (string) $order->get_billing_first_name();
        case 'order_total':
            /* ⚠️ بدون تگ HTML: متا در پارامتر تمپلیت تگ نمی‌پذیرد */
            /* plain text: "$200.00", not "&#36;200.00" — WhatsApp shows entities literally */
            return trim( str_replace( "\xC2\xA0", ' ', html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) ) );
        case 'order_status':
            return wc_get_order_status_name( $order->get_status() );
        case 'order_date':
            $d = $order->get_date_created();
            return $d ? $d->date_i18n( wc_date_format() ) : '';
        case 'shop_name':
            return html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
        case 'items_count':
            return (string) $order->get_item_count();
        case 'tracking':
            /* رایج‌ترین کلیدهای افزونه‌های رهگیری؛ اگر نبود خالی می‌ماند */
            foreach ( array( '_tracking_number', '_wc_shipment_tracking_items', 'tracking_number' ) as $mk ) {
                $v = $order->get_meta( $mk );
                if ( is_array( $v ) && ! empty( $v[0]['tracking_number'] ) ) return (string) $v[0]['tracking_number'];
                if ( is_string( $v ) && $v !== '' ) return $v;
            }
            return '';
    }
    return '';
}

public static function on_status_change( $order_id, $old_status, $new_status, $order ) {
    if ( get_option( 'repleo_wa_enable', 'no' ) !== 'yes' ) return;

    $map = self::map();
    if ( empty( $map[ $new_status ]['template'] ) ) return;   // این وضعیت وصل نشده

    if ( ! $order ) { $order = wc_get_order( $order_id ); }
    if ( ! $order ) return;

    /* Only buyers who ticked the consent box at checkout of this version
       (where the box is never ticked in advance). Anything else — unticked,
       an order placed without the checkout form, no record, or a record
       written by an older version or by the old sync plugin, whose box could
       be ticked in advance — means no message and no data sent. */
    if ( 'yes' !== $order->get_meta( self::CONSENT_META ) ) return;

    $phone = trim( (string) $order->get_billing_phone() );
    if ( $phone === '' ) return;

    $conf = $map[ $new_status ];
    $vars = isset( $conf['vars'] ) && is_array( $conf['vars'] ) ? $conf['vars'] : array();

    $params = array();
    foreach ( $vars as $key ) {
        $params[] = self::value( $key, $order );
    }

    /* ⚠️ blocking=false: چک‌اوت مشتری نباید منتظر واتس‌اپ بماند. اگر
       ارسال شکست بخورد، در پنل رپلئو لاگ می‌شود؛ اینجا فقط یک یادداشت
       روی سفارش می‌گذاریم تا مدیر فروشگاه هم بداند تلاش شده. */
    $token = get_option( 'repleo_api_token', '' );
    if ( $token === '' ) return;

    wp_remote_post( self::ENDPOINT, array(
        'method'   => 'POST',
        'timeout'  => 5,
        'blocking' => false,
        'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
        'body'     => wp_json_encode( array(
            'token'         => $token,
            'action'        => 'send_order',
            'order_id'      => (string) $order_id,
            'status'        => $new_status,
            'template_name' => $conf['template'],
            'template_lang' => isset( $conf['lang'] ) ? $conf['lang'] : 'en',
            'phone'         => $phone,
            'customer_name' => self::value( 'customer_name', $order ),
            'params'        => $params,
        ) ),
    ) );

    $order->add_order_note( sprintf(
        self::t( 'wa_order_note' ), $conf['template'], $new_status
    ) );
}

public static function render_page() {
    /* ⚠️ هر سه لایه لازم است: نقش کاربر، nonce، و پاک‌سازی ورودی.
       nonce به‌تنهایی CSRF را می‌بندد ولی نه دسترسی را. */
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html( self::t( 'wa_err_perm' ) ) );
    }

    $notice = '';

    /* ── ذخیرهٔ تنظیمات و نگاشت ── */
    if ( isset( $_POST['repleo_wa_save'] ) && check_admin_referer( 'repleo_wa_action', 'repleo_wa_nonce' ) ) {
        update_option( 'repleo_wa_enable', isset( $_POST['repleo_wa_enable'] ) ? 'yes' : 'no' );

        $map   = array();
        $allow = self::statuses();
        $vars  = array_keys( self::vars() );

        foreach ( $allow as $st ) {
            $tpl = isset( $_POST[ 'tpl_' . $st ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'tpl_' . $st ] ) ) : '';
            if ( $tpl === '' ) { continue; }
            /* نام تمپلیت را به همان الگویی محدود می‌کنیم که متا می‌پذیرد */
            if ( ! preg_match( '/^[a-z0-9_]{1,512}$/', $tpl ) ) { continue; }

            $lang = isset( $_POST[ 'lang_' . $st ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'lang_' . $st ] ) ) : 'en';
            if ( ! preg_match( '/^[a-zA-Z_]{2,10}$/', $lang ) ) { $lang = 'en'; }

            /* ⚠️ هر متغیر اندیس صریح خودش را دارد: vars_processing[0] برای
               {{1}}، [1] برای {{2}} و همین‌طور.

               قبلاً چک‌باکس بود و ترتیب را «ترتیب تیک زدن» فرض کرده بودیم —
               که غلط بود: مرورگر چک‌باکس‌ها را به ترتیب ظاهر شدنشان در HTML
               می‌فرستد، نه به ترتیبی که کاربر زده. یعنی هر کس هر ترتیبی
               می‌زد، همیشه همان ترتیب ثابت ذخیره می‌شد و اگر تمپلیت با نام
               مشتری شروع می‌شد، مشتری «Hello 1042» می‌دید. */
            $picked = array();
            if ( isset( $_POST[ 'vars_' . $st ] ) && is_array( $_POST[ 'vars_' . $st ] ) ) {
                $raw = map_deep( wp_unslash( $_POST[ 'vars_' . $st ] ), 'sanitize_text_field' );
                ksort( $raw, SORT_NUMERIC );
                foreach ( $raw as $idx => $v ) {
                    $v = sanitize_text_field( $v );
                    if ( $v === '' ) { $picked[] = ''; continue; }   // جای خالی، تا اندیس‌ها نلغزند
                    /* فقط کلیدهای شناخته‌شده — وگرنه یک ورودی دلخواه
                       مستقیم به تابع مقداردهی می‌رفت */
                    $picked[] = in_array( $v, $vars, true ) ? $v : '';
                }
                /* جای خالی‌های انتهایی لازم نیستند */
                while ( ! empty( $picked ) && end( $picked ) === '' ) { array_pop( $picked ); }
            }
            $map[ $st ] = array( 'template' => $tpl, 'lang' => $lang, 'vars' => $picked );
        }
        update_option( 'repleo_wa_map', $map );
        delete_transient( 'repleo_wa_templates' );
        $notice = '<div class="notice notice-success is-dismissible"><p>'
                . esc_html( self::t( 'msg_saved' ) ) . '</p></div>';
    }

    /* ── ساخت تمپلیت تازه ── */
    if ( isset( $_POST['repleo_wa_create'] ) && check_admin_referer( 'repleo_wa_action', 'repleo_wa_nonce' ) ) {
        $r = self::call( 'template_create', array(
            'name'     => isset( $_POST['new_name'] ) ? sanitize_text_field( wp_unslash( $_POST['new_name'] ) ) : '',
            'language' => isset( $_POST['new_lang'] ) ? sanitize_text_field( wp_unslash( $_POST['new_lang'] ) ) : 'en',
            'category' => isset( $_POST['new_cat'] )  ? sanitize_text_field( wp_unslash( $_POST['new_cat'] ) )  : 'UTILITY',
            'header'   => isset( $_POST['new_header'] ) ? sanitize_textarea_field( wp_unslash( $_POST['new_header'] ) ) : '',
            'body'     => isset( $_POST['new_body'] )   ? sanitize_textarea_field( wp_unslash( $_POST['new_body'] ) )   : '',
            'footer'   => isset( $_POST['new_footer'] ) ? sanitize_textarea_field( wp_unslash( $_POST['new_footer'] ) ) : '',
        ), 45 );
        delete_transient( 'repleo_wa_templates' );
        if ( ! empty( $r['success'] ) ) {
            $notice = '<div class="notice notice-success is-dismissible"><p>'
                    . esc_html( self::t( 'wa_created' ) ) . '</p></div>';
        } else {
            $notice = '<div class="notice notice-error is-dismissible"><p>'
                    . esc_html( self::t( 'wa_create_failed' ) . ' ' . ( isset( $r['error'] ) ? $r['error'] : '' ) )
                    . '</p></div>';
        }
    }

    if ( isset( $_POST['repleo_wa_refresh'] ) && check_admin_referer( 'repleo_wa_action', 'repleo_wa_nonce' ) ) {
        delete_transient( 'repleo_wa_templates' );
    }

    /* Nothing is asked from Repleo while WhatsApp updates are off: the
       connection check and the template list are loaded only once the owner
       has switched the feature on. */
    $isOn      = get_option( 'repleo_wa_enable', 'no' ) === 'yes';
    $ping      = $isOn ? self::call( 'ping', array(), 15 ) : null;
    $templates = $isOn ? self::templates() : array();
    $map       = self::map();
    $vars      = self::vars();
    $approved  = array();
    foreach ( $templates as $t ) {
        if ( $t['status'] === 'APPROVED' ) { $approved[] = $t; }
    }
    /* نقشهٔ تمپلیت‌ها برای جاوااسکریپت: با عوض شدن انتخاب، تعداد ردیف‌های
       متغیر بدون رفت‌وبرگشت به سرور درست می‌شود. */
    $tplJs = array();
    foreach ( $approved as $t ) {
        $tplJs[ $t['name'] ] = array(
            'n'    => (int) $t['param_count'],
            'lang' => $t['language'],
            'body' => $t['body'],
        );
    }
    /* شمارش وضعیت‌ها برای کارت‌های بالای صفحه */
    $mapped = 0;
    foreach ( $map as $cfg ) { if ( ! empty( $cfg['template'] ) ) { $mapped++; } }
    $pending = 0;
    foreach ( $templates as $t ) { if ( $t['status'] === 'PENDING' ) { $pending++; } }
    ?>
    <div class="repleo-wrap" dir="<?php echo is_rtl() ? 'rtl' : 'ltr'; ?>"
        data-tpl="<?php echo esc_attr( wp_json_encode( $tplJs ) ); ?>"
        data-vars="<?php echo esc_attr( wp_json_encode( $vars ) ); ?>"
        data-pick="<?php echo esc_attr( self::t( 'wa_pick_data' ) ); ?>"
        data-novar="<?php echo esc_attr( self::t( 'wa_no_vars' ) ); ?>">

        <div class="repleo-hero">
            <h1>
                <span class="dashicons dashicons-whatsapp"></span>
                <?php echo esc_html( self::t( 'wa_page_title' ) ); ?>
                <span class="repleo-badge">v<?php echo esc_html( REPLEO_BOT_VERSION ); ?></span>
            </h1>
            <p><?php echo esc_html( self::t( 'wa_intro' ) ); ?></p>
        </div>

        <?php echo wp_kses_post( $notice ); ?>

        <div class="repleo-stats">
            <div class="repleo-stat">
                <div class="k"><?php echo esc_html( self::t( 'wa_stat_state' ) ); ?></div>
                <span class="v small">
                    <span class="repleo-pill <?php echo $isOn ? 'ok' : 'off'; ?>">
                        <?php echo esc_html( $isOn ? self::t( 'wa_on' ) : self::t( 'wa_off' ) ); ?>
                    </span>
                </span>
            </div>
            <div class="repleo-stat">
                <div class="k"><?php echo esc_html( self::t( 'wa_stat_wa' ) ); ?></div>
                <span class="v small">
                    <?php
                    $waOk = ! empty( $ping['success'] ) && ! empty( $ping['wa_mode'] ) && $ping['wa_mode'] === 'official';
                    ?>
                    <span class="repleo-pill <?php echo $waOk ? 'ok' : 'off'; ?>">
                        <?php echo esc_html( $waOk ? self::t( 'wa_connected' ) : self::t( 'wa_not_connected' ) ); ?>
                    </span>
                </span>
            </div>
            <div class="repleo-stat">
                <div class="k"><?php echo esc_html( self::t( 'wa_stat_approved' ) ); ?></div>
                <span class="v"><?php echo esc_html( (string) count( $approved ) ); ?><?php
                    if ( $pending ) { echo ' <small style="font-size:12px;color:#d97706">+' . esc_html( (string) $pending ) . ' ' . esc_html( self::t( 'wa_pending_short' ) ) . '</small>'; }
                ?></span>
            </div>
            <div class="repleo-stat">
                <div class="k"><?php echo esc_html( self::t( 'wa_stat_mapped' ) ); ?></div>
                <span class="v"><?php echo esc_html( (string) $mapped ); ?></span>
            </div>
        </div>

        <?php if ( ! $isOn ) : ?>
            <div class="repleo-card">
                <p class="sub" style="margin:0"><?php echo esc_html( self::t( 'wa_off_hint' ) ); ?></p>
            </div>
        <?php elseif ( empty( $ping['success'] ) ) : ?>
            <div class="repleo-card" style="border-color:#fecaca;background:#fef2f2">
                <h2><span class="dashicons dashicons-warning" style="color:#dc2626"></span>
                    <?php echo esc_html( self::t( 'wa_err_token' ) ); ?></h2>
                <p class="sub" style="margin:0"><?php
                    if ( ! empty( $ping['error'] ) ) { echo esc_html( $ping['error'] ); }
                ?></p>
            </div>
        <?php elseif ( ! $waOk ) : ?>
            <div class="repleo-card" style="border-color:#fed7aa;background:#fff7ed">
                <h2><span class="dashicons dashicons-warning" style="color:#d97706"></span>
                    <?php echo esc_html( self::t( 'wa_not_official' ) ); ?></h2>
                <p class="sub" style="margin:0"><?php echo esc_html( self::t( 'wa_not_official_hint' ) ); ?></p>
            </div>
        <?php endif; ?>

        <form method="post">
            <?php wp_nonce_field( 'repleo_wa_action', 'repleo_wa_nonce' ); ?>

            <div class="repleo-card">
                <h2><span class="dashicons dashicons-admin-generic"></span>
                    <?php echo esc_html( self::t( 'wa_sec_settings' ) ); ?></h2>
                <p class="sub"><?php echo esc_html( self::t( 'wa_settings_sub' ) ); ?></p>

                <div class="repleo-field">
                    <label class="repleo-switch">
                        <input type="checkbox" name="repleo_wa_enable" value="1"
                            <?php checked( get_option( 'repleo_wa_enable', 'no' ), 'yes' ); ?>>
                        <span><b><?php echo esc_html( self::t( 'wa_enable' ) ); ?></b>
                              <i><?php echo esc_html( self::t( 'wa_enable_desc' ) ); ?></i></span>
                    </label>
                </div>

                <div class="repleo-field">
                    <p class="d"><b><?php echo esc_html( self::t( 'wa_optin' ) ); ?></b><br>
                        <?php echo esc_html( self::t( 'wa_optin_desc' ) ); ?></p>
                    <p class="d"><?php echo esc_html( self::t( 'wa_data_desc' ) ); ?></p>
                </div>
            </div>

            <div class="repleo-card">
                <h2><span class="dashicons dashicons-randomize"></span>
                    <?php echo esc_html( self::t( 'wa_sec_map' ) ); ?></h2>
                <p class="sub"><?php echo esc_html( self::t( 'wa_map_sub' ) ); ?></p>
            <?php if ( empty( $approved ) ) : ?>
                <p><em><?php echo esc_html( self::t( 'wa_no_approved' ) ); ?></em></p>
            <?php else : ?>
            <table class="widefat">
                <thead><tr>
                    <th style="width:150px"><?php echo esc_html( self::t( 'wa_col_status' ) ); ?></th>
                    <th style="width:320px"><?php echo esc_html( self::t( 'wa_col_template' ) ); ?></th>
                    <th><?php echo esc_html( self::t( 'wa_col_vars' ) ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( self::statuses() as $st ) :
                    $cur     = isset( $map[ $st ] ) ? $map[ $st ] : array();
                    $curTpl  = isset( $cur['template'] ) ? $cur['template'] : '';
                    $curVars = isset( $cur['vars'] ) && is_array( $cur['vars'] ) ? $cur['vars'] : array();
                    /* تعداد متغیرهای تمپلیت انتخاب‌شده، برای راهنمایی */
                    $need = 0;
                    foreach ( $approved as $t ) { if ( $t['name'] === $curTpl ) { $need = (int) $t['param_count']; } }
                ?>
                    <tr>
                        <td><strong><?php echo esc_html( wc_get_order_status_name( $st ) ); ?></strong><br>
                            <code style="font-size:11px"><?php echo esc_html( $st ); ?></code></td>
                        <td>
                            <select name="tpl_<?php echo esc_attr( $st ); ?>" style="width:100%">
                                <option value=""><?php echo esc_html( self::t( 'wa_none' ) ); ?></option>
                                <?php foreach ( $approved as $t ) : ?>
                                    <option value="<?php echo esc_attr( $t['name'] ); ?>"
                                        <?php selected( $curTpl, $t['name'] ); ?>>
                                        <?php echo esc_html( $t['name'] . ' (' . $t['language'] . ') — '
                                            . $t['param_count'] . ' ' . self::t( 'wa_vars_short' ) ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="lang_<?php echo esc_attr( $st ); ?>"
                                   value="<?php echo esc_attr( isset( $cur['lang'] ) ? $cur['lang'] : 'en' ); ?>">
                            <?php if ( $need > 0 ) : ?>
                                <p class="description"><?php echo esc_html( sprintf( self::t( 'wa_need_vars' ), $need ) ); ?></p>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="repleo-wa-vars" data-status="<?php echo esc_attr( $st ); ?>">
                                <?php if ( $need === 0 ) : ?>
                                    <em class="description"><?php echo esc_html( self::t( 'wa_no_vars' ) ); ?></em>
                                <?php else : for ( $vi = 0; $vi < $need; $vi++ ) :
                                    $sel = isset( $curVars[ $vi ] ) ? $curVars[ $vi ] : ''; ?>
                                    <div style="margin-bottom:6px;display:flex;align-items:center;gap:8px">
                                        <code style="min-width:44px"><?php echo esc_html( '{{' . ( $vi + 1 ) . '}}' ); ?></code>
                                        <select name="vars_<?php echo esc_attr( $st ); ?>[<?php echo (int) $vi; ?>]"
                                                style="min-width:190px">
                                            <option value="">— <?php echo esc_html( self::t( 'wa_pick_data' ) ); ?> —</option>
                                            <?php foreach ( $vars as $key => $label ) : ?>
                                                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $sel, $key ); ?>>
                                                    <?php echo esc_html( $label ); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php endfor; endif; ?>
                            </div>
                            <?php if ( $curTpl !== '' ) : ?>
                                <p class="description repleo-wa-body" style="margin-top:8px"><?php
                                    foreach ( $approved as $t ) {
                                        if ( $t['name'] === $curTpl ) { echo esc_html( $t['body'] ); }
                                    } ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

                <div class="repleo-actions">
                    <button type="submit" name="repleo_wa_save" class="repleo-btn primary">
                        <span class="dashicons dashicons-saved"></span>
                        <?php echo esc_html( self::t( 'btn_save' ) ); ?></button>
                    <button type="submit" name="repleo_wa_refresh" class="repleo-btn ghost">
                        <span class="dashicons dashicons-update"></span>
                        <?php echo esc_html( self::t( 'wa_refresh' ) ); ?></button>
                </div>
            </div>

            <div class="repleo-card">
                <h2><span class="dashicons dashicons-list-view"></span>
                    <?php echo esc_html( self::t( 'wa_sec_list' ) ); ?></h2>
                <p class="sub"><?php echo esc_html( self::t( 'wa_list_sub' ) ); ?></p>
            <table class="widefat">
                <thead><tr>
                    <th><?php echo esc_html( self::t( 'wa_col_name' ) ); ?></th>
                    <th style="width:90px"><?php echo esc_html( self::t( 'wa_col_lang' ) ); ?></th>
                    <th style="width:120px"><?php echo esc_html( self::t( 'wa_col_state' ) ); ?></th>
                    <th style="width:110px"><?php echo esc_html( self::t( 'wa_col_cat' ) ); ?></th>
                    <th><?php echo esc_html( self::t( 'wa_col_body' ) ); ?></th>
                </tr></thead>
                <tbody>
                <?php if ( empty( $templates ) ) : ?>
                    <tr><td colspan="5"><em><?php echo esc_html( self::t( 'wa_no_templates' ) ); ?></em></td></tr>
                <?php else : foreach ( $templates as $t ) :
                    $colour = $t['status'] === 'APPROVED' ? '#2e7d32'
                            : ( $t['status'] === 'REJECTED' ? '#c62828' : '#ef6c00' ); ?>
                    <tr>
                        <td><code><?php echo esc_html( $t['name'] ); ?></code></td>
                        <td><?php echo esc_html( $t['language'] ); ?></td>
                        <td><span style="color:<?php echo esc_attr( $colour ); ?>;font-weight:600">
                            <?php echo esc_html( $t['status'] ); ?></span>
                            <?php if ( ! empty( $t['rejected_reason'] ) ) : ?>
                                <br><small><?php echo esc_html( $t['rejected_reason'] ); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html( $t['category'] ); ?></td>
                        <td><small><?php echo esc_html( wp_trim_words( $t['body'], 18 ) ); ?></small></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            </div>

            <div class="repleo-card">
                <h2><span class="dashicons dashicons-plus-alt"></span>
                    <?php echo esc_html( self::t( 'wa_sec_new' ) ); ?></h2>
                <p class="sub"><?php echo esc_html( self::t( 'wa_new_desc' ) ); ?></p>
            <table class="form-table" style="max-width:900px">
                <tr><th><?php echo esc_html( self::t( 'wa_col_name' ) ); ?></th>
                    <td><input type="text" name="new_name" class="regular-text" placeholder="order_confirmed"
                               pattern="[a-z0-9_]+">
                        <p class="description"><?php echo esc_html( self::t( 'wa_name_rule' ) ); ?></p></td></tr>
                <tr><th><?php echo esc_html( self::t( 'wa_col_lang' ) ); ?></th>
                    <td><input type="text" name="new_lang" value="en" class="small-text"></td></tr>
                <tr><th><?php echo esc_html( self::t( 'wa_col_cat' ) ); ?></th>
                    <td><select name="new_cat">
                        <option value="UTILITY">UTILITY</option>
                        <option value="MARKETING">MARKETING</option>
                    </select>
                    <p class="description"><?php echo esc_html( self::t( 'wa_cat_hint' ) ); ?></p></td></tr>
                <tr><th><?php echo esc_html( self::t( 'wa_col_header' ) ); ?></th>
                    <td><input type="text" name="new_header" class="regular-text" maxlength="60"></td></tr>
                <tr><th><?php echo esc_html( self::t( 'wa_col_body' ) ); ?></th>
                    <td><textarea name="new_body" rows="4" class="large-text"
                          placeholder="<?php echo esc_attr( self::t( 'wa_body_ph' ) ); ?>"></textarea>
                        <p class="description"><?php echo esc_html( self::t( 'wa_body_hint' ) ); ?></p></td></tr>
                <tr><th><?php echo esc_html( self::t( 'wa_col_footer' ) ); ?></th>
                    <td><input type="text" name="new_footer" class="regular-text" maxlength="60"></td></tr>
            </table>
                <div class="repleo-actions">
                    <button type="submit" name="repleo_wa_create" class="repleo-btn primary">
                        <span class="dashicons dashicons-upload"></span>
                        <?php echo esc_html( self::t( 'wa_create' ) ); ?></button>
                    <a class="repleo-btn ghost" href="<?php echo esc_url( self::sync_tab_url() ); ?>">
                        <span class="dashicons dashicons-arrow-<?php echo is_rtl() ? 'left' : 'right'; ?>-alt"></span>
                        <?php echo esc_html( self::t( 'wa_back' ) ); ?></a>
                </div>
            </div>
        </form>
    </div>

    <?php
}

}
