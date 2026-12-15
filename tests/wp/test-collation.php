<?php
/**
 * Collation mismatch between the WordPress core tables and the DeVorbaWP tables (0.8.2).
 *
 * An old site has its core tables in utf8mb4_unicode_ci while DeVorbaWP created its tables with
 * $wpdb->get_charset_collate() (utf8mb4_unicode_520_ci): every join that compares a DeVorbaWP
 * column with a core column (element_type = CONCAT('post_', posts.post_type)) fails with
 * "Illegal mix of collations", wpdb returns nothing and the translated pages answer 404.
 *
 * ALTER TABLE commits the test transaction, so these tests leave the runner's transaction
 * first (nothing is written yet), change the collations, open a transaction of their own for
 * the data, and in the end roll the data back, restore every collation they changed and open a
 * transaction again for the runner's ROLLBACK.
 */

use DeVorba\Admin\ListScreens;
use DeVorba\Admin\Stats;
use DeVorba\Core\Slugs;
use DeVorba\Core\Translations;
use DeVorba\Installer;

require_once __DIR__ . '/lib-collation.php';

/**
 * Content in ro and en: a post, a page and a category in each language.
 */
function devorba_coll_content(): array {
	devorba_test_langs( array( 'ro', 'en' ) );
	$ids = array();
	foreach ( array( 'post', 'page' ) as $type ) {
		$ro = devorba_test_post( array( 'post_type' => $type, 'post_title' => "Coll {$type} ro", 'post_name' => "coll-{$type}-ro" ), 'ro' );
		$en = (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => "Coll {$type} en", 'post_name' => "coll-{$type}-en" ) );
		Translations::set( 'post_' . $type, $en, 'en', (int) Translations::row( 'post_' . $type, $ro )['group_id'], 'ro' );
		$ids[ $type ] = array(
			'ro' => $ro,
			'en' => $en,
		);
	}
	foreach ( array( 'ro', 'en' ) as $lang ) {
		$term = wp_insert_term( "Coll cat {$lang}", 'category' );
		Translations::set( 'tax_category', (int) $term['term_taxonomy_id'], $lang );
		$ids['category'][ $lang ] = (int) $term['term_id'];
		wp_set_post_terms( $ids['post'][ $lang ], array( (int) $term['term_id'] ), 'category' );
	}
	return $ids;
}

/**
 * Every query that compares a DeVorbaWP column with a core column, through the code that runs
 * it: [ label => [ result, SQL errors ] ].
 */
