=== Bluejuice Secure SMTP ===
Contributors: bluejuicepro
Tags: smtp, email, oauth, wp mail, security
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email through any SMTP server with TLS-only PLAIN/LOGIN or OAuth 2.0 authentication. CRAM-MD5 is never used.

== Description ==

Bluejuice Secure SMTP replaces PHP mail() with authenticated SMTP and is built around one rule: credentials are only ever sent inside a verified, modern TLS connection.

**How it differs from other SMTP plugins**

Most SMTP plugins only set PHPMailer's options. PHPMailer, bundled with WordPress, then picks the authentication mechanism itself: it prefers CRAM-MD5 and falls back to it when the requested mechanism is not offered, and the connection settings can be weakened by a single option or another plugin. Bluejuice Secure SMTP replaces PHPMailer's SMTP transport with a hardened one that:

* reads the negotiated TLS version from the socket and refuses to send any credential below TLS 1.2 – even if the settings or another plugin say otherwise;
* filters the server's mechanism list, so CRAM-MD5 and DIGEST-MD5 can never be chosen, including PHPMailer's automatic fallback;
* re-applies certificate and host name verification after every filter, so it cannot be switched off;
* uses OAuth 2.0 with your own Microsoft or Google app registration – no vendor relay server, no tokens passing through a third party.

**Security by design**

* Passwords and tokens are sent only after TLS 1.2 or TLS 1.3 has been negotiated. The plugin checks the negotiated protocol itself before authenticating.
* The server certificate and host name are always verified. Self-signed certificates and disabled verification are not supported.
* Only the SASL mechanisms PLAIN, LOGIN and XOAUTH2 are used. CRAM-MD5 and DIGEST-MD5 are never used – not even when the server offers nothing else or another plugin asks for them. (WordPress' bundled PHPMailer otherwise prefers CRAM-MD5 and falls back to it automatically.)
* OAuth 2.0 uses the authorization code flow with PKCE (S256) and a single-use state value.
* SMTP passwords, OAuth client secrets and tokens are stored encrypted (libsodium). Every secret can also be defined in wp-config.php instead.
* The connection test shows the SMTP conversation with all credentials removed.

**Works with**

* Microsoft 365 / Exchange Online – OAuth 2.0 (password authentication is disabled by Microsoft by default from the end of December 2026)
* Outlook.com / Hotmail – OAuth 2.0
* Gmail and Google Workspace – app password or OAuth 2.0
* iCloud Mail, Zoho Mail, Yahoo Mail – app-specific password
* Any other SMTP server: Plesk, cPanel, Postfix, Exchange, hosting providers

**Features**

* Provider presets that fill in host, port and encryption
* STARTTLS (587) or implicit TLS (465)
* OAuth 2.0 for Microsoft and Google with your own app registration – no third-party relay, your tokens never leave your site except to Microsoft or Google
* From email and From name, optionally forced for all emails
* Return-Path set to the From address
* Test email and "connection only" test with the redacted SMTP transcript, negotiated TLS version and cipher, and the mechanisms the server offers
* Delivery log (date, recipients, subject, status, error) with automatic cleanup; message contents are never stored
* Warning when another SMTP plugin is active
* One-click opt-in for WordPress' automatic updates of this plugin
* Lithuanian translation included

== Installation ==

1. Install the plugin from Plugins → Add New, or upload the ZIP file, and activate it.
2. Open Settings → Secure SMTP.
3. Choose your provider, check host, port and encryption, and enter the mailbox (user name).
4. For password authentication enter the password (or an app password). For OAuth 2.0, register an app with Microsoft or Google as described on the settings screen, enter the client ID and secret, save, then click Connect.
5. Open the Test tab and send a test email.

= Defining settings in wp-config.php =

Any of these constants overrides the value from the settings screen:

`BJSMTP_HOST`, `BJSMTP_PORT`, `BJSMTP_ENCRYPTION` (starttls, smtps or none), `BJSMTP_AUTH` (password, oauth_microsoft, oauth_google or none), `BJSMTP_AUTH_MECHANISM` (auto, LOGIN or PLAIN), `BJSMTP_USERNAME`, `BJSMTP_PASSWORD`, `BJSMTP_OAUTH_CLIENT_ID`, `BJSMTP_OAUTH_CLIENT_SECRET`, `BJSMTP_OAUTH_TENANT`, `BJSMTP_FROM_EMAIL`, `BJSMTP_FROM_NAME`.

`BJSMTP_ENCRYPTION_KEY` sets the key used to encrypt stored secrets. Without it, the key is derived from the WordPress salts; if the salts change, enter the secrets again.

== Frequently Asked Questions ==

= Why is CRAM-MD5 not supported? =

CRAM-MD5 relies on MD5 and requires the server to keep a password-equivalent secret. It is considered obsolete. Inside a TLS connection, PLAIN and LOGIN are the standard and recommended mechanisms, and OAuth 2.0 avoids storing the mailbox password altogether.

= Can I send without encryption? =

Only to a local relay (localhost) without authentication. Credentials are never sent over an unencrypted connection.

= My own mail server uses a self-signed certificate. =

Use the host name that matches a valid certificate (on Plesk and cPanel often the server host name). Developers can add a CA file with the `bjsmtp_ssl_context_options` filter (key `cafile`); verification itself cannot be turned off.

= Microsoft says "SmtpClientAuthentication is disabled for the Tenant". =

Enable "Authenticated SMTP" for the mailbox in the Microsoft 365 admin center (Users → Active users → Mail → Manage email apps).

= Google OAuth stops working after 7 days. =

The Google Cloud app is in "Testing" mode. Publish it ("In production") or, for Google Workspace, set the audience to "Internal".

= How do updates work? =

Updates are delivered through WordPress.org like any other plugin. On the Status tab (or in the notice after activation) you can turn on WordPress' automatic updates for this plugin with one click.

== External services ==

This plugin connects to the SMTP server you configure in order to deliver the site's email. The messages, their recipients and the SMTP user name are sent to that server whenever WordPress sends an email.

When you choose OAuth 2.0 authentication, the plugin also connects to the identity service of the provider you selected:

* Microsoft identity platform (login.microsoftonline.com) and the Microsoft 365 SMTP service (smtp.office365.com / smtp-mail.outlook.com). Sent: your app's client ID and client secret, the authorization code or refresh token, and the mailbox address. When: when you click Connect, about once an hour while emails are sent (token refresh), and when an email is sent. [Microsoft Services Agreement](https://www.microsoft.com/servicesagreement), [Microsoft Privacy Statement](https://privacy.microsoft.com/privacystatement).
* Google Identity (accounts.google.com, oauth2.googleapis.com) and Gmail SMTP (smtp.gmail.com). Sent: the same data as above. When: the same as above. [Google Terms of Service](https://policies.google.com/terms), [Google Privacy Policy](https://policies.google.com/privacy).

No data is sent to Bluejuice or any other third party.

== Screenshots ==

1. Settings: provider preset, TLS and OAuth 2.0 connection for Microsoft 365.
2. Test: negotiated TLS, mechanisms offered by the server (CRAM-MD5 is never used) and the redacted SMTP transcript.
3. Delivery log with the reason for each failure.
4. Status and one-click automatic updates.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
