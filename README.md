# c0dx: TGNotify

[Русская версия](README.ru.md)

A WordPress plugin for sending WooCommerce order notifications and Contact Form 7 submissions to Telegram.

**Availability:** a stable release has not yet been published. Only stable releases are intended for production websites.

The plugin supports multiple named recipients, configurable message templates, HTML and MarkdownV2 formatting, background delivery, retries, test sends and compact diagnostics.

## Features

- Notifications for new WooCommerce orders; subsequent order status notifications are optional and off by default.
- Notifications when Contact Form 7 reports the `wpcf7_mail_sent` event (including intentionally skipped email if CF7 reports success).
- Multiple Telegram chats, groups or channels with admin-only labels.
- Bulk recipient import with optional `ID | Alias` labels.
- Numeric chat IDs and public channels such as `@channelusername`.
- Separate message templates for WooCommerce and Contact Form 7.
- HTML and MarkdownV2 parse modes.
- Background queue with a limited number of retries.
- In background queue mode, failed destinations are retried without resending to successful recipients.
- Test order, Contact Form 7 and custom-message actions.
- Compact queue and error diagnostics.
- WooCommerce HPOS compatibility through the order CRUD API.
- Bot token and recipient IDs may be defined in `wp-config.php`.
- No Composer or npm dependencies.

## Requirements

- WordPress 6.8+
- PHP 8.0+ (a maintained PHP release is recommended)
- MySQL 5.7+ or compatible MariaDB with InnoDB and the standard WordPress mysqli connection; MariaDB 10.6 and 10.11 are tested
- WooCommerce 10.x or newer as the target for order notifications
- Contact Form 7 6.1 or newer as the target for form notifications
- Outbound HTTPS access to `https://api.telegram.org` through the WordPress HTTP API

WooCommerce compatibility has been verified on 10.3.0 and 11.3.2 with CPT and HPOS. Theoretical compatibility may extend down to 9.3 based on source review, but WooCommerce 9.x is not tested or officially supported. Versions below the target are not deliberately blocked. Use an up-to-date release compatible with your WordPress and PHP versions.

Contact Form 7 5.7 and newer may theoretically work based on review of the integration interfaces; versions below 6.1 are not officially supported or deliberately blocked. Integration tests passed with CF7 6.1 / WordPress 6.8 / PHP 8.0 / MySQL 5.7 and CF7 6.2.6 / WordPress 7.2 / PHP 8.4 / MariaDB 10.11. Mail and Telegram responses were simulated.

The minimum versions above apply to TGNotify itself. WordPress, WooCommerce and Contact Form 7 releases may have higher requirements; check the requirements of the installed versions. A successful CF7 mail-sent event is not proof of actual email delivery. TGNotify does not change CF7's validation or mail handling.

WooCommerce and Contact Form 7 integrations can be enabled or disabled independently. The plugin does not require both integrations to be installed.

## Installation

