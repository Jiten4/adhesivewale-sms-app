<?php
/**
 * Admin dashboard: Live overview, Visitor table + detail drawer, Settings, CSV export.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Admin {

	const SLUG     = 'visitor-signals';
	const PER_PAGE = 25;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_vst_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_vst_test_webhook', array( __CLASS__, 'handle_test_webhook' ) );
		add_action( 'admin_post_vst_purge', array( __CLASS__, 'handle_purge' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VST_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_menu_page( __( 'Visitor Signals', 'visitor-signal-tracker' ), __( 'Visitor Signals', 'visitor-signal-tracker' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ), 'dashicons-visibility', 58 );
	}

	public static function register_settings() {
		register_setting( 'vst_settings_group', VST_Settings::OPTION, array( 'sanitize_callback' => array( 'VST_Settings', 'sanitize' ) ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'visitor-signal-tracker' ) . '</a>' );
		return $links;
	}

	public static function url( $tab = 'overview', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'vst-admin', VST_URL . 'assets/css/admin.css', array(), VST_VERSION );
		wp_enqueue_script( 'vst-admin', VST_URL . 'assets/js/admin.js', array(), VST_VERSION, true );
		wp_localize_script(
			'vst-admin',
			'VST_ADMIN',
			array(
				'rest'  => esc_url_raw( rest_url( VST_REST::NS . '/admin/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Page shell                                                          */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'visitor-signal-tracker' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch is read-only.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tabs = array(
			'overview' => __( 'Live Overview', 'visitor-signal-tracker' ),
			'visitors' => __( 'Visitors', 'visitor-signal-tracker' ),
			'settings' => __( 'Settings', 'visitor-signal-tracker' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		echo '<div class="wrap vst-wrap">';
		echo '<div class="vst-header"><h1><span class="dashicons dashicons-visibility"></span> ' . esc_html__( 'Visitor Signal Tracker', 'visitor-signal-tracker' ) . '</h1></div>';
		self::notice();
		echo '<nav class="nav-tab-wrapper vst-tabs">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::url( $k ) ), $k === $tab ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'visitors' === $tab ) {
			self::render_visitors();
		} elseif ( 'settings' === $tab ) {
			self::render_settings();
		} else {
			self::render_overview();
		}
		self::render_drawer();
		echo '</div>';
	}

	private static function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = isset( $_GET['vst_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['vst_msg'] ) ) : '';
		if ( '' === $msg ) {
			return;
		}
		$err = 0 === strpos( $msg, 'Error' );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $err ? 'error' : 'success', esc_html( $msg ) );
	}

	public static function badge( $quality ) {
		$cls = array(
			VST_Quality::HUMAN     => 'human',
			VST_Quality::BOT       => 'bot',
			VST_Quality::VPN       => 'vpn',
			VST_Quality::INCOGNITO => 'incognito',
		);
		$c = isset( $cls[ $quality ] ) ? $cls[ $quality ] : 'human';
		return '<span class="vst-badge vst-badge--' . esc_attr( $c ) . '">' . esc_html( $quality ) . '</span>';
	}

	/* ------------------------------------------------------------------ */
	/* Overview                                                            */
	/* ------------------------------------------------------------------ */

	private static function render_overview() {
		$s     = VST_REST::get_stats();
		$cards = array(
			'active_now'     => array( __( 'Active visitors now', 'visitor-signal-tracker' ), 'last 5 minutes', 'live' ),
			'visitors_today' => array( __( 'Visitors today', 'visitor-signal-tracker' ), '', '' ),
			'total_signals'  => array( __( 'Signals detected', 'visitor-signal-tracker' ), 'page views, pings & events', '' ),
			'forms'          => array( __( 'Forms submitted', 'visitor-signal-tracker' ), 'unique visitors', '' ),
			'hot_leads'      => array( __( 'Hot leads', 'visitor-signal-tracker' ), '', 'hot' ),
			'total_visitors' => array( __( 'Total visitors', 'visitor-signal-tracker' ), 'in retention window', '' ),
		);
		echo '<div class="vst-cards" id="vst-cards">';
		foreach ( $cards as $key => $c ) {
			printf(
				'<div class="vst-card vst-card--%1$s"><div class="vst-card__label">%2$s%5$s</div><div class="vst-card__value" data-stat="%3$s">%4$s</div><div class="vst-card__sub">%6$s</div></div>',
				esc_attr( $c[2] ? $c[2] : 'plain' ),
				esc_html( $c[0] ),
				esc_attr( $key ),
				esc_html( number_format_i18n( $s[ $key ] ) ),
				'live' === $c[2] ? ' <span class="vst-pulse"></span>' : '',
				esc_html( $c[1] )
			);
		}
		echo '</div>';

		$total = max( 1, array_sum( $s['quality'] ) );
		echo '<div class="vst-grid"><div class="vst-panel"><h2>' . esc_html__( 'Traffic quality', 'visitor-signal-tracker' ) . '</h2><div id="vst-quality">';
		foreach ( $s['quality'] as $q => $n ) {
			$pct = round( $n * 100 / $total );
			printf(
				'<div class="vst-bar"><div class="vst-bar__head">%1$s <span data-q="%2$s">%3$s</span></div><div class="vst-bar__track"><div class="vst-bar__fill vst-fill--%4$s" style="width:%5$d%%"></div></div></div>',
				self::badge( $q ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge().
				esc_attr( $q ),
				esc_html( number_format_i18n( $n ) . ' (' . $pct . '%)' ),
				esc_attr( strtolower( strtok( $q, ' ' ) ) ),
				(int) $pct
			);
		}
		echo '</div><p class="vst-muted"><a href="' . esc_url( self::url( 'visitors', array( 'lead' => 'hot' ) ) ) . '">' . esc_html__( 'View hot leads →', 'visitor-signal-tracker' ) . '</a></p></div>';

		echo '<div class="vst-panel"><h2>' . esc_html__( 'Live now', 'visitor-signal-tracker' ) . ' <span class="vst-muted vst-small">' . esc_html__( 'auto-refreshes every 15 s', 'visitor-signal-tracker' ) . '</span></h2>';
		echo '<table class="vst-live widefat"><thead><tr><th>' . esc_html__( 'Visitor', 'visitor-signal-tracker' ) . '</th><th>' . esc_html__( 'Page', 'visitor-signal-tracker' ) . '</th><th>' . esc_html__( 'Quality', 'visitor-signal-tracker' ) . '</th><th>' . esc_html__( 'Seen', 'visitor-signal-tracker' ) . '</th></tr></thead><tbody id="vst-live">';
		self::live_rows( $s['live'] );
		echo '</tbody></table></div></div>';
	}

	private static function live_rows( $live ) {
		if ( ! $live ) {
			echo '<tr><td colspan="4" class="vst-muted">' . esc_html__( 'Nobody on the site right now.', 'visitor-signal-tracker' ) . '</td></tr>';
			return;
		}
		foreach ( $live as $l ) {
			printf(
				'<tr class="vst-row" data-vid="%1$s"><td><strong>%2$s</strong><br><span class="vst-muted">%3$s</span></td><td><code>%4$s</code></td><td>%5$s%6$s</td><td>%7$s ago</td></tr>',
				esc_attr( $l['vid'] ),
				esc_html( $l['where'] ? $l['where'] : substr( $l['vid'], 0, 8 ) ),
				esc_html( $l['device'] ),
				esc_html( $l['page'] ),
				self::badge( $l['quality'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$l['hot'] ? ' <span class="vst-badge vst-badge--hot">HOT LEAD</span>' : '',
				esc_html( $l['ago'] )
			);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Visitors table                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Read filters from a request array.
	 *
	 * @param array $src $_GET.
	 * @return array
	 */
	public static function filters( $src ) {
		$q       = isset( $src['quality'] ) ? sanitize_text_field( wp_unslash( $src['quality'] ) ) : '';
		$lead    = isset( $src['lead'] ) ? sanitize_key( wp_unslash( $src['lead'] ) ) : '';
		$days    = isset( $src['days'] ) ? absint( $src['days'] ) : 0;
		$device  = isset( $src['device'] ) ? sanitize_text_field( wp_unslash( $src['device'] ) ) : '';
		return array(
			's'       => isset( $src['s'] ) ? sanitize_text_field( wp_unslash( $src['s'] ) ) : '',
			'quality' => in_array( $q, VST_Quality::all(), true ) ? $q : '',
			'lead'    => in_array( $lead, array( 'hot', 'submitted', 'not_filled' ), true ) ? $lead : '',
			'days'    => in_array( $days, array( 1, 7, 30, 90 ), true ) ? $days : 0,
			'device'  => in_array( $device, array( 'Mobile', 'Tablet', 'Desktop' ), true ) ? $device : '',
		);
	}

	/**
	 * WHERE clause + params for the filters.
	 *
	 * @return array [ sql, params ]
	 */
	public static function where( $f ) {
		global $wpdb;
		$w = array( '1=1' );
		$p = array();
		if ( '' !== $f['s'] ) {
			$like = '%' . $wpdb->esc_like( $f['s'] ) . '%';
			$w[]  = '(visitor_id LIKE %s OR ip LIKE %s OR city LIKE %s OR region LIKE %s OR country LIKE %s OR isp LIKE %s OR lead_data LIKE %s)';
			array_push( $p, $like, $like, $like, $like, $like, $like, $like );
		}
		if ( '' !== $f['quality'] ) {
			$w[] = 'quality = %s';
			$p[] = $f['quality'];
		}
		if ( 'hot' === $f['lead'] ) {
			$w[] = 'is_hot = 1';
		} elseif ( '' !== $f['lead'] ) {
			$w[] = 'form_status = %s';
			$p[] = $f['lead'];
		}
		if ( $f['days'] ) {
			$w[] = 'last_seen >= %s';
			$p[] = gmdate( 'Y-m-d H:i:s', time() - $f['days'] * DAY_IN_SECONDS );
		}
		if ( '' !== $f['device'] ) {
			$w[] = 'device_type = %s';
			$p[] = $f['device'];
		}
		return array( implode( ' AND ', $w ), $p );
	}

	private static function render_visitors() {
		global $wpdb;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$f     = self::filters( $_GET );
		$paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable
		$vt               = VST_Installer::visitors_table();
		list( $w, $params ) = self::where( $f );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$count_sql = "SELECT COUNT(*) FROM $vt WHERE $w";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $vt WHERE $w ORDER BY last_seen DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$export = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'vst_export' ), array_filter( $f ) ), admin_url( 'admin-post.php' ) ), 'vst_export' );
		?>
		<form method="get" class="vst-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="tab" value="visitors">
			<input type="search" name="s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="<?php esc_attr_e( 'Search ID, IP, city, ISP, form data…', 'visitor-signal-tracker' ); ?>">
			<select name="quality">
				<option value=""><?php esc_html_e( 'All traffic', 'visitor-signal-tracker' ); ?></option>
				<?php foreach ( VST_Quality::all() as $q ) : ?>
					<option value="<?php echo esc_attr( $q ); ?>" <?php selected( $f['quality'], $q ); ?>><?php echo esc_html( $q ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="lead">
				<option value=""><?php esc_html_e( 'All leads', 'visitor-signal-tracker' ); ?></option>
				<option value="hot" <?php selected( $f['lead'], 'hot' ); ?>><?php esc_html_e( 'HOT LEAD', 'visitor-signal-tracker' ); ?></option>
				<option value="submitted" <?php selected( $f['lead'], 'submitted' ); ?>><?php esc_html_e( 'Form submitted', 'visitor-signal-tracker' ); ?></option>
				<option value="not_filled" <?php selected( $f['lead'], 'not_filled' ); ?>><?php esc_html_e( 'Form not filled yet', 'visitor-signal-tracker' ); ?></option>
			</select>
			<select name="device">
				<option value=""><?php esc_html_e( 'All devices', 'visitor-signal-tracker' ); ?></option>
				<?php foreach ( array( 'Mobile', 'Tablet', 'Desktop' ) as $dv ) : ?>
					<option value="<?php echo esc_attr( $dv ); ?>" <?php selected( $f['device'], $dv ); ?>><?php echo esc_html( $dv ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="days">
				<option value="0"><?php esc_html_e( 'Any time', 'visitor-signal-tracker' ); ?></option>
				<?php foreach ( array( 1 => 'Last 24 hours', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days' ) as $dval => $dlabel ) : ?>
					<option value="<?php echo (int) $dval; ?>" <?php selected( $f['days'], $dval ); ?>><?php echo esc_html( $dlabel ); ?></option>
				<?php endforeach; ?>
			</select>
			<button class="button"><?php esc_html_e( 'Filter', 'visitor-signal-tracker' ); ?></button>
			<a class="button button-primary vst-export" href="<?php echo esc_url( $export ); ?>"><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Export CSV', 'visitor-signal-tracker' ); ?></a>
			<span class="vst-muted"><?php echo esc_html( sprintf( _n( '%s visitor', '%s visitors', $total, 'visitor-signal-tracker' ), number_format_i18n( $total ) ) ); ?></span>
		</form>

		<table class="widefat vst-table">
			<thead><tr>
				<th><?php esc_html_e( 'Visitor', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'Network', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'Device', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'Quality', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'Lead', 'visitor-signal-tracker' ); ?></th>
				<th class="num"><?php esc_html_e( 'Sessions', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'First seen', 'visitor-signal-tracker' ); ?></th>
				<th><?php esc_html_e( 'Last seen', 'visitor-signal-tracker' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="8" class="vst-empty"><?php esc_html_e( 'No visitors match these filters yet.', 'visitor-signal-tracker' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( (array) $rows as $r ) : ?>
				<tr class="vst-row" data-vid="<?php echo esc_attr( $r['visitor_id'] ); ?>" tabindex="0">
					<td>
						<strong><?php echo esc_html( trim( $r['city'] . ', ' . $r['country_code'], ', ' ) ? trim( $r['city'] . ', ' . $r['country_code'], ', ' ) : __( 'Unknown location', 'visitor-signal-tracker' ) ); ?></strong><br>
						<code class="vst-muted"><?php echo esc_html( substr( $r['visitor_id'], 0, 8 ) ); ?></code> <span class="vst-muted"><?php echo esc_html( $r['ip'] ); ?></span>
					</td>
					<td><?php echo esc_html( $r['isp'] ? $r['isp'] : '—' ); ?><br><span class="vst-muted"><?php echo esc_html( $r['connection_type'] ); ?></span></td>
					<td><?php echo esc_html( $r['device_type'] . ' · ' . trim( $r['os'] . ' ' . $r['os_version'] ) ); ?><br><span class="vst-muted"><?php echo esc_html( trim( $r['browser'] . ' ' . $r['browser_version'] ) . ( $r['screen'] ? ' · ' . $r['screen'] : '' ) ); ?></span></td>
					<td><?php echo self::badge( $r['quality'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					<td>
						<?php if ( (int) $r['is_hot'] ) : ?><span class="vst-badge vst-badge--hot">HOT LEAD</span><br><?php endif; ?>
						<span class="vst-status vst-status--<?php echo esc_attr( $r['form_status'] ); ?>"><?php echo 'submitted' === $r['form_status'] ? esc_html__( 'Submitted', 'visitor-signal-tracker' ) : esc_html__( 'Form not filled yet', 'visitor-signal-tracker' ); ?></span>
					</td>
					<td class="num"><?php echo (int) $r['total_sessions']; ?></td>
					<td><?php echo esc_html( human_time_diff( strtotime( $r['first_seen'] . ' UTC' ) ) ); ?> <?php esc_html_e( 'ago', 'visitor-signal-tracker' ); ?></td>
					<td><?php echo esc_html( human_time_diff( strtotime( $r['last_seen'] . ' UTC' ) ) ); ?> <?php esc_html_e( 'ago', 'visitor-signal-tracker' ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( 'visitors', array_filter( $f ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Detail drawer (filled by admin.js)                                  */
	/* ------------------------------------------------------------------ */

	private static function render_drawer() {
		?>
		<div class="vst-drawer-overlay" id="vst-overlay" hidden></div>
		<aside class="vst-drawer" id="vst-drawer" aria-hidden="true" aria-label="<?php esc_attr_e( 'Visitor details', 'visitor-signal-tracker' ); ?>">
			<button type="button" class="vst-drawer__close" id="vst-close" aria-label="<?php esc_attr_e( 'Close', 'visitor-signal-tracker' ); ?>">&times;</button>
			<div id="vst-drawer-body"><p class="vst-muted"><?php esc_html_e( 'Loading…', 'visitor-signal-tracker' ); ?></p></div>
		</aside>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	private static function render_settings() {
		$s   = VST_Settings::all();
		$o   = VST_Settings::OPTION;
		$log = (array) get_option( VST_Webhook::LOG, array() );
		?>
		<form method="post" action="options.php" class="vst-settings">
			<?php settings_fields( 'vst_settings_group' ); ?>

			<div class="vst-panel">
				<h2><?php esc_html_e( 'Identity & network', 'visitor-signal-tracker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="vst-provider"><?php esc_html_e( 'IP lookup service', 'visitor-signal-tracker' ); ?></label></th><td>
						<select id="vst-provider" name="<?php echo esc_attr( $o ); ?>[ip_provider]">
							<option value="ip-api" <?php selected( $s['ip_provider'], 'ip-api' ); ?>>ip-api.com (free, no key: 45 lookups/min)</option>
							<option value="ipinfo" <?php selected( $s['ip_provider'], 'ipinfo' ); ?>>ipinfo.io (free key: 50,000/month)</option>
							<option value="none" <?php selected( $s['ip_provider'], 'none' ); ?>><?php esc_html_e( 'Off (no location lookup)', 'visitor-signal-tracker' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Each IP is looked up once and cached for 7 days.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><label for="vst-key"><?php esc_html_e( 'API key / token', 'visitor-signal-tracker' ); ?></label></th><td>
						<input id="vst-key" type="text" class="regular-text" name="<?php echo esc_attr( $o ); ?>[ip_api_key]" value="<?php echo esc_attr( $s['ip_api_key'] ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optional for ip-api.com (a Pro key enables HTTPS and higher limits). Recommended for ipinfo.io.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'IP privacy', 'visitor-signal-tracker' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[mask_ip]" value="1" <?php checked( $s['mask_ip'] ); ?>> <?php esc_html_e( 'Anonymise stored IP addresses', 'visitor-signal-tracker' ); ?></label>
						<select name="<?php echo esc_attr( $o ); ?>[mask_octets]">
							<option value="1" <?php selected( (int) $s['mask_octets'], 1 ); ?>><?php esc_html_e( 'Mask last octet (49.36.12.0)', 'visitor-signal-tracker' ); ?></option>
							<option value="2" <?php selected( (int) $s['mask_octets'], 2 ); ?>><?php esc_html_e( 'Mask last two octets (49.36.0.0)', 'visitor-signal-tracker' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Location is still looked up from the full IP, which is never stored when masking is on.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><label for="vst-proxy"><?php esc_html_e( 'Site is behind', 'visitor-signal-tracker' ); ?></label></th><td>
						<select id="vst-proxy" name="<?php echo esc_attr( $o ); ?>[proxy_header]">
							<option value="" <?php selected( $s['proxy_header'], '' ); ?>><?php esc_html_e( 'Nothing (direct)', 'visitor-signal-tracker' ); ?></option>
							<option value="cf" <?php selected( $s['proxy_header'], 'cf' ); ?>>Cloudflare (CF-Connecting-IP)</option>
							<option value="xff" <?php selected( $s['proxy_header'], 'xff' ); ?>>Load balancer / proxy (X-Forwarded-For)</option>
							<option value="xri" <?php selected( $s['proxy_header'], 'xri' ); ?>>Nginx proxy (X-Real-IP)</option>
						</select>
						<p class="description"><?php esc_html_e( 'Only change this if your site really is behind that service, otherwise visitors could fake their IP.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
				</table>
			</div>

			<div class="vst-panel">
				<h2><?php esc_html_e( 'Lead intent', 'visitor-signal-tracker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="vst-hot"><?php esc_html_e( 'Hot lead after', 'visitor-signal-tracker' ); ?></label></th><td>
						<input id="vst-hot" type="number" min="1" max="100" style="width:80px" name="<?php echo esc_attr( $o ); ?>[hot_sessions]" value="<?php echo (int) $s['hot_sessions']; ?>"> <?php esc_html_e( 'sessions', 'visitor-signal-tracker' ); ?>
					</td></tr>
					<tr><th><label for="vst-pages"><?php esc_html_e( 'High-intent pages', 'visitor-signal-tracker' ); ?></label></th><td>
						<textarea id="vst-pages" rows="5" class="large-text code" name="<?php echo esc_attr( $o ); ?>[hot_pages]"><?php echo esc_textarea( $s['hot_pages'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One path per line. Visiting one of these (or a sub-page) without submitting a form marks the visitor as a HOT LEAD.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Form data', 'visitor-signal-tracker' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[capture_form_fields]" value="1" <?php checked( $s['capture_form_fields'] ); ?>> <?php esc_html_e( 'Save submitted form fields (name, email, phone…) with the visitor and send them to the CRM', 'visitor-signal-tracker' ); ?></label>
						<p class="description"><?php esc_html_e( 'Passwords, card numbers, OTPs and captcha fields are never captured.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><label for="vst-ignore"><?php esc_html_e( 'Ignore these forms', 'visitor-signal-tracker' ); ?></label></th><td>
						<input id="vst-ignore" type="text" class="large-text code" name="<?php echo esc_attr( $o ); ?>[ignore_forms]" value="<?php echo esc_attr( $s['ignore_forms'] ); ?>">
						<p class="description"><?php esc_html_e( 'CSS selectors for forms that are not leads (search, login, cart…). WooCommerce checkout is tracked separately on the server.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
				</table>
			</div>

			<div class="vst-panel">
				<h2><?php esc_html_e( 'CRM webhook', 'visitor-signal-tracker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="vst-wh"><?php esc_html_e( 'Webhook URL', 'visitor-signal-tracker' ); ?></label></th><td>
						<input id="vst-wh" type="url" class="large-text" name="<?php echo esc_attr( $o ); ?>[webhook_url]" value="<?php echo esc_attr( $s['webhook_url'] ); ?>" placeholder="https://your-crm.example.com/webhooks/leads">
						<p class="description"><?php esc_html_e( 'Receives a JSON POST. Only HUMAN visitors are sent — Bots, VPN mismatches and Incognito traffic are filtered out.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><label for="vst-secret"><?php esc_html_e( 'Signing secret', 'visitor-signal-tracker' ); ?></label></th><td>
						<input id="vst-secret" type="text" class="regular-text" name="<?php echo esc_attr( $o ); ?>[webhook_secret]" value="<?php echo esc_attr( $s['webhook_secret'] ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optional. Adds header X-VST-Signature: sha256=HMAC(body, secret) so your CRM can verify the request.', 'visitor-signal-tracker' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Send when', 'visitor-signal-tracker' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[webhook_on_form]" value="1" <?php checked( $s['webhook_on_form'] ); ?>> <?php esc_html_e( 'A visitor submits a form', 'visitor-signal-tracker' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[webhook_on_hot]" value="1" <?php checked( $s['webhook_on_hot'] ); ?>> <?php esc_html_e( 'A visitor becomes a HOT LEAD', 'visitor-signal-tracker' ); ?></label>
					</td></tr>
				</table>
			</div>

			<div class="vst-panel">
				<h2><?php esc_html_e( 'Privacy & data', 'visitor-signal-tracker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="vst-ret"><?php esc_html_e( 'Delete visitor data after', 'visitor-signal-tracker' ); ?></label></th><td>
						<select id="vst-ret" name="<?php echo esc_attr( $o ); ?>[retention_days]">
							<?php foreach ( array( 30, 60, 90, 180, 365, 0 ) as $d ) : ?>
								<option value="<?php echo (int) $d; ?>" <?php selected( (int) $s['retention_days'], $d ); ?>><?php echo $d ? esc_html( sprintf( '%d days of inactivity', $d ) ) : esc_html__( 'Never (not recommended)', 'visitor-signal-tracker' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td></tr>
					<tr><th><?php esc_html_e( 'Tracking rules', 'visitor-signal-tracker' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[exclude_admins]" value="1" <?php checked( $s['exclude_admins'] ); ?>> <?php esc_html_e( 'Do not track logged-in administrators', 'visitor-signal-tracker' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[require_consent]" value="1" <?php checked( $s['require_consent'] ); ?>> <?php esc_html_e( 'Wait for cookie consent', 'visitor-signal-tracker' ); ?></label>
						<p class="description"><?php echo wp_kses_post( __( 'When on, nothing is tracked until your consent banner calls <code>VST.consent()</code> or sets the cookie <code>vst_consent=1</code>.', 'visitor-signal-tracker' ) ); ?></p>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[respect_dnt]" value="1" <?php checked( $s['respect_dnt'] ); ?>> <?php esc_html_e( 'Respect Do Not Track / Global Privacy Control', 'visitor-signal-tracker' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[delete_on_uninstall]" value="1" <?php checked( $s['delete_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all tables and settings when the plugin is uninstalled', 'visitor-signal-tracker' ); ?></label>
					</td></tr>
				</table>
			</div>
			<?php submit_button(); ?>
		</form>

		<div class="vst-panel">
			<h2><?php esc_html_e( 'Webhook log', 'visitor-signal-tracker' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vst-inline">
				<input type="hidden" name="action" value="vst_test_webhook"><?php wp_nonce_field( 'vst_test_webhook' ); ?>
				<?php submit_button( __( 'Send test webhook', 'visitor-signal-tracker' ), 'secondary', 'submit', false, $s['webhook_url'] ? array() : array( 'disabled' => 'disabled' ) ); ?>
			</form>
			<table class="widefat striped vst-log">
				<thead><tr><th><?php esc_html_e( 'Time', 'visitor-signal-tracker' ); ?></th><th><?php esc_html_e( 'Event', 'visitor-signal-tracker' ); ?></th><th><?php esc_html_e( 'Visitor', 'visitor-signal-tracker' ); ?></th><th><?php esc_html_e( 'Result', 'visitor-signal-tracker' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $log ) : ?><tr><td colspan="4" class="vst-muted"><?php esc_html_e( 'Nothing sent yet.', 'visitor-signal-tracker' ); ?></td></tr><?php endif; ?>
				<?php foreach ( $log as $l ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'd M Y H:i:s', (int) $l['t'] ) ); ?></td>
						<td><?php echo esc_html( $l['e'] ); ?></td>
						<td><code><?php echo esc_html( substr( (string) $l['v'], 0, 8 ) ); ?></code></td>
						<td class="<?php echo $l['ok'] ? 'vst-ok' : 'vst-err'; ?>"><?php echo esc_html( $l['m'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<div class="vst-panel vst-danger">
			<h2><?php esc_html_e( 'Danger zone', 'visitor-signal-tracker' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete ALL visitor and session data? This cannot be undone.', 'visitor-signal-tracker' ) ); ?>');">
				<input type="hidden" name="action" value="vst_purge"><?php wp_nonce_field( 'vst_purge' ); ?>
				<?php submit_button( __( 'Delete all tracked data', 'visitor-signal-tracker' ), 'delete', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	private static function back( $tab, $msg ) {
		wp_safe_redirect( self::url( $tab, array( 'vst_msg' => rawurlencode( $msg ) ) ) );
		exit;
	}

	public static function handle_test_webhook() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'visitor-signal-tracker' ) );
		}
		check_admin_referer( 'vst_test_webhook' );
		if ( '' === VST_Settings::get( 'webhook_url' ) ) {
			self::back( 'settings', 'Error: set and save a webhook URL first.' );
		}
		$r = VST_Webhook::test();
		self::back( 'settings', true === $r ? 'Test webhook delivered.' : 'Error: test webhook failed — ' . $r );
	}

	public static function handle_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'visitor-signal-tracker' ) );
		}
		check_admin_referer( 'vst_purge' );
		VST_Installer::drop_data( false );
		self::back( 'settings', 'All tracked visitor data was deleted.' );
	}

	/** Stream filtered visitors as CSV. */
	public static function export_csv() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'visitor-signal-tracker' ) );
		}
		check_admin_referer( 'vst_export' );
		$f                  = self::filters( $_GET );
		$vt                 = VST_Installer::visitors_table();
		list( $w, $params ) = self::where( $f );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="visitor-signals-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Excel-friendly UTF-8 BOM.
		$cols = array(
			'visitor_id'        => 'Visitor ID',
			'quality'           => 'Traffic Quality',
			'quality_reasons'   => 'Quality Reasons',
			'is_hot'            => 'Hot Lead',
			'hot_reason'        => 'Hot Lead Reason',
			'form_status'       => 'Form Status',
			'form_submitted_at' => 'Form Submitted At (UTC)',
			'lead_fields'       => 'Last Form Fields',
			'ip'                => 'IP',
			'city'              => 'City',
			'region'            => 'Region',
			'country'           => 'Country',
			'isp'               => 'ISP',
			'asn'               => 'ASN',
			'connection_type'   => 'Connection',
			'geo_timezone'      => 'IP Timezone',
			'browser_timezone'  => 'Browser Timezone',
			'languages'         => 'Languages',
			'device_type'       => 'Device',
			'os'                => 'OS',
			'os_version'        => 'OS Version',
			'browser'           => 'Browser',
			'browser_version'   => 'Browser Version',
			'screen'            => 'Screen',
			'total_sessions'    => 'Sessions',
			'total_pageviews'   => 'Page Views',
			'first_seen'        => 'First Seen (UTC)',
			'last_seen'         => 'Last Seen (UTC)',
		);
		fputcsv( $out, array_values( $cols ) );

		$offset = 0;
		do {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM $vt WHERE $w ORDER BY last_seen DESC LIMIT %d OFFSET %d", array_merge( $params, array( 1000, $offset ) ) ),
				ARRAY_A
			);
			// phpcs:enable
			foreach ( (array) $rows as $r ) {
				$reasons = json_decode( (string) $r['quality_reasons'], true );
				$lead    = json_decode( (string) $r['lead_data'], true );
				$last    = ( is_array( $lead ) && ! empty( $lead['submissions'] ) ) ? end( $lead['submissions'] ) : null;
				$pairs   = array();
				foreach ( (array) ( $last['fields'] ?? array() ) as $k => $v ) {
					$pairs[] = $k . ': ' . $v;
				}
				$r['quality_reasons'] = is_array( $reasons ) ? implode( '; ', $reasons ) : '';
				$r['is_hot']          = (int) $r['is_hot'] ? 'Yes' : 'No';
				$r['lead_fields']     = implode( ' | ', $pairs );
				$line                 = array();
				foreach ( array_keys( $cols ) as $c ) {
					$line[] = self::csv_safe( isset( $r[ $c ] ) ? (string) $r[ $c ] : '' );
				}
				fputcsv( $out, $line );
			}
			$offset += 1000;
		} while ( is_array( $rows ) && count( $rows ) === 1000 );
		fclose( $out );
		exit;
	}

	/** Prevent spreadsheet formula injection. */
	private static function csv_safe( $v ) {
		return ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $v : $v;
	}
}
