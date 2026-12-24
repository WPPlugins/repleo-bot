<?php
/**
 * The AI upgrade path: usage counters, the dashboard notice that offers the
 * Repleo assistant, and the UTM tagging that shows which prompt converted.
 *
 * The notice is deliberately hard to hit. It shows only on this plugin's own
 * settings screen, waits until the shop is actually drowning in messages,
 * appears at most once a week, and disappears for good once the owner
 * dismisses it, says no or follows the link. The counters are local options;
 * nothing about them is sent anywhere.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_Ai_Promo {

	/** Rolling counter of customer messages, bucketed per day. */
	const OPTION_MESSAGES = 'repleo_bot_message_log';

	/** Lifetime count of orders placed through the bot. */
	const OPTION_ORDERS = 'repleo_bot_order_count';

	/** Notice bookkeeping: dismissals, snoozes, last shown, tier reached. */
	const OPTION_NOTICE = 'repleo_bot_ai_notice_state';

	/** Which copy variant this site sees, locked on first render. */
	const OPTION_VARIANT = 'repleo_bot_ai_variant';

	/** Where the upgrade lives. */
	const REPLEO_URL = 'https://repleo.app/';

	/** Days of message history to keep. */
	const WINDOW_DAYS = 7;

	/**
	 * Message thresholds, highest first. A shop only ever sees each tier once.
	 *
	 * @return array<int,array{key:string,min:int,tone:string}>
	 */
	public static function tiers() {
		$tiers = array(
			array(
				'key'  => 't300',
				'min'  => 300,
				'tone' => 'urgent',
			),
			array(
				'key'  => 't150',
				'min'  => 150,
				'tone' => 'direct',
			),
			array(
				'key'  => 't50',
				'min'  => 50,
				'tone' => 'soft',
			),
		);

		/**
		 * Filter the message thresholds that trigger the upgrade notice.
		 *
		 * @param array $tiers Threshold definitions.
		 */
		return apply_filters( 'repleo_bot_ai_notice_tiers', $tiers );
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'wp_ajax_repleo_bot_ai_notice', array( $this, 'ajax_notice_action' ) );
		add_action( 'repleo_bot_order_created', array( __CLASS__, 'count_order' ) );
	}

	/* ---------------------------------------------------------------------
	 * Counters
	 * ------------------------------------------------------------------ */

	/**
	 * Record one incoming customer message.
	 *
	 * Stored as a small day => count map rather than a row per message, so
	 * a busy shop costs one option either way.
	 */
	public static function count_message() {
		$log   = get_option( self::OPTION_MESSAGES, array() );
		$log   = is_array( $log ) ? $log : array();
		$today = gmdate( 'Y-m-d' );

		$log[ $today ] = isset( $log[ $today ] ) ? (int) $log[ $today ] + 1 : 1;

		$cutoff = gmdate( 'Y-m-d', time() - ( self::WINDOW_DAYS * DAY_IN_SECONDS ) );

		foreach ( array_keys( $log ) as $day ) {
			if ( $day < $cutoff ) {
				unset( $log[ $day ] );
			}
		}

		update_option( self::OPTION_MESSAGES, $log, false );
	}

	/**
	 * Record one order placed through the bot.
	 */
	public static function count_order() {
		update_option( self::OPTION_ORDERS, (int) get_option( self::OPTION_ORDERS, 0 ) + 1, false );
	}

	/**
	 * Customer messages received in the trailing window.
	 *
	 * @return int
	 */
	public static function messages_in_window() {
		$log = get_option( self::OPTION_MESSAGES, array() );

		return is_array( $log ) ? array_sum( array_map( 'intval', $log ) ) : 0;
	}

	/**
	 * Orders placed through the bot so far.
	 *
	 * @return int
	 */
	public static function order_count() {
		return (int) get_option( self::OPTION_ORDERS, 0 );
	}

	/* ---------------------------------------------------------------------
	 * Links
	 * ------------------------------------------------------------------ */

	/**
	 * A repleo.app link carrying UTM parameters.
	 *
	 * @param string $medium  Where the click came from.
	 * @param string $content Optional variant marker.
	 * @param string $path    Optional path under the domain.
	 * @return string
	 */
	public static function link( $medium, $content = '', $path = '' ) {
		$args = array(
			'utm_source'   => 'plugin',
			'utm_medium'   => $medium,
			'utm_campaign' => 'ai_upsell',
		);

		if ( '' !== $content ) {
			$args['utm_content'] = $content;
		}

		return add_query_arg( $args, self::REPLEO_URL . ltrim( $path, '/' ) );
	}

	/**
	 * Which copy variant this site sees. Locked once so the owner never gets
	 * a different tone on a second visit.
	 *
	 * @return string
	 */
	public static function variant() {
		$variant = get_option( self::OPTION_VARIANT );

		if ( 'A' !== $variant && 'B' !== $variant ) {
			$variant = ( 1 === wp_rand( 0, 1 ) ) ? 'B' : 'A';
			update_option( self::OPTION_VARIANT, $variant, false );
		}

		return $variant;
	}

	/* ---------------------------------------------------------------------
	 * Notice state
	 * ------------------------------------------------------------------ */

	/**
	 * Current notice bookkeeping.
	 *
	 * @return array
	 */
	private static function state() {
		$defaults = array(
			'never'      => false,
			'clicked'    => false,
			'snooze_to'  => 0,
			'last_shown' => 0,
			'tier'       => '',
		);

		$state = get_option( self::OPTION_NOTICE, array() );

		return array_merge( $defaults, is_array( $state ) ? $state : array() );
	}

	/**
	 * Merge changes into the notice bookkeeping.
	 *
	 * @param array $patch Changes.
	 */
	private static function set_state( array $patch ) {
		update_option( self::OPTION_NOTICE, array_merge( self::state(), $patch ), false );
	}

	/**
	 * The tier that should be shown right now, if any.
	 *
	 * @return array|false
	 */
	private static function due() {
		// Already a customer: there is nothing left to offer.
		if ( Repleo_Bot_Support_Options::is( 'ai_enabled' ) ) {
			return false;
		}

		$state = self::state();

		if ( $state['never'] || $state['clicked'] ) {
			return false;
		}

		if ( $state['snooze_to'] && time() < (int) $state['snooze_to'] ) {
			return false;
		}

		if ( $state['last_shown'] && ( time() - (int) $state['last_shown'] ) < self::WINDOW_DAYS * DAY_IN_SECONDS ) {
			return false;
		}

		$count = self::messages_in_window();

		foreach ( self::tiers() as $tier ) {
			if ( $count >= $tier['min'] && $tier['key'] !== $state['tier'] ) {
				$tier['count'] = $count;

				return $tier;
			}
		}

		return false;
	}

	/**
	 * Only on this plugin's own settings screen — never on the dashboard,
	 * WooCommerce or any other admin page.
	 *
	 * @return bool
	 */
	private static function on_relevant_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		return $screen && 'toplevel_page_' . Repleo_Bot_Admin_Admin::MENU_SLUG === $screen->id;
	}

	/* ---------------------------------------------------------------------
	 * Notice
	 * ------------------------------------------------------------------ */

	/**
	 * Copy for a tier, in the locked variant.
	 *
	 * @param string $tone  Tier tone.
	 * @param int    $count Message count.
	 * @return array{body:string,yes:string,no:string}
	 */
	private static function copy( $tone, $count ) {
		$number = '<strong>' . number_format_i18n( $count ) . '</strong>';

		if ( 'A' === self::variant() ) {
			// Pain-led: what answering all of this by hand costs.
			$bodies = array(
				'soft'   => sprintf(
					/* translators: %s: message count */
					__( 'Your bot received %s customer messages this week. Did you know it could answer most of them itself?', 'repleo-bot' ),
					$number
				),
				'direct' => sprintf(
					/* translators: %s: message count */
					__( '%s messages in seven days. Answering those by hand is hours of your week — Repleo AI can handle the repeats: price, stock, order status.', 'repleo-bot' ),
					$number
				),
				'urgent' => sprintf(
					/* translators: %s: message count */
					__( '%s messages in a single week. That is past the point where replying by hand is realistic. Repleo AI answers them around the clock.', 'repleo-bot' ),
					$number
				),
			);

			return array(
				'body' => $bodies[ $tone ],
				'yes'  => __( 'Try it free for 7 days', 'repleo-bot' ),
				'no'   => __( 'Not right now', 'repleo-bot' ),
			);
		}

		// Growth-led: more customers means more messages.
		$bodies = array(
			'soft'   => sprintf(
				/* translators: %s: message count */
				__( '%s messages this week — your shop is picking up. Automate the replies before the volume outgrows you.', 'repleo-bot' ),
				$number
			),
			'direct' => sprintf(
				/* translators: %s: message count */
				__( 'Your bot handled %s messages this week. Growth means more questions; Repleo AI multiplies how many you can answer.', 'repleo-bot' ),
				$number
			),
			'urgent' => sprintf(
				/* translators: %s: message count */
				__( '%s messages in one week. At this size, automatic support stops being a nice-to-have.', 'repleo-bot' ),
				$number
			),
		);

		return array(
			'body' => $bodies[ $tone ],
			'yes'  => __( 'See a live demo', 'repleo-bot' ),
			'no'   => __( 'Later', 'repleo-bot' ),
		);
	}

	/**
	 * Print the notice when it is due.
	 */
	public function render_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! self::on_relevant_screen() ) {
			return;
		}

		$tier = self::due();

		if ( ! $tier ) {
			return;
		}

		$copy    = self::copy( $tier['tone'], $tier['count'] );
		$variant = self::variant();
		$url     = self::link( 'notice_msg', $variant );

		self::set_state(
			array(
				'last_shown' => time(),
				'tier'       => $tier['key'],
			)
		);

		?>
		<div class="notice is-dismissible repleo-bot-ai-notice" data-nonce="<?php echo esc_attr( wp_create_nonce( 'repleo_bot_ai_notice' ) ); ?>">
			<span class="repleo-bot-ai-notice__mark dashicons dashicons-superhero-alt" aria-hidden="true"></span>
			<div class="repleo-bot-ai-notice__body">
				<p><?php echo wp_kses( $copy['body'], array( 'strong' => array() ) ); ?></p>
				<p class="repleo-bot-ai-notice__actions">
					<a class="button button-primary" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener" data-repleo-bot-ai="clicked"><?php echo esc_html( $copy['yes'] ); ?></a>
					<button type="button" class="button" data-repleo-bot-ai="snooze"><?php echo esc_html( $copy['no'] ); ?></button>
					<button type="button" class="button-link repleo-bot-ai-notice__never" data-repleo-bot-ai="never"><?php esc_html_e( 'Stop showing this', 'repleo-bot' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Record what the owner did with the notice.
	 */
	public function ajax_notice_action() {
		check_ajax_referer( 'repleo_bot_ai_notice', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'repleo-bot' ) ), 403 );
		}

		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';

		switch ( $choice ) {
			case 'never':
				self::set_state( array( 'never' => true ) );
				break;

			case 'snooze':
				self::set_state( array( 'snooze_to' => time() + 14 * DAY_IN_SECONDS ) );
				break;

			case 'clicked':
				// The funnel continues on repleo.app; this notice is done.
				self::set_state( array( 'clicked' => true ) );
				break;

			default:
				wp_send_json_error();
		}

		wp_send_json_success();
	}
}
