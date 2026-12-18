#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
image="$1"
wp_version=6.8
if [ "$#" -gt 1 ]; then wp_version="$2"; fi
work=$(mktemp -d)
container="tgnotify-db-$$"
trap 'docker rm -f "$container" >/dev/null 2>&1 || true; rm -rf "$work"' EXIT
docker run -d --name "$container" -p 127.0.0.1::3306 \
  -e MYSQL_ROOT_PASSWORD=test-root -e MYSQL_DATABASE=tgnotify \
  -e MYSQL_USER=tgnotify -e MYSQL_PASSWORD=test-db "$image"
port=$(docker port "$container" 3306/tcp | head -1 | cut -d: -f2)
export TGNOTIFY_DB_PORT="$port"
php -r '
mysqli_report(MYSQLI_REPORT_OFF);
for ($i=0; $i<90; ++$i) {
    $db=@new mysqli("127.0.0.1","tgnotify","test-db","tgnotify",(int)getenv("TGNOTIFY_DB_PORT"));
    if (!$db->connect_errno) { exit(0); }
    sleep(1);
}
fwrite(STDERR,"Database did not become ready\n"); exit(1);'
docker exec "$container" sh -c 'client=$(command -v mariadb || command -v mysql); "$client" -uroot -ptest-root -e "CREATE USER '\''tgnotify_dml'\''@'\''%'\'' IDENTIFIED BY '\''test-dml'\''; GRANT SELECT, INSERT, UPDATE, DELETE ON tgnotify.* TO '\''tgnotify_dml'\''@'\''%'\'';"'
curl --fail --silent --show-error --location --retry 3 "https://wordpress.org/wordpress-$wp_version.tar.gz" -o "$work/wp.tar.gz"
tar -xzf "$work/wp.tar.gz" -C "$work"
export TGNOTIFY_WP_ROOT="$work/wordpress"
export TGNOTIFY_DB_TEST=1
cat > "$TGNOTIFY_WP_ROOT/wp-config.php" <<'PHP'
<?php
define('DB_NAME','tgnotify');
define('DB_USER','tgnotify');
define('DB_PASSWORD','test-db');
define('DB_HOST','127.0.0.1:' . getenv('TGNOTIFY_DB_PORT'));
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_DEBUG',false);
define('WP_HOME','http://example.test');
define('WP_SITEURL','http://example.test');
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISABLE_WP_CRON',true);
$table_prefix=getenv('TGNOTIFY_DB_PREFIX') ?: 'tgtest_';
$_SERVER['HTTP_HOST']='example.test';
$_SERVER['REQUEST_URI']='/';
$_SERVER['SERVER_NAME']='example.test';
$_SERVER['SERVER_PORT']='80';
if (!defined('ABSPATH')) { define('ABSPATH',__DIR__.'/'); }
require ABSPATH.'wp-settings.php';
PHP
php tests/queue-schema.php
if [ -n "${TGNOTIFY_CF7_VERSION:-}" ]; then
  test "$#" -eq 2
  php -r 'if (PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION !== getenv("TGNOTIFY_CF7_PHP")) { throw new RuntimeException("Unexpected PHP version"); }'
  curl --fail --silent --show-error --location --retry 3 "https://downloads.wordpress.org/plugin/contact-form-7.$TGNOTIFY_CF7_VERSION.zip" -o "$work/cf7.zip"
  unzip -q "$work/cf7.zip" -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  if ! bash tools/build-package.sh > "$work/package.log" 2>&1; then
    cat "$work/package.log"
    exit 1
  fi
  unzip -q build/tgnotify.zip -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  php tests/cf7-install.php
  php tests/cf7-real.php setup
  # CF7 keeps one submission singleton per request: fresh processes, no reset by reflection.
  for scenario in success repeat skip invalid acceptance spam abort mail-failed excluded disabled markdown async oversize; do
    php tests/cf7-real.php "$scenario"
  done
  php tests/cf7-settings.php
  exit 0
fi
if [ "$#" -gt 2 ]; then
  wc_version="$3"
  curl --fail --silent --show-error --location --retry 3 "https://downloads.wordpress.org/plugin/woocommerce.$wc_version.zip" -o "$work/wc.zip"
  unzip -q "$work/wc.zip" -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  export TGNOTIFY_WC_VERSION="$wc_version"
  # Independent site prefixes: no cross-store migration or simulated data store.
  php tests/woocommerce-install.php
  php tests/woocommerce-install.php cpt
  php tests/woocommerce-real.php cpt
  export TGNOTIFY_DB_PREFIX=tghpos_
  php tests/queue-schema.php
  php tests/woocommerce-install.php
  php tests/woocommerce-install.php hpos
  php tests/woocommerce-real.php hpos
  # The lifecycle fixture loads source directly; the later admin-era tests
  # require the installed package in WP_PLUGIN_DIR.
  if ! bash tools/build-package.sh > "$work/package.log" 2>&1; then
    cat "$work/package.log"
    exit 1
  fi
  unzip -q build/tgnotify.zip -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
  php tests/woocommerce-templates.php
  php tests/woocommerce-events.php
  exit 0
fi
php tests/queue-admission.php
php tests/queue-leases.php
php tests/telegram-transport.php --wordpress
php tests/queue-delivery.php
php tests/recipient-routing.php
php tests/queue-maintenance.php
php tests/runtime.php
php tests/queue-system.php
# Use the actual release packaging script and WordPress's native updater in a
# disposable site. The initial package differs only in its synthetic older header.
if ! bash tools/build-package.sh > "$work/package.log" 2>&1; then
  cat "$work/package.log"
  exit 1
fi
export TGNOTIFY_TEST_UPGRADE_ZIP="$PWD/build/tgnotify.zip"
mkdir -p "$TGNOTIFY_WP_ROOT/wp-content/plugins"
unzip -q "$TGNOTIFY_TEST_UPGRADE_ZIP" -d "$TGNOTIFY_WP_ROOT/wp-content/plugins"
# Check the actual installed catalogs, using WordPress core's locale switcher.
php tests/localization.php php
php tests/localization.php mo
sed -i -E 's/^([[:space:]]*\*[[:space:]]*Version:).*/\1     0.0.1-beta.1/' "$TGNOTIFY_WP_ROOT/wp-content/plugins/tgnotify/tgnotify.php"
php tests/queue-upgrade.php
