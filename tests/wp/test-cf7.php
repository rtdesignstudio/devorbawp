<?php
/**
 * Contact Form 7: forms follow the visitor language, a duplicated form gets its own hash,
 * and the form fields are in translate mode.
 */

use DeVorba\Core\FieldModes;

/**
 * Save a form the way CF7 does (generates _hash). @return int Post id.
 */
function devorba_cf7_form( string $title, string $lang, string $body = '<p>[text* your-name]</p>' ): int {
	$form = WPCF7_ContactForm::get_template( array( 'title' => $title ) );
	$form->set_properties( array( 'form' => $body ) );
	$form->save();
	$id = (int) $form->id();
	\DeVorba\Core\Translations::set( 'post_wpcf7_contact_form', $id, $lang );
	return $id;
}

function devorba_cf7_hash( int $id ): string {
	return (string) get_post_meta( $id, '_hash', true );
}

/**
 * The 7-character hash shortcodes use for a form.
 */
function devorba_cf7_short( int $id ): string {
	return substr( devorba_cf7_hash( $id ), 0, 7 );
}

/**
 * ro form with en and ru translations. @return int[] [ ro, en, ru ]
 */
function devorba_cf7_trio( string $title = 'Formular Exemplu' ): array {
	devorba_test_langs();
	$ro = devorba_cf7_form( $title, 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$ru = devorba_duplicate_post( $ro, 'ru' );
	foreach ( array( $en, $ru ) as $id ) {
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	}
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Example form' ) );
	return array( $ro, $en, $ru );
}

function test_cf7_shortcode_hash_id_and_block_follow_language() {
	list( $ro, $en, $ru ) = devorba_cf7_trio();
	$hash = substr( devorba_cf7_hash( $ro ), 0, 7 );
	devorba_assert( '' !== $hash && devorba_cf7_hash( $en ) !== devorba_cf7_hash( $ro ), 'sanity: translation has its own hash' );

	devorba_test_request( home_url_raw( '/en/' ) );
	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => $hash, 'title' => 'Formular Exemplu' ), array(), array( 'id' => $hash ), 'wpcf7' );
	devorba_assert_eq( $out['id'], devorba_cf7_short( $en ), 'hash id resolves to the en form id' );
	devorba_assert_eq( $out['hash'], devorba_cf7_short( $en ), 'hash replaced' );
	devorba_assert_eq( $out['title'], 'Example form', 'title replaced' );

	$html = do_shortcode( '[contact-form-7 id="' . $hash . '" title="Formular Exemplu"]' );
	devorba_assert( false !== strpos( $html, 'value="' . $en . '"' ), 'rendered form is the en one' );
	devorba_assert( false === strpos( $html, 'value="' . $ro . '"' ), 'not the ro one' );

	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => (string) $ro, 'title' => '' ), array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], devorba_cf7_short( $en ), 'numeric id resolves too' );

	// The block saves the shortcode as text, so it goes through the same filter.
	$block = '<!-- wp:contact-form-7/contact-form-selector {"id":' . $ro . ',"hash":"' . $hash . '","title":"Formular Exemplu"} --><div class="wp-block-contact-form-7-contact-form-selector">[contact-form-7 id="' . $hash . '" title="Formular Exemplu"]</div><!-- /wp:contact-form-7/contact-form-selector -->';
	$html  = do_shortcode( do_blocks( $block ) );
	devorba_assert( false !== strpos( $html, 'value="' . $en . '"' ), 'block renders the en form' );

	devorba_test_request( home_url_raw( '/ru/' ) );
	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => $hash, 'title' => '' ), array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], devorba_cf7_short( $ru ), 'ru visitor gets the ru form' );

	// A shortcode that points at the en form resolves back to ro on the default language.
	devorba_test_request( home_url_raw( '/' ) );
	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => substr( devorba_cf7_hash( $en ), 0, 7 ), 'title' => '' ), array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], devorba_cf7_short( $ro ), 'en form reference resolves to ro on ro' );
}

function test_cf7_title_attribute_follows_language() {
	list( $ro, $en ) = devorba_cf7_trio( 'Titlu Unic' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => '', 'title' => 'Titlu Unic' ), array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], devorba_cf7_short( $en ), 'title-only shortcode resolves to the en form' );
	$html = do_shortcode( '[contact-form-7 title="Titlu Unic"]' );
	devorba_assert( false !== strpos( $html, 'value="' . $en . '"' ), 'rendered en form' );
}

