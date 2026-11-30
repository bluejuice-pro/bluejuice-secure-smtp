<?php
/**
 * One-click opt-in for WordPress core automatic plugin updates.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Updates are delivered by WordPress.org. This class only lets an administrator
 * turn on WordPress' own auto-update for this plugin with one click; it never
 * changes the setting without that explicit action.
 */
final class Auto_Updates {

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_bjsmtp_auto_updates', array( $this, 'handle_toggle' ) );
	}

	/**
	 * Plugin basename, e.g. bluejuice-secure-smtp/bluejuice-secure-smtp.php.
	 */
	public static function basename(): string {
		return plugin_basename( BJSMTP_PLUGIN_FILE );
	}

	/**
	 * Whether WordPress allows plugin auto-updates on this site at all.
	 */
	public static function is_available(): bool {
		return function_exists( 'wp_is_auto_update_enabled_for_type' ) && wp_is_auto_update_enabled_for_type( 'plugin' );
	}

	/**
	 * Whether auto-updates are on for this plugin.
	 */
	public static function is_enabled(): bool {
		return in_array( self::basename(), (array) get_site_option( 'auto_update_plugins', array() ), true );
	}

	/**
	 * Whether the current user may change the setting.
	 */
	public static function current_user_can_manage(): bool {
		return current_user_can( 'update_plugins' ) && ( ! is_multisite() || current_user_can( 'manage_network_plugins' ) );
	}

	/**
	 * Handles the enable/disable button.
	 */
	public function handle_toggle(): void {
		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_auto_updates' );

		$enable  = isset( $_POST['enable'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enable'] ) );
		$plugins = array_values( array_diff( (array) get_site_option( 'auto_update_plugins', array() ), array( self::basename() ) ) );
		if ( $enable ) {
			$plugins[] = self::basename();
		}
		update_site_option( 'auto_update_plugins', $plugins );
		update_option( Admin::DISMISSED_OPTION, true, false );

		$redirect = isset( $_POST['redirect'] ) ? esc_url_raw( wp_unslash( $_POST['redirect'] ) ) : '';
		$fallback = Admin::page_url( 'status', array( 'bjsmtp_notice' => $enable ? 'autoupdate_on' : 'autoupdate_off' ) );
		wp_safe_redirect( '' !== $redirect ? add_query_arg( 'bjsmtp_notice', $enable ? 'autoupdate_on' : 'autoupdate_off', $redirect ) : $fallback, 303, 'Bluejuice Secure SMTP' );
		exit;
	}
}
