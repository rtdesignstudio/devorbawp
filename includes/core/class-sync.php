<?php
/**
 * Keeps the members of a translation group in step. Sync is one-directional (spec §3): only a
 * save of the original (the member whose source_lang is NULL) propagates, to its translations;
 * saving a translation never changes the original or the other translations.
 * Sync propagates changes, not state: on save, only what changed on the saved post (post fields against the previous version;
 * meta and terms recorded in memory as they are written, for the current request only) is
 * applied to the other members, for the fields enabled in settings['sync'] and the "copy"
 * custom fields. Sticky changes are applied as they happen (core sticks after the save).
 * Trade-off: an explicit date set while publishing or scheduling a draft for the first time
 * is not synced to the other translations (it cannot be told apart from WordPress stamping "now").
 * With sync.delete, trash, restore and permanent deletion apply to the whole group, from any member.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Sync {

	/**
	 * Recursion guard: true while members are being updated.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Recursion guard: true while trash/restore/delete is propagated.
	 *
	 * @var bool
	 */
	private static $deleting = false;

	/**
	 * Changes recorded in memory, for the current request only, per post since its last save:
	 * id => [ 'meta' => [ key => true ], 'terms' => [ taxonomy => [ 'add' => [ tt => true ], 'remove' => [ tt => true ] ] ] ].
	 * Changes made without a save in the same request are not propagated.
	 *
	 * @var array
	 */
	private static $dirty = array();

	/**
	 * Most posts with pending changes kept in memory (oldest dropped first).
	 */
	const DIRTY_LIMIT = 200;

	/**
	 * Statuses whose post_date is not fixed yet (WordPress resets it to "now" on each save).
	 */
	const FLOATING_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	public static function init(): void {
		// wp_after_insert_post runs once the post, its terms and its meta are saved (REST included),
		// so the values copied are the final ones of the save.
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_save' ), 10, 4 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'first_publish_date' ), 10, 2 );
		add_action( 'added_post_meta', array( __CLASS__, 'record_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'record_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'record_meta' ), 10, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'record_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'record_removed_terms' ), 10, 3 );
		add_action( 'post_stuck', array( __CLASS__, 'on_sticky_change' ) );
		add_action( 'post_unstuck', array( __CLASS__, 'on_sticky_change' ) );
		add_action( 'trashed_post', array( __CLASS__, 'on_trashed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrashed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
		// wp_delete_attachment() does not fire before_delete_post.
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Whether Sync is writing to the members of a group (its own saves are not user edits).
	 */
	public static function running(): bool {
		return self::$running;
	}

	/**
	 * Drop the changes recorded in memory (test isolation; a request never needs it).
	 */
	public static function reset(): void {
		self::$dirty    = array();
		self::$running  = false;
		self::$deleting = false;
	}

	/**
	 * Other members of the group of a post (same element type): lang => id.
	 */
	private static function members( int $post_id ): array {
		$post_type = get_post_type( $post_id );
		if ( ! $post_type || ! devorba_is_translatable_post_type( $post_type ) ) {
			return array();
		}
		$members = devorba_get_translations( $post_id, 'post_' . $post_type );
		return array_filter(
			$members,
			static function ( $id ) use ( $post_id ) {
				return $id !== $post_id;
			}
		);
	}

	/**
	 * Whether a post is the original of its group (its record has no source language).
	 */
	private static function is_original( int $post_id ): bool {
		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return false;
		}
		$row = Translations::row( 'post_' . $post_type, $post_id );
		return $row && null === $row['source_lang'];
	}

	/* ------------------------------------------------------------ Change recording ------------------------------------------------------------ */

	/**
	 * Whether writes to $post_id are user changes worth recording (not Sync's or Duplicator's own writes).
	 */
	private static function recording( $post_id ): bool {
		if ( self::$running || self::$deleting || Duplicator::running() ) {
			return false;
		}
		$post_type = get_post_type( (int) $post_id );
		return $post_type && 'revision' !== $post_type && devorba_is_translatable_post_type( $post_type );
	}

	/**
	 * @param int|int[] $meta_id
	 * @param int       $object_id
	 * @param string    $meta_key
	 */
	public static function record_meta( $meta_id, $object_id, $meta_key ): void {
		// A key in "ignore" mode is never propagated (counters owned by an integration, such as
		// WooCommerce stock, sales and rating figures, or the editor's lock): recording it would
		// only make the next save of the original refresh every translation for nothing.
		// _wp_page_template follows the template sync setting, not its field mode.
		if ( self::recording( $object_id ) && ( '_wp_page_template' === (string) $meta_key || 'ignore' !== self::field_mode( (string) $meta_key, (int) $object_id ) ) ) {
			self::touch( (int) $object_id );
			self::$dirty[ (int) $object_id ]['meta'][ (string) $meta_key ] = true;
		}
	}

	/**
	 * Sync the original $post_id to its translations as a save that changed every one of its
	 * custom fields would (repair tools such as the WooCommerce resync): the copied fields are
	 * written again and devorba/synced fires for each translation. Nothing for a translation.
	 */
	public static function resync( int $post_id ): void {
		if ( ! self::recording( $post_id ) ) {
			return;
		}
		$keys = array_keys( (array) get_post_meta( $post_id ) );
		self::touch( $post_id );
		// Without a custom field the save still reaches the translations (devorba/synced).
		self::$dirty[ $post_id ]['meta']['_devorba_resync'] = true;
		foreach ( $keys as $key ) {
			self::$dirty[ $post_id ]['meta'][ (string) $key ] = true;
		}
		self::on_save( $post_id );
	}

	/**
	 * Make room for a post's entry, keeping at most DIRTY_LIMIT posts in memory.
	 */
	private static function touch( int $post_id ): void {
		if ( ! isset( self::$dirty[ $post_id ] ) && count( self::$dirty ) >= self::DIRTY_LIMIT ) {
			// unset, not array_shift(): array_shift() renumbers the post-id keys.
			unset( self::$dirty[ array_key_first( self::$dirty ) ] );
		}
	}

	/**
	 * @param int    $object_id
	 * @param array  $terms
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 * @param bool   $append
	 * @param array  $old_tt_ids
	 */
	public static function record_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( ! self::recording( $object_id ) ) {
			return;
		}
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );
		self::mark_terms( (int) $object_id, (string) $taxonomy, array_diff( $new, $old ), 'add' );
		if ( ! $append ) {
			self::mark_terms( (int) $object_id, (string) $taxonomy, array_diff( $old, $new ), 'remove' );
		}
	}

	/**
	 * @param int    $object_id
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 */
	public static function record_removed_terms( $object_id, $tt_ids, $taxonomy ): void {
		if ( self::recording( $object_id ) ) {
			self::mark_terms( (int) $object_id, (string) $taxonomy, array_map( 'intval', (array) $tt_ids ), 'remove' );
		}
	}

	private static function mark_terms( int $post_id, string $taxonomy, array $tt_ids, string $op ): void {
		if ( ! $tt_ids ) {
			return;
		}
		/**
		 * Filters the terms whose assignment change on a post is recorded for sync: an integration
		 * drops the terms it keeps in step itself (WooCommerce's "outofstock" visibility follows
		 * the shared stock), so the change does not make the original refresh its translations.
		 *
		 * @param int[]  $tt_ids   Term taxonomy ids added or removed.
		 * @param int    $post_id
		 * @param string $taxonomy
		 */
		$tt_ids = (array) apply_filters( 'devorba/sync/record_terms', $tt_ids, $post_id, $taxonomy );
		if ( ! $tt_ids ) {
			return;
		}
		self::touch( $post_id );
		$other = 'add' === $op ? 'remove' : 'add';
		foreach ( $tt_ids as $tt ) {
			self::$dirty[ $post_id ]['terms'][ $taxonomy ][ $op ][ (int) $tt ] = true;
			unset( self::$dirty[ $post_id ]['terms'][ $taxonomy ][ $other ][ (int) $tt ] );
		}
	}

	/**
	 * Sticky changes are propagated immediately: classic edit, Quick Edit and Bulk Edit call
	 * stick_post()/unstick_post() after wp_update_post(), outside the save.
	 *
	 * @param int $post_id
	 */
	public static function on_sticky_change( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! self::recording( $post_id ) || empty( Settings::get()['sync']['sticky'] ) || 'post' !== get_post_type( $post_id ) || ! self::is_original( $post_id ) ) {
			return;
		}
		$sticky = is_sticky( $post_id );
		self::$running = true;
		try {
			foreach ( self::members( $post_id ) as $member_id ) {
				if ( is_sticky( $member_id ) !== $sticky ) {
					if ( $sticky ) {
						stick_post( $member_id );
					} else {
						unstick_post( $member_id );
					}
				}
			}
		} finally {
			self::$running = false;
		}
	}

	/* ------------------------------------------------------------ Propagation ------------------------------------------------------------ */

	/**
	 * @param int           $post_id
	 * @param \WP_Post      $post
	 * @param bool          $update
	 * @param \WP_Post|null $post_before Null when the post was just created.
	 */
	public static function on_save( $post_id, $post = null, $update = false, $post_before = null ): void {
		if ( self::$running || self::$deleting || Duplicator::running() ) {
			return;
		}
		$post_id = (int) $post_id;
		$changes = isset( self::$dirty[ $post_id ] ) ? self::$dirty[ $post_id ] : array();
		unset( self::$dirty[ $post_id ] );

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return;
		}
		if ( ! self::is_original( $post->ID ) ) {
			return;
		}
		$members = self::members( $post->ID );
		if ( ! $members ) {
			return;
		}
		$fields = self::changed_fields( $post, $post_before instanceof \WP_Post ? $post_before : null );
		if ( ! $fields && ! $changes ) {
			return;
		}
		self::$running = true;
		try {
			foreach ( $members as $lang => $member_id ) {
				$target = get_post( $member_id );
				if ( $target instanceof \WP_Post ) {
					self::sync_member( $post, $target, (string) $lang, $fields, $changes );
					/**
					 * Fires after the changes of a save of the original were applied to one of its
					 * translations (still inside Sync: writes made here are not recorded as changes).
					 *
					 * @param int    $target_id The translation.
					 * @param int    $source_id The original that was saved.
					 * @param string $lang      Language of the translation.
					 */
					do_action( 'devorba/synced', $target->ID, $post->ID, (string) $lang );
				}
			}
		} finally {
			self::$running = false;
		}
	}

	/**
	 * Synced post fields that changed in this save: parent, menu_order, date, comment_status.
	 *
	 * @return string[]
	 */
	private static function changed_fields( \WP_Post $post, ?\WP_Post $before ): array {
		if ( null === $before ) {
			return array();
		}
		$flags = Settings::get()['sync'];
		$out   = array();
		if ( ! empty( $flags['parent'] ) && (int) $before->post_parent !== (int) $post->post_parent ) {
			$out[] = 'parent';
		}
		if ( ! empty( $flags['menu_order'] ) && (int) $before->menu_order !== (int) $post->menu_order ) {
			$out[] = 'menu_order';
		}
		// A floating date (draft, pending, no GMT date) is "now" on every save, and the first
		// publish of a floating draft stamps "now": neither is a user change of the date.
		if ( ! empty( $flags['date'] )
			&& ( $before->post_date !== $post->post_date || $before->post_date_gmt !== $post->post_date_gmt )
			&& ! self::date_floats( $post )
			&& ! self::date_floats( $before ) ) {
			$out[] = 'date';
		}
		if ( ! empty( $flags['comment_status'] ) && ( $before->comment_status !== $post->comment_status || $before->ping_status !== $post->ping_status ) ) {
			$out[] = 'comment_status';
		}
		return $out;
	}

	/**
	 * With sync.date, a translation whose date still floats (a draft never dated) takes the
	 * original's date when it is first published, instead of WordPress stamping "now" (classic
	 * and REST saves alike). A date the user sets while publishing (edit_date) wins.
	 *
	 * @param array $data    Slashed post data about to be saved.
	 * @param array $postarr Raw arguments of wp_insert_post().
	 * @return array
	 */
	public static function first_publish_date( $data, $postarr ) {
		if ( self::$running || Duplicator::running() || ! is_array( $data ) || empty( $postarr['ID'] ) || ! empty( $postarr['edit_date'] )
			|| empty( Settings::get()['sync']['date'] ) || ! isset( $data['post_status'] ) || ! in_array( $data['post_status'], array( 'publish', 'future' ), true ) ) {
			return $data;
		}
		$before = get_post( (int) $postarr['ID'] );
		// Only a translation that was never dated (no GMT date): a draft whose date was saved by
		// hand keeps it, whether it is published or scheduled.
		if ( ! $before instanceof \WP_Post || '0000-00-00 00:00:00' !== $before->post_date_gmt || self::is_original( $before->ID ) ) {
			return $data;
		}
		$row = Translations::row( 'post_' . $before->post_type, $before->ID );
		if ( null === $row || null === $row['source_lang'] ) {
			return $data;
		}
		$original = self::original_of( $before );
		if ( null === $original || self::date_floats( $original ) ) {
			return $data;
		}
		$data['post_date']     = $original->post_date;
		$data['post_date_gmt'] = $original->post_date_gmt;
		$data['post_status']   = strtotime( $original->post_date_gmt . ' +0000' ) > time() ? 'future' : 'publish';
		return $data;
	}

	/**
	 * The original of the group of a translation (the member without a source language).
	 */
	private static function original_of( \WP_Post $post ): ?\WP_Post {
		foreach ( self::members( $post->ID ) as $member_id ) {
			if ( self::is_original( (int) $member_id ) ) {
				$original = get_post( (int) $member_id );
				return $original instanceof \WP_Post ? $original : null;
			}
		}
		return null;
	}

	private static function date_floats( \WP_Post $post ): bool {
		return '0000-00-00 00:00:00' === $post->post_date_gmt || in_array( $post->post_status, self::FLOATING_STATUSES, true );
	}

	/**
	 * @param string[] $fields  Changed post fields.
	 * @param array    $changes Recorded meta and term changes.
	 */
	private static function sync_member( \WP_Post $source, \WP_Post $target, string $lang, array $fields, array $changes ): void {
		$flags = Settings::get()['sync'];
		$data  = array();

		if ( in_array( 'parent', $fields, true ) ) {
			$parent = 0;
			if ( $source->post_parent ) {
				$parent = Duplicator::translated_post( (int) $source->post_parent, $lang );
			}
			// A parent without a translation in this language leaves the member's parent alone.
			if ( null !== $parent && (int) $target->post_parent !== $parent ) {
				$data['post_parent'] = $parent;
			}
		}
		if ( in_array( 'menu_order', $fields, true ) && (int) $target->menu_order !== (int) $source->menu_order ) {
			$data['menu_order'] = (int) $source->menu_order;
		}
		if ( in_array( 'date', $fields, true ) && ( $target->post_date !== $source->post_date || $target->post_date_gmt !== $source->post_date_gmt ) ) {
			$data['post_date']     = $source->post_date;
			$data['post_date_gmt'] = $source->post_date_gmt;
			$data['edit_date']     = true;
		}
		if ( in_array( 'comment_status', $fields, true ) && ( $target->comment_status !== $source->comment_status || $target->ping_status !== $source->ping_status ) ) {
			$data['comment_status'] = $source->comment_status;
			$data['ping_status']    = $source->ping_status;
		}
		if ( $data ) {
			$data['ID'] = $target->ID;
			wp_update_post( wp_slash( $data ) );
		}

		$meta = isset( $changes['meta'] ) ? array_keys( $changes['meta'] ) : array();
		foreach ( $meta as $key ) {
			$key = (string) $key;
			if ( '_wp_page_template' === $key ) {
				if ( ! empty( $flags['template'] ) ) {
					self::mirror_meta( $source->ID, $target->ID, $key, $lang, false );
				}
			} elseif ( 'copy' === self::field_mode( $key, (int) $source->ID ) ) {
				self::mirror_meta( $source->ID, $target->ID, $key, $lang, true );
			}
		}

		foreach ( isset( $changes['terms'] ) ? $changes['terms'] : array() as $taxonomy => $ops ) {
			$taxonomy = (string) $taxonomy;
			$enabled  = 'post_format' === $taxonomy ? ! empty( $flags['format'] ) : ! empty( $flags['taxonomies'] );
			if ( $enabled && is_object_in_taxonomy( $target->post_type, $taxonomy ) ) {
				self::apply_term_changes( $target->ID, $taxonomy, $lang, $ops );
			}
		}
	}

	/**
	 * Mode of a custom field for propagation. Integrations may narrow it through devorba/sync/field_mode
	 * (e.g. a "copy" subfield of a translated repeater is not synced); duplication is not affected.
	 */
	private static function field_mode( string $key, int $post_id ): string {
		$mode = FieldModes::mode( $key, $post_id );
		/**
		 * Filters the mode of a custom field when deciding whether a change on the original propagates.
		 *
		 * @param string $mode     Mode from FieldModes::mode().
		 * @param string $meta_key
		 * @param int    $post_id  The original being saved.
		 */
		$filtered = apply_filters( 'devorba/sync/field_mode', $mode, $key, $post_id );
		return is_string( $filtered ) && in_array( $filtered, Settings::FIELD_MODES, true ) ? $filtered : $mode;
	}

	/**
	 * Apply added and removed terms to a member. Terms of translatable taxonomies are mapped to
	 * their existing translation in $lang; terms without one are skipped (Sync never creates terms).
	 */
	private static function apply_term_changes( int $target_id, string $taxonomy, string $lang, array $ops ): void {
		$current = wp_get_object_terms( $target_id, $taxonomy, array( 'fields' => 'tt_ids' ) );
		if ( is_wp_error( $current ) ) {
			return;
		}
		$current = array_map( 'intval', $current );
		$wanted  = $current;
		foreach ( array( 'add', 'remove' ) as $op ) {
			foreach ( array_keys( isset( $ops[ $op ] ) ? $ops[ $op ] : array() ) as $tt ) {
				$mapped = self::map_tt( (int) $tt, $taxonomy, $lang );
				if ( null === $mapped ) {
					continue;
				}
				if ( 'add' === $op ) {
					$wanted[] = $mapped;
				} else {
					$wanted = array_diff( $wanted, array( $mapped ) );
				}
			}
		}
		$wanted = array_values( array_unique( $wanted ) );
		sort( $wanted );
		sort( $current );
		if ( $wanted === $current ) {
			return;
		}
		$term_ids = array();
		foreach ( $wanted as $tt ) {
			$term = Duplicator::term_by_tt( $tt );
			if ( $term ) {
				$term_ids[] = (int) $term->term_id;
			}
		}
		wp_set_object_terms( $target_id, $term_ids, $taxonomy );
	}

	private static function map_tt( int $tt, string $taxonomy, string $lang ): ?int {
		if ( ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return $tt;
		}
		return Translations::translation( 'tax_' . $taxonomy, $tt, $lang );
	}

	/**
	 * Make the values of $key on the target equal to those on the source.
	 */
	private static function mirror_meta( int $source_id, int $target_id, string $key, string $lang, bool $filter ): void {
		$values = Duplicator::source_meta( $source_id, $key );
		if ( $filter ) {
			foreach ( $values as $i => $value ) {
				$values[ $i ] = Duplicator::filter_meta_value( $value, $key, $source_id, $target_id, $lang );
			}
		}
		if ( array_values( $values ) === (array) get_post_meta( $target_id, $key, false ) ) {
			return;
		}
		delete_post_meta( $target_id, $key );
		foreach ( $values as $value ) {
			add_post_meta( $target_id, $key, wp_slash( $value ) );
		}
	}

	private static function delete_sync_on(): bool {
		return ! self::$deleting && ! empty( Settings::get()['sync']['delete'] );
	}

	/**
	 * Run $callback on every other member of the group of $post_id, with the delete guard on.
	 */
	private static function propagate( int $post_id, callable $callback ): void {
		if ( ! self::delete_sync_on() ) {
			return;
		}
		$members = self::members( $post_id );
		if ( ! $members ) {
			return;
		}
		self::$deleting = true;
		try {
			foreach ( $members as $member_id ) {
				$callback( (int) $member_id );
			}
		} finally {
			self::$deleting = false;
		}
	}

	/**
	 * @param int $post_id
	 */
	public static function on_trashed( $post_id ): void {
		self::propagate(
			(int) $post_id,
			static function ( int $id ): void {
				if ( 'trash' !== get_post_status( $id ) ) {
					wp_trash_post( $id );
				}
			}
		);
	}

	/**
	 * @param int $post_id
	 */
	public static function on_untrashed( $post_id ): void {
		self::propagate(
			(int) $post_id,
			static function ( int $id ): void {
				if ( 'trash' !== get_post_status( $id ) ) {
					return;
				}
				// Each member goes back to its own status from before the trash (a published
				// translation must not come back as a draft).
				$added = ! has_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status' );
				if ( $added ) {
					add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
				}
				try {
					wp_untrash_post( $id );
				} finally {
					if ( $added ) {
						remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
					}
				}
			}
		);
	}

	/**
	 * Permanent deletion; runs while the group record of the deleted post still exists.
	 *
	 * @param int $post_id
	 */
	public static function on_delete( $post_id ): void {
		self::propagate(
			(int) $post_id,
			static function ( int $id ): void {
				wp_delete_post( $id, true );
			}
		);
	}
}
