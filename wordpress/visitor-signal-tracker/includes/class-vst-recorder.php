<?php
/**
 * Turns tracker hits into visitor + session records, scores lead intent
 * and classifies traffic quality.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Recorder {

	const MAX_PAGES = 200;

	/** UUID check (v4 or any RFC-4122 style id). */
	public static function valid_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $id );
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Record one tracker hit.
	 *
	 * @param array  $d  Sanitised payload (see VST_REST::sanitize_payload()).
	 * @param string $ip Client IP.
	 * @param string $ua User agent.
	 */
	public static function record( array $d, $ip, $ua ) {
		global $wpdb;
		$vt   = VST_Installer::visitors_table();
		$st   = VST_Installer::sessions_table();
		$now  = self::now();
		$type = $d['type'];

		$visitor = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $vt WHERE visitor_id = %s", $d['vid'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$session = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $st WHERE session_id = %s", $d['sid'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $session && $session['visitor_id'] !== $d['vid'] ) {
			return; // Session id belongs to someone else: ignore the forged hit.
		}

		$ip_hash = hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
		$signals = array();
		if ( $visitor && ! empty( $visitor['signals'] ) ) {
			$decoded = json_decode( $visitor['signals'], true );
			$signals = is_array( $decoded ) ? $decoded : array();
		}

		// ---- Identity & network (lookup only when the IP changed) ----
		$f = array(
			'ip'        => VST_Settings::mask_ip( $ip ),
			'ip_hash'   => $ip_hash,
			'last_seen' => $now,
		);
		$geo = null;
		if ( ! $visitor || $visitor['ip_hash'] !== $ip_hash || ( '' === $visitor['country'] && '' === $visitor['isp'] ) ) {
			$geo = VST_Geo::lookup( $ip );
			if ( ! empty( $geo ) && empty( $geo['private'] ) ) {
				$f['country']      = substr( $geo['country'], 0, 80 );
				$f['country_code'] = substr( $geo['country_code'], 0, 2 );
				$f['region']       = substr( $geo['region'], 0, 100 );
				$f['city']         = substr( $geo['city'], 0, 100 );
				$f['isp']          = substr( $geo['isp'], 0, 191 );
				$f['asn']          = substr( $geo['asn'], 0, 191 );
				$f['geo_timezone'] = substr( $geo['timezone'], 0, 64 );
				$signals['proxy']   = ! empty( $geo['proxy'] );
				$signals['hosting'] = ! empty( $geo['hosting'] );
				$signals['mobile']  = ! empty( $geo['mobile'] );
			} elseif ( ! empty( $geo['private'] ) ) {
				$f['country'] = 'Private network';
			}
		}
		$geo_for_conn = array(
			'isp'     => $f['isp'] ?? ( $visitor['isp'] ?? '' ),
			'asn'     => $f['asn'] ?? ( $visitor['asn'] ?? '' ),
			'mobile'  => ! empty( $signals['mobile'] ),
			'hosting' => ! empty( $signals['hosting'] ),
		);
		$conn = VST_Geo::connection_type( $geo_for_conn, $d['conn'] );
		if ( '' !== $conn ) {
			$f['connection_type'] = $conn;
		}

		// ---- Device & browser ----
		$uai                  = VST_UA::parse( $ua, $d['hints'], $d['touch'] );
		$f['user_agent']      = substr( (string) $ua, 0, 512 );
		$f['os']              = $uai['os'];
		$f['os_version']      = $uai['os_version'];
		$f['device_type']     = $uai['device_type'];
		$f['browser']         = $uai['browser'];
		$f['browser_version'] = $uai['browser_version'];
		if ( '' !== $d['screen'] ) {
			$f['screen'] = $d['screen'];
		}
		if ( '' !== $d['tz'] ) {
			$f['browser_timezone'] = $d['tz'];
		}
		if ( '' !== $d['langs'] ) {
			$f['languages'] = $d['langs'];
		}

		// ---- Signals ----
		$signals['bot_ua']   = $uai['is_bot'];
		$signals['headless'] = $uai['is_headless'];
		if ( $d['webdriver'] ) {
			$signals['webdriver'] = true;
		}
		if ( null !== $d['incognito'] ) {
			$signals['incognito'] = (bool) $d['incognito'];
		}
		if ( $d['interactions'] > 0 ) {
			$signals['ever_interacted'] = true;
		}

		// ---- Session ----
		$new_session = false;
		if ( ! $session ) {
			$new_session = true;
			$session     = array(
				'session_id'    => $d['sid'],
				'visitor_id'    => $d['vid'],
				'ip'            => $f['ip'],
				'started_at'    => $now,
				'last_activity' => $now,
				'landing_page'  => $d['url'],
				'referrer'      => self::external_referrer( $d['ref'] ),
				'utm_source'    => '',
				'utm_medium'    => '',
				'utm_campaign'  => '',
				'pages'         => '[]',
				'pageviews'     => 0,
				'interactions'  => 0,
				'duration'      => 0,
				'form_status'   => 'not_filled',
			);
			$query = (string) wp_parse_url( $d['url'], PHP_URL_QUERY );
			if ( '' !== $query ) {
				parse_str( $query, $q );
				foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign' ) as $k ) {
					if ( isset( $q[ $k ] ) && is_string( $q[ $k ] ) ) {
						$session[ $k ] = substr( sanitize_text_field( $q[ $k ] ), 0, 100 );
					}
				}
			}
		}
		$pages = json_decode( (string) $session['pages'], true );
		$pages = is_array( $pages ) ? $pages : array();
		if ( 'pageview' === $type ) {
			$pages[] = array(
				'u' => $d['url'],
				't' => $d['title'],
				'a' => time(),
			);
			if ( count( $pages ) > self::MAX_PAGES ) {
				$pages = array_slice( $pages, -self::MAX_PAGES );
			}
			$session['pageviews'] = (int) $session['pageviews'] + 1;
		}
		$session['pages']         = wp_json_encode( $pages );
		$session['interactions']  = max( (int) $session['interactions'], $d['interactions'] );
		$session['duration']      = max( (int) $session['duration'], time() - strtotime( $session['started_at'] . ' UTC' ) );
		$session['last_activity'] = $now;

		if ( $new_session ) {
			$wpdb->insert( $st, $session );
		} else {
			$wpdb->update(
				$st,
				array(
					'pages'         => $session['pages'],
					'pageviews'     => $session['pageviews'],
					'interactions'  => $session['interactions'],
					'duration'      => $session['duration'],
					'last_activity' => $now,
				),
				array( 'session_id' => $d['sid'] )
			);
		}

		// ---- Visitor upsert ----
		$f['total_sessions']  = ( $visitor ? (int) $visitor['total_sessions'] : 0 ) + ( $new_session ? 1 : 0 );
		$f['total_pageviews'] = ( $visitor ? (int) $visitor['total_pageviews'] : 0 ) + ( 'pageview' === $type ? 1 : 0 );
		$f['total_events']    = ( $visitor ? (int) $visitor['total_events'] : 0 ) + 1;

		$merged = array_merge( $visitor ? $visitor : array(), $f );
		list( $quality, $reasons ) = VST_Quality::classify( $merged, $signals, $session );
		$f['quality']         = $quality;
		$f['quality_reasons'] = wp_json_encode( $reasons );
		$f['signals']         = wp_json_encode( $signals );

		// ---- Lead intent ----
		$became_hot = false;
		if ( ! $visitor || ! (int) $visitor['is_hot'] ) {
			$reason = self::hot_reason( $f['total_sessions'], $d['url'], $visitor ? $visitor['form_status'] : 'not_filled', $session );
			if ( $reason ) {
				$f['is_hot']     = 1;
				$f['hot_reason'] = substr( $reason, 0, 191 );
				$f['hot_at']     = $now;
				$became_hot      = true;
			}
		}

		if ( $visitor ) {
			$wpdb->update( $vt, $f, array( 'visitor_id' => $d['vid'] ) );
		} else {
			$f['visitor_id'] = $d['vid'];
			$f['first_seen'] = $now;
			$wpdb->insert( $vt, $f );
		}

		if ( 'form' === $type ) {
			self::form_submitted( $d['vid'], $d['sid'], $d['form_source'], $d['form_name'], $d['fields'], $d['url'] );
		}
		if ( $became_hot && VST_Quality::HUMAN === $quality ) {
			VST_Webhook::queue( $d['vid'], 'hot_lead' );
		}
		do_action( 'vst_hit_recorded', $d, $quality );
	}

	/**
	 * Why this visitor should be a Hot Lead (empty string = not hot).
	 */
	public static function hot_reason( $total_sessions, $url, $form_status, $session ) {
		$threshold = (int) VST_Settings::get( 'hot_sessions' );
		if ( $total_sessions >= $threshold ) {
			return sprintf( 'Returning visitor: %d sessions (threshold %d)', $total_sessions, $threshold );
		}
		if ( 'submitted' === $form_status ) {
			return '';
		}
		$paths = array( strtolower( untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
		if ( is_array( $session ) ) {
			$pages = json_decode( (string) $session['pages'], true );
			foreach ( (array) $pages as $p ) {
				$paths[] = strtolower( untrailingslashit( (string) wp_parse_url( $p['u'] ?? '', PHP_URL_PATH ) ) );
			}
		}
		foreach ( VST_Settings::hot_pages() as $hp ) {
			foreach ( $paths as $path ) {
				if ( '' === $path ) {
					$path = '/';
				}
				if ( $path === $hp || ( '/' !== $hp && 0 === strpos( $path, $hp . '/' ) ) ) {
					return sprintf( 'Visited high-intent page %s without submitting a form', $hp );
				}
			}
		}
		return '';
	}

	/** Make sure a visitor row exists (form hooks can fire before any JS hit). */
	public static function ensure_visitor( $vid ) {
		global $wpdb;
		$vt = VST_Installer::visitors_table();
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $vt WHERE visitor_id = %s", $vid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $id ) {
			return;
		}
		$ip  = VST_Settings::client_ip();
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$uai = VST_UA::parse( $ua );
		$now = self::now();
		$wpdb->insert(
			$vt,
			array(
				'visitor_id'      => $vid,
				'ip'              => VST_Settings::mask_ip( $ip ),
				'ip_hash'         => hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ),
				'user_agent'      => substr( $ua, 0, 512 ),
				'os'              => $uai['os'],
				'os_version'      => $uai['os_version'],
				'device_type'     => $uai['device_type'],
				'browser'         => $uai['browser'],
				'browser_version' => $uai['browser_version'],
				'signals'         => wp_json_encode( array( 'bot_ua' => $uai['is_bot'] ) ),
				'quality'         => $uai['is_bot'] ? VST_Quality::BOT : VST_Quality::HUMAN,
				'quality_reasons' => wp_json_encode( array( $uai['is_bot'] ? 'Crawler / bot user agent' : 'No risk signals detected' ) ),
				'first_seen'      => $now,
				'last_seen'       => $now,
			)
		);
	}

	/**
	 * Mark a visitor as having submitted a form, store the (sanitised) fields
	 * and queue the CRM webhook.
	 *
	 * @param string      $vid    Visitor id.
	 * @param string|null $sid    Session id (null = latest session).
	 * @param string      $source html | cf7 | wpforms | elementor | woocommerce.
	 * @param string      $form   Form label.
	 * @param array       $fields Field => value.
	 * @param string      $page   Page path.
	 */
	public static function form_submitted( $vid, $sid, $source, $form, $fields, $page = '' ) {
		global $wpdb;
		if ( ! self::valid_id( $vid ) ) {
			return;
		}
		self::ensure_visitor( $vid );
		$vt  = VST_Installer::visitors_table();
		$st  = VST_Installer::sessions_table();
		$now = self::now();

		$fields = VST_Settings::get( 'capture_form_fields' ) ? self::clean_fields( $fields ) : array();
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT lead_data FROM $vt WHERE visitor_id = %s", $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$lead   = json_decode( (string) ( $row['lead_data'] ?? '' ), true );
		$lead   = is_array( $lead ) ? $lead : array( 'submissions' => array() );
		$subs   = isset( $lead['submissions'] ) && is_array( $lead['submissions'] ) ? $lead['submissions'] : array();

		$entry = array(
			'at'     => $now,
			'source' => sanitize_key( $source ),
			'form'   => substr( sanitize_text_field( (string) $form ), 0, 120 ),
			'page'   => substr( (string) $page, 0, 255 ),
			'fields' => $fields,
		);
		// The browser event and the server hook usually report the same submission: merge them.
		$last = end( $subs );
		if ( $last && ( time() - strtotime( $last['at'] . ' UTC' ) ) <= 120 && ( empty( $last['fields'] ) || empty( $fields ) || 'html' === $last['source'] || 'html' === $entry['source'] ) ) {
			$key          = key( $subs );
			$subs[ $key ] = array(
				'at'     => $last['at'],
				'source' => 'html' === $entry['source'] ? $last['source'] : $entry['source'],
				'form'   => '' !== $entry['form'] ? $entry['form'] : $last['form'],
				'page'   => '' !== $entry['page'] ? $entry['page'] : $last['page'],
				'fields' => array_merge( (array) $last['fields'], $fields ),
			);
		} else {
			$subs[] = $entry;
		}
		$lead['submissions'] = array_slice( array_values( $subs ), -10 );

		$wpdb->update(
			$vt,
			array(
				'form_status'       => 'submitted',
				'form_submitted_at' => $now,
				'lead_data'         => wp_json_encode( $lead ),
			),
			array( 'visitor_id' => $vid )
		);

		if ( ! $sid || ! self::valid_id( $sid ) ) {
			$sid = $wpdb->get_var( $wpdb->prepare( "SELECT session_id FROM $st WHERE visitor_id = %s ORDER BY last_activity DESC LIMIT 1", $vid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $sid ) {
			$wpdb->update( $st, array( 'form_status' => 'submitted' ), array( 'session_id' => $sid, 'visitor_id' => $vid ) );
		}

		VST_Webhook::queue( $vid, 'form_submitted' );
		do_action( 'vst_form_submitted', $vid, $entry );
	}

	/** Keep only safe, useful form fields. */
	public static function clean_fields( $fields ) {
		$out = array();
		if ( ! is_array( $fields ) ) {
			return $out;
		}
		foreach ( $fields as $k => $v ) {
			$k = trim( wp_strip_all_tags( (string) $k ) );
			if ( '' === $k || '_' === $k[0] || preg_match( '/pass|pwd|card|cvv|cvc|iban|otp|token|nonce|captcha|recaptcha|hcaptcha|turnstile|vst_visitor_id|security|honeypot/i', $k ) ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$v = implode( ', ', array_map( 'strval', array_filter( $v, 'is_scalar' ) ) );
			}
			if ( ! is_scalar( $v ) ) {
				continue;
			}
			$out[ substr( $k, 0, 60 ) ] = substr( sanitize_textarea_field( (string) $v ), 0, 1000 );
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return $out;
	}

	/** Keep only referrers from other sites. */
	private static function external_referrer( $ref ) {
		if ( '' === $ref ) {
			return '';
		}
		$host = wp_parse_url( $ref, PHP_URL_HOST );
		$own  = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host || strtolower( $host ) === strtolower( (string) $own ) ) {
			return '';
		}
		return substr( $ref, 0, 255 );
	}
}
