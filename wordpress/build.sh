#!/bin/sh
# Construit l'extension prête à installer : le SDK PHP est copié dans lib/, puis dist/error-explorer-<version>.zip.
set -eu
cd "$(dirname "$0")"
plugin=error-explorer
version=$(sed -n "s/^ \* Version: *//p" "$plugin/error-explorer.php")
rm -rf "$plugin/lib" "$plugin/assets" dist
mkdir -p "$plugin/lib" "$plugin/assets" dist
cp -R ../php/src/. "$plugin/lib/"
cp ../php/LICENSE "$plugin/lib/LICENSE"
# SDK navigateur (construit dans ../browser, embarqué par le SDK PHP).
cp ../php/resources/error-explorer.min.js "$plugin/assets/error-explorer.min.js"
(cd . && zip -qr "dist/$plugin-$version.zip" "$plugin" -x "*.DS_Store")
echo "dist/$plugin-$version.zip"
