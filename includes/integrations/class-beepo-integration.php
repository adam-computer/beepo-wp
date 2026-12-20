<?php
/**
 * Integration base class.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * An integration listens to hooks of WordPress or another plugin and turns them into cards.
 */
abstract class Beepo_Integration {

	/**
	 * Id, like woo.
	 *
	 * @return string
	 */
	abstract public function id();

	/**
	 * Name shown on the settings page.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * Events it can send: id => label, help, on (default), priority (default).
	 *
	 * @return array
	 */
	abstract public function events();

	/**
	 * Adds its hooks. Only called when is_available().
	 */
	abstract public function register();

	/**
	 * Whether the plugin it watches is active.
	 *
	 * @return bool
	 */
	public function is_available() {
		return true;
	}

	/**
	 * Shown when not available, like "Install WooCommerce to use these".
	 *
	 * @return string
	 */
	public function unavailable_note() {
		return '';
	}

	/**
	 * A line under its events on the settings page, when available.
	 *
	 * @return string
	 */
	public function settings_note() {
		return '';
	}

	/**
	 * Whether an event is on (to skip work for events nobody wants).
	 *
	 * @param string $event_id Event id.
	 * @return bool
	 */
	protected function on( $event_id ) {
		$setting = Beepo_Settings::event( $event_id );
		return $setting['on'] && Beepo_Settings::connected();
	}
}
