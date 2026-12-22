<?php
/**
 * The translations that would make sprintf() throw (Format::UNSAFE): which strings are judged,
 * and the list of the stored ones.
 *
 * Judged: every string some code may pass to sprintf(), i.e. the gettext strings of every text
 * domain, and the strings themes and plugins register by name (devorba_translate_string() and the
 * WPML string functions). Never judged: the texts of the site itself, which are printed as they are, so "%" is only a character in them (is_content()):
 * options (admin_texts_*, the title and tagline), widget titles, WPML's context of the site's own
 * texts, ACF field labels and WooCommerce attribute labels.
 *
 * Store::maps() leaves the unsafe translations out of the map every lookup reads, so the source
 * text is shown. The stored translation is kept, to be corrected.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

use DeVorba\Integrations\Acf\Labels;
use DeVorba\Integrations\Woocommerce\Attributes;

defined( 'ABSPATH' ) || exit;

class FormatGuard {

	/**
	 * Whether a domain holds texts of the site, never a format some code passes to sprintf().
	 */
	public static function is_content( string $domain ): bool {
		return 0 === strpos( $domain, Sources::ADMIN_TEXTS_PREFIX )
			|| 0 === strpos( $domain, Labels::PREFIX )
			|| Attributes::DOMAIN === $domain
			|| in_array( $domain, Sources::SITE_DOMAINS, true );
	}

	/**
	 * Format::compare() for a string of $domain; OK for the texts of the site.
	 */
	public static function status( string $domain, string $source, string $translation, ?string $other_form = null ): string {
		if ( false === strpos( $source, '%' ) && ( null === $other_form || false === strpos( $other_form, '%' ) ) ) {
			return Format::OK;
		}
		return self::is_content( $domain ) ? Format::OK : Format::compare( $source, $translation, $other_form );
	}

	/**
	 * The stored translations with one of $statuses (Format::UNSAFE, Format::FEWER), in the order of
	 * the strings list: [ [ 'id', 'domain', 'context', 'source', 'lang', 'translation', 'status' ] ].
	 *
	 * A singular and its plural are two strings and nothing stored links them, so each one is
	 * compared with its own source here; ngettext compares with both (Gettext::lookup_plural()).
	 *
	 * @param string[] $langs    Languages, empty for all.
	 * @param string[] $statuses
	 */
	public static function find( array $langs = array(), array $statuses = array( Format::UNSAFE ) ): array {
		global $wpdb;
		$strings = Store::strings_table();
		$table   = Store::translations_table();
		$where   = 'LOCATE( %s, s.value ) > 0';
		$params  = array( '%' );
		if ( ! in_array( Format::FEWER, $statuses, true ) ) {
			$where   .= ' AND LOCATE( %s, t.value ) > 0';
			$params[] = '%';
		}
		if ( $langs ) {
			$where .= ' AND t.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')';
			$params = array_merge( $params, array_values( $langs ) );
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT s.id, s.domain, s.context, s.value AS source, t.lang, t.value AS translation FROM {$table} t INNER JOIN {$strings} s ON s.id = t.string_id WHERE {$where} ORDER BY s.domain, s.id, t.lang", $params ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$status = self::status( (string) $row['domain'], (string) $row['source'], (string) $row['translation'] );
			if ( in_array( $status, $statuses, true ) ) {
				$row['id']     = (int) $row['id'];
				$row['status'] = $status;
				$out[]         = $row;
			}
		}
		return $out;
	}
}
