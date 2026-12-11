#!/usr/bin/env bash
# Check a DeVorbaWP release zip before it is signed (bin/release.sh): unzip must read it, it must
# not be empty, every entry must be inside devorbawp/, and devorbawp/devorbawp.php must be there.
# Usage: bin/check-zip.sh <zip>
set -euo pipefail
ZIP="${1:-}"
[ -n "$ZIP" ] && [ -f "$ZIP" ] || { echo "ERROR: zip not found: '$ZIP'" >&2; exit 1; }
LISTING="$(unzip -Z1 "$ZIP" 2>/dev/null)" || { echo "ERROR: unzip could not read $ZIP" >&2; exit 1; }
[ -n "$LISTING" ] || { echo "ERROR: $ZIP is empty" >&2; exit 1; }
OUTSIDE="$(printf '%s\n' "$LISTING" | grep -v '^devorbawp/' || true)"
[ -z "$OUTSIDE" ] || { echo "ERROR: $ZIP has entries outside devorbawp/: $(printf '%s' "$OUTSIDE" | head -3 | tr '\n' ' ')" >&2; exit 1; }
printf '%s\n' "$LISTING" | grep -qx 'devorbawp/devorbawp.php' || { echo "ERROR: $ZIP has no devorbawp/devorbawp.php" >&2; exit 1; }
echo "Zip OK: $(printf '%s\n' "$LISTING" | wc -l | tr -d ' ') entries in devorbawp/"
