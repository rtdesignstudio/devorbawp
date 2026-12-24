<?php
/**
 * The imported translations that will not be shown because they would make sprintf() throw
 * (Strings\Format::UNSAFE), and those that drop arguments (shown, to be checked): counted by the strings
 * step for the report, and by the dry run from the WPML tables. They are imported unchanged, to be
 * corrected on the Strings screen.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Strings\Format;
use DeVorba\Strings\FormatGuard;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class FormatReport {

	/**
	 * Most translations listed (the total counts them all), and characters kept of each source.
	 */
	const MAX_LISTED = 50;
	const MAX_SOURCE = 160;

	/**
	 * Empty result: total and list (domain, source, lang) of the unsafe ones, number and list of
	 * the ones that drop arguments.
	 */
	const NONE = array(
		'total'      => 0,
		'list'       => array(),
		'fewer'      => 0,
		'fewer_list' => array(),
	);

	/**
	 * Judge one translation and count it in $out (NONE, or the result so far).
	 */
	public static function add( array $out, string $domain, string $source, string $lang, string $translation ): array {
		$status = FormatGuard::status( $domain, $source, $translation );
		if ( Format::FEWER === $status ) {
			return self::count( $out, 'fewer', 'fewer_list', $domain, $source, $lang );
		}
		return Format::UNSAFE === $status ? self::count( $out, 'total', 'list', $domain, $source, $lang ) : $out;
	}

	/**
	 * Count a translation, and list it while there is room.
	 */
	private static function count( array $out, string $total, string $list, string $domain, string $source, string $lang ): array {
		++$out[ $total ];
		// An import started before 0.9.4 has no list of the ones that drop arguments.
		$out[ $list ] = $out[ $list ] ?? array();
		if ( count( $out[ $list ] ) < self::MAX_LISTED ) {
			$out[ $list ][] = array(
				'domain' => $domain,
				'source' => mb_substr( $source, 0, self::MAX_SOURCE, 'UTF-8' ),
				'lang'   => $lang,
			);
		}
		return $out;
	}

	/**
	 * What the strings step will report, read from the WPML tables (dry run). Nothing is written.
	 *
	 * @param bool $all_domains The strings of missing plugins and themes are imported too.
	 */
	public static function from_wpml( Source $source, bool $all_domains = false ): array {
		global $wpdb;
		$out = self::NONE;
		if ( ! $source->table_exists( 'strings' ) || ! $source->table_exists( 'string_translations' ) ) {
			return $out;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.context, s.name, s.value, t.language, t.value AS translation FROM ' . $source->table( 'strings' ) . ' s JOIN ' . $source->table( 'string_translations' ) . ' t ON t.string_id = s.id'
				. ' WHERE LOCATE( %s, s.value ) > 0 AND ' . Source::importable_sql() . ' AND ' . Source::usable_status_sql( 't' ) . " AND t.value IS NOT NULL AND t.value <> '' AND " . Source::other_language_sql( 's', 't' ) . ' ORDER BY s.id, t.id',
				'%'
			),
			ARRAY_A
		);
		$active  = array_fill_keys( array_map( 'strtolower', $source->active_languages() ), true );
		$missing = $all_domains ? array() : array_fill_keys( StringDomains::missing( array_values( array_unique( array_map( 'strval', array_column( (array) $rows, 'context' ) ) ) ) ), true );
		foreach ( (array) $rows as $row ) {
			$domain = (string) $row['context'];
			$lang   = strtolower( (string) $row['language'] );
			if ( 'WordPress' === $domain && Store::gettext_name( (string) $row['value'] ) === (string) $row['name'] ) {
				$domain = 'default';
			}
			if ( isset( $active[ $lang ] ) && ! isset( $missing[ $domain ] ) && 0 !== strpos( $domain, 'gutenberg-' ) ) {
				$out = self::add( $out, $domain, (string) $row['value'], $lang, (string) $row['translation'] );
			}
		}
		return $out;
	}

	/**
	 * A stored result, checked (the report is read back from an option).
	 *
	 * @param mixed $value
	 */
	public static function clean( $value ): array {
		$out = self::NONE;
		if ( ! is_array( $value ) ) {
			return $out;
		}
		$out['total'] = isset( $value['total'] ) ? (int) $value['total'] : 0;
		$out['fewer'] = isset( $value['fewer'] ) ? (int) $value['fewer'] : 0;
		foreach ( array( 'list', 'fewer_list' ) as $list ) {
			foreach ( isset( $value[ $list ] ) && is_array( $value[ $list ] ) ? $value[ $list ] : array() as $row ) {
				if ( is_array( $row ) && isset( $row['domain'], $row['source'], $row['lang'] ) ) {
					$out[ $list ][] = array_map( 'strval', $row );
				}
			}
		}
		return $out;
	}
}