function devorba_coll_affected(): array {
	$checks = array(
		// Query::filter_posts_clauses (front and admin post queries, the 404 of the pilot).
		'posts'        => static function () {
			return wp_list_pluck( get_posts( array( 'post_type' => array( 'post', 'page' ), 'suppress_filters' => false, 'orderby' => 'ID', 'order' => 'ASC', 'posts_per_page' => -1 ) ), 'ID' );
		},
		// Query::filter_terms_clauses.
		'terms'        => static function () {
			return array_map( 'intval', get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids', 'name__like' => 'Coll cat' ) ) );
		},
		// Query::filter_comments_clauses.
		'comments'     => static function () {
			return (int) get_comments( array( 'devorba_lang' => 'en', 'count' => true ) );
		},
		// Slugs::find_by_path (pages and hierarchical types by path).
		'page_by_path' => static function () {
			return Slugs::find_by_path( 'coll-page-en', array( 'page' ), 'en' );
		},
		// ListScreens::post_language_counts / term_language_counts (list screen language links).
		'post_counts'  => static function () {
			return ListScreens::post_language_counts( 'page' );
		},
		'term_counts'  => static function () {
			return ListScreens::term_language_counts( 'category' );
		},
		// ListScreens::filter_missing_clauses / filter_missing_terms_clauses ("not translated" lists).
		'missing'      => static function () {
			return wp_list_pluck( get_posts( array( 'post_type' => 'page', ListScreens::MISSING_VAR => 'en', 'devorba_lang' => 'all', 'suppress_filters' => false, 'name' => 'coll-page-ro' ) ), 'ID' );
		},
		'missing_tax'  => static function () {
			return array_map( 'intval', get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids', ListScreens::MISSING_VAR => 'en', 'devorba_lang' => 'all', 'name__like' => 'Coll cat' ) ) );
		},
		// Stats::count_posts / count_terms (Overview).
		'stats'        => static function () {
			Stats::forget();
			$content = Stats::get()['content'];
			return array( $content['post_type']['page'] ?? null, $content['taxonomy']['category'] ?? null );
		},
	);
	$out = array();
	\DeVorba\Core\Context::switch_to( 'en' );
	foreach ( $checks as $label => $check ) {
		wp_cache_flush();
		$result        = null;
		$errors        = devorba_coll_errors(
			static function () use ( $check, &$result ) {
				$result = $check();
			}
		);
		$out[ $label ] = array( $result, $errors );
	}
	\DeVorba\Core\Context::reset();
	return $out;
}

/**
 * Reproduction: with the DeVorbaWP tables in another collation than the core columns, every
 * join between them fails (both directions), and the front query returns nothing.
 */
function test_collation_mismatch_breaks_every_join() {
	foreach ( array( 'ours' => 'devorba_coll_mismatch_ours', 'core' => 'devorba_coll_mismatch_core' ) as $side => $setup ) {
		devorba_coll_with(
			$setup,
			static function () use ( $side ) {
				devorba_coll_content();
				foreach ( devorba_coll_affected() as $label => $pair ) {
					devorba_assert( array() !== $pair[1], "{$side}: {$label} fails" );
					foreach ( $pair[1] as $error ) {
						devorba_assert( false !== stripos( $error, 'Illegal mix of collations' ), "{$side}: {$label}: the error is the collation mix: {$error}" );
					}
				}
				devorba_assert( '' !== Installer::collation_problem(), "{$side}: the probe finds the problem" );
			}
		);
	}
}

/**
 * The fix: the translations table (the only one joined with core tables) is converted to the
 * collation of wp_posts.post_type, whichever side differed; every join works again with the
 * right rows, the query caches are invalidated, and the other DeVorbaWP tables are left alone.
 */
function test_collation_alignment_repairs_every_join() {
	foreach ( array( 'ours' => 'devorba_coll_mismatch_ours', 'core' => 'devorba_coll_mismatch_core' ) as $side => $setup ) {
		devorba_coll_with(
			static function () use ( $setup, $side ) {
				global $wpdb;
				$setup();
				$strings = devorba_coll_column( \DeVorba\Strings\Store::strings_table(), 'domain' );
				devorba_assert( Installer::check_collation()['fixable'], "{$side}: the mismatch is detected and fixable" );
				$posts  = wp_cache_get_last_changed( 'posts' );
				$terms  = wp_cache_get_last_changed( 'terms' );
				$result = Installer::align_collation();
				devorba_assert( $result['converted'] && ! $result['locked'], "{$side}: converted" );
				devorba_assert_eq( array( $result['kind'], $result['problem'], $result['failed'], $result['pending'] ), array( 'ok', '', '', false ), "{$side}: the joins compare, nothing pending" );
				devorba_assert_eq( devorba_coll_column( Installer::table(), 'element_type' ), devorba_coll_column( $wpdb->posts, 'post_type' ), "{$side}: element_type in the collation of post_type" );
				devorba_assert_eq( devorba_coll_column( \DeVorba\Strings\Store::strings_table(), 'domain' ), $strings, "{$side}: the string tables (never joined with core tables) are not converted" );
				devorba_assert( wp_cache_get_last_changed( 'posts' ) !== $posts && wp_cache_get_last_changed( 'terms' ) !== $terms, "{$side}: the cached (empty) query results are invalidated" );
				devorba_assert_eq( devorba_coll_alters( array( Installer::class, 'align_collation' ) ), 0, "{$side}: an aligned table is not converted again" );
			},
			static function () use ( $side ) {
				$ids = devorba_coll_content();
				$got = devorba_coll_affected();
				foreach ( $got as $label => $pair ) {
					devorba_assert_eq( $pair[1], array(), "{$side}: {$label} runs without SQL error" );
				}
				devorba_assert_eq( $got['posts'][0], array( $ids['post']['en'], $ids['page']['en'] ), "{$side}: the en post and page are found" );
				devorba_assert_eq( $got['terms'][0], array( $ids['category']['en'] ), "{$side}: the en category is found" );
				devorba_assert_eq( $got['page_by_path'][0], $ids['page']['en'], "{$side}: the en page is found by its path" );
				devorba_assert( $got['post_counts'][0]['en'] >= 1 && $got['term_counts'][0]['en'] >= 1, "{$side}: the language counts see the en items" );
				devorba_assert_eq( $got['missing'][0], array(), "{$side}: the ro page has its en translation" );
			}
		);
	}
}

/**
 * New tables take the collation of wp_posts.post_type, not the connection's.
 */
function test_new_tables_take_the_core_collation() {
	devorba_coll_with(
		static function () {
			global $wpdb;
			devorba_coll_mismatch_core();
			$core = devorba_coll_column( $wpdb->posts, 'post_type' );
			devorba_assert( false !== strpos( Installer::charset_collate(), 'COLLATE ' . $core ), 'the table options name the core collation' );
			// A fresh install of a table (the import log is empty on the test site).
			devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() ), 0, 'the import log is empty' );
			$wpdb->query( 'DROP TABLE ' . Installer::import_log_table() ); // phpcs:ignore WordPress.DB
			Installer::install();
			devorba_assert_eq( devorba_coll_column( Installer::import_log_table(), 'kind' ), $core, 'a new table is created in the core collation' );
		},
		static function () {}
	);
}

