<?php
/**
 * Plugin Name:       Visitor Signal Tracker
 * Description:       Passively tracks visitors, scores lead intent (Hot Leads), classifies traffic quality (Human / Bot / VPN mismatch / Incognito) and pushes clean leads to your CRM.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Adhesivewale
 * License:           GPL-2.0-or-later
 * Text Domain:       visitor-signal-tracker
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

define( 'VST_VERSION', '1.0.0' );
define( 'VST_DB_VERSION', '1' );
define( 'VST_FILE', __FILE__ );
define( 'VST_DIR', plugin_dir_path( __FILE__ ) );
define( 'VST_URL', plugin_dir_url( __FILE__ ) );

require_once VST_DIR . 'includes/class-vst-settings.php';
require_once VST_DIR . 'includes/class-vst-installer.php';
require_once VST_DIR . 'includes/class-vst-ua.php';
require_once VST_DIR . 'includes/class-vst-geo.php';
require_once VST_DIR . 'includes/class-vst-quality.php';
require_once VST_DIR . 'includes/class-vst-recorder.php';
require_once VST_DIR . 'includes/class-vst-rest.php';
require_once VST_DIR . 'includes/class-vst-tracker.php';
require_once VST_DIR . 'includes/class-vst-forms.php';
require_once VST_DIR . 'includes/class-vst-webhook.php';
require_once VST_DIR . 'includes/class-vst-cron.php';
require_once VST_DIR . 'includes/class-vst-admin.php';

register_activation_hook( __FILE__, array( 'VST_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VST_Installer', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		VST_Installer::maybe_upgrade();
		VST_Tracker::init();
		VST_REST::init();
		VST_Forms::init();
		VST_Webhook::init();
		VST_Cron::init();
		if ( is_admin() ) {
			VST_Admin::init();
		}
	}
);
