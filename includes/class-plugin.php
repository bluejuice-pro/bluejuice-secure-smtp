<?php
/**
 * Plugin container.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services and registers their hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 */
	private static ?Plugin $instance = null;

	public readonly Settings $settings;
	public readonly OAuth $oauth;
	public readonly Mailer $mailer;
	public readonly Logger $logger;
	public readonly Tester $tester;
	public readonly Auto_Updates $auto_updates;
	public readonly Admin $admin;

	/**
	 * Builds the object graph.
	 */
	private function __construct() {
		$this->settings     = new Settings();
		$this->oauth        = new OAuth( $this->settings );
		$this->mailer       = new Mailer( $this->settings, $this->oauth );
		$this->logger       = new Logger( $this->settings );
		$this->tester       = new Tester( $this->settings, $this->mailer );
		$this->auto_updates = new Auto_Updates();
		$this->admin        = new Admin( $this->settings, $this->oauth, $this->logger );
	}

	/**
	 * Returns the instance.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Registers all hooks.
	 */
	public function boot(): void {
		$this->settings->register();
		$this->mailer->register();
		$this->logger->register();
		add_action( 'init', array( $this, 'load_bundled_translations' ) );

		if ( is_admin() ) {
			$this->oauth->register();
			$this->tester->register();
			$this->auto_updates->register();
			$this->admin->register();
		}
	}

	/**
	 * Loads the translations shipped with the plugin when WordPress.org has not
	 * installed a language pack for the current locale (language packs win).
	 */
	public function load_bundled_translations(): void {
		$domain = 'bluejuice-secure-smtp';
		$locale = determine_locale();
		if ( is_textdomain_loaded( $domain ) || is_readable( WP_LANG_DIR . "/plugins/{$domain}-{$locale}.mo" ) || is_readable( WP_LANG_DIR . "/plugins/{$domain}-{$locale}.l10n.php" ) ) {
			return;
		}
		$mofile = BJSMTP_PLUGIN_DIR . "languages/{$domain}-{$locale}.mo";
		if ( is_readable( $mofile ) ) {
			load_textdomain( $domain, $mofile, $locale );
		}
	}

	/**
	 * Activation: create the log table and schedule cleanup.
	 */
	public static function activate(): void {
		Logger::install();
		Logger::schedule();
	}

	/**
	 * Deactivation: remove the cron event. Settings stay until uninstall.
	 */
	public static function deactivate(): void {
		Logger::unschedule();
	}
}
