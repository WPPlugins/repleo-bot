<?php
/**
 * Bale messenger client.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_API_Bale_Client extends Repleo_Bot_API_Abstract_Client {

	/**
	 * {@inheritDoc}
	 */
	public function platform() {
		return 'bale';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Bale', 'repleo-bot' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function api_base() {
		return 'https://tapi.bale.ai/bot' . $this->token;
	}

	/**
	 * Bale's setWebhook does not accept a secret_token parameter, so the
	 * webhook route falls back to a secret path segment instead.
	 *
	 * @return bool
	 */
	protected function supports_secret_token() {
		return false;
	}
}
