<?php
/**
 * Import step "translations": the rows of icl_translations (posts and terms) become DeVorba
 * translation records, then every group gets a single original (V4).
 *
 * Two phases, each in batches:
 * - links: rows after the cursor (translation_id). Rows whose element is gone, whose type is not
 *   registered or whose language is not active are skipped and logged in the import log. The
 *   others are upserted on (element_type, element_id) with lang = language_code and, for now,
 *   WPML's source language. A trid seen for the first time gets a new group whose id is the id
 *   of its first row; the trid => group_id map is kept in the import log, so a group split over
 *   batches stays one group.
 * - normalize: groups after the cursor (group_id). The member in the default language becomes
 *   the original (source NULL), else the member with a NULL source and the lowest id, else the
 *   lowest id; the others get the original's language as source.
 *
 * Every write is an upsert or derived from stable ids, so a batch that dies half-way is simply
 * run again (the engine moves the cursor only after a batch returns). A failed query throws,
 * so the engine reports the step as failed and keeps the cursor. Lookups are done in bulk per
 * batch, writes with multi-row statements. WPML data is only read.
 *
 * Upserts use ON DUPLICATE KEY UPDATE col = VALUES(col): it works on MySQL 5.7, MySQL 8 (where
 * it is deprecated since 8.0.20 but still supported) and MariaDB, while the row-alias syntax
 * that replaces it needs MySQL 8.0.19+ and does not exist in MariaDB.
 *
 * @package DeVorba
 */

namespace DeVorba\Import\Steps;

