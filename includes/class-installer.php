<?php
/**
 * Database schema installer.
 *
 * @package DeVorba
 */

namespace DeVorba;

defined( 'ABSPATH' ) || exit;

class Installer {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_translations';
	}

	/**
	 * Log of the WPML import: kind 'group' maps a WPML trid to its DeVorba group_id (so a group
	 * split over several batches stays one group); kind 'skip' records a row that was not
	 * imported (translation_id, element, lang) with the reason.
	 */
	public static function import_log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_import_log';
	}

	/**
	 * Decisions taken BEFORE install() (which stores the new schema version), from the schema
	 * version stored before ($from; 0 on a new install). The schema-7 decision writes the
	 * WooCommerce switch: written after the version bump, a concurrent request would see schema 7,
	 * skip maybe_install(), boot with the switch off, cache the config without WooCommerce and run
	 * maybe_upgrade() (rewrite rules without the shop routes) before this request turned it on.
	 * The translations table exists at schema 6, so the decision can read it here.
	 */
	public static function decide( int $from ): void {
		if ( $from > 0 && $from < 7 ) {
			// Schema 7 (0.8, WooCommerce switch, off by default): a site updated with translated
			// shop items keeps its shop translated. Decided once.
			Integrations\Woocommerce\Toggle::decide_for_existing_site();
		}
	}

	/**
	 * Data migrations after install() from the schema version stored before it ($from; 0 on a new
	 * install). Shared by activation and the upgrade on load, so an update done by deactivating
	 * and activating the plugin migrates too.
	 */
	public static function migrate( int $from ): void {
		if ( $from > 0 && $from < 5 ) {
			// Schema 5 (admin-only strings): classify the registered strings from their stored
			// locations, without a rescan; ask for one when theme or plugin strings have none.
			Strings\Store::classify_from_locations();
			if ( Plugin::strings_need_rescan() ) {
				update_option( Plugin::RESCAN_NOTICE, 1, false );
			}
		}
		// Schema 6 (WooCommerce, 0.7): language rows of the types translatable through the
		// WooCommerce config, attribute labels, the one-time stock alignment of 0.6.x translations
		// and the group review figures. Queued, it runs once WooCommerce is loaded.
		Integrations\Woocommerce\Upgrade::migrate( $from );
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_id bigint(20) unsigned NOT NULL,
  element_type varchar(60) NOT NULL,
  element_id bigint(20) unsigned NOT NULL,
  lang varchar(10) NOT NULL,
  source_lang varchar(10) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY element (element_type,element_id),
  KEY group_lang (group_id,lang),
  KEY type_lang (element_type,lang)
) {$charset};";
		dbDelta( $sql );

		$strings      = $wpdb->prefix . 'devorba_strings';
		$translations = $wpdb->prefix . 'devorba_string_translations';
		// Schema 5: auto_admin (1 = the last scan found the string only in admin code,
		// Scanner::is_admin_file()) and scope (0 = automatic, 1 = admin only, 2 = front end, set by
		// hand). Store::ADMIN_ONLY_SQL combines them.
		dbDelta(
			"CREATE TABLE {$strings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  domain varchar(190) NOT NULL,
  context varchar(190) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL,
  value longtext NOT NULL,
  lang varchar(10) NOT NULL,
  key_hash char(32) NOT NULL,
  auto_admin tinyint(1) unsigned NOT NULL DEFAULT 0,
  scope tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY key_hash (key_hash),
  KEY domain (domain)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$translations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  string_id bigint(20) unsigned NOT NULL,
  lang varchar(10) NOT NULL,
  value longtext NOT NULL,
  updated datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY string_lang (string_id,lang),
  KEY lang (lang)
) {$charset};"
		);

		// Schema 4: where each scanned string appears in the code (at most a few file:line per string).
		$locations = $wpdb->prefix . 'devorba_string_locations';
		dbDelta(
			"CREATE TABLE {$locations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  string_id bigint(20) unsigned NOT NULL,
  file varchar(255) NOT NULL,
  line int(10) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY string_id (string_id)
) {$charset};"
		);

		$log = self::import_log_table();
		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  trid bigint(20) unsigned NOT NULL DEFAULT 0,
  translation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  group_id bigint(20) unsigned NOT NULL DEFAULT 0,
  element_type varchar(60) NOT NULL DEFAULT '',
  element_id bigint(20) unsigned NOT NULL DEFAULT 0,
  lang varchar(10) NOT NULL DEFAULT '',
  reason varchar(40) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY entry (kind,trid,translation_id),
  KEY reason (kind,reason)
) {$charset};"
		);

		update_option( 'devorba_db_version', DEVORBA_DB_VERSION );
	}
}
