<?php
/**
 * Normalises a raw update payload and hands it to the right handler.
 *
 * Bale mirrors Telegram's update shape closely enough that one dispatcher
 * serves both. Updates are de-duplicated by update_id because both platforms
 * retry when a webhook is slow.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Webhook_Update_Dispatcher {

	const SEEN_PREFIX = 'repleo_bot_seen_';

	/**
	 * Dispatch an update.
	 *
	 * @param string $platform Platform slug.
	 * @param array  $update   Raw update payload.
	 */
	public function dispatch( $platform, array $update ) {
		if ( $this->already_seen( $platform, $update ) ) {
			Repleo_Bot_Support_Logger::debug( 'Duplicate update ignored.' );

			return;
		}

		/**
		 * Fires for every accepted update, before routing.
		 *
		 * @param array  $update   Raw payload.
		 * @param string $platform Platform slug.
		 */
		do_action( 'repleo_bot_update_received', $update, $platform );

		if ( isset( $update['callback_query'] ) ) {
			$this->handle_callback( $platform, $update['callback_query'] );

			return;
		}

		if ( isset( $update['message'] ) ) {
			$this->handle_message( $platform, $update['message'] );
		}
	}

	/**
	 * Route a callback query.
	 *
	 * @param string $platform Platform slug.
	 * @param array  $query    Callback query payload.
	 */
	private function handle_callback( $platform, array $query ) {
		$chat_id = $this->extract_chat_id( $query );
		$data    = isset( $query['data'] ) ? (string) $query['data'] : '';

		if ( ! $chat_id || '' === $data ) {
			return;
		}

		if ( ! empty( $query['id'] ) ) {
			$client = Repleo_Bot_API_Client_Factory::get( $platform );

			if ( $client ) {
				$client->answer_callback_query( $query['id'] );
			}
		}

		( new Repleo_Bot_Bot_Callback_Router() )->route( $platform, $chat_id, $data );
	}

	/**
	 * Route a text message.
	 *
	 * @param string $platform Platform slug.
	 * @param array  $message  Message payload.
	 */
	private function handle_message( $platform, array $message ) {
		$chat_id = isset( $message['chat']['id'] ) ? $message['chat']['id'] : 0;
		$text    = isset( $message['text'] ) ? (string) $message['text'] : '';

		if ( ! $chat_id ) {
			return;
		}

		// A voice note or a photo used to fall straight through this guard and
		// vanish: the customer got no reply at all, which reads as the bot
		// being broken rather than not supporting media.
		$media = self::extract_media( $message );

		if ( $media ) {
			( new Repleo_Bot_Bot_Conversation( $platform ) )->handle_media( $chat_id, $media );

			return;
		}

		if ( '' === trim( $text ) ) {
			return;
		}

		( new Repleo_Bot_Bot_Conversation( $platform ) )->handle_message( $chat_id, $text );
	}

	/**
	 * Recognise a voice note or a picture in an update.
	 *
	 * Telegram sends photos as an array of sizes, smallest first, so the last
	 * entry is the largest — that is the one worth analysing. Documents are
	 * accepted only when their mime type says they are an image, because a
	 * PDF or a zip has nothing for a vision model to read.
	 *
	 * @param array $message Message payload.
	 * @return array{kind:string,file_id:string,caption:string}|null
	 */
	private static function extract_media( array $message ) {
		$caption = isset( $message['caption'] ) ? (string) $message['caption'] : '';

		if ( ! empty( $message['voice']['file_id'] ) ) {
			return array(
				'kind'    => 'voice',
				'file_id' => (string) $message['voice']['file_id'],
				'caption' => $caption,
			);
		}

		if ( ! empty( $message['audio']['file_id'] ) ) {
			return array(
				'kind'    => 'voice',
				'file_id' => (string) $message['audio']['file_id'],
				'caption' => $caption,
			);
		}

		if ( ! empty( $message['photo'] ) && is_array( $message['photo'] ) ) {
			$largest = end( $message['photo'] );

			if ( ! empty( $largest['file_id'] ) ) {
				return array(
					'kind'    => 'image',
					'file_id' => (string) $largest['file_id'],
					'caption' => $caption,
				);
			}
		}

		if ( ! empty( $message['document']['file_id'] ) ) {
			$mime = isset( $message['document']['mime_type'] ) ? (string) $message['document']['mime_type'] : '';

			if ( 0 === strpos( $mime, 'image/' ) ) {
				return array(
					'kind'    => 'image',
					'file_id' => (string) $message['document']['file_id'],
					'caption' => $caption,
				);
			}
		}

		return null;
	}

	/**
	 * Pull the chat id out of a callback query.
	 *
	 * @param array $query Callback query payload.
	 * @return int|string
	 */
	private function extract_chat_id( array $query ) {
		if ( isset( $query['message']['chat']['id'] ) ) {
			return $query['message']['chat']['id'];
		}

		if ( isset( $query['from']['id'] ) ) {
			return $query['from']['id'];
		}

		return 0;
	}

	/**
	 * Deduplicate by update_id.
	 *
	 * @param string $platform Platform slug.
	 * @param array  $update   Update payload.
	 * @return bool
	 */
	private function already_seen( $platform, array $update ) {
		if ( empty( $update['update_id'] ) ) {
			return false;
		}

		$key = self::SEEN_PREFIX . md5( $platform . '|' . $update['update_id'] );

		if ( get_transient( $key ) ) {
			return true;
		}

		set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );

		return false;
	}
}
