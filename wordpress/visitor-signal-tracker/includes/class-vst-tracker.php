<?php
/**
 * Enqueues the frontend tracker.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Tracker {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'defer' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	public static function enqueue() {
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}
		if ( VST_Settings::get( 'exclude_admins' ) && current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'vst-tracker', VST_URL . 'assets/js/tracker.js', array(), VST_VERSION, true );
		wp_localize_script(
			'vst-tracker',
			'VST_CONFIG',
			array(
				'endpoint'       => esc_url_raw( rest_url( VST_REST::NS . '/collect' ) ),
				'requireConsent' => (bool) VST_Settings::get( 'require_consent' ),
				'respectDnt'     => (bool) VST_Settings::get( 'respect_dnt' ),
				'captureFields'  => (bool) VST_Settings::get( 'capture_form_fields' ),
				'ignoreForms'    => (string) VST_Settings::get( 'ignore_forms' ),
				'secure'         => is_ssl(),
			)
		);
	}

	/** Load the tracker with "defer" so it never blocks rendering. */
	public static function defer( $tag, $handle ) {
		if ( 'vst-tracker' === $handle && false === strpos( $tag, ' defer' ) ) {
			$tag = str_replace( ' src=', ' defer src=', $tag );
		}
		return $tag;
	}

	/** Suggested privacy-policy text (Settings → Privacy). */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'When you visit this website we record technical information about your visit to understand interest in our products and to filter spam and automated traffic: a random visitor ID stored in a first-party cookie (vst_vid) and local storage, your IP address (which may be shortened), approximate location (city, region, country) and internet provider derived from the IP address, device type, operating system, browser, screen size, time zone, browser languages, the pages you visit and whether you submitted a form. If you submit a form, the details you enter may be shared with our customer-relationship (CRM) system. This information is kept for a limited period and then deleted automatically.', 'visitor-signal-tracker' ) . '</p>';
		wp_add_privacy_policy_content( 'Visitor Signal Tracker', wp_kses_post( $text ) );
	}
}
