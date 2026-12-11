<?php
/**
 * Public API surface the compatibility module must provide: name => const|func|hook.
 */
return array(
	'ICL_LANGUAGE_CODE'                 => 'const',
	'ICL_TM_COMPLETE'                   => 'const',
	'icl_get_languages'                 => 'func',
	'icl_object_id'                     => 'func',
	'icl_add_string_translation'        => 'func',
	'icl_t'                             => 'func',
	'icl_register_string'               => 'func',
	'icl_translate'                     => 'func',
	'wpml_current_language'             => 'hook',
	'wpml_add_language_selector'        => 'hook',
	'wpml_object_id'                    => 'hook',
	'wpml_default_language'             => 'hook',
	'wpml_switch_language'              => 'hook',
	'wpml_active_languages'             => 'hook',
	'wpml_post_language_details'        => 'hook',
	'wpml_permalink'                    => 'hook',
	'wpml_translate_single_string'      => 'hook',
	'wpml_get_default_language'         => 'hook',
	'wpml_add_string_translation'       => 'hook',
	'wpml_string_id'                    => 'hook',
	'wpml_set_element_language_details' => 'hook',
	'wpml_register_single_string'       => 'hook',
	'wpml_element_has_translations'     => 'hook',
);
