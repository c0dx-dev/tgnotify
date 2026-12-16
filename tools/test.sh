#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
php -v
plugin_dir="${TGNOTIFY_TEST_PLUGIN_DIR:-tgnotify}"
find "$plugin_dir" tests -type f -name '*.php' -print0 | xargs -0 -n1 php -l
for file in "$plugin_dir"/includes/*.php "$plugin_dir"/views/*.php; do
  # A direct include without WordPress must terminate before returning.
  php -r 'require $argv[1]; exit(1);' "$file"
done
php tools/check-l10n.php "$plugin_dir"
php tests/updater.php
php tests/plugin.php --constants
php tests/plugin.php --without-wc
php tests/plugin.php --without-cf7
php tests/plugin.php --without-wc --without-cf7
php tests/telegram-transport.php