Download `tgnotify.zip` from the [stable release](https://github.com/c0dx-dev/tgnotify/releases/latest) when available. Do not use the automatically generated **Source code** archives as installation packages.

1. In WordPress, open **Plugins → Add New Plugin → Upload Plugin** and upload `tgnotify.zip`.
2. Activate **c0dx: TGNotify**.
3. Open **TGNotify** in the main admin menu or select **Settings** on the Plugins screen.
4. Enter the bot token, add recipients and configure the required integrations and message templates.
5. Send a test notification to verify your settings.

When replacing a plugin with the former main PHP filename, a clean installation is required; settings from that version are not migrated. Back up your website first.

## Updates

Stable updates are delivered through the native WordPress plugin updater from GitHub Releases. Use **Check for updates** on the Plugins screen or in TGNotify settings to check manually. Update checks and downloads require outbound HTTPS access to GitHub.

WordPress also needs access to its own plugin update service at `api.wordpress.org` to populate the native update list. A GitHub release may be available even when WordPress does not offer it for installation. Restore connectivity and check again; TGNotify does not bypass the WordPress updater. Stale cached updates are not offered once the installed version is equal or newer. An intentional manual ZIP installation is unaffected.

Back up your website before updating. Update TGNotify without deleting it to retain its settings.

The requirements above are minimum targets. Verify compatibility and delivery for your actual website configuration before production use.

## Telegram bot token

Create a Telegram bot and obtain its token through [@BotFather](https://t.me/BotFather).

The administrator can explicitly show, hide and copy the token in settings. Browser clipboard access may require HTTPS; if copying is unavailable, show the token and copy it manually. Do not share the token or include it in screenshots or logs. A token defined in `wp-config.php` is not displayed or copied through the interface.

The token can be stored outside the WordPress database:

```php
define( 'TGNOTIFY_BOT_TOKEN', '123456:ABC-DEF...' );
```

When `TGNOTIFY_BOT_TOKEN` is defined, the token is not displayed in the settings page and is not overwritten when settings are saved.

Never commit a real bot token to a repository or publish it in an issue, screenshot or log.

## Recipients and Chat IDs

Each recipient consists of:

- **Chat ID** — a personal chat, group or channel identifier;
- **Alias** — an optional admin-only label.

Illustrative examples only; replace them with your actual recipient IDs:

```text
123456789
-1001234567890
@channelusername
```

Numeric group and channel IDs are usually negative and often begin with `-100`.

Bulk import accepts line breaks, commas or semicolons. Labels can be added with the following format:

```text
123456789 | John
-1001234567890 | Work group
@channelusername | Public channel
```

Duplicate recipients are not added again.

Recipient IDs can also be defined in `wp-config.php`:

```php
define( 'TGNOTIFY_CHAT_IDS', '-1001234567890,@channelusername' );
```

When `TGNOTIFY_CHAT_IDS` is defined, it takes precedence over recipients stored in the database. Saved recipient labels remain available in the admin interface.

## Background queue

When background delivery is enabled, the message is stored temporarily and processed by a separate WP-Cron task.

- Up to three attempts are made for one queued job.
- Delay between attempts increases gradually.
- After a partial failure, only failed Chat IDs are queued again.
- An order notification is marked as processed only after confirmed delivery.
- Expired queue jobs are discarded automatically.
- The queue can be cleared manually from the settings page.

WP-Cron depends on site traffic. Delivery may be delayed on low-traffic websites unless WordPress cron is triggered by the server. Queued notifications are temporary, not a permanent archive. Before changing the bot token or recipients, wait for pending sends to finish and check the queue. An already started request cannot reliably be recalled.

## Formatting

The plugin supports Telegram HTML and MarkdownV2 parse modes.

Dynamic order and form values are escaped automatically. Static MarkdownV2 text entered by the administrator must still follow Telegram's MarkdownV2 escaping rules.

## Usage limitations

TGNotify adds a notification channel; it does not replace WordPress, WooCommerce or Contact Form 7. Maintain independent access to orders and form submissions. Contact Form 7 does not provide a submission archive by default. Delivery can fail due to connectivity, Telegram API errors, incorrect settings or delayed WP-Cron processing.

The interface follows the WordPress user locale (Russian or English fallback); empty templates use the site language. Saved custom templates are never translated automatically.

Telegram limits a message to 4096 characters after parsing formatting. Oversized messages are refused with a diagnostic; they are not silently truncated or split. Complex markup is checked by Telegram itself, and a confirmed size refusal is not retried. The standard template is editable immediately; restoring it returns to the default for the selected format. An empty stored template continues to mean the default. Existing custom templates are not converted when the format changes.

## Diagnostics and privacy

- The settings page shows a short last result or error.
- Temporary diagnostics record queue and delivery events.
- Complete successful Telegram API responses are not stored.
- Message text in the background queue may temporarily contain customer or form data.
- Queue storage has a nominal lifetime of one day; individual jobs expire after six hours. Temporary storage can disappear earlier.
- Order and form data are sent to the Telegram API; update checks contact GitHub without sending bot tokens or submission data.

Review the fields included in notification templates and apply the privacy rules relevant to the website and its jurisdiction.

## Documentation

- [Russian documentation](README.ru.md)
- [Changelog](CHANGELOG.md)
- the bundled `tgnotify/about.html` help document used inside the plugin settings

## Reporting issues and contributing

Bug reports and focused improvement proposals are welcome through GitHub Issues. Include:

- plugin, WordPress and PHP versions;
- WooCommerce and Contact Form 7 versions when relevant;
- enabled integration and parse mode;
- background queue state;
- minimal steps to reproduce;
- expected and actual behavior;
- relevant logs with tokens, customer data and private URLs removed.

## Security

Do not publish bot tokens, credentials, private URLs, customer data, database exports or complete production logs in issues. See [SECURITY.md](SECURITY.md) for the reporting policy.

## License

MIT. See [LICENSE](LICENSE).
