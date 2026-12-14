<?php
/**
 * Numbers of the Overview screen (GET devorba/v1/stats): translated content per post type or
 * taxonomy and language, untranslated strings per language, a generated to-do list and the state
 * of the WPML import.
 *
 * Only the content counts (two grouped queries for posts, two for terms) and the WPML cleanup
 * check are cached, in the TRANSIENT transient for TTL seconds, for every public type and every
 * language: what is translatable and which languages are active are applied when the numbers are
 * read, so a settings change needs no flush. The cache is dropped by forget(), which runs on every
 * write of a translation link (Translations::set(), Translations::remove(), and the importer's
 * bulk writes: Engine::clear_caches(), Engine::empty_tables(), TranslationsStep) and when a post
 * of a counted type (public, attachments aside) changes status, is trashed or deleted. String writes leave it alone: the
 * string numbers come from Sources::stats() (its own cache, cleared by every string write), the
 * import state and the last scan from their options (the new strings of the last scan are counted
 * live, those still untranslated); labels are built per request, in the
 * user's language.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Settings;
use DeVorba\Import\Checks;
use DeVorba\Import\Cleanup;
use DeVorba\Import\Engine;
use DeVorba\Installer;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Stats {

	const TRANSIENT = 'devorba_overview_stats';
	const TTL       = 600; // 10 minutes.

	/**
	 * Post statuses counted as content (not trash, auto-drafts or revisions).
	 */
	const POST_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * True when this request deleted the transient and has not cached it again since.
	 *
	 * @var bool
	 */
	private static $cleared = false;

	/**
	 * True when a later write asked for one more delete at shutdown.
	 *
	 * @var bool
	 */
	private static $pending = false;

	public static function init(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'trashed_post', array( __CLASS__, 'on_trashed' ) );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ), 10, 2 );
	}

	/**
	 * Whether posts of a type are in the counts: public types, attachments aside.
	 */
	private static function counted( string $type ): bool {
		$object = get_post_type_object( $type );
		return 'attachment' !== $type && null !== $object && ! empty( $object->public );
	}

	/**
	 * transition_post_status: a counted post changed status.
	 *
	 * @param string   $new_status
	 * @param string   $old_status
	 * @param \WP_Post $post
	 */
	public static function on_status( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status && $post instanceof \WP_Post && self::counted( $post->post_type ) ) {
			self::forget();
		}
	}

	/**
	 * trashed_post (the post still exists).
	 *
	 * @param int $post_id
	 */
	public static function on_trashed( $post_id ): void {
		$type = get_post_type( (int) $post_id );
		if ( $type && self::counted( $type ) ) {
			self::forget();
		}
	}

	/**
	 * deleted_post: the row is gone, the post object is passed (WordPress 5.5+).
	 *
	 * @param int           $post_id
	 * @param \WP_Post|null $post
	 */
	public static function on_deleted( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( $type && self::counted( (string) $type ) ) {
			self::forget();
		}
	}

	/**
	 * Drop the cached numbers after a write. The first write of a request deletes the transient;
	 * later ones (while nothing cached it again in this request) ask for one more delete at
	 * shutdown, in case another request cached the numbers in between.
	 */
	public static function forget(): void {
		if ( ! self::$cleared ) {
			delete_transient( self::TRANSIENT );
			self::$cleared = true;
			return;
		}
		if ( ! self::$pending ) {
			self::$pending = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 0 );
		}
	}

	/**
	 * Final delete for the writes coalesced by forget() (runs on shutdown).
	 */
	public static function flush(): void {
		if ( self::$pending ) {
			self::$pending = false;
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Active languages other than the default: the languages content and strings are translated into.
	 *
	 * @return string[]
	 */
	public static function languages(): array {
		$s = Settings::get();
		return array_values( array_diff( $s['languages'], array( $s['default_language'] ) ) );
	}

	/**
	 * The payload of GET /stats.
	 */
	public static function get(): array {
		$cached = self::cached();
		$langs  = self::languages();
		$content = self::content( $cached, $langs );
		$strings = self::strings( $langs );
		$import  = self::import();
		return array(
			'languages' => $langs,
			'content'   => $content,
			'strings'   => $strings,
			'todo'      => self::todo( $content, $import, ! empty( $cached['cleanup'] ) ),
			'import'    => $import,
		);
	}

	/**
	 * The cached numbers, computed when missing or computed for another default language.
	 */
	private static function cached(): array {
		$default = Settings::get()['default_language'];
		$cached  = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['default'], $cached['post_type'], $cached['taxonomy'] ) && $default === $cached['default'] ) {
			return $cached;
		}
		$cached = array(
			'default'   => $default,
			'post_type' => self::count_posts( $default ),
			'taxonomy'  => self::count_terms( $default ),
			'cleanup'   => self::cleanup_due(),
		);
		set_transient( self::TRANSIENT, $cached, self::TTL );
		self::$cleared = false;
		return $cached;
	}

	/**
	 * [ type => [ 'total' => originals, 'translated' => [ lang => n ] ] ] of the public post types
	 * (attachments aside). Originals: posts in the default language or without a language;
	 * translated: originals with a translation (not trashed) in that language.
	 */
	private static function count_posts( string $default ): array {
		global $wpdb;
		$types = array_values( array_diff( array_map( 'strval', get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) ) );
		if ( array() === $types ) {
			return array();
		}
		$table    = Installer::table();
		$in_types = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$in_stat  = implode( ', ', array_fill( 0, count( self::POST_STATUSES ), '%s' ) );
		$totals   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.post_type AS name, COUNT(*) AS n FROM {$wpdb->posts} p LEFT JOIN {$table} t ON t.element_type = CONCAT('post_', p.post_type) AND t.element_id = p.ID WHERE p.post_type IN ({$in_types}) AND p.post_status IN ({$in_stat}) AND ( t.lang = %s OR t.id IS NULL ) GROUP BY p.post_type", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				array_merge( $types, self::POST_STATUSES, array( $default ) )
			),
			ARRAY_A
		);
		$done     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.post_type AS name, t2.lang AS lang, COUNT(DISTINCT p.ID) AS n FROM {$wpdb->posts} p INNER JOIN {$table} t ON t.element_type = CONCAT('post_', p.post_type) AND t.element_id = p.ID AND t.lang = %s INNER JOIN {$table} t2 ON t2.group_id = t.group_id AND t2.element_type = t.element_type AND t2.lang <> t.lang INNER JOIN {$wpdb->posts} p2 ON p2.ID = t2.element_id AND p2.post_status IN ({$in_stat}) WHERE p.post_type IN ({$in_types}) AND p.post_status IN ({$in_stat}) GROUP BY p.post_type, t2.lang", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				array_merge( array( $default ), self::POST_STATUSES, $types, self::POST_STATUSES )
			),
			ARRAY_A
		);
		return self::merge_counts( $types, (array) $totals, (array) $done );
	}

	/**
	 * Same as count_posts() for the terms of the public taxonomies.
	 */
	private static function count_terms( string $default ): array {
		global $wpdb;
		$taxonomies = array_values( array_map( 'strval', get_taxonomies( array( 'public' => true ) ) ) );
		if ( array() === $taxonomies ) {
			return array();
		}
		$table  = Installer::table();
		$in     = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		$totals = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT tt.taxonomy AS name, COUNT(*) AS n FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$table} t ON t.element_type = CONCAT('tax_', tt.taxonomy) AND t.element_id = tt.term_taxonomy_id WHERE tt.taxonomy IN ({$in}) AND ( t.lang = %s OR t.id IS NULL ) GROUP BY tt.taxonomy", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				array_merge( $taxonomies, array( $default ) )
			),
			ARRAY_A
		);
		$done   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT tt.taxonomy AS name, t2.lang AS lang, COUNT(DISTINCT tt.term_taxonomy_id) AS n FROM {$wpdb->term_taxonomy} tt INNER JOIN {$table} t ON t.element_type = CONCAT('tax_', tt.taxonomy) AND t.element_id = tt.term_taxonomy_id AND t.lang = %s INNER JOIN {$table} t2 ON t2.group_id = t.group_id AND t2.element_type = t.element_type AND t2.lang <> t.lang INNER JOIN {$wpdb->term_taxonomy} tt2 ON tt2.term_taxonomy_id = t2.element_id WHERE tt.taxonomy IN ({$in}) GROUP BY tt.taxonomy, t2.lang", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				array_merge( array( $default ), $taxonomies )
			),
			ARRAY_A
		);
		return self::merge_counts( $taxonomies, (array) $totals, (array) $done );
	}

	private static function merge_counts( array $names, array $totals, array $done ): array {
		$out = array();
		foreach ( $names as $name ) {
			$out[ $name ] = array(
				'total'      => 0,
				'translated' => array(),
			);
		}
		foreach ( $totals as $row ) {
			if ( isset( $out[ $row['name'] ] ) ) {
				$out[ $row['name'] ]['total'] = (int) $row['n'];
			}
		}
		foreach ( $done as $row ) {
			if ( isset( $out[ $row['name'] ] ) ) {
				$out[ $row['name'] ]['translated'][ (string) $row['lang'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * Whether the WPML data may be deleted now that the recommended time passed since the migration.
	 */
	private static function cleanup_due(): bool {
		$days = Cleanup::days_since_migration();
		if ( null === $days || $days < Cleanup::RECOMMENDED_DAYS ) {
			return false;
		}
		return ( new Cleanup() )->has_data();
	}

	/**
	 * Translatable post types and taxonomies with their counts in the given languages.
	 */
	private static function content( array $cached, array $langs ): array {
		$out = array();
		foreach ( array( 'post_type', 'taxonomy' ) as $kind ) {
			foreach ( $cached[ $kind ] as $name => $counts ) {
				$name = (string) $name;
				if ( 'post_type' === $kind ) {
					$object = get_post_type_object( $name );
					$ok     = null !== $object && devorba_is_translatable_post_type( $name );
					$link   = admin_url( 'post' === $name ? 'edit.php' : 'edit.php?post_type=' . rawurlencode( $name ) );
				} else {
					$object = get_taxonomy( $name );
					$ok     = false !== $object && devorba_is_translatable_taxonomy( $name );
					$link   = admin_url( 'edit-tags.php?taxonomy=' . rawurlencode( $name ) );
				}
				if ( ! $ok ) {
					continue;
				}
				$translated = array();
				foreach ( $langs as $lang ) {
					$translated[ $lang ] = isset( $counts['translated'][ $lang ] ) ? (int) $counts['translated'][ $lang ] : 0;
				}
				$out[] = array(
					'kind'       => $kind,
					'name'       => $name,
					'label'      => (string) $object->labels->name,
					'total'      => (int) $counts['total'],
					'translated' => $translated,
					'link'       => $link,
				);
			}
		}
		return $out;
	}

	/**
	 * Registered strings and, per language, how many have no translation.
	 */
	private static function strings( array $langs ): array {
		$total      = 0;
		$translated = array_fill_keys( $langs, 0 );
		foreach ( Sources::stats() as $domain ) {
			$total += (int) $domain['count'];
			foreach ( $langs as $lang ) {
				$translated[ $lang ] += isset( $domain['translated'][ $lang ] ) ? (int) $domain['translated'][ $lang ] : 0;
			}
		}
		$untranslated = array();
		foreach ( $langs as $lang ) {
			$untranslated[ $lang ] = max( 0, $total - $translated[ $lang ] );
		}
		return array(
			'total'        => $total,
			'untranslated' => $untranslated,
		);
	}

	/**
	 * Where the WPML import stands.
	 */
	private static function import(): array {
		$state    = ( new Engine() )->state();
		$migrated = false !== get_option( Checks::MIGRATED_OPTION, false );
		$report   = $migrated ? get_option( Engine::REPORT, array() ) : array();
		return array(
			'migrated'   => $migrated,
			'migratedAt' => $migrated ? (int) get_option( Checks::MIGRATED_OPTION ) : 0,
			'inProgress' => '' !== (string) $state['step'] && empty( $state['done'] ),
			'done'       => ! empty( $state['done'] ),
			'step'       => (string) $state['step'],
			'reportOk'   => is_array( $report ) && $report ? ! empty( $report['ok'] ) : null,
			'link'       => admin_url( 'admin.php?page=' . ImportPage::PAGE ),
		);
	}

	/**
	 * The generated to-do list: [ [ code, label, link ] ] (content_missing also has lang and count).
	 */
	private static function todo( array $content, array $import, bool $cleanup ): array {
		$todo = array();
		foreach ( self::languages() as $lang ) {
			$missing = 0;
			$link    = '';
			foreach ( $content as $row ) {
				$n = max( 0, $row['total'] - $row['translated'][ $lang ] );
				if ( $n > 0 && '' === $link ) {
					// A post or term list filtered to what is missing in the language
					// (ListScreens). A term list sorted by name: the tree view of a hierarchical
					// taxonomy would hide children whose parent is not listed.
					$link = add_query_arg( ListScreens::MISSING_VAR, rawurlencode( $lang ), $row['link'] );
					if ( 'taxonomy' === $row['kind'] ) {
						$link = add_query_arg( 'orderby', 'name', $link );
					}
				}
				$missing += $n;
			}
			if ( $missing > 0 ) {
				$todo[] = array(
					'code'  => 'content_missing',
					/* translators: 1: number of items, 2: language name. */
					'label' => sprintf( _n( '%1$d item has no translation in %2$s.', '%1$d items have no translation in %2$s.', $missing, 'devorba' ), $missing, Admin::language_label( $lang ) ),
					'link'  => $link,
					'lang'  => $lang,
					'count' => $missing,
				);
			}
		}
		// The strings of the last scan still untranslated in some active non-default language.
		$scan = get_option( Scanner::LAST_SCAN_OPTION, array() );
		$new  = is_array( $scan ) && isset( $scan['new'] ) ? Store::count_untranslated( array_map( 'intval', (array) $scan['new'] ), self::languages() ) : 0;
		if ( $new > 0 ) {
			$todo[] = array(
				'code'  => 'new_strings',
				/* translators: %d: number of strings. */
				'label' => sprintf( _n( '%d new string found by the last scan.', '%d new strings found by the last scan.', $new, 'devorba' ), $new ),
				'link'  => admin_url( 'admin.php?page=devorba-strings&new=1' ),
				'count' => $new,
			);
		}
		if ( $import['inProgress'] ) {
			$todo[] = array(
				'code'  => 'import_unfinished',
				'label' => __( 'The WPML import is not finished.', 'devorba' ),
				'link'  => $import['link'],
			);
		}
		if ( $cleanup ) {
			$days   = (int) Cleanup::days_since_migration();
			$todo[] = array(
				'code'  => 'import_cleanup',
				/* translators: %d: number of days. */
				'label' => sprintf( _n( 'The WPML data can be deleted: the site was migrated %d day ago.', 'The WPML data can be deleted: the site was migrated %d days ago.', $days, 'devorba' ), $days ),
				'link'  => $import['link'],
			);
		}
		/**
		 * Items an integration adds to the Overview to-do list: [ code, label, link ] each (lang
		 * too when the item is about one language).
		 *
		 * @param array $todo The generated items.
		 */
		$filtered = apply_filters( 'devorba/overview/todo', $todo );
		return is_array( $filtered ) ? array_values( $filtered ) : $todo;
	}
}
