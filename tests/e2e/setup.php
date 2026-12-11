<?php
/**
 * Content of the end-to-end sites (bin/e2e-site.sh), on a freshly installed WordPress:
 *   wp eval-file tests/e2e/setup.php
 *
 * Languages ro (default), en and ru; strings of the active theme's text domain:
 * - "Bun venit pe site": printed in the footer by tests/e2e/mu-plugin.php, untranslated;
 * - "Program de lucru" and "Contacte": translated in en only, so ru always misses the most;
 * - "Text simplu": untranslated, for the translation refused without unfiltered_html;
 * a published post with the custom field `e2e_field`, listed on the Fields settings section.
 */

use DeVorba\Core\Settings;
use DeVorba\Strings\Store;

function devorba_e2e_must( $result, string $what ) {
	if ( is_wp_error( $result ) || ! $result ) {
		fwrite( STDERR, 'e2e setup failed: ' . $what . ( is_wp_error( $result ) ? ' - ' . $result->get_error_message() : '' ) . "\n" );
		exit( 1 );
	}
	return $result;
}

$settings                     = Settings::get();
$settings['languages']        = array( 'ro', 'en', 'ru' );
$settings['default_language'] = 'ro';
Settings::update( $settings );
\DeVorba\Core\Context::reset();

$domain = (string) wp_get_theme()->get( 'TextDomain' );
devorba_e2e_must( '' !== $domain, 'theme text domain' );
devorba_e2e_must( Store::register( $domain, Store::gettext_name( 'Bun venit pe site' ), 'Bun venit pe site' ), 'theme string' );
devorba_e2e_must( Store::register( $domain, Store::gettext_name( 'Text simplu' ), 'Text simplu' ), 'plain string' );
foreach ( array( 'Program de lucru' => 'Opening hours', 'Contacte' => 'Contacts' ) as $original => $en ) {
	$id = devorba_e2e_must( Store::register( $domain, Store::gettext_name( $original ), $original ), 'string ' . $original );
	devorba_e2e_must( Store::set_translation( $id, 'en', $en ), 'en translation of ' . $original );
}

$post = devorba_e2e_must( wp_insert_post( array( 'post_title' => 'Articol', 'post_status' => 'publish' ), true ), 'post' );
\DeVorba\Core\Translations::set( 'post_post', $post, 'ro' );
update_post_meta( $post, 'e2e_field', 'valoare' );

// A page with the language switcher as a dropdown that opens on hover (switcher.spec.js).
$selector = devorba_e2e_must( wp_insert_post( array( 'post_type' => 'page', 'post_name' => 'selector', 'post_title' => 'Selector', 'post_status' => 'publish', 'post_content' => '<!-- wp:shortcode -->[devorba_switcher style="dropdown" open="hover"]<!-- /wp:shortcode --><!-- wp:paragraph --><p><a href="#after">După selector</a></p><!-- /wp:paragraph -->' ), true ), 'switcher page' );
\DeVorba\Core\Translations::set( 'post_page', $selector, 'ro' );

flush_rewrite_rules();
echo "e2e content ready\n";
