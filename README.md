# Bluejuice Secure SMTP

WordPress plugin that sends all site email through an SMTP server using **only TLS-protected PLAIN/LOGIN or OAuth 2.0 (XOAUTH2)** authentication. CRAM-MD5 and DIGEST-MD5 are never used.

- Requires WordPress 7.1+ and PHP 8.3+
- Microsoft 365 / Outlook.com (OAuth 2.0), Gmail / Google Workspace (app password or OAuth 2.0), iCloud, Zoho, Yahoo, any SMTP server
- Credentials are sent only after TLS 1.2/1.3 is negotiated; certificates are always verified
- Secrets encrypted at rest (libsodium) or defined in `wp-config.php`
- Test tool with redacted SMTP transcript, delivery log, Lithuanian translation

The user documentation is in [readme.txt](readme.txt) (the WordPress.org format).

## Repository layout

| Path | Purpose |
| --- | --- |
| `bluejuice-secure-smtp.php` | Plugin header and PHP version guard |
| `includes/` | Plugin code (namespace `Bluejuice\SecureSmtp`) |
| `assets/` | Admin CSS/JS; `*.min.*` files are built from the sources |
| `languages/` | POT template and the `lt_LT` translation (`.po`, `.mo`, `.l10n.php`) |
| `.wordpress-org/` | Banner, icon and screenshots for the WordPress.org page (not in the ZIP) |
| `bin/` | Development tools (not in the ZIP) |
| `.github/workflows/` | CI, release deployment to WordPress.org, readme/asset updates |

## Development

```bash
bin/build-zip.sh                  # minify assets and build dist/bluejuice-secure-smtp-<version>.zip
php bin/make-pot.php              # regenerate languages/bluejuice-secure-smtp.pot
```

Translations: update `languages/bluejuice-secure-smtp-lt_LT.po` (e.g. with Poedit), then compile `.mo` and `.l10n.php` (`wp i18n make-mo languages && wp i18n make-php languages`). Once the plugin is live, Lithuanian translations can also be maintained on translate.wordpress.org.

## Releasing a new version

1. Change the version in `bluejuice-secure-smtp.php` (`Version:` and `BJSMTP_PLUGIN_VERSION`) and `readme.txt` (`Stable tag:`), and add a changelog entry.
2. Commit and push to `main`.
3. On GitHub create a release with the tag `v<version>` (e.g. `v1.0.1`).

The **Deploy to WordPress.org** workflow copies the release to the WordPress.org SVN repository and attaches the ZIP to the GitHub release. WordPress sites with automatic updates enabled install it within about 12 hours; all other sites show the usual update notice.

Set up once, after the plugin has been approved on WordPress.org (Settings → Secrets and variables → Actions):

- secrets `SVN_USERNAME` (WordPress.org user name) and `SVN_PASSWORD` (the separate SVN password from your WordPress.org profile → Account & Security);
- variable `WPORG_DEPLOY` = `true`. Until it is set, the WordPress.org workflows are skipped.

## License

GPL-2.0-or-later