function test_cf7_missing_translation_shows_original() {
	devorba_test_langs();
	$ro   = devorba_cf7_form( 'Fara Traducere', 'ro' );
	$hash = substr( devorba_cf7_hash( $ro ), 0, 7 );
	devorba_test_request( home_url_raw( '/en/' ) );
	$atts = array( 'id' => $hash, 'title' => 'Fara Traducere' );
	$out = apply_filters( 'shortcode_atts_wpcf7', $atts, array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], $ro, 'original form kept (numeric id, found despite the language filter)' );
	$html = do_shortcode( '[contact-form-7 id="' . $hash . '"]' );
	devorba_assert( false !== strpos( $html, 'value="' . $ro . '"' ), 'original form shown' );

	// A draft translation does not count as published.
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post_status( $en ), 'draft', 'sanity: duplicate is a draft' );
	$out = apply_filters( 'shortcode_atts_wpcf7', $atts, array(), array(), 'wpcf7' );
	devorba_assert_eq( $out['id'], $ro, 'draft translation ignored' );

	// Unknown references and the admin ("all") are left alone.
	$unknown = array( 'id' => 'deadbee', 'title' => 'Nu exista' );
	devorba_assert_eq( apply_filters( 'shortcode_atts_wpcf7', $unknown, array(), array(), 'wpcf7' ), $unknown, 'unknown form untouched' );
}

