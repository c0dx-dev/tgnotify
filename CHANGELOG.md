# Changelog

All notable changes to this project are documented in this file.

## 3.0.0

First stable release of c0dx: TGNotify. A clean installation is required when replacing older builds that used a different main PHP filename. Routine updates between builds using the current database-backed queue preserve settings and delivery data. Before upgrading from a build using the old transient queue (including the published 2.3.1 beta releases), finish or deliberately clear outstanding deliveries on the previous version and wait for any active delivery requests to finish. Legacy pending jobs are not imported automatically.

- Replaced transient-based delivery storage with a dedicated InnoDB queue, including atomic job admission and worker claims, bounded processing, retries for eligible undelivered recipients and safe cleanup.
- Reworked WooCommerce event identity and deduplication to distinguish new orders from subsequent valid status transitions across CPT and HPOS.
- Improved delivery diagnostics, validation, escaping and handling of sensitive information.
- Reworked the administration interface with responsive layout, delivery and update status cards, semantic status indicators, modal dialogs, a sticky save panel and floating action-result notices.
- Added independent notification controls for new WooCommerce orders, subsequent order status changes and Contact Form 7, with explicit dependency availability.
- Added explicit selection of all or individual CF7 forms and discovery of supported form fields.
- Improved recipient management, bulk entry and chat ID help.
- Added editable standard templates, native WordPress code editor support, character counts and explicit default/custom states. Existing custom templates are preserved.
- Added localized order event titles, order status labels and an optional customer-note placeholder.
- Extended synthetic order and CF7 tests and added multiline custom test messages with independent formatting and length-check examples.
- Added a native WordPress update action when a valid compatible update is offered.
- Revised Russian and English documentation and bundled help.

Operational limits: Telegram permits 4096 characters after parsing formatting; oversized notifications are not automatically truncated or split. Background delivery depends on WP-Cron. Before changing the bot token or recipients, finish or explicitly cancel outstanding jobs and check the queue. An in-progress request cannot be recalled reliably. Extended configuration-change and lifecycle handling remain outside this release.

## 2.3.1-beta.2

Pre-release; not intended for production use.

- Updated English and Russian documentation and bundled help.
- Clarified installation, updates, notification limits and privacy guidance.
- Corrected formatting examples and expanded Chat ID guidance.

## 2.3.1-beta.1

Pre-release; not intended for production use.

- Added update check results and a compact update status panel, with Russian translations for update controls.
- Added native WordPress updates from GitHub Releases.
- Added package digest verification and a manual update check.
- Standardized the product name as c0dx: TGNotify and the author name as c0dx.
- Standardized the plugin filename, text domain, settings, hooks and internal identifiers. A clean installation is required when replacing earlier builds; settings from earlier builds are not migrated.
- Added the dedicated Update URI and an installable ZIP build check.
- Updated the WordPress admin menu icon.

## 2.3.0

- Moved the settings page to a top-level WordPress admin menu.
- Added a Settings link on the Plugins screen.
- Added a direct link to @BotFather.
- Replaced the plain Chat ID list with named recipient rows.
- Added recipient row creation and deletion with confirmation.
- Added bulk Chat ID import with optional `ID | Name` labels.
- Preserved compatibility with legacy Chat ID storage and `TN_TELEGRAM_CHAT_IDS`.
- Expanded Chat ID guidance and bundled documentation.

## 2.2.0

- Fixed Telegram delivery error handling and queue retries.
- Retried only failed destinations after partial delivery errors.
- Marked order notifications as processed only after confirmed delivery.
- Added WooCommerce HPOS compatibility through the order CRUD API.
- Removed the runtime dependency on PHP `mbstring`.
- Improved Bot Token handling when configured through `wp-config.php`.
- Stopped storing complete successful Telegram API responses.
- Updated CF7 field filtering, MarkdownV2 escaping and bundled documentation.

## 2.1.1

- Public baseline before the delivery, compatibility and admin-interface updates.
