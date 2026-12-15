#!/usr/bin/env bash
# Runs the identifier check, unit tests, then WordPress integration tests. Exit 0 only if all pass.
#   bash bin/test.sh                  everything
#   bash bin/test.sh --filter woo-    only the integration test files whose name contains "woo-"
set -e
cd "$(dirname "$0")/.."
FILTER=""
if [ "${1:-}" = "--filter" ]; then
	FILTER="${2:?--filter needs a part of a test file name}"
fi
# The admin app tests need the built bundle (build/ is not committed).
[ -f build/admin/index.asset.php ] || bash bin/build.sh
if [ -z "$FILTER" ]; then
	bash bin/lint-identifiers.sh
	php tests/run.php
fi
# The test site boots with the WooCommerce integration on (off by default since 0.8.0), so the
# WooCommerce tests find it loaded; the switch tests turn it off inside their transaction.
wp --path=.dev/wp devorba integration woocommerce on >/dev/null
if [ -n "$FILTER" ]; then
	wp --path=.dev/wp eval-file tests/wp/run.php "$FILTER"
else
	wp --path=.dev/wp eval-file tests/wp/run.php
fi
