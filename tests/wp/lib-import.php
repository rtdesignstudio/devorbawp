<?php
/**
 * Helpers shared by the import tests (test-import-finish, test-import-page, test-import-cleanup).
 * Not a test file (no test- prefix): the runner does not run it, the test files require it.
 */

use DeVorba\Admin\ImportPage;
use DeVorba\Import\Engine;
use DeVorba\Import\Steps\AcfStep;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Import\Steps\StringsStep;
use DeVorba\Import\Steps\TranslationsStep;
use DeVorba\Import\Verify;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Register the real steps (an earlier test may have reset them to no-ops).
 */
function devorba_impf_steps(): void {
	Engine::reset_steps();
	SettingsStep::register();
	TranslationsStep::register();
	AcfStep::register();
	StringsStep::register();
	Verify::register();
}

/**
 * A WPML site in ro (default) and en: a post group, a page group, a category group, a draft
 * (not sampled), two strings. Returns the element ids.
 */
function devorba_impf_site(): array {
	Seed::site( array( 'ro', 'en' ), array( 'taxonomies_sync_option' => array( 'category' => '1' ) ) );
	$ids = array();
	foreach ( array( 'post', 'page' ) as $type ) {
		foreach ( array( 'ro', 'en' ) as $lang ) {
			$ids[ $type ][ $lang ] = (int) wp_insert_post(
				array(
					'post_title'  => "Impf {$type} {$lang}",
					'post_name'   => "impf-{$type}-{$lang}",
					'post_status' => 'publish',
					'post_type'   => $type,
				)
			);
		}
		Seed::group( 'post_' . $type, $ids[ $type ], 'ro' );
	}
	$draft        = (int) wp_insert_post( array( 'post_title' => 'Impf draft', 'post_status' => 'draft' ) );
	$ids['draft'] = $draft;
	Seed::group( 'post_post', array( 'ro' => $draft ) );
	foreach ( array( 'ro', 'en' ) as $lang ) {
		$term                    = wp_insert_term( "Impf cat {$lang}", 'category' );
		$ids['category'][ $lang ] = (int) $term['term_taxonomy_id'];
		// Terms without posts are not sampled: give each one a post of its language.
		wp_set_post_terms( $ids['post'][ $lang ], array( (int) $term['term_id'] ), 'category' );
	}
	Seed::group( 'tax_category', $ids['category'], 'ro' );
	// 'theme' stands for an installed theme (strings of missing domains are skipped).
	devorba_test_present_domains( array( 'theme' ) );
	Seed::string( 'theme', 'hello', 'Salut', array( 'en' => 'Hello' ) );
	Seed::string( 'theme', 'bye', 'Pa', array( 'en' => 'Bye' ) );
	return $ids;
}

/**
 * Checksum of the WPML data the importer reads (it must never write to it).
 */
function devorba_impf_wpml_checksum(): string {
	global $wpdb;
	$out = '';
	foreach ( array( 'translations', 'languages', 'strings', 'string_translations' ) as $t ) {
		$out .= md5( (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Seed::table( $t ) . ' ORDER BY 1', ARRAY_A ) ) );
	}
	$out .= md5( (string) $wpdb->get_var( "SELECT GROUP_CONCAT(option_name, '=', MD5(option_value) ORDER BY option_name) FROM {$wpdb->options} WHERE option_name LIKE 'icl\\_%' OR option_name LIKE 'wpml\\_%'" ) );
	return $out;
}

/**
 * Dispatch a REST request to devorba/v1/import/$route (body params for POST).
 */
function devorba_ip_rest( string $method, string $route, array $params = array() ): \WP_REST_Response {
	$request = new \WP_REST_Request( $method, '/' . ImportPage::REST_NS . '/import/' . $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_body_params( $params );
	}
	return rest_do_request( $request );
}

/**
 * Error code of a REST response ('' when it succeeded).
 */
function devorba_ip_code( \WP_REST_Response $response ): string {
	$data = $response->get_data();
	return $response->is_error() && is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
}

function devorba_ip_render(): string {
	ob_start();
	try {
		ImportPage::render();
	} catch ( \Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	return (string) ob_get_clean();
}
