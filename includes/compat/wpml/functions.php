<?php
/**
 * Legacy global functions of the WPML API, answered by DeVorbaWP.
 * Loaded only when the compatibility module is enabled.
 *
 * @package DeVorba
 */

use DeVorba\Compat\Wpml\Module;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'icl_get_languages' ) ) {
	/**
	 * Languages for a custom switcher, keyed by code.
	 *
	 * @param string|array $args Query string ("skip_missing=0&orderby=code") or array.
	 */
	function icl_get_languages( $args = '' ) {
		return Module::languages( $args );
	}
}

if ( ! function_exists( 'icl_object_id' ) ) {
	/**
	 * Translation id of a post (post id) or term (term id), or null.
	 *
	 * @param mixed       $id
	 * @param string      $type
	 * @param bool        $return_original
	 * @param string|null $lang
	 */
	function icl_object_id( $id, $type = 'post', $return_original = false, $lang = null ) {
		return Module::object_id( $id, $type, $return_original, $lang );
	}
}

if ( ! function_exists( 'wpml_get_default_language' ) ) {
	function wpml_get_default_language() {
		return devorba_default_language();
	}
}

if ( ! function_exists( 'icl_t' ) ) {
	/**
	 * Translation of a registered string; the original value when there is none.
	 *
	 * @param string|array $context               Text domain, or [ 'domain' => ..., 'context' => ... ].
	 * @param string       $name
	 * @param string|false $original_value        False: the registered value is returned when untranslated.
	 * @param bool|null    $has_translation       Set to whether a translation was found.
	 * @param bool         $disable_auto_register Unused.
	 * @param string|null  $language_code         Defaults to the current language.
	 * @return mixed
	 */
	function icl_t( $context, $name, $original_value = false, &$has_translation = null, $disable_auto_register = false, $language_code = null ) {
		return Module::translate_string( $context, $name, $original_value, $has_translation, $language_code );
	}
}

if ( ! function_exists( 'icl_translate' ) ) {
	/**
	 * @param string|array $context
	 * @param string       $name
	 * @param string|false $value
	 * @param bool         $allow_empty_value Unused.
	 * @param bool|null    $has_translation   Set to whether a translation was found.
	 * @param string|null  $target_lang       Defaults to the current language.
	 * @return mixed
	 */
	function icl_translate( $context, $name, $value = false, $allow_empty_value = false, &$has_translation = null, $target_lang = null ) {
		return Module::translate_string( $context, $name, $value, $has_translation, $target_lang );
	}
}

if ( ! function_exists( 'icl_register_string' ) ) {
	/**
	 * @param string|array $context           Text domain, or [ 'domain' => ..., 'context' => ... ].
	 * @param string       $name              Empty: md5( $value ).
	 * @param string|array $value
	 * @param bool         $allow_empty_value Unused.
	 * @param string       $source_lang       Defaults to the default language.
	 * @return int|false The string id.
	 */
	function icl_register_string( $context, $name, $value, $allow_empty_value = false, $source_lang = '' ) {
		return Module::register_string( $context, $name, $value, $allow_empty_value, $source_lang );
	}
}

if ( ! function_exists( 'icl_add_string_translation' ) ) {
	/**
	 * Store a translation. Only ICL_TM_COMPLETE (10) is applied.
	 *
	 * @param int         $string_id
	 * @param string      $language
	 * @param string|null $value
	 * @param int|false   $status
	 * @return bool True when stored.
	 */
	function icl_add_string_translation( $string_id, $language, $value = null, $status = false, $translator_id = null, $translation_service = null, $batch_id = null ) {
		return Module::add_string_translation( $string_id, $language, $value, $status );
	}
}
