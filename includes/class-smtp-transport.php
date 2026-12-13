<?php
/**
 * Hardened PHPMailer SMTP transport.
 *
 * Loaded only after WordPress has loaded PHPMailer.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

use PHPMailer\PHPMailer\SMTP;

defined( 'ABSPATH' ) || exit;

/**
 * Extends PHPMailer's SMTP class with three guarantees:
 *
 * 1. STARTTLS negotiates TLS 1.2 or TLS 1.3 only.
 * 2. Credentials are never sent unless the connection is encrypted with TLS 1.2+.
 * 3. Only the allowed SASL mechanisms are used. CRAM-MD5 is never used, even if
 *    it is the only mechanism the server offers or another plugin requests it.
 *    (PHPMailer itself prefers CRAM-MD5 and falls back to it when the requested
 *    mechanism is unavailable.)
 */
final class Smtp_Transport extends SMTP {

	/**
	 * Mechanisms that may be used.
	 *
	 * @var list<string>
	 */
	private array $allowed_mechanisms = array( 'LOGIN', 'PLAIN' );

	/**
	 * Mechanisms advertised by the server (before filtering).
	 *
	 * @var list<string>
	 */
	private array $advertised_mechanisms = array();

	/**
	 * Negotiated TLS parameters.
	 *
	 * @var array<string, mixed>
	 */
	private array $tls_info = array();

	/**
	 * Error to report instead of authenticating (e.g. OAuth token unavailable).
	 */
	private string $blocking_error = '';

	/**
	 * Why the last authentication failed. Kept after QUIT, which clears PHPMailer's own error.
	 */
	private string $auth_failure = '';

	/**
	 * Sets the mechanisms that may be used.
	 *
	 * @param list<string> $mechanisms Upper-case SASL names.
	 */
	public function set_allowed_mechanisms( array $mechanisms ): void {
		$this->allowed_mechanisms = array_values( array_diff( array_map( 'strtoupper', $mechanisms ), array( 'CRAM-MD5', 'DIGEST-MD5' ) ) );
	}

	/**
	 * Makes authenticate() fail with the given message.
	 *
	 * @param string $message Error message.
	 */
	public function block_authentication( string $message ): void {
		$this->blocking_error = $message;
	}

	/**
	 * Mechanisms advertised by the server in its last EHLO response.
	 *
	 * @return list<string>
	 */
	public function get_advertised_mechanisms(): array {
		return $this->advertised_mechanisms;
	}

	/**
	 * Why the last authentication on this connection failed ('' if it did not).
	 */
	public function get_auth_failure(): string {
		return $this->auth_failure;
	}

	/**
	 * Resets per-connection state.
	 *
	 * @param string $host    Host.
	 * @param int    $port    Port.
	 * @param int    $timeout Timeout.
	 * @param array  $options Stream context options.
	 * @return bool
	 */
	#[\Override]
	public function connect( $host, $port = null, $timeout = 30, $options = array() ) {
		$this->auth_failure          = '';
		$this->advertised_mechanisms = array();
		$this->tls_info              = array();

		// Re-applied here because another plugin may change PHPMailer::$SMTPOptions after us.
		$options        = is_array( $options ) ? $options : array();
		$options['ssl'] = array_merge(
			isset( $options['ssl'] ) && is_array( $options['ssl'] ) ? $options['ssl'] : array(),
			array(
				'verify_peer'       => true,
				'verify_peer_name'  => true,
				'allow_self_signed' => false,
				'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
			)
		);

		return parent::connect( $host, $port, $timeout, $options );
	}

	/**
	 * Negotiated TLS protocol and cipher.
	 *
	 * @return array<string, mixed>
	 */
	public function get_tls_info(): array {
		return $this->tls_info;
	}

	/**
	 * STARTTLS limited to TLS 1.2 and 1.3.
	 *
	 * @return bool
	 */
	#[\Override]
	public function startTLS() {
		if ( ! $this->sendCommand( 'STARTTLS', 'STARTTLS', 220 ) ) {
			return false;
		}

		// Same error capture as PHPMailer's own startTLS().
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Captures TLS handshake errors for the SMTP error message, as PHPMailer does.
			function ( int $errno, string $errstr, string $errfile = '', int $errline = 0 ): bool {
				$this->errorHandler( $errno, $errstr, $errfile, $errline );

				return true;
			}
		);
		$crypto_ok = stream_socket_enable_crypto(
			$this->smtp_conn,
			true,
			STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
		);
		restore_error_handler();

