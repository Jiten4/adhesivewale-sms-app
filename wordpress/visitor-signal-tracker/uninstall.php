<?php
/**
 * Uninstall: remove tables, options and scheduled events (if the admin chose to).
 *
 * @package VisitorSignalTracker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$vst_settings = get_option( 'vst_settings', array() );
$vst_delete   = ! is_array( $vst_settings ) || ! isset( $vst_settings['delete_on_uninstall'] ) || ! empty( $vst_settings['delete_on_uninstall'] );

wp_clear_scheduled_hook( 'vst_daily_cleanup' );
wp_unschedule_hook( 'vst_send_webhook' );

if ( $vst_delete ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vst_visitors" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vst_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'vst_settings' );
	delete_option( 'vst_db_version' );
	delete_option( 'vst_webhook_log' );
	delete_transient( 'vst_geo_backoff' );
}
