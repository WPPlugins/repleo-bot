<?php
/**
 * Environment report and log viewer.
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Admin_System_Status {

	/**
	 * Render the tab.
	 */
	public function render() {
		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Environment', 'repleo-bot' ) . '</h2>';
		echo '<table class="widefat striped repleo-bot-status"><tbody>';

		foreach ( $this->checks() as $check ) {
			printf(
				'<tr><td class="repleo-bot-status-label">%1$s</td><td><span class="repleo-bot-badge repleo-bot-badge-%2$s">%3$s</span> <bdi>%4$s</bdi></td></tr>',
				esc_html( $check['label'] ),
				esc_attr( $check['state'] ),
				esc_html( $check['state_label'] ),
				esc_html( $check['detail'] )
			);
		}

		echo '</tbody></table>';
		echo '</div>';

		$this->render_logs();
	}

	/**
	 * Build the check list.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function checks() {
		$checks = array();

		$checks[] = $this->boolean_check(
			__( 'WooCommerce', 'repleo-bot' ),
			Repleo_Bot_WooCommerce_Bootstrap::is_active(),
			defined( 'WC_VERSION' ) ? 'v' . WC_VERSION : '',
			__( 'Install and activate WooCommerce.', 'repleo-bot' )
		);

		$checks[] = $this->boolean_check(
			__( 'PHP version', 'repleo-bot' ),
			version_compare( PHP_VERSION, '7.4', '>=' ),
			PHP_VERSION,
			__( 'PHP 7.4 or newer is required.', 'repleo-bot' )
		);

		$checks[] = $this->boolean_check(
			__( 'Site over HTTPS', 'repleo-bot' ),
			is_ssl() || 0 === strpos( home_url(), 'https://' ),
			home_url( '/' ),
			__( 'Both platforms require an HTTPS webhook URL.', 'repleo-bot' )
		);

		$checks[] = $this->boolean_check(
			__( 'REST API reachable', 'repleo-bot' ),
			$this->rest_reachable(),
			rest_url( Repleo_Bot_Webhook_Rest_Controller::NAMESPACE_V1 ),
			__( 'A security plugin or server rule may be blocking the REST API.', 'repleo-bot' )
		);

		$checks[] = $this->boolean_check(
			__( 'Background response', 'repleo-bot' ),
			function_exists( 'fastcgi_finish_request' ),
			function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request()' : 'flush()',
			__( 'Without PHP-FPM the bot still works but replies a little slower.', 'repleo-bot' )
		);

		foreach ( Repleo_Bot_API_Client_Factory::platforms() as $platform ) {
			$client = Repleo_Bot_API_Client_Factory::get( $platform );

			if ( ! $client ) {
				continue;
			}

			$checks[] = $this->boolean_check(
				sprintf(
					/* translators: %s: platform label */
					__( '%s token', 'repleo-bot' ),
					$client->label()
				),
				$client->is_configured(),
				$client->is_configured() ? Repleo_Bot_Support_Redactor::mask( (string) Repleo_Bot_Support_Options::get( $platform . '_token' ) ) : '',
				__( 'Not configured.', 'repleo-bot' )
			);
		}

		$ai       = new Repleo_Bot_AI_Repleo_Client();
		$checks[] = $this->boolean_check(
			__( 'AI assistant', 'repleo-bot' ),
			$ai->is_available(),
			implode( '  →  ', Repleo_Bot_Support_Route::urls( Repleo_Bot_AI_Repleo_Client::PATH ) ),
			__( 'Disabled or missing a token.', 'repleo-bot' )
		);

		$checks[] = $this->sync_check();

		return $checks;
	}

	/**
	 * Product sync row.
	 *
	 * @return array<string,string>
	 */
	private function sync_check() {
		if ( Repleo_Bot_Sync_Module::legacy_active() ) {
			return array(
				'label'       => __( 'Product sync', 'repleo-bot' ),
				'state'       => 'warn',
				'state_label' => __( 'Attention', 'repleo-bot' ),
				'detail'      => __( 'The old "Repleo Smart Sync" plugin is still active; deactivate it.', 'repleo-bot' ),
			);
		}

		$stats = (array) get_option( 'repleo_last_stats', array() );
		$token = (string) get_option( 'repleo_api_token', '' );
		$ok    = '' !== $token && ( empty( $stats['status'] ) || 'error' !== $stats['status'] );

		return $this->boolean_check(
			__( 'Product sync', 'repleo-bot' ),
			$ok,
			! empty( $stats['time'] ) ? (string) $stats['status'] . ' · ' . (string) $stats['time'] : __( 'Not run yet.', 'repleo-bot' ),
			'' === $token ? __( 'No Repleo token yet — enter it on the AI tab.', 'repleo-bot' ) : __( 'The last sync failed.', 'repleo-bot' )
		);
	}

	/**
	 * Build one row.
	 *
	 * @param string $label   Row label.
	 * @param bool   $ok      Pass/fail.
	 * @param string $detail  Detail shown when passing.
	 * @param string $hint    Detail shown when failing.
	 * @return array<string,string>
	 */
	private function boolean_check( $label, $ok, $detail, $hint ) {
		return array(
			'label'       => $label,
			'state'       => $ok ? 'ok' : 'warn',
			'state_label' => $ok ? __( 'OK', 'repleo-bot' ) : __( 'Attention', 'repleo-bot' ),
			'detail'      => $ok ? $detail : $hint,
		);
	}

	/**
	 * Loopback test against our own REST namespace.
	 *
	 * @return bool
	 */
	private function rest_reachable() {
		$response = wp_remote_get(
			rest_url( Repleo_Bot_Webhook_Rest_Controller::NAMESPACE_V1 ),
			array(
				'timeout'   => 8,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		return in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 404 ), true );
	}

	/**
	 * Log table.
	 */
	private function render_logs() {
		$entries = Repleo_Bot_Support_Logger::recent( 60 );

		echo '<div class="repleo-bot-card">';
		echo '<h2>' . esc_html__( 'Recent activity', 'repleo-bot' ) . '</h2>';

		if ( empty( $entries ) ) {
			echo '<p>' . esc_html__( 'No entries yet.', 'repleo-bot' ) . '</p>';
		} else {
			echo '<table class="widefat striped repleo-bot-logs"><thead><tr>';
			echo '<th>' . esc_html__( 'Time', 'repleo-bot' ) . '</th>';
			echo '<th>' . esc_html__( 'Level', 'repleo-bot' ) . '</th>';
			echo '<th>' . esc_html__( 'Message', 'repleo-bot' ) . '</th>';
			echo '</tr></thead><tbody>';

			foreach ( $entries as $entry ) {
				printf(
					'<tr><td>%1$s</td><td><span class="repleo-bot-badge repleo-bot-badge-%2$s">%2$s</span></td><td><code>%3$s</code></td></tr>',
					esc_html( wp_date( 'Y-m-d H:i:s', $entry['time'] ) ),
					esc_attr( $entry['level'] ),
					esc_html( $entry['message'] )
				);
			}

			echo '</tbody></table>';
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=repleo_bot_clear_logs' ),
			'repleo_bot_clear_logs'
		);

		echo '<p><a href="' . esc_url( $url ) . '" class="button">' .
			esc_html__( 'Clear log buffer', 'repleo-bot' ) . '</a></p>';
		echo '</div>';
	}
}