/**
 * Character sets that differ are left alone: MySQL converts between them (utf8mb3 to utf8mb4),
 * only two collations of one character set cannot be compared.
 */
function test_collation_alignment_needs_the_same_charset() {
	global $wpdb;
	$state = Installer::check_collation();
	devorba_assert_eq( array( $state['kind'], $state['fixable'], $state['core_split'] ), array( 'ok', false, false ), 'the test site is aligned' );
	$wpdb->query( 'CREATE TEMPORARY TABLE devorba_coll_mb3 (x varchar(20)) DEFAULT CHARSET utf8mb3 COLLATE utf8mb3_unicode_ci' ); // phpcs:ignore WordPress.DB
	$wpdb->query( 'SELECT 1 FROM devorba_coll_mb3 c INNER JOIN ' . Installer::table() . " t ON t.element_type = CONCAT('post_', c.x) WHERE 1 = 0" ); // phpcs:ignore WordPress.DB
	devorba_assert_eq( $wpdb->last_error, '', 'a utf8mb3 column compares with a utf8mb4 one' );
	$wpdb->query( 'DROP TEMPORARY TABLE devorba_coll_mb3' ); // phpcs:ignore WordPress.DB
	devorba_assert( Installer::is_collation_error( "Illegal mix of collations (utf8mb4_unicode_520_ci,IMPLICIT) and (utf8mb4_unicode_ci,IMPLICIT) for operation '='" ), 'a collation mix is recognised' );
	devorba_assert( ! Installer::is_collation_error( "Table 'x.wp_devorba_translations' doesn't exist" ), 'other errors are not' );
}

/**
 * Schema 8 on a front-end request: the upgrade itself runs no ALTER; it schedules a WP-Cron
 * event (and spawns cron). The same request's init (maybe_align_collation()) probes the joins and
 * converts inline when they fail (a site without a working cron is not left broken, the default
 * language included); WP-Cron and the admin convert without probing.
 */
