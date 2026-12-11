#!/usr/bin/env bash
# Runs the identifier check, unit tests, then WordPress integration tests. Exit 0 only if all pass.
set -e
cd "$(dirname "$0")/.."
# The admin app tests need the built bundle (build/ is not committed).
[ -f build/admin/index.asset.php ] || bash bin/build.sh
bash bin/lint-identifiers.sh
php tests/run.php
wp --path=.dev/wp eval-file tests/wp/run.php