		return true === $crypto_ok;
	}

	/**
	 * Authenticates with an allowed mechanism over TLS only.
	 *
	 * @param string                                       $username Username.
	 * @param string                                       $password Password.
	 * @param string|null                                  $authtype Requested mechanism.
	 * @param \PHPMailer\PHPMailer\OAuthTokenProvider|null $OAuth    OAuth token provider.
	 * @return bool
	 */
	#[\Override]
	public function authenticate( $username, $password, $authtype = null, $OAuth = null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Parent signature.
		if ( '' !== $this->blocking_error ) {
			$this->setError( $this->blocking_error );
			$this->auth_failure = $this->blocking_error;
			$this->edebug( 'Bluejuice Secure SMTP: ' . $this->blocking_error, self::DEBUG_CLIENT );

			return false;
		}

		$this->tls_info = $this->read_tls_info();
		$protocol       = (string) ( $this->tls_info['protocol'] ?? '' );
		if ( ! in_array( $protocol, array( 'TLSv1.2', 'TLSv1.3' ), true ) ) {
			$message = '' === $protocol
				? 'Refusing to send credentials: the connection is not encrypted with TLS.'
				: sprintf( 'Refusing to send credentials over %s; TLS 1.2 or newer is required.', $protocol );
			$this->setError( $message );
			$this->auth_failure = $message;
			$this->edebug( 'Bluejuice Secure SMTP: ' . $message, self::DEBUG_CLIENT );

			return false;
		}

		if ( is_array( $this->server_caps ) && isset( $this->server_caps['AUTH'] ) && is_array( $this->server_caps['AUTH'] ) ) {
			$this->advertised_mechanisms = array_values( array_map( 'strval', $this->server_caps['AUTH'] ) );
			$usable                      = array_values( array_intersect( $this->allowed_mechanisms, $this->advertised_mechanisms ) );
			if ( array() === $usable ) {
				$message = sprintf(
					'The server offers no allowed authentication mechanism. Offered: %1$s. Allowed: %2$s. CRAM-MD5 is never used.',
					implode( ', ', $this->advertised_mechanisms ) ?: '-',
					implode( ', ', $this->allowed_mechanisms ) ?: '-'
				);
				$this->setError( $message );
				$this->auth_failure = $message;
				$this->edebug( 'Bluejuice Secure SMTP: ' . $message, self::DEBUG_CLIENT );

				return false;
			}
			// PHPMailer picks from this list in its own order (LOGIN before PLAIN).
			$this->server_caps['AUTH'] = $usable;
		}

		$requested = is_string( $authtype ) ? strtoupper( $authtype ) : '';
		if ( ! in_array( $requested, $this->allowed_mechanisms, true ) ) {
			$requested = null;
		}
		if ( null === $requested && ! isset( $this->server_caps['EHLO'] ) ) {
			// HELO-only server: PHPMailer would default to LOGIN, so pick an allowed one explicitly.
			$requested = $this->allowed_mechanisms[0] ?? null;
		}

		$this->edebug(
			sprintf( 'Bluejuice Secure SMTP: TLS %1$s (%2$s); mechanism %3$s', $protocol, (string) ( $this->tls_info['cipher_name'] ?? '?' ), $requested ?? 'auto: ' . implode( '/', (array) ( $this->server_caps['AUTH'] ?? $this->allowed_mechanisms ) ) ),
			self::DEBUG_CLIENT
		);

		$ok = parent::authenticate( $username, $password, $requested, $OAuth );
		if ( ! $ok ) {
			$error              = $this->getError();
			$this->auth_failure = trim( implode( ' ', array_filter( array( (string) ( $error['error'] ?? '' ), (string) ( $error['smtp_code'] ?? '' ), (string) ( $error['detail'] ?? '' ) ) ) ) );
		}

		return $ok;
	}

	/**
	 * Reads crypto metadata of the socket.
	 *
	 * @return array<string, mixed>
	 */
	private function read_tls_info(): array {
		if ( ! is_resource( $this->smtp_conn ) ) {
			return array();
		}
		$meta = stream_get_meta_data( $this->smtp_conn );

		return isset( $meta['crypto'] ) && is_array( $meta['crypto'] ) ? $meta['crypto'] : array();
	}
}
