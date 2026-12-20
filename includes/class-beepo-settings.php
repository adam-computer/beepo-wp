<?php
/**
 * Stored settings.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's options. The token and signing secret are kept in their own
 * options with autoload off, so they are not loaded on every page.
 */
class Beepo_Settings {

	const OPTION = 'beepo_settings';
	const TOKEN  = 'beepo_token';
	const SECRET = 'beepo_signing_secret';

	/**
	 * Settings with defaults filled in.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'events'           => array(),
				'checkin_url'      => '',
				'customer_details' => false,
				'form_fields'      => true,
				'order_min_total'  => 0,
				'order_ring'       => false,
				'action_user'      => 0,
			)
		);
	}

	/**
	 * One setting.
	 *
	 * @param string $key     Setting name.
	 * @param mixed  $default Value when not set.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Saves settings.
	 *
	 * @param array $values New values (merged over the old ones).
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/**
	 * The source token (beepo_tk_…).
	 *
	 * @return string
	 */
	public static function token() {
		if ( defined( 'BEEPO_TOKEN' ) ) {
			return (string) BEEPO_TOKEN;
		}
		return (string) get_option( self::TOKEN, '' );
	}

	/**
	 * The signing secret (beepo_sk_…), needed for buttons.
	 *
	 * @return string
	 */
	public static function secret() {
		if ( defined( 'BEEPO_SIGNING_SECRET' ) ) {
			return (string) BEEPO_SIGNING_SECRET;
		}
		return (string) get_option( self::SECRET, '' );
	}

	/**
	 * Whether the site is connected (has a token).
	 *
	 * @return bool
	 */
	public static function connected() {
		return '' !== self::token();
	}

	/**
	 * Whether one event is switched on, and with which priority.
	 *
	 * @param string $event_id Event id like order.created.
	 * @return array{on: bool, priority: string}
	 */
	public static function event( $event_id ) {
		$def    = Beepo_Events::get( $event_id );
		$events = self::get( 'events', array() );
		$saved  = isset( $events[ $event_id ] ) && is_array( $events[ $event_id ] ) ? $events[ $event_id ] : array();
		return array(
			'on'       => isset( $saved['on'] ) ? (bool) $saved['on'] : (bool) ( $def['on'] ?? false ),
			'priority' => isset( $saved['priority'] ) ? (string) $saved['priority'] : (string) ( $def['priority'] ?? 'normal' ),
		);
	}

	/**
	 * Beepo's API address. Change it with the BEEPO_API_URL constant or the beepo_api_url filter.
	 *
	 * @return string
	 */
	public static function api_url() {
		$url = defined( 'BEEPO_API_URL' ) ? (string) BEEPO_API_URL : 'https://api.beepo.dev';
		return untrailingslashit( (string) apply_filters( 'beepo_api_url', $url ) );
	}
}
