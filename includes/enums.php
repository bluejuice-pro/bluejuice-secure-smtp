<?php
/**
 * Value types used across the plugin.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Transport encryption for the SMTP connection.
 */
enum Encryption: string {
	case StartTls = 'starttls';
	case Smtps    = 'smtps';
	case None     = 'none';

	/**
	 * Human readable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::StartTls => __( 'STARTTLS (usually port 587)', 'bluejuice-secure-smtp' ),
			self::Smtps    => __( 'SSL/TLS (usually port 465)', 'bluejuice-secure-smtp' ),
			self::None     => __( 'None – local relay without authentication only', 'bluejuice-secure-smtp' ),
		};
	}

	/**
	 * Value for PHPMailer::$SMTPSecure.
	 */
	public function phpmailer_value(): string {
		return match ( $this ) {
			self::StartTls => 'tls',
			self::Smtps    => 'ssl',
			self::None     => '',
		};
	}
}

/**
 * How the plugin authenticates to the SMTP server.
 */
enum AuthMethod: string {
	case Password       = 'password';
	case OAuthMicrosoft = 'oauth_microsoft';
	case OAuthGoogle    = 'oauth_google';
	case None           = 'none';

	/**
	 * Human readable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Password       => __( 'User name and password (PLAIN/LOGIN over TLS)', 'bluejuice-secure-smtp' ),
			self::OAuthMicrosoft => __( 'OAuth 2.0 – Microsoft 365 / Outlook.com', 'bluejuice-secure-smtp' ),
			self::OAuthGoogle    => __( 'OAuth 2.0 – Google / Gmail', 'bluejuice-secure-smtp' ),
			self::None           => __( 'No authentication (local relay only)', 'bluejuice-secure-smtp' ),
		};
	}

	/**
	 * Whether this method uses OAuth 2.0 (XOAUTH2).
	 */
	public function is_oauth(): bool {
		return self::OAuthMicrosoft === $this || self::OAuthGoogle === $this;
	}
}

/**
 * Allowed SASL mechanisms for password authentication.
 *
 * CRAM-MD5 (and DIGEST-MD5) are deliberately not part of this list.
 */
enum PasswordMechanism: string {
	case Auto  = 'auto';
	case Login = 'LOGIN';
	case Plain = 'PLAIN';

	/**
	 * Human readable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Auto  => __( 'Automatic (LOGIN or PLAIN, whichever the server offers)', 'bluejuice-secure-smtp' ),
			self::Login => 'LOGIN',
			self::Plain => 'PLAIN',
		};
	}

	/**
	 * SASL mechanisms the SMTP transport may use.
	 *
	 * @return list<string>
	 */
	public function allowed(): array {
		return match ( $this ) {
			self::Auto  => array( 'LOGIN', 'PLAIN' ),
			self::Login => array( 'LOGIN' ),
			self::Plain => array( 'PLAIN' ),
		};
	}
}
