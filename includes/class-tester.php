<?php
/**
 * Connection test and test email.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a connection/authentication test or sends a test email and keeps a
 * redacted SMTP transcript for the settings screen.
 */
final class Tester {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Mailer   $mailer   Mailer.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Mailer $mailer
	) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_bjsmtp_test', array( $this, 'handle' ) );
	}

	/**
	 * Transient key for the current user's last result.
	 */
	public static function result_key(): string {
		return 'bjsmtp_test_' . get_current_user_id();
	}

	/**
	 * Handles the test form.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_test' );

		$mode = isset( $_POST['mode'] ) && 'connect' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'connect' : 'send';
		$to   = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';

		if ( ! $this->settings->is_enabled() ) {
			$result = $this->result( false, $mode, $to, __( 'Enter and save the SMTP host first.', 'bluejuice-secure-smtp' ), new Transcript() );
		} elseif ( 'connect' === $mode ) {
			$result = $this->connect();
		} elseif ( ! is_email( $to ) ) {
			$result = $this->result( false, $mode, $to, __( 'Enter a valid recipient address.', 'bluejuice-secure-smtp' ), new Transcript() );
		} else {
			$result = $this->send( $to );
		}

		set_transient( self::result_key(), $result, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( Admin::page_url( 'test' ) );
		exit;
	}

	/**
	 * Connects and authenticates without sending.
	 *
	 * @return array<string, mixed>
	 */
	public function connect(): array {
		Mailer::load_phpmailer();
		$transcript = new Transcript();
		$mail       = new PHPMailer( true );

		$this->mailer->set_transcript( $transcript );
		$this->mailer->configure( $mail );
		$error = '';
		try {
			$ok = $mail->smtpConnect( $mail->SMTPOptions );
		} catch ( PHPMailerException $e ) {
			$ok    = false;
			$error = $e->getMessage();
		}
		$transport = $this->mailer->transport( $mail );
		$mail->smtpClose();
		$this->mailer->set_transcript( null );

		if ( ! $ok && '' === $error ) {
			$error = $mail->ErrorInfo ?: __( 'Could not connect or authenticate.', 'bluejuice-secure-smtp' );
		}
		if ( ! $ok && '' !== $transport->get_auth_failure() ) {
			$error .= ' – ' . $transport->get_auth_failure();
		}

		$result               = $this->result( $ok, 'connect', '', $error, $transcript );
		$result['advertised'] = $transport->get_advertised_mechanisms();
		$result['tls']        = $transport->get_tls_info();

		return $result;
	}

	/**
	 * Sends a test email through wp_mail().
	 *
	 * @param string $to Recipient.
	 * @return array<string, mixed>
	 */
	public function send( string $to ): array {
		$transcript = new Transcript();
		$error      = '';
		$capture    = static function ( $wp_error ) use ( &$error ): void {
			if ( $wp_error instanceof \WP_Error ) {
				$error = Mailer::describe_failure( $wp_error );
			}
		};

		add_action( 'wp_mail_failed', $capture, 30 );
		$this->mailer->set_transcript( $transcript );

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: %s: site name. */
			__( 'Bluejuice Secure SMTP test from %s', 'bluejuice-secure-smtp' ),
			$site
		);
		$body = sprintf(
			/* translators: 1: site URL, 2: SMTP host, 3: port, 4: authentication method, 5: date and time. */
			__( "This test email was sent by Bluejuice Secure SMTP.\n\nSite: %1\$s\nSMTP server: %2\$s:%3\$d\nAuthentication: %4\$s\nTime: %5\$s\n\nIf you can read this, email delivery works.", 'bluejuice-secure-smtp' ),
			home_url( '/' ),
			$this->settings->host(),
			$this->settings->port(),
			$this->settings->auth()->label(),
			wp_date( 'Y-m-d H:i:s T' )
		);

		$ok = wp_mail( $to, $subject, $body );

		$this->mailer->set_transcript( null );
		remove_action( 'wp_mail_failed', $capture, 30 );

		global $phpmailer;
		$advertised = array();
		$tls        = array();
		if ( $phpmailer instanceof PHPMailer ) {
			$transport  = $this->mailer->transport( $phpmailer );
			$advertised = $transport->get_advertised_mechanisms();
			$tls        = $transport->get_tls_info();
		}

		$result               = $this->result( $ok, 'send', $to, $ok ? '' : ( $error ?: __( 'Sending failed.', 'bluejuice-secure-smtp' ) ), $transcript );
		$result['advertised'] = $advertised;
		$result['tls']        = $tls;

		return $result;
	}

	/**
	 * Builds a result array.
	 *
	 * @param bool       $ok         Success.
	 * @param string     $mode       connect|send.
	 * @param string     $to         Recipient.
	 * @param string     $error      Error message.
	 * @param Transcript $transcript Transcript.
	 * @return array<string, mixed>
	 */
	private function result( bool $ok, string $mode, string $to, string $error, Transcript $transcript ): array {
		return array(
			'ok'         => $ok,
			'mode'       => $mode,
			'to'         => $to,
			'error'      => $error,
			'lines'      => $transcript->lines(),
			'advertised' => array(),
			'tls'        => array(),
			'time'       => time(),
		);
	}
}
