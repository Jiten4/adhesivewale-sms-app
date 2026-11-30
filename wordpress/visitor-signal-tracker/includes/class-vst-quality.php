<?php
/**
 * Traffic quality classification: BOT > VPN MISMATCH > INCOGNITO > HUMAN.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Quality {

	const HUMAN     = 'HUMAN';
	const BOT       = 'BOT';
	const VPN       = 'VPN MISMATCH';
	const INCOGNITO = 'INCOGNITO';

	public static function all() {
		return array( self::HUMAN, self::BOT, self::VPN, self::INCOGNITO );
	}

	/**
	 * @param array      $visitor Visitor row (merged with the latest values).
	 * @param array      $sig     Signals: bot_ua, headless, webdriver, incognito, proxy, hosting, ever_interacted.
	 * @param array|null $session Current session row.
	 * @return array [ tag, reasons[] ]
	 */
	public static function classify( array $visitor, array $sig, $session = null ) {
		$bot = array();
		if ( ! empty( $sig['bot_ua'] ) ) {
			$bot[] = 'Crawler / bot user agent';
		}
		if ( ! empty( $sig['headless'] ) ) {
			$bot[] = 'Headless browser';
		}
		if ( ! empty( $sig['webdriver'] ) ) {
			$bot[] = 'Automated browser (navigator.webdriver = true)';
		}
		if ( is_array( $session ) && (int) $session['pageviews'] >= 8 && 0 === (int) $session['interactions'] && (int) $session['duration'] <= 60 ) {
			$bot[] = sprintf( 'Rapid hits: %d pages in %ds with zero interaction', (int) $session['pageviews'], (int) $session['duration'] );
		}
		if ( ! empty( $sig['hosting'] ) && empty( $sig['ever_interacted'] ) && (int) ( $visitor['total_pageviews'] ?? 0 ) >= 2 ) {
			$bot[] = 'Datacenter IP with no human interaction';
		}
		if ( $bot ) {
			return array( self::BOT, $bot );
		}

		$vpn = array();
		if ( ! empty( $sig['proxy'] ) ) {
			$vpn[] = 'IP is a known VPN / proxy';
		}
		if ( ! empty( $sig['hosting'] ) ) {
			$vpn[] = 'IP belongs to a datacenter / hosting network';
		}
		$geo_tz = (string) ( $visitor['geo_timezone'] ?? '' );
		$br_tz  = (string) ( $visitor['browser_timezone'] ?? '' );
		if ( '' !== $geo_tz && '' !== $br_tz ) {
			$a = self::offset( $geo_tz );
			$b = self::offset( $br_tz );
			if ( null !== $a && null !== $b && $a !== $b ) {
				$vpn[] = sprintf( 'IP timezone %s (%s) does not match browser timezone %s (%s)', $geo_tz, self::fmt( $a ), $br_tz, self::fmt( $b ) );
			}
		}
		if ( $vpn ) {
			return array( self::VPN, $vpn );
		}

		if ( true === ( $sig['incognito'] ?? null ) ) {
			return array( self::INCOGNITO, array( 'Likely private / incognito window (storage heuristic)' ) );
		}

		return array( self::HUMAN, array( 'No risk signals detected' ) );
	}

	/** UTC offset in seconds right now, or null for an unknown zone. */
	public static function offset( $tz ) {
		try {
			$zone = new DateTimeZone( $tz );
			return $zone->getOffset( new DateTime( 'now', $zone ) );
		} catch ( Exception $e ) {
			return null;
		}
	}

	private static function fmt( $secs ) {
		$sign = $secs < 0 ? '-' : '+';
		$secs = abs( $secs );
		return sprintf( 'UTC%s%02d:%02d', $sign, floor( $secs / 3600 ), ( $secs % 3600 ) / 60 );
	}
}
