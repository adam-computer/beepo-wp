<?php
/**
 * HTTP client for Beepo's API.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Posts cards to POST /v1/events with the source token.
 */
class Beepo_Client {

	/**
	 * Sends one card.
	 *
	 * @param array $card    Beepo event fields.
	 * @param int   $timeout Seconds to wait.
	 * @return array{ok: bool, retry: bool, code: int, error: string, quota_remaining: ?int}
	 */
	public static function send( array $card, $timeout = 5 ) {
		$token = Beepo_Settings::token();
		if ( '' === $token ) {
			return array(
				'ok'              => false,
				'retry'           => false,
				'code'            => 0,
				'error'           => __( 'No source token saved.', 'beepo' ),
				'quota_remaining' => null,
			);
		}
		$copy_of = Beepo_Settings::copy_of();
		if ( '' !== $copy_of ) {
			return array(
				'ok'              => false,
				'retry'           => false,
				'code'            => 0,
				/* translators: %s: the original site's address */
				'error'           => sprintf( __( 'Paused: this looks like a copy of %s.', 'beepo' ), $copy_of ),
				'quota_remaining' => null,
			);
		}

		$response = wp_remote_post(
			Beepo_Settings::api_url() . '/v1/events',
			array(
				'timeout'    => $timeout,
				'headers'    => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'user-agent' => 'beepo-wordpress/' . BEEPO_VERSION . '; ' . home_url( '/' ),
				'body'       => wp_json_encode( $card ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'              => false,
				'retry'           => true,
				'code'            => 0,
				'error'           => $response->get_error_message(),
				'quota_remaining' => null,
			);
		}

		$code      = (int) wp_remote_retrieve_response_code( $response );
		$remaining = wp_remote_retrieve_header( $response, 'x-beepo-quota-remaining' );
		if ( '' !== $remaining ) {
			update_option( 'beepo_quota_remaining', (int) $remaining, false );
		}

		if ( 401 === $code ) {
			Beepo_Enroll::token_gone();
		}

		$error = '';
		if ( $code >= 400 ) {
			$body  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$error = is_array( $body ) && isset( $body['error'] ) ? $body['error'] : wp_remote_retrieve_response_message( $response );
			$error = Beepo_Settings::clean_text( $error );
		}

		return array(
			// 409 = Beepo already has this card (same dedupe_key): nothing to resend.
			'ok'              => ( $code >= 200 && $code < 300 ) || 409 === $code,
			'retry'           => 429 === $code || $code >= 500,
			'code'            => $code,
			'error'           => $error,
			'quota_remaining' => '' === $remaining ? null : (int) $remaining,
		);
	}

	/**
	 * Calls Beepo's /v1/me to check the token and get the chat's name.
	 *
	 * @return array|WP_Error Decoded body or an error.
	 */
	public static function me() {
		$response = wp_remote_get(
			Beepo_Settings::api_url() . '/v1/me',
			array(
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . Beepo_Settings::token() ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 401 === $code ) {
			Beepo_Enroll::token_gone();
		}
		if ( 200 !== $code || ! is_array( $body ) ) {
			$message = is_array( $body ) && isset( $body['error'] ) ? Beepo_Settings::clean_text( $body['error'] ) : sprintf( 'HTTP %d', $code );
			return new WP_Error( 'beepo_me', $message );
		}
		// Only what the settings page shows: it is cached.
		$me = array();
		if ( isset( $body['chat']['name'] ) ) {
			$me['chat'] = array(
				'id'   => Beepo_Settings::clean_text( $body['chat']['id'] ?? '' ),
				'name' => Beepo_Settings::clean_text( $body['chat']['name'] ),
			);
		}
		return $me;
	}
}
