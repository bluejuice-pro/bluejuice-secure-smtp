<?php
/**
 * Plugin settings.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and stores the settings. Any value can be locked by a
 * constant in wp-config.php (see CONSTANTS); secrets are stored encrypted.
 */
final class Settings {

	public const OPTION = 'bjsmtp_settings';
	public const GROUP  = 'bjsmtp_settings_group';

	/**
	 * Settings that can be defined in wp-config.php.
	 */
	public const CONSTANTS = array(
		'host'                => 'BJSMTP_HOST',
		'port'                => 'BJSMTP_PORT',
		'encryption'          => 'BJSMTP_ENCRYPTION',
		'auth'                => 'BJSMTP_AUTH',
		'mechanism'           => 'BJSMTP_AUTH_MECHANISM',
		'username'            => 'BJSMTP_USERNAME',
		'password'            => 'BJSMTP_PASSWORD',
		'oauth_client_id'     => 'BJSMTP_OAUTH_CLIENT_ID',
		'oauth_client_secret' => 'BJSMTP_OAUTH_CLIENT_SECRET',
		'oauth_tenant'        => 'BJSMTP_OAUTH_TENANT',
		'from_email'          => 'BJSMTP_FROM_EMAIL',
		'from_name'           => 'BJSMTP_FROM_NAME',
	);

	/**
	 * Secret settings, stored encrypted.
	 */
	private const SECRETS = array( 'password', 'oauth_client_secret' );

