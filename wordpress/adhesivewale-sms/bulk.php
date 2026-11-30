<?php
/**
 * Bulk / offer SMS: upload customers from Excel (.xlsx) or CSV and send slowly
 * within the limits set on the main Adhesivewale SMS page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_SMS_Bulk {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_aw_sms_bulk_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_aw_sms_bulk_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_aw_sms_bulk_sample', array( __CLASS__, 'handle_sample' ) );
	}

	public static function menu() {
		add_submenu_page( 'aw-sms', 'Bulk SMS', 'Bulk SMS (Excel/CSV)', 'manage_options', 'aw-sms-bulk', array( __CLASS__, 'page' ) );
	}

	/* ------------------------------------------------------------------ */
	/* File reading                                                        */
	/* ------------------------------------------------------------------ */

	/** @return array|WP_Error list of rows (each a list of cell strings) */
	public static function read_file( $path, $filename ) {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'csv' === $ext || 'txt' === $ext ) {
			return self::read_csv( $path );
		}
		if ( 'xlsx' === $ext ) {
			return self::read_xlsx( $path );
		}
		return new WP_Error( 'aw_sms', 'Please upload a .xlsx or .csv file (old .xls files: open in Excel and "Save As" .xlsx or CSV).' );
	}

	public static function read_csv( $path ) {
		$raw = file_get_contents( $path );
		if ( false === $raw ) {
			return new WP_Error( 'aw_sms', 'Could not read the file.' );
		}
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw ); // Excel's UTF-8 BOM
		if ( ! preg_match( '//u', $raw ) ) {
			$raw = mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' );
		}
		$first = strtok( $raw, "\n" );
		$delim = ( substr_count( (string) $first, ';' ) > substr_count( (string) $first, ',' ) ) ? ';' : ',';
		if ( substr_count( (string) $first, "\t" ) > substr_count( (string) $first, $delim ) ) {
			$delim = "\t";
		}
		$rows = array();
		$fh   = fopen( 'php://temp', 'r+' );
		fwrite( $fh, $raw );
		rewind( $fh );
		while ( ( $r = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) !== false ) {
			if ( array( null ) === $r ) {
				continue;
			}
			$rows[] = array_map( 'trim', array_map( 'strval', $r ) );
		}
		fclose( $fh );
		return $rows;
	}

	public static function read_xlsx( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'aw_sms', 'Your server cannot read .xlsx files (PHP zip extension missing). Save the sheet as CSV and upload that.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'aw_sms', 'Could not open the Excel file.' );
		}

		$shared = array();
		$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			$x = simplexml_load_string( $ss );
			if ( $x ) {
				foreach ( $x->si as $si ) {
					$text = '';
					if ( isset( $si->t ) ) {
						$text = (string) $si->t;
					}
					foreach ( $si->r as $run ) { // rich text
						$text .= (string) $run->t;
					}
					$shared[] = $text;
				}
			}
		}

		$sheet = $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		if ( ! $sheet ) {
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$n = $zip->getNameIndex( $i );
				if ( preg_match( '#^xl/worksheets/[^/]+\.xml$#', $n ) ) {
					$sheet = $zip->getFromName( $n );
					break;
				}
			}
		}
		$zip->close();
		if ( ! $sheet ) {
			return new WP_Error( 'aw_sms', 'No sheet found in the Excel file.' );
		}
		$x = simplexml_load_string( $sheet );
		if ( ! $x || ! isset( $x->sheetData ) ) {
			return new WP_Error( 'aw_sms', 'Could not read the Excel sheet.' );
		}

		$rows = array();
		foreach ( $x->sheetData->row as $row ) {
			$cells = array();
			foreach ( $row->c as $c ) {
				$ref = (string) $c['r'];
				$col = self::col_index( preg_replace( '/\d+/', '', $ref ) );
				$t   = (string) $c['t'];
				if ( 's' === $t ) {
					$val = $shared[ (int) $c->v ] ?? '';
				} elseif ( 'inlineStr' === $t ) {
					$val = (string) $c->is->t;
				} else {
					$val = (string) $c->v;
					// Excel stores long phone numbers as 9.87654321E9
					if ( is_numeric( $val ) && stripos( $val, 'e' ) !== false ) {
						$val = sprintf( '%.0f', (float) $val );
					}
				}
				$cells[ $col ] = trim( $val );
			}
			if ( ! $cells ) {
				continue;
			}
			$line = array_fill( 0, max( array_keys( $cells ) ) + 1, '' );
			foreach ( $cells as $i => $v ) {
				$line[ $i ] = $v;
			}
			$rows[] = $line;
		}
		return $rows;
	}

	private static function col_index( $letters ) {
		$n = 0;
		foreach ( str_split( strtoupper( $letters ) ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return max( 0, $n - 1 );
	}

	/**
	 * Turn sheet rows into contacts.
	 * With a header row: a column named phone/mobile/number/contact/whatsapp is the phone;
	 * every column becomes a {placeholder}. Without: column A = phone, column B = name.
	 *
	 * @return array list of array( 'phone' => ..., 'vars' => array( '{name}' => ... ) )
	 */
	public static function contacts( $rows ) {
		if ( ! $rows ) {
			return array();
		}
		$header    = array_map( function ( $h ) {
			return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '_', (string) $h ), '_' ) );
		}, $rows[0] );
		$phone_col = null;
		foreach ( $header as $i => $h ) {
			if ( preg_match( '/^(phone|mobile|number|contact|whatsapp|mobile_no|phone_no|mobile_number|phone_number|cell)/', $h ) ) {
				$phone_col = $i;
				break;
			}
		}
		if ( null !== $phone_col ) {
			array_shift( $rows );
		} else {
			$phone_col = 0;
			$header    = array( 'phone', 'name' );
			// First row is data only if it looks like a phone number.
			if ( ! preg_match( '/\d{7,}/', preg_replace( '/\D/', '', (string) ( $rows[0][0] ?? '' ) ) ) ) {
				array_shift( $rows );
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$vars = array();
			foreach ( $header as $i => $h ) {
				if ( '' !== $h ) {
					$vars[ '{' . $h . '}' ] = (string) ( $r[ $i ] ?? '' );
				}
			}
			if ( ! isset( $vars['{name}'] ) ) {
				$vars['{name}'] = '';
			}
			$out[] = array( 'phone' => (string) ( $r[ $phone_col ] ?? '' ), 'vars' => $vars );
		}
		return $out;
	}

	/** Valid Indian mobile (+91 then 6-9 and 9 more digits) or other international number. */
	public static function valid_phone( $e164 ) {
		if ( strpos( $e164, '+91' ) === 0 ) {
			return (bool) preg_match( '/^\+91[6-9]\d{9}$/', $e164 );
		}
		return (bool) preg_match( '/^\+\d{8,15}$/', $e164 );
	}

	/**
	 * Create a campaign and queue its messages.
	 *
	 * @return array|WP_Error stats
	 */
	public static function create_campaign( $name, $message, $contacts, $start = true ) {
		global $wpdb;
		$s      = AW_SMS::settings();
		$optout = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $s['optout'] ) as $n ) {
			$n = AW_SMS::normalize_phone( $n );
			if ( $n ) {
				$optout[ $n ] = true;
			}
		}

		$seen  = array();
		$queue = array();
		$stats = array( 'queued' => 0, 'invalid' => 0, 'duplicate' => 0, 'optout' => 0 );
		foreach ( $contacts as $c ) {
			$p = AW_SMS::normalize_phone( $c['phone'] );
			if ( ! $p || ! self::valid_phone( $p ) ) {
				$stats['invalid']++;
				continue;
			}
			if ( isset( $seen[ $p ] ) ) {
				$stats['duplicate']++;
				continue;
			}
			$seen[ $p ] = true;
			if ( isset( $optout[ $p ] ) ) {
				$stats['optout']++;
				continue;
			}
			$vars          = $c['vars'];
			$vars['{name}'] = '' !== trim( $vars['{name}'] ) ? trim( $vars['{name}'] ) : 'Customer';
			$text          = trim( preg_replace( '/[ \t]+/', ' ', strtr( $message, $vars ) ) );
			$queue[]       = array( $p, $text );
		}
		if ( ! $queue ) {
			return new WP_Error( 'aw_sms', 'No valid phone numbers found in the file.' );
		}

		$now = current_time( 'mysql' );
		$wpdb->insert(
			AW_SMS::campaign_table(),
			array(
				'name'       => $name,
				'message'    => $message,
				'total'      => count( $queue ),
				'status'     => $start ? 'active' : 'paused',
				'created_at' => $now,
			)
		);
		$cid = (int) $wpdb->insert_id;
		if ( ! $cid ) {
			return new WP_Error( 'aw_sms', 'Could not save the campaign: ' . $wpdb->last_error );
		}

		$t = AW_SMS::table();
		foreach ( array_chunk( $queue, 300 ) as $chunk ) {
			$ph   = array();
			$vals = array();
			foreach ( $chunk as $q ) {
				$ph[]   = "('out', %s, %s, 'queued', %d, %s, %s)";
				$vals[] = $q[0];
				$vals[] = $q[1];
				$vals[] = $cid;
				$vals[] = $now;
				$vals[] = $now;
			}
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $t (direction, phone, text, status, campaign_id, created_at, updated_at) VALUES " . implode( ',', $ph ),
					$vals
				)
			);
		}
		$stats['queued'] = count( $queue );
		$stats['id']     = $cid;
		return $stats;
	}

	/* ------------------------------------------------------------------ */
	/* Admin handlers                                                      */
	/* ------------------------------------------------------------------ */

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( 'aw_msg', rawurlencode( $msg ), admin_url( 'admin.php?page=aw-sms-bulk' ) ) );
		exit;
	}

	public static function handle_upload() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sms_bulk_upload' );

		$message = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		if ( '' === trim( $message ) ) {
			self::back( 'Error: please write the message.' );
		}
		if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
			self::back( 'Error: please choose an Excel or CSV file.' );
		}
		$rows = self::read_file( $_FILES['file']['tmp_name'], sanitize_file_name( $_FILES['file']['name'] ) );
		if ( is_wp_error( $rows ) ) {
			self::back( 'Error: ' . $rows->get_error_message() );
		}
		if ( '' === $name ) {
			$name = 'Offer ' . current_time( 'd M Y H:i' );
		}
		$r = self::create_campaign( $name, $message, self::contacts( $rows ), ! empty( $_POST['start'] ) );
		if ( is_wp_error( $r ) ) {
			self::back( 'Error: ' . $r->get_error_message() );
		}
		$s    = AW_SMS::settings();
		$days = max( 1, (int) ceil( $r['queued'] / max( 1, (int) $s['bulk_daily_limit'] ) ) );
		self::back(
			sprintf(
				'Campaign created: %d SMS queued. Skipped: %d invalid, %d duplicate, %d on do-not-send list. At %d per day this takes about %d day(s).',
				$r['queued'], $r['invalid'], $r['duplicate'], $r['optout'], (int) $s['bulk_daily_limit'], $days
			)
		);
	}

	public static function handle_action() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'aw_sms_bulk_action' );
		$id = (int) ( $_GET['id'] ?? 0 );
		$do = sanitize_key( $_GET['do'] ?? '' );
		$ct = AW_SMS::campaign_table();
		if ( 'pause' === $do ) {
			$wpdb->update( $ct, array( 'status' => 'paused' ), array( 'id' => $id ) );
			self::back( 'Campaign paused.' );
		} elseif ( 'resume' === $do ) {
			$wpdb->update( $ct, array( 'status' => 'active' ), array( 'id' => $id ) );
			self::back( 'Campaign resumed.' );
		} elseif ( 'cancel' === $do ) {
			$wpdb->update( $ct, array( 'status' => 'cancelled' ), array( 'id' => $id ) );
			$wpdb->update( AW_SMS::table(), array( 'status' => 'cancelled', 'updated_at' => current_time( 'mysql' ) ), array( 'campaign_id' => $id, 'status' => 'queued' ) );
			self::back( 'Campaign cancelled. Unsent messages were removed from the queue.' );
		}
		self::back( 'Unknown action.' );
	}

	public static function handle_sample() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="adhesivewale-customers-sample.csv"' );
		echo "\xEF\xBB\xBF";
		echo "phone,name,city\n9876543210,Ramesh,Jaipur\n+91 91234 56789,Suresh,Delhi\n";
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public static function page() {
		global $wpdb;
		$s     = AW_SMS::settings();
		$msg   = isset( $_GET['aw_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aw_msg'] ) ) : '';
		$ct    = AW_SMS::campaign_table();
		$t     = AW_SMS::table();
		$camps = $wpdb->get_results( "SELECT * FROM $ct ORDER BY id DESC LIMIT 30" );
		$prog  = array();
		foreach ( (array) $wpdb->get_results( "SELECT campaign_id, status, COUNT(*) n FROM $t WHERE campaign_id > 0 GROUP BY campaign_id, status" ) as $r ) {
			$prog[ (int) $r->campaign_id ][ $r->status ] = (int) $r->n;
		}
		$post = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<div class="wrap">
			<h1>Bulk SMS from Excel / CSV</h1>
			<?php if ( $msg ) : ?><div class="notice notice-<?php echo 0 === strpos( $msg, 'Error' ) ? 'error' : 'success'; ?>"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>

			<p>
				Current limits: <strong><?php echo (int) $s['bulk_daily_limit']; ?></strong> bulk SMS/day,
				one every ~<strong><?php echo (int) $s['bulk_gap']; ?></strong> seconds,
				between <strong><?php echo (int) $s['bulk_start']; ?>:00–<?php echo (int) $s['bulk_end']; ?>:00</strong>.
				Bulk sent today: <strong><?php echo (int) AW_SMS::sent_today( true ); ?></strong>.
				<?php echo AW_SMS::in_bulk_hours() ? '' : '<em>(Outside sending hours now — queued SMS will wait.)</em>'; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=aw-sms' ) ); ?>">Change limits</a>
			</p>

			<h2>New offer campaign</h2>
			<form method="post" action="<?php echo $post; ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="aw_sms_bulk_upload"><?php wp_nonce_field( 'aw_sms_bulk_upload' ); ?>
				<table class="form-table">
					<tr><th>Customer file</th><td>
						<input type="file" name="file" accept=".xlsx,.csv,.txt" required>
						<p class="description">Excel (.xlsx) or CSV. First row = headings, with a column named <code>phone</code> or <code>mobile</code>. Other columns (e.g. <code>name</code>, <code>city</code>) can be used in the message as <code>{name}</code>, <code>{city}</code>. Duplicates and invalid numbers are skipped automatically.
						<a href="<?php echo esc_url( admin_url( 'admin-post.php?action=aw_sms_bulk_sample' ) ); ?>">Download sample file</a></p>
					</td></tr>
					<tr><th>Campaign name</th><td><input name="name" class="regular-text" placeholder="e.g. Diwali offer"></td></tr>
					<tr><th>Message</th><td>
						<textarea id="aw-msg" name="message" class="large-text" rows="4" required>Hi {name}, special offer from Adhesivewale: 10% off on all adhesives this week. Order at adhesivewale.com. Reply STOP to opt out.</textarea>
						<p class="description" id="aw-count"></p>
					</td></tr>
					<tr><th></th><td><label><input type="checkbox" name="start" value="1" checked> Start sending immediately (untick to create it paused)</label></td></tr>
				</table>
				<?php submit_button( 'Upload & queue SMS' ); ?>
			</form>

			<h2>Campaigns</h2>
			<table class="widefat striped">
				<thead><tr><th>Name</th><th>Created</th><th>Total</th><th>Sent</th><th>Delivered</th><th>Failed</th><th>Waiting</th><th>Status</th><th>Action</th></tr></thead>
				<tbody>
				<?php if ( ! $camps ) : ?><tr><td colspan="9">No campaigns yet.</td></tr><?php endif; ?>
				<?php
				foreach ( (array) $camps as $c ) :
					$p       = $prog[ (int) $c->id ] ?? array();
					$waiting = ( $p['queued'] ?? 0 ) + ( $p['sending'] ?? 0 );
					$status  = ( 'active' === $c->status && 0 === $waiting ) ? 'finished' : $c->status;
					$link    = function ( $do, $label ) use ( $c ) {
						return '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aw_sms_bulk_action&do=' . $do . '&id=' . (int) $c->id ), 'aw_sms_bulk_action' ) ) . '"' . ( 'cancel' === $do ? ' onclick="return confirm(\'Cancel this campaign? Unsent SMS will be dropped.\')"' : '' ) . '>' . esc_html( $label ) . '</a>';
					};
					?>
					<tr>
						<td><strong><?php echo esc_html( $c->name ); ?></strong><br><small><?php echo esc_html( wp_trim_words( $c->message, 14 ) ); ?></small></td>
						<td><?php echo esc_html( $c->created_at ); ?></td>
						<td><?php echo (int) $c->total; ?></td>
						<td><?php echo (int) ( ( $p['sent'] ?? 0 ) + ( $p['delivered'] ?? 0 ) ); ?></td>
						<td><?php echo (int) ( $p['delivered'] ?? 0 ); ?></td>
						<td><?php echo (int) ( $p['failed'] ?? 0 ); ?></td>
						<td><?php echo (int) $waiting; ?></td>
						<td><?php echo esc_html( ucfirst( $status ) ); ?></td>
						<td>
						<?php
						if ( 'active' === $status ) {
							echo $link( 'pause', 'Pause' ) . ' | ' . $link( 'cancel', 'Cancel' ); // phpcs:ignore
						} elseif ( 'paused' === $status ) {
							echo $link( 'resume', 'Resume' ) . ' | ' . $link( 'cancel', 'Cancel' ); // phpcs:ignore
						}
						?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<script>
		(function () {
			var ta = document.getElementById('aw-msg'), out = document.getElementById('aw-count');
			function upd() {
				var v = ta.value, uni = /[^\x00-\x7F£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€\^{}\[\]~|\\]/.test(v);
				var per = uni ? 70 : 160, multi = uni ? 67 : 153, n = v.length;
				var parts = n <= per ? 1 : Math.ceil(n / multi);
				out.textContent = n + ' characters (before filling {name} etc.) · ' + parts + ' SMS part(s) per customer' + (uni ? ' · Hindi/emoji text: 70 chars per SMS' : '') + (parts > 1 ? ' · each part counts toward your SIM limit' : '');
			}
			ta.addEventListener('input', upd); upd();
		})();
		</script>
		<?php
	}
}
