<?php
/**
 * Per-language post slugs: uniqueness and resolution.
 *
 * Translations may share the slug of their original (/despre/ and /en/despre/).
 *
 * Slug of a translation: a duplicate starts with the original's slug (AUTO_SLUG_META records it
 * as automatic). While that slug is automatic (the post's slug still equals the recorded one and
 * the save does not send another), a save whose title differs from the original's gives it a
 * slug made from its own title (sanitize_title(), unique among the posts of its language) as long
 * as the translation is not published, and when it is first published. A published translation
 * keeps its slug, also when it is set back to draft later (PUBLISHED_META). A translation made before 0.5.1 (no record) that still carries the original's
 * slug and is not published gets one the same way. A slug set by hand is never replaced, and
 * saves made by Sync or the Duplicator never rename.
 *
 * Slug of a translated term: a duplicate gets {slug}-{lang}, recorded as automatic in the term
 * meta AUTO_SLUG_META. Once, while it is automatic and the term is not public yet (count 0: no
 * published content uses it), the first update that renames the term (to a name other than the
 * original's) without sending another slug gives it a slug made from the new name, unique in its
 * taxonomy whatever the language (devorba/term_slug_changed fires); the marker is then removed, so
 * a later rename keeps the slug. A term used by published content and a slug set by hand are
 * never renamed, so existing addresses never break.
 *
 * Uniqueness (wp_unique_post_slug): when core had to change a slug, the change is
 * recomputed among the posts of the same language only (same post type and, for
 * hierarchical types, same parent, exactly as core). Reserved slugs (feeds, embed,
 * numeric slugs, the core "bad slug" filters) and attachments keep core's result.
 *
 * Resolution: queries by `name` (posts, non-hierarchical CPTs) are language-filtered
 * in Query::filter_posts_clauses(). Queries by path (`pagename`, hierarchical CPT query
 * vars) are resolved here at the end of WP_Query::parse_query(): core's get_page_by_path()
 * is language-blind and has no pre-filter in WP 6.0, but WP_Query::get_posts() uses
 * $queried_object_id when parse_query() set it, so correcting it there is enough.
 * The extra lookup (one query) only runs when core's candidate is in another language.
 * Nothing in the request language means no match (404): there is no fallback to
 * another language. Old-slug redirects (_wp_old_slug) only target the request language.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Slugs {

	/**
	 * Post meta of a translation: the slug DeVorbaWP gave it (the original's at duplication, then
	 * the one made from its title), written once the save went through. A different post slug was set by hand.
	 */
	const AUTO_SLUG_META = '_devorba_auto_slug';

	/**
	 * Statuses of a published post (its address is public).
	 */
	const PUBLIC_STATUSES = array( 'publish', 'future', 'private' );

	/**
	 * Post meta of a translation that was published once: its address may be linked already, so
	 * its slug is never changed automatically again, even back in draft.
	 */
	const PUBLISHED_META = '_devorba_published';

	/**
	 * Slugs given by translation_slug() in a save not finished yet: post id => slug.
	 *
	 * @var array
	 */
	private static $pending_auto = array();

	/**
	 * Slugs given by translation_term_slug() in a term update not finished yet: term id => old slug.
	 *
	 * @var array
	 */
	private static $pending_terms = array();

	public static function init(): void {
		add_filter( 'wp_unique_post_slug', array( __CLASS__, 'filter_unique_post_slug' ), 10, 6 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'translation_slug' ), 20, 2 );
		add_action( 'wp_insert_post', array( __CLASS__, 'record_auto_slug' ), 5, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'record_published' ), 10, 3 );
		add_action( 'parse_query', array( __CLASS__, 'on_parse_query' ), 20 );
		add_filter( 'old_slug_redirect_post_id', array( __CLASS__, 'filter_old_slug_redirect_post_id' ) );
		add_filter( 'wp_update_term_data', array( __CLASS__, 'translation_term_slug' ), 10, 4 );
		// Before other edited_term listeners (WooCommerce updates the variations there).
		add_action( 'edited_term', array( __CLASS__, 'record_term_slug' ), 5, 3 );
	}

	/*
	 * ------------------------------------------------------------------
	 * Slug of a translated term: follows its name while automatic.
	 * ------------------------------------------------------------------
	 */

	/**
	 * wp_update_term_data: a translated term whose slug is still the automatic one (AUTO_SLUG_META,
	 * set by the Duplicator: {slug}-{lang}), not used by published content (count 0), and whose
	 * update does not send another slug gets, once, a slug made from its new name when that name
	 * differs from the original's: unique in its taxonomy, whatever the language. A slug set by hand
	 * is never replaced; the original never changes.
	 *
	 * @param array  $data     name, slug, term_group (unslashed).
	 * @param int    $term_id
	 * @param string $taxonomy
	 * @param array  $args     Arguments of wp_update_term(), merged with the stored term.
	 * @return array
	 */
	public static function translation_term_slug( $data, $term_id, $taxonomy = '', $args = array() ) {
		if ( ! is_array( $data ) || ! isset( $data['name'], $data['slug'] ) || Duplicator::running() ) {
			return $data;
		}
		$taxonomy = (string) $taxonomy;
		$term_id  = (int) $term_id;
		if ( ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return $data;
		}
		$auto = (string) get_term_meta( $term_id, self::AUTO_SLUG_META, true );
		// The stored term: the terms table is written after this filter.
		$term = get_term( $term_id, $taxonomy );
		if ( '' === $auto || ! $term instanceof \WP_Term || $term->slug !== $auto || (string) $data['slug'] !== $term->slug ) {
			return $data; // Not automatic, changed by hand since, or another slug sent now.
		}
		if ( (int) $term->count > 0 ) {
			return $data; // Public already (published content uses it): its address may be linked.
		}
		$row = Translations::row( 'tax_' . $taxonomy, (int) $term->term_taxonomy_id );
		if ( null === $row || null === $row['source_lang'] ) {
			return $data;
		}
		$name     = (string) $data['name'];
		$original = self::original_term( (int) $row['group_id'], $taxonomy );
		if ( '' === trim( $name ) || ( null !== $original && $original->name === $name ) ) {
			return $data;
		}
		$slug = LatinSlugs::from_title( $name, (string) $row['lang'] );
		if ( '' === $slug || $slug === $term->slug ) {
			return $data;
		}
		$slug = self::unique_term_slug( $slug, $term_id, $taxonomy );
		if ( $slug === $term->slug ) {
			return $data;
		}
		$data['slug']                     = $slug;
		self::$pending_terms[ $term_id ] = $term->slug;
		return $data;
	}

	/**
	 * edited_term: the automatic slug was given once (translation_term_slug()); drop the marker.
	 *
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 */
	public static function record_term_slug( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		$term_id = (int) $term_id;
		if ( ! isset( self::$pending_terms[ $term_id ] ) ) {
			return;
		}
		$old = self::$pending_terms[ $term_id ];
		unset( self::$pending_terms[ $term_id ] );
		$term = get_term( $term_id, (string) $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		// One-shot: the slug now matches the translated name and is never changed automatically again.
		delete_term_meta( $term_id, self::AUTO_SLUG_META );
		/**
		 * Fires after the automatic slug of a translated term followed its new name.
		 *
		 * @param int    $term_id
		 * @param string $taxonomy
		 * @param string $old_slug
		 * @param string $new_slug
		 */
		do_action( 'devorba/term_slug_changed', $term_id, (string) $taxonomy, $old, $term->slug );
	}

	/**
	 * The original of a term group (the member without a source language).
	 */
	private static function original_term( int $group_id, string $taxonomy ): ?\WP_Term {
		foreach ( Translations::group( $group_id ) as $member ) {
			if ( 'tax_' . $taxonomy === $member['type'] && null === $member['source'] ) {
				return Duplicator::term_by_tt( (int) $member['id'] );
			}
		}
		return null;
	}

	/**
	 * $slug, or $slug-2, -3... when another term of the taxonomy (any language) has it.
	 */
	public static function unique_term_slug( string $slug, int $term_id, string $taxonomy ): string {
		global $wpdb;
		$candidate = $slug;
		$suffix    = 2;
		while ( $wpdb->get_var(
			$wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} AS t INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug = %s AND t.term_id <> %d LIMIT 1",
				$taxonomy,
				$candidate,
				$term_id
			)
		) ) {
			$candidate = self::truncate( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}
		return $candidate;
	}

	/*
	 * ------------------------------------------------------------------
	 * Old slugs (_wp_old_slug): the redirect target must be in the request language.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Core's lookup (wp_old_slug_redirect) takes the first post of any language with the old
	 * slug. A target in another language is replaced by the post of the request language
	 * (untagged = default) that had the slug, or dropped (the request stays a 404).
	 *
	 * @param int $id
	 * @return int
	 */
	public static function filter_old_slug_redirect_post_id( $id ) {
		global $wpdb;
		$id   = (int) $id;
		$lang = Query::target_language( null );
		if ( $id <= 0 || null === $lang ) {
			return $id;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || self::in_language( $post, $lang ) ) {
			return $id;
		}
		$name = get_query_var( 'name' );
		if ( ! is_string( $name ) || '' === $name ) {
			return 0;
		}
		$alias = Query::ALIAS;
		$sql   = $wpdb->prepare(
			'SELECT ' . $wpdb->posts . '.ID FROM ' . $wpdb->postmeta . ' INNER JOIN ' . $wpdb->posts . ' ON ' . $wpdb->posts . '.ID = ' . $wpdb->postmeta . '.post_id' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			. ' LEFT JOIN ' . Installer::table() . ' AS ' . $alias . ' ON ' . $alias . '.element_type = %s AND ' . $alias . '.element_id = ' . $wpdb->posts . '.ID'
			. ' WHERE ' . $wpdb->posts . '.post_type = %s AND ' . $wpdb->postmeta . ".meta_key = '_wp_old_slug' AND " . $wpdb->postmeta . '.meta_value = %s'
			. ' AND (' . Query::lang_condition( $lang ) . ')',
			'post_' . $post->post_type,
			$post->post_type,
			$name
		);
		foreach ( array( 'year' => 'YEAR', 'monthnum' => 'MONTH', 'day' => 'DAYOFMONTH' ) as $var => $fn ) {
			if ( get_query_var( $var ) ) {
				$sql .= $wpdb->prepare( ' AND ' . $fn . '(' . $wpdb->posts . '.post_date) = %d', get_query_var( $var ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		return (int) $wpdb->get_var( $sql . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/*
	 * ------------------------------------------------------------------
	 * Uniqueness.
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string $slug          Slug chosen by core.
	 * @param int    $post_id
	 * @param string $post_status
	 * @param string $post_type
	 * @param int    $post_parent
	 * @param string $original_slug Slug requested before core's uniqueness pass.
	 * @return string
	 */
	public static function filter_unique_post_slug( $slug, $post_id = 0, $post_status = '', $post_type = '', $post_parent = 0, $original_slug = '' ) {
		if ( ! is_string( $slug ) || ! is_string( $original_slug ) || '' === $original_slug || $slug === $original_slug ) {
			return $slug;
		}
		$post_type = (string) $post_type;
		if ( 'attachment' === $post_type || 'nav_menu_item' === $post_type || ! devorba_is_translatable_post_type( $post_type ) ) {
			return $slug;
		}
		$hierarchical = is_post_type_hierarchical( $post_type );
		if ( self::is_reserved( $original_slug, $post_type, (int) $post_parent, $hierarchical ) ) {
			return $slug;
		}
		$lang = self::post_language( (int) $post_id, $post_type );

		$candidate = $original_slug;
		$suffix    = 2;
		while ( self::slug_taken( $candidate, (int) $post_id, $post_type, (int) $post_parent, $hierarchical, $lang ) ) {
			$candidate = self::truncate( $original_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}
		return $candidate;
	}

	/**
	 * wp_insert_post_data: the slug of a translation follows its translated title (see the class
	 * comment). Classic and REST saves alike.
	 *
	 * @param array $data    Slashed post data about to be saved.
	 * @param array $postarr Raw arguments of wp_insert_post().
	 * @return array
	 */
	public static function translation_slug( $data, $postarr ) {
		if ( ! is_array( $data ) || empty( $postarr['ID'] ) || Duplicator::running() || Sync::running() || ! isset( $data['post_type'], $data['post_title'] ) ) {
			return $data;
		}
		$type = (string) $data['post_type'];
		if ( 'attachment' === $type || 'revision' === $type || ! devorba_is_translatable_post_type( $type ) ) {
			return $data;
		}
		$before = get_post( (int) $postarr['ID'] );
		if ( ! $before instanceof \WP_Post || $before->post_type !== $type ) {
			return $data;
		}
		$row = Translations::row( 'post_' . $type, $before->ID );
		if ( null === $row || null === $row['source_lang'] ) {
			return $data;
		}
		// A slug sent with this save that differs from the stored one is the user's.
		$sent = isset( $data['post_name'] ) ? (string) $data['post_name'] : '';
		if ( '' !== $sent && $sent !== $before->post_name ) {
			return $data;
		}
		$original = self::original_of( $before );
		if ( null === $original ) {
			return $data;
		}
		// A published address is never changed (pages get no old-slug redirect): only while the
		// translation is unpublished, including the save that first publishes it.
		if ( in_array( $before->post_status, self::PUBLIC_STATUSES, true ) ) {
			return $data;
		}
		if ( get_post_meta( $before->ID, self::PUBLISHED_META, true ) ) {
			return $data; // Published before, then unpublished.
		}
		$auto = get_post_meta( $before->ID, self::AUTO_SLUG_META, true );
		if ( '' !== (string) $auto ) {
			if ( (string) $auto !== $before->post_name && '' !== $before->post_name ) {
				return $data; // Changed by hand since.
			}
		} elseif ( '' === $before->post_name || $before->post_name !== $original->post_name ) {
			return $data; // No record (before 0.5.1): only the original's slug.
		}
		$title = wp_unslash( (string) $data['post_title'] );
		if ( '' === trim( $title ) || $title === $original->post_title ) {
			return $data;
		}
		$slug = LatinSlugs::from_title( $title, (string) $row['lang'] );
		if ( '' === $slug ) {
			return $data;
		}
		$status = isset( $data['post_status'] ) ? (string) $data['post_status'] : $before->post_status;
		$parent = isset( $data['post_parent'] ) ? (int) $data['post_parent'] : (int) $before->post_parent;
		// wp_unique_post_slug() skips drafts: the uniqueness check runs as for a published post.
		$slug = wp_unique_post_slug( $slug, $before->ID, in_array( $status, self::PUBLIC_STATUSES, true ) ? $status : 'publish', $type, $parent );
		$data['post_name']                = $slug;
		self::$pending_auto[ $before->ID ] = $slug;
		return $data;
	}

	/**
	 * transition_post_status: mark a translation that becomes public (PUBLISHED_META).
	 *
	 * @param string   $new_status
	 * @param string   $old_status
	 * @param \WP_Post $post
	 */
	public static function record_published( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $new_status, self::PUBLIC_STATUSES, true ) || 'attachment' === $post->post_type || ! devorba_is_translatable_post_type( $post->post_type ) ) {
			return;
		}
		$row = Translations::row( 'post_' . $post->post_type, $post->ID );
		if ( null !== $row && null !== $row['source_lang'] && ! get_post_meta( $post->ID, self::PUBLISHED_META, true ) ) {
			update_post_meta( $post->ID, self::PUBLISHED_META, 1 );
		}
	}

	/**
	 * wp_insert_post: record the automatic slug once the save went through.
	 *
	 * @param int $post_id
	 */
	public static function record_auto_slug( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( self::$pending_auto[ $post_id ] ) ) {
			return;
		}
		$slug = self::$pending_auto[ $post_id ];
		unset( self::$pending_auto[ $post_id ] );
		// The slug actually saved (wp_insert_post() may adjust it once more).
		$saved = (string) get_post_field( 'post_name', $post_id, 'raw' );
		update_post_meta( $post_id, self::AUTO_SLUG_META, '' !== $saved ? $saved : $slug );
	}

	/**
	 * The original of the group of a translation (the member without a source language).
	 */
	private static function original_of( \WP_Post $post ): ?\WP_Post {
		foreach ( devorba_get_translations( $post->ID, 'post_' . $post->post_type ) as $id ) {
			$row = Translations::row( 'post_' . $post->post_type, (int) $id );
			if ( (int) $id !== $post->ID && $row && null === $row['source_lang'] ) {
				$original = get_post( (int) $id );
				return $original instanceof \WP_Post ? $original : null;
			}
		}
		return null;
	}

	/**
	 * Cut a slug to $length bytes as core does before adding a suffix (like core's
	 * _truncate_post_slug, deprecated in WordPress 7.2 for the private wp_truncate_slug): a
	 * percent-encoded slug is cut on a character boundary; no trailing dash.
	 */
	public static function truncate( string $slug, int $length ): string {
		if ( strlen( $slug ) > $length ) {
			$decoded = urldecode( $slug );
			$slug    = $decoded === $slug ? substr( $slug, 0, $length ) : utf8_uri_encode( $decoded, $length, true );
		}
		return rtrim( $slug, '-' );
	}

	/**
	 * Slugs core rejects for reasons other than a clash with another post.
	 */
	private static function is_reserved( string $slug, string $post_type, int $post_parent, bool $hierarchical ): bool {
		global $wp_rewrite;
		$feeds = ( $wp_rewrite instanceof \WP_Rewrite && is_array( $wp_rewrite->feeds ) ) ? $wp_rewrite->feeds : array();
		if ( in_array( $slug, $feeds, true ) || 'embed' === $slug || preg_match( '/^[0-9]+$/', $slug ) ) {
			return true;
		}
		if ( $hierarchical ) {
			$base = $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->pagination_base : 'page';
			if ( preg_match( '@^(' . preg_quote( $base, '@' ) . ')?\d+$@', $slug ) ) {
				return true;
			}
			// Core filter, applied with core's arguments.
			return (bool) apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $post_type, $post_parent );
		}
		// Core filter, applied with core's arguments.
		return (bool) apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $slug, $post_type );
	}

	/**
	 * Language of the post being saved: its row; for a post not inserted yet, the language
	 * it is about to get (Lifecycle); an untagged existing post is in the default language.
	 */
	public static function post_language( int $post_id, string $post_type ): string {
		$type = 'post_' . $post_type;
		if ( $post_id > 0 ) {
			$row = Translations::row( $type, $post_id );
			return $row ? $row['lang'] : devorba_default_language();
		}
		return Lifecycle::new_element_language( $type, 0 );
	}

	/**
	 * Whether another post of the same language (same type; same parent for hierarchical
	 * types, where attachments of any language also count, as in core) uses $slug.
	 */
	private static function slug_taken( string $slug, int $post_id, string $post_type, int $post_parent, bool $hierarchical, string $lang ): bool {
		global $wpdb;
		$alias = Query::ALIAS;
		$sql   = 'SELECT ' . $wpdb->posts . '.ID FROM ' . $wpdb->posts
			. ' LEFT JOIN ' . Installer::table() . ' AS ' . $alias
			. $wpdb->prepare( ' ON ' . $alias . '.element_type = %s AND ' . $alias . '.element_id = ' . $wpdb->posts . '.ID', 'post_' . $post_type ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			. $wpdb->prepare( ' WHERE ' . $wpdb->posts . '.post_name = %s AND ' . $wpdb->posts . '.ID != %d', $slug, $post_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$same_lang = $wpdb->prepare( $wpdb->posts . '.post_type = %s', $post_type ) . ' AND (' . Query::lang_condition( $lang ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $hierarchical ) {
			$sql .= $wpdb->prepare( ' AND ' . $wpdb->posts . '.post_parent = %d', $post_parent ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				. ' AND (' . $wpdb->posts . ".post_type = 'attachment' OR (" . $same_lang . '))';
		} else {
			$sql .= ' AND ' . $same_lang;
		}
		return (bool) $wpdb->get_var( $sql . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/*
	 * ------------------------------------------------------------------
	 * Resolution of paths (pagename, hierarchical CPTs).
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param \WP_Query $query
	 */
	public static function on_parse_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! apply_filters( 'devorba/filter_query', true, $query ) ) {
			return;
		}
		$lang = Query::target_language( $query->get( Query::ARG ) );
		if ( null === $lang ) {
			return;
		}

		$pagename = $query->get( 'pagename' );
		if ( is_string( $pagename ) && '' !== $pagename ) {
			self::resolve_pagename( $query, $pagename, $lang );
			return;
		}
		$post_type = $query->get( 'post_type' );
		if ( ! is_string( $post_type ) || '' === $post_type || ! is_post_type_hierarchical( $post_type ) ) {
			return;
		}
		$object = get_post_type_object( $post_type );
		if ( ! $object || ! $object->query_var || ! devorba_is_translatable_post_type( $post_type ) ) {
			return;
		}
		$path = $query->get( $object->query_var );
		if ( ! is_string( $path ) || '' === $path ) {
			return;
		}
		// Core resolves this path in get_posts() through get_page_by_path(), unless queried_object_id is set.
		$core = get_page_by_path( $path, OBJECT, $post_type );
		if ( ! $core instanceof \WP_Post || self::in_language( $core, $lang ) ) {
			return;
		}
		$id = self::find_by_path( $path, array( $post_type ), $lang );
		self::set_queried( $query, $id );
	}

	private static function resolve_pagename( \WP_Query $query, string $pagename, string $lang ): void {
		if ( ! devorba_is_translatable_post_type( 'page' ) ) {
			return;
		}
		$core = $query->queried_object ?? null;
		// No page or attachment at this path in any language, or core's match is in the right language.
		if ( ! $core instanceof \WP_Post || self::in_language( $core, $lang ) ) {
			return;
		}
		// Core found an attachment and swapped to a same-slug post: look for that post in $lang first.
		if ( 'post' === $core->post_type && self::post_fallback( $query, $pagename, $lang, false ) ) {
			return;
		}
		$id = self::find_by_path( $pagename, array( 'page', 'attachment' ), $lang );
		if ( null === $id && 'post' !== $core->post_type && $query->is_main_query() && self::post_fallback( $query, $pagename, $lang, true ) ) {
			return;
		}
		self::set_queried( $query, $id );
		// Flags parse_query() derived from core's (other-language) match; with no match the
		// query stays a page request (ID 0), so it is a 404 and never an empty posts listing.
		$posts_page               = null !== $id && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $id;
		$query->is_posts_page     = $posts_page;
		$query->is_home           = $posts_page;
		$query->is_page           = ! $posts_page;
		$query->is_single         = false;
		$query->is_privacy_policy = null !== $id && (int) get_option( 'wp_page_for_privacy_policy' ) === $id;
		$query->is_singular       = $query->is_single || $query->is_page || $query->is_attachment;
	}

	/**
	 * With /%postname%/ permalinks a one-segment path matches the page rule first; when the
	 * page only exists in another language, core's next rule (a post by name) is tried here.
	 * Also used when core itself swapped an attachment match for a post (then $check_rules
	 * is false: core already decided the path may be a post). Only posts the visitor could
	 * see count (viewable statuses, private ones for users who can read them), as in core.
	 */
	private static function post_fallback( \WP_Query $query, string $pagename, string $lang, bool $check_rules ): bool {
		global $wpdb;
		if ( false !== strpos( trim( $pagename, '/' ), '/' ) || ! devorba_is_translatable_post_type( 'post' ) ) {
			return false;
		}
		if ( $check_rules && '%postname%' !== trim( (string) get_option( 'permalink_structure' ), '/' ) ) {
			return false;
		}
		$statuses = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );
		if ( current_user_can( 'read_private_posts' ) ) {
			$statuses[] = 'private';
		}
		if ( array() === $statuses ) {
			return false;
		}
		$name  = sanitize_title_for_query( trim( $pagename, '/' ) );
		$alias = Query::ALIAS;
		$id    = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ' . $wpdb->posts . '.ID FROM ' . $wpdb->posts . ' LEFT JOIN ' . Installer::table() . ' AS ' . $alias // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				. ' ON ' . $alias . ".element_type = 'post_post' AND " . $alias . '.element_id = ' . $wpdb->posts . '.ID'
				. ' WHERE ' . $wpdb->posts . '.post_name = %s AND ' . $wpdb->posts . ".post_type = 'post'"
				. ' AND ' . $wpdb->posts . '.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')'
				. ' AND (' . Query::lang_condition( $lang ) . ') LIMIT 1',
				array_merge( array( $name ), $statuses )
			)
		);
		if ( $id <= 0 ) {
			return false;
		}
		$query->query_vars['name']     = $name;
		$query->query_vars['pagename'] = '';
		$query->is_page                = false;
		$query->is_attachment          = false;
		$query->is_single              = true;
		$query->is_singular            = true;
		$query->is_posts_page          = false;
		$query->is_home                = false;
		$query->is_privacy_policy      = false;
		self::set_queried( $query, $id );
		return true;
	}

	/**
	 * Point the query at $id; null makes get_posts() look up ID 0 (no match).
	 */
	private static function set_queried( \WP_Query $query, ?int $id ): void {
		$post = null === $id ? null : get_post( $id );
		if ( $post instanceof \WP_Post ) {
			$query->queried_object    = $post;
			$query->queried_object_id = (int) $post->ID;
			return;
		}
		unset( $query->queried_object );
		$query->queried_object_id = 0;
	}

	private static function in_language( \WP_Post $post, string $lang ): bool {
		$post_lang = Links::element_language( $post );
		return null === $post_lang || $post_lang === $lang;
	}

	/**
	 * ID of the element at $path whose leaf is in $lang (core's get_page_by_path() walk;
	 * ancestors may be of any language, the real parent chain is followed). $types[0] wins
	 * over the other types, as the page wins over an attachment in core.
	 *
	 * @param string[] $types
	 */
	public static function find_by_path( string $path, array $types, string $lang ): ?int {
		global $wpdb;
		$path  = str_replace( array( '%2F', '%20' ), array( '/', ' ' ), rawurlencode( urldecode( $path ) ) );
		$parts = array_map( 'sanitize_title_for_query', explode( '/', trim( $path, '/' ) ) );
		if ( array( '' ) === $parts ) {
			return null;
		}
		$sql   = 'SELECT p.ID, p.post_name, p.post_parent, p.post_type, t.lang FROM ' . $wpdb->posts . ' AS p'
			. ' LEFT JOIN ' . Installer::table() . " AS t ON t.element_type = CONCAT('post_', p.post_type) AND t.element_id = p.ID"
			. ' WHERE p.post_name IN (' . implode( ',', array_fill( 0, count( $parts ), '%s' ) ) . ')'
			. ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
		$pages = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $parts, $types ) ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$revparts = array_reverse( $parts );
		$default  = devorba_default_language();
		$found    = null;
		foreach ( (array) $pages as $page ) {
			if ( $page->post_name !== $revparts[0] ) {
				continue;
			}
			$page_lang = null === $page->lang ? $default : $page->lang;
			if ( $page_lang !== $lang && devorba_is_translatable_post_type( $page->post_type ) ) {
				continue;
			}
			$count = 0;
			$p     = $page;
			while ( 0 !== (int) $p->post_parent && isset( $pages[ $p->post_parent ] ) ) {
				++$count;
				$parent = $pages[ $p->post_parent ];
				if ( ! isset( $revparts[ $count ] ) || $parent->post_name !== $revparts[ $count ] ) {
					break;
				}
				$p = $parent;
			}
			if ( 0 === (int) $p->post_parent && count( $revparts ) === $count + 1 && $p->post_name === $revparts[ $count ] ) {
				$found = (int) $page->ID;
				if ( $page->post_type === $types[0] ) {
					break;
				}
			}
		}
		return $found;
	}
}