	/**
	 * Cached merged settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'update_option_' . self::OPTION, array( $this, 'flush' ) );
		add_action( 'add_option_' . self::OPTION, array( $this, 'flush' ) );
	}

	/**
	 * Registers the option with the Settings API.
	 */
	public function register_setting(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'provider'            => 'other',
			'host'                => '',
			'port'                => 587,
			'encryption'          => Encryption::StartTls->value,
			'auth'                => AuthMethod::Password->value,
			'mechanism'           => PasswordMechanism::Auto->value,
			'username'            => '',
			'password'            => '',
			'oauth_client_id'     => '',
			'oauth_client_secret' => '',
			'oauth_tenant'        => 'common',
			'from_email'          => '',
			'from_name'           => '',
			'force_from_email'    => true,
			'force_from_name'     => false,
			'return_path'         => true,
			'log_enabled'         => true,
			'log_retention_days'  => 30,
		);
	}

	/**
	 * Clears the cache.
	 */
	public function flush(): void {
		$this->cache = null;
	}

	/**
	 * Stored settings merged with defaults (secrets still encrypted, no constants).
	 *
	 * @return array<string, mixed>
	 */
	public function stored(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			$this->cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}

		return $this->cache;
	}

	/**
	 * Whether a setting is locked by a wp-config.php constant.
	 *
	 * @param string $key Setting key.
	 */
	public function is_constant( string $key ): bool {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}

	/**
	 * Effective value of a non-secret setting.
	 *
	 * @param string $key Setting key.
	 */
	public function get( string $key ): mixed {
		if ( $this->is_constant( $key ) ) {
			return constant( self::CONSTANTS[ $key ] );
		}

		return $this->stored()[ $key ] ?? null;
	}

	/**
	 * Effective, decrypted value of a secret setting.
	 *
	 * @param string $key password or oauth_client_secret.
	 */
	public function secret( string $key ): string {
		if ( $this->is_constant( $key ) ) {
			return (string) constant( self::CONSTANTS[ $key ] );
		}

		return Crypto::decrypt( (string) ( $this->stored()[ $key ] ?? '' ) );
	}

	/**
	 * Whether a secret has a value.
	 *
	 * @param string $key Secret key.
	 */
	public function has_secret( string $key ): bool {
		return '' !== $this->secret( $key );
	}

	/**
	 * Typed accessors.
	 */
	public function host(): string {
		return strtolower( trim( (string) $this->get( 'host' ) ) );
	}

	/**
	 * SMTP port.
	 */
	public function port(): int {
		$port = (int) $this->get( 'port' );

		return ( $port > 0 && $port < 65536 ) ? $port : 587;
	}

	/**
	 * Transport encryption.
	 */
	public function encryption(): Encryption {
		return Encryption::tryFrom( (string) $this->get( 'encryption' ) ) ?? Encryption::StartTls;
	}

	/**
	 * Authentication method.
	 */
	public function auth(): AuthMethod {
		return AuthMethod::tryFrom( (string) $this->get( 'auth' ) ) ?? AuthMethod::Password;
	}

	/**
	 * Password SASL mechanism.
	 */
	public function mechanism(): PasswordMechanism {
		return PasswordMechanism::tryFrom( (string) $this->get( 'mechanism' ) ) ?? PasswordMechanism::Auto;
	}

	/**
	 * SMTP user name / mailbox.
	 */
	public function username(): string {
		return trim( (string) $this->get( 'username' ) );
	}

	/**
	 * Microsoft tenant.
	 */
	public function tenant(): string {
		$tenant = trim( (string) $this->get( 'oauth_tenant' ) );

		return preg_match( '/^[A-Za-z0-9.\-]{1,100}$/', $tenant ) ? $tenant : 'common';
	}

	/**
	 * The From address to use.
	 */
	public function from_email(): string {
		$email = sanitize_email( (string) $this->get( 'from_email' ) );
		if ( '' === $email && is_email( $this->username() ) ) {
			$email = $this->username();
		}

		return $email;
	}

	/**
	 * The From name to use.
	 */
	public function from_name(): string {
		return (string) $this->get( 'from_name' );
	}

	/**
	 * Whether a boolean option is on.
	 *
	 * @param string $key Setting key.
	 */
	public function flag( string $key ): bool {
		return (bool) $this->get( $key );
	}

	/**
	 * Whether the plugin should take over wp_mail(). True as soon as a host is set,
	 * so that an incomplete configuration fails loudly instead of silently
	 * falling back to PHP mail().
	 */
	public function is_enabled(): bool {
		return '' !== $this->host();
	}

	/**
	 * Whether a host is a local address (allowed for unauthenticated relay).
	 *
	 * @param string $host Host name.
	 */
	public static function is_local_host( string $host ): bool {
		return in_array( strtolower( trim( $host, '[] ' ) ), array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Fingerprint of the OAuth configuration; tokens are bound to it.
	 */
	public function oauth_fingerprint(): string {
		return hash(
			'sha256',
			implode( '|', array( $this->auth()->value, (string) $this->get( 'oauth_client_id' ), $this->tenant(), strtolower( $this->username() ) ) )
		);
	}

	/**
	 * Sanitizes and validates submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input ): array {
		$old   = $this->stored();
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$providers       = Providers::all();
		$provider        = sanitize_key( (string) ( $input['provider'] ?? 'other' ) );
		$out['provider'] = isset( $providers[ $provider ] ) ? $provider : 'other';

		$host        = strtolower( trim( (string) ( $input['host'] ?? '' ) ) );
		$out['host'] = (string) preg_replace( '/[^a-z0-9.\-:\[\]]/', '', $host );

		$port        = absint( $input['port'] ?? 587 );
		$out['port'] = ( $port > 0 && $port < 65536 ) ? $port : 587;

		$out['encryption'] = ( Encryption::tryFrom( (string) ( $input['encryption'] ?? '' ) ) ?? Encryption::StartTls )->value;
		$out['auth']       = ( AuthMethod::tryFrom( (string) ( $input['auth'] ?? '' ) ) ?? AuthMethod::Password )->value;
		$out['mechanism']  = ( PasswordMechanism::tryFrom( (string) ( $input['mechanism'] ?? '' ) ) ?? PasswordMechanism::Auto )->value;
		$out['username']   = sanitize_text_field( (string) ( $input['username'] ?? '' ) );

		$out['oauth_client_id'] = sanitize_text_field( (string) ( $input['oauth_client_id'] ?? '' ) );
		$tenant                 = trim( (string) ( $input['oauth_tenant'] ?? 'common' ) );
		$out['oauth_tenant']    = preg_match( '/^[A-Za-z0-9.\-]{1,100}$/', $tenant ) ? $tenant : 'common';

		foreach ( self::SECRETS as $secret ) {
			$out[ $secret ] = $this->sanitize_secret( $input, $old, $secret );
		}

		$out['from_email'] = sanitize_email( (string) ( $input['from_email'] ?? '' ) );
		$out['from_name']  = sanitize_text_field( (string) ( $input['from_name'] ?? '' ) );

		foreach ( array( 'force_from_email', 'force_from_name', 'return_path', 'log_enabled' ) as $flag ) {
			$out[ $flag ] = ! empty( $input[ $flag ] );
		}

		$days                      = absint( $input['log_retention_days'] ?? 30 );
		$out['log_retention_days'] = min( 365, max( 1, $days ) );

		return $this->validate( $out );
	}

	/**
	 * Keeps the stored secret when the field is left empty; encrypts new values.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @param array<string, mixed> $old   Stored settings.
	 * @param string               $key   Secret key.
	 */
	private function sanitize_secret( array $input, array $old, string $key ): string {
		if ( ! empty( $input[ $key . '_clear' ] ) ) {
			return '';
		}
		$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? str_replace( array( "\0", "\r", "\n" ), '', $input[ $key ] ) : '';
		if ( '' === $value ) {
			$previous = (string) ( $old[ $key ] ?? '' );

			return Crypto::is_encrypted( $previous ) ? $previous : '';
		}
		if ( Crypto::is_encrypted( $value ) ) {
			// Already encrypted (programmatic update_option() call).
			return $value;
		}

		return Crypto::encrypt( $value );
	}

	/**
	 * Adds a settings error when running on the settings screen (no-op elsewhere, e.g. WP-CLI).
	 *
	 * @param string $option  Option name.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param string $type    error|warning|success|info.
	 */
	private static function notice( string $option, string $code, string $message, string $type = 'error' ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( $option, $code, $message, $type );
		}
	}

	/**
	 * Enforces the security rules: credentials only over TLS, no-auth only for a local relay.
	 *
	 * @param array<string, mixed> $out Sanitized settings.
	 * @return array<string, mixed>
	 */
	private function validate( array $out ): array {
		$auth       = AuthMethod::from( $out['auth'] );
		$encryption = Encryption::from( $out['encryption'] );
		$is_local   = self::is_local_host( $out['host'] );

		if ( AuthMethod::None === $auth && '' !== $out['host'] && ! $is_local ) {
			$out['auth'] = AuthMethod::Password->value;
			self::notice(
				self::OPTION,
				'bjsmtp_no_auth_remote',
				__( '"No authentication" is only allowed for a local relay (localhost). Authentication was switched to user name and password.', 'bluejuice-secure-smtp' )
			);
			$auth = AuthMethod::Password;
		}

		if ( Encryption::None === $encryption && AuthMethod::None !== $auth ) {
			$out['encryption'] = Encryption::StartTls->value;
			self::notice(
				self::OPTION,
				'bjsmtp_tls_required',
				__( 'Credentials are never sent over an unencrypted connection. Encryption was switched to STARTTLS.', 'bluejuice-secure-smtp' )
			);
		}

		if ( '' !== $out['from_email'] && $auth->is_oauth() && '' !== $out['username'] && strtolower( $out['from_email'] ) !== strtolower( $out['username'] ) ) {
			self::notice(
				self::OPTION,
				'bjsmtp_from_mismatch',
				__( 'The From address differs from the mailbox. Microsoft and Google only allow it if the mailbox has "Send as" permission for that address.', 'bluejuice-secure-smtp' ),
				'warning'
			);
		}

		return $out;
	}
}
