#!/usr/bin/env bash
# Copies the flags of the mapped countries (includes/core/data/languages.php, last column) from the
# flag-icons package (MIT, 4:3 SVG) into assets/flags/, with the package license. The SVGs are
# committed: the plugin never reads node_modules at runtime. Run after changing the country map.
set -euo pipefail
cd "$(dirname "$0")/.."
src=node_modules/flag-icons
[ -d "$src/flags/4x3" ] || npm ci --no-audit --no-fund --loglevel=error
rm -f assets/flags/*.svg
grep -oE "(true|false), '[a-z-]+' \)," includes/core/data/languages.php | cut -d"'" -f2 | sort -u | while read -r country; do
	cp "$src/flags/4x3/$country.svg" "assets/flags/$country.svg"
done
cp "$src/LICENSE" assets/flags/LICENSE
echo "Copied $(ls assets/flags/*.svg | wc -l | tr -d ' ') flags."
