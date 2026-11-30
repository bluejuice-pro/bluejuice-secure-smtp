<?php
/**
 * Settings screen.
 *
 * @package BluejuiceSecureSmtp
 */

declare( strict_types=1 );

namespace Bluejuice\SecureSmtp;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Bluejuice Secure SMTP with the tabs Settings, Test, Log and Status.
 */
final class Admin {

	public const PAGE             = 'bluejuice-secure-smtp';
	public const DISMISSED_OPTION = 'bjsmtp_welcome_dismissed';
	private const PER_PAGE        = 50;

	/**
	 * Page hook suffix.
	 */
	private string $hook = '';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param OAuth    $oauth    OAuth.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly OAuth $oauth,
		private readonly Logger $logger
	) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );
		add_action( 'admin_post_bjsmtp_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_bjsmtp_dismiss', array( $this, 'handle_dismiss' ) );
		add_filter( 'plugin_action_links_' . Auto_Updates::basename(), array( $this, 'action_links' ) );
	}

	/**
	 * URL of a tab.
	 *
	 * @param string               $tab  Tab id.
	 * @param array<string, mixed> $args Extra query arguments.
	 */
	public static function page_url( string $tab = 'settings', array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Adds the menu entry.
	 */
	public function menu(): void {
		$this->hook = (string) add_options_page(
			__( 'Bluejuice Secure SMTP', 'bluejuice-secure-smtp' ),
			__( 'Secure SMTP', 'bluejuice-secure-smtp' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Settings', 'bluejuice-secure-smtp' ) )
		);

		return $links;
	}

	/**
	 * Enqueues CSS/JS on the plugin screen only.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function assets( $hook_suffix ): void {
		if ( $hook_suffix !== $this->hook ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		wp_enqueue_style( 'bjsmtp-admin', BJSMTP_PLUGIN_URL . "assets/css/admin{$suffix}.css", array(), BJSMTP_PLUGIN_VERSION );
		wp_enqueue_script(
			'bjsmtp-admin',
			BJSMTP_PLUGIN_URL . "assets/js/admin{$suffix}.js",
			array(),
			BJSMTP_PLUGIN_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			'bjsmtp-admin',
			'window.bjsmtpAdmin = ' . wp_json_encode(
				array(
					'providers' => Providers::all(),
					'copied'    => __( 'Copied', 'bluejuice-secure-smtp' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Suggested privacy policy text.
	 */
	public function privacy_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Bluejuice Secure SMTP', 'bluejuice-secure-smtp' ),
			wp_kses_post(
				wpautop(
					__( 'Emails sent by this site are delivered through the SMTP server configured by the site administrator. For troubleshooting, the site keeps a delivery log with the date, recipients, subject and delivery status of each email for a limited time (30 days by default). Message contents are not stored.', 'bluejuice-secure-smtp' )
				)
			)
		);
	}

	/**
	 * Admin notices outside of the plugin screen.
	 */
	public function notices(): void {
		$screen = get_current_screen();
		if ( null === $screen || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$on_plugins = 'plugins' === $screen->id;
		$on_page    = $screen->id === $this->hook;
		if ( ! $on_plugins && ! $on_page ) {
			return;
		}

		$status = get_option( Mailer::STATUS_OPTION );
		if ( $this->settings->is_enabled() && is_array( $status ) && 'failed' === ( $status['status'] ?? '' ) ) {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Bluejuice Secure SMTP: the last email could not be delivered.', 'bluejuice-secure-smtp' ),
				esc_html( (string) ( $status['message'] ?? '' ) ),
				esc_url( self::page_url( 'log' ) ),
				esc_html__( 'Open the log', 'bluejuice-secure-smtp' )
			);
		}

		$oauth = $this->oauth->status();
		if ( $this->settings->auth()->is_oauth() && $oauth['reconnect'] ) {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Bluejuice Secure SMTP:', 'bluejuice-secure-smtp' ),
				esc_html__( 'the OAuth 2.0 connection must be renewed, otherwise no email can be sent.', 'bluejuice-secure-smtp' ),
				esc_url( self::page_url() ),
				esc_html__( 'Reconnect', 'bluejuice-secure-smtp' )
			);
		}

		if ( $on_plugins && ! get_option( self::DISMISSED_OPTION ) && ! Auto_Updates::is_enabled() ) {
			$this->welcome_notice();
		}
	}

	/**
	 * First-run notice offering configuration and automatic updates.
	 */
	private function welcome_notice(): void {
		?>
		<div class="notice notice-info bjsmtp-welcome">
			<p>
				<strong><?php esc_html_e( 'Bluejuice Secure SMTP is active.', 'bluejuice-secure-smtp' ); ?></strong>
				<?php esc_html_e( 'Connect your mail server and, if you like, let WordPress install updates of this plugin automatically.', 'bluejuice-secure-smtp' ); ?>
			</p>
			<div class="bjsmtp-actions">
				<a class="button button-primary" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Configure', 'bluejuice-secure-smtp' ); ?></a>
				<?php if ( Auto_Updates::is_available() && Auto_Updates::current_user_can_manage() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bjsmtp-inline-form">
						<?php wp_nonce_field( 'bjsmtp_auto_updates' ); ?>
						<input type="hidden" name="action" value="bjsmtp_auto_updates">
						<input type="hidden" name="enable" value="1">
						<input type="hidden" name="redirect" value="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Enable automatic updates', 'bluejuice-secure-smtp' ); ?></button>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bjsmtp-inline-form">
					<?php wp_nonce_field( 'bjsmtp_dismiss' ); ?>
					<input type="hidden" name="action" value="bjsmtp_dismiss">
					<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'bluejuice-secure-smtp' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Dismisses the welcome notice.
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_dismiss' );
		update_option( self::DISMISSED_OPTION, true, false );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Clears the log.
	 */
	public function handle_clear_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bluejuice-secure-smtp' ), 403 );
		}
		check_admin_referer( 'bjsmtp_clear_log' );
		$this->logger->clear();
		wp_safe_redirect( self::page_url( 'log', array( 'bjsmtp_notice' => 'log_cleared' ) ) );
		exit;
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'settings' => __( 'Settings', 'bluejuice-secure-smtp' ),
			'test'     => __( 'Test', 'bluejuice-secure-smtp' ),
			'log'      => __( 'Log', 'bluejuice-secure-smtp' ),
			'status'   => __( 'Status', 'bluejuice-secure-smtp' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'settings';
		?>
		<div class="wrap bjsmtp-wrap">
			<h1><?php esc_html_e( 'Bluejuice Secure SMTP', 'bluejuice-secure-smtp' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secondary menu', 'bluejuice-secure-smtp' ); ?>">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $id ) ); ?>" class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $id === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			$this->page_notice();
			match ( $tab ) {
				'test'   => $this->render_test(),
				'log'    => $this->render_log(),
				'status' => $this->render_status(),
				default  => $this->render_settings(),
			};
		?>
		</div>
		<?php
	}

	/**
	 * Notice passed via the bjsmtp_notice query argument.
	 */
	private function page_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; the value is matched against a fixed list.
		$code = isset( $_GET['bjsmtp_notice'] ) ? sanitize_key( wp_unslash( $_GET['bjsmtp_notice'] ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$oauth = $this->oauth->status();
		$error = $oauth['last_error'];

		$notices = array(
			'oauth_connected'          => array( 'success', __( 'The mailbox is connected. Send a test email to confirm.', 'bluejuice-secure-smtp' ) ),
			'oauth_connected_mismatch' => array(
				'warning',
				sprintf(
					/* translators: 1: signed-in account, 2: mailbox address from the settings. */
					__( 'Connected, but you signed in as %1$s while the mailbox in the settings is %2$s. Sending will fail unless that account may send as this mailbox.', 'bluejuice-secure-smtp' ),
					$oauth['account'],
					$this->settings->username()
				),
			),
			'oauth_disconnected'       => array( 'success', __( 'The OAuth 2.0 connection was removed.', 'bluejuice-secure-smtp' ) ),
			/* translators: %s: error returned by the provider. */
			'oauth_denied'             => array( 'error', sprintf( __( 'Authorization was cancelled or denied: %s', 'bluejuice-secure-smtp' ), $error ) ),
			/* translators: %s: error message. */
			'oauth_failed'             => array( 'error', sprintf( __( 'Connecting the mailbox failed: %s', 'bluejuice-secure-smtp' ), $error ) ),
			'oauth_state'              => array( 'error', __( 'The authorization request expired or was started in another browser session. Please try again.', 'bluejuice-secure-smtp' ) ),
			'oauth_changed'            => array( 'error', __( 'The OAuth settings changed during authorization. Save the settings and connect again.', 'bluejuice-secure-smtp' ) ),
			'oauth_missing_client'     => array( 'error', __( 'Save the mailbox address, client ID and client secret before connecting.', 'bluejuice-secure-smtp' ) ),
			'oauth_not_selected'       => array( 'error', __( 'Select an OAuth 2.0 authentication method and save the settings first.', 'bluejuice-secure-smtp' ) ),
			'log_cleared'              => array( 'success', __( 'The log was cleared.', 'bluejuice-secure-smtp' ) ),
			'autoupdate_on'            => array( 'success', __( 'Automatic updates are enabled for Bluejuice Secure SMTP.', 'bluejuice-secure-smtp' ) ),
			'autoupdate_off'           => array( 'success', __( 'Automatic updates are disabled for Bluejuice Secure SMTP.', 'bluejuice-secure-smtp' ) ),
		);
		if ( ! isset( $notices[ $code ] ) ) {
			return;
		}
		[ $type, $message ] = $notices[ $code ];
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * Settings tab.
	 */
	private function render_settings(): void {
		$s        = $this->settings;
		$stored   = $s->stored();
		$provider = (string) $stored['provider'];
		$auth     = $s->auth();
		$preset   = Providers::get( $provider );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" class="bjsmtp-settings" autocomplete="off">
			<?php settings_fields( Settings::GROUP ); ?>

			<h2><?php esc_html_e( 'Mail server', 'bluejuice-secure-smtp' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="bjsmtp-provider"><?php esc_html_e( 'Provider', 'bluejuice-secure-smtp' ); ?></label></th>
					<td>
						<select id="bjsmtp-provider" name="<?php echo esc_attr( Settings::OPTION ); ?>[provider]">
							<?php foreach ( Providers::all() as $id => $p ) : ?>
								<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $provider, $id ); ?>><?php echo esc_html( (string) $p['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description" id="bjsmtp-provider-help"><?php echo esc_html( (string) $preset['help'] ); ?></p>
					</td>
				</tr>
				<?php
				$this->text_row( 'host', __( 'SMTP host', 'bluejuice-secure-smtp' ), 'text', 'smtp.example.com' );
				$this->text_row( 'port', __( 'Port', 'bluejuice-secure-smtp' ), 'number' );
				?>
				<tr>
					<th scope="row"><label for="bjsmtp-encryption"><?php esc_html_e( 'Encryption', 'bluejuice-secure-smtp' ); ?></label></th>
					<td>
						<select id="bjsmtp-encryption" name="<?php echo esc_attr( Settings::OPTION ); ?>[encryption]" <?php disabled( $s->is_constant( 'encryption' ) ); ?>>
							<?php foreach ( Encryption::cases() as $case ) : ?>
								<option value="<?php echo esc_attr( $case->value ); ?>" <?php selected( $s->encryption()->value, $case->value ); ?>><?php echo esc_html( $case->label() ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $this->constant_note( 'encryption' ); ?>
						<p class="description"><?php esc_html_e( 'Only TLS 1.2 and TLS 1.3 are accepted and the server certificate is always verified.', 'bluejuice-secure-smtp' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Authentication', 'bluejuice-secure-smtp' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Method', 'bluejuice-secure-smtp' ); ?></th>
					<td>
						<fieldset id="bjsmtp-auth" <?php disabled( $s->is_constant( 'auth' ) ); ?>>
							<legend class="screen-reader-text"><?php esc_html_e( 'Method', 'bluejuice-secure-smtp' ); ?></legend>
							<?php foreach ( AuthMethod::cases() as $case ) : ?>
								<label class="bjsmtp-auth-option" data-auth="<?php echo esc_attr( $case->value ); ?>">
									<input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[auth]" value="<?php echo esc_attr( $case->value ); ?>" <?php checked( $auth->value, $case->value ); ?>>
									<?php echo esc_html( $case->label() ); ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
						<?php $this->constant_note( 'auth' ); ?>
						<p class="description"><?php esc_html_e( 'CRAM-MD5 and DIGEST-MD5 are never used. Passwords and tokens are sent only inside an encrypted TLS connection.', 'bluejuice-secure-smtp' ); ?></p>
					</td>
				</tr>
				<?php $this->text_row( 'username', __( 'User name / mailbox', 'bluejuice-secure-smtp' ), 'text', 'name@example.com', 'bjsmtp-auth-password bjsmtp-auth-oauth' ); ?>
				<?php $this->secret_row( 'password', __( 'Password', 'bluejuice-secure-smtp' ), 'bjsmtp-auth-password' ); ?>
				<tr class="bjsmtp-auth-password">
					<th scope="row"><label for="bjsmtp-mechanism"><?php esc_html_e( 'Mechanism', 'bluejuice-secure-smtp' ); ?></label></th>
					<td>
						<select id="bjsmtp-mechanism" name="<?php echo esc_attr( Settings::OPTION ); ?>[mechanism]" <?php disabled( $s->is_constant( 'mechanism' ) ); ?>>
							<?php foreach ( PasswordMechanism::cases() as $case ) : ?>
								<option value="<?php echo esc_attr( $case->value ); ?>" <?php selected( $s->mechanism()->value, $case->value ); ?>><?php echo esc_html( $case->label() ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $this->constant_note( 'mechanism' ); ?>
					</td>
				</tr>
				<?php
				$this->text_row( 'oauth_client_id', __( 'Client ID', 'bluejuice-secure-smtp' ), 'text', '', 'bjsmtp-auth-oauth' );
				$this->secret_row( 'oauth_client_secret', __( 'Client secret', 'bluejuice-secure-smtp' ), 'bjsmtp-auth-oauth' );
				$this->text_row( 'oauth_tenant', __( 'Tenant', 'bluejuice-secure-smtp' ), 'text', 'common', 'bjsmtp-auth-oauth bjsmtp-auth-microsoft', __( 'common, organizations, consumers, or your directory (tenant) ID.', 'bluejuice-secure-smtp' ) );
				?>
				<tr class="bjsmtp-auth-oauth">
					<th scope="row"><label for="bjsmtp-redirect-uri"><?php esc_html_e( 'Redirect URI', 'bluejuice-secure-smtp' ); ?></label></th>
					<td>
						<input type="text" id="bjsmtp-redirect-uri" class="regular-text code" readonly value="<?php echo esc_attr( $this->oauth->redirect_uri() ); ?>">
						<button type="button" class="button" data-bjsmtp-copy="#bjsmtp-redirect-uri"><?php esc_html_e( 'Copy', 'bluejuice-secure-smtp' ); ?></button>
						<p class="description"><?php esc_html_e( 'Register exactly this address as a "Web" redirect URI in your app registration.', 'bluejuice-secure-smtp' ); ?></p>
					</td>
				</tr>
				<tr class="bjsmtp-auth-oauth">
					<th scope="row"><?php esc_html_e( 'Connection', 'bluejuice-secure-smtp' ); ?></th>
					<td><?php $this->oauth_status(); ?></td>
				</tr>
			</table>
			<div class="bjsmtp-auth-oauth"><?php $this->oauth_help(); ?></div>

			<h2><?php esc_html_e( 'Sender', 'bluejuice-secure-smtp' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				$this->text_row( 'from_email', __( 'From email', 'bluejuice-secure-smtp' ), 'email', $s->username(), '', __( 'Leave empty to use the mailbox address. Most providers reject other addresses unless the mailbox may send as them.', 'bluejuice-secure-smtp' ) );
				$this->checkbox_row( 'force_from_email', __( 'Force From email', 'bluejuice-secure-smtp' ), __( 'Use this address for all emails, even if another plugin sets a different one.', 'bluejuice-secure-smtp' ) );
				$this->text_row( 'from_name', __( 'From name', 'bluejuice-secure-smtp' ), 'text', get_bloginfo( 'name' ) );
				$this->checkbox_row( 'force_from_name', __( 'Force From name', 'bluejuice-secure-smtp' ), __( 'Use this name for all emails.', 'bluejuice-secure-smtp' ) );
				$this->checkbox_row( 'return_path', __( 'Return-Path', 'bluejuice-secure-smtp' ), __( 'Set the Return-Path (envelope sender) to the From address, so bounces reach the mailbox.', 'bluejuice-secure-smtp' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Log', 'bluejuice-secure-smtp' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				$this->checkbox_row( 'log_enabled', __( 'Delivery log', 'bluejuice-secure-smtp' ), __( 'Keep date, recipients, subject and status of each email. Message contents are never stored.', 'bluejuice-secure-smtp' ) );
				$this->text_row( 'log_retention_days', __( 'Keep log for (days)', 'bluejuice-secure-smtp' ), 'number' );
				?>
			</table>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Text/number/email input row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Label.
	 * @param string $type        Input type.
	 * @param string $placeholder Placeholder.
	 * @param string $row_class   Row CSS classes.
	 * @param string $help        Description.
	 */
	private function text_row( string $key, string $label, string $type = 'text', string $placeholder = '', string $row_class = '', string $help = '' ): void {
		$id     = 'bjsmtp-' . str_replace( '_', '-', $key );
		$locked = $this->settings->is_constant( $key );
		$value  = (string) $this->settings->get( $key );
		$class  = 'number' === $type ? 'small-text' : 'regular-text';
		?>
		<tr class="<?php echo esc_attr( $row_class ); ?>">
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" class="<?php echo esc_attr( $class ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" <?php disabled( $locked ); ?> <?php echo 'number' === $type ? 'min="1"' : ''; ?> spellcheck="false">
				<?php $this->constant_note( $key ); ?>
				<?php if ( '' !== $help ) : ?>
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Password input row. The stored value is never printed.
	 *
	 * @param string $key       Secret key.
	 * @param string $label     Label.
	 * @param string $row_class Row CSS classes.
	 */
	private function secret_row( string $key, string $label, string $row_class ): void {
		$id     = 'bjsmtp-' . str_replace( '_', '-', $key );
		$locked = $this->settings->is_constant( $key );
		$saved  = $this->settings->has_secret( $key );
		$name   = Settings::OPTION . '[' . $key . ']';
		?>
		<tr class="<?php echo esc_attr( $row_class ); ?>">
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="password" id="<?php echo esc_attr( $id ); ?>" class="regular-text" name="<?php echo esc_attr( $name ); ?>" value="" autocomplete="new-password" <?php disabled( $locked ); ?> placeholder="<?php echo $saved ? esc_attr__( 'Saved – leave empty to keep', 'bluejuice-secure-smtp' ) : ''; ?>">
				<?php $this->constant_note( $key ); ?>
				<?php if ( $saved && ! $locked ) : ?>
					<label class="bjsmtp-clear"><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . '_clear]' ); ?>" value="1"> <?php esc_html_e( 'Delete the saved value', 'bluejuice-secure-smtp' ); ?></label>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Stored encrypted. You can also define it in wp-config.php.', 'bluejuice-secure-smtp' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Row label.
	 * @param string $text  Checkbox text.
	 */
	private function checkbox_row( string $key, string $label, string $text ): void {
		$id = 'bjsmtp-' . str_replace( '_', '-', $key );
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<label for="<?php echo esc_attr( $id ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( $this->settings->flag( $key ) ); ?>>
					<?php echo esc_html( $text ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * "Defined in wp-config.php" note.
	 *
	 * @param string $key Setting key.
	 */
	private function constant_note( string $key ): void {
		if ( $this->settings->is_constant( $key ) ) {
			printf(
				'<p class="description bjsmtp-locked">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: constant name. */
						__( 'Defined in wp-config.php (%s).', 'bluejuice-secure-smtp' ),
						Settings::CONSTANTS[ $key ]
					)
				)
			);
		}
	}

	/**
	 * OAuth connection status and buttons.
	 */
	private function oauth_status(): void {
		$status  = $this->oauth->status();
		$ready   = '' !== (string) $this->settings->get( 'oauth_client_id' ) && $this->settings->has_secret( 'oauth_client_secret' ) && '' !== $this->settings->username();
		$connect = wp_nonce_url( add_query_arg( 'action', 'bjsmtp_oauth_start', admin_url( 'admin-post.php' ) ), 'bjsmtp_oauth_start' );

		if ( $status['connected'] && ! $status['reconnect'] ) {
			echo '<p><span class="bjsmtp-badge bjsmtp-badge-ok">' . esc_html__( 'Connected', 'bluejuice-secure-smtp' ) . '</span> ';
			if ( '' !== $status['account'] ) {
				echo esc_html( $status['account'] ) . ' · ';
			}
			echo esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'since %s', 'bluejuice-secure-smtp' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['connected_at'] )
				)
			);
			echo '</p>';
		} elseif ( $status['reconnect'] ) {
			echo '<p><span class="bjsmtp-badge bjsmtp-badge-error">' . esc_html__( 'Reconnect required', 'bluejuice-secure-smtp' ) . '</span></p>';
		} else {
			echo '<p><span class="bjsmtp-badge">' . esc_html__( 'Not connected', 'bluejuice-secure-smtp' ) . '</span></p>';
		}
		if ( '' !== $status['last_error'] ) {
			echo '<p class="description bjsmtp-error">' . esc_html( $status['last_error'] ) . '</p>';
		}

		echo '<p>';
		if ( $ready && $this->settings->auth()->is_oauth() ) {
			printf(
				'<a class="button button-primary" href="%1$s">%2$s</a> ',
				esc_url( $connect ),
				$status['connected'] ? esc_html__( 'Connect again', 'bluejuice-secure-smtp' ) : esc_html__( 'Connect', 'bluejuice-secure-smtp' )
			);
		} else {
			echo '<span class="description">' . esc_html__( 'Save the mailbox address, client ID and client secret, then click Connect.', 'bluejuice-secure-smtp' ) . '</span> ';
		}
		if ( $status['connected'] ) {
			printf(
				'<a class="button" href="%1$s">%2$s</a>',
				esc_url( wp_nonce_url( add_query_arg( 'action', 'bjsmtp_oauth_disconnect', admin_url( 'admin-post.php' ) ), 'bjsmtp_oauth_disconnect' ) ),
				esc_html__( 'Disconnect', 'bluejuice-secure-smtp' )
			);
		}
		echo '</p>';
	}

	/**
	 * App registration instructions.
	 */
	private function oauth_help(): void {
		?>
		<details class="bjsmtp-help bjsmtp-auth-microsoft">
			<summary><?php esc_html_e( 'How to create the Microsoft app (Entra ID)', 'bluejuice-secure-smtp' ); ?></summary>
			<ol>
				<li><?php esc_html_e( 'Open entra.microsoft.com → Applications → App registrations → New registration.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Supported account types: your organization only (use your tenant ID above), any organization ("organizations") or including personal accounts ("common"; required for Outlook.com).', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Redirect URI: platform "Web", paste the Redirect URI shown above.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'API permissions → Add → APIs my organization uses → Office 365 Exchange Online → Delegated → SMTP.Send. Also add Microsoft Graph → offline_access, openid and email. Grant admin consent if required.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Certificates & secrets → New client secret. Copy the secret value (not the ID) and the Application (client) ID into the fields above, save, then click Connect.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Microsoft 365 only: enable "Authenticated SMTP" for the mailbox (admin center → Users → Mail → Manage email apps).', 'bluejuice-secure-smtp' ); ?></li>
			</ol>
			<p><?php esc_html_e( 'Client secrets expire (at most after 24 months). Create a new one before it expires and paste it here.', 'bluejuice-secure-smtp' ); ?></p>
		</details>
		<details class="bjsmtp-help bjsmtp-auth-google">
			<summary><?php esc_html_e( 'How to create the Google app (Google Cloud)', 'bluejuice-secure-smtp' ); ?></summary>
			<ol>
				<li><?php esc_html_e( 'Open console.cloud.google.com, create or select a project and enable the Gmail API.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Google Auth Platform → Branding/Audience: Google Workspace can use "Internal". For a personal Gmail account choose "External" and publish the app ("In production"); in "Testing" mode tokens expire after 7 days.', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Clients → Create client → Web application. Add the Redirect URI shown above under "Authorized redirect URIs".', 'bluejuice-secure-smtp' ); ?></li>
				<li><?php esc_html_e( 'Copy the client ID and client secret into the fields above, save, then click Connect.', 'bluejuice-secure-smtp' ); ?></li>
			</ol>
		</details>
		<?php
	}

	/**
	 * Test tab.
	 */
	private function render_test(): void {
		$result = get_transient( Tester::result_key() );
		$user   = wp_get_current_user();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bjsmtp-test-form">
			<?php wp_nonce_field( 'bjsmtp_test' ); ?>
			<input type="hidden" name="action" value="bjsmtp_test">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="bjsmtp-test-to"><?php esc_html_e( 'Send to', 'bluejuice-secure-smtp' ); ?></label></th>
					<td><input type="email" id="bjsmtp-test-to" name="to" class="regular-text" value="<?php echo esc_attr( is_array( $result ) && '' !== ( $result['to'] ?? '' ) ? (string) $result['to'] : $user->user_email ); ?>"></td>
				</tr>
			</table>
			<p>
				<button type="submit" name="mode" value="send" class="button button-primary"><?php esc_html_e( 'Send test email', 'bluejuice-secure-smtp' ); ?></button>
				<button type="submit" name="mode" value="connect" class="button"><?php esc_html_e( 'Test connection only', 'bluejuice-secure-smtp' ); ?></button>
			</p>
		</form>
		<?php
		if ( ! is_array( $result ) ) {
			return;
		}
		$ok = ! empty( $result['ok'] );
		?>
		<div class="bjsmtp-result <?php echo $ok ? 'is-ok' : 'is-error'; ?>">
			<h2>
				<?php
				if ( $ok ) {
					echo 'connect' === $result['mode'] ? esc_html__( 'Connection and authentication succeeded.', 'bluejuice-secure-smtp' ) : esc_html__( 'The test email was accepted by the SMTP server.', 'bluejuice-secure-smtp' );
				} else {
					esc_html_e( 'The test failed.', 'bluejuice-secure-smtp' );
				}
				?>
			</h2>
			<?php if ( ! $ok && '' !== (string) $result['error'] ) : ?>
				<p class="bjsmtp-error"><?php echo esc_html( (string) $result['error'] ); ?></p>
			<?php endif; ?>
			<table class="widefat striped bjsmtp-facts">
				<tbody>
				<tr>
					<th><?php esc_html_e( 'TLS', 'bluejuice-secure-smtp' ); ?></th>
					<td>
						<?php
						$tls = (array) ( $result['tls'] ?? array() );
						echo array() === $tls ? '—' : esc_html( trim( ( $tls['protocol'] ?? '' ) . ' · ' . ( $tls['cipher_name'] ?? '' ) . ' (' . ( $tls['cipher_bits'] ?? '?' ) . ' bit)' ) );
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Mechanisms offered by the server', 'bluejuice-secure-smtp' ); ?></th>
					<td>
						<?php
						$offered = (array) ( $result['advertised'] ?? array() );
						if ( array() === $offered ) {
							echo '—';
						}
						foreach ( $offered as $mech ) {
							$mech   = (string) $mech;
							$unsafe = in_array( $mech, array( 'CRAM-MD5', 'DIGEST-MD5' ), true );
							printf(
								'<span class="bjsmtp-badge%1$s">%2$s%3$s</span> ',
								$unsafe ? ' bjsmtp-badge-muted' : '',
								esc_html( $mech ),
								$unsafe ? ' – ' . esc_html__( 'never used', 'bluejuice-secure-smtp' ) : ''
							);
						}
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Time', 'bluejuice-secure-smtp' ); ?></th>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $result['time'] ) ); ?></td>
				</tr>
				</tbody>
			</table>
			<?php if ( array() !== (array) $result['lines'] ) : ?>
				<details open>
					<summary><?php esc_html_e( 'SMTP transcript (passwords and tokens hidden)', 'bluejuice-secure-smtp' ); ?></summary>
					<pre class="bjsmtp-transcript"><?php echo esc_html( implode( "\n", array_map( 'strval', (array) $result['lines'] ) ) ); ?></pre>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Log tab.
	 */
	private function render_log(): void {
		if ( ! $this->settings->flag( 'log_enabled' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The delivery log is turned off in the settings.', 'bluejuice-secure-smtp' ) . '</p></div>';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filtering and paging.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$status = in_array( $status, array( 'sent', 'failed' ), true ) ? $status : '';
		$total  = $this->logger->count( $status );
		$rows   = $this->logger->page( $paged, self::PER_PAGE, $status );
		$pages  = (int) max( 1, ceil( $total / self::PER_PAGE ) );

		$filters = array(
			''       => __( 'All', 'bluejuice-secure-smtp' ),
			'sent'   => __( 'Sent', 'bluejuice-secure-smtp' ),
			'failed' => __( 'Failed', 'bluejuice-secure-smtp' ),
		);
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $filters as $key => $label ) {
			$links[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
				esc_url( self::page_url( 'log', '' === $key ? array() : array( 'status' => $key ) ) ),
				$key === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				(int) $this->logger->count( $key )
			);
		}
		echo implode( ' | </li>', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '</ul>';
		?>
		<table class="widefat striped bjsmtp-log">
			<thead>
			<tr>
				<th scope="col" class="column-date"><?php esc_html_e( 'Date', 'bluejuice-secure-smtp' ); ?></th>
				<th scope="col" class="column-status"><?php esc_html_e( 'Status', 'bluejuice-secure-smtp' ); ?></th>
				<th scope="col" class="column-recipients"><?php esc_html_e( 'Recipients', 'bluejuice-secure-smtp' ); ?></th>
				<th scope="col" class="column-subject"><?php esc_html_e( 'Subject', 'bluejuice-secure-smtp' ); ?></th>
				<th scope="col" class="column-error"><?php esc_html_e( 'Error', 'bluejuice-secure-smtp' ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php if ( array() === $rows ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No entries yet.', 'bluejuice-secure-smtp' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( get_date_from_gmt( (string) $row['created_gmt'], 'Y-m-d H:i:s' ) ); ?></td>
					<td>
						<?php if ( 'sent' === $row['status'] ) : ?>
							<span class="bjsmtp-badge bjsmtp-badge-ok"><?php esc_html_e( 'Sent', 'bluejuice-secure-smtp' ); ?></span>
						<?php else : ?>
							<span class="bjsmtp-badge bjsmtp-badge-error"><?php esc_html_e( 'Failed', 'bluejuice-secure-smtp' ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) $row['recipients'] ); ?></td>
					<td><?php echo esc_html( (string) $row['subject'] ); ?></td>
					<td><?php echo esc_html( (string) $row['error'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::page_url( 'log', '' === $status ? array() : array( 'status' => $status ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bjsmtp-clear-log">
			<?php wp_nonce_field( 'bjsmtp_clear_log' ); ?>
			<input type="hidden" name="action" value="bjsmtp_clear_log">
			<?php submit_button( __( 'Clear log', 'bluejuice-secure-smtp' ), 'delete', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Status tab.
	 */
	private function render_status(): void {
		global $wp_version;
		$oauth  = $this->oauth->status();
		$status = get_option( Mailer::STATUS_OPTION );
		$consts = array_filter( Settings::CONSTANTS, 'defined' );

		$rows = array(
			__( 'Plugin version', 'bluejuice-secure-smtp' ) => BJSMTP_PLUGIN_VERSION,
			__( 'WordPress', 'bluejuice-secure-smtp' )     => (string) $wp_version,
			__( 'PHP', 'bluejuice-secure-smtp' )           => PHP_VERSION,
			__( 'OpenSSL', 'bluejuice-secure-smtp' )       => defined( 'OPENSSL_VERSION_TEXT' ) ? OPENSSL_VERSION_TEXT : __( 'not available', 'bluejuice-secure-smtp' ),
			__( 'Email transport', 'bluejuice-secure-smtp' ) => $this->settings->is_enabled()
				? sprintf( 'SMTP %s:%d (%s)', $this->settings->host(), $this->settings->port(), $this->settings->encryption()->label() )
				: __( 'PHP mail() – the plugin is not configured yet', 'bluejuice-secure-smtp' ),
			__( 'Authentication', 'bluejuice-secure-smtp' ) => $this->settings->auth()->label(),
			__( 'OAuth 2.0', 'bluejuice-secure-smtp' )     => $oauth['connected'] ? ( $oauth['reconnect'] ? __( 'Reconnect required', 'bluejuice-secure-smtp' ) : __( 'Connected', 'bluejuice-secure-smtp' ) ) : __( 'Not connected', 'bluejuice-secure-smtp' ),
			__( 'Last delivery', 'bluejuice-secure-smtp' ) => is_array( $status ) && 'failed' === ( $status['status'] ?? '' )
				? __( 'Failed', 'bluejuice-secure-smtp' ) . ': ' . (string) ( $status['message'] ?? '' )
				: __( 'No recent failures', 'bluejuice-secure-smtp' ),
			__( 'wp-config.php constants', 'bluejuice-secure-smtp' ) => array() === $consts ? '—' : implode( ', ', $consts ),
		);
		?>
		<table class="widefat striped bjsmtp-facts bjsmtp-status-table">
			<tbody>
			<?php foreach ( $rows as $label => $value ) : ?>
				<tr><th scope="row"><?php echo esc_html( (string) $label ); ?></th><td><?php echo esc_html( (string) $value ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Automatic updates', 'bluejuice-secure-smtp' ); ?></h2>
		<p><?php esc_html_e( 'Updates are published on WordPress.org. When automatic updates are on, WordPress installs new versions of this plugin by itself.', 'bluejuice-secure-smtp' ); ?></p>
		<?php if ( ! Auto_Updates::is_available() ) : ?>
			<p class="bjsmtp-error"><?php esc_html_e( 'Automatic plugin updates are disabled on this site (by a constant, a filter or the host).', 'bluejuice-secure-smtp' ); ?></p>
		<?php else : ?>
			<p>
				<?php if ( Auto_Updates::is_enabled() ) : ?>
					<span class="bjsmtp-badge bjsmtp-badge-ok"><?php esc_html_e( 'Enabled', 'bluejuice-secure-smtp' ); ?></span>
				<?php else : ?>
					<span class="bjsmtp-badge"><?php esc_html_e( 'Disabled', 'bluejuice-secure-smtp' ); ?></span>
				<?php endif; ?>
			</p>
			<?php if ( Auto_Updates::current_user_can_manage() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'bjsmtp_auto_updates' ); ?>
					<input type="hidden" name="action" value="bjsmtp_auto_updates">
					<input type="hidden" name="enable" value="<?php echo Auto_Updates::is_enabled() ? '0' : '1'; ?>">
					<?php
					submit_button(
						Auto_Updates::is_enabled() ? __( 'Disable automatic updates', 'bluejuice-secure-smtp' ) : __( 'Enable automatic updates', 'bluejuice-secure-smtp' ),
						Auto_Updates::is_enabled() ? 'secondary' : 'primary',
						'submit',
						false
					);
					?>
				</form>
			<?php endif; ?>
		<?php endif; ?>

		<?php
		$conflicts = $this->conflicting_plugins();
		if ( array() !== $conflicts ) :
			?>
			<h2><?php esc_html_e( 'Other SMTP plugins', 'bluejuice-secure-smtp' ); ?></h2>
			<p class="bjsmtp-error">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: plugin names. */
						__( 'These active plugins also change how email is sent and may override this plugin: %s. Deactivate them.', 'bluejuice-secure-smtp' ),
						implode( ', ', $conflicts )
					)
				);
				?>
			</p>
			<?php
		endif;
	}

	/**
	 * Active plugins known to replace the mailer.
	 *
	 * @return list<string>
	 */
	private function conflicting_plugins(): array {
		$known  = array(
			'wp-mail-smtp/wp_mail_smtp.php'     => 'WP Mail SMTP',
			'post-smtp/postman-smtp.php'        => 'Post SMTP',
			'fluent-smtp/fluent-smtp.php'       => 'FluentSMTP',
			'easy-wp-smtp/easy-wp-smtp.php'     => 'Easy WP SMTP',
			'wp-smtp/wp-smtp.php'               => 'WP SMTP',
			'smtp-mailer/main.php'              => 'SMTP Mailer',
			'gmail-smtp/main.php'               => 'Gmail SMTP',
			'suremails/suremails.php'           => 'SureMail',
			'wp-mail-smtp-pro/wp_mail_smtp.php' => 'WP Mail SMTP Pro',
			'mailgun/mailgun.php'               => 'Mailgun',
			'sendgrid-email-delivery-simplified/wpsendgrid.php' => 'SendGrid',
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		return array_values( array_intersect_key( $known, array_flip( array_map( 'strval', $active ) ) ) );
	}
}
