<?php
/**
 * Plugin Name:       Bluejuice Secure SMTP
 * Plugin URI:        https://github.com/bluejuice-pro/bluejuice-secure-smtp
 * Description:       Sends WordPress email through any SMTP server (Microsoft 365, Outlook.com, Gmail, Google Workspace, iCloud, Zoho, your own mail server) using only TLS-protected PLAIN/LOGIN or OAuth 2.0 authentication. CRAM-MD5 is never used.
 * Version:           1.0.0
 * Requires at least: 7.1
 * Requires PHP:      8.3
 * Author:            Bluejuice
 * Author URI:        https://bluejuice.pro/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bluejuice-secure-smtp
 * Domain Path:       /languages
 *
 * @package BluejuiceSecureSmtp
 */

defined( 'ABSPATH' ) || exit;

define( 'BJSMTP_PLUGIN_VERSION', '1.0.0' );
define( 'BJSMTP_PLUGIN_FILE', __FILE__ );
define( 'BJSMTP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BJSMTP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BJSMTP_MIN_PHP', '8.3' );

/*
 * This file must stay parseable on old PHP versions so that the notice below
 * can be shown instead of a fatal error. All modern code lives in /includes.
 */
if ( version_compare( PHP_VERSION, BJSMTP_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version. */
						__( 'Bluejuice Secure SMTP requires PHP %1$s or newer. This site runs PHP %2$s, so the plugin is inactive.', 'bluejuice-secure-smtp' ),
						BJSMTP_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once BJSMTP_PLUGIN_DIR . 'includes/bootstrap.php';
