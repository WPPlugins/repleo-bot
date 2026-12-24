=== Repleo Bot | ربات رپلئو ===
Contributors: repleo
Tags: woocommerce, bale, telegram, instagram, chatbot
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 4.2.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell through Bale, Telegram and Instagram: product search, cart, checkout and order notifications inside the chat, with an optional AI assistant.

== Description ==

Repleo Bot connects a WooCommerce store to the Bale and Telegram bot platforms. Customers search the catalogue, browse product photos, build a cart and receive a real WooCommerce payment link without leaving the messenger.

Features:

* Bale and Telegram, both from one settings screen
* Instagram direct messages through a linked Repleo account, no bot token needed
* Product search by SKU, title, category and keywords
* Product cards with images, prices and variation buttons
* Chat cart with quantity controls, backed by transients
* Real WooCommerce orders and gateway payment links
* Order status notifications sent back to the buyer
* Automatic language detection (Persian, English, Arabic)
* Optional AI assistant with directive-driven actions
* Local keyword classifier as a fallback when the AI is unavailable
* Status screen with environment checks and a log viewer
* Per-product deep links for channel posts
* Smart catalogue sync to the Repleo knowledge base (only changed products), order status sync and the website chat widget — what the separate "Repleo Smart Sync" plugin used to do
* WhatsApp order status updates for the buyer with approved WhatsApp templates (what the international "Repleo Smart Sync" 2.1 did)

== Security notes ==

* No obfuscated or eval'd code — every line ships in plain PHP.
* All outbound requests use wp_remote_* with TLS certificate verification on.
* Webhook endpoints are protected by a rotating 40-character secret, plus Telegram's secret-token header where the platform supports it.
* Every admin action is capability- and nonce-checked.
* Bot tokens are redacted before anything reaches a log file.

== External services ==

This plugin connects to third-party services. Nothing is sent anywhere until you enter a bot token or a Repleo token and switch the matching feature on. Saving a token only connects the account: every way of sending data to Repleo is a separate switch that is off on a new install. Each service is listed below with what it does, what is sent to it, and when.

= Telegram Bot API =

Used only when you enter a Telegram bot token and enable the Telegram channel. The plugin calls https://api.telegram.org to receive updates from your bot and to send replies, product cards and order messages back to the customer.

What is sent: the chat ID of the customer talking to your bot, the message text your store replies with, product names, prices and images from your catalogue, and — when the customer places an order — the delivery details they typed into the chat. Data is sent each time a customer messages your bot and each time your store answers. If you switch on abandoned-cart reminders (off by default), a reminder is sent to the customer's chat. If you enter your own chat ID for owner order alerts, each new order's number, items, total, status, the buyer's name, phone and delivery address, and a link to the order are sent to that chat. When the plugin is deactivated, it asks Telegram to remove the bot's webhook.

* Terms of service: https://telegram.org/tos
* Privacy policy: https://telegram.org/privacy

= Bale Bot API =

Used only when you enter a Bale bot token and enable the Bale channel. The plugin calls https://tapi.bale.ai for the same purposes, and sends the same data, as the Telegram integration described above.

