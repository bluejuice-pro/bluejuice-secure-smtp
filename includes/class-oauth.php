<?php
/**
 * OAuth 2.0 (XOAUTH2) for Microsoft and Google.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Authorization code flow with PKCE. The site owner registers their own app
 * in Microsoft Entra ID or Google Cloud; no Bluejuice server is involved.
 *
 * The redirect URI is wp-admin/admin-post.php without query arguments, so it
 * can be registered as-is with both providers and runs with the admin's session.
 */
final class OAuth {

	public const OPTION       = 'bjsmtp_oauth';
	public const STATE_PREFIX = 'bjsmtp_';
	private const STATE_TTL   = 15 * MINUTE_IN_SECONDS;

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
		add_action( 'admin_post_bjsmtp_oauth_start', array( $this, 'handle_start' ) );
		add_action( 'admin_post_bjsmtp_oauth_disconnect', array( $this, 'handle_disconnect' ) );
		// The provider redirects back to admin-post.php without an "action" argument.
		add_action( 'admin_post', array( $this, 'handle_callback' ) );
		add_action( 'admin_post_nopriv', array( $this, 'handle_callback' ) );
	}

	/**
	 * The redirect URI to register with the provider.
	 */
	public function redirect_uri(): string {
		return admin_url( 'admin-post.php' );
	}

	/**
	 * Starts the authorization: redirects the admin to Microsoft or Google.
	 */
	public function handle_start(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_oauth_start' );

		$method = $this->settings->auth();
		if ( ! $method->is_oauth() ) {
			$this->back( 'oauth_not_selected' );
		}
		if ( '' === (string) $this->settings->get( 'oauth_client_id' ) || ! $this->settings->has_secret( 'oauth_client_secret' ) || '' === $this->settings->username() ) {
			$this->back( 'oauth_missing_client' );
		}

		$state     = self::STATE_PREFIX . bin2hex( random_bytes( 24 ) );
		$verifier  = self::base64url( random_bytes( 48 ) );
		$challenge = self::base64url( hash( 'sha256', $verifier, true ) );

		set_transient(
			$this->state_key( $state ),
			array(
				'user_id'     => get_current_user_id(),
				'verifier'    => $verifier,
				'fingerprint' => $this->settings->oauth_fingerprint(),
			),
			self::STATE_TTL
		);

		$endpoints = Providers::oauth_endpoints( $method, $this->settings->tenant() );
		$params    = array_merge(
			array(
				'client_id'             => (string) $this->settings->get( 'oauth_client_id' ),
				'response_type'         => 'code',
				'redirect_uri'          => $this->redirect_uri(),
				'scope'                 => $endpoints['scope'],
				'state'                 => $state,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'login_hint'            => $this->settings->username(),
			),
			$endpoints['authorize_params']
		);

		$url  = $endpoints['authorize_url'] . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		$host = (string) wp_parse_url( $endpoints['authorize_url'], PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static fn( array $hosts ): array => array_merge( $hosts, array( $host ) )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Handles the redirect back from the provider.
	 */
	public function handle_callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The single-use OAuth "state" value is the CSRF token here and is verified below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( ! str_starts_with( $state, self::STATE_PREFIX ) ) {
			return; // Not our callback.
		}
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Your WordPress session has expired. Log in and connect the mailbox again.', 'bluejuice-secure-smtp' ), 401 );
		}

		$key     = $this->state_key( $state );
		$pending = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $pending ) || (int) ( $pending['user_id'] ?? 0 ) !== get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			$this->back( 'oauth_state' );
		}
		if ( ( $pending['fingerprint'] ?? '' ) !== $this->settings->oauth_fingerprint() ) {
			$this->back( 'oauth_changed' );
		}

		if ( isset( $_GET['error'] ) ) {
			$error = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			$desc  = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
			$this->save_error( trim( $error . ' ' . $desc ) );
			$this->back( 'oauth_denied' );
		}

		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $code ) {
			$this->back( 'oauth_state' );
		}

		$result = $this->token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => $this->redirect_uri(),
				'code_verifier' => (string) $pending['verifier'],
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->save_error( $result->get_error_message() );
			$this->back( 'oauth_failed' );
		}
		if ( empty( $result['refresh_token'] ) ) {
			$this->save_error( __( 'The provider did not return a refresh token. Remove the app from your account\'s connected apps and connect again.', 'bluejuice-secure-smtp' ) );
			$this->back( 'oauth_failed' );
		}

		$account = self::account_from_id_token( (string) ( $result['id_token'] ?? '' ) );
		$this->store(
			array(
				'fingerprint'   => $this->settings->oauth_fingerprint(),
				'refresh_token' => Crypto::encrypt( (string) $result['refresh_token'] ),
				'access_token'  => Crypto::encrypt( (string) $result['access_token'] ),
				'expires_at'    => time() + max( 60, (int) ( $result['expires_in'] ?? 3600 ) ),
				'connected_at'  => time(),
				'account'       => $account,
				'last_error'    => '',
				'reconnect'     => false,
			)
		);

		$mismatch = '' !== $account && strtolower( $account ) !== strtolower( $this->settings->username() );
		$this->back( $mismatch ? 'oauth_connected_mismatch' : 'oauth_connected' );
	}

	/**
	 * Removes the stored tokens.
	 */
	public function handle_disconnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_oauth_disconnect' );
		delete_option( self::OPTION );
		$this->back( 'oauth_disconnected' );
	}

	/**
	 * Returns a valid access token, refreshing it when needed.
	 *
	 * @return string|WP_Error
	 */
	public function get_access_token(): string|WP_Error {
		$data = $this->load();
		if ( ! $this->is_connected( $data ) ) {
			return new WP_Error( 'bjsmtp_oauth_not_connected', __( 'The mailbox is not connected with OAuth 2.0. Open Settings → Bluejuice Secure SMTP and click "Connect".', 'bluejuice-secure-smtp' ) );
		}
		if ( ! empty( $data['reconnect'] ) ) {
			return new WP_Error( 'bjsmtp_oauth_reconnect', __( 'The OAuth 2.0 connection was revoked or expired. Connect the mailbox again.', 'bluejuice-secure-smtp' ) );
		}

		$access = Crypto::decrypt( (string) ( $data['access_token'] ?? '' ) );
		if ( '' !== $access && (int) ( $data['expires_at'] ?? 0 ) - 120 > time() ) {
			return $access;
		}

		$refresh = Crypto::decrypt( (string) ( $data['refresh_token'] ?? '' ) );
		if ( '' === $refresh ) {
			return new WP_Error( 'bjsmtp_oauth_reconnect', __( 'The stored refresh token cannot be read (were the WordPress salts changed?). Connect the mailbox again.', 'bluejuice-secure-smtp' ) );
		}

		$result = $this->token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);

		if ( is_wp_error( $result ) ) {
			$data['last_error'] = $result->get_error_message();
			if ( 'bjsmtp_oauth_invalid_grant' === $result->get_error_code() ) {
				$data['reconnect'] = true;
			}
			$this->store( $data );

			return $result;
		}

		$data['access_token'] = Crypto::encrypt( (string) $result['access_token'] );
		$data['expires_at']   = time() + max( 60, (int) ( $result['expires_in'] ?? 3600 ) );
		$data['last_error']   = '';
		if ( ! empty( $result['refresh_token'] ) ) {
			// Microsoft rotates refresh tokens.
			$data['refresh_token'] = Crypto::encrypt( (string) $result['refresh_token'] );
		}
		$this->store( $data );

		return (string) $result['access_token'];
	}

	/**
	 * Connection status for the settings screen.
	 *
	 * @return array{connected:bool, reconnect:bool, account:string, connected_at:int, expires_at:int, last_error:string}
	 */
	public function status(): array {
		$data      = $this->load();
		$connected = $this->is_connected( $data );

		return array(
			'connected'    => $connected,
			'reconnect'    => $connected && ! empty( $data['reconnect'] ),
			'account'      => $connected ? (string) ( $data['account'] ?? '' ) : '',
			'connected_at' => $connected ? (int) ( $data['connected_at'] ?? 0 ) : 0,
			'expires_at'   => $connected ? (int) ( $data['expires_at'] ?? 0 ) : 0,
			'last_error'   => (string) ( $data['last_error'] ?? '' ),
		);
	}

	/**
	 * Whether token data belongs to the current OAuth configuration.
	 *
	 * @param array<string, mixed>|null $data Token data.
	 */
	private function is_connected( ?array $data ): bool {
		return null !== $data
			&& ! empty( $data['refresh_token'] )
			&& hash_equals( $this->settings->oauth_fingerprint(), (string) ( $data['fingerprint'] ?? '' ) );
	}

	/**
	 * Calls the token endpoint.
	 *
	 * @param array<string, string> $params Grant parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	private function token_request( array $params ): array|WP_Error {
		$method    = $this->settings->auth();
		$endpoints = Providers::oauth_endpoints( $method, $this->settings->tenant() );

		$body = array_merge(
			$params,
			array(
				'client_id'     => (string) $this->settings->get( 'oauth_client_id' ),
				'client_secret' => $this->settings->secret( 'oauth_client_secret' ),
			)
		);
		if ( 'refresh_token' === $params['grant_type'] && $endpoints['refresh_sends_scope'] ) {
			$body['scope'] = $endpoints['scope'];
		}

		$response = wp_remote_post(
			$endpoints['token_url'],
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bjsmtp_oauth_http', $response->get_error_message() );
		}

		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( ! is_array( $json ) ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'bjsmtp_oauth_http', sprintf( __( 'Unexpected response from the token endpoint (HTTP %d).', 'bluejuice-secure-smtp' ), $code ) );
		}
		if ( isset( $json['error'] ) ) {
			$message = trim( (string) $json['error'] . ': ' . (string) ( $json['error_description'] ?? '' ), ': ' );
			$error   = 'invalid_grant' === $json['error'] ? 'bjsmtp_oauth_invalid_grant' : 'bjsmtp_oauth_error';

			return new WP_Error( $error, $message );
		}
		if ( $code >= 400 || empty( $json['access_token'] ) ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'bjsmtp_oauth_http', sprintf( __( 'The token endpoint did not return an access token (HTTP %d).', 'bluejuice-secure-smtp' ), $code ) );
		}

		return $json;
	}

	/**
	 * Extracts the signed-in address from an ID token received directly from the
	 * token endpoint over TLS (OpenID Connect Core 1.0, section 3.1.3.7).
	 *
	 * @param string $id_token JWT.
	 */
	private static function account_from_id_token( string $id_token ): string {
		$parts = explode( '.', $id_token );
		if ( 3 !== count( $parts ) ) {
			return '';
		}
		$payload = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a JWT payload.
		if ( ! is_array( $payload ) ) {
			return '';
		}
		foreach ( array( 'email', 'preferred_username', 'upn' ) as $claim ) {
			if ( ! empty( $payload[ $claim ] ) && is_string( $payload[ $claim ] ) ) {
				return sanitize_text_field( $payload[ $claim ] );
			}
		}

		return '';
	}

	/**
	 * Records an error without touching the tokens.
	 *
	 * @param string $message Error message.
	 */
	private function save_error( string $message ): void {
		$data               = $this->load() ?? array();
		$data['last_error'] = sanitize_text_field( $message );
		$this->store( $data );
	}

	/**
	 * Loads the token data.
	 *
	 * @return array<string, mixed>|null
	 */
	private function load(): ?array {
		$data = get_option( self::OPTION, null );

		return is_array( $data ) && array() !== $data ? $data : null;
	}

	/**
	 * Stores the token data (not autoloaded).
	 *
	 * @param array<string, mixed> $data Token data.
	 */
	private function store( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Transient key for a state value.
	 *
	 * @param string $state State.
	 */
	private function state_key( string $state ): string {
		return 'bjsmtp_st_' . substr( hash( 'sha256', $state ), 0, 32 );
	}

	/**
	 * Redirects back to the settings screen with a notice code and stops.
	 *
	 * @param string $notice Notice code.
	 */
	private function back( string $notice ): never {
		wp_safe_redirect( Admin::page_url( 'settings', array( 'bjsmtp_notice' => $notice ) ) );
		exit;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 */
	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE requires base64url.
	}
}
