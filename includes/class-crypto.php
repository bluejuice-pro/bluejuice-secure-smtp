<?php
/**
 * Encryption of secrets stored in the database.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts SMTP passwords, OAuth client secrets and tokens with libsodium
 * (XSalsa20-Poly1305) before they are written to the options table.
 *
 * The key is derived from BJSMTP_ENCRYPTION_KEY when defined in wp-config.php,
 * otherwise from the site's SECURE_AUTH salts. If the salts change, stored
 * secrets can no longer be decrypted and must be entered again.
 */
final class Crypto {

	private const PREFIX = 'bjsmtp:v1:';

	/**
	 * Encrypts a value. Empty strings stay empty.
	 *
	 * @param string $plain Plain text.
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );

		return self::PREFIX . sodium_bin2base64( $nonce . $cipher, SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * Decrypts a value produced by encrypt(). Returns an empty string on failure.
	 *
	 * @param string $stored Stored value.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored || ! str_starts_with( $stored, self::PREFIX ) ) {
			return '';
		}
		try {
			$raw = sodium_base642bin( substr( $stored, strlen( self::PREFIX ) ), SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( \SodiumException ) {
			return '';
		}
		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );

		return false === $plain ? '' : $plain;
	}

	/**
	 * Whether a stored value is an encrypted secret.
	 *
	 * @param string $stored Stored value.
	 */
	public static function is_encrypted( string $stored ): bool {
		return str_starts_with( $stored, self::PREFIX );
	}

	/**
	 * Derives the 32 byte secret key.
	 */
	private static function key(): string {
		$material = defined( 'BJSMTP_ENCRYPTION_KEY' ) && is_string( BJSMTP_ENCRYPTION_KEY ) && '' !== BJSMTP_ENCRYPTION_KEY
			? BJSMTP_ENCRYPTION_KEY
			: wp_salt( 'secure_auth' );

		return hash_hkdf( 'sha256', $material, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'bluejuice-secure-smtp' );
	}
}
