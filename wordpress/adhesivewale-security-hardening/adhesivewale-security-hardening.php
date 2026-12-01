<?php
/**
 * Plugin Name: Adhesivewale Security Hardening
 * Description: Adds browser security headers, hides WordPress / WooCommerce / PHP version numbers and removes the public readme.html and license.txt files. Just activate — no settings.
 * Version:     1.0.0
 * Author:      Adhesivewale
 * License:     GPL-2.0-or-later
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_Security_Hardening {

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'remove_info_files' ) );
		// WordPress puts readme.html / license.txt back after every core update.
		add_action( 'upgrader_process_complete', array( __CLASS__, 'remove_info_files' ), 20 );

		add_action( 'send_headers', array( __CLASS__, 'headers' ) );
		add_action( 'admin_init', array( __CLASS__, 'headers' ) );
		add_action( 'login_init', array( __CLASS__, 'headers' ) );

		// Hide version numbers.
		add_filter( 'the_generator', '__return_empty_string' );
		remove_action( 'wp_head', 'wp_generator' );
		add_filter( 'style_loader_src', array( __CLASS__, 'strip_core_version' ), 20 );
		add_filter( 'script_loader_src', array( __CLASS__, 'strip_core_version' ), 20 );

		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Security headers on every page. */
	public static function headers() {
		if ( headers_sent() ) {
			return;
		}
		if ( function_exists( 'header_remove' ) ) {
			header_remove( 'X-Powered-By' );
		}
		if ( is_ssl() ) {
			header( 'Strict-Transport-Security: max-age=31536000' );
		}
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(self)' );
	}

	/** Remove "?ver=7.1.5" (the WordPress version) from core CSS/JS links. */
	public static function strip_core_version( $src ) {
		global $wp_version;
		if ( $src && false !== strpos( $src, 'ver=' . $wp_version ) ) {
			$src = remove_query_arg( 'ver', $src );
		}
		return $src;
	}

	/** Delete files that reveal the WordPress version. */
	public static function remove_info_files() {
		foreach ( array( 'readme.html', 'license.txt', 'wp-config-sample.php' ) as $f ) {
			$path = ABSPATH . $f;
			if ( file_exists( $path ) && is_writable( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		update_option( 'aw_hardening_checked', time(), false );
	}

	/** One-time confirmation after activation. */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || get_option( 'aw_hardening_notice_done' ) ) {
			return;
		}
		$left = array();
		foreach ( array( 'readme.html', 'license.txt' ) as $f ) {
			if ( file_exists( ABSPATH . $f ) ) {
				$left[] = $f;
			}
		}
		echo '<div class="notice notice-success is-dismissible"><p><strong>Adhesivewale Security Hardening is active.</strong> Security headers are on and version numbers are hidden.';
		if ( $left ) {
			echo ' Could not delete: ' . esc_html( implode( ', ', $left ) ) . ' — delete them in your hosting File Manager.';
		}
		echo '</p></div>';
		update_option( 'aw_hardening_notice_done', 1, false );
	}
}

AW_Security_Hardening::init();
