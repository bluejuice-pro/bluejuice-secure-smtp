<?php
/**
 * SMTP conversation recorder.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Collects PHPMailer debug output for the connection test and removes every
 * credential from it: the client lines of an AUTH exchange, plus any literal
 * or base64 occurrence of the known secrets.
 */
final class Transcript {

	/**
	 * Recorded lines.
	 *
	 * @var list<string>
	 */
	private array $lines = array();

	/**
	 * Whether an AUTH exchange is in progress.
	 */
	private bool $in_auth = false;

	/**
	 * Strings that must never appear in the output.
	 *
	 * @var list<string>
	 */
	private array $secrets = array();

	/**
	 * Registers a secret to mask (the plain value and its base64 forms).
	 *
	 * @param string $secret Secret value.
	 */
	public function add_secret( string $secret ): void {
		if ( strlen( $secret ) < 4 ) {
			return;
		}
		$this->secrets[] = $secret;
		$this->secrets[] = base64_encode( $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Needed to mask the SMTP AUTH encoding of the secret.
	}

	/**
	 * PHPMailer Debugoutput callback.
	 *
	 * @param string $line  Debug line.
	 * @param int    $level Debug level.
	 */
	public function record( string $line, int $level = 0 ): void {
		unset( $level );
		// PHPMailer dumps the whole TLS context here; keep only host, port and timeout.
		$line = (string) preg_replace( '/^(Connection: opening to [^,]+, timeout=\d+).*$/s', '$1', ltrim( $line ) );
		foreach ( preg_split( '/\R/', rtrim( $line ) ) ?: array() as $single ) {
			if ( '' !== trim( $single ) ) {
				$this->lines[] = $this->redact( $single );
			}
		}
	}

	/**
	 * Adds a plugin generated note.
	 *
	 * @param string $note Note text.
	 */
	public function note( string $note ): void {
		$this->lines[] = '# ' . $note;
	}

	/**
	 * Returns the redacted transcript.
	 *
	 * @return list<string>
	 */
	public function lines(): array {
		return $this->lines;
	}

	/**
	 * Redacts one line.
	 *
	 * @param string $line Debug line.
	 */
	private function redact( string $line ): string {
		$is_client = str_contains( $line, 'CLIENT -> SERVER:' );
		$is_server = str_contains( $line, 'SERVER -> CLIENT:' );

		if ( $is_client ) {
			$payload = trim( substr( $line, (int) strpos( $line, 'CLIENT -> SERVER:' ) + 17 ) );
			if ( preg_match( '/^AUTH\s+(\S+)(\s+\S+)?/i', $payload, $m ) ) {
				$this->in_auth = true;
				$line          = 'CLIENT -> SERVER: AUTH ' . strtoupper( $m[1] ) . ( isset( $m[2] ) ? ' [hidden]' : '' );
			} elseif ( $this->in_auth ) {
				$line = 'CLIENT -> SERVER: [credentials hidden]';
			}
		} elseif ( $is_server && $this->in_auth && preg_match( '/SERVER -> CLIENT:\s*(\d{3})/', $line, $m ) && '334' !== $m[1] ) {
			$this->in_auth = false;
		}

		foreach ( $this->secrets as $secret ) {
			$line = str_replace( $secret, '[hidden]', $line );
		}

		return $line;
	}
}
