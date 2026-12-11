<?php
/**
 * Content for bin/smoke.sh. Runs on a freshly installed WordPress (.dev/smoke):
 *   wp --path=.dev/smoke eval-file tests/smoke/setup.php
 *
 * Builds: languages ro/en/ru, page "Despre" with an en translation "About" (no ru),
 * a translated CPT `proiect` (en slug `project`), a ro menu with an en translation,
 * and a front page in every language. Translations share the slug of their original
 * (despre, x), as on sites migrated from WPML.
 */

function devorba_smoke_must( $result, string $what ) {
	if ( is_wp_error( $result ) || ! $result ) {
		fwrite( STDERR, 'smoke setup failed: ' . $what . ( is_wp_error( $result ) ? ' - ' . $result->get_error_message() : '' ) . "\n" );
		exit( 1 );
	}
	return $result;
}

function devorba_smoke_publish( int $id, array $extra = array() ): void {
	devorba_smoke_must( wp_update_post( array_merge( array( 'ID' => $id, 'post_status' => 'publish' ), $extra ), true ), 'publish ' . $id );
}

$settings                                         = \DeVorba\Core\Settings::get();
$settings['languages']                            = array( 'ro', 'en', 'ru' );
$settings['default_language']                     = 'ro';
$settings['post_types']['proiect']                = 1;
$settings['slugs']['post_type']['proiect']['en']  = 'project';
\DeVorba\Core\Settings::update( $settings );
\DeVorba\Core\Context::reset();

// Front page in every language.
$home_ro = devorba_smoke_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Acasa', 'post_name' => 'acasa' ), true ), 'home ro' );
\DeVorba\Core\Translations::set( 'post_page', $home_ro, 'ro' );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home_ro );
foreach ( array( 'en' => 'Home', 'ru' => 'Glavnaya' ) as $lang => $title ) {
	$id = devorba_smoke_must( devorba_duplicate_post( $home_ro, $lang ), 'home ' . $lang );
	devorba_smoke_publish( $id, array( 'post_title' => $title ) );
}

// Contact Form 7: a ro form with its en translation (own title, own markup, own hash).
$form_ro = WPCF7_ContactForm::get_template( array( 'title' => 'Formular contact' ) );
$form_ro->set_properties( array( 'form' => '<label>Nume RO [text* your-name]</label>[submit "Trimite"]' ) );
$form_ro->save();
$form_ro_id = devorba_smoke_must( (int) $form_ro->id(), 'cf7 ro form' );
\DeVorba\Core\Translations::set( 'post_wpcf7_contact_form', $form_ro_id, 'ro' );
$form_en_id = devorba_smoke_must( devorba_duplicate_post( $form_ro_id, 'en' ), 'cf7 en form' );
devorba_smoke_publish( $form_en_id, array( 'post_title' => 'Contact form' ) );
update_post_meta( $form_en_id, '_form', '<label>Name EN [text* your-name]</label>[submit "Send"]' );
$form_hash = substr( (string) get_post_meta( $form_ro_id, '_hash', true ), 0, 7 );
devorba_smoke_must( '' !== $form_hash, 'cf7 form hash' );

// ACF/SCF options page (registered by the mu-plugin): phone per language.
update_field( 'phone', '+373 111 111', 'option' );
devorba_switch_language( 'en' );
update_field( 'phone', '+44 222 222', 'option' );
devorba_switch_language( null );

// "Despre" (ro) with the switcher; "About" (en) only.
$about_ro = devorba_smoke_must(
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Despre',
			'post_name'    => 'despre',
			'post_content' => '[devorba_switcher][contact-form-7 id="' . $form_hash . '"]',
		),
		true
	),
	'about ro'
);
\DeVorba\Core\Translations::set( 'post_page', $about_ro, 'ro' );
$about_en = devorba_smoke_must( devorba_duplicate_post( $about_ro, 'en' ), 'about en' );
// Published with its title, the translation gets the slug "about"; set back by hand to the
// source slug, it shares it: /en/despre/ (as on sites migrated from WPML).
devorba_smoke_publish( $about_en, array( 'post_title' => 'About' ) );
if ( 'about' !== get_post( $about_en )->post_name ) {
	devorba_smoke_must( false, 'en page slug made from its title' );
}
devorba_smoke_must( wp_update_post( array( 'ID' => $about_en, 'post_name' => 'despre' ), true ), 'en page slug by hand' );
if ( 'despre' !== get_post( $about_en )->post_name ) {
	devorba_smoke_must( false, 'en page shares the slug despre' );
}

// CPT item "proiect" with its en translation.
$proj_ro = devorba_smoke_must( wp_insert_post( array( 'post_type' => 'proiect', 'post_status' => 'publish', 'post_title' => 'Proiect X', 'post_name' => 'x' ), true ), 'proiect ro' );
\DeVorba\Core\Translations::set( 'post_proiect', $proj_ro, 'ro' );
$proj_en = devorba_smoke_must( devorba_duplicate_post( $proj_ro, 'en' ), 'proiect en' );
// Same slug in both languages: /proiect/x/ and /en/project/x/.
devorba_smoke_publish( $proj_en, array( 'post_title' => 'Project X' ) );
devorba_smoke_must( wp_update_post( array( 'ID' => $proj_en, 'post_name' => 'x' ), true ), 'proiect en slug by hand' );
if ( 'x' !== get_post( $proj_en )->post_name ) {
	devorba_smoke_must( false, 'en CPT item shares the slug x' );
}

// Menu (ro) with an en translation.
$menu = devorba_smoke_must( wp_create_nav_menu( 'Meniu' ), 'menu' );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Despre', 'menu-item-object' => 'page', 'menu-item-object-id' => $about_ro, 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
$menu_term = get_term( $menu, 'nav_menu' );
devorba_smoke_must( \DeVorba\Core\Duplicator::duplicate_term( (int) $menu_term->term_taxonomy_id, 'en' ), 'menu en' );

// String translation: a gettext string of a "theme" domain (printed by the mu-plugin) and the site title, both with an en translation.
$hello_id = devorba_smoke_must( \DeVorba\Strings\Store::register( 'smoke-theme', \DeVorba\Strings\Store::gettext_name( 'Hello from theme' ), 'Hello from theme' ), 'register gettext string' );
devorba_smoke_must( \DeVorba\Strings\Store::set_translation( $hello_id, 'en', 'Hello EN from theme' ), 'translate gettext string' );
$title_id = devorba_smoke_must( \DeVorba\Strings\Store::register( 'WP', 'Blog Title', get_option( 'blogname' ) ), 'register site title' );
devorba_smoke_must( \DeVorba\Strings\Store::set_translation( $title_id, 'en', 'Smoke Title EN' ), 'translate site title' );

flush_rewrite_rules();
echo "smoke content ready\n";