function test_schema_8_on_the_front_end_cron_and_inline() {
	devorba_coll_with(
		static function () {
			global $wpdb;
			devorba_coll_mismatch_core();
			$seen = array();
			$http = static function ( $pre, $args, $url ) use ( &$seen ) {
				$seen[] = $url;
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			};
			add_filter( 'pre_http_request', $http, 10, 3 );
			try {
				update_option( 'devorba_db_version', 7 );
				Installer::$context_override = 'front';
				$alters = devorba_coll_alters( array( \DeVorba\Plugin::class, 'maybe_install' ) );
			} finally {
				remove_filter( 'pre_http_request', $http, 10 );
			}
			devorba_assert_eq( (int) get_option( 'devorba_db_version' ), 8, 'schema 8 stored' );
			devorba_assert_eq( $alters, 0, 'the upgrade itself runs no ALTER on a front-end request' );
			devorba_assert( Installer::collation_state()['pending'], 'the conversion is pending' );
			devorba_assert( false !== wp_next_scheduled( Installer::ALIGN_HOOK ), 'a WP-Cron event is scheduled' );
			devorba_assert( false !== strpos( implode( ' ', $seen ), 'wp-cron.php' ), 'and cron is spawned' );
			devorba_assert( false !== has_action( 'init', array( Installer::class, 'maybe_align_collation' ) ) && false !== has_action( Installer::ALIGN_HOOK, array( Installer::class, 'maybe_align_collation' ) ), 'init and the cron event run the conversion' );

			// The lock is taken (WP-Cron converting): the front request does nothing.
			$wpdb->insert( $wpdb->options, array( 'option_name' => Installer::COLLATION_LOCK, 'option_value' => 'cron|' . ( time() + 300 ), 'autoload' => 'no' ) );
			devorba_assert_eq( devorba_coll_alters( array( Installer::class, 'maybe_align_collation' ) ), 0, 'while the lock is taken, no ALTER' );
			$wpdb->delete( $wpdb->options, array( 'option_name' => Installer::COLLATION_LOCK ) );

			// The joins fail on this front request: converted inline.
			devorba_assert_eq( devorba_coll_alters( array( Installer::class, 'maybe_align_collation' ) ), 1, 'a front request whose joins fail converts inline' );
			$state = Installer::collation_state();
			devorba_assert_eq( array( $state['kind'], $state['pending'] ), array( 'ok', false ), 'fixed, nothing pending' );
			devorba_assert_eq( devorba_coll_alters( array( Installer::class, 'maybe_align_collation' ) ), 0, 'nothing more to do' );
		},
		static function () {}
	);

	// WP-Cron converts without probing.
	devorba_coll_with(
		static function () {
			devorba_coll_mismatch_core();
			$state            = Installer::check_collation();
			$state['pending'] = true;
			update_option( Installer::COLLATION_STATE, $state, true );
			Installer::$context_override = 'cron';
			do_action( Installer::ALIGN_HOOK );
			devorba_assert_eq( Installer::collation_state()['kind'], 'ok', 'the cron event converted the table' );
		},
		static function () {}
	);

	// Pending but already aligned (another request did it): the front request only clears it.
	devorba_coll_with(
		static function () {
			$state            = Installer::check_collation();
			$state['pending'] = true;
			update_option( Installer::COLLATION_STATE, $state, true );
			Installer::$context_override = 'front';
			devorba_assert_eq( devorba_coll_alters( array( Installer::class, 'maybe_align_collation' ) ), 0, 'no ALTER on an aligned table' );
			devorba_assert( ! Installer::collation_state()['pending'], 'pending cleared' );
		},
		static function () {}
	);
}

/**
 * The conversion runs under a mutex (a concurrent request does not rebuild the table twice); a
 * lock left by a request that died expires.
 */
