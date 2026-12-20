<?php
/**
 * Check-in heartbeat.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pings a Beepo check-in URL every 5 minutes from WP-Cron. When the pings stop (the site is down,
 * or WP-Cron stopped running) Beepo posts a "missed" card.
 */
class Beepo_Heartbeat {

	/**
	 * Hooks the cron job.
	 */
	public static function init() {
		add_action( 'beepo_heartbeat', array( __CLASS__, 'ping' ) );
	}

	/**
	 * Whether a URL looks like a Beepo check-in URL.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function valid_url( $url ) {
		return (bool) preg_match( '#^https://[a-z0-9.-]+/c/[A-Za-z0-9_-]+/?$#', $url );
	}

	/**
	 * Sends the ping.
	 */
	public static function ping() {
		$url = (string) Beepo_Settings::get( 'checkin_url', '' );
		// A copy of the site (staging) mustn't tell Beepo the real site is up.
		if ( '' === $url || '' !== Beepo_Settings::copy_of() ) {
			return;
		}
		$response = wp_remote_get( $url, array( 'timeout' => 5 ) );
		$ok       = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		update_option(
			'beepo_heartbeat',
			array(
				'time' => time(),
				'ok'   => $ok,
			),
			false
		);
	}
}
