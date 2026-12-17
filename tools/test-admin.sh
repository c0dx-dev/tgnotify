#!/usr/bin/env bash
# Focused admin verification on the disposable runner's native MySQL.
set -euo pipefail
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
curl --fail --silent --show-error --location --retry 3 "https://wordpress.org/wordpress-6.8.tar.gz" -o "$work/wp.tar.gz"
tar -xzf "$work/wp.tar.gz" -C "$work"
export TGNOTIFY_WP_ROOT="$work/wordpress"
export TGNOTIFY_DB_TEST=1
cat > "$TGNOTIFY_WP_ROOT/wp-config.php" <<'PHP'
<?php
define('DB_NAME','tgnotify');
define('DB_USER','tgnotify');
define('DB_PASSWORD','test-db');
define('DB_HOST','localhost');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_DEBUG',false);
define('WP_HOME','http://example.test');
define('WP_SITEURL','http://example.test');
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISABLE_WP_CRON',true);
$table_prefix='tgadmin_';
$_SERVER['HTTP_HOST']='example.test';
$_SERVER['REQUEST_URI']='/';
$_SERVER['SERVER_NAME']='example.test';
$_SERVER['SERVER_PORT']='80';
if (!defined('ABSPATH')) { define('ABSPATH',__DIR__.'/'); }
require ABSPATH.'wp-settings.php';
PHP
unzip -q build/tgnotify.zip -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
# Prepare a real WordPress installation and empty queue for the settings page.
# This is fixture setup, not the queue regression suite.
php <<'PHP'
<?php
define('WP_INSTALLING', true);
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', static fn() => new WP_Error('offline', 'Test is offline'));
wp_install('TGNotify admin test', 'admin_fixture', 'admin@example.test', false, '', 'synthetic-password');
wp_installing(false);
require_once WP_PLUGIN_DIR.'/tgnotify/tgnotify.php';
C0DX_TGNotify::initialize_event_sources();
if (get_option('tgnotify_event_sources_v1') !== ['wc_new'=>false,'wc_status'=>false,'cf7'=>false]) {
    throw new RuntimeException('Unexpected clean installation defaults');
}
$ready = C0DX_TGNotify_Queue_Schema::ensure();
if (true !== $ready) {
    throw new RuntimeException('Cannot prepare admin queue fixture: '.(is_wp_error($ready) ? $ready->get_error_code() : 'unknown'));
}
PHP
php tests/localization.php php
php tests/localization.php mo

# Only the integration affected by the current substage is exercised.
if [ "${TGNOTIFY_TEST_UI_SECOND_REFINEMENT:-0}" = "1" ]; then
  php tests/ui-second-refinement.php
fi
if [ "${TGNOTIFY_TEST_UI_REFINEMENT:-0}" = "1" ]; then
  php tests/ui-refinement.php
fi
if [ "${TGNOTIFY_TEST_UPDATE_UI:-0}" = "1" ]; then
  php tests/update-ui.php
fi
if [ "${TGNOTIFY_TEST_MESSAGE:-0}" = "1" ]; then
  php tests/test-message.php
fi
if [ "${TGNOTIFY_TEST_EVENTS:-0}" = "1" ] || [ "${TGNOTIFY_TEST_EVENT_SETTINGS:-0}" = "1" ]; then
  php tests/event-sources.php
fi
if [ "${TGNOTIFY_TEST_EVENTS:-0}" = "1" ] || [ "${TGNOTIFY_TEST_WC_TEMPLATES:-0}" = "1" ]; then
  export TGNOTIFY_WC_VERSION=10.3.0
  curl --fail --silent --show-error --location --retry 3 "https://downloads.wordpress.org/plugin/woocommerce.$TGNOTIFY_WC_VERSION.zip" -o "$work/wc.zip"
  unzip -q "$work/wc.zip" -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  php tests/woocommerce-install.php
  php tests/woocommerce-install.php hpos
  if [ "${TGNOTIFY_TEST_WC_TEMPLATES:-0}" = "1" ]; then
    php tests/woocommerce-templates.php
  else
    php tests/woocommerce-events.php
  fi
fi
if [ "${TGNOTIFY_TEST_EVENTS:-0}" = "1" ] || [ "${TGNOTIFY_TEST_CF7_SETTINGS:-0}" = "1" ]; then
  export TGNOTIFY_CF7_VERSION=6.1
  curl --fail --silent --show-error --location --retry 3 "https://downloads.wordpress.org/plugin/contact-form-7.$TGNOTIFY_CF7_VERSION.zip" -o "$work/cf7.zip"
  unzip -q "$work/cf7.zip" -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  php tests/cf7-install.php
  php tests/cf7-real.php setup
  php tests/cf7-real.php success
  if [ "${TGNOTIFY_TEST_CF7_SETTINGS:-0}" = "1" ]; then
    php tests/cf7-real.php excluded
    php tests/cf7-settings.php
  else
    php tests/cf7-real.php disabled
  fi
fi
