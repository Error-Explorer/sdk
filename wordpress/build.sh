#!/bin/sh
# Construit l'extension prête à installer : le SDK PHP est copié dans lib/, puis dist/error-explorer-<version>.zip.
set -eu
cd "$(dirname "$0")"
plugin=error-explorer
version=$(sed -n "s/^ \* Version: *//p" "$plugin/error-explorer.php")
rm -rf "$plugin/lib" dist
mkdir -p "$plugin/lib" dist
cp -R ../php/src/. "$plugin/lib/"
cp ../php/LICENSE "$plugin/lib/LICENSE"
(cd . && zip -qr "dist/$plugin-$version.zip" "$plugin" -x "*.DS_Store")
echo "dist/$plugin-$version.zip"
