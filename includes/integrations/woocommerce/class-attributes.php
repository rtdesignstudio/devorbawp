<?php
/**
 * Product attributes across languages (spec §5.5).
 *
 * - Global attributes (pa_* taxonomies): a value is a term slug; in a translation it becomes the
 *   slug of the term's translation, or stays the original slug when the term has none. The terms
 *   assigned to a translated product follow the original the same way.
 * - Local attributes (typed on the product): the names and values are copied once, then belong
 *   to the translator. They are matched by POSITION (design decision): the n-th local attribute of
 *   the original and its m-th value correspond to the n-th local attribute of the translation and
 *   its m-th value. A sync of the original never overwrites the translator's text: it adds,
 *   removes or reorders positions only. To tell those apart, each translation keeps the original's
 *   local attributes as they were at the last sync (SOURCE_META).
 * - Position, visibility and "used for variations" follow the original. The structure follows the
 *   original: an attribute that exists only on a translation is dropped when the original syncs.
 * - _default_attributes are mapped with the same rules.
 * - The labels of the global attributes are texts (domain WooCommerce, context attribute_label),
 *   shown translated wherever WooCommerce prints them through wc_attribute_label().
 * - When the automatic slug of a translated pa_* term follows its new name, the variations and
 *   default attributes that use the old slug are updated.
 * - WooCommerce's attribute lookup table reads the terms of every language (slug_map_all_languages()).
 * - A pa_* term looked up by slug through get_term_by() (which WooCommerce uses to show the name of a
 *   variation attribute in the cart, the Store API, order items and emails) is found in any
 *   language, with the name of its translation in the current language (slug_lookup()).
 * - When a pa_* term gets a translation (created or linked later), the translations of the
 *   products using the original term, and their variations, switch to it at once (write-time
 *   only, scoped to those products); a save of an original does the same for its translations.
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Core\Duplicator;
use DeVorba\Core\Query;
use DeVorba\Core\Translations;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Attributes {

	/**
	 * Post meta of a translation: the original's local attributes at the last sync, as a list of
	 * [ 'key' => attribute key, 'values' => values ] in position order.
	 */
	const SOURCE_META = '_devorba_attributes_source';

	/**
	 * Strings domain and context of the global attribute labels (name: the taxonomy, pa_*).
	 */
	const DOMAIN        = 'WooCommerce';
	const LABEL_CONTEXT = 'attribute_label';

	public static function init(): void {
		add_action( 'devorba/woo/synced', array( __CLASS__, 'on_synced' ), 10, 3 );
		add_action( 'woocommerce_attribute_added', array( __CLASS__, 'on_attribute_saved' ), 10, 2 );
		add_action( 'woocommerce_attribute_updated', array( __CLASS__, 'on_attribute_saved' ), 10, 2 );
		// Labels of attributes created before (or while the site had one language).
		add_action( 'load-product_page_product_attributes', array( __CLASS__, 'register_labels' ) );
		add_filter( 'woocommerce_attribute_label', array( __CLASS__, 'translate_label' ), 10, 2 );
		add_action( 'devorba/term_slug_changed', array( __CLASS__, 'on_term_slug_changed' ), 10, 4 );
		add_filter( 'get_terms_args', array( __CLASS__, 'slug_map_all_languages' ), 10, 2 );
		add_action( 'devorba/translations/changed', array( __CLASS__, 'on_translation_changed' ), 10, 2 );
		add_filter( 'terms_pre_query', array( __CLASS__, 'slug_lookup' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush_pending' ) );
	}

	/**
	 * get_terms_args: a slug => id map of attribute terms (fields id=>slug, as WooCommerce's
	 * attribute lookup table builds it to read the slugs stored on variations) covers every
	 * language. A translated variation stores the slug of a translated term; filtered to the
	 * language of the request (the default one in the admin, cron or WP-CLI), the map missed it,
	 * WooCommerce logged an undefined key and the variation got no lookup row (attribute filters).
	 *
	 * @param mixed $args
	 * @param mixed $taxonomies
	 * @return mixed
	 */
	public static function slug_map_all_languages( $args, $taxonomies ) {
		if ( ! is_array( $args ) || isset( $args['devorba_lang'] ) || ! isset( $args['fields'] ) || 'id=>slug' !== $args['fields'] || ! Module::active() ) {
			return $args;
		}
		$taxonomies = array_values( (array) $taxonomies );
		if ( array() === $taxonomies ) {
			return $args;
		}
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! Types::is_attribute_taxonomy( (string) $taxonomy ) ) {
				return $args;
			}
		}
		$args['devorba_lang'] = 'all';
		return $args;
	}

	/* ------------------------------------------------------------ Term translations ------------------------------------------------------------ */

	/**
	 * Term translations linked while another write was running, processed once it is done:
	 * key => [ taxonomy, original term_taxonomy_id, lang ].
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * devorba/translations/changed: a pa_* term written as the translation of another (created by
	 * duplication or linked) reaches the translations of the products that use the original term.
	 *
	 * @param string $type
	 * @param int    $id   term_taxonomy_id.
	 */
	public static function on_translation_changed( $type, $id ): void {
		$type = (string) $type;
		if ( 0 !== strpos( $type, 'tax_pa_' ) || ! Module::active() ) {
			return;
		}
		$taxonomy = substr( $type, 4 );
		if ( ! Types::is_attribute_taxonomy( $taxonomy ) || ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return;
		}
		$row = Translations::row( $type, (int) $id );
		if ( null === $row || null === $row['source_lang'] ) {
			return;
		}
		$original = null;
		foreach ( Translations::group( (int) $row['group_id'] ) as $member ) {
			if ( $type === $member['type'] && null === $member['source'] ) {
				$original = (int) $member['id'];
			}
		}
		if ( null === $original || $original === (int) $id ) {
			return;
		}
		self::$pending[ $taxonomy . ':' . $original . ':' . $row['lang'] ] = array( $taxonomy, $original, (string) $row['lang'] );
		// Inside another write (a product being duplicated maps its terms itself): after it.
		if ( ! Variations::busy() ) {
			self::flush_pending();
		}
	}

	/**
	 * Process the term translations recorded by on_translation_changed().
	 */
	public static function flush_pending(): void {
		if ( ! self::$pending || Variations::busy() ) {
			return;
		}
		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $item ) {
			list( $taxonomy, $original_tt, $lang ) = $item;
			self::follow_term( $taxonomy, $original_tt, $lang );
		}
	}

	/**
	 * The translations in $lang of the original products using the term $original_tt follow their
	 * original's attributes again (terms, variations, default attributes).
	 */
	private static function follow_term( string $taxonomy, int $original_tt, string $lang ): void {
		$term = Duplicator::term_by_tt( $original_tt );
		if ( ! $term ) {
			return;
		}
		$objects = get_objects_in_term( (int) $term->term_id, $taxonomy );
		$done    = array();
		foreach ( is_array( $objects ) ? array_map( 'intval', $objects ) : array() as $object_id ) {
			if ( 'product' !== get_post_type( $object_id ) ) {
				continue;
			}
			$source = self::source_of( $object_id, $object_id );
			if ( isset( $done[ $source ] ) ) {
				continue;
			}
			$done[ $source ] = true;
			$row             = Translations::row( 'post_product', $source );
			$target          = null !== $row && null === $row['source_lang'] ? Translations::translation( 'post_product', $source, $lang ) : null;
			if ( null !== $target && $target !== $source ) {
				Variations::follow_attributes( $source, $target, $lang );
			}
		}
	}

	/**
	 * terms_pre_query: get_term_by( 'slug', ... ) of a pa_* term. The current language first; a
	 * slug of another language (an order item of another language seen in the admin, a variation
	 * still on the original's term) gives that term with the name of its translation in the
	 * current language, or its own name. Without it WooCommerce printed the slug ("Size: r17").
	 * The term returned is a copy: only its name differs, nothing is cached.
	 *
	 * @param mixed $terms
	 * @param mixed $query WP_Term_Query.
	 * @return mixed
	 */
	public static function slug_lookup( $terms, $query ) {
		if ( null !== $terms || ! $query instanceof \WP_Term_Query || ! Module::active() ) {
			return $terms;
		}
		$vars = $query->query_vars;
		if ( isset( $vars[ Query::ARG ] ) || 'all' !== ( $vars['get'] ?? '' ) || 1 !== (int) ( $vars['number'] ?? 0 ) || 'none' !== ( $vars['orderby'] ?? '' ) || 'all' !== ( $vars['fields'] ?? 'all' ) ) {
			return $terms;
		}
		$taxonomies = array_values( (array) ( $vars['taxonomy'] ?? array() ) );
		$slugs      = array_values( (array) ( $vars['slug'] ?? array() ) );
		if ( 1 !== count( $taxonomies ) || 1 !== count( $slugs ) || '' === (string) $slugs[0] ) {
			return $terms;
		}
		$taxonomy = (string) $taxonomies[0];
		$lang     = Context::current();
		if ( Context::ALL === $lang || ! Types::is_attribute_taxonomy( $taxonomy ) || ! devorba_is_translatable_taxonomy( $taxonomy ) || ! self::from_get_term_by() ) {
			return $terms;
		}
		$args = array(
			'taxonomy'               => $taxonomy,
			'slug'                   => (string) $slugs[0],
			'number'                 => 1,
			'hide_empty'             => false,
			'update_term_meta_cache' => false,
			'orderby'                => 'none',
			// A lookup of one term: not a list (no priming of language rows and groups).
			'suppress_filter'        => true,
		);
		$found = get_terms( $args + array( Query::ARG => $lang ) );
		if ( is_array( $found ) && $found ) {
			return $found;
		}
		$found = get_terms( $args + array( Query::ARG => 'all' ) );
		$term  = is_array( $found ) && $found ? reset( $found ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return array();
		}
		$tt         = Translations::translation( 'tax_' . $taxonomy, (int) $term->term_taxonomy_id, $lang );
		$translated = null !== $tt ? Duplicator::term_by_tt( $tt ) : null;
		if ( $translated && $translated->name !== $term->name ) {
			$term       = clone $term;
			$term->name = $translated->name;
		}
		return array( $term );
	}

	/**
	 * Whether the term query under way is get_term_by()'s, called to show a term (not by
	 * wp_insert_term() / wp_update_term(), which check for duplicates in the current language).
	 * WP_Tax_Query sends the same arguments (layered nav, attribute archives): those keep to the
	 * current language. get_terms() drops suppress_filter before the query, so the caller is read
	 * from the stack (only for queries already shaped like get_term_by()'s, on pa_* taxonomies).
	 */
	private static function from_get_term_by(): bool {
		$found = false;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$function = isset( $frame['class'] ) ? '' : ( $frame['function'] ?? '' );
			if ( 'get_term_by' === $function ) {
				$found = true;
			} elseif ( in_array( $function, array( 'wp_insert_term', 'wp_update_term', 'wp_unique_term_slug', 'term_exists' ), true ) ) {
				return false;
			}
		}
		return $found;
	}

	/* ------------------------------------------------------------ Mapping ------------------------------------------------------------ */

	/**
	 * Value of a variation attribute of $source_parent for its translation $target_parent in $lang.
	 *
	 * @param string $attr_key Attribute key (pa_marime, culoare) or its meta key (attribute_culoare).
	 */
	public static function map_attribute_value( string $attr_key, string $value, int $source_parent, int $target_parent, string $lang ): string {
		return self::map_attribute( $attr_key, $value, $source_parent, $target_parent, $lang )[1];
	}

	/**
	 * Key and value of a variation attribute in the translation: a global term becomes its
	 * translation (by slug), a local value the translation's value at the same position (the key
	 * of a local attribute follows its translated name).
	 *
	 * @return string[] [ key, value ]
	 */
	public static function map_attribute( string $attr_key, string $value, int $source_parent, int $target_parent, string $lang ): array {
		$key = 0 === strpos( $attr_key, 'attribute_' ) ? substr( $attr_key, strlen( 'attribute_' ) ) : $attr_key;
		if ( Types::is_attribute_taxonomy( $key ) ) {
			return array( $key, '' === $value ? '' : self::map_term_slug( $key, $value, $source_parent, $lang ) );
		}
		$source = self::locals( $source_parent );
		$index  = self::key_index( $source, $key );
		if ( null === $index ) {
			return array( $key, $value );
		}
		$target = $target_parent > 0 ? self::locals( $target_parent ) : array();
		if ( ! isset( $target[ $index ] ) ) {
			return array( $key, $value );
		}
		$position = '' === $value ? false : self::value_index( $source[ $index ]['values'], $value );
		$mapped   = false !== $position && isset( $target[ $index ]['values'][ $position ] ) ? $target[ $index ]['values'][ $position ] : $value;
		return array( $target[ $index ]['key'], $mapped );
	}

	/**
	 * Slug of the translation in $lang of the $taxonomy term with $slug, or $slug.
	 */
	private static function map_term_slug( string $taxonomy, string $slug, int $source_parent, string $lang ): string {
		$tt = self::term_tt( $taxonomy, $slug, $source_parent );
		if ( null === $tt || ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return $slug;
		}
		$translated = Translations::translation( 'tax_' . $taxonomy, $tt, $lang );
		$term       = null !== $translated ? Duplicator::term_by_tt( $translated ) : null;
		return $term ? $term->slug : $slug;
	}

	/**
	 * term_taxonomy_id of the term with $slug: among the terms of the product first (its language),
	 * then in the whole taxonomy.
	 */
	private static function term_tt( string $taxonomy, string $slug, int $product_id ): ?int {
		if ( $product_id > 0 ) {
			$terms = wp_get_object_terms( $product_id, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term->slug === $slug ) {
					return (int) $term->term_taxonomy_id;
				}
			}
		}
		global $wpdb;
		$tt = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT tt.term_taxonomy_id FROM {$wpdb->terms} AS t INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug = %s ORDER BY tt.term_taxonomy_id ASC LIMIT 1",
				$taxonomy,
				$slug
			)
		);
		return null === $tt ? null : (int) $tt;
	}

	/**
	 * Whether a product has a global (pa_*) attribute.
	 */
	public static function has_global( int $product_id ): bool {
		foreach ( self::stored( $product_id ) as $attribute ) {
			if ( is_array( $attribute ) && ! empty( $attribute['is_taxonomy'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Local attributes of a product in position order: [ 'key', 'name', 'values' ].
	 */
	public static function locals( int $product_id ): array {
		return self::locals_of( self::stored( $product_id ) );
	}

	/**
	 * _product_attributes of a product (key => attribute array).
	 */
	private static function stored( int $product_id ): array {
		$stored = $product_id > 0 ? get_post_meta( $product_id, '_product_attributes', true ) : array();
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @param array $stored _product_attributes.
	 */
	private static function locals_of( array $stored ): array {
		$out   = array();
		$order = 0;
		foreach ( $stored as $key => $attribute ) {
			if ( ! is_array( $attribute ) || ! empty( $attribute['is_taxonomy'] ) ) {
				continue;
			}
			$out[] = array(
				'key'      => (string) $key,
				'name'     => isset( $attribute['name'] ) ? (string) $attribute['name'] : (string) $key,
				'values'   => array_values( wc_get_text_attributes( isset( $attribute['value'] ) ? (string) $attribute['value'] : '' ) ),
				'position' => isset( $attribute['position'] ) ? (int) $attribute['position'] : 0,
				'order'    => $order++,
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( $a['position'], $a['order'] ) <=> array( $b['position'], $b['order'] );
			}
		);
		return $out;
	}

	private static function key_index( array $locals, string $key ): ?int {
		foreach ( $locals as $i => $local ) {
			if ( $local['key'] === $key ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Position of $value among $values (exact, then as WooCommerce compares slugs), or false.
	 *
	 * @return int|false
	 */
	private static function value_index( array $values, string $value ) {
		$found = array_search( $value, $values, true );
		if ( false !== $found ) {
			return (int) $found;
		}
		$slug = sanitize_title( $value );
		foreach ( $values as $i => $candidate ) {
			if ( sanitize_title( (string) $candidate ) === $slug ) {
				return (int) $i;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------ Sync ------------------------------------------------------------ */

	/**
	 * devorba/woo/synced: the attributes and default attributes of the translation follow the original.
	 *
	 * @param int    $target_id
	 * @param int    $source_id
	 * @param string $lang
	 */
	public static function on_synced( $target_id, $source_id, $lang ): void {
		if ( ! Module::active() || 'product' !== get_post_type( (int) $target_id ) ) {
			return;
		}
		$source_id = self::source_of( (int) $target_id, (int) $source_id );
		self::sync_product( $source_id, (int) $target_id, (string) $lang );
		self::map_defaults( $source_id, (int) $target_id, (string) $lang );
	}

	/**
	 * The original of the group of a translated product; $fallback when it has none. A product
	 * duplicated from another translation still follows the original (SOURCE_META describes it).
	 */
	public static function source_of( int $product_id, int $fallback ): int {
		$row = Translations::row( 'post_product', $product_id );
		if ( null !== $row ) {
			foreach ( Translations::group( (int) $row['group_id'] ) as $member ) {
				if ( 'post_product' === $member['type'] && null === $member['source'] && (int) $member['id'] !== $product_id ) {
					return (int) $member['id'];
				}
			}
		}
		return $fallback;
	}

	/**
	 * _product_attributes and the global attribute terms of $target_id follow $source_id.
	 */
	public static function sync_product( int $source_id, int $target_id, string $lang ): bool {
		$source  = self::stored( $source_id );
		$current = self::stored( $target_id );
		$wanted  = self::merge( $source, $current, get_post_meta( $target_id, self::SOURCE_META, true ) );
		$changed = false;
		if ( $wanted !== $current ) {
			update_post_meta( $target_id, '_product_attributes', wp_slash( $wanted ) );
			$changed = true;
		}
		$snapshot = self::snapshot( $source );
		if ( get_post_meta( $target_id, self::SOURCE_META, true ) !== $snapshot ) {
			update_post_meta( $target_id, self::SOURCE_META, wp_slash( $snapshot ) );
		}
		return self::sync_terms( $source, $current, $source_id, $target_id, $lang ) || $changed;
	}

	/**
	 * The original's local attributes, as kept in SOURCE_META.
	 */
	private static function snapshot( array $source ): array {
		$out = array();
		foreach ( self::locals_of( $source ) as $local ) {
			$out[] = array(
				'key'    => $local['key'],
				'values' => $local['values'],
			);
		}
		return $out;
	}

	/**
	 * The translation's _product_attributes: the original's structure (order, position,
	 * visibility, variation flag, global attributes), with the translator's names and values of
	 * the local attributes kept at their position.
	 *
	 * @param array $source   The original's _product_attributes.
	 * @param array $current  The translation's _product_attributes.
	 * @param mixed $previous SOURCE_META of the translation (the original at the last sync).
	 */
	private static function merge( array $source, array $current, $previous ): array {
		$source_locals = self::locals_of( $source );
		// Without a record the translation is taken as matching the original position by position.
		$previous = is_array( $previous ) ? array_values( $previous ) : self::snapshot( $source );
		$targets  = self::locals_of( $current );
		$keys     = wp_list_pluck( $source_locals, 'key' );
		$out      = array();
		foreach ( $source as $key => $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}
			$key = (string) $key;
			if ( ! empty( $attribute['is_taxonomy'] ) ) {
				$out[ $key ] = $attribute;
				continue;
			}
			$at   = self::key_index( $previous, $key );
			$here = self::key_index( $source_locals, $key );
			// A local attribute renamed in the original keeps its place.
			if ( null === $at && null !== $here && isset( $previous[ $here ]['key'] ) && ! in_array( $previous[ $here ]['key'], $keys, true ) ) {
				$at = $here;
			}
			$target = null !== $at && isset( $targets[ $at ] ) ? $targets[ $at ] : null;
			if ( null === $target ) {
				$out[ $key ] = $attribute; // New: copied for translation.
				continue;
			}
			$before = isset( $previous[ $at ]['values'] ) ? (array) $previous[ $at ]['values'] : array();
			$values = array();
			foreach ( wc_get_text_attributes( isset( $attribute['value'] ) ? (string) $attribute['value'] : '' ) as $value ) {
				$position = self::value_index( $before, (string) $value );
				$values[] = false !== $position && isset( $target['values'][ $position ] ) ? $target['values'][ $position ] : $value;
			}
			$entry          = $attribute;
			$entry['name']  = $target['name'];
			$entry['value'] = implode( ' ' . WC_DELIMITER . ' ', $values );
			$out[ isset( $out[ $target['key'] ] ) ? $key : $target['key'] ] = $entry;
		}
		return $out;
	}

	/**
	 * The terms of the global attributes of the translation: each term of the original becomes its
	 * translation, or stays the original term when it has none. A global attribute the original
	 * no longer has loses its terms.
	 *
	 * @param array $source  The original's _product_attributes.
	 * @param array $current The translation's _product_attributes before the sync.
	 */
	private static function sync_terms( array $source, array $current, int $source_id, int $target_id, string $lang ): bool {
		$taxonomies = array();
		foreach ( $source as $attribute ) {
			if ( is_array( $attribute ) && ! empty( $attribute['is_taxonomy'] ) && isset( $attribute['name'] ) && taxonomy_exists( (string) $attribute['name'] ) ) {
				$taxonomies[ (string) $attribute['name'] ] = true;
			}
		}
		foreach ( $current as $attribute ) {
			if ( is_array( $attribute ) && ! empty( $attribute['is_taxonomy'] ) && isset( $attribute['name'] ) && ! isset( $taxonomies[ (string) $attribute['name'] ] ) && taxonomy_exists( (string) $attribute['name'] ) ) {
				$taxonomies[ (string) $attribute['name'] ] = false;
			}
		}
		$changed = false;
		foreach ( $taxonomies as $taxonomy => $keep ) {
			$wanted = array();
			if ( $keep ) {
				$terms = wp_get_object_terms( $source_id, $taxonomy );
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$translated = devorba_is_translatable_taxonomy( $taxonomy ) ? Translations::translation( 'tax_' . $taxonomy, (int) $term->term_taxonomy_id, $lang ) : null;
					$mapped     = null !== $translated ? Duplicator::term_by_tt( $translated ) : null;
					$wanted[]   = $mapped ? (int) $mapped->term_id : (int) $term->term_id;
				}
			}
			$have = wp_get_object_terms( $target_id, $taxonomy, array( 'fields' => 'ids' ) );
			$have = is_array( $have ) ? array_map( 'intval', $have ) : array();
			$wanted = array_values( array_unique( $wanted ) );
			sort( $wanted );
			sort( $have );
			if ( $wanted !== $have ) {
				wp_set_object_terms( $target_id, $wanted, $taxonomy );
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * _default_attributes of the translation: the original's, mapped. Whether they changed.
	 */
	public static function map_defaults( int $source_id, int $target_id, string $lang ): bool {
		$source = get_post_meta( $source_id, '_default_attributes', true );
		$wanted = array();
		foreach ( is_array( $source ) ? $source : array() as $key => $value ) {
			list( $new_key, $new_value ) = self::map_attribute( (string) $key, (string) $value, $source_id, $target_id, $lang );
			$wanted[ $new_key ]          = $new_value;
		}
		$current = get_post_meta( $target_id, '_default_attributes', true );
		if ( $wanted !== $current ) {
			update_post_meta( $target_id, '_default_attributes', wp_slash( $wanted ) );
			return true;
		}
		return false;
	}

	/**
	 * devorba/term_slug_changed: the variations and default attributes using the old automatic slug
	 * of a pa_* term use the new one (WooCommerce does it for slugs edited by hand).
	 *
	 * @param int    $term_id
	 * @param string $taxonomy
	 * @param string $old_slug
	 * @param string $new_slug
	 */
	public static function on_term_slug_changed( $term_id, $taxonomy, $old_slug, $new_slug ): void {
		global $wpdb;
		$taxonomy = (string) $taxonomy;
		if ( ! Module::active() || ! Types::is_attribute_taxonomy( $taxonomy ) || $old_slug === $new_slug ) {
			return;
		}
		$meta_key = 'attribute_' . sanitize_title( $taxonomy );
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", $meta_key, (string) $old_slug ) );
		$parents  = array();
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			update_post_meta( $id, $meta_key, wp_slash( (string) $new_slug ), (string) $old_slug );
			$parents[ wp_get_post_parent_id( $id ) ] = true;
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_default_attributes' AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( serialize( $taxonomy ) . serialize( (string) $old_slug ) ) . '%' // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- matches the stored form.
			)
		);
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$defaults = get_post_meta( $id, '_default_attributes', true );
			if ( is_array( $defaults ) && isset( $defaults[ $taxonomy ] ) && $defaults[ $taxonomy ] === $old_slug ) {
				$defaults[ $taxonomy ] = (string) $new_slug;
				update_post_meta( $id, '_default_attributes', wp_slash( $defaults ) );
				$parents[ $id ] = true;
			}
		}
		foreach ( array_keys( $parents ) as $parent ) {
			if ( $parent > 0 ) {
				wc_delete_product_transients( (int) $parent );
			}
		}
	}

	/* ------------------------------------------------------------ Labels ------------------------------------------------------------ */

	/**
	 * woocommerce_attribute_added / woocommerce_attribute_updated: register the label.
	 *
	 * @param int   $id
	 * @param array $data attribute_label, attribute_name...
	 */
	public static function on_attribute_saved( $id, $data ): void {
		if ( ! Module::active() || ! is_array( $data ) || empty( $data['attribute_name'] ) || ! isset( $data['attribute_label'] ) || '' === (string) $data['attribute_label'] ) {
			return;
		}
		Store::register( self::DOMAIN, wc_attribute_taxonomy_name( (string) $data['attribute_name'] ), (string) $data['attribute_label'], self::LABEL_CONTEXT );
	}

	/**
	 * Register the labels of every global attribute (insert-only).
	 */
	public static function register_labels(): void {
		if ( ! Module::active() ) {
			return;
		}
		$rows = array();
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			if ( ! empty( $attribute->attribute_name ) && isset( $attribute->attribute_label ) && '' !== (string) $attribute->attribute_label ) {
				$rows[] = array(
					'domain'  => self::DOMAIN,
					'context' => self::LABEL_CONTEXT,
					'name'    => wc_attribute_taxonomy_name( (string) $attribute->attribute_name ),
					'value'   => (string) $attribute->attribute_label,
				);
			}
		}
		if ( $rows ) {
			Store::register_many( $rows );
		}
	}

	/**
	 * woocommerce_attribute_label: the label of a global attribute in the current language.
	 *
	 * @param mixed $label
	 * @param mixed $name  Taxonomy (pa_*) or local attribute name.
	 * @return mixed
	 */
	public static function translate_label( $label, $name ) {
		if ( ! is_string( $label ) || ! is_string( $name ) || 0 !== strpos( $name, 'pa_' ) || ! Module::active() ) {
			return $label;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $label;
		}
		return devorba_translate_string( $label, self::DOMAIN, $name, $lang, self::LABEL_CONTEXT );
	}
}
