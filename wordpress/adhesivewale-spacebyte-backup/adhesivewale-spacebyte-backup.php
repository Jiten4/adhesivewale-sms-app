<?php
/**
 * Plugin Name: Adhesivewale SpaceByte Backup
 * Description: Automatically copies UpdraftPlus backup files to your SpaceByte Cloud Storage account using the SpaceByte API.
 * Version:     1.1.0
 * Author:      Adhesivewale
 * License:     GPL-2.0-or-later
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_SpaceByte_Backup {

	const OPT   = 'aw_sb_settings';
	const DONE  = 'aw_sb_uploaded';   // filename => array( size, remote_id, time )
	const LOG   = 'aw_sb_log';
	const CRON  = 'aw_sb_sync';
	const LOCK  = 'aw_sb_lock';

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate' ) );
		add_action( self::CRON, array( __CLASS__, 'sync' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_aw_sb_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_aw_sb_now', array( __CLASS__, 'handle_now' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $l ) {
			array_unshift( $l, '<a href="' . esc_url( admin_url( 'options-general.php?page=aw-spacebyte' ) ) . '">Settings</a>' );
			return $l;
		} );
		// Start shortly after UpdraftPlus finishes a backup, instead of waiting for the hourly check.
		add_action( 'updraftplus_backup_complete', array( __CLASS__, 'schedule_soon' ) );
		add_action( 'updraft_backup_complete', array( __CLASS__, 'schedule_soon' ) );
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 600, 'hourly', self::CRON );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	public static function schedule_soon() {
		wp_schedule_single_event( time() + 900, self::CRON );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'api'       => 'https://spacebyte.in/api/v1',
			'token'     => '',
			'folder'    => 'Adhesivewale Website Backups',
			'folder_id' => '',
			'keep_days' => 0,   // 0 = never delete old backups from SpaceByte
			'dir'       => '',  // empty = auto (UpdraftPlus folder)
			'max_mb'    => 95,  // SpaceByte is behind Cloudflare, which rejects uploads over 100 MB
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	private static function save( $changes ) {
		update_option( self::OPT, array_merge( self::settings(), $changes ) );
	}

	/** Folder where UpdraftPlus keeps its backup files. */
	public static function backup_dir() {
		$s = self::settings();
		if ( '' !== trim( $s['dir'] ) ) {
			return untrailingslashit( $s['dir'] );
		}
		$rel = get_option( 'updraft_dir', '' );
		if ( class_exists( 'UpdraftPlus_Options' ) && method_exists( 'UpdraftPlus_Options', 'get_updraft_option' ) ) {
			$rel = UpdraftPlus_Options::get_updraft_option( 'updraft_dir', $rel );
		}
		$rel = trim( (string) $rel );
		if ( '' === $rel ) {
			return WP_CONTENT_DIR . '/updraft';
		}
		if ( '/' === $rel[0] || preg_match( '#^[A-Za-z]:[\\\\/]#', $rel ) ) {
			return untrailingslashit( $rel );
		}
		return WP_CONTENT_DIR . '/' . trim( $rel, '/' );
	}

	/* ------------------------------------------------------------------ */
	/* SpaceByte API                                                       */
	/* ------------------------------------------------------------------ */

	/** JSON request. @return array|WP_Error decoded body */
	private static function api( $method, $path, $body = null ) {
		$s = self::settings();
		if ( '' === $s['token'] ) {
			return new WP_Error( 'aw_sb', 'Access token is not set.' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array(
				'Authorization' => 'Bearer ' . $s['token'],
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( rtrim( $s['api'], '/' ) . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return self::decode( wp_remote_retrieve_response_code( $res ), wp_remote_retrieve_body( $res ) );
	}

	private static function decode( $code, $raw ) {
		$json = json_decode( (string) $raw, true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $json ) && isset( $json['message'] ) ? $json['message'] : substr( wp_strip_all_tags( (string) $raw ), 0, 200 );
			if ( 401 === (int) $code ) {
				$msg = 'Access token is wrong or expired (401). ' . $msg;
			}
			return new WP_Error( 'aw_sb', 'HTTP ' . $code . ': ' . $msg );
		}
		return is_array( $json ) ? $json : array();
	}

	/** Find an id in the different response shapes the API may use. */
	private static function find_id( $json, $keys = array( 'fileEntry', 'folder', 'entry', 'data' ) ) {
		foreach ( $keys as $k ) {
			if ( isset( $json[ $k ]['id'] ) ) {
				return (string) $json[ $k ]['id'];
			}
		}
		return isset( $json['id'] ) ? (string) $json['id'] : '';
	}

	/** Make sure the backup folder exists on SpaceByte. @return string|WP_Error folder id */
	private static function folder_id() {
		$s = self::settings();
		if ( '' !== $s['folder_id'] ) {
			return $s['folder_id'];
		}
		if ( '' === trim( $s['folder'] ) ) {
			return ''; // upload to the root
		}
		// Already there? (look in the root)
		$list = self::api( 'GET', '/drive/file-entries?' . http_build_query( array( 'type' => 'folder', 'query' => $s['folder'], 'perPage' => 50 ) ) );
		if ( ! is_wp_error( $list ) ) {
			$items = isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : array();
			foreach ( $items as $it ) {
				if ( isset( $it['name'], $it['id'] ) && $it['name'] === $s['folder'] && ( ! isset( $it['type'] ) || 'folder' === $it['type'] ) ) {
					self::save( array( 'folder_id' => (string) $it['id'] ) );
					return (string) $it['id'];
				}
			}
		}
		$made = self::api( 'POST', '/folders', array( 'name' => $s['folder'], 'parentId' => null ) );
		if ( is_wp_error( $made ) ) {
			return new WP_Error( 'aw_sb', 'Could not create folder "' . $s['folder'] . '": ' . $made->get_error_message() );
		}
		$id = self::find_id( $made );
		if ( '' === $id ) {
			return new WP_Error( 'aw_sb', 'Folder created but no id in response: ' . substr( wp_json_encode( $made ), 0, 200 ) );
		}
		self::save( array( 'folder_id' => $id ) );
		return $id;
	}

	/** Upload one file (streamed from disk). @return string|WP_Error remote id */
	private static function upload( $path, $parent_id ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return new WP_Error( 'aw_sb', 'PHP cURL is not available on this server.' );
		}
		$s  = self::settings();
		$ch = curl_init( rtrim( $s['api'], '/' ) . '/uploads' );
		$fields = array( 'file' => new CURLFile( $path, 'application/octet-stream', basename( $path ) ) );
		if ( '' !== (string) $parent_id ) {
			$fields['parentId'] = (string) $parent_id;
		}
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $fields,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 30,
				CURLOPT_TIMEOUT        => 0, // big files take time
				CURLOPT_HTTPHEADER     => array( 'Authorization: Bearer ' . $s['token'], 'Accept: application/json' ),
			)
		);
		$raw  = curl_exec( $ch );
		$err  = curl_error( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		if ( false === $raw || '' !== $err ) {
			return new WP_Error( 'aw_sb', 'Network error: ' . $err );
		}
		$json = self::decode( $code, $raw );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$id = self::find_id( $json );
		return '' !== $id ? $id : 'unknown';
	}

	private static function trash( $ids ) {
		return self::api( 'DELETE', '/file-entries', array( 'entryIds' => array_values( array_map( 'intval', $ids ) ), 'deleteForever' => false ) );
	}

	/* ------------------------------------------------------------------ */
	/* Sync                                                                */
	/* ------------------------------------------------------------------ */

	public static function log( $file, $ok, $msg ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 't' => time(), 'f' => $file, 'ok' => $ok ? 1 : 0, 'm' => $msg ) );
		update_option( self::LOG, array_slice( $log, 0, 60 ), false );
	}

	public static function max_bytes() {
		$mb = (int) self::settings()['max_mb'];
		return (int) apply_filters( 'aw_sb_max_upload_mb', $mb > 0 ? $mb : 95 ) * MB_IN_BYTES;
	}

	/** Remember a file that is too big so it is not retried every hour. */
	private static function skip( $f, $size ) {
		$done                   = get_option( self::DONE, array() );
		$done[ basename( $f ) ] = array( 'size' => $size, 'id' => '', 'time' => time(), 'skipped' => 'too_large' );
		update_option( self::DONE, $done, false );
		self::log(
			basename( $f ),
			false,
			sprintf(
				'Skipped: %s is larger than SpaceByte allows per upload (%d MB). Fix: UpdraftPlus → Settings → Expert settings → "Split archives every" = %d MB, then run a new backup.',
				size_format( $size ),
				(int) ( self::max_bytes() / MB_IN_BYTES ),
				max( 10, (int) ( self::max_bytes() / MB_IN_BYTES ) - 5 )
			)
		);
	}

	public static function skipped_count() {
		$n = 0;
		foreach ( (array) get_option( self::DONE, array() ) as $d ) {
			if ( ! empty( $d['skipped'] ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Backup files waiting to be uploaded, oldest first. */
	public static function pending_files() {
		$dir  = self::backup_dir();
		$done = get_option( self::DONE, array() );
		$out  = array();
		foreach ( (array) glob( $dir . '/backup_*' ) as $f ) {
			if ( ! is_file( $f ) || ! preg_match( '/\.(zip|gz|crypt|sql)$/i', $f ) ) {
				continue;
			}
			$name = basename( $f );
			$size = filesize( $f );
			if ( isset( $done[ $name ] ) && (int) $done[ $name ]['size'] === (int) $size ) {
				continue;
			}
			// Skip files UpdraftPlus may still be writing.
			if ( filemtime( $f ) > time() - 600 ) {
				continue;
			}
			$out[ $f ] = filemtime( $f );
		}
		asort( $out );
		return array_keys( $out );
	}

	public static function sync() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 2 * HOUR_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		ignore_user_abort( true );
		$start = time();

		try {
			$files = self::pending_files();
			if ( $files ) {
				$folder = self::folder_id();
				if ( is_wp_error( $folder ) ) {
					self::log( '-', false, $folder->get_error_message() );
					return;
				}
				foreach ( $files as $f ) {
					if ( time() - $start > 50 * MINUTE_IN_SECONDS ) {
						break; // continue next hour
					}
					$size = filesize( $f );
					if ( $size > self::max_bytes() ) {
						self::skip( $f, $size );
						continue; // don't let one big file block the others
					}
					$r = self::upload( $f, $folder );
					if ( is_wp_error( $r ) ) {
						if ( false !== strpos( $r->get_error_message(), 'HTTP 413' ) ) {
							self::skip( $f, $size );
							continue;
						}
						self::log( basename( $f ), false, $r->get_error_message() );
						break; // network/server problem: try again next run
					}
					$done                    = get_option( self::DONE, array() );
					$done[ basename( $f ) ]  = array( 'size' => filesize( $f ), 'id' => $r, 'time' => time() );
					update_option( self::DONE, $done, false );
					self::log( basename( $f ), true, size_format( filesize( $f ) ) . ' uploaded' );
				}
			}
			self::cleanup();
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/** Move backups older than N days to SpaceByte trash. */
	private static function cleanup() {
		$s    = self::settings();
		$days = (int) $s['keep_days'];
		if ( $days <= 0 ) {
			return;
		}
		$done = get_option( self::DONE, array() );
		$old  = array();
		foreach ( $done as $name => $d ) {
			if ( ! empty( $d['id'] ) && 'unknown' !== $d['id'] && empty( $d['trashed'] ) && $d['time'] < time() - $days * DAY_IN_SECONDS ) {
				$old[ $name ] = $d['id'];
			}
		}
		if ( ! $old ) {
			return;
		}
		$r = self::trash( $old );
		if ( is_wp_error( $r ) ) {
			self::log( '(cleanup)', false, $r->get_error_message() );
			return;
		}
		foreach ( array_keys( $old ) as $name ) {
			$done[ $name ]['trashed'] = 1;
		}
		update_option( self::DONE, $done, false );
		self::log( '(cleanup)', true, count( $old ) . ' old backup file(s) moved to SpaceByte trash' );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_options_page( 'SpaceByte Backup', 'SpaceByte Backup', 'manage_options', 'aw-spacebyte', array( __CLASS__, 'page' ) );
	}

	public static function register() {
		register_setting( 'aw_sb', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$cur = self::settings();
		$out = array(
			'api'       => esc_url_raw( trim( $in['api'] ?? $cur['api'] ) ),
			'token'     => '' !== trim( $in['token'] ?? '' ) ? trim( sanitize_text_field( $in['token'] ) ) : $cur['token'], // blank = keep
			'folder'    => sanitize_text_field( $in['folder'] ?? $cur['folder'] ),
			'folder_id' => $cur['folder_id'],
			'keep_days' => max( 0, (int) ( $in['keep_days'] ?? 0 ) ),
			'dir'       => sanitize_text_field( $in['dir'] ?? '' ),
			'max_mb'    => max( 5, min( 5000, absint( $in['max_mb'] ?? 95 ) ) ),
		);
		if ( $out['folder'] !== $cur['folder'] || $out['api'] !== $cur['api'] || $out['token'] !== $cur['token'] ) {
			$out['folder_id'] = ''; // look the folder up again
		}
		return $out;
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( 'aw_msg', rawurlencode( $msg ), admin_url( 'options-general.php?page=aw-spacebyte' ) ) );
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sb_test' );
		$folder = self::folder_id();
		if ( is_wp_error( $folder ) ) {
			self::back( 'Error: ' . $folder->get_error_message() );
		}
		$tmp = wp_tempnam( 'aw-spacebyte-test' );
		file_put_contents( $tmp, 'SpaceByte connection test from ' . home_url() . ' at ' . current_time( 'mysql' ) );
		$named = dirname( $tmp ) . '/spacebyte-connection-test.txt';
		@rename( $tmp, $named ); // phpcs:ignore
		$path = file_exists( $named ) ? $named : $tmp;
		$r    = self::upload( $path, $folder );
		@unlink( $path ); // phpcs:ignore
		if ( is_wp_error( $r ) ) {
			self::log( 'connection test', false, $r->get_error_message() );
			self::back( 'Error: ' . $r->get_error_message() );
		}
		self::log( 'connection test', true, 'test file uploaded' );
		self::back( 'Connected! A file "spacebyte-connection-test.txt" was uploaded to your SpaceByte folder "' . self::settings()['folder'] . '". You can delete it there.' );
	}

	public static function handle_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sb_now' );
		delete_transient( self::LOCK );
		wp_schedule_single_event( time() - 1, self::CRON );
		spawn_cron();
		self::back( 'Upload started in the background. Big backups can take a while — refresh this page in a few minutes to see the log.' );
	}

	public static function page() {
		$s       = self::settings();
		$o       = self::OPT;
		$msg     = isset( $_GET['aw_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aw_msg'] ) ) : '';
		$dir     = self::backup_dir();
		$pending = is_dir( $dir ) ? self::pending_files() : array();
		$log     = (array) get_option( self::LOG, array() );
		$next    = wp_next_scheduled( self::CRON );
		$post    = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<div class="wrap">
			<h1>SpaceByte Backup</h1>
			<?php if ( $msg ) : ?><div class="notice notice-<?php echo 0 === strpos( $msg, 'Error' ) ? 'error' : 'success'; ?>"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<?php if ( ! class_exists( 'UpdraftPlus' ) ) : ?><div class="notice notice-warning"><p>UpdraftPlus is not active. This plugin copies the backup files UpdraftPlus makes.</p></div><?php endif; ?>

			<p>
				Backup folder on this server: <code><?php echo esc_html( $dir ); ?></code> <?php echo is_dir( $dir ) ? '' : '<strong style="color:#b32d2e">(not found)</strong>'; ?><br>
				Waiting to upload: <strong><?php echo count( $pending ); ?></strong> file(s).
				<?php $skipped = self::skipped_count(); if ( $skipped ) : ?>
					<strong style="color:#b32d2e"><?php echo (int) $skipped; ?> file(s) too large</strong> — set UpdraftPlus → Settings → Expert settings → "Split archives every" to <?php echo (int) max( 10, self::max_bytes() / MB_IN_BYTES - 5 ); ?> MB.
				<?php endif; ?>
				Next automatic check: <strong><?php echo $next ? esc_html( human_time_diff( $next ) . ( $next > time() ? ' from now' : ' ago' ) ) : 'not scheduled'; ?></strong>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'aw_sb' ); ?>
				<table class="form-table">
					<tr><th>Access token</th><td>
						<input type="password" class="regular-text" name="<?php echo esc_attr( $o ); ?>[token]" value="" autocomplete="new-password" placeholder="<?php echo $s['token'] ? 'Saved — leave blank to keep' : 'Paste token from SpaceByte account settings'; ?>">
						<p class="description">SpaceByte → Account settings → API section → create/copy the access token.</p>
					</td></tr>
					<tr><th>SpaceByte folder</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[folder]" value="<?php echo esc_attr( $s['folder'] ); ?>"> <span class="description">Created automatically. <?php echo $s['folder_id'] ? 'Folder id: ' . esc_html( $s['folder_id'] ) : ''; ?></span></td></tr>
					<tr><th>Delete old backups from SpaceByte after</th><td><input type="number" min="0" style="width:80px" name="<?php echo esc_attr( $o ); ?>[keep_days]" value="<?php echo (int) $s['keep_days']; ?>"> days <span class="description">0 = keep forever. Old files go to the SpaceByte trash (not deleted permanently).</span></td></tr>
					<tr><th>Max file size per upload</th><td><input type="number" min="5" max="5000" style="width:90px" name="<?php echo esc_attr( $o ); ?>[max_mb]" value="<?php echo (int) $s['max_mb']; ?>"> MB <span class="description">SpaceByte (via Cloudflare) rejects files over 100 MB. Bigger files are skipped instead of blocking the others.</span></td></tr>
					<tr><th>API address</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[api]" value="<?php echo esc_attr( $s['api'] ); ?>"></td></tr>
					<tr><th>Backup folder (advanced)</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[dir]" value="<?php echo esc_attr( $s['dir'] ); ?>" placeholder="Auto: UpdraftPlus folder"></td></tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<form method="post" action="<?php echo $post; ?>" style="display:inline-block;margin-right:10px">
				<input type="hidden" name="action" value="aw_sb_test"><?php wp_nonce_field( 'aw_sb_test' ); ?>
				<?php submit_button( 'Test connection', 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo $post; ?>" style="display:inline-block">
				<input type="hidden" name="action" value="aw_sb_now"><?php wp_nonce_field( 'aw_sb_now' ); ?>
				<?php submit_button( 'Upload backups now', 'primary', 'submit', false ); ?>
			</form>

			<h2>Log</h2>
			<table class="widefat striped">
				<thead><tr><th>Time</th><th>File</th><th>Result</th></tr></thead>
				<tbody>
				<?php if ( ! $log ) : ?><tr><td colspan="3">Nothing yet.</td></tr><?php endif; ?>
				<?php foreach ( $log as $l ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'd M Y H:i', $l['t'] ) ); ?></td>
						<td><?php echo esc_html( $l['f'] ); ?></td>
						<td style="color:<?php echo $l['ok'] ? '#008a20' : '#b32d2e'; ?>"><?php echo $l['ok'] ? '✔ ' : '✖ '; ?><?php echo esc_html( $l['m'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}

AW_SpaceByte_Backup::init();
