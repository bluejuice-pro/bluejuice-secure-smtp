<?php
/**
 * Loads the plugin classes and starts the plugin.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/enums.php';
require_once __DIR__ . '/class-crypto.php';
require_once __DIR__ . '/class-providers.php';
require_once __DIR__ . '/class-settings.php';
require_once __DIR__ . '/class-transcript.php';
require_once __DIR__ . '/class-oauth.php';
require_once __DIR__ . '/class-mailer.php';
require_once __DIR__ . '/class-logger.php';
require_once __DIR__ . '/class-auto-updates.php';
require_once __DIR__ . '/class-tester.php';
require_once __DIR__ . '/class-admin.php';
require_once __DIR__ . '/class-plugin.php';

register_activation_hook( BJSMTP_PLUGIN_FILE, array( Plugin::class, 'activate' ) );
register_deactivation_hook( BJSMTP_PLUGIN_FILE, array( Plugin::class, 'deactivate' ) );

Plugin::instance()->boot();
