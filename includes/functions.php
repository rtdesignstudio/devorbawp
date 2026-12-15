<?php
/**
 * Global helper functions (public API).
 *
 * @package DeVorba
 */

defined( 'ABSPATH' ) || exit;

use DeVorba\Core\Context;
use DeVorba\Core\Duplicator;
use DeVorba\Core\Languages;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Core\Switcher;
use DeVorba\Core\Translations;
use DeVorba\Strings\Store;

/**
 * A known language (code, name, native, locale, rtl), with the custom native name of the
 * language_names setting when one is set. Null when the code is unknown.
 */
function devorba_get_language( string $code ): ?array {
	$language = Languages::get( $code );
	if ( null === $language ) {
		return null;
	}
	$names = Settings::get()['language_names'];
	if ( isset( $names[ $code ] ) && '' !== $names[ $code ] ) {
		$language['native'] = $names[ $code ];
	}
	return $language;
}

/**
 * Name of language $code as shown to visitors reading in language $display: its native name when
 * $display is the language itself; otherwise the name from the language_display_names setting
 * (imported from WPML), the English name when $display is English, else the native name.
 */
function devorba_language_name_in( string $code, string $display ): string {
	$language = devorba_get_language( $code );
	if ( null === $language ) {
		return $code;
	}
	if ( $code === $display ) {
		return (string) $language['native'];
	}
	$names = Settings::get()['language_display_names'];
	if ( isset( $names[ $display ][ $code ] ) && '' !== $names[ $display ][ $code ] ) {
		return (string) $names[ $display ][ $code ];
	}
	return 'en' === $display ? (string) $language['name'] : (string) $language['native'];
}

/**
 * Active languages, in settings order: code => language array (custom native names applied).
 */
function devorba_active_languages(): array {
	$out = array();
	foreach ( Settings::get()['languages'] as $code ) {
		$language = devorba_get_language( $code );
		if ( $language ) {
			$out[ $code ] = $language;
		}
	}
	return $out;
}

function devorba_default_language(): string {
	return Settings::get()['default_language'];
}

/**
 * Whether a post type is translatable. Single decision point: settings first,
 * then the XML config; unlisted types are not translatable.
 */
function devorba_is_translatable_post_type( string $pt ): bool {
	// The shop types while the WooCommerce switch is off (WooCommerce active): never, whatever is stored.
	if ( \DeVorba\Integrations\Woocommerce\Toggle::shop_type_off( 'post_types', $pt ) ) {
		return false;
	}
	$result = Settings::translatable( 'post_types', $pt );
	return (bool) apply_filters( 'devorba/is_translatable_post_type', $result, $pt );
}

/**
 * Whether a taxonomy is translatable (see devorba_is_translatable_post_type()).
 */
function devorba_is_translatable_taxonomy( string $tax ): bool {
	if ( \DeVorba\Integrations\Woocommerce\Toggle::shop_type_off( 'taxonomies', $tax ) ) {
		return false;
	}
	$result = Settings::translatable( 'taxonomies', $tax );
	return (bool) apply_filters( 'devorba/is_translatable_taxonomy', $result, $tax );
}

/**
 * Element type of a post, e.g. post_page.
 */
function devorba_post_element_type( int $post_id ): string {
	return 'post_' . (string) get_post_type( $post_id );
}

function devorba_get_element_language( int $id, string $element_type ): ?string {
	$row = Translations::row( $element_type, $id );
	return $row ? $row['lang'] : null;
}

/**
 * All translations of an element, itself included: lang => id.
 */
function devorba_get_translations( int $id, string $element_type ): array {
	$row = Translations::row( $element_type, $id );
	if ( ! $row ) {
		return array();
	}
	$out = array();
	foreach ( Translations::group( (int) $row['group_id'] ) as $lang => $member ) {
		if ( $member['type'] === $element_type ) {
			$out[ $lang ] = $member['id'];
		}
	}
	return $out;
}

function devorba_get_translation( int $id, string $lang, string $element_type ): ?int {
	return Translations::translation( $element_type, $id, $lang );
}

/**
 * Current language code ("all" in admin when the admin language is "all").
 */
function devorba_current_language(): string {
	return Context::current();
}

/**
 * Switch the current language, or restore the previous one with null.
 */
function devorba_switch_language( ?string $lang ): void {
	Context::switch_to( $lang );
}

/**
 * Translate a URL into $lang. A post or term URL gives its translation's URL, or the
 * language home when the translation is missing; any other URL only changes its prefix.
 */
function devorba_translate_url( string $url, string $lang ): string {
	return Links::translate_url( $url, $lang );
}

/**
 * Home URL of a language (with a trailing slash).
 */
function devorba_home_url( string $lang ): string {
	return Links::home( $lang );
}

/**
 * Language switcher entries for the current request: code, name, native, locale, url,
 * active, missing and flag_url. Args: skip_missing (bool), order ('settings').
 */
function devorba_get_switcher_items( array $args = array() ): array {
	return Switcher::items( $args );
}

/**
 * Language switcher HTML. Args: style ('list'|'dropdown'), skip_missing, flags, current (bool),
 * names ('native'|'current'|'both'), open ('click'|'hover', for the dropdown), order. Display args
 * left out come from the switcher settings.
 */
function devorba_language_switcher( array $args = array() ): string {
	return Switcher::render( $args );
}

/**
 * Duplicate a post into $lang as a draft translation (same group as the source).
 * Errors: devorba_exists, devorba_not_translatable, devorba_bad_lang.
 *
 * @return int|\WP_Error New post id.
 */
function devorba_duplicate_post( int $post_id, string $lang ) {
	return Duplicator::duplicate( $post_id, $lang );
}

/**
 * Duplicate a term into $lang as its translation (same group): same name and description, slug
 * {slug}-{lang}, parent mapped to its translation (duplicated too when missing), term meta copied.
 * Errors: devorba_exists, devorba_not_translatable, devorba_bad_lang.
 *
 * @return int|\WP_Error New term id.
 */
function devorba_duplicate_term( int $term_id, string $taxonomy, string $lang ) {
	$term = get_term( $term_id, $taxonomy );
	if ( ! $term instanceof \WP_Term ) {
		return new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
	}
	$tt = Duplicator::duplicate_term( (int) $term->term_taxonomy_id, $lang );
	if ( is_wp_error( $tt ) ) {
		return $tt;
	}
	$new = Duplicator::term_by_tt( (int) $tt );
	return $new ? (int) $new->term_id : new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
}

/**
 * Register a string for translation (upsert). Returns its id, 0 on failure.
 */
function devorba_register_string( string $domain, string $name, string $value, string $context = '' ): int {
	return Store::register( $domain, $name, $value, $context );
}

/**
 * Translation of a registered string in $lang (default: the current language);
 * the original $value when there is none.
 */
function devorba_translate_string( string $value, string $domain, string $name, ?string $lang = null, string $context = '' ): string {
	$lang = null === $lang ? Context::current() : strtolower( $lang );
	$map  = Store::map( $lang );
	return isset( $map[ $domain ][ $context ][ $name ] ) ? (string) $map[ $domain ][ $context ][ $name ] : $value;
}

/**
 * Save the translation of a registered string. False when the string is unknown.
 */
function devorba_add_string_translation( string $domain, string $name, string $lang, string $value, string $context = '' ): bool {
	$row = Store::find( $domain, $name, $context );
	return $row ? Store::set_translation( (int) $row['id'], $lang, $value ) : false;
}
