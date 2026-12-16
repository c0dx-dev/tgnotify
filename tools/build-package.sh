#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build
rm -rf build/tgnotify build/tgnotify.zip
mkdir -p build/tgnotify/includes build/tgnotify/languages build/tgnotify/views build/tgnotify/assets/css build/tgnotify/assets/js
files=(
  .htaccess
  about.html
  about.en.html
  tgnotify.php
  updater.php
  includes/settings.php
  includes/admin.php
  views/fields.php
  views/settings.php
  views/update-status.php
  assets/css/admin.css
  assets/js/admin.js
  includes/woocommerce.php
  includes/cf7.php
  includes/formatter.php
  includes/transport.php
  includes/telegram-transport.php
  includes/queue.php
  includes/queue-schema.php
  includes/recipient-routing.php
  includes/queue-store.php
  includes/queue-delivery.php
  includes/queue-cron.php
  includes/queue-lifecycle.php
  includes/diagnostics.php
  languages/tgnotify-ru_RU.l10n.php
  languages/tgnotify-ru_RU.po
  languages/tgnotify-ru_RU.mo
  languages/tgnotify.pot
)
for file in "${files[@]}"; do
  cp "tgnotify/$file" "build/tgnotify/$file"
done
cp LICENSE build/tgnotify/
(cd build && zip -q -r tgnotify.zip tgnotify)
unzip -t build/tgnotify.zip
diff -u <(printf '%s\n' 'tgnotify/' 'tgnotify/includes/' 'tgnotify/languages/' 'tgnotify/views/' 'tgnotify/assets/' 'tgnotify/assets/css/' 'tgnotify/assets/js/' 'tgnotify/LICENSE' "${files[@]/#/tgnotify/}" | sort) <(unzip -Z1 build/tgnotify.zip | sort)

# Exercise the extracted package, not just the source checkout.
package_dir=$(mktemp -d)
trap 'rm -rf "$package_dir"' EXIT
unzip -q build/tgnotify.zip -d "$package_dir"
TGNOTIFY_TEST_PLUGIN_DIR="$package_dir/tgnotify" bash tools/test.sh
