<?php
/**
 * Telegram messenger client.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_API_Telegram_Client extends Repleo_Bot_API_Abstract_Client {

	/**
	 * {@inheritDoc}
	 */
	public function platform() {
		return 'telegram';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Telegram', 'repleo-bot' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function api_base() {
		return 'https://api.telegram.org/bot' . $this->token;
	}
}
