<?php
/**
 * Removes plugin data on uninstall, only when DEVORBA_REMOVE_DATA is true: the translations
 * tables (elements, strings, string locations and the import log), the devorba_* options and transients (on multisite also the
 * updater's network state and cache; the anti-rollback counter devorba_manifest_issued is kept on purpose), the admin working language and the shop-switch message of every user,
 * the automatic-slug marker of translations,
 * then the rewrite rules (regenerated without language prefixes) and the object cache.
 *
 * @package DeVorba
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( defined( 'DEVORBA_REMOVE_DATA' ) && true === DEVORBA_REMOVE_DATA ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_translations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_strings" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_string_translations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_string_locations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_import_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	// Copies kept while an import started again runs (Import\Engine).
	foreach ( array( 'translations', 'strings', 'string_translations', 'string_locations', 'import_log' ) as $devorba_table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}devorba_{$devorba_table}_bak" ); // phpcs:ignore WordPress.DB
	}
	// devorba_manifest_issued is kept on purpose: it is the updater's anti-rollback counter (the
	// newest signed manifest seen per channel). Deleting it would let a reinstalled plugin accept
	// an older, validly signed manifest again. It is a single small option holding two timestamps.
	foreach ( array( 'devorba_', '_transient_devorba_', '_transient_timeout_devorba_', '_site_transient_devorba_', '_site_transient_timeout_devorba_' ) as $devorba_prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s", $wpdb->esc_like( $devorba_prefix ) . '%', 'devorba_manifest_issued' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	// Multisite: the updater's network-wide state and manifest cache live in sitemeta (same
	// exception for devorba_manifest_issued).
	if ( is_multisite() ) {
		delete_site_option( 'devorba_update_state' );
		foreach ( array( '_site_transient_devorba_update_manifest', '_site_transient_timeout_devorba_update_manifest' ) as $devorba_prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $devorba_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
	delete_metadata( 'user', 0, 'devorba_admin_lang', '', true );
	// The one-time message after switching the shop translation (Toggle::FLASH).
	delete_metadata( 'user', 0, 'devorba_woo_switched', '', true );
	// The automatic slug of translations (Slugs::AUTO_SLUG_META).
	delete_metadata( 'post', 0, '_devorba_auto_slug', '', true );
	delete_metadata( 'post', 0, '_devorba_published', '', true );
	delete_option( 'rewrite_rules' );
	if ( isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof WP_Rewrite ) {
		flush_rewrite_rules( false );
	}
	wp_cache_flush();
}
