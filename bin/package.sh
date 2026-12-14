#!/usr/bin/env bash
# Release zip of the plugin: builds the admin app with the locked dependencies, then zips only what
# the plugin needs at run time into dist/devorbawp-<version>.zip (one devorbawp/ folder inside, as
# WordPress installs it). Left out: src/, node_modules/, tests/, tools/, bin/ (development
# scripts), .dev/, internal docs and the build and test configuration. With DEVORBA_RELEASED
# (YYYY-MM-DDTHH:MM:SSZ, set by bin/release.sh) the zip also gets release.json (bin/release-stamp.sh).
# Usage: bash bin/package.sh
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"

bash bin/build.sh

VERSION="$(sed -n "s/^define( 'DEVORBA_VERSION', '\([^']*\)' );$/\1/p" devorbawp.php)"
HEADER_VERSION="$(sed -n 's/^ \* Version: *//p' devorbawp.php)"
if [ -z "$VERSION" ] || [ "$VERSION" != "$HEADER_VERSION" ]; then
	echo "The plugin header version ($HEADER_VERSION) and DEVORBA_VERSION ($VERSION) differ." >&2
	exit 1
fi
for file in build/admin/index.js build/admin/index.asset.php build/vendor/react-jsx-runtime.js; do
	[ -f "$file" ] || { echo "Missing $file after the build." >&2; exit 1; }
done

# What ships: the plugin files, the built app, translations, assets, blocks and the user docs.
INCLUDE=(
	devorbawp.php
	uninstall.php
	README.md
	LICENSE
	includes
	assets
	blocks
	build
	languages
	docs/migration-guide.md
	docs/migration-guide.ro.md
)

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/devorbawp"
for path in "${INCLUDE[@]}"; do
	[ -e "$path" ] || { echo "Missing $path." >&2; exit 1; }
	rsync -a --relative --exclude='.DS_Store' "./$path" "$STAGE/devorbawp/"
done

# Release time (bin/release.sh sets DEVORBA_RELEASED): bundled as release.json for the details window.
if [ -n "${DEVORBA_RELEASED:-}" ]; then
	bash bin/release-stamp.sh "$STAGE/devorbawp" "$VERSION" "$DEVORBA_RELEASED"
fi

mkdir -p dist
ZIP="$ROOT/dist/devorbawp-${VERSION}.zip"
rm -f "$ZIP"
(cd "$STAGE" && zip -qrX "$ZIP" devorbawp)
echo "$ZIP ($(unzip -l "$ZIP" | tail -1 | awk '{ print $2 }') files, $(du -h "$ZIP" | cut -f1 | tr -d ' '))"
