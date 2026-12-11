<?php
function test_table_exists() {
	global $wpdb;
	devorba_assert_eq( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}devorba_translations'" ), $wpdb->prefix . 'devorba_translations', 'table created' );
	devorba_assert_eq( \DeVorba\Installer::table(), $wpdb->prefix . 'devorba_translations', 'Installer::table() returns prefixed name' );
}

function test_unique_index() {
	global $wpdb;
	$table = \DeVorba\Installer::table();
	$keys  = array();
	foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) {
		$keys[ $row['Key_name'] ]['unique']    = ( '0' === (string) $row['Non_unique'] );
		$keys[ $row['Key_name'] ]['columns'][] = $row['Column_name'];
	}
	$found_unique = false;
	$found_group  = false;
	$found_type   = false;
	foreach ( $keys as $k ) {
		if ( $k['unique'] && array( 'element_type', 'element_id' ) === $k['columns'] ) {
			$found_unique = true;
		}
		if ( ! $k['unique'] && array( 'group_id', 'lang' ) === $k['columns'] ) {
			$found_group = true;
		}
		if ( ! $k['unique'] && array( 'element_type', 'lang' ) === $k['columns'] ) {
			$found_type = true;
		}
	}
	devorba_assert( $found_unique, 'unique (element_type, element_id)' );
	devorba_assert( $found_group, 'key (group_id, lang)' );
	devorba_assert( $found_type, 'key (element_type, lang)' );
}

function test_db_version_option() {
	devorba_assert_eq( (int) get_option( 'devorba_db_version' ), DEVORBA_DB_VERSION, 'schema version stored' );
	global $wpdb;
	devorba_assert_eq( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}devorba_import_log'" ), $wpdb->prefix . 'devorba_import_log', 'import log table created (schema 3)' );
	devorba_assert_eq( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}devorba_string_locations'" ), $wpdb->prefix . 'devorba_string_locations', 'string locations table created (schema 4)' );
}

function test_wpml_guard_off_by_default() {
	devorba_assert_eq( \DeVorba\Plugin::wpml_active(), false, 'WPML guard inactive without WPML' );
	devorba_assert_eq( \DeVorba\Compat\Wpml\Guard::wpml_active(), false, 'Guard inactive without WPML' );
}

/**
 * Whether the stored rewrite rules contain a language-prefixed rule for en.
 */
function devorba_install_has_prefixed_rules(): bool {
	foreach ( array_keys( (array) get_option( 'rewrite_rules', array() ) ) as $regex ) {
		if ( 0 === strpos( (string) $regex, '(en' ) || false !== strpos( (string) $regex, '|en)' ) || 0 === strpos( (string) $regex, '(ru|en' ) ) {
			return true;
		}
	}
	return false;
}

function test_activation_regenerates_rewrite_rules() {
	devorba_test_langs();
	update_option( 'rewrite_rules', array( 'stale/?$' => 'index.php?stale=1' ) );
	\DeVorba\Plugin::activate();
	devorba_assert( ! in_array( 'stale/?$', array_keys( (array) get_option( 'rewrite_rules', array() ) ), true ), 'activation drops the stored rules' );
	$GLOBALS['wp_rewrite']->wp_rewrite_rules();
	devorba_assert( devorba_install_has_prefixed_rules(), 'rules regenerate with the language prefixes' );
}

function test_deactivation_removes_language_rules() {
	devorba_test_langs();
	flush_rewrite_rules( false );
	devorba_assert( devorba_install_has_prefixed_rules(), 'setup: prefixed rules stored' );
	try {
		\DeVorba\Plugin::deactivate();
		devorba_assert( ! devorba_install_has_prefixed_rules(), 'deactivation flushes the rules without language prefixes' );
		devorba_assert( false === has_filter( 'rewrite_rules_array', array( '\\DeVorba\\Core\\Router', 'filter_rewrite_rules' ) ), 'rewrite filter removed' );
	} finally {
		add_filter( 'rewrite_rules_array', array( '\\DeVorba\\Core\\Router', 'filter_rewrite_rules' ), 999 );
		flush_rewrite_rules( false );
	}
}

function test_version_change_flushes_rules_once() {
	devorba_test_langs();
	update_option( 'devorba_version', '0.0.1' );
	update_option( 'rewrite_rules', array( 'stale/?$' => 'index.php?stale=1' ) );
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( get_option( 'devorba_version' ), DEVORBA_VERSION, 'stored version updated' );
	devorba_assert( ! in_array( 'stale/?$', array_keys( (array) get_option( 'rewrite_rules', array() ) ), true ), 'version change flushes the rules' );
	update_option( 'rewrite_rules', array( 'kept/?$' => 'index.php?kept=1' ) );
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert( in_array( 'kept/?$', array_keys( (array) get_option( 'rewrite_rules', array() ) ), true ), 'same version: rules left alone' );
}
