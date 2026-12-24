<?php
/**
 * Shared transport for the Bale and Telegram bot APIs.
 *
 * Both platforms expose a near-identical HTTP surface, so everything except
 * the base URL lives here. Requests go through wp_remote_post with
 * certificate verification left ON — the original implementations this
 * replaces disabled it, which made every bot token interceptable.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

abstract class Repleo_Bot_API_Abstract_Client {

	/**
	 * Bot token.
	 *
	 * @var string
	 */
	protected $token;

	/**
	 * Constructor.
	 *
	 * @param string $token Bot token.
	 */
	public function __construct( $token ) {
		$this->token = trim( (string) $token );
	}

	/**
	 * Platform slug, e.g. "bale".
	 *
	 * @return string
	 */
	abstract public function platform();

	/**
	 * Human readable platform label.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * API base, without a trailing slash.
	 *
	 * @return string
	 */
	abstract protected function api_base();

	/**
	 * Whether this client has usable credentials.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return strlen( $this->token ) > 20 && false !== strpos( $this->token, ':' );
	}

	/**
	 * Send a plain text message.
	 *
	 * @param int|string $chat_id      Destination chat.
	 * @param string     $text         Message body.
	 * @param array|null $reply_markup Optional inline keyboard.
	 * @return array|WP_Error
	 */
	public function send_message( $chat_id, $text, $reply_markup = null ) {
		$payload = array(
			'chat_id'                  => $chat_id,
			'text'                     => $this->truncate( $text, 3800 ),
			'disable_web_page_preview' => true,
		);

		if ( ! empty( $reply_markup ) ) {
			$payload['reply_markup'] = $reply_markup;
		}

		return $this->request( 'sendMessage', $payload );
	}

	/**
	 * Rewrite a message that was already sent.
	 *
	 * Used so that adding several products in a row updates one confirmation
	 * message instead of stacking a new one per product.
	 *
	 * @param int|string $chat_id      Chat id.
	 * @param int        $message_id   Message to rewrite.
	 * @param string     $text         New body.
	 * @param array|null $reply_markup Optional keyboard.
	 * @return array|WP_Error
	 */
	public function edit_message_text( $chat_id, $message_id, $text, $reply_markup = null ) {
		$payload = array(
			'chat_id'                  => $chat_id,
			'message_id'               => (int) $message_id,
			'text'                     => $this->truncate( $text, 3800 ),
			'disable_web_page_preview' => true,
		);

		if ( ! empty( $reply_markup ) ) {
			$payload['reply_markup'] = $reply_markup;
		}

		return $this->request( 'editMessageText', $payload );
	}

	/**
	 * Send a photo by URL with an optional caption.
	 *
	 * @param int|string $chat_id      Destination chat.
	 * @param string     $photo_url    Publicly reachable image URL.
	 * @param string     $caption      Caption text.
	 * @param array|null $reply_markup Optional inline keyboard.
	 * @return array|WP_Error
	 */
	public function send_photo( $chat_id, $photo_url, $caption = '', $reply_markup = null ) {
		$caption = $this->truncate( $caption, 1000 );
		$local   = $this->local_image_path( $photo_url );

		// 1. The messenger already has this picture from an earlier upload.
		$file_id = $local ? $this->cached_file_id( $photo_url, $local ) : '';

		if ( '' !== $file_id ) {
			$result = $this->photo_request( $chat_id, $file_id, $caption, $reply_markup );

			if ( ! is_wp_error( $result ) ) {
				return $result;
			}

			$this->forget_file_id( $photo_url, $local );

			if ( ! self::is_media_error( $result ) ) {
				return $result;
			}
		}

		// 2. Let the messenger fetch the URL itself — unless that has been
		//    failing on this site lately, in which case go straight to 3.
		$result = new WP_Error( 'repleo_bot_api_error', 'The photo could not be sent.' );

		if ( ! $local || ! get_transient( $this->url_blocked_key() ) ) {
			$result = $this->photo_request( $chat_id, $photo_url, $caption, $reply_markup );

			if ( ! is_wp_error( $result ) || ! self::is_media_error( $result ) ) {
				return $result;
			}

			if ( $local ) {
				set_transient( $this->url_blocked_key(), 1, HOUR_IN_SECONDS );
			}
		}

		// 3. The messenger could not download the picture (a firewall or CDN
		//    in front of the site, or a host it cannot reach): upload the
		//    file from this server instead.
		if ( $local ) {
			$uploaded = $this->upload_photo( $chat_id, $local, $caption, $reply_markup );

			if ( ! is_wp_error( $uploaded ) ) {
				$this->remember_file_id( $photo_url, $local, $uploaded );

				return $uploaded;
			}

			$result = $uploaded;

			if ( ! self::is_media_error( $result ) ) {
				return $result;
			}
		}

		// 4. Never drop the product: send the card as text, buttons and all.
		if ( '' === trim( $caption ) ) {
			return $result;
		}

		Repleo_Bot_Support_Logger::warning( sprintf( '[%s] photo could not be sent; product card sent as text.', $this->platform() ) );

		return $this->send_message( $chat_id, $caption, $reply_markup );
	}

	/**
	 * One sendPhoto call with a URL or a file id.
	 *
	 * @param int|string $chat_id      Chat.
	 * @param string     $photo        URL or file id.
	 * @param string     $caption      Caption.
	 * @param array|null $reply_markup Keyboard.
	 * @return array|WP_Error
	 */
	protected function photo_request( $chat_id, $photo, $caption, $reply_markup ) {
		$payload = array(
			'chat_id' => $chat_id,
			'photo'   => $photo,
			'caption' => $caption,
		);

		if ( ! empty( $reply_markup ) ) {
			$payload['reply_markup'] = $reply_markup;
		}

		return $this->request( 'sendPhoto', $payload );
	}

	/**
	 * Whether a failed call was about the picture itself — as opposed to the
	 * chat (blocked bot, wrong chat id), the token or rate limits, where
	 * retrying with another form of the picture would only fail again.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	protected static function is_media_error( $error ) {
		if ( ! is_wp_error( $error ) || 'repleo_bot_api_error' !== $error->get_error_code() ) {
			return false;
		}

		return ! preg_match( '/chat not found|blocked by the user|user is deactivated|bot was kicked|not enough rights|too many requests|unauthorized|forbidden|chat_id is empty|have no rights/i', $error->get_error_message() );
	}

	/**
	 * Path of an image in this site's uploads folder, or '' when the URL is
	 * somewhere else (or not a usable image).
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	protected function local_image_path( $url ) {
		$url = (string) $url;

		if ( '' === $url || ! function_exists( 'wp_get_upload_dir' ) ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$base    = set_url_scheme( (string) $uploads['baseurl'], 'https' );
		$check   = set_url_scheme( strtok( $url, '?' ), 'https' );

		if ( empty( $uploads['basedir'] ) || 0 !== strpos( $check, trailingslashit( $base ) ) ) {
			return '';
		}

		$relative = rawurldecode( substr( $check, strlen( trailingslashit( $base ) ) ) );
		$path     = realpath( trailingslashit( $uploads['basedir'] ) . $relative );
		$root     = realpath( $uploads['basedir'] );

		// Stay inside the uploads folder, whatever the URL says.
		if ( ! $path || ! $root || 0 !== strpos( $path, trailingslashit( $root ) ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		$type = wp_check_filetype( $path );

		// Ten megabytes is the messengers' upload limit for a photo.
		if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) || filesize( $path ) > 10 * MB_IN_BYTES ) {
			return '';
		}

		return $path;
	}

	/**
	 * Upload a photo from disk (multipart/form-data).
	 *
	 * @param int|string $chat_id      Chat.
	 * @param string     $path         Local file.
	 * @param string     $caption      Caption.
	 * @param array|null $reply_markup Keyboard.
	 * @return array|WP_Error
	 */
	protected function upload_photo( $chat_id, $path, $caption, $reply_markup ) {
		if ( ! $this->is_configured() ) {
			return $this->request( 'sendPhoto', array() ); // Returns the "no token" error.
		}

		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.

		if ( false === $bytes || '' === $bytes ) {
			return new WP_Error( 'repleo_bot_api_error', 'The image file could not be read.' );
		}

		$type     = wp_check_filetype( $path );
		$boundary = 'repleo-bot-' . md5( uniqid( '', true ) );
		$fields   = array(
			'chat_id' => (string) $chat_id,
			'caption' => (string) $caption,
		);

		if ( ! empty( $reply_markup ) ) {
			$fields['reply_markup'] = wp_json_encode( $reply_markup, JSON_UNESCAPED_UNICODE );
		}

		$body = '';

		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . "\r\n"
				. 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n"
				. $value . "\r\n";
		}

		$body .= '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="photo"; filename="photo.' . ( $type['ext'] ? $type['ext'] : 'jpg' ) . '"' . "\r\n"
			. 'Content-Type: ' . $type['type'] . "\r\n\r\n"
			. $bytes . "\r\n"
			. '--' . $boundary . "--\r\n";

		$response = wp_remote_post(
			$this->api_base() . '/sendPhoto',
			array(
				'timeout'     => 45,
				'redirection' => 2,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
					'Accept'       => 'application/json',
				),
				'body'        => $body,
				'user-agent'  => 'RepleoBot/' . REPLEO_BOT_VERSION . '; ' . home_url( '/' ),
			)
		);

		return $this->parse_response( 'sendPhoto (upload)', $response );
	}

	/**
	 * Transient key for a picture's file id on this bot.
	 *
	 * @param string $url  Image URL.
	 * @param string $path Local file (its change time is part of the key).
	 * @return string
	 */
	private function file_id_key( $url, $path ) {
		return 'repleo_bot_fid_' . md5( $this->platform() . '|' . md5( $this->token ) . '|' . $url . '|' . (int) @filemtime( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * @param string $url  Image URL.
	 * @param string $path Local file.
	 * @return string
	 */
	private function cached_file_id( $url, $path ) {
		return (string) get_transient( $this->file_id_key( $url, $path ) );
	}

	/**
	 * Keep the uploaded picture's file id, so the next card reuses it
	 * instead of uploading the same bytes again.
	 *
	 * @param string $url    Image URL.
	 * @param string $path   Local file.
	 * @param array  $result sendPhoto result.
	 */
	private function remember_file_id( $url, $path, $result ) {
		$sizes = isset( $result['result']['photo'] ) && is_array( $result['result']['photo'] ) ? $result['result']['photo'] : array();
		$last  = end( $sizes );

		if ( is_array( $last ) && ! empty( $last['file_id'] ) ) {
			set_transient( $this->file_id_key( $url, $path ), (string) $last['file_id'], 30 * DAY_IN_SECONDS );
		}
	}

	/**
	 * @param string $url  Image URL.
	 * @param string $path Local file.
	 */
	private function forget_file_id( $url, $path ) {
		delete_transient( $this->file_id_key( $url, $path ) );
	}

	/**
	 * Flag set while the messenger cannot fetch this site's images by URL.
	 *
	 * @return string
	 */
	private function url_blocked_key() {
		return 'repleo_bot_photo_url_blocked_' . $this->platform();
	}

	/**
	 * Acknowledge a callback query so the client stops showing a spinner.
	 *
	 * @param string $callback_query_id Callback id.
	 * @param string $text              Optional toast text.
	 * @return array|WP_Error
	 */
	public function answer_callback_query( $callback_query_id, $text = '' ) {
		return $this->request(
			'answerCallbackQuery',
			array(
				'callback_query_id' => $callback_query_id,
				'text'              => $this->truncate( $text, 190 ),
			)
		);
	}

	/**
	 * Register the webhook URL with the platform.
	 *
	 * @param string $url    Webhook endpoint.
	 * @param string $secret Secret token echoed back in a request header.
	 * @return array|WP_Error
	 */
	public function set_webhook( $url, $secret = '' ) {
		$payload = array( 'url' => $url );

		if ( $secret && $this->supports_secret_token() ) {
			$payload['secret_token'] = $secret;
		}

		return $this->request( 'setWebhook', $payload );
	}

	/**
	 * Remove the registered webhook.
	 *
	 * @return array|WP_Error
	 */
	public function delete_webhook() {
		return $this->request( 'deleteWebhook', array() );
	}

	/**
	 * Fetch bot identity — used by the admin connection test.
	 *
	 * @return array|WP_Error
	 */
	public function get_me() {
		return $this->request( 'getMe', array() );
	}

	/**
	 * Whether the platform honours Telegram's secret_token parameter.
	 *
	 * @return bool
	 */
	protected function supports_secret_token() {
		return true;
	}

	/**
	 * Download a file the customer sent, by its file id.
	 *
	 * Both Telegram and Bale expose the same two-step shape: getFile returns
	 * a path, and the path is fetched from a sibling "file" host.
	 *
	 * The bytes are returned rather than a URL on purpose. A messenger file
	 * URL embeds the bot token, so handing that URL to any outside service
	 * would hand over the token with it. And Bale is not reachable from
	 * outside Iran at all, so a URL would be useless there anyway — this
	 * site can reach both, so this site does the fetching.
	 *
	 * @param string $file_id  File id from the update.
	 * @param int    $max_bytes Refuse anything larger.
	 * @return array{bytes:string,name:string}|WP_Error
	 */
	public function download_file( $file_id, $max_bytes = 12582912 ) {
		$file_id = trim( (string) $file_id );

		if ( '' === $file_id ) {
			return new WP_Error( 'repleo_bot_no_file_id', __( 'No file id was supplied.', 'repleo-bot' ) );
		}

		$info = $this->request( 'getFile', array( 'file_id' => $file_id ) );

		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$path = isset( $info['result']['file_path'] ) ? (string) $info['result']['file_path'] : '';

		if ( '' === $path ) {
			return new WP_Error( 'repleo_bot_no_file_path', __( 'The messenger did not return a file path.', 'repleo-bot' ) );
		}

		$size = isset( $info['result']['file_size'] ) ? (int) $info['result']['file_size'] : 0;

		if ( $size > 0 && $size > $max_bytes ) {
			return new WP_Error( 'repleo_bot_file_too_large', __( 'That file is too large to process.', 'repleo-bot' ) );
		}

		$response = wp_remote_get(
			$this->file_base() . '/' . ltrim( $path, '/' ),
			array(
				'timeout'     => 30,
				'redirection' => 2,
				'user-agent'  => 'RepleoBot/' . REPLEO_BOT_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'repleo_bot_file_fetch_failed', __( 'The file could not be downloaded.', 'repleo-bot' ) );
		}

		$bytes = (string) wp_remote_retrieve_body( $response );

		// The declared size can be missing or wrong, so the real length is
		// checked too — this is what actually protects memory.
		if ( '' === $bytes || strlen( $bytes ) > $max_bytes ) {
			return new WP_Error( 'repleo_bot_file_too_large', __( 'That file is too large to process.', 'repleo-bot' ) );
		}

		return array(
			'bytes' => $bytes,
			'name'  => basename( $path ),
		);
	}

	/**
	 * Host that serves downloaded files.
	 *
	 * Derived from the API base so each platform gets it right without a
	 * second constant to keep in sync.
	 *
	 * @return string
	 */
	protected function file_base() {
		return str_replace( '/bot' . $this->token, '/file/bot' . $this->token, $this->api_base() );
	}

	/**
	 * Perform an API call.
	 *
	 * @param string $method  API method name.
	 * @param array  $payload Request body.
	 * @return array|WP_Error Decoded body on success.
	 */
	protected function request( $method, array $payload ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error(
				'repleo_bot_missing_token',
				sprintf(
					/* translators: %s: platform label */
					__( 'No valid token is configured for %s.', 'repleo-bot' ),
					$this->label()
				)
			);
		}

		$url = $this->api_base() . '/' . $method;

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 2,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
				'user-agent'  => 'RepleoBot/' . REPLEO_BOT_VERSION . '; ' . home_url( '/' ),
			)
		);

		return $this->parse_response( $method, $response );
	}

	/**
	 * Turn a raw HTTP response into the decoded body or a WP_Error.
	 *
	 * @param string         $method   API method (for the log).
	 * @param array|WP_Error $response wp_remote_post() result.
	 * @return array|WP_Error
	 */
	protected function parse_response( $method, $response ) {
		if ( is_wp_error( $response ) ) {
			Repleo_Bot_Support_Logger::error(
				sprintf( '[%s] %s transport failure: %s', $this->platform(), $method, $response->get_error_message() )
			);

			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			Repleo_Bot_Support_Logger::error(
				sprintf( '[%s] %s returned an unreadable body (HTTP %d).', $this->platform(), $method, $code )
			);

			return new WP_Error( 'repleo_bot_bad_response', __( 'The messenger API returned an unreadable response.', 'repleo-bot' ) );
		}

		if ( empty( $body['ok'] ) ) {
			$description = isset( $body['description'] ) ? $body['description'] : __( 'Unknown error', 'repleo-bot' );

			Repleo_Bot_Support_Logger::warning(
				sprintf( '[%s] %s rejected: %s', $this->platform(), $method, $description )
			);

			return new WP_Error( 'repleo_bot_api_error', $description, array( 'status' => $code ) );
		}

		Repleo_Bot_Support_Logger::debug( sprintf( '[%s] %s ok', $this->platform(), $method ) );

		return $body;
	}

	/**
	 * Trim a string to a platform-safe length.
	 *
	 * @param string $text  Input.
	 * @param int    $limit Maximum characters.
	 * @return string
	 */
	protected function truncate( $text, $limit ) {
		$text = (string) $text;

		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		return mb_substr( $text, 0, $limit - 1 ) . '…';
	}
}
