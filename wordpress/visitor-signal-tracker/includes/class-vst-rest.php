<?php
/**
 * REST API: public collector + admin data endpoints.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_REST {

	const NS           = 'vst/v1';
	const MAX_BODY     = 16384;
	const RATE_PER_MIN = 120;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			self::NS,
			'/collect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'collect' ),
				'permission_callback' => '__return_true', // Public by design; validated + rate limited below.
			)
		);
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			self::NS,
			'/admin/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/admin/visitor/(?P<vid>[a-f0-9-]{36})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'visitor' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * Public collector for the tracker (sendBeacon / fetch keepalive).
	 */
	public static function collect( WP_REST_Request $req ) {
		$body = (string) $req->get_body();
		if ( '' === $body || strlen( $body ) > self::MAX_BODY ) {
			return new WP_REST_Response( null, 400 );
		}
		$raw = json_decode( $body, true );
		if ( ! is_array( $raw ) ) {
			return new WP_REST_Response( null, 400 );
		}
		$d = self::sanitize_payload( $raw );
		if ( ! $d ) {
			return new WP_REST_Response( null, 400 );
		}

		$ip      = VST_Settings::client_ip();
		$rl_key  = 'vst_rl_' . md5( $ip );
		$count   = (int) get_transient( $rl_key );
		if ( $count >= self::RATE_PER_MIN ) {
			return new WP_REST_Response( null, 429 );
		}
		set_transient( $rl_key, $count + 1, MINUTE_IN_SECONDS );

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		VST_Recorder::record( $d, $ip, $ua );

		$res = new WP_REST_Response( null, 204 );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Validate + sanitise the tracker payload. Returns null when invalid.
	 *
	 * @param array $r Raw decoded JSON.
	 * @return array|null
	 */
	public static function sanitize_payload( array $r ) {
		$type = isset( $r['type'] ) ? (string) $r['type'] : '';
		if ( ! in_array( $type, array( 'pageview', 'ping', 'leave', 'form' ), true ) ) {
			return null;
		}
		$vid = isset( $r['vid'] ) ? strtolower( (string) $r['vid'] ) : '';
		$sid = isset( $r['sid'] ) ? strtolower( (string) $r['sid'] ) : '';
		if ( ! VST_Recorder::valid_id( $vid ) || ! VST_Recorder::valid_id( $sid ) ) {
			return null;
		}

		$url = isset( $r['url'] ) ? (string) $r['url'] : '/';
		$url = '/' . ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) . ( wp_parse_url( $url, PHP_URL_QUERY ) ? '?' . wp_parse_url( $url, PHP_URL_QUERY ) : '' );
		$url = substr( esc_url_raw( $url, array( 'http', 'https' ) ) ? $url : '/', 0, 255 );
		$url = sanitize_text_field( $url );

		$screen = isset( $r['screen'] ) && preg_match( '/^\d{2,5}x\d{2,5}$/', (string) $r['screen'] ) ? str_replace( 'x', ' x ', (string) $r['screen'] ) : '';
		$tz     = isset( $r['tz'] ) && preg_match( '#^[A-Za-z_]+(?:/[A-Za-z0-9_+\-]+){0,2}$#', (string) $r['tz'] ) ? (string) $r['tz'] : '';
		$langs  = array();
		foreach ( array_slice( (array) ( $r['langs'] ?? array() ), 0, 6 ) as $l ) {
			if ( is_string( $l ) && preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $l ) ) {
				$langs[] = $l;
			}
		}

		$conn = array();
		if ( isset( $r['conn'] ) && is_array( $r['conn'] ) ) {
			$conn['type']          = sanitize_key( (string) ( $r['conn']['type'] ?? '' ) );
			$conn['effectiveType'] = sanitize_key( (string) ( $r['conn']['effectiveType'] ?? '' ) );
		}

		$hints = array();
		if ( isset( $r['hints'] ) && is_array( $r['hints'] ) ) {
			$h     = $r['hints'];
			$hints = array(
				'platform'        => substr( sanitize_text_field( (string) ( $h['platform'] ?? '' ) ), 0, 30 ),
				'platformVersion' => preg_match( '/^[\d.]{1,20}$/', (string) ( $h['platformVersion'] ?? '' ) ) ? (string) $h['platformVersion'] : '',
				'mobile'          => ! empty( $h['mobile'] ),
				'model'           => substr( sanitize_text_field( (string) ( $h['model'] ?? '' ) ), 0, 60 ),
				'brands'          => array(),
			);
			foreach ( array_slice( (array) ( $h['brands'] ?? array() ), 0, 6 ) as $b ) {
				if ( is_array( $b ) && isset( $b['brand'] ) ) {
					$hints['brands'][] = array( 'brand' => substr( sanitize_text_field( (string) $b['brand'] ), 0, 40 ) );
				}
			}
		}

		$incognito = null;
		if ( array_key_exists( 'inc', $r ) && null !== $r['inc'] ) {
			$incognito = (bool) $r['inc'];
		}

		$fields = array();
		if ( 'form' === $type && isset( $r['fields'] ) && is_array( $r['fields'] ) ) {
			$fields = array_slice( $r['fields'], 0, 40, true );
		}

		return array(
			'type'         => $type,
			'vid'          => $vid,
			'sid'          => $sid,
			'url'          => $url,
			'title'        => substr( sanitize_text_field( (string) ( $r['title'] ?? '' ) ), 0, 150 ),
			'ref'          => isset( $r['ref'] ) ? substr( esc_url_raw( (string) $r['ref'] ), 0, 255 ) : '',
			'screen'       => $screen,
			'tz'           => $tz,
			'langs'        => substr( implode( ', ', $langs ), 0, 191 ),
			'conn'         => $conn,
			'hints'        => $hints,
			'touch'        => min( 20, absint( $r['touch'] ?? 0 ) ),
			'webdriver'    => ! empty( $r['wd'] ),
			'incognito'    => $incognito,
			'interactions' => min( 100000, absint( $r['it'] ?? 0 ) ),
			'form_source'  => isset( $r['src'] ) ? sanitize_key( (string) $r['src'] ) : 'html',
			'form_name'    => substr( sanitize_text_field( (string) ( $r['form'] ?? '' ) ), 0, 120 ),
			'fields'       => $fields,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Admin endpoints                                                     */
	/* ------------------------------------------------------------------ */

	public static function stats() {
		return rest_ensure_response( self::get_stats() );
	}

	public static function get_stats() {
		global $wpdb;
		$vt    = VST_Installer::visitors_table();
		$st    = VST_Installer::sessions_table();
		$five  = gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS );
		$today = get_gmt_from_date( current_time( 'Y-m-d' ) . ' 00:00:00' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array(
			'active_now'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM $st WHERE last_activity >= %s", $five ) ),
			'visitors_today' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $vt WHERE last_seen >= %s", $today ) ),
			'total_visitors' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $vt" ),
			'total_signals'  => (int) $wpdb->get_var( "SELECT COALESCE(SUM(total_events),0) FROM $vt" ),
			'forms'          => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $vt WHERE form_status = %s", 'submitted' ) ),
			'hot_leads'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $vt WHERE is_hot = 1" ),
			'quality'        => array_fill_keys( VST_Quality::all(), 0 ),
			'live'           => array(),
		);
		foreach ( (array) $wpdb->get_results( "SELECT quality, COUNT(*) AS n FROM $vt GROUP BY quality", ARRAY_A ) as $r ) {
			if ( isset( $out['quality'][ $r['quality'] ] ) ) {
				$out['quality'][ $r['quality'] ] = (int) $r['n'];
			}
		}
		$live = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.visitor_id, s.pages, s.last_activity, v.city, v.country, v.device_type, v.quality, v.is_hot
				 FROM $st s INNER JOIN $vt v ON v.visitor_id = s.visitor_id
				 WHERE s.last_activity >= %s ORDER BY s.last_activity DESC LIMIT 50",
				$five
			),
			ARRAY_A
		);
		// phpcs:enable
		$seen = array();
		foreach ( (array) $live as $l ) {
			if ( isset( $seen[ $l['visitor_id'] ] ) || count( $seen ) >= 10 ) {
				continue; // One row per visitor (a visitor can have several open sessions/tabs).
			}
			$seen[ $l['visitor_id'] ] = true;
			$pages          = json_decode( (string) $l['pages'], true );
			$last           = is_array( $pages ) && $pages ? end( $pages ) : array();
			$out['live'][]  = array(
				'vid'     => $l['visitor_id'],
				'where'   => trim( $l['city'] . ', ' . $l['country'], ', ' ),
				'device'  => $l['device_type'],
				'quality' => $l['quality'],
				'hot'     => (bool) $l['is_hot'],
				'page'    => $last['u'] ?? '',
				'ago'     => human_time_diff( strtotime( $l['last_activity'] . ' UTC' ) ),
			);
		}
		return $out;
	}

	public static function visitor( WP_REST_Request $req ) {
		$data = self::get_visitor( (string) $req['vid'] );
		if ( ! $data ) {
			return new WP_Error( 'vst_not_found', 'Visitor not found', array( 'status' => 404 ) );
		}
		return rest_ensure_response( $data );
	}

	/** Full profile used by the admin drawer and the webhook. */
	public static function get_visitor( $vid, $session_limit = 100 ) {
		global $wpdb;
		$vt = VST_Installer::visitors_table();
		$st = VST_Installer::sessions_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$v = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $vt WHERE visitor_id = %s", $vid ), ARRAY_A );
		if ( ! $v ) {
			return null;
		}
		$sessions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $st WHERE visitor_id = %s ORDER BY started_at ASC LIMIT %d", $vid, $session_limit ), ARRAY_A );
		// phpcs:enable

		$first_day = strtotime( get_date_from_gmt( $v['first_seen'], 'Y-m-d' ) );
		$timeline  = array();
		foreach ( (array) $sessions as $s ) {
			$day   = (int) floor( ( strtotime( get_date_from_gmt( $s['started_at'], 'Y-m-d' ) ) - $first_day ) / DAY_IN_SECONDS ) + 1;
			$pages = json_decode( (string) $s['pages'], true );
			$timeline[] = array(
				'day'          => max( 1, $day ),
				'started'      => get_date_from_gmt( $s['started_at'], 'd M Y, H:i' ),
				'landing_page' => $s['landing_page'],
				'referrer'     => $s['referrer'],
				'utm'          => array_filter(
					array(
						'source'   => $s['utm_source'],
						'medium'   => $s['utm_medium'],
						'campaign' => $s['utm_campaign'],
					)
				),
				'pageviews'    => (int) $s['pageviews'],
				'duration'     => (int) $s['duration'],
				'interactions' => (int) $s['interactions'],
				'form_status'  => $s['form_status'],
				'pages'        => array_map(
					static function ( $p ) {
						return array(
							'url'   => (string) ( $p['u'] ?? '' ),
							'title' => (string) ( $p['t'] ?? '' ),
							'time'  => isset( $p['a'] ) ? wp_date( 'H:i', (int) $p['a'] ) : '',
						);
					},
					is_array( $pages ) ? $pages : array()
				),
			);
		}
		$lead    = json_decode( (string) $v['lead_data'], true );
		$reasons = json_decode( (string) $v['quality_reasons'], true );

		return array(
			'visitor_id' => $v['visitor_id'],
			'quality'    => $v['quality'],
			'reasons'    => is_array( $reasons ) ? $reasons : array(),
			'lead'       => array(
				'is_hot'            => (bool) $v['is_hot'],
				'hot_reason'        => $v['hot_reason'],
				'hot_at'            => $v['hot_at'] ? get_date_from_gmt( $v['hot_at'], 'd M Y, H:i' ) : '',
				'form_status'       => $v['form_status'],
				'form_submitted_at' => $v['form_submitted_at'] ? get_date_from_gmt( $v['form_submitted_at'], 'd M Y, H:i' ) : '',
				'submissions'       => is_array( $lead ) && isset( $lead['submissions'] ) ? $lead['submissions'] : array(),
			),
			'identity'   => array(
				'ip'              => $v['ip'],
				'city'            => $v['city'],
				'region'          => $v['region'],
				'country'         => $v['country'],
				'country_code'    => $v['country_code'],
				'isp'             => $v['isp'],
				'asn'             => $v['asn'],
				'connection_type' => $v['connection_type'],
				'ip_timezone'     => $v['geo_timezone'],
			),
			'device'     => array(
				'os'               => trim( $v['os'] . ' ' . $v['os_version'] ),
				'device_type'      => $v['device_type'],
				'browser'          => trim( $v['browser'] . ' ' . $v['browser_version'] ),
				'screen'           => $v['screen'],
				'browser_timezone' => $v['browser_timezone'],
				'languages'        => $v['languages'],
				'user_agent'       => $v['user_agent'],
			),
			'activity'   => array(
				'first_seen'      => get_date_from_gmt( $v['first_seen'], 'd M Y, H:i' ),
				'first_seen_ago'  => human_time_diff( strtotime( $v['first_seen'] . ' UTC' ) ) . ' ago',
				'last_seen'       => get_date_from_gmt( $v['last_seen'], 'd M Y, H:i' ),
				'last_seen_ago'   => human_time_diff( strtotime( $v['last_seen'] . ' UTC' ) ) . ' ago',
				'total_sessions'  => (int) $v['total_sessions'],
				'total_pageviews' => (int) $v['total_pageviews'],
				'total_signals'   => (int) $v['total_events'],
			),
			'timeline'   => $timeline,
		);
	}
}
