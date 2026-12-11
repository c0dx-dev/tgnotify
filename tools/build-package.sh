#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build
rm -rf build/tgnotify build/tgnotify.zip
mkdir -p build/tgnotify
cp tgnotify/tgnotify.php tgnotify/updater.php tgnotify/about.html tgnotify/.htaccess LICENSE build/tgnotify/
(cd build && zip -q -r tgnotify.zip tgnotify)
unzip -t build/tgnotify.zip
diff -u <(printf '%s\n' 'tgnotify/' 'tgnotify/.htaccess' 'tgnotify/LICENSE' 'tgnotify/about.html' 'tgnotify/tgnotify.php' 'tgnotify/updater.php' | sort) <(unzip -Z1 build/tgnotify.zip | sort)
