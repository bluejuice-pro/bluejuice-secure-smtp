<?php
/**
 * Delivery log.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the outcome of every wp_mail() call: time, status, recipients,
 * subject and the error message. Message bodies and attachments are never
 * stored. Entries older than the retention period are deleted daily.
 */
final class Logger {

	public const DB_VERSION = '1';
	public const DB_OPTION  = 'bjsmtp_db_version';
	public const CRON_HOOK  = 'bjsmtp_log_cleanup';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'wp_mail_succeeded', array( $this, 'on_succeeded' ), 20 );
		add_action( 'wp_mail_failed', array( $this, 'on_failed' ), 20 );
		add_action( self::CRON_HOOK, array( $this, 'cleanup' ) );
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
	}

	/**
	 * Log table name.
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'bjsmtp_log';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_gmt datetime NOT NULL,
				status varchar(10) NOT NULL,
				transport varchar(20) NOT NULL DEFAULT '',
				recipients text NOT NULL,
				subject text NOT NULL,
				error text NOT NULL,
				PRIMARY KEY  (id),
				KEY created_gmt (created_gmt)
			) {$collate};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Runs install() after an update that changed the schema.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install();
			self::schedule();
		}
	}

	/**
	 * Schedules the daily cleanup.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Removes the daily cleanup.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Logs a sent message.
	 *
	 * @param array<string, mixed> $mail_data wp_mail() arguments.
	 */
	public function on_succeeded( $mail_data ): void {
		$mail_data = is_array( $mail_data ) ? $mail_data : array();
		$this->insert( 'sent', $mail_data['to'] ?? '', $mail_data['subject'] ?? '', '' );
	}

	/**
	 * Logs a failed message.
	 *
	 * @param \WP_Error $error Error with wp_mail() arguments as data.
	 */
	public function on_failed( $error ): void {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();
		$this->insert( 'failed', $data['to'] ?? '', $data['subject'] ?? '', Mailer::describe_failure( $error ) );
	}

	/**
	 * Inserts a log row.
	 *
	 * @param string       $status  sent|failed.
	 * @param string|array $to      Recipients.
	 * @param mixed        $subject Subject.
	 * @param string       $error   Error message.
	 */
	private function insert( string $status, string|array $to, mixed $subject, string $error ): void {
		if ( ! $this->settings->flag( 'log_enabled' ) ) {
			return;
		}
		self::maybe_upgrade(); // Network-activated sites get their table on first use.
		global $wpdb;

		$recipients = is_array( $to ) ? implode( ', ', array_map( 'strval', $to ) ) : (string) $to;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom log table, nothing to cache on insert.
		$wpdb->insert(
			self::table(),
			array(
				'created_gmt' => current_time( 'mysql', true ),
				'status'      => $status,
				'transport'   => $this->settings->is_enabled() ? 'smtp' : 'php-mail',
				'recipients'  => self::clean( $recipients, 1000 ),
				'subject'     => self::clean( is_scalar( $subject ) ? (string) $subject : '', 255 ),
				'error'       => self::clean( $error, 2000 ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Removes control characters and invalid UTF-8, then truncates. Values are
	 * stored with prepared statements and escaped on output; angle brackets are
	 * kept because "Name <address>" is a valid recipient.
	 *
	 * @param string $value  Value.
	 * @param int    $length Maximum length.
	 */
	private static function clean( string $value, int $length ): string {
		$value = wp_check_invalid_utf8( $value, true );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );

		return mb_substr( trim( $value ), 0, $length );
	}

	/**
	 * Number of rows.
	 *
	 * @param string $status Optional status filter.
	 */
	public function count( string $status = '' ): int {
		global $wpdb;
		$table = self::table();

		if ( '' === $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live log data.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live log data.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $status ) );
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $status   Optional status filter.
	 * @return list<array<string, string>>
	 */
	public function page( int $page, int $per_page, string $status = '' ): array {
		global $wpdb;
		$table  = self::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		if ( '' === $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live log data.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live log data.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $status, $per_page, $offset ), ARRAY_A );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Deletes all rows.
	 */
	public function clear(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clearing the plugin's own log table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
	}

	/**
	 * Deletes rows older than the retention period.
	 */
	public function cleanup(): void {
		global $wpdb;
		$days   = max( 1, (int) $this->settings->get( 'log_retention_days' ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Pruning the plugin's own log table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s', self::table(), $cutoff ) );
	}
}
