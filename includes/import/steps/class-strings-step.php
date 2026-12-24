<?php
/**
 * Import step "strings": WPML String Translation strings become DeVorba strings and string
 * translations.
 *
 * Batches go by icl_strings.id. Source::strings_batch returns the strings outside packages (and
 * those of ACFML's field group packages) that have at least one usable, non-empty translation:
 * complete (status 10) or needing an update (status 3, which WPML still shows; 0.9.2, counted in
 * the report as needs_update), with those translations only (W2). Mapping: domain = context,
 * name = name, context = gettext_context (NULL -> ''), value = value, lang = language (as is,
 * lowercased: a string registered with the wrong source language keeps it). Translations are
 * kept for the active languages, the default one included (U7); the others are counted as skipped.
 *
 * The context WordPress holds the gettext strings of the default text domain (a theme's
 * `__( 'Statut' )`, named md5 of the text): they go to the domain default (0.9.2). Its other
 * strings are skipped and reported as wordpress: the URL slugs (handled by the settings step) and
 * the taxonomy labels. The report counts them as core_gettext. The ACF field group strings keep their context as the domain
 * (acf-field-group-{id}) and their name (report: acf_labels); Integrations\Acf\Labels shows them.
 *
 * Skipped and reported: translations into the string's own language (own_language, 0.9.6: WPML
 * never shows them), gutenberg-* contexts, strings of other packages (never read), strings of
 * a plugin or theme that is not installed here (missing_domain, see StringDomains; the report
 * lists them per domain in missing_domains; opts.all_string_domains imports them), and strings
 * whose domain, context or name is longer than Store::MAX_KEY_LENGTH (never truncated).
 *
 * A translation that would make the caller's sprintf() throw is imported as it is, but never shown
 * (Strings\FormatGuard): the report lists those, and counts the ones that drop arguments
 * (formats, FormatReport).
 *
 * The id of every DeVorba string a WPML string landed on is logged in the import log (kind
 * string, trid = DeVorba string id): the verification counts those, not the whole table, since
 * themes and plugins register strings on every request while the import runs.
 *
 * Writes are multi-row upserts per batch (strings keep the value of an existing key; a
 * translation is overwritten), so a batch that dies half-way is simply run again; the engine
 * moves the cursor only after a batch returns. A failed query throws, so the step fails and
 * keeps its cursor. The strings version is bumped once, when the step completes. WPML data is
 * only read.
 *
 * @package DeVorba
 */

namespace DeVorba\Import\Steps;

