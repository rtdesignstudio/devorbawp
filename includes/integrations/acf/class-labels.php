<?php
/**
 * Texts of ACF/SCF field groups in the current language: the strings of ACFML's field group
 * packages, imported from WPML (StringsStep, domain acf-field-group-{group}, 0.9.2).
 *
 * ACFML names each string after the field and the property it belongs to, with the md5 of the
 * original text: field-{field ID or key}-{property}-{md5} (label, instructions, placeholder,
 * prepend, append, message, button_label, ui_on_text, ui_off_text, and choices, one string per
 * choice label), layout-{layout key}-label-{md5} for the layouts of a flexible content field. On
 * acf/load_field the texts of a field whose current original has a translation in the current
 * language are replaced; any other text stays as it is (a changed original falls back to itself,
 * as with WPML).
 *
 * Only where string translations apply (Gettext: the front end and the REST/AJAX requests that
 * come from it): the admin, and so the field group editor that saves fields, sees the originals.
 * ACF keeps a loaded field for the rest of the request: after a language switch (a theme switching
 * around a block), the fields loaded with translated texts are loaded again; DeVorbaWP's own
 * switches while it resolves a URL do not count.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Core\Context;
use DeVorba\Core\Links;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Labels {

	/**
	 * Domain prefix of the imported field group strings (the WPML context).
	 */
	const PREFIX = 'acf-field-group-';

	/**
	 * Field properties ACFML translates (as plain strings).
	 */
	const PROPS = array( 'label', 'instructions', 'placeholder', 'prepend', 'append', 'message', 'button_label', 'ui_on_text', 'ui_off_text' );

	/**
	 * Translations of the field group strings of one language: [ key, name => value ], key = the
	 * language and the strings version they were read for.
	 *
	 * @var array
	 */
	private static $index = array(
		'key'   => '',
		'names' => array(),
	);

	/**
	 * Whether ACF loaded a field since the last language event, and whether field group
	 * translations were in force then.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * @var bool
	 */
	private static $had_names = false;

	public static function init(): void {
		add_filter( 'acf/load_field', array( __CLASS__, 'translate_field' ), 20, 1 );
		add_action( 'devorba/language_switched', array( __CLASS__, 'forget_loaded' ), 20, 0 );
		add_action( 'devorba/language_ready', array( __CLASS__, 'forget_loaded' ), 20, 0 );
	}

	/**
	 * acf/load_field: the texts of the field in the current language.
	 *
	 * @param mixed $field
	 * @return mixed
	 */
	public static function translate_field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$names           = self::names();
		self::$loaded    = true;
		self::$had_names = self::$had_names || array() !== $names;
		if ( array() === $names ) {
			return $field;
		}
		$ids = array();
		if ( ! empty( $field['ID'] ) && is_numeric( $field['ID'] ) ) {
			$ids[] = (string) (int) $field['ID'];
		}
		if ( isset( $field['key'] ) && is_string( $field['key'] ) && '' !== $field['key'] ) {
			$ids[] = $field['key'];
		}
		foreach ( self::PROPS as $prop ) {
			if ( isset( $field[ $prop ] ) && is_string( $field[ $prop ] ) && '' !== $field[ $prop ] ) {
				$field[ $prop ] = self::lookup( $names, $ids, 'field', $prop, $field[ $prop ] );
			}
		}
		if ( isset( $field['choices'] ) && is_array( $field['choices'] ) ) {
			foreach ( $field['choices'] as $value => $label ) {
				if ( is_string( $label ) && '' !== $label ) {
					$field['choices'][ $value ] = self::lookup( $names, $ids, 'field', 'choices', $label );
				}
			}
		}
		if ( isset( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
			foreach ( $field['layouts'] as $i => $layout ) {
				if ( is_array( $layout ) && isset( $layout['key'], $layout['label'] ) && is_string( $layout['key'] ) && is_string( $layout['label'] ) && '' !== $layout['label'] ) {
					$field['layouts'][ $i ]['label'] = self::lookup( $names, array( $layout['key'] ), 'layout', 'label', $layout['label'] );
				}
			}
		}
		return $field;
	}

	/**
	 * The translation of $text named after one of $ids, or $text.
	 *
	 * @param string[] $ids
	 */
	private static function lookup( array $names, array $ids, string $kind, string $prop, string $text ): string {
		$hash = md5( $text );
		foreach ( $ids as $id ) {
			$name = $kind . '-' . $id . '-' . $prop . '-' . $hash;
			if ( isset( $names[ $name ] ) && '' !== $names[ $name ] ) {
				return (string) $names[ $name ];
			}
		}
		return $text;
	}

	/**
	 * Translations of the field group strings in the current language, name => value (empty where
	 * string translations do not apply).
	 */
	private static function names(): array {
		$map = Gettext::current_map();
		if ( array() === $map ) {
			return array();
		}
		$key = Context::current() . '|' . Store::version();
		if ( $key !== self::$index['key'] ) {
			$names = array();
			foreach ( $map as $domain => $contexts ) {
				if ( 0 === strpos( (string) $domain, self::PREFIX ) && isset( $contexts[''] ) && is_array( $contexts[''] ) ) {
					$names += $contexts[''];
				}
			}
			self::$index = array(
				'key'   => $key,
				'names' => $names,
			);
		}
		return self::$index['names'];
	}

	/**
	 * The language changed: when the old or the new language has field group translations, the
	 * fields ACF loaded since are loaded again on next use (with the texts of the new language).
	 * Not for DeVorbaWP's own switches while it resolves a URL (hreflang, the switcher,
	 * the WPML permalink filter, link conversion): they are undone before anything is shown.
	 */
	public static function forget_loaded(): void {
		if ( ! self::$loaded || Links::resolving() ) {
			return;
		}
		$reload          = self::$had_names || array() !== self::names();
		self::$loaded    = false;
		self::$had_names = false;
		if ( $reload && function_exists( 'acf_get_store' ) ) {
			$store = acf_get_store( 'fields' );
			if ( is_object( $store ) && method_exists( $store, 'reset' ) ) {
				$store->reset();
			}
		}
	}
}
