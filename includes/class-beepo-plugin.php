<?php
/**
 * Wires the plugin together.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap, activation and cron schedules.
 */
class Beepo_Plugin {

	/**
	 * Integrations that are loaded, keyed by id.
	 *
	 * @var Beepo_Integration[]
	 */
	private static $integrations = array();

	/**
	 * Loads every part once all plugins are loaded, so integrations can see WooCommerce and form plugins.
	 */
	public static function boot() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );

		foreach ( self::integrations() as $integration ) {
			if ( $integration->is_available() ) {
				$integration->register();
			}
		}

		Beepo_Queue::init();
		Beepo_Actions::init();
		Beepo_Heartbeat::init();
		Beepo_Enroll::init();
		Beepo_Dashboard::init();
		Beepo_Site_Health::init();
		if ( is_admin() ) {
			Beepo_Admin::init();
		}
		// Checking schedules builds their translated labels, so wait for init.
		add_action( 'init', array( __CLASS__, 'ensure_cron' ) );
		// Keys saved before 0.2.0 don't know their site yet: this is it.
		if ( Beepo_Settings::connected() && false === get_option( Beepo_Settings::SITE, false ) ) {
			Beepo_Settings::remember_site();
		}
	}

	/**
	 * All integrations, available or not (the settings page lists both).
	 *
	 * @return Beepo_Integration[]
	 */
	public static function integrations() {
		// Built on first use: a fatal error during plugin loading needs the event list before boot().
		if ( self::$integrations ) {
			return self::$integrations;
		}
		$list = array( new Beepo_Site(), new Beepo_Security(), new Beepo_Content(), new Beepo_Forms(), new Beepo_Woo(), new Beepo_Bookings() );
		/**
		 * Add-ons add their own integrations here, like Beepo for MainWP. Each one extends Beepo_Integration.
		 *
		 * @param Beepo_Integration[] $list Integrations.
		 */
		$list  = apply_filters( 'beepo_integrations', $list );
		$built = array();
		foreach ( $list as $integration ) {
			if ( $integration instanceof Beepo_Integration ) {
				$built[ $integration->id() ] = $integration;
			}
		}
		// Too early for add-ons to have hooked in: don't keep this list.
		if ( ! did_action( 'plugins_loaded' ) ) {
			return $built;
		}
		self::$integrations = $built;
		return self::$integrations;
	}

	/**
	 * Adds the one-minute and five-minute schedules.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['beepo_minute']  = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Beepo)', 'beepo' ),
		);
		$schedules['beepo_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Beepo)', 'beepo' ),
		);
		return $schedules;
	}

	/**
	 * Schedules the recurring jobs if they are missing.
	 */
	public static function ensure_cron() {
		$jobs = array(
			'beepo_flush'     => 'beepo_minute',
			'beepo_heartbeat' => 'beepo_5min',
			'beepo_daily'     => 'daily',
		);
		foreach ( $jobs as $hook => $schedule ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + 60, $schedule, $hook );
			}
		}
	}

	/**
	 * Creates the queue table.
	 */
	public static function activate() {
		Beepo_Queue::install();
		// A key set before activation (the zip with the key inside, wp-config, the key plugin): join now,
		// in this request, so a site with WP-Cron turned off joins too. Cron tries again if this fails.
		if ( '' !== Beepo_Enroll::key() ) {
			// Keys from an earlier join may point at a source Beepo has since deleted: check before trusting them.
			Beepo_Enroll::check_token();
			Beepo_Actions::adopt_user();
			if ( null === Beepo_Enroll::run() ) {
				Beepo_Enroll::soon();
			}
		}
	}

	/**
	 * Removes scheduled jobs. Settings stay until the plugin is deleted.
	 */
	public static function deactivate() {
		foreach ( array( 'beepo_flush', 'beepo_heartbeat', 'beepo_daily', 'beepo_daily_summary', 'beepo_enroll', 'beepo_dashboard_report' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
