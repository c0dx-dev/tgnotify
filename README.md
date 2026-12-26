# c0dx: TGNotify

[Русская версия](README.ru.md)

WooCommerce and Contact Form 7 notifications in Telegram.

[Download the plugin](https://github.com/c0dx-dev/tgnotify/releases) · [Changelog](CHANGELOG.md)

## Purpose

TGNotify delivers notifications about new store orders, subsequent order status changes and contact form submissions directly to Telegram.

Delivery uses your own Telegram bot. Messages are sent through the Telegram Bot API without an intermediary service. Recipients can be private chats, groups or channels.

WooCommerce and Contact Form 7 notifications can be routed to different recipients. For example, orders can be sent to a sales team group, while website enquiries can be sent to an administrator's private chat.

The plugin does not replace the standard mechanisms for managing orders and submissions.

## Features

- Independent notification controls for WooCommerce and Contact Form 7.
- New order notifications and subsequent order status notifications.
- Contact Form 7 notifications for all or selected forms.
- A shared recipient list with individual notification source assignments.
- Bulk entry of chat IDs.
- Separate message templates for WooCommerce and Contact Form 7.
- HTML and MarkdownV2 message formatting.
- Discovery of available fields in the selected CF7 form.
- Synchronous and background delivery.
- Limited retries after temporary background delivery failures.
- Queue and delivery diagnostics.
- Test order, test CF7 form and custom test message actions.
- WooCommerce HPOS support.
- Bot token and recipient configuration through `wp-config.php`.
- Updates through the native WordPress updater.
- Responsive administration interface and built-in help in Russian and English.

The plugin requires no additional Composer or npm dependencies.

## System requirements

| Component | Requirement |
|---|---|
| WordPress | 6.8 or later |
| PHP | 8.0 or later |
| Database | MySQL 5.7 or later, or compatible MariaDB |
| Storage | InnoDB, standard WordPress mysqli connection |
| WooCommerce | 10.x or later |
| Contact Form 7 | 6.1 or later |
| Network access | Outbound HTTPS access to the Telegram Bot API |
| Permissions | WordPress settings management capability (`manage_options`) |

Either integration can be used without installing the other. The WordPress and PHP requirements of WooCommerce and Contact Form 7 may differ from TGNotify's minimum requirements.

### Compatibility

Automated tests were conducted with WooCommerce 10.3.0 and 11.3.2 using CPT and HPOS order storage, and Contact Form 7 6.1 and 6.2.6. The tests used MySQL 5.7, 8.0 and 8.4, and MariaDB 10.6 and 10.11. External service responses were simulated.

Practical Telegram delivery tests were conducted on websites running WordPress 7.0.9 and 7.2, PHP 8.4 and MySQL 5.7, with WooCommerce 10.9.5 and 11.3.2, and Contact Form 7 6.1.6 and 6.2.6. Not every possible combination of these components was tested.

WooCommerce versions below 10.x and Contact Form 7 versions below 6.1 may work, but compatibility has not been confirmed. A maintained PHP release is recommended.

## Installation

1. Download the `tgnotify.zip` installation package from the Assets section of [Releases](https://github.com/c0dx-dev/tgnotify/releases).
2. In the WordPress administration area, open **Plugins → Add New Plugin → Upload Plugin** and install the downloaded package.
3. Activate **c0dx: TGNotify**.
4. Open **TGNotify** in the main administration menu.

The Source code archives generated automatically by GitHub are not intended for installation through WordPress.

A clean installation is required when replacing older builds that used a different main PHP filename. Settings from those builds are not migrated automatically. A website backup is recommended before replacement.

## Configuration

1. Create a Telegram bot through [@BotFather](https://t.me/BotFather).
2. Enter the bot token in the Telegram connection section.
3. Add recipients and assign WooCommerce, CF7 or both notification sources to each.
4. Enable the required sources. WooCommerce new order and subsequent status notifications can be configured independently; CF7 notifications can cover all or selected forms.
5. Select the message format and delivery mode. Modify the standard templates if necessary.
6. Select **Save settings**.
7. Send a test notification and verify that the message arrives.

Before sending notifications to a private chat, start a conversation with your own bot. For groups and channels, grant the bot the necessary sending permissions.

Detailed configuration instructions, formatting examples and placeholder lists are available under **Description and examples** on the TGNotify settings page.

## Operation

### Notification recipients

Each recipient has a chat ID and an optional alias. The alias identifies the recipient in the administration area and is not sent to Telegram.

Numeric IDs for private chats, groups and channels are supported, as are public channel usernames such as `@channelusername`.

Multiple recipients can be added using bulk input. Separate IDs with line breaks, commas or semicolons. An alias can be entered together with the ID:

```text
123456789 | Manager
-1001234567890 | Sales department
@channelusername | Notification channel
```

These identifiers are illustrative examples. Instructions for obtaining chat IDs are available through the help link above the recipient list.

### Delivery modes

| Mode | Purpose |
|---|---|
| Synchronous | Delivery during the current WordPress request, without automatic retries |
| Background | Queued delivery with jobs processed through WP-Cron |

Background delivery allows up to three attempts per recipient. Temporary failures may be retried. If delivery has already succeeded for some recipients, further attempts are made only for the remaining recipients whose delivery is unconfirmed and eligible for retry.

Acceptance into the queue does not mean that a notification has been delivered.

### Message templates

Separate standard templates are provided for WooCommerce and Contact Form 7. Placeholders are replaced with order or form submission data when the notification is generated.

Standard templates can be edited directly in the plugin settings. Saving modified text creates a custom template. The restore button returns the template to the standard version for the selected format.

When switching between HTML and MarkdownV2, standard templates change automatically, while custom templates remain unchanged. The plugin escapes dynamic data; static markup in custom templates must conform to the selected format.

The interface language follows the WordPress user profile, while standard templates follow the site language. Custom templates are not translated automatically.

### Test notifications

Three types of test notifications are available for checking the configuration:

| Type | Content |
|---|---|
| Test order | Sample WooCommerce order data |
| Test CF7 form | Sample data for the selected contact form |
| Test message | Custom text with an independent choice of HTML or MarkdownV2 |

Test notifications use the saved recipient configuration and delivery mode. Order and form tests use synthetic data; they do not create actual orders, submissions or email messages.

The custom test message section provides formatting examples and tools for checking the Telegram message length limit.

### Delivery status

The settings page displays the queue status, the number of pending notifications, the time of the last confirmed successful delivery and the next delivery attempt.

The **Details** action opens extended diagnostics covering the queue, delivery history and scheduler.

Test notifications are provided to verify actual delivery to Telegram. An empty queue alone does not demonstrate that delivery is working.

## Updates

The **Check for updates** button in TGNotify settings and the corresponding action on the WordPress Plugins page are provided for checking for a new version.

Updates are distributed through GitHub Releases. When a compatible update is available through WordPress, installation uses the native WordPress updater.

There is no need to uninstall TGNotify for a routine update. A website backup is recommended before updating.

When upgrading from a pre-release that used the old transient-based queue (including the published 2.3.1 beta releases), complete or deliberately clear all outstanding deliveries on the previous version and wait for any active delivery requests to finish before upgrading. The new database-backed queue does not import pending legacy jobs automatically. If legacy queue data or a legacy worker lock remains, TGNotify refuses new delivery processing until the old queue is resolved.

Checking for and downloading updates requires outbound HTTPS access to GitHub. The native WordPress update list also depends on access to `api.wordpress.org`. If that service is unavailable, WordPress may not offer an update even when a new release is available on GitHub. In this case, the installed version can be replaced manually using the new ZIP package.

## Limitations

- Delivery depends on Telegram Bot API availability, network connectivity and correct configuration.
- Background delivery may be delayed because of how WP-Cron operates. Low-traffic websites may require WP-Cron to be triggered by a system scheduler.
- Telegram limits messages to 4096 characters after parsing formatting. If excess length is detected, the notification is not sent and the reason is shown in diagnostics. Complex markup is ultimately checked by Telegram. Automatic truncation and message splitting are not provided.
- Contact Form 7 notifications are generated on the `wpcf7_mail_sent` event. This event does not confirm actual email delivery. TGNotify does not modify form validation or email processing.
- The queue is intended for temporary notification storage, not archiving. Jobs expire after six hours. Actual cleanup times depend on queue maintenance.

Changes to the bot token or recipient configuration may affect previously accepted jobs. Before changing the configuration, allow pending deliveries to finish or cancel them through the queue controls and check the queue status. Cancelling a job cannot guarantee that a Telegram request already in progress will stop.

Independent access to the original order and submission data is necessary. Contact Form 7 does not provide a submission archive by default.

## Privacy

Order and form data are sent to Telegram. The message templates determine which data is transmitted. Recipient assignments and applicable personal data requirements should therefore be considered during configuration.

In both synchronous and background delivery, notification text and recipient lists are temporarily stored in the WordPress database. The job payload is cleared when the job reaches a terminal state. Limited delivery result metadata is generally retained for up to 24 hours; cleanup depends on queue maintenance. Complete successful Telegram Bot API responses are not stored.

The bot token and recipient IDs can also be specified in `wp-config.php` through the `TGNOTIFY_BOT_TOKEN` and `TGNOTIFY_CHAT_IDS` constants. Constant values take precedence over stored settings. A token defined through a constant is not displayed in the plugin interface.

Submission data and bot tokens are not sent to GitHub during update checks.

## Feedback

Bug reports and development suggestions: [Issues](https://github.com/c0dx-dev/tgnotify/issues).

Reports should include TGNotify, WordPress, PHP and relevant integration versions, the delivery mode, queue status, conditions for reproducing the issue and relevant diagnostic information.

Public reports must not contain tokens, passwords, customer data, private URLs or complete production logs. See [SECURITY.md](SECURITY.md) for vulnerability reporting.

## Changelog

[CHANGELOG.md](CHANGELOG.md)

## License

The source code of c0dx: TGNotify is distributed under the [MIT License](LICENSE).

The plugin is provided “as is”, without warranty. Liability is limited in accordance with the license and applicable law.

Developed by [c0dx](https://c0dx.ru/).
