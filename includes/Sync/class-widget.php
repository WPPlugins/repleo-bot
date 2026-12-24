<?php
/**
 * The Repleo website chat widget.
 *
 * Ported from the standalone sync plugin: the script is loaded from
 * repleo.app only after the page has fully loaded (or after six seconds at
 * the latest), and only while the owner has switched the widget on.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_Widget {

	/** Script path of the standard widget (repleo.app). */
	const PATH = '/panel/repleo-widget-v4.js';

	/**
	 * Register the hook.
	 */
	public static function register() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Script URLs in order of preference.
	 *
	 * @return string[]
	 */
	public static function urls() {
		$urls = array();

		$urls[] = Repleo_Bot_Support_Route::HOST_MAIN . self::PATH;

		/**
		 * Filter the widget script URLs (developer use only).
		 *
		 * @param string[] $urls URLs, tried in order.
		 */
		return array_values( (array) apply_filters( 'repleo_bot_widget_urls', $urls ) );
	}

	/**
	 * The loader script, or '' when the widget is off.
	 *
	 * The loader adds Repleo's widget script after the page has finished
	 * loading, so it never slows the page; if one of the site's own resources
	 * hangs and "load" never fires, it loads anyway after six seconds.
	 *
	 * @return string
	 */
	public static function loader_js() {
		if ( 'yes' !== get_option( 'repleo_enable_widget', 'no' ) ) {
			return '';
		}

		$widget_token = (string) get_option( 'repleo_widget_token', '' );

		if ( '' === $widget_token ) {
			return '';
		}

		$mb = (int) get_option( 'repleo_widget_mb', 0 );

		$js  = "(function(){\n";
		$js .= " if (window.repleoBotWidgetBoot) return;\n";
		$js .= " window.repleoBotWidgetBoot = true;\n";
		$js .= ' var repleo_bot_urls = ' . wp_json_encode( self::urls(), JSON_UNESCAPED_SLASHES ) . ";\n";
		$js .= ' var repleo_bot_token = ' . wp_json_encode( $widget_token ) . ";\n";
		$js .= ' var repleo_bot_mb = ' . (int) $mb . ";\n";
		$js .= " var repleo_bot_ver = new Date().getTime();\n";
		$js .= " function repleo_bot_load(i){\n";
		$js .= "  if (i >= repleo_bot_urls.length) return;\n";
		$js .= "  var s = document.createElement('script');\n";
		$js .= "  s.src = repleo_bot_urls[i] + '?v=' + repleo_bot_ver;\n";
		$js .= "  s.setAttribute('data-token', repleo_bot_token);\n";
		$js .= "  if (repleo_bot_mb > 0) s.setAttribute('data-mb', String(repleo_bot_mb));\n";
		$js .= "  s.onerror = function(){ if (s.parentNode) s.parentNode.removeChild(s); repleo_bot_load(i + 1); };\n";
		$js .= "  window.repleoBotWidgetScript = s;\n";
		$js .= "  document.head.appendChild(s);\n";
		$js .= " }\n";
		$js .= " var repleo_bot_started = false;\n";
		$js .= " function repleo_bot_start(){ if (repleo_bot_started) return; repleo_bot_started = true; repleo_bot_load(0); }\n";
		$js .= " if (document.readyState === 'complete') { setTimeout(repleo_bot_start, 0); }\n";
		$js .= " else {\n";
		$js .= "  window.addEventListener('load', function(){ setTimeout(repleo_bot_start, 0); });\n";
		$js .= "  setTimeout(repleo_bot_start, 6000);\n";
		$js .= " }\n";
		$js .= '})();';

		return $js;
	}

	/**
	 * Enqueue the widget loader (in the footer) when the widget is on.
	 */
	public static function enqueue() {
		$js = self::loader_js();

		if ( '' === $js ) {
			return;
		}

		// No file of its own: a script handle without a source carries the
		// small inline loader, printed by WordPress in the footer.
		wp_register_script( 'repleo-bot-chat-widget', false, array(), REPLEO_BOT_VERSION, true );
		wp_enqueue_script( 'repleo-bot-chat-widget' );
		wp_add_inline_script( 'repleo-bot-chat-widget', $js );
	}
}
