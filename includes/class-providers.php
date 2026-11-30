<?php
/**
 * Mail provider presets.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Known mail providers with their SMTP settings. A preset only fills in the
 * form – every value can still be changed by the administrator.
 */
final class Providers {

	/**
	 * All presets keyed by id.
	 *
	 * @return array<string, array{label:string, host:string, port:int, encryption:string, auth:list<string>, default_auth:string, tenant?:string, help:string}>
	 */
	public static function all(): array {
		$presets = array(
			'other'        => array(
				'label'        => __( 'Other SMTP server (Plesk, cPanel, own mail server)', 'bluejuice-secure-smtp' ),
				'host'         => '',
				'port'         => 587,
				'encryption'   => Encryption::StartTls->value,
				'auth'         => array( AuthMethod::Password->value, AuthMethod::None->value ),
				'default_auth' => AuthMethod::Password->value,
				'help'         => __( 'Use the host name that matches the mail server certificate (often the server host name, not mail.yourdomain). Certificates are always verified.', 'bluejuice-secure-smtp' ),
			),
			'microsoft365' => array(
				'label'        => __( 'Microsoft 365 / Exchange Online', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp.office365.com',
				'port'         => 587,
				'encryption'   => Encryption::StartTls->value,
				'auth'         => array( AuthMethod::OAuthMicrosoft->value, AuthMethod::Password->value ),
				'default_auth' => AuthMethod::OAuthMicrosoft->value,
				'tenant'       => 'organizations',
				'help'         => __( 'Microsoft disables password (basic) authentication for SMTP by default at the end of December 2026. Use OAuth 2.0. "Authenticated SMTP" must be enabled for the mailbox in the Microsoft 365 admin center.', 'bluejuice-secure-smtp' ),
			),
			'outlook'      => array(
				'label'        => __( 'Outlook.com / Hotmail (personal)', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp-mail.outlook.com',
				'port'         => 587,
				'encryption'   => Encryption::StartTls->value,
				'auth'         => array( AuthMethod::OAuthMicrosoft->value ),
				'default_auth' => AuthMethod::OAuthMicrosoft->value,
				'tenant'       => 'consumers',
				'help'         => __( 'Personal Microsoft accounts accept only OAuth 2.0 for SMTP; passwords and app passwords are rejected.', 'bluejuice-secure-smtp' ),
			),
			'gmail'        => array(
				'label'        => __( 'Gmail / Google Workspace', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp.gmail.com',
				'port'         => 587,
				'encryption'   => Encryption::StartTls->value,
				'auth'         => array( AuthMethod::OAuthGoogle->value, AuthMethod::Password->value ),
				'default_auth' => AuthMethod::Password->value,
				'help'         => __( 'With a password, use a Google app password (requires 2-Step Verification). Your normal Google password does not work. OAuth 2.0 is also supported.', 'bluejuice-secure-smtp' ),
			),
			'icloud'       => array(
				'label'        => __( 'iCloud Mail', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp.mail.me.com',
				'port'         => 587,
				'encryption'   => Encryption::StartTls->value,
				'auth'         => array( AuthMethod::Password->value ),
				'default_auth' => AuthMethod::Password->value,
				'help'         => __( 'Use an app-specific password created at account.apple.com. The user name is your full iCloud email address.', 'bluejuice-secure-smtp' ),
			),
			'zoho'         => array(
				'label'        => __( 'Zoho Mail (EU data centre)', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp.zoho.eu',
				'port'         => 465,
				'encryption'   => Encryption::Smtps->value,
				'auth'         => array( AuthMethod::Password->value ),
				'default_auth' => AuthMethod::Password->value,
				'help'         => __( 'If two-factor authentication is on, create an application-specific password in Zoho.', 'bluejuice-secure-smtp' ),
			),
			'yahoo'        => array(
				'label'        => __( 'Yahoo Mail', 'bluejuice-secure-smtp' ),
				'host'         => 'smtp.mail.yahoo.com',
				'port'         => 465,
				'encryption'   => Encryption::Smtps->value,
				'auth'         => array( AuthMethod::Password->value ),
				'default_auth' => AuthMethod::Password->value,
				'help'         => __( 'Generate an app password in your Yahoo account security settings.', 'bluejuice-secure-smtp' ),
			),
		);

		/**
		 * Filters the provider presets.
		 *
		 * @param array $presets Presets keyed by id.
		 */
		return (array) apply_filters( 'bjsmtp_providers', $presets );
	}

	/**
	 * A single preset, falling back to "other".
	 *
	 * @param string $id Preset id.
	 * @return array<string, mixed>
	 */
	public static function get( string $id ): array {
		$all = self::all();

		return $all[ $id ] ?? $all['other'];
	}

	/**
	 * OAuth 2.0 endpoints for an authentication method.
	 *
	 * @param AuthMethod $method OAuth method.
	 * @param string     $tenant Microsoft tenant (common, organizations, consumers, a tenant id or domain).
	 * @return array{authorize_url:string, token_url:string, scope:string, authorize_params:array<string,string>, refresh_sends_scope:bool}
	 */
	public static function oauth_endpoints( AuthMethod $method, string $tenant = 'common' ): array {
		$tenant = '' === $tenant ? 'common' : $tenant;

		$endpoints = match ( $method ) {
			AuthMethod::OAuthMicrosoft => array(
				'authorize_url'       => 'https://login.microsoftonline.com/' . rawurlencode( $tenant ) . '/oauth2/v2.0/authorize',
				'token_url'           => 'https://login.microsoftonline.com/' . rawurlencode( $tenant ) . '/oauth2/v2.0/token',
				'scope'               => 'openid email offline_access https://outlook.office.com/SMTP.Send',
				'authorize_params'    => array(
					'response_mode' => 'query',
					'prompt'        => 'select_account',
				),
				'refresh_sends_scope' => true,
			),
			AuthMethod::OAuthGoogle    => array(
				'authorize_url'       => 'https://accounts.google.com/o/oauth2/v2/auth',
				'token_url'           => 'https://oauth2.googleapis.com/token',
				'scope'               => 'openid email https://mail.google.com/',
				'authorize_params'    => array(
					'access_type' => 'offline',
					'prompt'      => 'consent',
				),
				'refresh_sends_scope' => false,
			),
			default                    => throw new \InvalidArgumentException( 'Not an OAuth method.' ),
		};

		/**
		 * Filters the OAuth 2.0 endpoints. Intended for tests and sovereign clouds.
		 *
		 * @param array      $endpoints Endpoints.
		 * @param AuthMethod $method    Authentication method.
		 * @param string     $tenant    Microsoft tenant.
		 */
		return apply_filters( 'bjsmtp_oauth_endpoints', $endpoints, $method, $tenant );
	}
}
