#!/usr/bin/env bash
# Builds the admin app (src/ -> build/) with the locked npm dependencies.
set -euo pipefail
cd "$(dirname "$0")/.."
# Deprecation notices of transitive @wordpress/scripts dependencies are not actionable here.
npm ci --no-audit --no-fund --loglevel=error
npm run build
