<?php
/**
 * ACF/SCF options pages per language.
 *
 * Like ACFML, the "options" post ID (also "option") is rewritten to "options_{lang}" while a
 * non-default language is being used (front-end, REST, AJAX) or edited (admin working language),
 * so values live in `options_{lang}_{field}` / `_options_{lang}_{field}` rows and existing ACFML
 * values are read as-is. The default language, and the admin language "all" (which edits the default
 * language), keep plain "options". As ACFML does, only "options"/"option" are rewritten: options
 * pages with a custom post ID (acf_add_options_page( array( 'post_id' => 'theme_settings' ) )) and
 * explicit IDs such as "options_en" are left alone.
 *
 * Shared fields (S10, S12): a top-level field whose resolved mode (Fields: its Translation setting,
 * then the fallback such as the compat preference) is "copy" or "ignore" has one value for all
 * languages, stored on "options". Its sub fields (repeater rows, group and flexible content sub
 * fields) follow it, whatever their own mode. Reads and writes are routed the same way:
 *
 * - through the rewrite (get_field/update_field/add_row/update_row/delete_row/update_sub_field/
 *   have_rows with "option"/"options"), a shared value is read from and written to "options";
 * - inside a have_rows() loop started on "option"/"options", update_sub_field( 'name', … ) (string
 *   selector, post ID taken from the loop) writes where the loop reads, even if the loop body read
 *   something else in between; explicit IDs never follow a loop;
 * - in the admin (not AJAX), options_{lang} reads of a shared value use "options", and the admin
 *   options page form save (posted with its "options" screen marker) writes the fields it submitted
 *   to "options". During any acf/save_post this is the only redirect: a rewrite set by a save hook
 *   never routes the save, and an update_field( …, 'option' ) inside a save hook stays on
 *   options_{lang};
 * - everything else stays on options_{lang}: explicit "options_{lang}" IDs, a front-end acf_form()
 *   (it renders and saves its own options_{lang} post ID, so a submit can never overwrite the
 *   default language with values it did not show), and delete_field() (which never deletes the
 *   shared value: it only removes the language row). update_field( x, null, 'option' ) is a
 *   rewritten write, so for a shared field it clears the value on "options".
 *
 * The rewrite is remembered (self::$rewritten) from acf_get_valid_post_id() until the next one
 * that is not ACF re-validating the same ID inside the same call; a rendered form and the start of
 * acf/save_post forget it. So add_row() (a read, then a write) is routed as a whole, and an explicit
 * ID is never redirected by an earlier rewrite.
 *
 * Fallback (on by default since 0.5.1; the site setting acf_options_fallback, kept off on sites
 * upgraded from 0.5.0 with per-language values): when a top-level field has no value of its own in a
 * non-default language (no reference row, null or '', a repeater or flexible content without rows,
 * a group whose sub fields are all empty), the value of the default language ("options") is used.
 * It is read only, never written. The field setting devorba_options_no_fallback ("Leave empty in
 * other languages") turns it off for a field. With the site setting off, the fallback applies
 * only to the fields that had the 0.5.0 opt-in devorba_options_fallback ticked, as in 0.5.0.
 * Sub fields follow their top-level field's value. The fallback only applies to reads that went
 * through the "options" rewrite (not to explicit IDs such as "options_en"), and never in the admin,
 * so an options page edit form shows (and saves) only the language's own values.
 *
 * Every language its own values (0.9.1; the site setting acf_options_per_language, off by default,
 * turned on by the WPML import on sites that used ACFML): no field is shared. ACFML always stores and
 * reads options per language (options_{lang}_{field}); its Copy mode only copies the value when it is
 * saved. So with this setting a Copy or Don't translate field is read from and saved to options_{lang}
 * like any other, and the field modes keep their meaning for posts only. The fallback (above) still
 * decides what an empty language shows; the import turns it off with ACFML (WPML showed it empty),
 * and turns acf_options_fallback_text on when the ACFML of the site completes text fields set to
 * Translate from the default language (0.9.4, see untranslated_text()).
 *
 * Behaviour to know (ACFML parity): get_fields( 'option' ) in a non-default language lists only the
 * stored options_{lang} rows. Rewritten and explicit reads of the same field share ACF's value cache
 * within a request.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Admin\Admin;
use DeVorba\Core\Context;

defined( 'ABSPATH' ) || exit;

class Options {

	/**
	 * Name of the field setting that turns the fallback off ("Leave empty in other languages").
	 */
	const NO_FALLBACK = 'devorba_options_no_fallback';

	/**
	 * The 0.5.0 per-field opt-in ("Fall back to the default language"), read while the site
	 * setting acf_options_fallback is off.
	 */
	const LEGACY_FALLBACK = 'devorba_options_fallback';

	/**
	 * Most levels walked from a sub field up to its top-level field.
	 */
	const MAX_DEPTH = 10;

	/**
	 * The options_{lang} post ID produced by the latest "options" rewrite, or '' (see the class doc).
	 *
	 * @var string
	 */
	private static $rewritten = '';

	/**
	 * Value loads that followed the "options" rewrite and have not reached acf/load_value yet,
	 * as "{post_id}|{field name}|{field key}" => true. Keyed, because a container's own load_value
	 * loads its sub fields (nested loads) before this plugin's load_value filter sees the container.
	 *
	 * @var array<string,bool>
	 */
	private static $pending = array();

	/**
	 * Keys of the have_rows() loops started on a rewritten "option"/"options" ("selector=…/post_id=…",
	 * as ACF builds them) => true. Sub field writes inside such a loop go where the loop reads, even
	 * when another read in the loop body forgot the rewrite.
	 *
	 * @var array<string,bool>
	 */
	private static $loops = array();

	public static function init(): void {
		add_filter( 'acf/validate_post_id', array( __CLASS__, 'filter_post_id' ), 20, 1 );
		add_filter( 'acf/pre_load_value', array( __CLASS__, 'begin_load' ), 1, 3 );
		add_filter( 'acf/load_value', array( __CLASS__, 'load_value' ), 20, 3 );
		add_filter( 'acf/load_reference', array( __CLASS__, 'load_reference' ), 20, 3 );
		add_filter( 'acf/pre_update_value', array( __CLASS__, 'pre_update_value' ), 20, 4 );
		add_filter( 'acf/pre_render_fields', array( __CLASS__, 'forget_rewrite' ), 1, 1 );
		add_action( 'acf/save_post', array( __CLASS__, 'forget_rewrite' ), 0, 1 );
		add_action( 'acf/render_field_settings', array( __CLASS__, 'render_setting' ), 10, 1 );
		add_filter( 'acf/update_field', array( __CLASS__, 'sanitize_setting' ), 10, 1 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * acf/validate_post_id: "options"/"option" becomes "options_{lang}" outside the default language.
	 * Any other ID forgets an earlier rewrite, unless ACF is re-validating the ID it just produced.
	 *
	 * @param mixed $post_id
	 * @return mixed
	 */
	public static function filter_post_id( $post_id ) {
		if ( 'options' !== $post_id && 'option' !== $post_id ) {
			if ( '' !== self::$rewritten && self::$rewritten === $post_id && self::revalidating() ) {
				// ACF re-validating its own ID inside the same call (have_rows() has not pushed its loop yet).
				return $post_id;
			}
			self::$rewritten = '';
			if ( self::$loops && ( is_string( $post_id ) || is_int( $post_id ) ) && self::prune_loops() ) {
				// An explicit have_rows() on the same key is not a rewritten loop.
				$selector = self::have_rows_selector();
				if ( null !== $selector ) {
					unset( self::$loops[ "selector={$selector}/post_id={$post_id}" ] );
				}
			}
			return $post_id;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang || devorba_default_language() === $lang ) {
			self::$rewritten = '';
			return $post_id;
		}
		self::$rewritten = 'options_' . $lang;
		$selector        = self::have_rows_selector();
		if ( null !== $selector ) {
			self::$loops[ 'selector=' . $selector . '/post_id=' . self::$rewritten ] = true;
		}
		return self::$rewritten;
	}

	/**
	 * The selector of the have_rows() call that called acf_get_valid_post_id() directly, or null.
	 */
	private static function have_rows_selector(): ?string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- caller check, no output.
		$trace = debug_backtrace( 0, 8 );
		foreach ( $trace as $i => $frame ) {
			if ( isset( $frame['function'] ) && 'acf_get_valid_post_id' === $frame['function'] && ! isset( $frame['class'] ) ) {
				$caller = isset( $trace[ $i + 1 ] ) ? $trace[ $i + 1 ] : array();
				if ( isset( $caller['function'], $caller['args'][0] ) && 'have_rows' === $caller['function'] && ! isset( $caller['class'] ) && is_string( $caller['args'][0] ) ) {
					return $caller['args'][0];
				}
				return null;
			}
		}
		return null;
	}

	/**
	 * Whether a sub field write on $post_id belongs to an active have_rows() loop that was started on a
	 * rewritten "option"/"options" for the same top-level field.
	 *
	 * @param string $post_id
	 * @param array  $field
	 * @param array  $top
	 */
	private static function in_rewritten_loop( string $post_id, array $field, array $top ): bool {
		if ( ! self::$loops || $field['key'] === $top['key'] || ! self::prune_loops() ) {
			return false;
		}
		$match = false;
		foreach ( self::active_loops() as $loop ) {
			if ( isset( $loop['key'], $loop['post_id'], $loop['name'], $loop['field']['key'] ) && isset( self::$loops[ $loop['key'] ] )
				&& $post_id === $loop['post_id'] && $top['key'] === $loop['field']['key'] && 0 === strpos( (string) $field['name'], $loop['name'] . '_' ) ) {
				$match = true;
				break;
			}
		}
		return $match && self::loop_sub_field_write();
	}

	/**
	 * ACF's active have_rows() loops.
	 *
	 * @return array[]
	 */
	private static function active_loops(): array {
		if ( ! function_exists( 'acf' ) ) {
			return array();
		}
		$acf = acf();
		return isset( $acf->loop ) && is_object( $acf->loop ) && ! empty( $acf->loop->loops ) ? (array) $acf->loop->loops : array();
	}

	/**
	 * Forget recorded loops that are no longer in ACF's loop stack. Whether any recorded loop is left.
	 */
	private static function prune_loops(): bool {
		$active = array();
		foreach ( self::active_loops() as $loop ) {
			if ( isset( $loop['key'] ) && is_string( $loop['key'] ) ) {
				$active[ $loop['key'] ] = true;
			}
		}
		self::$loops = array_intersect_key( self::$loops, $active );
		return ! empty( self::$loops );
	}

	/**
	 * Whether the value being written was passed to acf_update_value() by a sub field function with a
	 * string selector (update_sub_field( 'title', … ) and the *_sub_row functions): the only calls that
	 * take their post ID from the active loop instead of validating one. Explicit IDs (update_field,
	 * array selectors) never follow a loop.
	 */
	private static function loop_sub_field_write(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- caller check, no output.
		$trace = debug_backtrace( 0, 8 );
		foreach ( $trace as $i => $frame ) {
			if ( isset( $frame['function'] ) && 'acf_update_value' === $frame['function'] && ! isset( $frame['class'] ) ) {
				$caller = isset( $trace[ $i + 1 ] ) ? $trace[ $i + 1 ] : array();
				return isset( $caller['function'], $caller['args'][0] ) && ! isset( $caller['class'] )
					&& in_array( $caller['function'], array( 'update_sub_field', 'add_sub_row', 'update_sub_row', 'delete_sub_row' ), true )
					&& is_string( $caller['args'][0] );
			}
		}
		return false;
	}

	/**
	 * Whether the fallback applies to a top-level field: on for the site (settings
	 * acf_options_fallback) and not turned off for the field.
	 *
	 * @param array $field
	 */
	private static function fallback_on( array $field ): bool {
		if ( empty( \DeVorba\Core\Settings::get()['acf_options_fallback'] ) ) {
			// Site setting off (sites upgraded from 0.5.0): the 0.5.0 per-field opt-in still applies.
			return ! empty( $field[ self::LEGACY_FALLBACK ] );
		}
		return empty( $field[ self::NO_FALLBACK ] );
	}

	/**
	 * Field types ACFML completes from the default language.
	 */
	const TEXT_TYPES = array( 'text', 'textarea', 'wysiwyg' );

	/**
	 * The rule of ACFML (DefaultLanguageFallbackHooks), with the site fallback off and the setting
	 * acf_options_fallback_text on: a text field set to Translate that was never saved in this
	 * language (no reference row). One saved empty stays empty.
	 *
	 * @param string $post_id
	 * @param array  $field
	 */
	private static function untranslated_text( string $post_id, array $field ): bool {
		$settings = \DeVorba\Core\Settings::get();
		return empty( $settings['acf_options_fallback'] ) && ! empty( $settings['acf_options_fallback_text'] )
			&& empty( $field[ self::NO_FALLBACK ] )
			&& in_array( $field['type'] ?? '', self::TEXT_TYPES, true )
			&& 'translate' === Fields::mode_for_field( $field )
			&& function_exists( 'acf_get_metadata' )
			&& empty( acf_get_metadata( $post_id, (string) $field['name'], true ) );
	}

	/**
	 * Whether the read is part of a row write (add_row() and the other row functions read the
	 * current rows, then write them all back): the fallback value must never be written to the
	 * language. Only called when the fallback would apply.
	 */
	private static function in_row_write(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- caller check, no output.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
			if ( isset( $frame['function'] ) && ! isset( $frame['class'] ) && in_array( $frame['function'], array( 'add_row', 'update_row', 'delete_row', 'add_sub_row', 'update_sub_row', 'delete_sub_row', 'update_sub_field' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this is the admin options page form save of $post_id (its screen marker is posted), and
	 * it submitted the top-level field. A programmatic acf_save_post() in the admin is not.
	 *
	 * @param string $post_id
	 * @param array  $top
	 */
	private static function is_admin_form_save( string $post_id, array $top ): bool {
		if ( ! doing_action( 'acf/save_post' ) || ! self::in_admin_form() || ! function_exists( 'acf_get_form_data' ) || acf_get_form_data( 'post_id' ) !== $post_id ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- comparisons only; ACF verified the save.
		$screen = isset( $_POST['_acf_screen'] ) && is_string( $_POST['_acf_screen'] ) ? sanitize_key( wp_unslash( $_POST['_acf_screen'] ) ) : '';
		$ok     = 'options' === $screen && isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) && array_key_exists( $top['key'], $_POST['acf'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $ok;
	}

	/**
	 * Whether acf_get_valid_post_id() was called by ACF on an ID one of its own API functions
	 * already validated: acf_maybe_get_field() (get_field, update_field, add_row, update_sub_field…)
	 * or get_field_object() from have_rows().
	 */
	private static function revalidating(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- caller check, no output.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 );
		foreach ( $trace as $i => $frame ) {
			if ( isset( $frame['function'] ) && 'acf_get_valid_post_id' === $frame['function'] && ! isset( $frame['class'] ) ) {
				$caller = isset( $trace[ $i + 1 ]['function'] ) ? $trace[ $i + 1 ]['function'] : '';
				$outer  = isset( $trace[ $i + 2 ]['function'] ) ? $trace[ $i + 2 ]['function'] : '';
				return 'acf_maybe_get_field' === $caller || ( 'get_field_object' === $caller && 'have_rows' === $outer );
			}
		}
		return false;
	}

	/**
	 * acf/pre_render_fields and acf/save_post (first): forget the rewrite. A form renders and saves
	 * its own post ID, so neither may be routed by an earlier get_field( …, 'option' ).
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function forget_rewrite( $value = null ) {
		self::$rewritten = '';
		return $value;
	}

	/**
	 * acf/pre_load_value (runs at the start of every value load, even a cached one): remember whether
	 * this load follows the "options" rewrite.
	 *
	 * @param mixed $value
	 * @param mixed $post_id
	 * @param mixed $field
	 * @return mixed
	 */
	public static function begin_load( $value, $post_id = null, $field = null ) {
		if ( is_string( $post_id ) && is_array( $field ) && isset( $field['key'], $field['name'] ) ) {
			$pending = self::pending_key( $post_id, $field );
			// A cached load returns before acf/load_value: never let an older entry apply to this load.
			unset( self::$pending[ $pending ] );
			if ( '' !== self::$rewritten && self::$rewritten === $post_id ) {
				self::$pending[ $pending ] = true;
			}
		}
		return $value;
	}

	/**
	 * Key of a load in self::$pending.
	 *
	 * @param string $post_id
	 * @param array  $field
	 */
	private static function pending_key( string $post_id, array $field ): string {
		return $post_id . '|' . $field['name'] . '|' . $field['key'];
	}

	/**
	 * acf/load_value on options_{lang}:
	 * - a field whose top-level field's mode is "copy" or "ignore" is shared by all languages (S10):
	 *   its value is the default language's ("options"), on rewritten reads and in the admin;
	 * - a top-level field with the fallback setting uses the default language's value when this
	 *   language has none (rewritten reads only, never in the admin form).
	 *
	 * @param mixed $value
	 * @param mixed $post_id
	 * @param mixed $field
	 * @return mixed
	 */
	public static function load_value( $value, $post_id, $field ) {
		if ( ! is_array( $field ) || ! isset( $field['key'], $field['name'] ) || ! is_string( $post_id ) ) {
			return $value;
		}
		$pending = self::pending_key( $post_id, $field );
		$active  = isset( self::$pending[ $pending ] );
		unset( self::$pending[ $pending ] );
		$admin = self::in_admin_form();
		if ( ( ! $active && ! $admin ) || ! function_exists( 'acf_get_value' ) || '' === self::language( $post_id ) ) {
			return $value;
		}
		$top = self::top_level_field( $field );
		if ( null === $top ) {
			return $value;
		}
		if ( self::is_shared( $top ) ) {
			// Explicit "options": these filters ignore it, so there is no recursion. A sub field's
			// name is already its full meta name ({parent}_{i}_{sub}), the same on "options".
			return acf_get_value( 'options', $field );
		}
		if ( $active && ! $admin && $top['key'] === $field['key'] && self::untranslated_text( $post_id, $field ) && ! self::in_row_write() ) {
			return acf_get_value( 'options', $field );
		}
		if ( ! $active || $admin || $top['key'] !== $field['key'] || ! self::fallback_on( $field ) || ! self::is_empty( $value, $post_id, $field ) || self::in_row_write() ) {
			return $value;
		}
		return acf_get_value( 'options', $field );
	}

	/**
	 * Whether a language has no value of its own for a top-level field: no reference row (never saved
	 * in that language), an empty value, a repeater/flexible content without rows, or a group whose
	 * sub fields are all empty (null, '' or no rows; 0 and '0' are values).
	 *
	 * @param mixed  $value
	 * @param string $post_id
	 * @param array  $field
	 */
	private static function is_empty( $value, string $post_id, array $field ): bool {
		if ( null === $value || '' === $value ) {
			return true;
		}
		if ( ! function_exists( 'acf_get_metadata' ) || empty( acf_get_metadata( $post_id, (string) $field['name'], true ) ) ) {
			return true;
		}
		$type = isset( $field['type'] ) ? $field['type'] : '';
		if ( 'group' === $type ) {
			return self::all_empty( $value );
		}
		return ( 'repeater' === $type || 'flexible_content' === $type ) && empty( $value );
	}

	/**
	 * Whether a value holds nothing: null, '', an empty array, or an array of such values.
	 *
	 * @param mixed $value
	 */
	private static function all_empty( $value ): bool {
		if ( ! is_array( $value ) ) {
			return null === $value || '' === $value || false === $value;
		}
		foreach ( $value as $item ) {
			if ( ! self::all_empty( $item ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * acf/load_reference: a language that has no row yet has no reference either, and ACF then skips
	 * the field. Use the reference of the default language for shared fields (S10) and, on rewritten
	 * reads, for fields with the fallback, so their value can be returned.
	 *
	 * @param mixed $reference
	 * @param mixed $name
	 * @param mixed $post_id
	 * @return mixed
	 */
	public static function load_reference( $reference, $name, $post_id ) {
		if ( ! empty( $reference ) || ! is_string( $name ) || ! is_string( $post_id ) || ! function_exists( 'acf_get_reference' ) || ! function_exists( 'acf_get_field' ) ) {
			return $reference;
		}
		$admin     = self::in_admin_form();
		$rewritten = '' !== self::$rewritten && self::$rewritten === $post_id;
		if ( ( ! $rewritten && ! $admin ) || '' === self::language( $post_id ) ) {
			return $reference;
		}
		$default = acf_get_reference( $name, 'options' );
		$field   = $default ? acf_get_field( $default ) : null;
		if ( ! is_array( $field ) || ! self::is_top_level( $field ) ) {
			return $reference;
		}
		if ( self::is_shared( $field ) ) {
			return $default;
		}
		return $rewritten && ! $admin && ( self::fallback_on( $field ) || self::untranslated_text( $post_id, $field ) ) && ! self::in_row_write() ? $default : $reference;
	}

	/**
	 * acf/pre_update_value: a shared field (its top-level field is "copy" or "ignore", S10) written on
	 * options_{lang} is written to "options" instead when it goes through the "options" rewrite (or a
	 * have_rows() loop started on it), or when it is a field the admin options form of that post ID
	 * submitted. During acf/save_post only the admin form rule applies. Explicit options_{lang}
	 * writes, front-end forms and other saves stay put.
	 *
	 * @param mixed $check
	 * @param mixed $value
	 * @param mixed $post_id
	 * @param mixed $field
	 * @return mixed
	 */
	public static function pre_update_value( $check, $value, $post_id, $field ) {
		if ( null !== $check || ! is_string( $post_id ) || ! is_array( $field ) || ! isset( $field['name'] ) || ! function_exists( 'acf_update_value' ) || '' === self::language( $post_id ) ) {
			return $check;
		}
		$top = self::top_level_field( $field );
		if ( null === $top || ! self::is_shared( $top ) ) {
			return $check;
		}
		if ( doing_action( 'acf/save_post' ) ) {
			// A save is routed by its form only: a rewrite set by a save hook or a field filter
			// must never send a front-end or programmatic options_{lang} save to "options".
			$redirect = self::is_admin_form_save( $post_id, $top );
		} else {
			$redirect = ( '' !== self::$rewritten && self::$rewritten === $post_id ) || self::in_rewritten_loop( $post_id, $field, $top );
		}
		if ( ! $redirect ) {
			return $check;
		}
		// The language's cached (shared) read of this name must not outlive the write.
		if ( function_exists( 'acf_flush_value_cache' ) ) {
			acf_flush_value_cache( $post_id, $field['name'] );
		}
		// Explicit "options": this filter ignores it, so there is no recursion.
		return acf_update_value( $value, 'options', $field );
	}

	/**
	 * The non-default active language of an options_{lang} post ID, or ''.
	 *
	 * @param string $post_id
	 */
	private static function language( string $post_id ): string {
		if ( 0 !== strpos( $post_id, 'options_' ) ) {
			return '';
		}
		$lang = substr( $post_id, 8 );
		return devorba_default_language() !== $lang && isset( devorba_active_languages()[ $lang ] ) ? $lang : '';
	}

	/**
	 * Whether every language has its own values, whatever the fields' modes (site setting
	 * acf_options_per_language, ACFML parity).
	 */
	private static function per_language(): bool {
		return ! empty( \DeVorba\Core\Settings::get()['acf_options_per_language'] );
	}

	/**
	 * Whether a field's resolved mode (Fields: its setting, then the fallback such as the compat
	 * preference) shares its value across languages: "copy" or "ignore" (S10). Never with the site
	 * setting acf_options_per_language: as with ACFML, each language then reads and saves its own
	 * options_{lang} values.
	 *
	 * @param array $field
	 */
	private static function is_shared( array $field ): bool {
		if ( self::per_language() ) {
			return false;
		}
		$mode = Fields::mode_for_field( $field );
		return 'copy' === $mode || 'ignore' === $mode;
	}

	/**
	 * Whether ACF runs in an admin screen (rendering or saving its form), not an AJAX or REST request.
	 */
	private static function in_admin_form(): bool {
		return is_admin() && ! wp_doing_ajax();
	}

	/**
	 * The top-level field of a field (the field itself, or the ancestor that belongs to a field
	 * group), or null when it cannot be resolved (a field built on the fly, a broken parent chain).
	 *
	 * @param array $field
	 */
	private static function top_level_field( array $field ): ?array {
		for ( $depth = 0; $depth <= self::MAX_DEPTH; $depth++ ) {
			if ( self::is_top_level( $field ) ) {
				return $field;
			}
			$parent = isset( $field['parent'] ) ? $field['parent'] : '';
			if ( empty( $parent ) || ! function_exists( 'acf_get_field' ) ) {
				return null;
			}
			$field = acf_get_field( $parent );
			if ( ! is_array( $field ) ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Whether the field belongs to a field group (not to another field). Local (PHP) fields have a
	 * "group_…" key as parent, saved ones the ID of the group post.
	 *
	 * @param array $field
	 */
	private static function is_top_level( array $field ): bool {
		$parent = isset( $field['parent'] ) ? $field['parent'] : '';
		if ( is_string( $parent ) && ! ctype_digit( $parent ) ) {
			return 0 === strpos( $parent, 'group_' );
		}
		return 'acf-field-group' === get_post_type( (int) $parent );
	}

	/**
	 * Whether a field is known to be a sub field (its parent is another field). A field whose parent
	 * is a group, or unknown (a new field in the editor), counts as top-level.
	 *
	 * @param array $field
	 */
	private static function is_sub_field( array $field ): bool {
		$parent = isset( $field['parent'] ) ? $field['parent'] : '';
		if ( is_string( $parent ) && 0 === strpos( $parent, 'field_' ) ) {
			return true;
		}
		return is_numeric( $parent ) && (int) $parent > 0 && 'acf-field' === get_post_type( (int) $parent );
	}

	/**
	 * acf/render_field_settings: the fallback checkbox.
	 *
	 * @param array $field
	 */
	public static function render_setting( $field ): void {
		if ( ! is_array( $field ) || ! function_exists( 'acf_render_field_setting' ) || self::is_sub_field( $field ) ) {
			return;
		}
		acf_render_field_setting(
			$field,
			array(
				'label'        => __( 'Options fallback', 'devorba' ),
				'instructions' => __( 'Options pages only: when a language has no value of its own, the site shows the default language value. Tick to leave it empty instead.', 'devorba' ),
				'type'         => 'true_false',
				'name'         => self::NO_FALLBACK,
				'ui'           => 0,
				'message'      => __( 'Leave empty in other languages', 'devorba' ),
			),
			true
		);
	}

	/**
	 * acf/update_field: store the checkbox as 1 or 0.
	 *
	 * @param array $field
	 * @return array
	 */
	public static function sanitize_setting( $field ) {
		if ( is_array( $field ) && array_key_exists( self::NO_FALLBACK, $field ) ) {
			$field[ self::NO_FALLBACK ] = empty( $field[ self::NO_FALLBACK ] ) ? 0 : 1;
		}
		return $field;
	}

	/**
	 * admin_notices: on an options page, the language being edited and links to the other languages.
	 */
	public static function notice(): void {
		if ( ! function_exists( 'acf_get_options_pages' ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, compared with registered slugs.
		$slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' === $slug || ! self::is_translated_page( $slug ) ) {
			return;
		}
		$current = Context::current();
		$default = devorba_default_language();
		$edited  = Context::ALL === $current ? $default : $current;
		if ( Context::ALL === $current ) {
			/* translators: %s: language name */
			$text = sprintf( __( 'You are editing these options for %s, the default language. Choose a language to edit its own values.', 'devorba' ), Admin::language_label( $default ) );
		} else {
			/* translators: %s: language name */
			$text = sprintf( __( 'You are editing these options for %s. Values are stored per language.', 'devorba' ), Admin::language_label( $edited ) )
				. ' ' . ( self::per_language()
					? __( 'Every field has its own value in each language, as with ACFML (Settings, Advanced).', 'devorba' )
					: __( "Fields set to Copy or Don't translate are shared by all languages.", 'devorba' ) );
			if ( $edited !== $default && ! empty( \DeVorba\Core\Settings::get()['acf_options_fallback'] ) ) {
				/* translators: %s: language name */
				$text .= ' ' . sprintf( __( 'Empty fields show the value from %s on the site.', 'devorba' ), Admin::language_label( $default ) );
			}
		}
		$links = array();
		foreach ( devorba_active_languages() as $code => $language ) {
			if ( $code === $edited && Context::ALL !== $current ) {
				continue;
			}
			$links[] = '<a href="' . esc_url( Admin::lang_url( $code ) ) . '">' . esc_html( $language['native'] ) . '</a>';
		}
		echo '<div class="notice notice-info"><p>' . esc_html( $text ) . ( $links ? ' ' . esc_html__( 'Switch to:', 'devorba' ) . ' ' . implode( ' | ', $links ) : '' ) . '</p></div>';
	}

	/**
	 * Whether the options page with this slug uses the plain "options" (or "option") post ID.
	 */
	private static function is_translated_page( string $slug ): bool {
		foreach ( (array) acf_get_options_pages() as $page ) {
			if ( isset( $page['menu_slug'] ) && sanitize_key( $page['menu_slug'] ) === $slug ) {
				return isset( $page['post_id'] ) && ( 'options' === $page['post_id'] || 'option' === $page['post_id'] );
			}
		}
		return false;
	}
}
