<?php
/**
 * Database tables, activation and upgrades.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Installer {

	public static function visitors_table() {
		global $wpdb;
		return $wpdb->prefix . 'vst_visitors';
	}

	public static function sessions_table() {
		global $wpdb;
		return $wpdb->prefix . 'vst_sessions';
	}

	public static function activate() {
		self::create_tables();
		if ( false === get_option( VST_Settings::OPTION, false ) ) {
			add_option( VST_Settings::OPTION, VST_Settings::defaults() );
		}
		VST_Cron::schedule();
	}

	public static function deactivate() {
		VST_Cron::unschedule();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'vst_db_version' ) !== VST_DB_VERSION ) {
			self::create_tables();
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$v       = self::visitors_table();
		$s       = self::sessions_table();

		dbDelta(
			"CREATE TABLE $v (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				visitor_id char(36) NOT NULL,
				ip varchar(45) NOT NULL DEFAULT '',
				ip_hash char(64) NOT NULL DEFAULT '',
				country varchar(80) NOT NULL DEFAULT '',
				country_code char(2) NOT NULL DEFAULT '',
				region varchar(100) NOT NULL DEFAULT '',
				city varchar(100) NOT NULL DEFAULT '',
				isp varchar(191) NOT NULL DEFAULT '',
				asn varchar(191) NOT NULL DEFAULT '',
				connection_type varchar(40) NOT NULL DEFAULT '',
				geo_timezone varchar(64) NOT NULL DEFAULT '',
				browser_timezone varchar(64) NOT NULL DEFAULT '',
				languages varchar(191) NOT NULL DEFAULT '',
				os varchar(40) NOT NULL DEFAULT '',
				os_version varchar(40) NOT NULL DEFAULT '',
				device_type varchar(16) NOT NULL DEFAULT '',
				browser varchar(40) NOT NULL DEFAULT '',
				browser_version varchar(40) NOT NULL DEFAULT '',
				screen varchar(20) NOT NULL DEFAULT '',
				user_agent varchar(512) NOT NULL DEFAULT '',
				signals text NULL,
				quality varchar(16) NOT NULL DEFAULT 'HUMAN',
				quality_reasons text NULL,
				is_hot tinyint(1) NOT NULL DEFAULT 0,
				hot_reason varchar(191) NOT NULL DEFAULT '',
				hot_at datetime NULL DEFAULT NULL,
				form_status varchar(16) NOT NULL DEFAULT 'not_filled',
				form_submitted_at datetime NULL DEFAULT NULL,
				lead_data longtext NULL,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				total_sessions int(10) unsigned NOT NULL DEFAULT 0,
				total_pageviews int(10) unsigned NOT NULL DEFAULT 0,
				total_events int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY visitor_id (visitor_id),
				KEY quality (quality),
				KEY is_hot (is_hot),
				KEY form_status (form_status),
				KEY last_seen (last_seen)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE $s (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id char(36) NOT NULL,
				visitor_id char(36) NOT NULL,
				ip varchar(45) NOT NULL DEFAULT '',
				started_at datetime NOT NULL,
				last_activity datetime NOT NULL,
				landing_page varchar(255) NOT NULL DEFAULT '',
				referrer varchar(255) NOT NULL DEFAULT '',
				utm_source varchar(100) NOT NULL DEFAULT '',
				utm_medium varchar(100) NOT NULL DEFAULT '',
				utm_campaign varchar(100) NOT NULL DEFAULT '',
				pages longtext NULL,
				pageviews int(10) unsigned NOT NULL DEFAULT 0,
				interactions int(10) unsigned NOT NULL DEFAULT 0,
				duration int(10) unsigned NOT NULL DEFAULT 0,
				form_status varchar(16) NOT NULL DEFAULT 'not_filled',
				PRIMARY KEY  (id),
				UNIQUE KEY session_id (session_id),
				KEY visitor_id (visitor_id),
				KEY last_activity (last_activity),
				KEY started_at (started_at)
			) $charset;"
		);

		update_option( 'vst_db_version', VST_DB_VERSION );
	}

	/** Drop everything (used by uninstall and "Delete all data"). */
	public static function drop_data( $drop_tables = false ) {
		global $wpdb;
		$v = self::visitors_table();
		$s = self::sessions_table();
		if ( $drop_tables ) {
			$wpdb->query( "DROP TABLE IF EXISTS $v" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS $s" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$wpdb->query( "DELETE FROM $v" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM $s" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}
