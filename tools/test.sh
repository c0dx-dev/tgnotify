#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
php -v
find tgnotify tests -type f -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/updater.php
php tests/plugin.php --constants
php tests/plugin.php --without-wc
php tests/plugin.php --without-cf7
php tests/plugin.php --without-wc --without-cf7
