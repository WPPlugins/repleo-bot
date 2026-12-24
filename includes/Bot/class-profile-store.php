<?php
/**
 * Per-chat customer profile (name, phone, city, address, postcode) and the
 * transient state machine used while collecting that information.
 *
 * The profile survives 90 days so returning customers only confirm their
 * saved details instead of retyping them.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Bot_Profile_Store {

	const PROFILE_PREFIX = 'repleo_bot_profile_';
	const STATE_PREFIX   = 'repleo_bot_state_';

	/** Durable mirror of the profile, immune to object-cache flushes. */
	const MIRROR_PREFIX = 'repleo_bot_pmirror_';

	/** How long a saved address stays usable. */
	const PROFILE_TTL = 90 * DAY_IN_SECONDS;

	/**
	 * Whether this shop asks for an email address at checkout.
	 *
	 * An order with no billing email gets no WooCommerce email at all — no
	 * confirmation, and, on a downloadable product, no download links. That
	 * is why this defaults to on. A shop that genuinely does not want the
	 * extra question can turn it off in the settings.
	 *
	 * @return bool
	 */
	public static function wants_email() {
		return Repleo_Bot_Support_Options::is( 'checkout_email' );
	}

	/**
	 * Fields collected during checkout, in order.
	 *
	 * @return string[]
	 */
	public static function fields() {
		$fields = array( 'name', 'phone' );

		if ( self::wants_email() ) {
			$fields[] = 'email';
		}

		return array_merge( $fields, array( 'city', 'address', 'postcode' ) );
	}

	/**
	 * Fields without which an order cannot be created.
	 *
	 * The postcode is deliberately absent: it is optional everywhere this
	 * plugin runs. This list is the single source of truth — the chat flow
	 * and the Store API both read it, so the two can never drift apart and
	 * leave a customer filling a form that is still reported as incomplete.
	 *
	 * @return string[]
	 */
	public static function required_fields() {
		$required = array( 'name', 'phone' );

		if ( self::wants_email() ) {
			$required[] = 'email';
		}

		$required[] = 'city';
		$required[] = 'address';

		return $required;
	}

	/**
	 * Storage key for a chat.
	 *
	 * @param string     $prefix   Key prefix.
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return string
	 */
	private function key( $prefix, $platform, $chat_id ) {
		return $prefix . md5( $platform . '|' . $chat_id );
	}

	/* --------------------------------------------------------------------
	 * Profile
	 * ----------------------------------------------------------------- */

	/**
	 * Read the saved profile.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array<string,string>
	 */
	public function get_profile( $platform, $chat_id ) {
		$profile = get_transient( $this->key( self::PROFILE_PREFIX, $platform, $chat_id ) );

		if ( is_array( $profile ) ) {
			return $profile;
		}

		/*
		 * Transients live in the object cache on many hosts, where a flush or
		 * a Redis restart wipes them without warning. Losing a saved address
		 * means asking a returning customer for it again, so a non-autoloaded
		 * option mirrors the profile and the transient acts as the fast path.
		 */
		$mirror = get_option( $this->key( self::MIRROR_PREFIX, $platform, $chat_id ) );

		if ( ! is_array( $mirror ) || empty( $mirror['profile'] ) ) {
			return array();
		}

		$saved_at = isset( $mirror['time'] ) ? (int) $mirror['time'] : 0;

		if ( $saved_at && ( time() - $saved_at ) > self::PROFILE_TTL ) {
			$this->forget_profile( $platform, $chat_id );

			return array();
		}

		// Warm the fast path again for the rest of this conversation.
		set_transient(
			$this->key( self::PROFILE_PREFIX, $platform, $chat_id ),
			$mirror['profile'],
			self::PROFILE_TTL
		);

		return $mirror['profile'];
	}

	/**
	 * Drop both copies of a profile.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public function forget_profile( $platform, $chat_id ) {
		delete_transient( $this->key( self::PROFILE_PREFIX, $platform, $chat_id ) );
		delete_option( $this->key( self::MIRROR_PREFIX, $platform, $chat_id ) );
	}

	/**
	 * Persist the profile.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param array      $profile  Field values.
	 */
	public function save_profile( $platform, $chat_id, array $profile ) {
		$clean = array();

		foreach ( self::fields() as $field ) {
			$value = isset( $profile[ $field ] ) ? (string) $profile[ $field ] : '';

			$clean[ $field ] = 'email' === $field
				? sanitize_email( mb_substr( $value, 0, 190 ) )
				: sanitize_text_field( mb_substr( $value, 0, 190 ) );
		}

		set_transient(
			$this->key( self::PROFILE_PREFIX, $platform, $chat_id ),
			$clean,
			self::PROFILE_TTL
		);

		$has_value = (bool) array_filter( $clean, static function ( $value ) {
			return '' !== $value;
		} );

		if ( ! $has_value ) {
			delete_option( $this->key( self::MIRROR_PREFIX, $platform, $chat_id ) );

			return;
		}

		update_option(
			$this->key( self::MIRROR_PREFIX, $platform, $chat_id ),
			array(
				'profile' => $clean,
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Whether the profile has every required field.
	 *
	 * @param array $profile Profile array.
	 * @return bool
	 */
	public function is_complete( array $profile ) {
		foreach ( self::required_fields() as $field ) {
			if ( empty( $profile[ $field ] ) ) {
				return false;
			}
		}

		return true;
	}

	/* --------------------------------------------------------------------
	 * Checkout state machine
	 * ----------------------------------------------------------------- */

	/**
	 * Read the pending checkout state, if any.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @return array{step:string,data:array}|null
	 */
	public function get_state( $platform, $chat_id ) {
		$state = get_transient( $this->key( self::STATE_PREFIX, $platform, $chat_id ) );

		if ( ! is_array( $state ) || empty( $state['step'] ) ) {
			return null;
		}

		$state['data'] = isset( $state['data'] ) && is_array( $state['data'] ) ? $state['data'] : array();

		return $state;
	}

	/**
	 * Persist the checkout state for 30 minutes.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 * @param string     $step     Current step name.
	 * @param array      $data     Collected values so far.
	 */
	public function set_state( $platform, $chat_id, $step, array $data = array() ) {
		set_transient(
			$this->key( self::STATE_PREFIX, $platform, $chat_id ),
			array(
				'step' => $step,
				'data' => $data,
			),
			30 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Drop the checkout state.
	 *
	 * @param string     $platform Platform slug.
	 * @param int|string $chat_id  Chat id.
	 */
	public function clear_state( $platform, $chat_id ) {
		delete_transient( $this->key( self::STATE_PREFIX, $platform, $chat_id ) );
	}

	/* --------------------------------------------------------------------
	 * Validation
	 * ----------------------------------------------------------------- */

	/**
	 * Validate a mobile number (Iranian formats plus generic international).
	 *
	 * @param string $phone Raw input.
	 * @return string Normalised number, or empty string when invalid.
	 */
	public static function normalise_phone( $phone ) {
		$digits = strtr(
			(string) $phone,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);

		$digits = preg_replace( '/[^\d+]/', '', $digits );

		if ( preg_match( '/^(?:\+98|0098)?0?(9\d{9})$/', $digits, $m ) ) {
			return '0' . $m[1];
		}

		if ( preg_match( '/^\+?\d{10,15}$/', $digits ) ) {
			return $digits;
		}

		return '';
	}

	/**
	 * Validate an email address typed into a chat.
	 *
	 * Two habits of a phone keyboard are forgiven rather than rejected: a
	 * Persian or Arabic digit inside the address, and a stray space or
	 * zero-width joiner left behind by autocomplete. Anything else that is
	 * not a real address comes back empty, and the customer is asked again.
	 *
	 * @param string $email Raw input.
	 * @return string Clean address, or an empty string when invalid.
	 */
	public static function normalise_email( $email ) {
		$clean = strtr(
			(string) $email,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);

		$clean = str_replace( array( "\xE2\x80\x8C", ' ', '<', '>', ',', '،' ), '', $clean );
		$clean = sanitize_email( trim( $clean ) );

		return is_email( $clean ) ? $clean : '';
	}
}
