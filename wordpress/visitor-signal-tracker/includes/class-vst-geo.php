<?php
/**
 * IP geolocation (ip-api.com or ipinfo.io) with transient caching, plus
 * connection-type classification.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Geo {

	const CACHE_TTL   = WEEK_IN_SECONDS;
	const BACKOFF_KEY = 'vst_geo_backoff';

	/** Keywords that identify mobile-data carriers (India + global). */
	const MOBILE_ISP_RE = '/mobile|cellular|wireless|gprs|lte|\b4g\b|\b5g\b|vodafone|idea cellular|vodafone idea|\bvi\b|reliance jio infocomm|jio 4g|bsnl mobile|t-mobile|verizon wireless|at&t mobility|o2 |ee limited|three |telkomsel|globe telecom|smart communications/i';

	/** Keywords that identify datacenters / hosting / VPN providers. */
	const HOSTING_RE = '/amazon|aws|google cloud|google llc|microsoft|azure|digitalocean|linode|akamai|ovh|hetzner|contabo|vultr|choopa|oracle cloud|alibaba|tencent|leaseweb|m247|datacamp|cloudflare|fastly|hostinger|godaddy|hosting|server|data ?cent(er|re)|colo|vpn|proxy|nordvpn|expressvpn|surfshark|private internet access|mullvad|protonvpn|tefincom/i';

	/**
	 * Look up an IP. Returns normalised data or an empty array.
	 *
	 * @param string $ip IP address.
	 * @return array
	 */
	public static function lookup( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return array( 'private' => true );
		}
		$provider = VST_Settings::get( 'ip_provider' );
		if ( 'none' === $provider ) {
			return array();
		}

		$key    = 'vst_geo_' . md5( $provider . '|' . $ip );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( get_transient( self::BACKOFF_KEY ) ) {
			return array(); // Provider rate-limited us recently; try later.
		}

		$data = ( 'ipinfo' === $provider ) ? self::ipinfo( $ip ) : self::ip_api( $ip );
		if ( null === $data ) {
			set_transient( $key, array(), HOUR_IN_SECONDS ); // Remember the failure briefly.
			return array();
		}
		set_transient( $key, $data, self::CACHE_TTL );
		return $data;
	}

	private static function ip_api( $ip ) {
		$fields = 'status,message,country,countryCode,regionName,city,timezone,isp,org,as,mobile,proxy,hosting';
		$key    = VST_Settings::get( 'ip_api_key' );
		$url    = $key
			? 'https://pro.ip-api.com/json/' . rawurlencode( $ip ) . '?fields=' . $fields . '&key=' . rawurlencode( $key )
			: 'http://ip-api.com/json/' . rawurlencode( $ip ) . '?fields=' . $fields; // Free tier is HTTP only.

		$res = wp_remote_get( $url, array( 'timeout' => 4 ) );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 429 === (int) $code || '0' === wp_remote_retrieve_header( $res, 'x-rl' ) ) {
			$ttl = (int) wp_remote_retrieve_header( $res, 'x-ttl' );
			set_transient( self::BACKOFF_KEY, 1, max( 30, $ttl ) );
			if ( 429 === (int) $code ) {
				return null;
			}
		}
		$j = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $j ) || 'success' !== ( $j['status'] ?? '' ) ) {
			return null;
		}
		return array(
			'country'      => (string) ( $j['country'] ?? '' ),
			'country_code' => (string) ( $j['countryCode'] ?? '' ),
			'region'       => (string) ( $j['regionName'] ?? '' ),
			'city'         => (string) ( $j['city'] ?? '' ),
			'timezone'     => (string) ( $j['timezone'] ?? '' ),
			'isp'          => (string) ( $j['isp'] ?? ( $j['org'] ?? '' ) ),
			'asn'          => (string) ( $j['as'] ?? '' ),
			'mobile'       => ! empty( $j['mobile'] ),
			'proxy'        => ! empty( $j['proxy'] ),
			'hosting'      => ! empty( $j['hosting'] ),
			'source'       => 'ip-api',
		);
	}

	private static function ipinfo( $ip ) {
		$token = VST_Settings::get( 'ip_api_key' );
		$url   = 'https://ipinfo.io/' . rawurlencode( $ip ) . '/json' . ( $token ? '?token=' . rawurlencode( $token ) : '' );
		$res   = wp_remote_get( $url, array( 'timeout' => 4 ) );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		if ( 429 === (int) wp_remote_retrieve_response_code( $res ) ) {
			set_transient( self::BACKOFF_KEY, 1, HOUR_IN_SECONDS );
			return null;
		}
		$j = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $j ) || ! empty( $j['bogon'] ) || isset( $j['error'] ) ) {
			return null;
		}
		$org  = (string) ( $j['org'] ?? '' );                    // e.g. "AS55836 Reliance Jio Infocomm Limited".
		$asn  = preg_match( '/^(AS\d+)/', $org, $m ) ? $m[1] : '';
		$isp  = trim( preg_replace( '/^AS\d+\s*/', '', $org ) );
		$priv = isset( $j['privacy'] ) && is_array( $j['privacy'] ) ? $j['privacy'] : array(); // Paid plans only.
		$code = strtoupper( (string) ( $j['country'] ?? '' ) );
		return array(
			'country'      => self::country_name( $code ),
			'country_code' => $code,
			'region'       => (string) ( $j['region'] ?? '' ),
			'city'         => (string) ( $j['city'] ?? '' ),
			'timezone'     => (string) ( $j['timezone'] ?? '' ),
			'isp'          => $isp,
			'asn'          => $asn ? $asn . ' ' . $isp : '',
			'mobile'       => isset( $j['carrier'] ),
			'proxy'        => ! empty( $priv['vpn'] ) || ! empty( $priv['proxy'] ) || ! empty( $priv['tor'] ),
			'hosting'      => ! empty( $priv['hosting'] ),
			'source'       => 'ipinfo',
		);
	}

	private static function country_name( $code ) {
		if ( '' === $code ) {
			return '';
		}
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			$list = WC()->countries->get_countries();
			if ( isset( $list[ $code ] ) ) {
				return html_entity_decode( $list[ $code ] );
			}
		}
		if ( class_exists( 'Locale' ) ) {
			$name = Locale::getDisplayRegion( '-' . $code, 'en' );
			if ( $name && $name !== $code ) {
				return $name;
			}
		}
		return $code;
	}

	/**
	 * Classify the connection.
	 *
	 * @param array $geo    Geo data.
	 * @param array $client navigator.connection data: type, effectiveType.
	 * @return string
	 */
	public static function connection_type( $geo, $client ) {
		$geo    = is_array( $geo ) ? $geo : array();
		$client = is_array( $client ) ? $client : array();
		$type   = isset( $client['type'] ) ? strtolower( (string) $client['type'] ) : '';
		$isp    = ( $geo['isp'] ?? '' ) . ' ' . ( $geo['asn'] ?? '' );

		if ( ! empty( $geo['hosting'] ) || ( '' !== trim( $isp ) && preg_match( self::HOSTING_RE, $isp ) ) ) {
			return 'Datacenter / Hosting';
		}
		if ( ! empty( $geo['mobile'] ) || 'cellular' === $type ) {
			return 'Mobile Data';
		}
		if ( in_array( $type, array( 'wifi', 'ethernet', 'wimax' ), true ) ) {
			return 'Broadband / Office Network';
		}
		if ( '' !== trim( $isp ) && preg_match( self::MOBILE_ISP_RE, $isp ) ) {
			return 'Mobile Data (likely)';
		}
		if ( '' !== trim( $isp ) ) {
			return 'Broadband / Office Network';
		}
		return '';
	}
}
