<?php
/**
 * Daily data-retention cleanup.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Cron {

	const HOOK = 'vst_daily_cleanup';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cleanup' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_unschedule_hook( VST_Webhook::HOOK );
	}

	/**
	 * Delete visitors (and their sessions) not seen for N days.
	 *
	 * @return int Visitors deleted.
	 */
	public static function cleanup() {
		global $wpdb;
		$days = (int) VST_Settings::get( 'retention_days' );
		if ( $days <= 0 ) {
			return 0;
		}
		$vt     = VST_Installer::visitors_table();
		$st     = VST_Installer::sessions_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$total  = 0;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT visitor_id FROM $vt WHERE last_seen < %s LIMIT 500", $cutoff ) );
			if ( ! $ids ) {
				break;
			}
			$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $st WHERE visitor_id IN ($in)", $ids ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $vt WHERE visitor_id IN ($in)", $ids ) );
			$total += count( $ids );
		} while ( count( $ids ) === 500 );
		// Orphaned / very old session rows.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $st WHERE started_at < %s", $cutoff ) );
		// phpcs:enable
		return $total;
	}
}
