<?php
/**
 * Removes all plugin data when the plugin is deleted.
 *
 * @package BluejuiceSecureSmtp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes the options, the log table and the cron event of the current site.
 */
function bjsmtp_uninstall_site() {
	global $wpdb;

	foreach ( array( 'bjsmtp_settings', 'bjsmtp_oauth', 'bjsmtp_db_version', 'bjsmtp_last_status', 'bjsmtp_welcome_dismissed' ) as $option ) {
		delete_option( $option );
	}
	wp_clear_scheduled_hook( 'bjsmtp_log_cleanup' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'bjsmtp_log' ) );
}

if ( is_multisite() ) {
	foreach ( get_sites( array(
	'fields' => 'ids',
	'number' => 0
	) ) as $bjsmtp_site_id ) {
		switch_to_blog( (int) $bjsmtp_site_id );
		bjsmtp_uninstall_site();
		restore_current_blog();
	}
} else {
	bjsmtp_uninstall_site();
}
