<?php
/**
 * Plugin Name: Adhesivewale SMS Gateway
 * Description: Sends WooCommerce order SMS through your own Android phone running the Adhesivewale SMS app. No third-party SMS service.
 * Version:     3.0.1
 * Author:      Adhesivewale
 * License:     GPL-2.0-or-later
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_SMS {

	const OPT = 'aw_sms_settings';
	const NS  = 'aw-sms/v1';

	private static $rank = array( 'queued' => 0, 'sending' => 1, 'sent' => 2, 'delivered' => 3 );

	/* ------------------------------------------------------------------ */
	/* Setup                                                               */
	/* ------------------------------------------------------------------ */

	const DBV = '3';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'aw_sms';
	}

	public static function campaign_table() {
		global $wpdb;
		return $wpdb->prefix . 'aw_sms_campaigns';
	}

	/** Runs the table upgrade when the plugin is updated by uploading a new zip. */
	public static function maybe_upgrade() {
		if ( get_option( 'aw_sms_db' ) !== self::DBV ) {
			self::activate();
		}
	}

	public static function activate() {
		global $wpdb;
		$t = self::table();
		$c = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE $t (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				direction varchar(3) NOT NULL DEFAULT 'out',
				phone varchar(32) NOT NULL DEFAULT '',
				text text NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'queued',
				error varchar(255) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				claimed_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY campaign_id (campaign_id),
				KEY claimed_at (claimed_at)
			) $c;"
		);
		$ct = self::campaign_table();
		dbDelta(
			"CREATE TABLE $ct (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(190) NOT NULL DEFAULT '',
				message text NOT NULL,
				total int(10) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'active',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id)
			) $c;"
		);
		update_option( 'aw_sms_db', self::DBV );
		$s = get_option( self::OPT );
		$s = is_array( $s ) ? $s : array();
		if ( empty( $s['api_key'] ) ) {
			$s['api_key'] = wp_generate_password( 32, false );
			update_option( self::OPT, $s );
		}
	}

	public static function defaults() {
		return array(
			'api_key'        => '',
			'country_code'   => '91',
			'admin_phone'    => '',
			'admin_template' => 'New order #{order_id} on Adhesivewale: Rs.{total} from {name} ({phone}).',
			'templates'      => array(
				'processing' => 'Hi {name}, thank you for your Adhesivewale order #{order_id} of Rs.{total}. We are processing it now.',
				'on-hold'    => 'Hi {name}, your Adhesivewale order #{order_id} is on hold. We will contact you shortly.',
				'completed'  => 'Hi {name}, your Adhesivewale order #{order_id} has been completed/shipped. Thank you for shopping with us!',
				'cancelled'  => 'Hi {name}, your Adhesivewale order #{order_id} has been cancelled. Contact us if this is a mistake.',
				'refunded'   => 'Hi {name}, your Adhesivewale order #{order_id} has been refunded.',
			),
			'enabled'        => array( 'processing' => 1, 'completed' => 1, 'cancelled' => 1 ),
			// Anti-block limits.
			'daily_limit'      => 95,  // all SMS per day (orders + bulk)
			'bulk_daily_limit' => 60,  // bulk/offer SMS per day; the rest is kept free for order SMS
			'bulk_gap'         => 90,  // average seconds between bulk SMS (randomised +/-30%)
			'bulk_start'       => 10,  // bulk sending hours (24h, site timezone)
			'bulk_end'         => 20,
			'optout'           => '',  // numbers that must never get bulk SMS
		);
	}

	public static function settings() {
		$d = self::defaults();
		$s = get_option( self::OPT, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), $d );
		$s['templates'] = wp_parse_args( (array) $s['templates'], $d['templates'] );
		$s['enabled']   = (array) $s['enabled'];
		return $s;
	}

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_aw_sms_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_aw_sms_newkey', array( __CLASS__, 'handle_newkey' ) );
		add_action( 'admin_post_aw_sms_retry', array( __CLASS__, 'handle_retry' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_change' ), 10, 4 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 20, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Queue                                                               */
	/* ------------------------------------------------------------------ */

	public static function normalize_phone( $phone ) {
		$s      = self::settings();
		$digits = ltrim( preg_replace( '/\D+/', '', (string) $phone ), '0' );
		if ( '' === $digits ) {
			return '';
		}
		$cc = preg_replace( '/\D+/', '', $s['country_code'] );
		if ( strlen( $digits ) === 10 && $cc ) {
			$digits = $cc . $digits;
		}
		return '+' . $digits;
	}

	/**
	 * Queue an SMS; the phone app picks it up within a few seconds.
	 *
	 * @return int|WP_Error number queued
	 */
	public static function queue( $phones, $text, $order_id = 0 ) {
		global $wpdb;
		$phones = array_values( array_filter( array_map( array( __CLASS__, 'normalize_phone' ), (array) $phones ) ) );
		if ( empty( $phones ) ) {
			return new WP_Error( 'aw_sms', 'No valid phone number.' );
		}
		if ( '' === trim( (string) $text ) ) {
			return new WP_Error( 'aw_sms', 'Empty message.' );
		}
		$now = current_time( 'mysql' );
		foreach ( $phones as $p ) {
			$wpdb->insert(
				self::table(),
				array(
					'direction'  => 'out',
					'phone'      => $p,
					'text'       => $text,
					'status'     => 'queued',
					'order_id'   => (int) $order_id,
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
		}
		return count( $phones );
	}

	/* ------------------------------------------------------------------ */
	/* REST API used by the phone app                                      */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		$auth = array( __CLASS__, 'auth' );
		register_rest_route( self::NS, '/ping', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'api_ping' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/pending', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'api_pending' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/status', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_status' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/incoming', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_incoming' ), 'permission_callback' => $auth ) );
	}

	public static function auth( WP_REST_Request $req ) {
		// Header only: keys in URLs end up in server and proxy logs.
		$key = $req->get_header( 'x-api-key' );
		$s = self::settings();
		return is_string( $key ) && '' !== $s['api_key'] && hash_equals( $s['api_key'], $key );
	}

	public static function api_ping() {
		update_option( 'aw_sms_last_seen', time(), false );
		return array( 'ok' => true, 'site' => get_bloginfo( 'name' ) );
	}

	/** How many SMS were handed to the phone today. $bulk: null = all, true = bulk only, false = orders only. */
	public static function sent_today( $bulk = null ) {
		global $wpdb;
		$t   = self::table();
		$sql = $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE direction = 'out' AND claimed_at >= %s", current_time( 'Y-m-d' ) . ' 00:00:00' );
		if ( true === $bulk ) {
			$sql .= ' AND campaign_id > 0';
		} elseif ( false === $bulk ) {
			$sql .= ' AND campaign_id = 0';
		}
		return (int) $wpdb->get_var( $sql );
	}

	/** Is "now" inside the bulk sending window? */
	public static function in_bulk_hours() {
		$s = self::settings();
		$h = (int) current_time( 'G' );
		return $h >= (int) $s['bulk_start'] && $h < (int) $s['bulk_end'];
	}

	private static function claim( $row ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		// The status condition makes sure a row is never sent twice.
		return (bool) $wpdb->update(
			self::table(),
			array( 'status' => 'sending', 'updated_at' => $now, 'claimed_at' => $now ),
			array( 'id' => $row['id'], 'status' => 'queued' )
		);
	}

	public static function api_pending( WP_REST_Request $req ) {
		global $wpdb;
		update_option( 'aw_sms_last_seen', time(), false );
		$s     = self::settings();
		$t     = self::table();
		$ct    = self::campaign_table();
		$limit = min( 20, max( 1, (int) $req->get_param( 'limit' ) ?: 5 ) );
		$out   = array();

		$room = (int) $s['daily_limit'] - self::sent_today();
		if ( $room <= 0 ) {
			return array( 'messages' => $out, 'note' => 'daily limit reached' );
		}

		// 1. Order / transactional SMS first, no delay.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, phone, text FROM $t WHERE direction = 'out' AND status = 'queued' AND campaign_id = 0 ORDER BY id ASC LIMIT %d", min( $limit, $room ) ),
			ARRAY_A
		);
		foreach ( (array) $rows as $r ) {
			if ( self::claim( $r ) ) {
				$out[] = array( 'id' => (int) $r['id'], 'phone' => $r['phone'], 'text' => $r['text'] );
			}
		}
		if ( $out ) {
			return array( 'messages' => $out );
		}

		// 2. At most ONE bulk SMS per poll, with a random gap, inside sending hours, under the bulk daily cap.
		if ( ! self::in_bulk_hours() ) {
			return array( 'messages' => $out, 'note' => 'outside bulk hours' );
		}
		if ( self::sent_today( true ) >= (int) $s['bulk_daily_limit'] ) {
			return array( 'messages' => $out, 'note' => 'bulk daily limit reached' );
		}
		if ( time() < (int) get_option( 'aw_sms_next_bulk', 0 ) ) {
			return array( 'messages' => $out, 'note' => 'waiting for gap' );
		}
		$row = $wpdb->get_row(
			"SELECT m.id, m.phone, m.text FROM $t m JOIN $ct c ON c.id = m.campaign_id
			 WHERE m.direction = 'out' AND m.status = 'queued' AND c.status = 'active'
			 ORDER BY m.campaign_id ASC, m.id ASC LIMIT 1",
			ARRAY_A
		);
		if ( $row && self::claim( $row ) ) {
			$gap = max( 10, (int) $s['bulk_gap'] );
			update_option( 'aw_sms_next_bulk', time() + wp_rand( (int) ( $gap * 0.7 ), (int) ( $gap * 1.3 ) ), false );
			$out[] = array( 'id' => (int) $row['id'], 'phone' => $row['phone'], 'text' => $row['text'] );
		}
		return array( 'messages' => $out );
	}

	public static function api_status( WP_REST_Request $req ) {
		global $wpdb;
		$p      = $req->get_json_params();
		$p      = is_array( $p ) ? $p : $req->get_params();
		$id     = (int) ( $p['id'] ?? 0 );
		$status = sanitize_key( $p['status'] ?? '' );
		$error  = sanitize_text_field( $p['error'] ?? '' );
		if ( ! $id || ! in_array( $status, array( 'sent', 'failed', 'delivered' ), true ) ) {
			return new WP_Error( 'aw_sms', 'Bad request', array( 'status' => 400 ) );
		}
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) );
		if ( ! $row ) {
			return new WP_Error( 'aw_sms', 'Not found', array( 'status' => 404 ) );
		}
		// Never go backwards (e.g. delivered -> sent) and keep failures as failures.
		if ( 'failed' === $row->status ) {
			return array( 'ok' => true );
		}
		if ( 'failed' !== $status && ( self::$rank[ $status ] ?? 0 ) <= ( self::$rank[ $row->status ] ?? 0 ) ) {
			return array( 'ok' => true );
		}
		$wpdb->update(
			$t,
			array( 'status' => $status, 'error' => substr( $error, 0, 250 ), 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $id )
		);
		if ( $row->order_id && function_exists( 'wc_get_order' ) && in_array( $status, array( 'sent', 'failed' ), true ) ) {
			$order = wc_get_order( $row->order_id );
			if ( $order ) {
				$order->add_order_note( 'sent' === $status ? 'SMS sent to ' . $row->phone . '.' : 'SMS to ' . $row->phone . ' failed: ' . $error );
			}
		}
		return array( 'ok' => true );
	}

	public static function api_incoming( WP_REST_Request $req ) {
		global $wpdb;
		$p    = $req->get_json_params();
		$p    = is_array( $p ) ? $p : $req->get_params();
		$from = sanitize_text_field( $p['from'] ?? '' );
		$text = sanitize_textarea_field( $p['text'] ?? '' );
		$now  = current_time( 'mysql' );
		$wpdb->insert(
			self::table(),
			array(
				'direction'  => 'in',
				'phone'      => substr( $from, 0, 32 ),
				'text'       => $text,
				'status'     => 'received',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		do_action( 'aw_sms_incoming', $from, $text );
		return array( 'ok' => true );
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce                                                         */
	/* ------------------------------------------------------------------ */

	public static function fill( $template, $order ) {
		return strtr(
			$template,
			array(
				'{name}'     => $order->get_billing_first_name(),
				'{order_id}' => $order->get_order_number(),
				'{total}'    => $order->get_total(),
				'{status}'   => self::status_name( $order->get_status() ),
				'{phone}'    => $order->get_billing_phone(),
				'{site}'     => get_bloginfo( 'name' ),
			)
		);
	}

	public static function on_status_change( $order_id, $from, $to, $order ) {
		$s = self::settings();
		if ( empty( $s['enabled'][ $to ] ) || empty( $s['templates'][ $to ] ) || ! $order->get_billing_phone() ) {
			return;
		}
		$r = self::queue( $order->get_billing_phone(), self::fill( $s['templates'][ $to ], $order ), $order_id );
		if ( is_wp_error( $r ) ) {
			$order->add_order_note( 'SMS not queued: ' . $r->get_error_message() );
		}
	}

	public static function on_new_order( $order_id ) {
		$s = self::settings();
		if ( empty( $s['admin_phone'] ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order ) {
			self::queue( array_map( 'trim', explode( ',', $s['admin_phone'] ) ), self::fill( $s['admin_template'], $order ) );
		}
	}

	private static function status_name( $st ) {
		return function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $st ) : ucfirst( $st );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_menu_page( 'Adhesivewale SMS', 'Adhesivewale SMS', 'manage_options', 'aw-sms', array( __CLASS__, 'page' ), 'dashicons-smartphone', 56 );
	}

	public static function register() {
		register_setting( 'aw_sms', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$cur = self::settings();
		$d   = self::defaults();
		$out = array(
			'api_key'        => $cur['api_key'], // only changed via "Generate new key"
			'country_code'   => preg_replace( '/\D+/', '', $in['country_code'] ?? '91' ),
			'admin_phone'    => sanitize_text_field( $in['admin_phone'] ?? '' ),
			'admin_template' => sanitize_textarea_field( $in['admin_template'] ?? '' ),
			'templates'      => array(),
			'enabled'        => array(),
			'daily_limit'      => max( 1, (int) ( $in['daily_limit'] ?? $d['daily_limit'] ) ),
			'bulk_daily_limit' => max( 0, (int) ( $in['bulk_daily_limit'] ?? $d['bulk_daily_limit'] ) ),
			'bulk_gap'         => max( 10, (int) ( $in['bulk_gap'] ?? $d['bulk_gap'] ) ),
			'bulk_start'       => min( 23, max( 0, (int) ( $in['bulk_start'] ?? $d['bulk_start'] ) ) ),
			'bulk_end'         => min( 24, max( 1, (int) ( $in['bulk_end'] ?? $d['bulk_end'] ) ) ),
			'optout'           => sanitize_textarea_field( $in['optout'] ?? '' ),
		);
		foreach ( array_keys( $d['templates'] ) as $st ) {
			$out['templates'][ $st ] = sanitize_textarea_field( $in['templates'][ $st ] ?? '' );
			$out['enabled'][ $st ]   = empty( $in['enabled'][ $st ] ) ? 0 : 1;
		}
		return $out;
	}

	public static function page() {
		global $wpdb;
		$s    = self::settings();
		$o    = self::OPT;
		$seen = (int) get_option( 'aw_sms_last_seen', 0 );
		$ago  = $seen ? time() - $seen : null;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT 50' );
		$msg  = isset( $_GET['aw_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aw_msg'] ) ) : '';
		?>
		<div class="wrap">
			<h1>Adhesivewale SMS Gateway</h1>
			<?php if ( $msg ) : ?><div class="notice notice-info"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>

			<h2>Phone status</h2>
			<p>
			<?php if ( null === $ago ) : ?>
				<strong style="color:#b32d2e">Never connected.</strong> Set up the app on your phone using the details below.
			<?php elseif ( $ago < 120 ) : ?>
				<strong style="color:#008a20">● Online</strong> (last check <?php echo (int) $ago; ?> seconds ago)
			<?php else : ?>
				<strong style="color:#b32d2e">● Offline</strong> (last seen <?php echo esc_html( human_time_diff( $seen ) ); ?> ago). Check the phone is on, online and the app is running.
			<?php endif; ?>
			</p>

			<h2>App connection details</h2>
			<table class="form-table">
				<tr><th>Server URL</th><td><code><?php echo esc_html( rest_url( self::NS ) ); ?></code></td></tr>
				<tr><th>API key</th><td><code><?php echo esc_html( $s['api_key'] ); ?></code>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('The phone app will stop working until you enter the new key. Continue?');">
						<input type="hidden" name="action" value="aw_sms_newkey"><?php wp_nonce_field( 'aw_sms_newkey' ); ?>
						<?php submit_button( 'Generate new key', 'small', 'submit', false ); ?>
					</form></td></tr>
			</table>

			<h2>Send a test SMS</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aw_sms_test"><?php wp_nonce_field( 'aw_sms_test' ); ?>
				<input name="phone" placeholder="98765 43210" required>
				<input name="text" class="regular-text" value="Test SMS from Adhesivewale">
				<?php submit_button( 'Queue test SMS', 'secondary', 'submit', false ); ?>
			</form>

			<form method="post" action="options.php">
				<?php settings_fields( 'aw_sms' ); ?>
				<h2>Customer order messages</h2>
				<p>Placeholders: <code>{name}</code> <code>{order_id}</code> <code>{total}</code> <code>{status}</code> <code>{phone}</code> <code>{site}</code></p>
				<table class="form-table">
					<tr><th>Default country code</th><td><input size="4" name="<?php echo esc_attr( $o ); ?>[country_code]" value="<?php echo esc_attr( $s['country_code'] ); ?>"> <span class="description">Added to 10-digit numbers (91 = India).</span></td></tr>
					<?php foreach ( $s['templates'] as $st => $tpl ) : ?>
						<tr><th><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[enabled][<?php echo esc_attr( $st ); ?>]" value="1" <?php checked( ! empty( $s['enabled'][ $st ] ) ); ?>> <?php echo esc_html( self::status_name( $st ) ); ?></label></th>
						<td><textarea class="large-text" rows="2" name="<?php echo esc_attr( $o ); ?>[templates][<?php echo esc_attr( $st ); ?>]"><?php echo esc_textarea( $tpl ); ?></textarea></td></tr>
					<?php endforeach; ?>
				</table>
				<h2>Admin alert on new order</h2>
				<table class="form-table">
					<tr><th>Admin phone(s)</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[admin_phone]" value="<?php echo esc_attr( $s['admin_phone'] ); ?>"> <span class="description">Comma-separated. Blank = off.</span></td></tr>
					<tr><th>Message</th><td><textarea class="large-text" rows="2" name="<?php echo esc_attr( $o ); ?>[admin_template]"><?php echo esc_textarea( $s['admin_template'] ); ?></textarea></td></tr>
				</table>
				<h2>Sending limits (protect your SIM from being blocked)</h2>
				<p>Today: <strong><?php echo (int) self::sent_today(); ?></strong> sent in total (<?php echo (int) self::sent_today( false ); ?> order, <?php echo (int) self::sent_today( true ); ?> bulk).</p>
				<table class="form-table">
					<tr><th>Max SMS per day (all)</th><td><input type="number" min="1" name="<?php echo esc_attr( $o ); ?>[daily_limit]" value="<?php echo (int) $s['daily_limit']; ?>"> <span class="description">Keep under your SIM plan's daily SMS limit (many Indian plans: 100/day per SIM; double it if the app uses both SIMs).</span></td></tr>
					<tr><th>Max bulk/offer SMS per day</th><td><input type="number" min="0" name="<?php echo esc_attr( $o ); ?>[bulk_daily_limit]" value="<?php echo (int) $s['bulk_daily_limit']; ?>"> <span class="description">The rest is kept free for order SMS.</span></td></tr>
					<tr><th>Gap between bulk SMS</th><td><input type="number" min="10" name="<?php echo esc_attr( $o ); ?>[bulk_gap]" value="<?php echo (int) $s['bulk_gap']; ?>"> seconds <span class="description">(randomised ±30% so it looks natural; 60–120 recommended)</span></td></tr>
					<tr><th>Bulk sending hours</th><td>from <input type="number" min="0" max="23" style="width:60px" name="<?php echo esc_attr( $o ); ?>[bulk_start]" value="<?php echo (int) $s['bulk_start']; ?>">:00 to <input type="number" min="1" max="24" style="width:60px" name="<?php echo esc_attr( $o ); ?>[bulk_end]" value="<?php echo (int) $s['bulk_end']; ?>">:00 <span class="description">Site time is now <?php echo esc_html( current_time( 'H:i' ) ); ?>. Promotional SMS in India is allowed only 9:00–21:00.</span></td></tr>
					<tr><th>Do-not-send list</th><td><textarea class="large-text" rows="3" name="<?php echo esc_attr( $o ); ?>[optout]" placeholder="One number per line or comma-separated"><?php echo esc_textarea( $s['optout'] ); ?></textarea><p class="description">Customers who asked not to receive offers. They are skipped in every bulk upload (order SMS still go).</p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2>Recent messages</h2>
			<table class="widefat striped">
				<thead><tr><th>#</th><th>Time</th><th>Dir</th><th>Phone</th><th>Message</th><th>Status</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="7">No messages yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( (array) $rows as $r ) : ?>
					<tr>
						<td><?php echo (int) $r->id; ?></td>
						<td><?php echo esc_html( $r->created_at ); ?></td>
						<td><?php echo 'in' === $r->direction ? '⬅ In' : 'Out ➡'; ?></td>
						<td><?php echo esc_html( $r->phone ); ?></td>
						<td><?php echo esc_html( $r->text ); ?></td>
						<td><?php echo esc_html( $r->status ); ?><?php echo $r->error ? '<br><small>' . esc_html( $r->error ) . '</small>' : ''; ?></td>
						<td>
						<?php if ( 'out' === $r->direction && in_array( $r->status, array( 'failed', 'sending' ), true ) ) : ?>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aw_sms_retry&id=' . (int) $r->id ), 'aw_sms_retry' ) ); ?>">Retry</a>
						<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( 'aw_msg', rawurlencode( $msg ), admin_url( 'admin.php?page=aw-sms' ) ) );
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sms_test' );
		$r = self::queue(
			sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['text'] ?? 'Test' ) )
		);
		self::back( is_wp_error( $r ) ? 'Error: ' . $r->get_error_message() : 'Test SMS queued. The phone will send it within a few seconds; refresh to see the status.' );
	}

	public static function handle_newkey() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sms_newkey' );
		$s            = get_option( self::OPT, array() );
		$s            = is_array( $s ) ? $s : array();
		$s['api_key'] = wp_generate_password( 32, false );
		update_option( self::OPT, $s );
		self::back( 'New API key generated. Enter it in the phone app.' );
	}

	public static function handle_retry() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sms_retry' );
		$wpdb->update(
			self::table(),
			array( 'status' => 'queued', 'error' => '', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => (int) ( $_GET['id'] ?? 0 ), 'direction' => 'out' )
		);
		self::back( 'Message re-queued.' );
	}
}

register_activation_hook( __FILE__, array( 'AW_SMS', 'activate' ) );
AW_SMS::init();

require_once __DIR__ . '/bulk.php';
AW_SMS_Bulk::init();

/**
 * Use from any theme/plugin code:  aw_send_sms( '9876543210', 'Hello from Adhesivewale' );
 */
function aw_send_sms( $phone, $text ) {
	return AW_SMS::queue( $phone, $text );
}