function test_collation_alignment_is_locked() {
	devorba_coll_with(
		static function () {
			global $wpdb;
			devorba_coll_mismatch_core();
			$wpdb->insert( $wpdb->options, array( 'option_name' => Installer::COLLATION_LOCK, 'option_value' => 'other|' . ( time() + 300 ), 'autoload' => 'no' ) );
			$result = Installer::align_collation();
			devorba_assert( $result['locked'] && ! $result['converted'], 'another request holds the lock: nothing done' );
			devorba_assert( Installer::check_collation()['fixable'], 'still to convert' );
			$wpdb->update( $wpdb->options, array( 'option_value' => 'other|' . ( time() - 1 ) ), array( 'option_name' => Installer::COLLATION_LOCK ) );
			$result = Installer::align_collation();
			devorba_assert( ! $result['locked'] && $result['converted'], 'an expired lock is taken over' );
			devorba_assert_eq( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", Installer::COLLATION_LOCK ) ), 0, 'and released' );
		},
		static function () {}
	);
}

/**
 * A failed ALTER (no ALTER privilege, say) is stored, not retried on every request, and shown in
 * the notice and the checks.
 */
function test_failed_conversion_is_stored_and_shown() {
	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			$break = static function ( $query ) {
				return 0 === stripos( ltrim( (string) $query ), 'ALTER TABLE' ) ? 'ALTER TABLE devorba_no_such_table ENGINE=InnoDB' : $query;
			};
			add_filter( 'query', $break );
			try {
				$result = Installer::align_collation();
			} finally {
				remove_filter( 'query', $break );
			}
			devorba_assert( ! $result['converted'] && '' !== $result['failed'], 'the failure is recorded: ' . $result['failed'] );
			devorba_assert( ! $result['pending'], 'not retried on every request' );
			wp_set_current_user( 1 );
			ob_start();
			\DeVorba\Admin\UpgradeNotices::collation();
			$html = ob_get_clean();
			devorba_assert( false !== strpos( $html, 'The conversion failed' ), 'the notice shows the failure' );
			devorba_assert( false !== strpos( $html, 'devorba_no_such_table' ), 'with the database error' );
		}
	);
}

/**
 * The collation check of a pre-import check run.
 */
function devorba_coll_check( array $args ): array {
	foreach ( \DeVorba\Import\Checks::run( $args ) as $check ) {
		if ( 'collation' === $check['id'] ) {
			return $check;
		}
	}
	return array();
}

/**
 * Pre-import checks: a dry run warns that the table will be converted (it changes nothing); the
 * confirmed start converts it; a split of the core tables blocks, saying the host must fix it.
 */
function test_import_checks_compare_collations() {
	$check = devorba_coll_check( array() );
	devorba_assert( $check['ok'] && $check['blocking'], 'aligned tables pass' );

	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			$dry    = null;
			$alters = devorba_coll_alters(
				static function () use ( &$dry ) {
					$dry = devorba_coll_check( array() );
				}
			);
			devorba_assert( ! $dry['ok'] && ! $dry['blocking'], 'a dry run warns, without blocking: the start converts' );
			devorba_assert( false !== strpos( $dry['message'], 'will be converted' ), 'it says the table will be converted' );
			devorba_assert_eq( $alters, 0, 'the dry run changes nothing' );
			$start = devorba_coll_check( array( 'fix' => true ) );
			devorba_assert( $start['ok'], 'the start converts the table: ' . $start['message'] );
			devorba_assert_eq( Installer::collation_problem(), '', 'the joins compare' );
		}
	);

	// Another request is converting: the start says so.
	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			global $wpdb;
			$wpdb->insert( $wpdb->options, array( 'option_name' => Installer::COLLATION_LOCK, 'option_value' => 'other|' . ( time() + 300 ), 'autoload' => 'no' ) );
			$start = devorba_coll_check( array( 'fix' => true ) );
			devorba_assert( ! $start['ok'] && $start['blocking'] && false !== strpos( $start['message'], 'Another request is converting' ), 'a locked conversion: try again: ' . $start['message'] );
		}
	);

	// wp_term_taxonomy in another collation than wp_posts: the DeVorbaWP table cannot match both.
	devorba_coll_with(
		static function () {
			global $wpdb;
			devorba_coll_modify( $wpdb->term_taxonomy, 'taxonomy', devorba_coll_other( devorba_coll_column( $wpdb->posts, 'post_type' ) ) );
		},
		static function () {
			$dry = devorba_coll_check( array() );
			devorba_assert( ! $dry['ok'] && $dry['blocking'], 'a core split blocks, also in the dry run' );
			devorba_assert( false !== stripos( $dry['message'], 'ask your host' ) && false !== strpos( $dry['message'], 'cannot start' ), 'the host must convert the core tables, the start will block: ' . $dry['message'] );
			$start = devorba_coll_check( array( 'fix' => true ) );
			devorba_assert( ! $start['ok'] && $start['blocking'], 'and the start blocks' );
			devorba_assert( Installer::collation_state()['core_split'], 'the problem is kept for the admin notice' );
		}
	);
}