function test_cf7_duplicate_gets_own_hash() {
	devorba_test_langs();
	$ro = devorba_cf7_form( 'Hash Test', 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$h  = devorba_cf7_hash( $en );
	devorba_assert( '' !== $h, 'duplicate has a hash' );
	devorba_assert( $h !== devorba_cf7_hash( $ro ), 'and it is not the original hash' );
	devorba_assert( 1 === preg_match( '/^[0-9a-f]{64}$/', $h ), 'hash has the CF7 format' );
	devorba_assert_eq( count( get_post_meta( $en, '_hash', false ) ), 1, 'exactly one _hash row' );
	devorba_assert_eq( FieldModes::mode( '_hash', $ro ), 'ignore', '_hash is never copied (S5)' );
}

function test_cf7_form_fields_translate_mode() {
	devorba_test_langs();
	$ro = devorba_cf7_form( 'Fields Test', 'ro' );
	foreach ( array( '_form', '_mail', '_mail_2', '_messages' ) as $key ) {
		devorba_assert_eq( FieldModes::mode( $key, $ro ), 'translate', "$key is translate" );
	}
	devorba_assert_eq( FieldModes::mode( '_hash', $ro ), 'ignore', '_hash ignore' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post_meta( $en, '_form', true ), get_post_meta( $ro, '_form', true ), 'form template copied once at duplication' );
	update_post_meta( $en, '_form', '<p>EN</p>' );
	devorba_assert_eq( get_post_meta( $ro, '_form', true ) === '<p>EN</p>', false, 'then independent' );
	devorba_assert_eq( FieldModes::mode( '_form', devorba_test_post( array(), 'ro' ) ), 'copy_once', '_form of another post type unchanged' );
	devorba_assert_eq( FieldModes::mode( '_other_meta', $ro ), 'copy_once', 'other keys unchanged' );
}

function test_cf7_duplicate_gets_target_locale() {
	devorba_test_langs();
	$ro = devorba_cf7_form( 'Locale Test', 'ro' );
	update_post_meta( $ro, '_locale', 'ro_RO' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$ru = devorba_duplicate_post( $ro, 'ru' );
	devorba_assert_eq( get_post_meta( $en, '_locale', true ), 'en_US', 'en duplicate gets the en locale' );
	devorba_assert_eq( get_post_meta( $ru, '_locale', true ), 'ru_RU', 'ru duplicate gets the ru locale' );
	devorba_assert_eq( get_post_meta( $ro, '_locale', true ), 'ro_RO', 'original untouched' );
	devorba_assert_eq( count( get_post_meta( $en, '_locale', false ) ), 1, 'exactly one _locale row' );
}

function test_cf7_shortcode_id_is_hash_not_numeric() {
	list( $ro, $en ) = devorba_cf7_trio( 'Id Hash Test' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$out = apply_filters( 'shortcode_atts_wpcf7', array( 'id' => (string) $ro, 'title' => '' ), array(), array(), 'wpcf7' );
	devorba_assert( 1 === preg_match( '/^[0-9a-f]{7}$/', (string) $out['id'] ), 'id is a 7-character hash' );
	devorba_assert_eq( $out['id'], $out['hash'], 'hash kept alongside' );
}

/**
 * Write a CF7 language pack for $locale (WP_LANG_DIR/plugins) translating $map; returns its path.
 */
function devorba_cf7_pack( string $locale, array $map ): string {
	$dir = WP_LANG_DIR . '/plugins';
	wp_mkdir_p( $dir );
	$mo = new MO();
	foreach ( $map as $en => $translated ) {
		$mo->add_entry( new Translation_Entry( array( 'singular' => $en, 'translations' => array( $translated ) ) ) );
	}
	$path = $dir . '/contact-form-7-' . $locale . '.mo';
	$mo->export_to_file( $path );
	return $path;
}

/**
 * A pilot migration: translated forms kept the original's messages ("Îți mulțumesc pentru mesaj…")
 * on /en/ and /ru/. Messages still equal to CF7's default in the original's locale become the
 * default of the translation's locale; edited messages stay for translation.
 */
function test_cf7_duplicate_gets_default_messages_of_its_locale() {
	$sent = 'Thank you for your message. It has been sent.';
	$fail = 'There was an error trying to send your message. Please try again later.';
	$made = array(
		devorba_cf7_pack( 'ro_RO', array( $sent => 'Îți mulțumesc pentru mesaj. A fost trimis.', $fail => 'A apărut o eroare. Încearcă din nou.' ) ),
		devorba_cf7_pack( 'ru_RU', array( $sent => 'Спасибо за Ваше сообщение. Оно успешно отправлено.' ) ),
	);
	try {
		devorba_test_langs();
		$ro       = devorba_cf7_form( 'Mesaje', 'ro' );
		$messages = (array) get_post_meta( $ro, '_messages', true );
		$messages['mail_sent_ok']     = 'Îți mulțumesc pentru mesaj. A fost trimis.';
		$messages['mail_sent_ng']     = 'Mesaj scris de mână.';
		$messages['validation_error'] = 'One or more fields have an error. Please check and try again.';
		update_post_meta( $ro, '_messages', $messages );
		update_post_meta( $ro, '_locale', 'ro_RO' );

		$en  = devorba_duplicate_post( $ro, 'en' );
		$got = (array) get_post_meta( $en, '_messages', true );
		devorba_assert_eq( $got['mail_sent_ok'] ?? null, $sent, 'en: the ro default becomes the English default' );
		devorba_assert_eq( $got['mail_sent_ng'] ?? null, 'Mesaj scris de mână.', 'an edited message is kept for translation' );

		$ru  = devorba_duplicate_post( $ro, 'ru' );
		$got = (array) get_post_meta( $ru, '_messages', true );
		devorba_assert_eq( $got['mail_sent_ok'] ?? null, 'Спасибо за Ваше сообщение. Оно успешно отправлено.', 'ru: the Russian default' );
		devorba_assert_eq( $got['validation_error'] ?? null, 'One or more fields have an error. Please check and try again.', 'untranslated in the ro pack: not a ro default, kept' );
		devorba_assert_eq( get_post_meta( $ro, '_messages', true )['mail_sent_ok'], 'Îți mulțumesc pentru mesaj. A fost trimis.', 'original untouched' );
	} finally {
		foreach ( $made as $path ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		@rmdir( WP_LANG_DIR . '/plugins' ); // phpcs:ignore
		@rmdir( WP_LANG_DIR ); // phpcs:ignore
	}
}

function test_cf7_messages_kept_without_the_target_pack() {
	$path = devorba_cf7_pack( 'ro_RO', array( 'Thank you for your message. It has been sent.' => 'Îți mulțumesc pentru mesaj. A fost trimis.' ) );
	try {
		devorba_test_langs( array( 'ro', 'en', 'de' ) );
		$ro       = devorba_cf7_form( 'Fara pachet', 'ro' );
		$messages = (array) get_post_meta( $ro, '_messages', true );
		$messages['mail_sent_ok'] = 'Îți mulțumesc pentru mesaj. A fost trimis.';
		update_post_meta( $ro, '_messages', $messages );
		update_post_meta( $ro, '_locale', 'ro_RO' );
		$de = devorba_duplicate_post( $ro, 'de' );
		devorba_assert_eq( get_post_meta( $de, '_messages', true )['mail_sent_ok'] ?? null, 'Îți mulțumesc pentru mesaj. A fost trimis.', 'no de_DE pack: the messages stay as they are' );
	} finally {
		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		@rmdir( WP_LANG_DIR . '/plugins' ); // phpcs:ignore
		@rmdir( WP_LANG_DIR ); // phpcs:ignore
	}
}
