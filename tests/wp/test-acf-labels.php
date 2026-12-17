<?php
/**
 * 0.9.2: the texts of ACF field groups translated with ACFML (WPML "ACF Field Group" packages:
 * labels, instructions, choices, button labels, layout labels) are imported and shown translated
 * on the front end (Integrations\Acf\Labels).
 */

use DeVorba\Import\Engine;
use DeVorba\Import\Steps\StringsStep;
use DeVorba\Installer;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Store;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * A field group in the database with a select "Statut" (choices Activ / Finalizat, instructions)
 * and a flexible content field (button label, one layout), plus a local (PHP) field group with a
 * text field; their ACFML package strings in WPML (en translations, one ru), imported with the
 * strings step. Returns the keys and IDs.
 */
function devorba_acfl_fixture(): array {
	global $wpdb;
	Seed::site( array( 'ro', 'en', 'ru' ) );
	devorba_test_langs();
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() );

	$group  = acf_update_field_group(
		array(
			'key'      => 'group_devorba_acfl',
			'title'    => 'Cimpuri post vacant',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$status = acf_update_field(
		array(
			'key'          => 'field_devorba_acfl_status',
			'label'        => 'Statut',
			'name'         => 'statut',
			'type'         => 'select',
			'instructions' => 'satutul ofertei',
			'choices'      => array(
				'activ'     => 'Activ',
				'finalizat' => 'Finalizat',
			),
			'parent'       => $group['ID'],
		)
	);
	$blocks = acf_update_field(
		array(
			'key'          => 'field_devorba_acfl_blocks',
			'label'        => 'Blocuri',
			'name'         => 'blocuri',
			'type'         => 'flexible_content',
			'button_label' => 'Adauga bloc',
			'layouts'      => array(
				'layout_devorba_acfl_text' => array(
					'key'        => 'layout_devorba_acfl_text',
					'name'       => 'text',
					'label'      => 'Descriere 2 coloane',
					'display'    => 'block',
					'sub_fields' => array(),
				),
			),
			'parent'       => $group['ID'],
		)
	);
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_acfl_local',
			'title'    => 'Local',
			'fields'   => array(
				array(
					'key'   => 'field_devorba_acfl_local',
					'label' => 'Termen-limită',
					'name'  => 'termen',
					'type'  => 'text',
				),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);

	$context = 'acf-field-group-' . $group['ID'];
	$package = array( 'string_package_id' => 107 );
	$id      = (int) $status['ID'];
	Seed::string( $context, 'group-' . $group['ID'] . '-title-' . md5( 'Cimpuri post vacant' ), 'Cimpuri post vacant', array( 'en' => 'Job fields' ), $package );
	Seed::string( $context, "field-{$id}-label-" . md5( 'Statut' ), 'Statut', array( 'en' => 'Status', 'ru' => 'Статус' ), $package );
	Seed::string( $context, "field-{$id}-instructions-" . md5( 'satutul ofertei' ), 'satutul ofertei', array( 'en' => 'offer status' ), $package );
	Seed::string( $context, "field-{$id}-choices-" . md5( 'Activ' ), 'Activ', array( 'en' => 'Active' ), $package );
	Seed::string( $context, "field-{$id}-choices-" . md5( 'Finalizat' ), 'Finalizat', array( 'en' => array( 'Closed', 3 ) ), $package );
	Seed::string( $context, 'field-' . $blocks['ID'] . '-button_label-' . md5( 'Adauga bloc' ), 'Adauga bloc', array( 'en' => 'Add block' ), $package );
	Seed::string( $context, 'layout-layout_devorba_acfl_text-label-' . md5( 'Descriere 2 coloane' ), 'Descriere 2 coloane', array( 'en' => 'Two columns' ), $package );
	// A local field group: ACFML names its fields by key.
	Seed::string( 'acf-field-group-group_devorba_acfl_local', 'field-field_devorba_acfl_local-label-' . md5( 'Termen-limită' ), 'Termen-limită', array( 'en' => 'Deadline' ), array( 'string_package_id' => 108 ) );
	// Another package kind stays out.
	Seed::string( 'gutenberg-1', 'x', 'Bloc', array( 'en' => 'Block' ), array( 'string_package_id' => 109 ) );

	$state = Engine::defaults();
	for ( $i = 0; $i < 50 && empty( $state['step_complete'] ); $i++ ) {
		$state = StringsStep::run( $state, 1000 );
	}
	return array(
		'state'   => $state,
		'context' => $context,
		'status'  => 'field_devorba_acfl_status',
		'blocks'  => 'field_devorba_acfl_blocks',
		'local'   => 'field_devorba_acfl_local',
	);
}

/**
 * A request for $path (front end), with ACF's loaded fields forgotten.
 */
function devorba_acfl_front( string $path ): void {
	Gettext::reset();
	devorba_test_request( $path );
	acf_get_store( 'fields' )->reset();
}

function test_acf_field_group_strings_imported() {
	$f      = devorba_acfl_fixture();
	$report = $f['state']['report']['strings'];
	devorba_assert_eq( $report['acf_labels'] ?? null, 8, 'the ACF field group strings are imported (report acf_labels)' );
	devorba_assert_eq( $report['skipped']['package'] ?? 0, 1, 'other package strings are not' );
	devorba_assert_eq( Store::map( 'en' )[ $f['context'] ][''][ 'field-' . acf_get_field( $f['status'] )['ID'] . '-choices-' . md5( 'Activ' ) ] ?? null, 'Active', 'under their WPML context and name' );
}

function test_acf_field_labels_and_choices_translated_on_the_front() {
	$f = devorba_acfl_fixture();

	devorba_acfl_front( '/en/' );
	$status = acf_get_field( $f['status'] );
	devorba_assert_eq( array( $status['label'], $status['instructions'] ), array( 'Status', 'offer status' ), 'label and instructions in English' );
	devorba_assert_eq( $status['choices'], array( 'activ' => 'Active', 'finalizat' => 'Closed' ), 'choice labels in English, values kept' );
	$blocks = acf_get_field( $f['blocks'] );
	devorba_assert_eq( $blocks['button_label'], 'Add block', 'button label' );
	devorba_assert_eq( array_column( array_values( $blocks['layouts'] ), 'label' ), array( 'Two columns' ), 'layout label' );
	devorba_assert_eq( acf_get_field( $f['local'] )['label'], 'Deadline', 'a local field, by its key' );

	$post = devorba_test_post( array( 'post_title' => 'Post vacant' ), 'en' );
	update_field( $f['status'], 'activ', $post );
	acf_get_store( 'fields' )->reset();
	$object = get_field_object( $f['status'], $post );
	devorba_assert_eq( array( $object['label'], $object['choices']['activ'] ), array( 'Status', 'Active' ), 'get_field_object too' );

	devorba_acfl_front( '/ru/' );
	$status = acf_get_field( $f['status'] );
	devorba_assert_eq( array( $status['label'], $status['choices']['activ'] ), array( 'Статус', 'Activ' ), 'ru: what is translated, the original otherwise' );

	devorba_acfl_front( '/' );
	devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Statut', 'the default language keeps the original' );
	devorba_switch_language( 'en' );
	devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Status', 'a language switch inside the request shows the other language' );
	devorba_switch_language( null );
	devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Statut', 'and switching back the original' );
}

/**
 * DeVorbaWP's own language switches (URL resolution for hreflang, the switcher, wpml_permalink,
 * link conversion) do not make ACF load its fields again; a theme's switch does.
 */
function test_acf_field_labels_kept_on_internal_language_switches() {
	$f  = devorba_acfl_fixture();
	$ro = devorba_test_post( array( 'post_title' => 'Post RO', 'post_name' => 'post-ro' ), 'ro' );
	$en = devorba_test_post( array( 'post_title' => 'Post EN', 'post_name' => 'post-en' ), 'en' );
	\DeVorba\Core\Translations::set( 'post_post', $en, 'en', (int) \DeVorba\Core\Translations::row( 'post_post', $ro )['group_id'], 'ro' );
	$ro_url = get_permalink( $ro );
	Gettext::reset();
	devorba_test_go( get_permalink( $en ) );
	acf_get_store( 'fields' )->reset();
	devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Status', 'setup: the field in English' );

	$loads = 0;
	$spy   = static function ( $field ) use ( &$loads ) {
		$loads++;
		return $field;
	};
	add_filter( 'acf/load_field', $spy, 99 );
	try {
		\DeVorba\Core\Front::hreflang_links();
		devorba_language_switcher();
		apply_filters( 'wpml_permalink', $ro_url, 'en' );
		apply_filters( 'wpml_permalink', $ro_url . 'feed/', 'ru' );
		devorba_translate_url( $ro_url, 'en' );
		\DeVorba\Integrations\Acf\LoadLinks::convert_text( '<a href="' . esc_url( $ro_url ) . '">x</a>', 'en' );
		devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Status', 'after hreflang, the switcher and URL translation: still English' );
		devorba_assert_eq( $loads, 0, 'and ACF did not load the field again' );

		devorba_switch_language( 'ro' );
		devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Statut', 'a theme switch still shows the other language' );
		devorba_switch_language( null );
		devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Status', 'and back' );
	} finally {
		remove_filter( 'acf/load_field', $spy, 99 );
	}
}

function test_acf_field_labels_untouched_in_the_admin() {
	$f = devorba_acfl_fixture();
	devorba_test_reset_request();
	Gettext::reset();
	set_current_screen( 'post' );
	$_SERVER['REQUEST_URI'] = '/wp-admin/post.php';
	acf_get_store( 'fields' )->reset();
	try {
		devorba_switch_language( 'en' );
		devorba_assert_eq( acf_get_field( $f['status'] )['label'], 'Statut', 'the admin (and the field group editor, which saves them) sees the originals' );
		devorba_switch_language( null );
	} finally {
		unset( $GLOBALS['current_screen'] );
		devorba_test_reset_request();
	}
}
