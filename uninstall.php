<?php
/**
 * Removes everything the plugin stored.
 *
 * @package Beepo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// The token stops working in Beepo too, unless this is a copy of the site (the original keeps it).
$beepo_token = (string) get_option( 'beepo_token', '' );
$beepo_site  = (string) get_option( 'beepo_site', '' );
$beepo_key   = static function ( $url ) {
	$parts = wp_parse_url( (string) $url );
	$port  = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	return preg_replace( '/^www\./', '', strtolower( (string) ( $parts['host'] ?? '' ) ) ) . $port . untrailingslashit( (string) ( $parts['path'] ?? '' ) );
};
if ( 0 === strpos( $beepo_token, 'beepo_tk_' ) && ( '' === $beepo_site || $beepo_key( $beepo_site ) === $beepo_key( home_url() ) ) ) {
	$beepo_api = defined( 'BEEPO_API_URL' ) ? (string) BEEPO_API_URL : 'https://api.beepo.dev';
	wp_remote_post(
		untrailingslashit( $beepo_api ) . '/v1/connect/wordpress/disconnect',
		array(
			'timeout' => 5,
			'headers' => array( 'Authorization' => 'Bearer ' . $beepo_token ),
		)
	);
}

foreach ( array( 'beepo_settings', 'beepo_token', 'beepo_signing_secret', 'beepo_log', 'beepo_heartbeat', 'beepo_quota_remaining', 'beepo_updates_hash', 'beepo_db_version', 'beepo_site', 'beepo_connect_key', 'beepo_connect_key_paused', 'beepo_enroll_error', 'beepo_joined_with_key' ) as $beepo_option ) {
	delete_option( $beepo_option );
}
delete_transient( 'beepo_me' );
delete_transient( 'beepo_failed_logins' );
delete_transient( 'beepo_test_result' );
delete_transient( 'beepo_checkin_test' );
delete_transient( 'beepo_enroll_wait' );
delete_option( 'beepo_button_test' );
delete_option( 'beepo_cron_checked' );
delete_option( 'beepo_ssl_sent' );
delete_option( 'beepo_connect_state' );
delete_transient( 'beepo_connect_error' );
delete_transient( 'beepo_downtime_error' );
delete_transient( 'beepo_agency' );
delete_metadata( 'user', 0, 'beepo_notice_dismissed', '', true );
delete_metadata( 'user', 0, 'beepo_devices', '', true );
delete_metadata( 'user', 0, 'beepo_logged_out', '', true );
foreach ( array( 'beepo_flush', 'beepo_heartbeat', 'beepo_daily', 'beepo_daily_summary', 'beepo_enroll', 'beepo_dashboard_report' ) as $beepo_hook ) {
	wp_clear_scheduled_hook( $beepo_hook );
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}beepo_queue" );
