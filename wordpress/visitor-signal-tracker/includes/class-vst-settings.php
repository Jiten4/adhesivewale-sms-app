<?php
/**
 * Plugin settings: defaults, access and sanitising.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Settings {

	const OPTION = 'vst_settings';

	/** @var array|null */
	private static $cache = null;

	public static function defaults() {
		return array(
			'ip_provider'         => 'ip-api',  // ip-api | ipinfo | none
			'ip_api_key'          => '',
			'mask_ip'             => 0,
			'mask_octets'         => 1,         // 1 or 2 octets for IPv4
			'proxy_header'        => '',        // '' | cf | xff | xri
			'hot_sessions'        => 3,
			'hot_pages'           => "/contact\n/contact-us\n/checkout\n/cart\n/b2b-order",
			'webhook_url'         => '',
			'webhook_secret'      => '',
			'webhook_on_form'     => 1,
			'webhook_on_hot'      => 1,
			'capture_form_fields' => 1,
			'ignore_forms'        => 'form[role="search"], form.search-form, .searchform, form.cart, form.woocommerce-cart-form, form.checkout, form.woocommerce-form-login, #loginform, #commentform, #adminbarsearch',
			'retention_days'      => 90,        // 0 = keep forever
			'exclude_admins'      => 1,
			'require_consent'     => 0,
			'respect_dnt'         => 0,
			'delete_on_uninstall' => 1,
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Sanitise callback for register_setting().
	 *
	 * @param mixed $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$cur = self::all();
		$d   = self::defaults();

		$provider = isset( $in['ip_provider'] ) ? sanitize_key( $in['ip_provider'] ) : $cur['ip_provider'];
		if ( ! in_array( $provider, array( 'ip-api', 'ipinfo', 'none' ), true ) ) {
			$provider = $d['ip_provider'];
		}
		$proxy = isset( $in['proxy_header'] ) ? sanitize_key( $in['proxy_header'] ) : '';
		if ( ! in_array( $proxy, array( '', 'cf', 'xff', 'xri' ), true ) ) {
			$proxy = '';
		}
		$retention = isset( $in['retention_days'] ) ? absint( $in['retention_days'] ) : $d['retention_days'];

		$hot_pages = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) ( $in['hot_pages'] ?? '' ) ) as $p ) {
			$p = trim( $p );
			if ( '' === $p ) {
				continue;
			}
			$p           = '/' . ltrim( (string) wp_parse_url( $p, PHP_URL_PATH ), '/' );
			$hot_pages[] = strtolower( untrailingslashit( $p ) ? untrailingslashit( $p ) : '/' );
		}

		$url = isset( $in['webhook_url'] ) ? esc_url_raw( trim( $in['webhook_url'] ), array( 'https', 'http' ) ) : '';

		$out = array(
			'ip_provider'         => $provider,
			'ip_api_key'          => isset( $in['ip_api_key'] ) ? sanitize_text_field( $in['ip_api_key'] ) : '',
			'mask_ip'             => empty( $in['mask_ip'] ) ? 0 : 1,
			'mask_octets'         => ( isset( $in['mask_octets'] ) && 2 === (int) $in['mask_octets'] ) ? 2 : 1,
			'proxy_header'        => $proxy,
			'hot_sessions'        => max( 1, min( 100, absint( $in['hot_sessions'] ?? $d['hot_sessions'] ) ) ),
			'hot_pages'           => implode( "\n", array_unique( $hot_pages ) ),
			'webhook_url'         => $url,
			'webhook_secret'      => isset( $in['webhook_secret'] ) ? sanitize_text_field( $in['webhook_secret'] ) : '',
			'webhook_on_form'     => empty( $in['webhook_on_form'] ) ? 0 : 1,
			'webhook_on_hot'      => empty( $in['webhook_on_hot'] ) ? 0 : 1,
			'capture_form_fields' => empty( $in['capture_form_fields'] ) ? 0 : 1,
			'ignore_forms'        => isset( $in['ignore_forms'] ) ? sanitize_text_field( wp_unslash( $in['ignore_forms'] ) ) : $d['ignore_forms'],
			'retention_days'      => in_array( $retention, array( 0, 30, 60, 90, 180, 365 ), true ) ? $retention : 90,
			'exclude_admins'      => empty( $in['exclude_admins'] ) ? 0 : 1,
			'require_consent'     => empty( $in['require_consent'] ) ? 0 : 1,
			'respect_dnt'         => empty( $in['respect_dnt'] ) ? 0 : 1,
			'delete_on_uninstall' => empty( $in['delete_on_uninstall'] ) ? 0 : 1,
		);
		self::flush();
		return $out;
	}

	/** High-intent paths as an array. */
	public static function hot_pages() {
		$list = array_filter( array_map( 'trim', explode( "\n", (string) self::get( 'hot_pages' ) ) ) );
		return array_values( $list );
	}

	/**
	 * The visitor's real IP, honouring the configured proxy header.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$header = self::get( 'proxy_header' );
		$map    = array(
			'cf'  => 'HTTP_CF_CONNECTING_IP',
			'xff' => 'HTTP_X_FORWARDED_FOR',
			'xri' => 'HTTP_X_REAL_IP',
		);
		if ( $header && isset( $map[ $header ], $_SERVER[ $map[ $header ] ] ) ) {
			$parts     = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $map[ $header ] ] ) ) );
			$candidate = trim( $parts[0] );
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$ip = $candidate;
			}
		}
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/**
	 * Mask an IP address for storage when privacy masking is on.
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function mask_ip( $ip ) {
		if ( ! self::get( 'mask_ip' ) ) {
			return $ip;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$p = explode( '.', $ip );
			$p[3] = '0';
			if ( 2 === (int) self::get( 'mask_octets' ) ) {
				$p[2] = '0';
			}
			return implode( '.', $p );
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			// Keep the first 48 bits (network prefix) only.
			$packed = substr( $packed, 0, 6 ) . str_repeat( "\0", 10 );
			return inet_ntop( $packed );
		}
		return '';
	}
}
