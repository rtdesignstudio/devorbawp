#!/usr/bin/env bash
# Write the release stamp of a release zip: <dir>/release.json, {"version":"X.Y.Z","released":
# "YYYY-MM-DDTHH:MM:SSZ"}. The plugin reads it (DeVorba\Admin\PluginRow::bundled_release()) for the
# "Last updated" time of its details window when no update offer brings the manifest's time.
# bin/package.sh calls it on the staging folder when DEVORBA_RELEASED is set (bin/release.sh does);
# the stamp is never committed (.gitignore).
# Usage: bin/release-stamp.sh <dir> <version> <UTC time>
set -euo pipefail
DIR="${1:-}"
VERSION="${2:-}"
RELEASED="${3:-}"
[ -n "$DIR" ] && [ -d "$DIR" ] || { echo "ERROR: release-stamp: no such folder '$DIR'" >&2; exit 1; }
echo "$VERSION" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$' || { echo "ERROR: release-stamp: invalid version '$VERSION'" >&2; exit 1; }
echo "$RELEASED" | grep -Eq '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$' || { echo "ERROR: release-stamp: the time must be UTC, YYYY-MM-DDTHH:MM:SSZ (got '$RELEASED')" >&2; exit 1; }
printf '{"version":"%s","released":"%s"}\n' "$VERSION" "$RELEASED" > "$DIR/release.json"
