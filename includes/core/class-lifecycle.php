<?php
/**
 * Keeps the translations store in step with post and term lifecycle events.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Lifecycle {

	/**
	 * Terms created by wp_set_object_terms() and not assigned yet: tt_id => taxonomy. A term
	 * created while it is assigned to a post (wp_set_object_terms() by name, wp_set_post_tags(),
	 * tags_input) takes the language of that post, whatever the request language (WP-CLI, cron,
	 * code).
	 *
	 * @var array
	 */
	private static $created = array();

	public static function init(): void {
		add_action( 'wp_insert_post', array( __CLASS__, 'on_insert_post' ), 10, 3 );
		// wp_insert_post() returns before the wp_insert_post action for attachments.
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ) );
		add_action( 'created_term', array( __CLASS__, 'on_created_term' ), 10, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_set_object_terms' ), 5, 4 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted_post' ), 10, 2 );
		add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 3 );
	}

	/**
	 * Language of a newly created element: filterable, falls back to the default language.
	 * Context (Task 3) plugs in through the `devorba/new_element_language` filter.
	 */
	public static function new_element_language( string $element_type, int $id ): string {
		$default = devorba_default_language();
		$lang    = apply_filters( 'devorba/new_element_language', $default, $element_type, $id );
		$lang    = is_string( $lang ) ? strtolower( $lang ) : $default;
		return null !== Languages::get( $lang ) ? $lang : $default;
	}

	/**
	 * @param int      $post_id
	 * @param \WP_Post $post
	 * @param bool     $update
	 */
	public static function on_insert_post( $post_id, $post, $update ): void {
		if ( $update || ! $post instanceof \WP_Post || ! devorba_is_translatable_post_type( $post->post_type ) ) {
			return;
		}
		$type = 'post_' . $post->post_type;
		if ( null !== Translations::row( $type, (int) $post_id ) ) {
			return;
		}
		Translations::set( $type, (int) $post_id, self::new_element_language( $type, (int) $post_id ) );
	}

	/**
	 * @param int $post_id
	 */
	public static function on_add_attachment( $post_id ): void {
		self::on_insert_post( (int) $post_id, get_post( (int) $post_id ), false );
	}

	/**
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 */
	public static function on_created_term( $term_id, $tt_id, $taxonomy ): void {
		if ( ! devorba_is_translatable_taxonomy( (string) $taxonomy ) ) {
			return;
		}
		$type = 'tax_' . $taxonomy;
		if ( null !== Translations::row( $type, (int) $tt_id ) ) {
			return;
		}
		Translations::set( $type, (int) $tt_id, self::new_element_language( $type, (int) $tt_id ) );
		if ( ! Duplicator::running() && self::assigning() ) {
			if ( count( self::$created ) >= 100 ) {
				self::$created = array();
			}
			self::$created[ (int) $tt_id ] = (string) $taxonomy;
		}
	}

	/**
	 * Whether the term being created is created by wp_set_object_terms() (a term given by name
	 * that does not exist yet), which has no hook of its own before it creates terms. Only runs
	 * when a term is created.
	 */
	private static function assigning(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- frame names only.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
			if ( isset( $frame['function'] ) && 'wp_set_object_terms' === $frame['function'] && ! isset( $frame['class'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Terms just created and assigned to a post of a translatable type take the post's language
	 * (the term is alone in its group: nothing else to keep in step). Terms that existed before
	 * keep theirs; duplication tags its own terms.
	 *
	 * @param int    $object_id
	 * @param array  $terms
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( ! self::$created || Duplicator::running() ) {
			return;
		}
		$lang = null;
		foreach ( array_map( 'intval', (array) $tt_ids ) as $tt ) {
			if ( ! isset( self::$created[ $tt ] ) || self::$created[ $tt ] !== (string) $taxonomy ) {
				continue;
			}
			unset( self::$created[ $tt ] );
			if ( null === $lang ) {
				$post_type = get_post_type( (int) $object_id );
				$lang      = $post_type && devorba_is_translatable_post_type( $post_type ) && is_object_in_taxonomy( $post_type, (string) $taxonomy ) ? (string) devorba_get_element_language( (int) $object_id, 'post_' . $post_type ) : '';
			}
			$type = 'tax_' . $taxonomy;
			$row  = Translations::row( $type, $tt );
			if ( '' === $lang || null === $row || $row['lang'] === $lang || count( devorba_get_translations( $tt, $type ) ) > 1 ) {
				continue;
			}
			Translations::set( $type, $tt, $lang );
		}
	}

	/**
	 * Fires on permanent deletion only.
	 *
	 * @param int           $post_id
	 * @param \WP_Post|null $post
	 */
	public static function on_deleted_post( $post_id, $post = null ): void {
		$post_type = $post instanceof \WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( $post_type ) {
			Translations::remove( 'post_' . $post_type, (int) $post_id );
		}
	}

	/**
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 */
	public static function on_delete_term( $term_id, $tt_id, $taxonomy ): void {
		Translations::remove( 'tax_' . $taxonomy, (int) $tt_id );
	}
}
