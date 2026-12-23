<?php
/**
 * Configures PHPMailer for every wp_mail() call.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into phpmailer_init and switches WordPress to the configured SMTP server.
 */
final class Mailer {

	public const STATUS_OPTION = 'bjsmtp_last_status';

	/**
	 * Hook priority: late, so that our security settings win.
	 */
	private const PRIORITY = 999999;

	/**
	 * Whether the current/last message was routed through SMTP by this plugin.
	 */
	private bool $handled = false;

	/**
	 * Transcript recorder for the connection test.
	 */
	private ?Transcript $transcript = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param OAuth    $oauth    OAuth.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly OAuth $oauth
	) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'phpmailer_init', array( $this, 'on_phpmailer_init' ), self::PRIORITY );
		add_filter( 'wp_mail_from', array( $this, 'filter_from' ), self::PRIORITY );
		add_filter( 'wp_mail_from_name', array( $this, 'filter_from_name' ), self::PRIORITY );
		add_action( 'wp_mail_failed', array( $this, 'on_failed' ) );
		add_action( 'wp_mail_succeeded', array( $this, 'on_succeeded' ) );
	}

	/**
	 * Loads the PHPMailer files bundled with WordPress and our extensions.
	 */
	public static function load_phpmailer(): void {
		$dir = ABSPATH . WPINC . '/PHPMailer/';
		if ( ! class_exists( PHPMailer::class, false ) ) {
			require_once $dir . 'PHPMailer.php';
			require_once $dir . 'Exception.php';
		}
		if ( ! class_exists( SMTP::class, false ) ) {
			require_once $dir . 'SMTP.php';
		}
		if ( ! interface_exists( \PHPMailer\PHPMailer\OAuthTokenProvider::class, false ) ) {
			require_once $dir . 'OAuthTokenProvider.php';
		}
		require_once __DIR__ . '/class-smtp-transport.php';
		require_once __DIR__ . '/class-oauth-token-provider.php';
	}

	/**
	 * Enables transcript recording (connection test only).
	 *
	 * @param Transcript|null $transcript Recorder or null to stop.
	 */
	public function set_transcript( ?Transcript $transcript ): void {
		$this->transcript = $transcript;
	}

	/**
	 * Whether the last message went through this plugin's SMTP configuration.
	 */
	public function handled_last_message(): bool {
		return $this->handled;
	}

	/**
	 * Action callback.
	 *
	 * @param PHPMailer $mail PHPMailer instance (passed by reference by core).
	 */
	public function on_phpmailer_init( $mail ): void {
		if ( $mail instanceof PHPMailer ) {
			$this->configure( $mail );
		}
	}

	/**
	 * Applies the SMTP configuration to a PHPMailer instance.
	 *
	 * @param PHPMailer $mail PHPMailer instance.
	 * @return bool Whether SMTP was configured.
	 */
	public function configure( PHPMailer $mail ): bool {
		$this->handled = false;
		if ( ! $this->settings->is_enabled() ) {
			return false;
		}

		self::load_phpmailer();
		$transport = $this->transport( $mail );
		$transport->block_authentication( '' );

		$mail->isSMTP();
		$mail->Host        = $this->settings->host();
		$mail->Port        = $this->settings->port();
		$mail->SMTPSecure  = $this->settings->encryption()->phpmailer_value();
		$mail->SMTPAutoTLS = false;
		$mail->Timeout     = max( 5, (int) apply_filters( 'bjsmtp_timeout', 20 ) );
		$mail->SMTPOptions = array( 'ssl' => $this->ssl_options() );

		$auth = $this->settings->auth();
		switch ( $auth ) {
			case AuthMethod::None:
				$mail->SMTPAuth = false;
				$mail->Username = '';
				$mail->Password = '';
				break;

			case AuthMethod::Password:
				$mechanism      = $this->settings->mechanism();
				$mail->SMTPAuth = true;
				$mail->AuthType = PasswordMechanism::Auto === $mechanism ? '' : $mechanism->value;
				$mail->Username = $this->settings->username();
				$mail->Password = $this->settings->secret( 'password' );
				$transport->set_allowed_mechanisms( $mechanism->allowed() );
				if ( '' === $mail->Password ) {
					$transport->block_authentication( 'No SMTP password is saved in the plugin settings.' );
				}
				$this->transcript?->add_secret( $mail->Password );
				break;

			case AuthMethod::OAuthMicrosoft:
			case AuthMethod::OAuthGoogle:
				$mail->SMTPAuth = true;
				$mail->AuthType = 'XOAUTH2';
				$mail->Username = $this->settings->username();
				$mail->Password = '';
				$transport->set_allowed_mechanisms( array( 'XOAUTH2' ) );
				$token = $this->oauth->get_access_token();
				if ( is_wp_error( $token ) ) {
					$transport->block_authentication( $token->get_error_message() );
				} else {
					$mail->setOAuth( new OAuth_Token_Provider( $mail->Username, $token ) );
					$this->transcript?->add_secret( $token );
				}
				break;
		}

		if ( $this->settings->flag( 'return_path' ) && PHPMailer::validateAddress( $mail->From ) ) {
			$mail->Sender = $mail->From;
		}

		if ( null !== $this->transcript ) {
			$mail->SMTPDebug   = SMTP::DEBUG_CONNECTION;
			$mail->Debugoutput = array( $this->transcript, 'record' );
		} else {
			$mail->SMTPDebug = SMTP::DEBUG_OFF;
		}

		$this->handled = true;

		return true;
	}

	/**
	 * Returns (and installs) the hardened SMTP transport.
	 *
	 * @param PHPMailer $mail PHPMailer instance.
	 */
	public function transport( PHPMailer $mail ): Smtp_Transport {
		$current = $mail->getSMTPInstance();
		if ( $current instanceof Smtp_Transport ) {
			return $current;
		}
		$transport = new Smtp_Transport();
		$mail->setSMTPInstance( $transport );

		return $transport;
	}

	/**
	 * TLS context options. Certificate verification and TLS 1.2+ cannot be turned off.
	 *
	 * @return array<string, mixed>
	 */
	private function ssl_options(): array {
		$host    = trim( $this->settings->host(), '[]' );
		$options = array(
			'peer_name'           => $host,
			'SNI_enabled'         => true,
			'disable_compression' => true,
			'ciphers'             => 'HIGH:!aNULL:!eNULL:!MD5:!RC4:!3DES:!DES:!EXPORT:!PSK:!SRP',
		);

		/**
		 * Filters the TLS stream context options (e.g. to add a "cafile").
		 * verify_peer, verify_peer_name, allow_self_signed and crypto_method are enforced afterwards.
		 *
		 * @param array  $options Options.
		 * @param string $host    SMTP host.
		 */
		$filtered = apply_filters( 'bjsmtp_ssl_context_options', $options, $host );

		return array_merge(
			is_array( $filtered ) ? $filtered : $options,
			array(
				'verify_peer'       => true,
				'verify_peer_name'  => true,
				'allow_self_signed' => false,
				'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
			)
		);
	}

	/**
	 * Filters the From address.
	 *
	 * @param string $from Current From address.
	 */
	public function filter_from( $from ): string {
		$from = (string) $from;
		if ( ! $this->settings->is_enabled() ) {
			return $from;
		}
		$configured = $this->settings->from_email();
		if ( '' === $configured ) {
			return $from;
		}
		if ( $this->settings->flag( 'force_from_email' ) ) {
			return $configured;
		}

		// Match the default address built by wp_mail(), including on multisite.
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		if ( 0 === strcasecmp( $from, 'wordpress@' . $host ) ) {
			return $configured;
		}

		return $from;
	}

	/**
	 * Filters the From name.
	 *
	 * @param string $name Current From name.
	 */
	public function filter_from_name( $name ): string {
		$name = (string) $name;
		if ( ! $this->settings->is_enabled() ) {
			return $name;
		}
		$configured = $this->settings->from_name();
		if ( '' === $configured ) {
			return $name;
		}
		if ( $this->settings->flag( 'force_from_name' ) || 'WordPress' === $name ) {
			return $configured;
		}

		return $name;
	}

	/**
	 * Error message of a failed wp_mail() call plus the SMTP-level reason, if known.
	 * PHPMailer only reports "Could not authenticate"; the transport knows why.
	 *
	 * @param \WP_Error $error Error from wp_mail_failed.
	 */
	public static function describe_failure( \WP_Error $error ): string {
		global $phpmailer;
		$message = $error->get_error_message();
		if ( $phpmailer instanceof PHPMailer ) {
			$transport = $phpmailer->getSMTPInstance();
			if ( $transport instanceof Smtp_Transport && '' !== $transport->get_auth_failure() ) {
				$message .= ' – ' . $transport->get_auth_failure();
			}
		}

		return $message;
	}

	/**
	 * Remembers the last failure for the admin notice.
	 *
	 * @param \WP_Error $error Error.
	 */
	public function on_failed( $error ): void {
		if ( ! $this->settings->is_enabled() || ! $error instanceof \WP_Error ) {
			return;
		}
		update_option(
			self::STATUS_OPTION,
			array(
				'status'  => 'failed',
				'time'    => time(),
				'message' => sanitize_text_field( self::describe_failure( $error ) ),
			),
			false
		);
	}

	/**
	 * Clears the failure state after a successful send.
	 */
	public function on_succeeded(): void {
		if ( ! $this->settings->is_enabled() ) {
			return;
		}
		$status = get_option( self::STATUS_OPTION );
		if ( is_array( $status ) && 'failed' === ( $status['status'] ?? '' ) ) {
			update_option(
				self::STATUS_OPTION,
				array(
					'status'  => 'sent',
					'time'    => time(),
					'message' => '',
				),
				false
			);
		}
	}
}
