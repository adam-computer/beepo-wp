<?php
/**
 * A MainWP Dashboard tells Beepo it is one, and how many client sites it manages, so agency setup in
 * Beepo can show how many of them joined ("12 of 40").
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reports the dashboard's site count: when it connects, once a day, and soon after a site is added or removed.
 */
class Beepo_Dashboard {

	const HOOK = 'beepo_dashboard_report';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'beepo_daily', array( __CLASS__, 'report' ) );
		add_action( self::HOOK, array( __CLASS__, 'report' ) );
		add_action( 'mainwp_added_new_site', array( __CLASS__, 'soon' ) );
		add_action( 'mainwp_delete_site', array( __CLASS__, 'soon' ) );
	}

	/**
	 * What this site is besides a site: a MainWP Dashboard and its number of client sites, or null.
	 *
	 * @return array|null
	 */
	public static function info() {
		if ( ! class_exists( '\MainWP\Dashboard\MainWP_DB' ) ) {
			return null;
		}
		$sites = null;
		try {
			$db = \MainWP\Dashboard\MainWP_DB::instance();
			if ( method_exists( $db, 'get_websites_count' ) ) {
				$sites = (int) $db->get_websites_count( null, true );
			}
		} catch ( \Throwable $e ) {
			$sites = null;
		}
		return array(
			'kind'  => 'mainwp',
			'sites' => $sites,
		);
	}

	/**
	 * Reports in a minute, once, after MainWP adds or removes a site.
	 */
	public static function soon() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Sends the count to Beepo.
	 */
	public static function report() {
		$info  = self::info();
		$token = Beepo_Settings::token();
		if ( null === $info || '' === $token || '' !== Beepo_Settings::copy_of() ) {
			return;
		}
		wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/dashboard',
			array(
				'timeout' => 5,
				'headers' => array(
					'content-type'  => 'application/json',
					'Authorization' => 'Bearer ' . $token,
				),
				'body'    => wp_json_encode( $info ),
			)
		);
	}
}
