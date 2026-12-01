<?php
/**
 * Plugin Name: Adhesivewale Hide Login
 * Description: Moves the WordPress login page to a secret address. /wp-login.php and /wp-admin show "Page not found" to visitors who are not logged in.
 * Version:     1.2.0
 * Author:      Adhesivewale
 * License:     GPL-2.0-or-later
 * Requires PHP: 7.4
 *
 * LOCKED OUT? Open your hosting File Manager and rename the folder
 * wp-content/plugins/adhesivewale-hide-login  (e.g. add "-off").
 * Or add this line to wp-config.php:  define( 'AW_HIDE_LOGIN_OFF', true );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_Hide_Login {

	const OPT     = 'aw_hide_login_slug';
	const XMLRPC  = 'aw_hide_login_xmlrpc';
	const REDIR   = 'aw_hide_login_redirect';
	const DEFAULT = 'aw-office';

	private static $is_login_request = false;
	private static $is_blocked       = false;

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );

		if ( defined( 'AW_HIDE_LOGIN_OFF' ) && AW_HIDE_LOGIN_OFF ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		add_action( 'plugins_loaded', array( __CLASS__, 'detect' ), 1 );
		add_action( 'wp_loaded', array( __CLASS__, 'route' ), 1 );

		// WordPress normally redirects /login, /admin and /dashboard to the login page,
		// which would reveal the secret address. Turn those shortcuts off.
		add_action( 'init', function () {
			remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		} );

		foreach ( array( 'site_url', 'network_site_url', 'wp_redirect' ) as $f ) {
			add_filter( $f, array( __CLASS__, 'filter_url' ), 10, 1 );
		}
		add_filter( 'site_option_welcome_email', array( __CLASS__, 'filter_text' ) );

		if ( get_option( self::XMLRPC, '1' ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'xmlrpc_methods', function ( $m ) {
				unset( $m['pingback.ping'], $m['pingback.extensions.getPingbacks'] );
				return $m;
			} );
		}
	}

	/* ------------------------------------------------------------------ */

	public static function slug() {
		$s = sanitize_title( (string) get_option( self::OPT, self::DEFAULT ) );
		return '' !== $s ? $s : self::DEFAULT;
	}

	/** The secret login address. */
	public static function login_url( $scheme = null ) {
		if ( get_option( 'permalink_structure' ) ) {
			return user_trailingslashit( home_url( '/', $scheme ) . self::slug() );
		}
		return home_url( '/', $scheme ) . '?' . self::slug();
	}

	public static function activate() {
		if ( false === get_option( self::OPT, false ) ) {
			add_option( self::OPT, self::DEFAULT );
		}
		set_transient( 'aw_hide_login_activated', 1, 300 );
	}

	/* ------------------------------------------------------------------ */
	/* Request routing                                                     */
	/* ------------------------------------------------------------------ */

	private static function request_path() {
		$path = (string) wp_parse_url( rawurldecode( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
		return untrailingslashit( $path );
	}

	private static function home_path() {
		return untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}

	public static function detect() {
		global $pagenow;
		$path = self::request_path();
		$home = self::home_path();
		$slug = self::slug();

		$is_slug = ( $path === $home . '/' . $slug ) || ( ! get_option( 'permalink_structure' ) && isset( $_GET[ $slug ] ) && empty( $_GET[ $slug ] ) );

		if ( $is_slug ) {
			self::$is_login_request = true;
			$pagenow                = 'wp-login.php';
			return;
		}

		$lower = strtolower( $path );
		if ( false !== strpos( $lower, 'wp-login.php' ) || false !== strpos( $lower, 'wp-register.php' ) || false !== strpos( $lower, 'wp-signup.php' ) ) {
			self::$is_blocked = true;
			$pagenow          = 'index.php';
		}
	}

	public static function route() {
		global $pagenow;

		// 1. Secret address: show the real login page.
		if ( self::$is_login_request ) {
			self::load_login();
		}

		// 2. Direct /wp-login.php: allow only harmless actions.
		if ( self::$is_blocked ) {
			$action  = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
			$allowed = self::is_social_login() // Google / Facebook login (Nextend Social Login) must reach wp-login.php.
				|| ( in_array( $action, array( 'postpass', 'logout', 'confirmaction' ), true ) && false === strpos( self::request_path(), 'wp-register' ) );
			if ( $allowed ) {
				$pagenow = 'wp-login.php';
				// This request is already running wp-login.php: just let it continue.
				if ( 'wp-login.php' === basename( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) ) {
					return;
				}
				self::load_login();
			}
			self::not_found();
		}

		// 3. /wp-admin for visitors who are not logged in.
		if ( is_admin() && ! is_user_logged_in() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
			$file = basename( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) );
			if ( ! in_array( $file, array( 'admin-post.php', 'admin-ajax.php' ), true ) ) {
				self::not_found();
			}
		}
	}

	/** Social login flows (Nextend Social Login) use wp-login.php?loginSocial=google|facebook|... */
	private static function is_social_login() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the social-login plugin validates its own OAuth state.
		return isset( $_GET['loginSocial'] ) && preg_match( '/^[a-z0-9_-]{2,30}$/i', (string) wp_unslash( $_GET['loginSocial'] ) );
	}

	private static function load_login() {
		global $error, $interim_login, $action, $user_login, $user, $redirect_to;
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		require_once ABSPATH . 'wp-login.php';
		exit;
	}

	/** Where blocked visitors are sent: '' = homepage, '404' = Page not found, or a page/URL on this site. */
	private static function not_found() {
		nocache_headers();
		$to = trim( (string) get_option( self::REDIR, '' ) );
		if ( '404' === $to ) {
			$url = home_url( '/404-not-found/' );
		} elseif ( '' === $to ) {
			$url = home_url( '/' );
		} elseif ( 0 === strpos( $to, 'http' ) ) {
			$url = $to;
		} else {
			$url = home_url( '/' . ltrim( $to, '/' ) );
		}
		// Only addresses on this website are allowed; anything else goes to the homepage.
		wp_safe_redirect( wp_validate_redirect( $url, home_url( '/' ) ), 302 );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* URL rewriting: every link to wp-login.php points to the secret URL  */
	/* ------------------------------------------------------------------ */

	public static function filter_url( $url ) {
		if ( ! is_string( $url ) || false === strpos( $url, 'wp-login.php' ) ) {
			return $url;
		}
		if ( false !== strpos( $url, 'loginSocial=' ) ) {
			return $url; // Keep the redirect URI that is registered in the Google / Facebook app.
		}
		// Only rewrite links that really point to THIS site's wp-login.php
		// (not e.g. a Google sign-in URL that carries wp-login.php inside its redirect_uri).
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( 'wp-login.php' !== basename( $path ) ) {
			return $url;
		}
		if ( $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return $url;
		}
		// Leave links that come from WordPress' multisite activation page alone.
		if ( isset( $_SERVER['HTTP_REFERER'] ) && false !== strpos( (string) $_SERVER['HTTP_REFERER'], 'wp-activate.php' ) ) {
			return $url;
		}
		$parts  = explode( '?', $url, 2 );
		$scheme = 0 === strpos( $url, 'https' ) ? 'https' : null;
		$new    = self::login_url( $scheme );
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			$new .= ( false === strpos( $new, '?' ) ? '?' : '&' ) . $parts[1];
		}
		return $new;
	}

	public static function filter_text( $text ) {
		return str_replace( 'wp-login.php', trailingslashit( self::slug() ), (string) $text );
	}

	/* ------------------------------------------------------------------ */
	/* Settings (Settings -> General)                                      */
	/* ------------------------------------------------------------------ */

	public static function settings() {
		register_setting( 'general', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize_slug' ) ) );
		register_setting( 'general', self::XMLRPC, array( 'sanitize_callback' => function ( $v ) {
			return $v ? '1' : '0';
		} ) );
		add_settings_section( 'aw_hide_login', 'Secret login address (Adhesivewale Hide Login)', function () {
			echo '<p>Visitors who open <code>/wp-admin</code> or <code>/wp-login.php</code> are sent to the homepage (or the page you choose below). <strong>Bookmark your new login address and keep it safe.</strong></p>';
		}, 'general' );
		add_settings_field( self::OPT, 'Login address', function () {
			$base = get_option( 'permalink_structure' ) ? home_url( '/' ) : home_url( '/' ) . '?';
			printf(
				'<code>%s</code><input type="text" name="%s" value="%s" class="regular-text" style="max-width:220px"> <p class="description">Current login page: <a href="%s">%s</a></p>',
				esc_html( $base ),
				esc_attr( self::OPT ),
				esc_attr( self::slug() ),
				esc_url( self::login_url() ),
				esc_html( self::login_url() )
			);
		}, 'general', 'aw_hide_login' );
		register_setting( 'general', self::REDIR, array( 'sanitize_callback' => function ( $v ) {
			$v = trim( (string) $v );
			if ( '' === $v || '404' === $v ) {
				return $v;
			}
			return 0 === strpos( $v, 'http' ) ? esc_url_raw( $v ) : sanitize_text_field( '/' . ltrim( $v, '/' ) );
		} ) );
		add_settings_field( self::REDIR, 'Show blocked visitors', function () {
			$cur  = (string) get_option( self::REDIR, '' );
			$mode = '' === $cur ? 'home' : ( '404' === $cur ? '404' : 'page' );
			?>
			<fieldset>
				<label><input type="radio" name="aw_hl_mode" value="home" <?php checked( $mode, 'home' ); ?>> Homepage <span class="description">(recommended — looks like nothing happened)</span></label><br>
				<label><input type="radio" name="aw_hl_mode" value="404" <?php checked( $mode, '404' ); ?>> "Page not found"</label><br>
				<label><input type="radio" name="aw_hl_mode" value="page" <?php checked( $mode, 'page' ); ?>> This page:</label>
				<input type="text" id="aw_hl_page" class="regular-text" style="max-width:260px" placeholder="/shop/" value="<?php echo esc_attr( 'page' === $mode ? $cur : '' ); ?>">
				<input type="hidden" name="<?php echo esc_attr( self::REDIR ); ?>" id="aw_hl_value" value="<?php echo esc_attr( $cur ); ?>">
				<p class="description">Who sees this: anyone who opens /wp-admin, /wp-login.php, /admin or /login without being logged in.</p>
			</fieldset>
			<script>
			(function () {
				var val = document.getElementById('aw_hl_value'), page = document.getElementById('aw_hl_page');
				function upd() {
					var m = document.querySelector('input[name="aw_hl_mode"]:checked').value;
					val.value = m === 'home' ? '' : (m === '404' ? '404' : page.value);
				}
				document.querySelectorAll('input[name="aw_hl_mode"]').forEach(function (r) { r.addEventListener('change', upd); });
				page.addEventListener('input', function () { document.querySelector('input[name="aw_hl_mode"][value="page"]').checked = true; upd(); });
			})();
			</script>
			<?php
		}, 'general', 'aw_hide_login' );
		add_settings_field( self::XMLRPC, 'XML-RPC', function () {
			printf(
				'<label><input type="checkbox" name="%s" value="1" %s> Block password guessing through xmlrpc.php (recommended)</label>',
				esc_attr( self::XMLRPC ),
				checked( get_option( self::XMLRPC, '1' ), '1', false )
			);
		}, 'general', 'aw_hide_login' );
	}

	public static function sanitize_slug( $value ) {
		$slug     = sanitize_title( (string) $value );
		$reserved = array( 'wp-admin', 'admin', 'login', 'wp-login', 'wp-login-php', 'dashboard', 'wp-content', 'wp-includes', 'wp-json', 'my-account', 'cart', 'checkout', 'shop', '404-not-found' );
		if ( '' === $slug || in_array( $slug, $reserved, true ) || get_page_by_path( $slug ) ) {
			if ( function_exists( 'add_settings_error' ) ) add_settings_error( self::OPT, 'aw_hide_login', 'That login address cannot be used (empty, reserved, or a page already uses it). Kept the old one.' );
			return self::slug();
		}
		return $slug;
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php#' . self::OPT ) ) . '">Settings</a>' );
		return $links;
	}

	public static function notice() {
		$show = get_transient( 'aw_hide_login_activated' );
		$scr  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $show && ! ( $scr && 'options-general' === $scr->id ) ) {
			return;
		}
		delete_transient( 'aw_hide_login_activated' );
		printf(
			'<div class="notice notice-warning"><p><strong>Your login page is now:</strong> <a href="%1$s">%1$s</a> &nbsp;— bookmark it! <code>/wp-admin</code> and <code>/wp-login.php</code> no longer work for logged-out visitors. Change it under <a href="%2$s">Settings → General</a>.</p></div>',
			esc_url( self::login_url() ),
			esc_url( admin_url( 'options-general.php' ) )
		);
	}
}

AW_Hide_Login::init();