Bale is a messenger operated in Iran (https://bale.ai). Its terms of use and its privacy policy are published together, in Persian; the privacy policy is section 2-4 of the same document. If you do not want to use Bale, leave its token empty and nothing is ever sent to it.

* Terms of use: https://terms.bale.ai/
* Privacy policy: https://bale.ai/terms

= Repleo AI assistant =

Optional and off by default. It is used only after you create an account at repleo.app, paste a service token on the plugin's "AI & Instagram" tab, and switch the assistant on. With it on, the plugin calls https://repleo.app/repleo/woo-bot.php to generate replies to customer questions that the built-in keyword matching cannot answer.

What is sent, each time a customer sends a message the assistant handles: the customer's message text, the chat ID, the messenger name, the reply language, your store's URL and currency, and the plugin version. If you additionally switch on "Understand voice notes and photos", the voice note or image the customer sent is forwarded as well so it can be transcribed or described. Pressing "Test connection" sends the token, your store URL and the plugin version, to check the token.

= Repleo product sync =

Off by default ("Send products to Repleo" on the "Product sync & site chat" tab). With it on, the plugin sends your published products — name, price, attributes, stock status, a short description, the product link and image URLs — to https://repleo.app/repleo-woo-sync-v4/woo_sync_v4.php so the assistant can answer questions about them. After the first run only products that changed are sent, on the schedule you pick and a few minutes after a product is edited. No customer data is sent.

= Repleo order status updates =

Off by default ("Send order status updates to Repleo" on the "Product sync & site chat" tab). With it on, when an order becomes processing, completed or on hold, its order number, old and new status, total, currency and date are sent to https://repleo.app/repleo/woo_sync_orders.php. The buyer's name, phone, address and email are not sent.

= Repleo WhatsApp order updates =

Off by default (the "WhatsApp order updates" tab). With it on, the checkout page shows an unticked consent checkbox. Only for a buyer who ticks it, when their order moves to a status you linked to a WhatsApp template, the plugin sends the buyer's billing phone number and name, the order number and status, and the template values you picked to https://repleo.app/repleo/woo_wa.php, which sends the WhatsApp message from your connected official WhatsApp account. A buyer who does not tick the box gets no message and nothing about them is sent. Consent records saved by older versions are not used, so orders placed before 4.2.3 get no WhatsApp messages. While the feature is on, opening the tab also asks the same address for your list of templates and whether your WhatsApp is connected; while it is off, the tab sends nothing.

= Repleo Store API (Instagram and other Repleo channels) =

Off by default ("Allow Repleo to reach this shop" on the "AI & Instagram" tab). With it on, Repleo — authenticated with your token — can call this site's REST routes to search products, manage the chat cart and create orders for customers who message you on Instagram and other channels Repleo delivers for you; for those orders Repleo receives the delivery details the customer typed in the chat. If abandoned-cart reminders are also on, a reminder for an Instagram customer (chat ID, reminder text, language) is sent to https://repleo.app/repleo/woo-followup.php, which delivers it in the chat.

= Repleo website chat widget =

Off by default. With it on and a widget token entered, your pages load Repleo's chat script from https://repleo.app/panel/repleo-widget-v4.js after the page has finished loading. Visitors then chat with your assistant through Repleo.

* Repleo terms of service: https://repleo.app/terms
* Repleo privacy policy: https://repleo.app/privacy

== Privacy ==

The plugin stores the chat ID of each customer who messages your bot, together with their conversation state and the delivery details they enter during checkout, so an order can be completed. This is kept in your own database.

No analytics, telemetry or usage data is collected about you or your visitors, and nothing is sent anywhere unless you enable one of the services above. The plugin counts incoming bot messages in your own database only, to decide whether to show its one dismissible notice on its own settings screen; that count is never sent anywhere.

If you enable the AI assistant, the WhatsApp updates or any of the Repleo features above, the data described in "External services" is transmitted to repleo.app. Disclose this in your site's privacy policy.

== Installation ==

1. Upload the folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to the "Repleo Bot" menu, paste your bot tokens and save.
4. Press "Register webhook" for each platform you enabled.
5. Send /start to your bot.

== Screenshots ==

1. A customer searches, fills the cart and gets a payment link inside the chat.
2. Messengers: paste the bot token and register the webhook.
3. AI & Instagram: the optional Repleo assistant.
4. Product sync & site chat: only changed products are sent.
5. WhatsApp order updates: choose the template for each order status.
6. Shop behaviour: reply language, cart options and reminders.

== Changelog ==

= 4.2.4 =
* New look for the plugin's settings screens, with a clearer font for Persian, Arabic and English. The font (Vazirmatn, SIL Open Font License 1.1) ships with the plugin and is loaded only on this plugin's own screen; nothing is fetched from another site.
* Addresses and masked tokens on the "Status & logs" tab now read correctly in right-to-left languages.
* Fix: saving the settings now returns to the tab you were on instead of the first one.

= 4.2.3 =
* Updating no longer switches product or order sync on for sites that had a token saved. Sending stays off until the owner switches it on; such sites see a one-time notice on the plugin screen.
* WhatsApp updates are sent only on consent given at checkout with this version (never ticked in advance); consent records of older versions are not used.
* The plugin now connects only to repleo.app for Repleo features (and to Telegram or Bale when a bot token is entered); a second, alternative address was removed.
* Store API: a request signature is now claimed atomically, so a captured request cannot be accepted twice.
* Readme: Bale's terms of use and privacy policy links.

= 4.2.2 =
* Every function, class, constant, hook, option, transient, meta key, AJAX action, script handle and JavaScript global now uses the plugin's own prefix (repleo_bot / Repleo_Bot / REPLEO_BOT). Data saved by older versions is moved to the new names automatically on update.

= 4.2.1 =
* Privacy: saving the Repleo token now only connects your account. Sending products and sending order status updates to Repleo are separate switches on the "Product sync & site chat" tab, both off on a new install, each with a description of what is sent and where. Allowing Repleo to reach the shop (Instagram) is also off on a new install.
* Privacy: WhatsApp order updates now always show an unticked consent checkbox at checkout and send a message only to buyers who ticked it. The options to hide the checkbox or tick it in advance are gone.
* The Repleo offer notice now appears only on this plugin's own settings screen and can be dismissed for good with its "×".
* Scripts and styles that were printed inline (the notice, the WhatsApp tab, the website chat widget loader) are now loaded through WordPress's script and style functions.
* Uninstall removes all of the plugin's options, scheduled events and cached data.
* Readme: every external service is listed with its address, what is sent and when.
* The shop's REST routes (Store API and messenger webhooks) now check access in their permission callbacks.
* WhatsApp: the order total is sent as plain text (for example "$200.00" instead of "&#36;200.00").

= 4.1.0 (international build) =
* New: WhatsApp order updates, carried over unchanged from the international "Repleo WooCommerce Smart Sync" 2.1: when an order changes status, an approved WhatsApp template is sent to the buyer and recorded in your Repleo chats; status-to-template mapping with variables in order, a consent checkbox at checkout, the template list and creating a new template for Meta's review. It has its own tab and a card on the product sync tab; it is off until you turn it on. Settings and mapping of that plugin carry over as they are; while that plugin is still active this part stays idle so nothing is sent twice.

= 4.0.3 =
* Maintenance release.

= 4.0.2 =
* Fix: product cards did not show in Telegram or Bale when the messenger could not download the site's images (for example behind Cloudflare bot protection or a firewall) — the log showed "failed to get HTTP URL content". The plugin now uploads the photo from the site itself when that happens, remembers the uploaded photo so it is not sent again, and if the photo still cannot be sent, the card is sent as text with its buttons so the product is never missing.

= 4.0.1 =
* Fix: a customer could put more in the cart than was in stock (by tapping + or adding again), and the order was created anyway with stock going below zero. The cart now stops at what is in stock and says so; the cart is checked again when it is shown and before an order is created. The same limit applies to carts filled by the Repleo AI.
* Fix: searching «آیفون» or «شیائومی» found nothing, because the chat normalises آ/ئ (and ي/ك, Persian digits…) while product titles keep them. Titles and search words are now compared in the same folded form.
* Fix: with a small "results" setting, a sold-out product could take a slot while in-stock ones matched too. Search now looks at more candidates and shows in-stock products first.
* Fix: a brand inside a category showed only the first page; it now has "more products" paging like categories, with in-stock products first.
* Fix: cart lines, the abandoned-cart reminder, the owner's order alert and the Store API now name the chosen variation (colour, size…) even when WooCommerce leaves it out of the product name.
* Fix: "My orders" showed the order status in the site's admin language (e.g. "Completed" in a Persian chat); core statuses now follow the chat language.
* Persian text added for 22 admin and store messages that were still in English.

= 4.0.0 =
* The "Repleo Smart Sync" plugin is now part of this plugin. A new tab, Repleo Bot → Product sync & site chat, does everything it did: smart (delta) catalogue sync with fingerprints, instant push of edited products, the periodic sync, full re-sync, real-time order status sync and the website chat widget. One plugin to install instead of two.
* One token for everything: the Repleo token entered on the AI & Instagram tab is used for the product sync too. Pressing "Test connection" saves it for both and sends the products right away, with the result shown under the field; the sync tab no longer asks for a token. A shop coming from the old sync plugin gets its existing token filled in on the AI tab automatically.
* Nothing to re-enter and no full re-sync: the tab uses the very same options, product meta and scheduled events as the old plugin, so the token, the widget settings and the record of what is already on the server carry straight over.
* While the old sync plugin is still active, the new tab stays idle and asks you to deactivate it, so nothing is sent twice and the widget is never printed twice. After you deactivate it, the periodic sync is rescheduled automatically.
* Status & logs shows the state of the product sync.

= Earlier versions =
* Versions before 4.0.0 were distributed outside WordPress.org.
