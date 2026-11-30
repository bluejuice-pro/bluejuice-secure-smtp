<?php
/**
 * XOAUTH2 token provider for PHPMailer.
 *
 * Loaded only after WordPress has loaded PHPMailer.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

use PHPMailer\PHPMailer\OAuthTokenProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies an already refreshed access token to PHPMailer.
 */
final class OAuth_Token_Provider implements OAuthTokenProvider {

	/**
	 * Constructor.
	 *
	 * @param string $user         Mailbox address.
	 * @param string $access_token OAuth 2.0 access token.
	 */
	public function __construct(
		private readonly string $user,
		#[\SensitiveParameter] private readonly string $access_token
	) {}

	/**
	 * Base64 encoded XOAUTH2 initial client response.
	 *
	 * @return string
	 */
	#[\Override]
	public function getOauth64() {
		return base64_encode( 'user=' . $this->user . "\001auth=Bearer " . $this->access_token . "\001\001" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by the XOAUTH2 SASL mechanism.
	}
}