use DeVorba\Core\Languages;
use DeVorba\Core\Settings;
use DeVorba\Import\Engine;
use DeVorba\Import\FormatReport;
use DeVorba\Import\Source;
use DeVorba\Import\StringDomains;
use DeVorba\Installer;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class StringsStep {

	/**
	 * Rows per multi-row statement (values can be long: keep the packets small).
	 */
	const CHUNK = 200;

	/**
	 * Longest language code (the lang columns).
	 */
	const MAX_LANG_LENGTH = 10;

	public static function register(): void {
		Engine::register_step( 'strings', array( __CLASS__, 'run' ) );
	}

	/**
	 * Run one batch.
	 *
	 * @param array $state Engine state.
	 * @param int   $batch Strings per batch.
	 */
	public static function run( array $state, int $batch = 1000 ): array {
		global $wpdb;
		$batch           = max( 1, $batch );
		$state['report'] = isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array();
		$state['totals'] = isset( $state['totals'] ) && is_array( $state['totals'] ) ? $state['totals'] : array();
		$report          = array_replace(
			array(
				'strings'      => 0,
				'translations' => 0,
				'needs_update' => 0,
				'acf_labels'   => 0,
				'core_gettext' => 0,
				'skipped'      => array(),
				'formats'      => FormatReport::NONE,
			),
			isset( $state['report']['strings'] ) && is_array( $state['report']['strings'] ) ? $state['report']['strings'] : array()
		);
		$cursor          = isset( $state['cursor'] ) ? (int) $state['cursor'] : 0;
		$source          = new Source();

		if ( ! isset( $state['totals']['strings'] ) ) {
			$state['totals']['strings'] = $source->strings_count();
			$packages                   = $source->package_strings_count();
			if ( $packages > 0 ) {
				$report['skipped']['package'] = $packages;
			}
			$own = $source->own_language_count();
			if ( $own > 0 ) {
				$report['skipped']['own_language'] = $own;
			}
		}
		$rows = $source->strings_batch( $cursor, $batch );
		if ( '' !== $wpdb->last_error ) {
			// An empty result after a failed read would end the step early.
			throw new \RuntimeException( $wpdb->last_error );
		}
		if ( $rows ) {
			// Once per batch; with all_string_domains every domain counts as present.
			$present = empty( $state['opts']['all_string_domains'] ) ? StringDomains::present( array_unique( array_map( 'strval', array_column( $rows, 'context' ) ) ) ) : null;
			$result  = self::import_rows( $rows, $present, $report['formats'] );
			$report['strings']      += $result['strings'];
			$report['translations'] += $result['translations'];
			$report['needs_update'] += $result['needs_update'];
			$report['acf_labels']   += $result['acf_labels'];
			$report['core_gettext'] += $result['core_gettext'];
			$report['formats']       = $result['formats'];
			foreach ( $result['skipped'] as $reason => $n ) {
				$report['skipped'][ $reason ] = ( isset( $report['skipped'][ $reason ] ) ? $report['skipped'][ $reason ] : 0 ) + $n;
			}
			ksort( $report['skipped'] );
			foreach ( $result['missing_domains'] as $domain => $n ) {
				$report['missing_domains'][ $domain ] = ( isset( $report['missing_domains'][ $domain ] ) ? $report['missing_domains'][ $domain ] : 0 ) + $n;
			}
			if ( ! empty( $report['missing_domains'] ) ) {
				$report['missing_domains'] = StringDomains::sort_counts( $report['missing_domains'] );
			}
			$cursor = (int) end( $rows )['id'];
		}
		$state['report']['strings'] = $report;
		$state['cursor']            = $cursor;
		if ( count( $rows ) < $batch ) {
			// One new version for the whole step, and no map cached under the old one survives.
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( Store::CACHE_GROUP );
			} else {
				wp_cache_flush();
			}
			Store::invalidate();
			$state = Engine::log(
				$state,
				sprintf(
					/* translators: 1: imported strings, 2: imported translations, 3: skipped strings and translations. */
					__( 'Strings imported: %1$d strings, %2$d translations, %3$d skipped.', 'devorba' ),
					$report['strings'],
					$report['translations'],
					array_sum( $report['skipped'] )
				)
			);
			$state['step_complete'] = true;
		}
		return $state;
	}

	/**
	 * Import a batch of WPML strings.
	 *
	 * @param array[]    $rows    id, language, context, name, value, gettext_context, translations.
	 * @param array|null $present StringDomains::present(), or null to import every domain.
	 * @param array      $formats FormatReport of the batches before.
	 * @return array strings (new), translations (written), needs_update (written ones whose WPML
	 *               status was "needs update"), acf_labels and core_gettext (strings imported from
	 *               ACF field groups and from the context WordPress), skipped (reason => int),
	 *               missing_domains (domain => int), formats (the FormatReport with this batch).
	 */
	private static function import_rows( array $rows, ?array $present, array $formats ): array {
		global $wpdb;
		$active  = array();
		foreach ( (array) Settings::get()['languages'] as $code ) {
			$code = strtolower( (string) $code );
			if ( null !== Languages::get( $code ) ) {
				$active[ $code ] = true;
			}
		}
		$skipped = array();
		$count   = static function ( string $reason, int $n = 1 ) use ( &$skipped ): void {
			$skipped[ $reason ] = ( isset( $skipped[ $reason ] ) ? $skipped[ $reason ] : 0 ) + $n;
		};
		$missing = array();
		$strings = array();
		foreach ( $rows as $row ) {
			$domain  = (string) $row['context'];
			$name    = (string) $row['name'];
			$context = null === $row['gettext_context'] ? '' : (string) $row['gettext_context'];
			$lang    = strtolower( (string) $row['language'] );
			if ( 'WordPress' === $domain && Store::gettext_name( (string) $row['value'] ) === $name ) {
				// A gettext string of the default text domain (WPML names them md5 of the text).
				$domain = 'default';
			}
			if ( 'WordPress' === $domain ) {
				$count( 'wordpress' );
			} elseif ( 0 === strpos( $domain, 'gutenberg-' ) ) {
				$count( 'gutenberg' );
			} elseif ( '' === $domain || '' === $name || '' === $lang ) {
				$count( 'invalid' );
			} elseif ( null !== $present && StringDomains::is_missing( $domain, $present ) ) {
				$count( 'missing_domain' );
				$missing[ $domain ] = ( isset( $missing[ $domain ] ) ? $missing[ $domain ] : 0 ) + 1;
			} elseif ( ! Store::key_fits( $domain, $context, $name ) || mb_strlen( $lang, 'UTF-8' ) > self::MAX_LANG_LENGTH ) {
				$count( 'too_long' );
			} else {
				$hash = Store::key_hash( $domain, $context, $name );
				if ( ! isset( $strings[ $hash ] ) ) {
					$strings[ $hash ] = array(
						'values'       => array( $domain, $context, $name, (string) $row['value'], $lang, $hash ),
						'translations' => array(),
						'needs_update' => array(),
						'origin'       => 0 === strpos( $domain, Source::ACF_FIELD_GROUP_PREFIX ) ? 'acf_labels' : ( 'WordPress' === (string) $row['context'] ? 'core_gettext' : '' ),
					);
				}
				$stale = isset( $row['needs_update'] ) && is_array( $row['needs_update'] ) ? $row['needs_update'] : array();
				// Two WPML strings on one key: the first keeps the string, translations merge.
				foreach ( (array) $row['translations'] as $t_lang => $t_value ) {
					$t_lang = strtolower( (string) $t_lang );
					if ( ! isset( $active[ $t_lang ] ) || mb_strlen( $t_lang, 'UTF-8' ) > self::MAX_LANG_LENGTH ) {
						$count( 'inactive_language' );
					} elseif ( '' !== (string) $t_value ) {
						$strings[ $hash ]['translations'][ $t_lang ] = (string) $t_value;
						if ( isset( $stale[ $t_lang ] ) ) {
							$strings[ $hash ]['needs_update'][ $t_lang ] = true;
						} else {
							unset( $strings[ $hash ]['needs_update'][ $t_lang ] );
						}
					}
				}
			}
		}
		if ( array() === $strings ) {
			return array(
				'strings'         => 0,
				'translations'    => 0,
				'needs_update'    => 0,
				'acf_labels'      => 0,
				'core_gettext'    => 0,
				'skipped'         => $skipped,
				'missing_domains' => $missing,
				'formats'         => $formats,
			);
		}

		$table = Store::strings_table();
		$new   = 0;
		foreach ( array_chunk( $strings, self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $item ) {
				$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s)', $item['values'] );
			}
			self::query( "INSERT INTO {$table} (domain, context, name, value, lang, key_hash) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE id = id' );
			$new += (int) $wpdb->rows_affected;
		}

		$ids = array();
		foreach ( array_chunk( array_keys( $strings ), self::CHUNK ) as $chunk ) {
			foreach ( self::select( $wpdb->prepare( "SELECT key_hash, id FROM {$table} WHERE key_hash IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', $chunk ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
				$ids[ $r['key_hash'] ] = (int) $r['id'];
			}
		}
		$entries = array();
		foreach ( $ids as $id ) {
			$entries[] = "('string', " . (int) $id . ')';
		}
		$log = Installer::import_log_table();
		foreach ( array_chunk( $entries, self::CHUNK ) as $chunk ) {
			self::query( "INSERT INTO {$log} (kind, trid) VALUES " . implode( ',', $chunk ) . ' ON DUPLICATE KEY UPDATE kind = kind' );
		}
		$now    = current_time( 'mysql', true );
		$values = array();
		$stale  = 0;
		$origin = array(
			'acf_labels'   => 0,
			'core_gettext' => 0,
		);
		foreach ( $strings as $hash => $item ) {
			if ( ! isset( $ids[ $hash ] ) ) {
				continue;
			}
			if ( '' !== $item['origin'] ) {
				++$origin[ $item['origin'] ];
			}
			foreach ( $item['translations'] as $t_lang => $t_value ) {
				$values[] = $wpdb->prepare( '(%d, %s, %s, %s)', $ids[ $hash ], $t_lang, $t_value, $now );
				$formats  = FormatReport::add( $formats, $item['values'][0], $item['values'][3], (string) $t_lang, $t_value );
			}
			$stale += count( $item['needs_update'] );
		}
		$table = Store::translations_table();
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			self::query( "INSERT INTO {$table} (string_id, lang, value, updated) VALUES " . implode( ',', $chunk ) . ' ON DUPLICATE KEY UPDATE value = VALUES(value), updated = VALUES(updated)' );
		}
		return array(
			'strings'         => $new,
			'translations'    => count( $values ),
			'needs_update'    => $stale,
			'acf_labels'      => $origin['acf_labels'],
			'core_gettext'    => $origin['core_gettext'],
			'skipped'         => $skipped,
			'missing_domains' => $missing,
			'formats'         => $formats,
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
	 * Run a read; throw when it fails.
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
}
