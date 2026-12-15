<?php
/**
 * Helpers of the collation tests (test-collation.php, test-import-finish.php).
 *
 * ALTER TABLE commits the test transaction: devorba_coll_with() leaves the runner's transaction
 * first (nothing is written yet), changes the collations, runs the test in a transaction of its
 * own, then rolls the data back, restores every collation it changed and opens a transaction
 * again for the runner's ROLLBACK.
 */

use DeVorba\Installer;

/**
 * The other utf8mb4 collation than $collation (both exist on MySQL 5.6+ and MariaDB).
 */
function devorba_coll_other( string $collation ): string {
	return 'utf8mb4_unicode_ci' === $collation ? 'utf8mb4_unicode_520_ci' : 'utf8mb4_unicode_ci';
}

/**
 * Collation of a column ('' when unknown).
 */
function devorba_coll_column( string $table, string $column ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, $column ) );
}

/**
 * Definition of a core column, to change its collation and put it back (MODIFY keeps the rest).
 */
function devorba_coll_modify( string $table, string $column, string $collation ): void {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, $column ), ARRAY_A );
	$def = $row['COLUMN_TYPE'] . ' CHARACTER SET utf8mb4 COLLATE ' . $collation . ( 'NO' === $row['IS_NULLABLE'] ? ' NOT NULL' : '' ) . ( null === $row['COLUMN_DEFAULT'] ? '' : $wpdb->prepare( ' DEFAULT %s', $row['COLUMN_DEFAULT'] ) );
	$wpdb->query( "ALTER TABLE {$table} MODIFY {$column} {$def}" ); // phpcs:ignore WordPress.DB
}

/**
 * Run $fn with the collations changed by $setup (DDL), in a transaction of its own, then roll
 * the data back and restore the DeVorbaWP tables and the core columns as they were.
 */
function devorba_coll_with( callable $setup, callable $fn ): void {
	global $wpdb;
	// The only DeVorbaWP table the collation code changes (and the import log, recreated by a test).
	$before = array();
	foreach ( array( Installer::table(), Installer::import_log_table() ) as $table ) {
		$before[ $table ] = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	}
	$core = array(
		array( $wpdb->posts, 'post_type', devorba_coll_column( $wpdb->posts, 'post_type' ) ),
		array( $wpdb->term_taxonomy, 'taxonomy', devorba_coll_column( $wpdb->term_taxonomy, 'taxonomy' ) ),
	);
	$wpdb->query( 'ROLLBACK' );
	// What the rolled back writes left in the object cache is gone too.
	wp_cache_flush();
	try {
		$setup();
		$wpdb->query( 'START TRANSACTION' );
		// The failing queries are asserted, not printed.
		$suppress = $wpdb->suppress_errors( true );
		try {
			$fn();
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	} finally {
		$wpdb->query( 'ROLLBACK' );
		foreach ( $core as $col ) {
			if ( devorba_coll_column( $col[0], $col[1] ) !== $col[2] ) {
				devorba_coll_modify( $col[0], $col[1], $col[2] );
			}
		}
		foreach ( $before as $table => $collation ) {
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ) !== $collation ) {
				$wpdb->query( "ALTER TABLE {$table} CONVERT TO CHARACTER SET utf8mb4 COLLATE {$collation}" ); // phpcs:ignore WordPress.DB
			}
		}
		Installer::$context_override = null;
		wp_clear_scheduled_hook( Installer::ALIGN_HOOK );
		delete_transient( 'doing_cron' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", Installer::COLLATION_STATE, Installer::COLLATION_LOCK ) );
		wp_cache_flush();
		$wpdb->query( 'START TRANSACTION' );
	}
}

/**
 * The translations table converted to the other collation than wp_posts.post_type.
 */
function devorba_coll_mismatch_ours(): void {
	global $wpdb;
	$other = devorba_coll_other( devorba_coll_column( $wpdb->posts, 'post_type' ) );
	$wpdb->query( 'ALTER TABLE ' . Installer::table() . " CONVERT TO CHARACTER SET utf8mb4 COLLATE {$other}" ); // phpcs:ignore WordPress.DB
}

/**
 * Count the ALTER TABLE queries $fn runs.
 */
function devorba_coll_alters( callable $fn ): int {
	$n     = 0;
	$watch = static function ( $query ) use ( &$n ) {
		if ( 0 === stripos( ltrim( (string) $query ), 'ALTER TABLE' ) ) {
			$n++;
		}
		return $query;
	};
	add_filter( 'query', $watch, PHP_INT_MAX );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $watch, PHP_INT_MAX );
	}
	return $n;
}

/**
 * The pilot site: the core columns the joins read converted to the other collation than the
 * DeVorbaWP tables (an old install in utf8mb4_unicode_ci, DeVorbaWP in utf8mb4_unicode_520_ci).
 */
function devorba_coll_mismatch_core(): void {
	global $wpdb;
	$other = devorba_coll_other( devorba_coll_column( Installer::table(), 'element_type' ) );
	devorba_coll_modify( $wpdb->posts, 'post_type', $other );
	devorba_coll_modify( $wpdb->term_taxonomy, 'taxonomy', $other );
}

/**
 * SQL errors of the queries $fn runs: wpdb keeps only the last one, so each is read when the
 * next query starts (the query filter runs before wpdb::flush() clears it) and once at the end.
 *
 * @return string[]
 */
function devorba_coll_errors( callable $fn ): array {
	global $wpdb;
	$errors = array();
	$wpdb->flush();
	$watch = static function ( $query ) use ( &$errors, $wpdb ) {
		if ( '' !== $wpdb->last_error ) {
			$errors[] = $wpdb->last_error;
		}
		return $query;
	};
	$suppress = $wpdb->suppress_errors( true );
	add_filter( 'query', $watch, PHP_INT_MAX );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $watch, PHP_INT_MAX );
		$wpdb->suppress_errors( $suppress );
	}
	if ( '' !== $wpdb->last_error ) {
		$errors[] = $wpdb->last_error;
	}
	return array_values( array_unique( $errors ) );
}

