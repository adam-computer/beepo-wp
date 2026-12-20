<?php
/**
 * Site Health tests.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds two tests to Tools › Site Health: can the site reach Beepo, and is WP-Cron running.
 */
class Beepo_Site_Health {

	/**
	 * Hooks the tests.
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
	}

	/**
	 * Registers the tests.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function tests( $tests ) {
		if ( ! Beepo_Settings::connected() ) {
			return $tests;
		}
		$tests['direct']['beepo_api']  = array(
			'label' => __( 'Beepo can be reached', 'beepo' ),
			'test'  => array( __CLASS__, 'test_api' ),
		);
		$tests['direct']['beepo_cron'] = array(
			'label' => __( 'Beepo cards are being sent', 'beepo' ),
			'test'  => array( __CLASS__, 'test_cron' ),
		);
		return $tests;
	}

	/**
	 * Calls /v1/me.
	 *
	 * @return array
	 */
	public static function test_api() {
		$me     = Beepo_Client::me();
		$ok     = ! is_wp_error( $me );
		$result = array(
			'label'       => $ok ? __( 'Beepo can be reached', 'beepo' ) : __( 'Beepo can’t be reached', 'beepo' ),
			'status'      => $ok ? 'good' : 'critical',
			'badge'       => array(
				'label' => 'Beepo',
				'color' => $ok ? 'blue' : 'red',
			),
			'description' => '<p>' . ( $ok
				? esc_html__( 'The site can send cards to Beepo.', 'beepo' )
				/* translators: %s: error message */
				: esc_html( sprintf( __( 'Sending to Beepo failed: %s. Check the token in Settings › Beepo, or ask your host whether outgoing requests are blocked.', 'beepo' ), $me->get_error_message() ) ) ) . '</p>',
			'test'        => 'beepo_api',
		);
		return $result;
	}

	/**
	 * Looks for cards stuck in the queue, which means WP-Cron isn't running.
	 *
	 * @return array
	 */
	public static function test_cron() {
		global $wpdb;
		$table = Beepo_Queue::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefix plus a fixed name.
		$stuck = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE next_at < %d", time() - 15 * MINUTE_IN_SECONDS ) );
		$ok    = 0 === $stuck;
		return array(
			'label'       => $ok ? __( 'Beepo cards are being sent', 'beepo' ) : __( 'Beepo cards are waiting to be sent', 'beepo' ),
			'status'      => $ok ? 'good' : 'recommended',
			'badge'       => array(
				'label' => 'Beepo',
				'color' => $ok ? 'blue' : 'orange',
			),
			'description' => '<p>' . ( $ok
				? esc_html__( 'No cards are stuck in the queue.', 'beepo' )
				/* translators: %d: number of cards */
				: esc_html( sprintf( _n( '%d card has waited more than 15 minutes. WP-Cron may be turned off: set up a real cron job that calls wp-cron.php.', '%d cards have waited more than 15 minutes. WP-Cron may be turned off: set up a real cron job that calls wp-cron.php.', $stuck, 'beepo' ), $stuck ) ) ) . '</p>',
			'test'        => 'beepo_cron',
		);
	}
}