use DeVorba\Core\Languages;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Import\Engine;
use DeVorba\Import\Source;
use DeVorba\Import\SwitcherMenus;
use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class TranslationsStep {

	/**
	 * State key of the current phase ('links' or 'normalize').
	 */
	const PHASE = 'translations_phase';

	/**
	 * Rows per multi-row statement.
	 */
	const CHUNK = 500;

	/**
	 * Skip reasons written to the import log.
	 */
	const MISSING      = 'missing';
	const UNREGISTERED = 'unregistered_type';
	const INACTIVE     = 'inactive_language';
	const MISMATCH     = 'type_mismatch';
	const MIXED        = 'mixed_types';

	public static function register(): void {
		Engine::register_step( 'translations', array( __CLASS__, 'run' ) );
	}

	/**
	 * Run one batch of the current phase.
	 *
	 * @param array $state Engine state.
	 * @param int   $batch Rows (links) or groups (normalize) per batch.
	 */
	public static function run( array $state, int $batch = 1000 ): array {
		$batch           = max( 1, $batch );
		$state['report'] = isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array();
		$state['totals'] = isset( $state['totals'] ) && is_array( $state['totals'] ) ? $state['totals'] : array();
		$report          = array_replace(
			array(
				'imported'   => 0,
				'skipped'    => array(),
				'normalized' => 0,
			),
			isset( $state['report']['translations'] ) && is_array( $state['report']['translations'] ) ? $state['report']['translations'] : array()
		);
		$phase           = isset( $state[ self::PHASE ] ) && 'normalize' === $state[ self::PHASE ] ? 'normalize' : 'links';
		$cursor          = isset( $state['cursor'] ) ? (int) $state['cursor'] : 0;

		if ( 'links' === $phase ) {
			$source = new Source();
			if ( ! isset( $state['totals']['translations'] ) ) {
				$state['totals']['translations'] = $source->translations_count();
			}
			$rows = $source->translations_batch( $cursor, $batch );
			if ( '' !== $GLOBALS['wpdb']->last_error ) {
				// An empty result after a failed read would end the phase early.
				throw new \RuntimeException( $GLOBALS['wpdb']->last_error );
			}
			if ( $rows ) {
				$result              = self::import_rows( $rows );
				$report['imported'] += $result['imported'];
				foreach ( $result['skipped'] as $reason => $n ) {
					$report['skipped'][ $reason ] = ( isset( $report['skipped'][ $reason ] ) ? $report['skipped'][ $reason ] : 0 ) + $n;
				}
				ksort( $report['skipped'] );
				$cursor = (int) end( $rows )['translation_id'];
			}
			if ( count( $rows ) < $batch ) {
				$phase  = 'normalize';
				$cursor = 0;
			}
		} else {
			$result                = self::normalize_batch( $cursor, $batch );
			$report['normalized'] += $result['changed'];
			$cursor                = $result['cursor'];
			if ( $result['groups'] < $batch ) {
				self::flush_cache();
				$state['report']['translations'] = $report;
				$state['cursor']                 = $cursor;
				unset( $state[ self::PHASE ] );
				$state = Engine::log(
					$state,
					sprintf(
						/* translators: 1: imported links, 2: skipped links, 3: normalised sources. */
						__( 'Translation links imported: %1$d imported, %2$d skipped, %3$d sources normalised.', 'devorba' ),
						$report['imported'],
						array_sum( $report['skipped'] ),
						$report['normalized']
					)
				);
				// The menu slots of the WPML language switcher become switcher items (idempotent:
				// the items of this import are found again when this batch runs again).
				$state['report']['switcher'] = SwitcherMenus::convert( new Source(), (string) (int) ( $state['started'] ?? 0 ) );
				$state['step_complete']      = true;
				return $state;
			}
		}

		$state['report']['translations'] = $report;
		$state['cursor']                 = $cursor;
		$state[ self::PHASE ]            = $phase;
		return $state;
	}

	/**
	 * Import a batch of icl_translations rows.
	 *
	 * @param array[] $rows translation_id, element_type, element_id, trid, language_code, source_language_code.
	 * @return array imported (int), skipped (reason => int).
	 */
	private static function import_rows( array $rows ): array {
		global $wpdb;
		$languages = array_map( 'strtolower', (array) Settings::get()['languages'] );
		$valid     = array();
		$skips     = array();
		$post_ids  = array();
		$tt_ids    = array();

		// A trid whose members have different element types keeps its majority type (ties: the
		// type of its first row); the other members are skipped. Counted over all WPML rows of the
		// trid, so every batch decides the same way.
		$majority = array();
		foreach ( ( new Source() )->trid_types( array_column( $rows, 'trid' ) ) as $trid => $types ) {
			if ( count( $types ) < 2 ) {
				continue;
			}
			uasort(
				$types,
				static function ( $a, $b ) {
					return $b[0] <=> $a[0] ?: $a[1] <=> $b[1];
				}
			);
			$majority[ $trid ] = (string) key( $types );
		}

		foreach ( $rows as $row ) {
			$type   = (string) $row['element_type'];
			$id     = null === $row['element_id'] ? 0 : (int) $row['element_id'];
			$lang   = strtolower( (string) $row['language_code'] );
			$source = null === $row['source_language_code'] || '' === (string) $row['source_language_code'] ? null : strtolower( (string) $row['source_language_code'] );
			$item   = array(
				'translation_id' => (int) $row['translation_id'],
				'trid'           => (int) $row['trid'],
				'type'           => $type,
				'id'             => $id,
				'lang'           => $lang,
				'source'         => $source,
			);
			// Source returns post_% and tax_% rows only (the others are counted by Analysis).
			if ( 0 === strpos( $type, 'post_' ) ) {
				$item['kind'] = 'post';
				$item['name'] = substr( $type, 5 );
				$registered   = post_type_exists( $item['name'] );
			} else {
				$item['kind'] = 'tax';
				$item['name'] = substr( $type, 4 );
				$registered   = taxonomy_exists( $item['name'] );
			}
			if ( isset( $majority[ $item['trid'] ] ) && $majority[ $item['trid'] ] !== $type ) {
				$skips[] = self::skip( $item, self::MIXED );
			} elseif ( $id <= 0 ) {
				$skips[] = self::skip( $item, self::MISSING );
			} elseif ( ! $registered ) {
				$skips[] = self::skip( $item, self::UNREGISTERED );
			} elseif ( ! in_array( $lang, $languages, true ) || null === Languages::get( $lang ) ) {
				$skips[] = self::skip( $item, self::INACTIVE );
			} else {
				if ( 'post' === $item['kind'] ) {
					$post_ids[] = $id;
				} else {
					$tt_ids[] = $id;
				}
				$valid[] = $item;
			}
		}

		// Which elements exist, and with which post type / taxonomy (two queries per batch).
		$posts = self::column_map( "SELECT ID AS k, post_type AS v FROM {$wpdb->posts} WHERE ID IN (%s)", $post_ids );
		$terms = self::column_map( "SELECT term_taxonomy_id AS k, taxonomy AS v FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN (%s)", $tt_ids );
		$keep  = array();
		foreach ( $valid as $item ) {
			$found = 'post' === $item['kind'] ? ( isset( $posts[ $item['id'] ] ) ? $posts[ $item['id'] ] : null ) : ( isset( $terms[ $item['id'] ] ) ? $terms[ $item['id'] ] : null );
			if ( null === $found ) {
				$skips[] = self::skip( $item, self::MISSING );
			} elseif ( $found !== $item['name'] ) {
				$skips[] = self::skip( $item, self::MISMATCH );
			} else {
				$keep[] = $item;
			}
		}

		self::write_links( $keep );
		self::write_skips( $skips );

		$skipped = array();
		foreach ( $skips as $skip ) {
			$skipped[ $skip['reason'] ] = ( isset( $skipped[ $skip['reason'] ] ) ? $skipped[ $skip['reason'] ] : 0 ) + 1;
		}
		return array(
			'imported' => count( $keep ),
			'skipped'  => $skipped,
		);
	}

	private static function skip( array $item, string $reason ): array {
		$item['reason'] = $reason;
		return $item;
	}

	/**
	 * Run "SELECT k, v ... IN (%s)" over integer ids, in chunks: [ k => v ].
	 *
	 * @param int[] $ids
	 */
	private static function column_map( string $sql, array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), self::CHUNK ) as $chunk ) {
			foreach ( self::select( sprintf( $sql, implode( ',', $chunk ) ) ) as $row ) {
				$out[ (int) $row['k'] ] = (string) $row['v'];
			}
		}
		return $out;
	}

	/**
	 * Upsert the rows that are kept, give the rows of new trids their group and log the trid map.
	 *
	 * @param array[] $items
	 */
	private static function write_links( array $items ): void {
		global $wpdb;
		if ( array() === $items ) {
			return;
		}
		$table = Installer::table();
		$log   = Installer::import_log_table();

		// trid => group_id of the trids met in earlier batches.
		$trids = array_values( array_unique( array_column( $items, 'trid' ) ) );
		$known = self::column_map( "SELECT trid AS k, group_id AS v FROM {$log} WHERE kind = 'group' AND trid IN (%s)", $trids );

		$values = array();
		foreach ( $items as $item ) {
			$group    = isset( $known[ $item['trid'] ] ) ? (int) $known[ $item['trid'] ] : 0;
			$values[] = $wpdb->prepare( '(%d, %s, %d, %s, ', $group, $item['type'], $item['id'], $item['lang'] )
				. ( null === $item['source'] ? 'NULL' : $wpdb->prepare( '%s', $item['source'] ) ) . ')';
		}
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			self::query(
				"INSERT INTO {$table} (group_id, element_type, element_id, lang, source_lang) VALUES " . implode( ',', $chunk )
				. ' ON DUPLICATE KEY UPDATE group_id = VALUES(group_id), lang = VALUES(lang), source_lang = VALUES(source_lang)'
			);
		}
		// The Overview numbers count these links.
		\DeVorba\Admin\Stats::forget();

		// New trids: the group id is the id of the group's first row (stable across re-runs).
		$fresh = array();
		foreach ( $items as $item ) {
			if ( ! isset( $known[ $item['trid'] ] ) ) {
				$fresh[] = $item;
			}
		}
		if ( array() === $fresh ) {
			return;
		}
		$ids = array();
		foreach ( array_chunk( $fresh, self::CHUNK ) as $chunk ) {
			$types = array_values( array_unique( array_column( $chunk, 'type' ) ) );
			$found = self::select(
				$wpdb->prepare(
					"SELECT id, element_type, element_id FROM {$table} WHERE element_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND element_id IN (' . implode( ',', array_map( 'intval', array_column( $chunk, 'id' ) ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$types
				)
			);
			foreach ( $found as $row ) {
				$ids[ $row['element_type'] . ':' . $row['element_id'] ] = (int) $row['id'];
			}
		}
		$groups  = array();
		$members = array();
		foreach ( $fresh as $item ) {
			$key = $item['type'] . ':' . $item['id'];
			if ( ! isset( $ids[ $key ] ) ) {
				continue;
			}
			$row_id                     = $ids[ $key ];
			$members[ $item['trid'] ][] = $row_id;
			$groups[ $item['trid'] ]    = isset( $groups[ $item['trid'] ] ) ? min( $groups[ $item['trid'] ], $row_id ) : $row_id;
		}
		$cases = array();
		foreach ( $members as $trid => $row_ids ) {
			foreach ( $row_ids as $row_id ) {
				$cases[ $row_id ] = $groups[ $trid ];
			}
		}
		foreach ( array_chunk( $cases, self::CHUNK, true ) as $chunk ) {
			$when = '';
			foreach ( $chunk as $row_id => $group ) {
				$when .= ' WHEN ' . (int) $row_id . ' THEN ' . (int) $group;
			}
			self::query( "UPDATE {$table} SET group_id = CASE id{$when} END WHERE id IN (" . implode( ',', array_map( 'intval', array_keys( $chunk ) ) ) . ')' );
		}
		$entries = array();
		foreach ( $groups as $trid => $group ) {
			$entries[] = '(\'group\', ' . (int) $trid . ', ' . (int) $group . ')';
		}
		foreach ( array_chunk( $entries, self::CHUNK ) as $chunk ) {
			self::query( "INSERT INTO {$log} (kind, trid, group_id) VALUES " . implode( ',', $chunk ) . ' ON DUPLICATE KEY UPDATE group_id = VALUES(group_id)' );
		}
	}

	/**
	 * Log the skipped rows (one entry per translation_id, upserted).
	 *
	 * @param array[] $items
	 */
	private static function write_skips( array $items ): void {
		global $wpdb;
		if ( array() === $items ) {
			return;
		}
		$log    = Installer::import_log_table();
		$values = array();
		foreach ( $items as $item ) {
			$values[] = $wpdb->prepare(
				"('skip', %d, %d, %s, %d, %s, %s)",
				$item['trid'],
				$item['translation_id'],
				substr( $item['type'], 0, 60 ),
				max( 0, $item['id'] ),
				substr( $item['lang'], 0, 10 ),
				$item['reason']
			);
		}
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			self::query(
				"INSERT INTO {$log} (kind, trid, translation_id, element_type, element_id, lang, reason) VALUES " . implode( ',', $chunk )
				. ' ON DUPLICATE KEY UPDATE element_type = VALUES(element_type), element_id = VALUES(element_id), lang = VALUES(lang), reason = VALUES(reason)'
			);
		}
	}

	/**
	 * V4 on the groups after $cursor (at most $batch groups).
	 *
	 * @return array groups (processed), changed (rows whose source changed), cursor (last group id).
	 */
	private static function normalize_batch( int $cursor, int $batch ): array {
		global $wpdb;
		$table  = Installer::table();
		$groups = array_map( 'intval', array_column( self::select( $wpdb->prepare( "SELECT DISTINCT group_id FROM {$table} WHERE group_id > %d ORDER BY group_id LIMIT %d", $cursor, $batch ) ), 'group_id' ) );
		if ( array() === $groups ) {
			return array(
				'groups'  => 0,
				'changed' => 0,
				'cursor'  => $cursor,
			);
		}
		$default = strtolower( (string) Settings::get()['default_language'] );
		$rows    = self::select( "SELECT id, group_id, lang, source_lang FROM {$table} WHERE group_id IN (" . implode( ',', $groups ) . ') ORDER BY id' );
		$by      = array();
		foreach ( $rows as $row ) {
			$by[ (int) $row['group_id'] ][] = $row;
		}
		$changes = array();
		foreach ( $by as $members ) {
			$original = null;
			foreach ( $members as $m ) {
				if ( $m['lang'] === $default ) {
					$original = $m;
					break;
				}
			}
			if ( null === $original ) {
				foreach ( $members as $m ) {
					if ( null === $m['source_lang'] ) {
						$original = $m;
						break;
					}
				}
			}
			if ( null === $original ) {
				$original = $members[0];
			}
			foreach ( $members as $m ) {
				$want = $m['id'] === $original['id'] ? null : (string) $original['lang'];
				if ( $want !== ( null === $m['source_lang'] ? null : (string) $m['source_lang'] ) ) {
					$changes[ (int) $m['id'] ] = $want;
				}
			}
		}
		foreach ( array_chunk( $changes, self::CHUNK, true ) as $chunk ) {
			$when = '';
			foreach ( $chunk as $id => $source ) {
				$when .= ' WHEN ' . (int) $id . ' THEN ' . ( null === $source ? 'NULL' : $wpdb->prepare( '%s', $source ) );
			}
			self::query( "UPDATE {$table} SET source_lang = CASE id{$when} END WHERE id IN (" . implode( ',', array_map( 'intval', array_keys( $chunk ) ) ) . ')' );
		}
		return array(
			'groups'  => count( $groups ),
			'changed' => count( $changes ),
			'cursor'  => (int) end( $groups ),
		);
	}

	/**
	 * Run a write; throw when it fails (the engine then keeps the cursor and reports the step).
	 *
	 * @throws \RuntimeException
	 */
	private static function query( string $sql ): void {
		global $wpdb;
		if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			throw new \RuntimeException( '' !== $wpdb->last_error ? $wpdb->last_error : 'Database write failed.' );
		}
	}

	/**
	 * Run a read; throw when it fails (an empty result must not be mistaken for missing elements).
	 *
	 * @throws \RuntimeException
	 */
	private static function select( string $sql ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error );
		}
		return (array) $rows;
	}

	/**
	 * Drop every cached translation record (the step wrote past the Translations API).
	 */
	private static function flush_cache(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( Translations::CACHE_GROUP );
		} else {
			wp_cache_flush();
		}
	}
}
