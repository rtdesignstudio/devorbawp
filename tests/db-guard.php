<?php
/**
 * The integration tests really DROP {prefix}icl_* tables, and the smoke and end-to-end tests reset
 * their whole database, while real WPML sites live on the same MySQL server: they may only ever run
 * on the dedicated development databases below (devorba_e2e and devorba_wp65: the end-to-end sites
 * of bin/e2e-site.sh, on the latest WordPress and on WordPress 6.5). Used by tests/wp/run.php and
 * bin/e2e-site.sh, checked by tests/unit/test-db-guard.php.
 */

const DEVORBA_TEST_DATABASES = array( 'devorba_test', 'devorba_smoke', 'devorba_e2e', 'devorba_wp65' );

/**
 * True when $name is one of the dedicated test databases (exact match).
 */
function devorba_test_db_allowed( string $name ): bool {
	return in_array( $name, DEVORBA_TEST_DATABASES, true );
}
