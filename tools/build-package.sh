#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build
rm -rf build/tgnotify build/tgnotify.zip
mkdir -p build/tgnotify
mkdir -p build/tgnotify/languages
cp tgnotify/languages/tgnotify-ru_RU.l10n.php build/tgnotify/languages/
cp tgnotify/tgnotify.php tgnotify/updater.php tgnotify/about.html tgnotify/.htaccess LICENSE build/tgnotify/
(cd build && zip -q -r tgnotify.zip tgnotify)
unzip -t build/tgnotify.zip
diff -u <(printf '%s\n' 'tgnotify/' 'tgnotify/.htaccess' 'tgnotify/LICENSE' 'tgnotify/languages/' 'tgnotify/languages/tgnotify-ru_RU.l10n.php' 'tgnotify/about.html' 'tgnotify/tgnotify.php' 'tgnotify/updater.php' | sort) <(unzip -Z1 build/tgnotify.zip | sort)