/**
 * WP-CLI: wp devorba collation [--fix].
 */
function test_cli_collation_command() {
	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			$cmd = new \DeVorba\Cli\CollationCommand();
			$r   = $cmd->run( false );
			devorba_assert_eq( $r['exit'], 1, 'a mismatch exits 1' );
			devorba_assert( false !== strpos( $r['message'], '--fix' ), 'it suggests --fix: ' . $r['message'] );
			devorba_assert( Installer::collation_state()['fixable'], 'the check changes nothing' );
			$r = $cmd->run( true );
			devorba_assert_eq( array( $r['exit'], $r['state']['converted'] ), array( 0, true ), '--fix converts: ' . $r['message'] );
			devorba_assert( false !== strpos( implode( "\n", $r['lines'] ), 'element_type' ), 'the collations are listed' );
		}
	);
}

/**
 * Admin notice: administrators only (super admins on multisite), from the stored state (no query
 * on an ordinary screen), with a POST form that converts the table; other SQL errors get a
 * generic message.
 */
function test_admin_notice_on_collation_mismatch() {
	global $wpdb;
	wp_set_current_user( 1 );
	current_user_can( 'manage_options' );
	Installer::check_collation();
	$queries = $wpdb->num_queries;
	ob_start();
	\DeVorba\Admin\UpgradeNotices::collation();
	devorba_assert_eq( ob_get_clean(), '', 'no notice on an aligned site' );
	devorba_assert_eq( $wpdb->num_queries - $queries, 0, 'an ordinary admin screen runs no query for it' );

	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			global $wpdb;
			wp_set_current_user( 1 );
			current_user_can( 'manage_options' );
			Installer::check_collation();
			$queries = $wpdb->num_queries;
			$writes  = 0;
			$count   = static function ( $query ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $query ) ) {
					$writes++;
				}
				return $query;
			};
			add_filter( 'query', $count );
			ob_start();
			\DeVorba\Admin\UpgradeNotices::collation();
			$html = ob_get_clean();
			remove_filter( 'query', $count );
			devorba_assert_eq( array( $wpdb->num_queries - $queries <= 2, $writes ), array( true, 0 ), 'while failing, each screen probes again (at most two no-row queries), no write' );
			devorba_assert( false !== strpos( $html, 'another collation than the WordPress tables' ), 'the notice explains the problem' );
			devorba_assert( false !== strpos( $html, 'Illegal mix of collations' ), 'with the database error' );
			devorba_assert( false !== strpos( $html, 'method="post"' ) && false !== strpos( $html, 'value="' . \DeVorba\Admin\UpgradeNotices::ALIGN_ACTION . '"' ) && false !== strpos( $html, '_wpnonce' ), 'a POST form with a nonce converts the table' );
			wp_set_current_user( 0 );
			ob_start();
			\DeVorba\Admin\UpgradeNotices::collation();
			devorba_assert_eq( ob_get_clean(), '', 'administrators only' );
			wp_set_current_user( 1 );
			\DeVorba\Admin\UpgradeNotices::align_collation( false );
			devorba_assert_eq( Installer::collation_problem(), '', 'the button fixed the joins' );
			ob_start();
			\DeVorba\Admin\UpgradeNotices::collation();
			devorba_assert_eq( ob_get_clean(), '', 'and the notice is gone' );

			// Another SQL error: a generic message, no collation wording, no button.
			$other = static function ( $query ) {
				return false !== strpos( (string) $query, 'WHERE 1 = 0' ) ? 'SELECT * FROM devorba_no_such_table' : $query;
			};
			add_filter( 'query', $other );
			try {
				devorba_assert_eq( Installer::check_collation()['kind'], 'other', 'another error is not a collation problem' );
				ob_start();
				\DeVorba\Admin\UpgradeNotices::collation();
				$html = ob_get_clean();
			} finally {
				remove_filter( 'query', $other );
			}
			devorba_assert( false !== strpos( $html, 'A database check of DeVorbaWP failed' ) && false === strpos( $html, 'another collation' ) && false === strpos( $html, '<form' ), 'other errors get a generic message' );
		}
	);
}
