<?php
/**
 * Creates translations by duplicating posts and terms, and keeps per-language media copies.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Duplicator {

	/**
	 * Attachment meta keys shared by every language copy of an attachment (same physical file).
	 */
	const SHARED_MEDIA_META = array( '_wp_attached_file', '_wp_attachment_metadata' );

	/**
	 * Nesting depth of running duplications (a duplicate may duplicate its thumbnail).
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * True while shared attachment meta is being propagated to the other copies.
	 *
	 * @var bool
	 */
	private static $propagating = false;

	/**
	 * Copies sharing the file of an attachment, captured before its shared meta changes: id => [ key => ids ].
	 *
	 * @var array
	 */
	private static $sharing = array();

	/**
	 * Files of attachments being deleted, captured before their meta is removed: id => [ file, abs, haystack ].
	 *
	 * @var array
	 */
	private static $pending_delete = array();

	/**
	 * Files that must survive the current wp_delete_attachment_files() call: id => [ dir, haystack ].
	 *
	 * @var array
	 */
	private static $protected = array();

	public static function init(): void {
		// After Lifecycle (priority 10) has tagged the new attachment.
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ), 20 );
		add_action( 'update_post_meta', array( __CLASS__, 'before_media_meta_update' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_media_meta_change' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_media_meta_change' ), 10, 4 );
		add_action( 'delete_attachment', array( __CLASS__, 'capture_deleted_file' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'protect_shared_file' ), PHP_INT_MAX, 1 );
		add_action( 'clean_post_cache', array( __CLASS__, 'release_protection' ), 10, 1 );
		add_filter( 'wp_delete_file', array( __CLASS__, 'filter_delete_file' ) );
	}

	/**
	 * Whether a duplication is in progress (Sync and media copies stand aside meanwhile).
	 */
	public static function running(): bool {
		return self::$depth > 0;
	}

	/**
	 * Duplicate a post into $lang as a draft (attachments keep the inherit status) in the source's group.
	 *
	 * @return int|\WP_Error New post id.
	 */
	public static function duplicate( int $post_id, string $lang ) {
		$lang = strtolower( $lang );
		if ( ! self::is_active_language( $lang ) ) {
			return new \WP_Error( 'devorba_bad_lang', __( 'The language is not active.', 'devorba' ) );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type || ! devorba_is_translatable_post_type( $post->post_type ) ) {
			return new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
		}
		$type = 'post_' . $post->post_type;
		$row  = self::ensure_row( $type, $post->ID );
		if ( null === $row ) {
			return new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
		}
		if ( null !== Translations::translation( $type, $post->ID, $lang ) ) {
			return new \WP_Error( 'devorba_exists', __( 'A translation in this language already exists.', 'devorba' ) );
		}

		self::$depth++;
		Context::switch_to( $lang );
		try {
			$new_id = self::create_post( $post, $lang, $row );
			if ( ! is_wp_error( $new_id ) ) {
				/**
				 * Fires after a post was duplicated into $lang (meta, terms and thumbnail in place).
				 *
				 * @param int    $new_id
				 * @param int    $source_id
				 * @param string $lang
				 */
				do_action( 'devorba/duplicated', $new_id, $post->ID, $lang );
			}
		} finally {
			Context::switch_to( null );
			self::$depth--;
		}
		return $new_id;
	}

	/**
	 * @return int|\WP_Error
	 */
	private static function create_post( \WP_Post $post, string $lang, array $row ) {
		$is_attachment = 'attachment' === $post->post_type;
		$parent        = 0;
		if ( $post->post_parent ) {
			$mapped = self::translated_post( (int) $post->post_parent, $lang );
			// An attachment keeps its "uploaded to" post when that post has no translation yet.
			$parent = null !== $mapped ? $mapped : ( $is_attachment ? (int) $post->post_parent : 0 );
		}
		$postarr = array(
			'post_type'             => $post->post_type,
			'post_status'           => $is_attachment ? 'inherit' : 'draft',
			'post_title'            => $post->post_title,
			'post_content'          => self::map_blocks( $post->post_content, $lang ),
			'post_content_filtered' => $post->post_content_filtered,
			'post_excerpt'          => $post->post_excerpt,
			'post_author'           => (int) $post->post_author,
			'post_password'         => $post->post_password,
			'comment_status'        => $post->comment_status,
			'ping_status'           => $post->ping_status,
			'menu_order'            => (int) $post->menu_order,
			'post_mime_type'        => $post->post_mime_type,
			'post_parent'           => $parent,
		);
		if ( $is_attachment ) {
			$postarr['guid'] = $post->guid;
		} else {
			// Translations share the source slug; Slugs keeps it unique per language only.
			$postarr['post_name'] = $post->post_name;
			// With date sync the translation is dated like the original (a fixed date survives
			// the first publish of the draft; a floating original leaves the copy floating too).
			if ( ! empty( Settings::get()['sync']['date'] ) && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
				$postarr['post_date']     = $post->post_date;
				$postarr['post_date_gmt'] = $post->post_date_gmt;
			}
		}
		$new_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$new_id = (int) $new_id;
		$type   = 'post_' . $post->post_type;
		if ( ! Translations::set( $type, $new_id, $lang, (int) $row['group_id'], $row['lang'] ) ) {
			wp_delete_post( $new_id, true );
			return new \WP_Error( 'devorba_exists', __( 'A translation in this language already exists.', 'devorba' ) );
		}

		self::copy_meta( $post, $new_id, $lang );
		if ( ! $is_attachment ) {
			// The original's slug, until the translation gets its own (Slugs::translation_slug()).
			delete_post_meta( $new_id, Slugs::AUTO_SLUG_META );
			add_post_meta( $new_id, Slugs::AUTO_SLUG_META, (string) get_post_field( 'post_name', $new_id, 'raw' ) );
		}
		self::copy_thumbnail( $post->ID, $new_id, $lang );
		self::copy_terms( $post, $new_id, $lang );
		if ( 'post' === $post->post_type && is_sticky( $post->ID ) ) {
			stick_post( $new_id );
		}
		clean_post_cache( $new_id );
		return $new_id;
	}

	private static function copy_meta( \WP_Post $post, int $new_id, string $lang ): void {
		$is_attachment = 'attachment' === $post->post_type;
		foreach ( array_keys( (array) get_post_meta( $post->ID ) ) as $key ) {
			$key = (string) $key;
			if ( '_thumbnail_id' === $key ) {
				continue;
			}
			$shared = $is_attachment && in_array( $key, self::SHARED_MEDIA_META, true );
			if ( ! $shared && 'ignore' === FieldModes::mode( $key, $post->ID ) ) {
				continue;
			}
			foreach ( self::source_meta( $post->ID, $key ) as $value ) {
				if ( ! $shared ) {
					$value = self::filter_meta_value( $value, $key, $post->ID, $new_id, $lang );
				}
				add_post_meta( $new_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Values of $key on $post_id to copy. The page template is read as stored: themes and plugins
	 * filter it for display (WooCommerce gives the Shop page of a block theme its archive-product
	 * template), and a translation saved with such a value fails WordPress's page template check.
	 *
	 * @return array
	 */
	public static function source_meta( int $post_id, string $key ): array {
		if ( '_wp_page_template' !== $key ) {
			return (array) get_post_meta( $post_id, $key, false );
		}
		$cache = update_meta_cache( 'post', array( $post_id ) );
		return isset( $cache[ $post_id ][ $key ] ) ? array_map( 'maybe_unserialize', (array) $cache[ $post_id ][ $key ] ) : array();
	}

	/**
	 * Apply the devorba/duplicate/meta_value filter.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_meta_value( $value, string $key, int $source_id, int $target_id, string $lang ) {
		/**
		 * Filters a custom field value copied from $source_id to $target_id (duplication and copy-field sync).
		 *
		 * @param mixed  $value
		 * @param string $meta_key
		 * @param int    $source_id
		 * @param int    $target_id
		 * @param string $lang
		 */
		return apply_filters( 'devorba/duplicate/meta_value', $value, $key, $source_id, $target_id, $lang );
	}

	/**
	 * The featured image points at the attachment's copy in $lang (created when media duplication is on).
	 */
	private static function copy_thumbnail( int $source_id, int $new_id, string $lang ): void {
		$thumb = (int) get_post_meta( $source_id, '_thumbnail_id', true );
		if ( $thumb <= 0 ) {
			return;
		}
		$mapped = self::translated_post( $thumb, $lang );
		if ( null === $mapped && ! empty( Settings::get()['media_duplicate'] ) ) {
			$copy = self::duplicate( $thumb, $lang );
			if ( is_int( $copy ) ) {
				$mapped = $copy;
			}
		}
		update_post_meta( $new_id, '_thumbnail_id', null !== $mapped ? $mapped : $thumb );
	}

	/**
	 * Translatable taxonomies get the terms' translations (created when missing); others are copied.
	 */
	private static function copy_terms( \WP_Post $post, int $new_id, string $lang ): void {
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = wp_get_object_terms( $post->ID, $taxonomy );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			wp_set_object_terms( $new_id, self::terms_for_language( $terms, $taxonomy, $lang ), $taxonomy );
		}
	}

	/**
	 * Term ids to assign in $lang for $terms of $taxonomy.
	 *
	 * @param \WP_Term[] $terms
	 * @return int[]
	 */
	private static function terms_for_language( array $terms, string $taxonomy, string $lang ): array {
		$translatable = devorba_is_translatable_taxonomy( $taxonomy );
		$ids          = array();
		foreach ( $terms as $term ) {
			if ( ! $translatable ) {
				$ids[] = (int) $term->term_id;
				continue;
			}
			$term_id = self::translated_term_id( (int) $term->term_taxonomy_id, $taxonomy, $lang );
			if ( null !== $term_id ) {
				$ids[] = $term_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * term_id of the translation of a term in $lang, duplicating the term when it has none.
	 */
	private static function translated_term_id( int $tt_id, string $taxonomy, string $lang ): ?int {
		$tt = Translations::translation( 'tax_' . $taxonomy, $tt_id, $lang );
		if ( null === $tt ) {
			$created = self::duplicate_term( $tt_id, $lang );
			if ( ! is_int( $created ) ) {
				return null;
			}
			$tt = $created;
		}
		$term = self::term_by_tt( $tt );
		return $term ? (int) $term->term_id : null;
	}

	/**
	 * Duplicate a term into $lang: same name, slug {slug}-{lang} (automatic: it follows the translated
	 * name, see Slugs), parent mapped (duplicated when missing).
	 *
	 * @return int|\WP_Error term_taxonomy_id of the new term.
	 */
	public static function duplicate_term( int $tt_id, string $lang ) {
		$lang = strtolower( $lang );
		if ( ! self::is_active_language( $lang ) ) {
			return new \WP_Error( 'devorba_bad_lang', __( 'The language is not active.', 'devorba' ) );
		}
		$term = self::term_by_tt( $tt_id );
		if ( ! $term || ! devorba_is_translatable_taxonomy( $term->taxonomy ) ) {
			return new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
		}
		$type = 'tax_' . $term->taxonomy;
		$row  = self::ensure_row( $type, $tt_id );
		if ( null === $row ) {
			return new \WP_Error( 'devorba_not_translatable', __( 'This content cannot be translated.', 'devorba' ) );
		}
		if ( null !== Translations::translation( $type, $tt_id, $lang ) ) {
			return new \WP_Error( 'devorba_exists', __( 'A translation in this language already exists.', 'devorba' ) );
		}

		$parent = 0;
		if ( $term->parent ) {
			$parent_term = get_term( (int) $term->parent, $term->taxonomy );
			if ( $parent_term instanceof \WP_Term ) {
				$mapped = self::translated_term_id( (int) $parent_term->term_taxonomy_id, $term->taxonomy, $lang );
				$parent = null !== $mapped ? $mapped : 0;
			}
		}

		self::$depth++;
		// The current language scopes the name lookup of wp_insert_term() and tags the new term.
		Context::switch_to( $lang );
		try {
			$created = wp_insert_term(
				wp_slash( $term->name ),
				$term->taxonomy,
				array(
					'slug'        => $term->slug . '-' . $lang,
					'description' => wp_slash( $term->description ),
					'parent'      => $parent,
				)
			);
		} finally {
			Context::switch_to( null );
			self::$depth--;
		}
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$new_tt = (int) $created['term_taxonomy_id'];
		if ( ! Translations::set( $type, $new_tt, $lang, (int) $row['group_id'], $row['lang'] ) ) {
			wp_delete_term( (int) $created['term_id'], $term->taxonomy );
			return new \WP_Error( 'devorba_exists', __( 'A translation in this language already exists.', 'devorba' ) );
		}
		foreach ( array_keys( (array) get_term_meta( $term->term_id ) ) as $key ) {
			$key = (string) $key;
			if ( 'ignore' === FieldModes::mode( $key, 0 ) ) {
				continue;
			}
			foreach ( (array) get_term_meta( $term->term_id, $key, false ) as $value ) {
				add_term_meta( (int) $created['term_id'], $key, wp_slash( $value ) );
			}
		}
		// The suffixed slug is automatic: it follows the translated name (Slugs::translation_term_slug()).
		$new_term = get_term( (int) $created['term_id'], $term->taxonomy );
		delete_term_meta( (int) $created['term_id'], Slugs::AUTO_SLUG_META );
		if ( $new_term instanceof \WP_Term ) {
			add_term_meta( (int) $created['term_id'], Slugs::AUTO_SLUG_META, $new_term->slug );
		}
		return $new_tt;
	}

	/**
	 * Point block references at their translations in $lang: core/navigation and core/block "ref",
	 * core/image "id" and its wp-image-{id} class. Content is returned untouched when nothing maps.
	 */
	public static function map_blocks( string $content, string $lang ): string {
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}
		$changed = false;
		$blocks  = self::map_block_list( parse_blocks( $content ), $lang, $changed );
		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	private static function map_block_list( array $blocks, string $lang, bool &$changed ): array {
		foreach ( $blocks as $i => $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : null;
			if ( ( 'core/navigation' === $name || 'core/block' === $name ) && isset( $block['attrs']['ref'] ) && is_numeric( $block['attrs']['ref'] ) ) {
				$new = self::translated_post( (int) $block['attrs']['ref'], $lang );
				if ( null !== $new && $new !== (int) $block['attrs']['ref'] ) {
					$blocks[ $i ]['attrs']['ref'] = $new;
					$changed                      = true;
				}
			}
			if ( 'core/image' === $name && isset( $block['attrs']['id'] ) && is_numeric( $block['attrs']['id'] ) ) {
				$old = (int) $block['attrs']['id'];
				$new = self::translated_post( $old, $lang );
				if ( null !== $new && $new !== $old ) {
					$blocks[ $i ]['attrs']['id'] = $new;
					$pattern                     = '/\bwp-image-' . $old . '\b/';
					$replace                     = 'wp-image-' . $new;
					$blocks[ $i ]['innerHTML']   = preg_replace( $pattern, $replace, (string) $block['innerHTML'] );
					foreach ( $block['innerContent'] as $k => $chunk ) {
						if ( is_string( $chunk ) ) {
							$blocks[ $i ]['innerContent'][ $k ] = preg_replace( $pattern, $replace, $chunk );
						}
					}
					$changed = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = self::map_block_list( $block['innerBlocks'], $lang, $changed );
			}
		}
		return $blocks;
	}

	/**
	 * Id of the translation of a post in $lang, or null.
	 */
	public static function translated_post( int $post_id, string $lang ): ?int {
		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return null;
		}
		return Translations::translation( 'post_' . $post_type, $post_id, $lang );
	}

	/**
	 * Term by term_taxonomy_id, whatever its language (get_term_by() is language-filtered).
	 */
	public static function term_by_tt( int $tt_id ): ?\WP_Term {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) );
		if ( ! $row ) {
			return null;
		}
		$term = get_term( (int) $row->term_id, (string) $row->taxonomy );
		return $term instanceof \WP_Term ? $term : null;
	}

	private static function is_active_language( string $lang ): bool {
		return in_array( $lang, Settings::get()['languages'], true );
	}

	/**
	 * Language record of an element; an untagged element is tagged with the default language.
	 */
	private static function ensure_row( string $type, int $id ): ?array {
		$row = Translations::row( $type, $id );
		if ( null === $row && Translations::set( $type, $id, devorba_default_language() ) ) {
			$row = Translations::row( $type, $id );
		}
		return $row;
	}

	/* ---------------------------------------------------------------- Media ---------------------------------------------------------------- */

	/**
	 * A new upload gets a copy (same file, new post row) in every other active language.
	 *
	 * @param int $post_id
	 */
	public static function on_add_attachment( $post_id ): void {
		if ( self::running() || empty( Settings::get()['media_duplicate'] ) ) {
			return;
		}
		$row = Translations::row( 'post_attachment', (int) $post_id );
		if ( null === $row ) {
			return;
		}
		foreach ( Settings::get()['languages'] as $lang ) {
			if ( $lang !== $row['lang'] && null === Translations::translation( 'post_attachment', (int) $post_id, $lang ) ) {
				self::duplicate( (int) $post_id, $lang );
			}
		}
	}

	/**
	 * Other copies of an attachment that share its file (same _wp_attached_file).
	 *
	 * @return int[]
	 */
	private static function file_siblings( int $attachment_id ): array {
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return array();
		}
		$out = array();
		foreach ( devorba_get_translations( $attachment_id, 'post_attachment' ) as $id ) {
			if ( $id !== $attachment_id && get_post_meta( $id, '_wp_attached_file', true ) === $file ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	private static function is_media_meta( $object_id, $meta_key ): bool {
		return ! self::$propagating && ! self::running() && in_array( $meta_key, self::SHARED_MEDIA_META, true ) && 'attachment' === get_post_type( (int) $object_id );
	}

	/**
	 * Before shared media meta changes, remember which copies share the (old) file.
	 *
	 * @param int    $meta_id
	 * @param int    $object_id
	 * @param string $meta_key
	 */
	public static function before_media_meta_update( $meta_id, $object_id, $meta_key ): void {
		if ( self::is_media_meta( $object_id, $meta_key ) ) {
			self::$sharing[ (int) $object_id ][ $meta_key ] = self::file_siblings( (int) $object_id );
		}
	}

	/**
	 * Shared media meta written on one copy (e.g. metadata generated after upload, an edited image)
	 * is written on the copies that share its file.
	 *
	 * @param int    $meta_id
	 * @param int    $object_id
	 * @param string $meta_key
	 * @param mixed  $meta_value
	 */
	public static function on_media_meta_change( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( ! self::is_media_meta( $object_id, $meta_key ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( isset( self::$sharing[ $object_id ][ $meta_key ] ) ) {
			$siblings = self::$sharing[ $object_id ][ $meta_key ];
			unset( self::$sharing[ $object_id ][ $meta_key ] );
		} else {
			$siblings = self::file_siblings( $object_id );
		}
		self::$propagating = true;
		try {
			foreach ( $siblings as $id ) {
				update_post_meta( $id, $meta_key, wp_slash( $meta_value ) );
			}
		} finally {
			self::$propagating = false;
		}
	}

	/**
	 * Remember the files of an attachment about to be deleted (its meta is removed before the files).
	 *
	 * @param int $post_id
	 */
	public static function capture_deleted_file( $post_id ): void {
		$post_id = (int) $post_id;
		$file    = (string) get_post_meta( $post_id, '_wp_attached_file', true );
		$abs     = get_attached_file( $post_id );
		if ( '' === $file || ! $abs ) {
			return;
		}
		self::$pending_delete[ $post_id ] = array(
			'file'     => $file,
			'dir'      => wp_normalize_path( dirname( $abs ) ),
			'haystack' => wp_basename( $abs ) . serialize( get_post_meta( $post_id, '_wp_attachment_metadata', true ) ) . serialize( get_post_meta( $post_id, '_wp_attachment_backup_sizes', true ) ),
		);
	}

	/**
	 * Right before WordPress deletes the files of a deleted attachment: keep them while another
	 * attachment still references the same file.
	 *
	 * @param int $post_id
	 */
	public static function protect_shared_file( $post_id ): void {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( ! isset( self::$pending_delete[ $post_id ] ) ) {
			return;
		}
		$info = self::$pending_delete[ $post_id ];
		unset( self::$pending_delete[ $post_id ] );
		$other = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
				$info['file'],
				$post_id
			)
		);
		if ( $other ) {
			self::$protected[ $post_id ] = $info;
		}
	}

	/**
	 * wp_delete_attachment() cleans the post cache right after deleting the files.
	 *
	 * @param int $post_id
	 */
	public static function release_protection( $post_id ): void {
		unset( self::$protected[ (int) $post_id ] );
	}

	/**
	 * @param string $file
	 * @return string Empty to skip the deletion.
	 */
	public static function filter_delete_file( $file ) {
		if ( ! self::$protected || ! is_string( $file ) || '' === $file ) {
			return $file;
		}
		$dir  = wp_normalize_path( dirname( $file ) );
		$name = wp_basename( $file );
		foreach ( self::$protected as $info ) {
			if ( $dir === $info['dir'] && false !== strpos( $info['haystack'], $name ) ) {
				return '';
			}
		}
		return $file;
	}
}
