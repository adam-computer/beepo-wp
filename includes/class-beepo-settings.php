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
	const SITE   = 'beepo_site';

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
				'checkin_auto'     => false,
				'customer_details' => false,
				'form_fields'      => false,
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
	 * A key from Beepo's answer, when it looks like one.
	 *
	 * @param mixed  $value  Value from the response.
	 * @param string $prefix beepo_tk_, beepo_sk_ or beepo_wpk_.
	 * @return string The key, or '' when it isn't one.
	 */
	public static function clean_key( $value, $prefix ) {
		$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
		return preg_match( '/^' . preg_quote( $prefix, '/' ) . '[A-Za-z0-9_-]{16,200}$/', $value ) ? $value : '';
	}

	/**
	 * Short plain text from Beepo's answer, like an error message or a chat name.
	 *
	 * @param mixed $value Value from the response.
	 * @return string
	 */
	public static function clean_text( $value ) {
		return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, 300 ) : '';
	}

	/**
	 * Saves the token and signing secret from Beepo's answer, only when both look like keys.
	 *
	 * @param mixed $body Decoded response.
	 * @return bool Whether they were saved.
	 */
	public static function save_keys( $body ) {
		$token  = is_array( $body ) ? self::clean_key( $body['token'] ?? '', 'beepo_tk_' ) : '';
		$secret = is_array( $body ) ? self::clean_key( $body['signing_secret'] ?? '', 'beepo_sk_' ) : '';
		if ( '' === $token || '' === $secret ) {
			return false;
		}
		update_option( self::TOKEN, $token, false );
		update_option( self::SECRET, $secret, false );
		self::remember_site();
		return true;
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
	 * Remembers the address the keys belong to, so a copy of the site (staging, a clone) can tell.
	 */
	public static function remember_site() {
		update_option( self::SITE, home_url(), false );
	}

	/**
	 * A site address without scheme or trailing slash: moving from http to https is still the same site.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function site_key( $url ) {
		$parts = wp_parse_url( (string) $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port  = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		return preg_replace( '/^www\./', '', $host ) . $port . untrailingslashit( (string) ( $parts['path'] ?? '' ) );
	}

	/**
	 * When this looks like a copy of the site the keys were made for (staging, a clone, a move), the
	 * address they were made for. Nothing is sent from a copy until someone says what it is.
	 *
	 * @return string Original address, or '' when this is the site.
	 */
	public static function copy_of() {
		if ( ! self::connected() ) {
			return '';
		}
		$saved = (string) get_option( self::SITE, '' );
		return '' !== $saved && self::site_key( $saved ) !== self::site_key( home_url() ) ? $saved : '';
	}

	/**
	 * Forgets the keys on this site only (a copy: the original keeps them).
	 */
	public static function forget_keys() {
		// An agency key on this site would join it again right away.
		Beepo_Enroll::pause();
		delete_option( self::TOKEN );
		delete_option( self::SECRET );
		delete_option( self::SITE );
		delete_transient( 'beepo_me' );
		delete_transient( 'beepo_test_result' );
		delete_option( 'beepo_button_test' );
		// Beepo deletes the check-in it made for this site when the keys stop working.
		if ( self::get( 'checkin_auto' ) ) {
			self::update(
				array(
					'checkin_url'  => '',
					'checkin_auto' => false,
				)
			);
			delete_option( 'beepo_heartbeat' );
		}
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
