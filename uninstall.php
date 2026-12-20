<?php
/**
 * Removes everything the plugin stored.
 *
 * @package Beepo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'beepo_settings', 'beepo_token', 'beepo_signing_secret', 'beepo_log', 'beepo_heartbeat', 'beepo_quota_remaining', 'beepo_updates_hash', 'beepo_db_version' ) as $beepo_option ) {
	delete_option( $beepo_option );
}
delete_transient( 'beepo_me' );
delete_transient( 'beepo_failed_logins' );
delete_transient( 'beepo_test_result' );
delete_option( 'beepo_button_test' );
delete_option( 'beepo_connect_state' );
delete_transient( 'beepo_connect_error' );
delete_metadata( 'user', 0, 'beepo_notice_dismissed', '', true );
foreach ( array( 'beepo_flush', 'beepo_heartbeat', 'beepo_daily' ) as $beepo_hook ) {
	wp_clear_scheduled_hook( $beepo_hook );
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}beepo_queue" );
