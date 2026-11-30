<?php
/**
 * User-agent + client-hint parsing (OS, device type, browser, bot detection).
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_UA {

	const BOT_RE = '/bot\b|bot\/|crawl|spider|slurp|mediapartners|facebookexternalhit|embedly|telegrambot|whatsapp|preview|lighthouse|pagespeed|gtmetrix|pingdom|uptime|statuscake|monitor\b|headless|phantomjs|puppeteer|playwright|selenium|python-|curl\/|wget\/|go-http|java\/|okhttp|axios|node-fetch|scrapy|httpclient|libwww|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|ccbot|chatgpt|perplexity|amazonbot|applebot|yandex(?!browser)|baiduspider|duckduckbot/i';

	/**
	 * @param string $ua    User agent.
	 * @param array  $hints navigator.userAgentData values sent by the tracker.
	 * @param int    $touch navigator.maxTouchPoints.
	 * @return array
	 */
	public static function parse( $ua, $hints = array(), $touch = 0 ) {
		$ua    = (string) $ua;
		$hints = is_array( $hints ) ? $hints : array();
		$r     = array(
			'os'              => 'Unknown',
			'os_version'      => '',
			'device_type'     => 'Desktop',
			'browser'         => 'Unknown',
			'browser_version' => '',
			'is_bot'          => false,
			'is_headless'     => false,
		);

		if ( '' === trim( $ua ) ) {
			$r['is_bot'] = true;
			return $r;
		}
		if ( preg_match( self::BOT_RE, $ua ) ) {
			$r['is_bot'] = true;
		}
		if ( false !== stripos( $ua, 'HeadlessChrome' ) || false !== stripos( $ua, 'PhantomJS' ) ) {
			$r['is_headless'] = true;
		}

		$platform   = isset( $hints['platform'] ) ? (string) $hints['platform'] : '';
		$platform_v = isset( $hints['platformVersion'] ) ? (string) $hints['platformVersion'] : '';

		// Operating system.
		if ( preg_match( '/Windows NT (\d+\.\d+)/', $ua, $m ) ) {
			$r['os']   = 'Windows';
			$map       = array(
				'10.0' => '10',
				'6.3'  => '8.1',
				'6.2'  => '8',
				'6.1'  => '7',
				'6.0'  => 'Vista',
				'5.1'  => 'XP',
			);
			$r['os_version'] = isset( $map[ $m[1] ] ) ? $map[ $m[1] ] : $m[1];
			// Windows 11 reports "NT 10.0" in the UA; client hints tell them apart.
			if ( '10.0' === $m[1] && '' !== $platform_v ) {
				$r['os_version'] = ( (int) $platform_v >= 13 ) ? '11' : '10';
			}
		} elseif ( preg_match( '/Android\s*([\d.]+)?/i', $ua, $m ) ) {
			$r['os']         = 'Android';
			$r['os_version'] = isset( $m[1] ) ? $m[1] : '';
			if ( '' !== $platform_v && 'android' === strtolower( $platform ) ) {
				$r['os_version'] = self::short_version( $platform_v );
			}
		} elseif ( preg_match( '/(iPhone|iPad|iPod).*?OS (\d+(?:_\d+)*)/', $ua, $m ) ) {
			$r['os']         = ( 'iPad' === $m[1] ) ? 'iPadOS' : 'iOS';
			$r['os_version'] = self::short_version( str_replace( '_', '.', $m[2] ) );
		} elseif ( false !== strpos( $ua, 'CrOS' ) ) {
			$r['os'] = 'ChromeOS';
		} elseif ( preg_match( '/Mac OS X ([\d_.]+)/', $ua, $m ) ) {
			if ( (int) $touch > 1 ) {
				// iPadOS 13+ pretends to be a Mac; touch support gives it away.
				$r['os'] = 'iPadOS';
				if ( preg_match( '/Version\/([\d.]+)/', $ua, $v ) ) {
					$r['os_version'] = self::short_version( $v[1] );
				}
			} else {
				$r['os']         = 'macOS';
				$r['os_version'] = ( '' !== $platform_v && 'macos' === strtolower( $platform ) )
					? self::short_version( $platform_v )
					: self::short_version( str_replace( '_', '.', $m[1] ) );
			}
		} elseif ( false !== stripos( $ua, 'Linux' ) ) {
			$r['os'] = 'Linux';
		}

		// Device type.
		if ( preg_match( '/iPad|Tablet|PlayBook|Silk|Kindle/i', $ua )
			|| ( 'Android' === $r['os'] && ! preg_match( '/Mobile/i', $ua ) && empty( $hints['mobile'] ) )
			|| 'iPadOS' === $r['os'] ) {
			$r['device_type'] = 'Tablet';
		} elseif ( preg_match( '/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone/i', $ua ) || ! empty( $hints['mobile'] ) ) {
			$r['device_type'] = 'Mobile';
		}

		// Browser (order matters: Chromium forks before Chrome, Chrome before Safari).
		$browsers = array(
			'Edge'             => '/Edg(?:e|A|iOS)?\/([\d.]+)/',
			'Opera'            => '/(?:OPR|Opera|OPT)\/([\d.]+)/',
			'Samsung Internet' => '/SamsungBrowser\/([\d.]+)/',
			'UC Browser'       => '/UCBrowser\/([\d.]+)/',
			'Yandex'           => '/YaBrowser\/([\d.]+)/',
			'Firefox'          => '/(?:Firefox|FxiOS)\/([\d.]+)/',
			'Chrome'           => '/(?:Chrome|CriOS)\/([\d.]+)/',
			'Safari'           => '/Version\/([\d.]+).*Safari/',
		);
		foreach ( $browsers as $name => $re ) {
			if ( preg_match( $re, $ua, $m ) ) {
				$r['browser']         = $name;
				$r['browser_version'] = self::major( $m[1] );
				break;
			}
		}
		if ( 'Unknown' === $r['browser'] && preg_match( '/(?:MSIE |Trident\/.*rv:)([\d.]+)/', $ua, $m ) ) {
			$r['browser']         = 'Internet Explorer';
			$r['browser_version'] = self::major( $m[1] );
		}
		// Brave/other Chromium builds expose their name in client hints.
		if ( 'Chrome' === $r['browser'] && ! empty( $hints['brands'] ) && is_array( $hints['brands'] ) ) {
			foreach ( $hints['brands'] as $b ) {
				$brand = isset( $b['brand'] ) ? (string) $b['brand'] : '';
				if ( 'Brave' === $brand ) {
					$r['browser'] = 'Brave';
				}
			}
		}
		return $r;
	}

	private static function major( $v ) {
		$p = explode( '.', (string) $v );
		return $p[0];
	}

	private static function short_version( $v ) {
		$p = explode( '.', (string) $v );
		if ( isset( $p[1] ) && '0' !== $p[1] ) {
			return $p[0] . '.' . $p[1];
		}
		return $p[0];
	}
}
