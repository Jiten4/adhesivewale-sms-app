<?php
/**
 * CRM webhook: pushes HUMAN leads (form submissions / hot leads) with all
 * captured signals. Bots, VPN mismatches and incognito visitors are filtered out.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Webhook {

	const HOOK        = 'vst_send_webhook';
	const LOG         = 'vst_webhook_log';
	const MAX_RETRIES = 3;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 3 );
	}

	/**
	 * Queue a webhook (sent ~30s later in the background so the visitor's
	 * request is never slowed down, and so form data from server hooks is merged in).
	 *
	 * @param string $vid   Visitor id.
	 * @param string $event form_submitted | hot_lead.
	 */
	public static function queue( $vid, $event ) {
		if ( '' === VST_Settings::get( 'webhook_url' ) ) {
			return;
		}
		if ( 'form_submitted' === $event && ! VST_Settings::get( 'webhook_on_form' ) ) {
			return;
		}
		if ( 'hot_lead' === $event && ! VST_Settings::get( 'webhook_on_hot' ) ) {
			return;
		}
		$lock = 'vst_whq_' . md5( $vid . '|' . $event );
		if ( get_transient( $lock ) ) {
			return; // Already queued in the last 10 minutes.
		}
		set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
		wp_schedule_single_event( time() + 30, self::HOOK, array( $vid, $event, 1 ) );
	}

	/** Build the JSON payload. */
	public static function payload( $vid, $event ) {
		$p = VST_REST::get_visitor( $vid, 20 );
		if ( ! $p ) {
			return null;
		}
		$subs   = $p['lead']['submissions'];
		$latest = $subs ? end( $subs ) : null;
		$sessions = array_slice( $p['timeline'], -10 );
		foreach ( $sessions as &$s ) {
			$s['pages'] = array_values( array_unique( wp_list_pluck( $s['pages'], 'url' ) ) );
		}
		unset( $s );
		return array(
			'event'    => $event,
			'sent_at'  => gmdate( 'c' ),
			'site'     => home_url(),
			'lead'     => $latest ? array(
				'submitted_at' => $latest['at'] . ' UTC',
				'source'       => $latest['source'],
				'form'         => $latest['form'],
				'page'         => $latest['page'],
				'fields'       => $latest['fields'],
			) : null,
			'visitor'  => array(
				'id'              => $p['visitor_id'],
				'traffic_quality' => $p['quality'],
				'quality_reasons' => $p['reasons'],
				'hot_lead'        => $p['lead']['is_hot'],
				'hot_reason'      => $p['lead']['hot_reason'],
				'form_status'     => $p['lead']['form_status'],
				'identity'        => $p['identity'],
				'device'          => $p['device'],
				'activity'        => $p['activity'],
			),
			'sessions' => $sessions,
		);
	}

	/**
	 * Send (cron callback). Retries up to 3 times, 5 minutes apart.
	 */
	public static function send( $vid, $event, $attempt = 1 ) {
		$url = VST_Settings::get( 'webhook_url' );
		if ( '' === $url ) {
			return;
		}
		$data = self::payload( $vid, $event );
		if ( ! $data ) {
			return;
		}
		if ( 'test' !== $event && VST_Quality::HUMAN !== $data['visitor']['traffic_quality'] ) {
			self::log( $vid, $event, false, 'Skipped: traffic is ' . $data['visitor']['traffic_quality'] . ' (only HUMAN leads are sent)' );
			return;
		}
		$r = self::post( $url, $data, $event );
		if ( true === $r ) {
			self::log( $vid, $event, true, 'Delivered' );
			return;
		}
		if ( $attempt < self::MAX_RETRIES ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::HOOK, array( $vid, $event, $attempt + 1 ) );
			self::log( $vid, $event, false, $r . ' — retry ' . ( $attempt + 1 ) . '/' . self::MAX_RETRIES . ' in 5 min' );
		} else {
			self::log( $vid, $event, false, $r . ' — gave up after ' . self::MAX_RETRIES . ' attempts' );
		}
	}

	/** @return true|string */
	public static function post( $url, $data, $event ) {
		$body    = wp_json_encode( $data );
		$headers = array(
			'Content-Type' => 'application/json',
			'User-Agent'   => 'VisitorSignalTracker/' . VST_VERSION . '; ' . home_url(),
			'X-VST-Event'  => $event,
		);
		$secret = VST_Settings::get( 'webhook_secret' );
		if ( '' !== $secret ) {
			$headers['X-VST-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}
		$res = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => $headers,
				'body'    => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		return ( $code >= 200 && $code < 300 ) ? true : 'HTTP ' . $code;
	}

	/** Send a sample payload right now (Settings → "Send test webhook"). */
	public static function test() {
		global $wpdb;
		$vt  = VST_Installer::visitors_table();
		$vid = $wpdb->get_var( $wpdb->prepare( "SELECT visitor_id FROM $vt WHERE quality = %s ORDER BY last_seen DESC LIMIT 1", VST_Quality::HUMAN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data = $vid ? self::payload( $vid, 'test' ) : null;
		if ( ! $data ) {
			$data = array(
				'event'   => 'test',
				'sent_at' => gmdate( 'c' ),
				'site'    => home_url(),
				'message' => 'Test from Visitor Signal Tracker (no visitors recorded yet).',
			);
		}
		$r = self::post( VST_Settings::get( 'webhook_url' ), $data, 'test' );
		self::log( $vid ? $vid : '-', 'test', true === $r, true === $r ? 'Delivered' : $r );
		return $r;
	}

	public static function log( $vid, $event, $ok, $msg ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				't'  => time(),
				'v'  => $vid,
				'e'  => $event,
				'ok' => $ok ? 1 : 0,
				'm'  => substr( (string) $msg, 0, 200 ),
			)
		);
		update_option( self::LOG, array_slice( $log, 0, 50 ), false );
	}
}
