<?php
/**
 * Variations of translated products (spec §5.2, §5.5).
 *
 * Variations have no setting of their own: they follow products (Types). Each variation of a
 * translation is linked to the original's variation in the translations table (element type
 * post_product_variation), in the language of its product.
 * - Duplicating a variable product duplicates its variations through the WooCommerce CRUD:
 *   fields copied by their mode (§5.3), stock copied, attributes mapped (Attributes), image mapped.
 * - Every sync of the original product (devorba/woo/synced) reconciles the variations of the
 *   translation: missing ones are created (also after the original became variable), the
 *   translations of deleted ones are deleted, order, status and attributes follow.
 * - A variation added to the original appears in its translations at once; one deleted for good
 *   disappears from them; a save of an original variation propagates its "copy" fields (Sync)
 *   and its attributes, order and status. In these three cases the prices of the translated
 *   products are synced at the end of the request (wc_deferred_product_sync), as WooCommerce
 *   does for the original.
 * - When the translator changes the local attributes of a translation, its variations are
 *   rewritten to the values at the same position.
 * Variations added on a translation itself are left alone. Deleting a translation deletes its
 * variations (WooCommerce), never the original's. With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Core\Duplicator;
use DeVorba\Core\FieldModes;
use DeVorba\Core\Sync;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Variations {

	/**
	 * Element type of variations in the translations table.
	 */
	const TYPE = 'post_product_variation';

	/**
	 * Recursion guard: true while this class writes variations or their products.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Products being deleted for good (their variations go with them): id => true.
	 *
	 * @var array
	 */
	private static $deleting = array();

	/**
	 * Products whose stock WooCommerce is writing (wc_update_product_stock() saves them): id => true.
	 *
	 * @var array
	 */
	private static $stock_writes = array();

	/**
	 * Variable products WooCommerce is syncing from their variations (WC_Product_Variable::sync(),
	 * e.g. at the end of a request where an order lowered a variation's stock): id => true.
	 *
	 * @var array
	 */
	private static $variable_syncs = array();

	public static function init(): void {
		// After Attributes (10): the variations are mapped against the synced attributes.
		add_action( 'devorba/woo/synced', array( __CLASS__, 'on_synced' ), 20, 3 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_created' ), 10, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_updated' ), 10, 1 );
		// After Products (10), which syncs a saved original.
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_updated' ), 20, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ), 5, 1 );
		// After Sync (10), which deletes the group itself when sync.delete is on.
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 11, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'after_delete' ), 10, 1 );
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'before_stock_write' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'before_stock_write' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'after_stock_write' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'after_stock_write' ) );
		add_action( 'woocommerce_variable_product_sync_data', array( __CLASS__, 'before_variable_sync' ) );
	}

	/**
	 * Whether the save of $product_id under way only recomputes it from its variations.
	 */
	public static function variable_sync( int $product_id ): bool {
		return isset( self::$variable_syncs[ $product_id ] );
	}

	/**
	 * woocommerce_variable_product_sync_data: the save that follows recomputes prices and stock
	 * status from the variations; it is not an edit of the product.
	 *
	 * @param mixed $product
	 */
	public static function before_variable_sync( $product ): void {
		if ( $product instanceof \WC_Product ) {
			self::$variable_syncs[ $product->get_id() ] = true;
		}
	}

	/**
	 * woocommerce_*_before_set_stock: the save of a stock write is not an edit of the product.
	 *
	 * @param mixed $product
	 */
	public static function before_stock_write( $product ): void {
		if ( $product instanceof \WC_Product ) {
			self::$stock_writes[ $product->get_id() ] = true;
		}
	}

	/**
	 * woocommerce_*_set_stock.
	 *
	 * @param mixed $product
	 */
	public static function after_stock_write( $product ): void {
		if ( $product instanceof \WC_Product ) {
			unset( self::$stock_writes[ $product->get_id() ] );
		}
	}

	/**
	 * Id of the translation of a variation in $lang (the variation itself when it is in $lang), or null.
	 */
	public static function translated_variation( int $variation_id, string $lang ): ?int {
		return Translations::translation( self::TYPE, $variation_id, strtolower( $lang ) );
	}

	/**
	 * Whether a write is ours or another sync's (nothing to react to). Stock writing the siblings
	 * saves each translation: a stock change matches no attribute.
	 */
	public static function busy(): bool {
		return self::$running || Sync::running() || Duplicator::running() || Stock::running() || ! Module::active();
	}

	/**
	 * Run $callback with the recursion guard on; with $lang, in that language (WooCommerce
	 * writes the title of a saved variation from its term names, read in the current language).
	 */
	private static function run( callable $callback, ?string $lang = null ): void {
		$was            = self::$running;
		self::$running = true;
		try {
			self::in_language( $lang, $callback );
		} finally {
			self::$running = $was;
		}
	}

	/**
	 * Run $callback in $lang (as it is when $lang is null).
	 */
	private static function in_language( ?string $lang, callable $callback ): void {
		if ( null === $lang || '' === $lang ) {
			$callback();
			return;
		}
		Context::switch_to( $lang );
		try {
			$callback();
		} finally {
			Context::switch_to( null );
		}
	}

	/* ------------------------------------------------------------ Product level ------------------------------------------------------------ */

	/**
	 * devorba/woo/synced: the variations of the translation follow the original's.
	 *
	 * @param int    $target_id
	 * @param int    $source_id
	 * @param string $lang
	 */
	public static function on_synced( $target_id, $source_id, $lang ): void {
		if ( ! Module::active() || 'product' !== get_post_type( (int) $target_id ) ) {
			return;
		}
		self::run(
			static function () use ( $target_id, $source_id, $lang ): void {
				self::sync_children( Attributes::source_of( (int) $target_id, (int) $source_id ), (int) $target_id, (string) $lang );
			},
			(string) $lang
		);
	}

	/**
	 * Create, update and delete the variations of $target_id so they match those of $source_id.
	 */
	private static function sync_children( int $source_id, int $target_id, string $lang ): void {
		$source_vars = self::children( $source_id );
		foreach ( $source_vars as $source_var ) {
			// An original variation without a translation: one made by hand on the translation
			// (0.6.x) is linked to it rather than duplicated.
			if ( 'trash' !== get_post_status( $source_var ) && null === self::linked( $source_var, $lang ) ) {
				self::adopt( $source_id, $target_id, $lang );
				break;
			}
		}
		$expected = array();
		foreach ( $source_vars as $source_var ) {
			$target_var = self::linked( $source_var, $lang );
			if ( null === $target_var ) {
				if ( 'trash' === get_post_status( $source_var ) ) {
					continue;
				}
				$target_var = self::create( $source_var, $source_id, $target_id, $lang );
			} else {
				self::update( $source_var, $target_var, $source_id, $target_id, $lang );
			}
			if ( null !== $target_var ) {
				$expected[] = $target_var;
			}
		}
		// Translations whose original variation is gone (variations added on the translation stay).
		foreach ( self::children( $target_id ) as $target_var ) {
			$row = Translations::row( self::TYPE, $target_var );
			if ( ! in_array( $target_var, $expected, true ) && null !== $row && null !== $row['source_lang'] ) {
				wp_delete_post( $target_var, true );
			}
		}
		self::sync_parent( $target_id );
	}

	/**
	 * Link the variations of the translation $target_id that have no original (made by hand on the
	 * translation before the variations were synced, as with 0.6.x) to the original variation of
	 * $source_id with the same attributes, as its translation in $lang. A variation that matches
	 * none, or whose original already has a translation, is left alone.
	 *
	 * @return array [ 'linked' => [ target variation => original variation ], 'unmatched' => int[] ]
	 */
	public static function adopt( int $source_id, int $target_id, string $lang ): array {
		$out = array(
			'linked'    => array(),
			'unmatched' => array(),
		);
		$loose = array();
		foreach ( self::children( $target_id ) as $target_var ) {
			if ( 'trash' === get_post_status( $target_var ) ) {
				continue;
			}
			$row = Translations::row( self::TYPE, $target_var );
			if ( null === $row || ( null === $row['source_lang'] && count( Translations::group( (int) $row['group_id'] ) ) < 2 ) ) {
				$loose[] = $target_var;
			}
		}
		if ( ! $loose ) {
			return $out;
		}
		// Attributes of each original variation without a translation, as the translation names them.
		$open = array();
		foreach ( self::children( $source_id ) as $source_var ) {
			$source = wc_get_product( $source_var );
			if ( 'trash' !== get_post_status( $source_var ) && $source instanceof \WC_Product_Variation && null === self::linked( $source_var, $lang ) ) {
				$open[ $source_var ] = self::attribute_signature( self::mapped_attributes( $source, $source_id, $target_id, $lang ) );
			}
		}
		foreach ( $loose as $target_var ) {
			$target = wc_get_product( $target_var );
			$found  = $target instanceof \WC_Product_Variation ? array_search( self::attribute_signature( $target->get_attributes( 'edit' ) ), $open, true ) : false;
			$row    = false !== $found ? self::ensure_row( (int) $found, $source_id ) : null;
			if ( null !== $row && Translations::set( self::TYPE, $target_var, $lang, (int) $row['group_id'], $row['lang'] ) > 0 ) {
				$out['linked'][ $target_var ] = (int) $found;
				unset( $open[ $found ] );
				continue;
			}
			$out['unmatched'][] = $target_var;
		}
		return $out;
	}

	/**
	 * Attributes of a variation as a comparable string (keys sorted, case ignored).
	 *
	 * @param array $attributes key => value.
	 */
	private static function attribute_signature( array $attributes ): string {
		$out = array();
		foreach ( $attributes as $key => $value ) {
			$key = (string) $key;
			$key = 0 === strpos( $key, 'attribute_' ) ? substr( $key, strlen( 'attribute_' ) ) : $key;
			$out[ strtolower( $key ) ] = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $value ) ) : strtolower( trim( (string) $value ) );
		}
		ksort( $out );
		return (string) wp_json_encode( $out );
	}

	/**
	 * woocommerce_update_product: a translation saved by the translator (e.g. its local attribute
	 * values translated) gets its variations and default attributes matched again; an original
	 * saved gets the attributes of its translations matched again (follow_attributes()).
	 *
	 * @param int $product_id
	 */
	public static function on_product_updated( $product_id ): void {
		$product_id    = (int) $product_id;
		$variable_sync = isset( self::$variable_syncs[ $product_id ] );
		unset( self::$variable_syncs[ $product_id ] );
		// A write of the group's review figures, or prices and stock status recomputed from the
		// variations, changes no attribute.
		if ( $variable_sync || self::busy() || Reviews::owns_save( $product_id ) ) {
			return;
		}
		$row = Translations::row( 'post_product', $product_id );
		if ( null === $row ) {
			return;
		}
		if ( null === $row['source_lang'] ) {
			if ( isset( self::$stock_writes[ $product_id ] ) || ! Attributes::has_global( $product_id ) ) {
				return;
			}
			// An original saved through the CRUD (admin, REST, WP-CLI, code), even with nothing
			// changed: its translations use the term translations that exist now.
			foreach ( devorba_get_translations( $product_id, 'post_product' ) as $lang => $target_id ) {
				if ( $target_id !== $product_id ) {
					self::follow_attributes( $product_id, (int) $target_id, (string) $lang );
				}
			}
			return;
		}
		$source_id = self::original( 'post_product', (int) $row['group_id'] );
		if ( null === $source_id ) {
			return;
		}
		$lang = $row['lang'];
		self::run(
			static function () use ( $source_id, $product_id, $lang ): void {
				Attributes::map_defaults( $source_id, $product_id, $lang );
				foreach ( self::children( $product_id ) as $target_var ) {
					$var_row   = Translations::row( self::TYPE, $target_var );
					$source_var = null !== $var_row && null !== $var_row['source_lang'] ? self::original( self::TYPE, (int) $var_row['group_id'] ) : null;
					if ( null !== $source_var && self::update( $source_var, $target_var, $source_id, $product_id, $lang ) ) {
						Products::refresh( $target_var );
					}
				}
			},
			$lang
		);
	}

	/**
	 * The attributes of the translation $target_id and of its variations follow the original
	 * $source_id again: global terms mapped to the term translations that exist now, default
	 * attributes too. Writes only what differs; saved through the CRUD when something changed.
	 */
	public static function follow_attributes( int $source_id, int $target_id, string $lang ): void {
		if ( ! Module::active() || 'product' !== get_post_type( $target_id ) ) {
			return;
		}
		self::run(
			static function () use ( $source_id, $target_id, $lang ): void {
				$changed = Attributes::sync_product( $source_id, $target_id, $lang );
				$changed = Attributes::map_defaults( $source_id, $target_id, $lang ) || $changed;
				foreach ( self::children( $target_id ) as $target_var ) {
					$var_row    = Translations::row( self::TYPE, $target_var );
					$source_var = null !== $var_row && null !== $var_row['source_lang'] ? self::original( self::TYPE, (int) $var_row['group_id'] ) : null;
					if ( null !== $source_var && self::update( $source_var, $target_var, $source_id, $target_id, $lang ) ) {
						Products::refresh_lookup( $target_var );
						$changed = true;
					}
				}
				if ( $changed ) {
					Products::refresh( $target_id );
					self::sync_parent( $target_id );
				}
			},
			$lang
		);
	}

	/* ------------------------------------------------------------ Variation level ------------------------------------------------------------ */

	/**
	 * woocommerce_new_product_variation: the variation takes the language of its product; one added
	 * to an original appears in the original's translations.
	 *
	 * @param int $variation_id
	 */
	public static function on_created( $variation_id ): void {
		$variation_id = (int) $variation_id;
		if ( self::busy() ) {
			return;
		}
		$parent = (int) wp_get_post_parent_id( $variation_id );
		$prow   = $parent > 0 ? Translations::row( 'post_product', $parent ) : null;
		if ( null === $prow ) {
			return;
		}
		self::run(
			static function () use ( $variation_id, $parent, $prow ): void {
				$row = Translations::row( self::TYPE, $variation_id );
				if ( null === $row || ( $row['lang'] !== $prow['lang'] && count( devorba_get_translations( $variation_id, self::TYPE ) ) < 2 ) ) {
					Translations::set( self::TYPE, $variation_id, $prow['lang'] );
				}
				if ( null !== $prow['source_lang'] ) {
					return; // Added on a translation: its own.
				}
				foreach ( devorba_get_translations( $parent, 'post_product' ) as $lang => $target_parent ) {
					if ( $target_parent !== $parent && null === self::linked( $variation_id, (string) $lang ) ) {
						self::in_language(
							(string) $lang,
							static function () use ( $variation_id, $parent, $target_parent, $lang ): void {
								self::create( $variation_id, $parent, $target_parent, (string) $lang );
							}
						);
						// As WooCommerce does for the original: once, at the end of the request.
						wc_deferred_product_sync( $target_parent );
					}
				}
			}
		);
	}

	/**
	 * woocommerce_update_product_variation: a saved original variation propagates its "copy"
	 * fields (Sync), its attributes, order and status to its translations.
	 *
	 * @param int $variation_id
	 */
	public static function on_updated( $variation_id ): void {
		$variation_id = (int) $variation_id;
		if ( self::busy() ) {
			return;
		}
		$row = Translations::row( self::TYPE, $variation_id );
		if ( null === $row || null !== $row['source_lang'] ) {
			return;
		}
		// The CRUD writes the meta after the post save: the changes recorded since are synced now.
		Sync::on_save( $variation_id );
		$source_id = (int) wp_get_post_parent_id( $variation_id );
		self::run(
			static function () use ( $variation_id, $source_id ): void {
				foreach ( devorba_get_translations( $variation_id, self::TYPE ) as $lang => $target_var ) {
					if ( $target_var === $variation_id || ! get_post( $target_var ) ) {
						continue;
					}
					$target_parent = Translations::translation( 'post_product', $source_id, (string) $lang );
					if ( null === $target_parent ) {
						$target_parent = (int) wp_get_post_parent_id( $target_var );
					}
					// Saved through the CRUD only when attributes, order or status changed; the fields
					// Sync copied as meta reach the lookup row without another save.
					self::in_language(
						(string) $lang,
						static function () use ( $variation_id, $target_var, $source_id, $target_parent, $lang ): void {
							self::update( $variation_id, $target_var, $source_id, $target_parent, (string) $lang );
						}
					);
					Products::refresh_lookup( $target_var );
					// The prices of the product are synced at the end of the request, as WooCommerce does.
					wc_deferred_product_sync( $target_parent );
				}
			}
		);
	}

	/**
	 * before_delete_post (early): remember the products being deleted.
	 *
	 * @param int $post_id
	 */
	public static function before_delete( $post_id ): void {
		if ( 'product' === get_post_type( (int) $post_id ) ) {
			self::$deleting[ (int) $post_id ] = true;
		}
	}

	/**
	 * deleted_post.
	 *
	 * @param int $post_id
	 */
	public static function after_delete( $post_id ): void {
		unset( self::$deleting[ (int) $post_id ] );
	}

	/**
	 * before_delete_post: an original variation deleted for good takes its translations along
	 * (not when its whole product is being deleted: the translations of the product stay).
	 *
	 * @param int $post_id
	 */
	public static function on_delete( $post_id ): void {
		$post_id = (int) $post_id;
		if ( self::busy() || 'product_variation' !== get_post_type( $post_id ) ) {
			return;
		}
		$row = Translations::row( self::TYPE, $post_id );
		if ( null === $row || null !== $row['source_lang'] || isset( self::$deleting[ (int) wp_get_post_parent_id( $post_id ) ] ) ) {
			return;
		}
		self::run(
			static function () use ( $post_id ): void {
				$parents = array();
				foreach ( devorba_get_translations( $post_id, self::TYPE ) as $target_var ) {
					if ( $target_var !== $post_id && get_post( $target_var ) ) {
						$parents[] = (int) wp_get_post_parent_id( $target_var );
						wp_delete_post( $target_var, true );
					}
				}
				foreach ( array_unique( $parents ) as $parent ) {
					wc_deferred_product_sync( $parent );
				}
			}
		);
	}

	/* ------------------------------------------------------------ Writes ------------------------------------------------------------ */

	/**
	 * Create the translation of $source_var in $lang under $target_parent; its id or null.
	 */
	private static function create( int $source_var, int $source_parent, int $target_parent, string $lang ): ?int {
		$source = wc_get_product( $source_var );
		$row    = self::ensure_row( $source_var, $source_parent );
		if ( ! $source instanceof \WC_Product_Variation || null === $row || $target_parent <= 0 ) {
			return null;
		}
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $target_parent );
		$variation->set_props(
			array(
				'status'         => $source->get_status( 'edit' ),
				'menu_order'     => $source->get_menu_order( 'edit' ),
				'manage_stock'   => $source->get_manage_stock( 'edit' ),
				'stock_quantity' => $source->get_stock_quantity( 'edit' ),
				'stock_status'   => $source->get_stock_status( 'edit' ),
			)
		);
		$variation->set_attributes( self::mapped_attributes( $source, $source_parent, $target_parent, $lang ) );
		$id = (int) $variation->save();
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! Translations::set( self::TYPE, $id, $lang, (int) $row['group_id'], $row['lang'] ) ) {
			wp_delete_post( $id, true );
			return null;
		}
		self::copy_meta( $source_var, $id, $lang );
		Products::refresh( $id );
		return $id;
	}

	/**
	 * Copy the fields of a variation by their mode (ignore skipped), ids mapped by the
	 * devorba/duplicate/meta_value filter; the image is the attachment's translation when it has one.
	 * Attributes and stock are set through the CRUD.
	 */
	private static function copy_meta( int $source_var, int $target_var, string $lang ): void {
		foreach ( array_keys( (array) get_post_meta( $source_var ) ) as $key ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, 'attribute_' ) || '_stock' === $key || 'ignore' === FieldModes::mode( $key, $source_var ) ) {
				continue;
			}
			delete_post_meta( $target_var, $key );
			foreach ( (array) get_post_meta( $source_var, $key, false ) as $value ) {
				add_post_meta( $target_var, $key, wp_slash( Duplicator::filter_meta_value( $value, $key, $source_var, $target_var, $lang ) ) );
			}
		}
		$thumb = (int) get_post_meta( $source_var, '_thumbnail_id', true );
		if ( $thumb > 0 ) {
			$mapped = Duplicator::translated_post( $thumb, $lang );
			update_post_meta( $target_var, '_thumbnail_id', null !== $mapped ? $mapped : $thumb );
		}
	}

	/**
	 * Parent, order, status and attributes of $target_var follow $source_var; saved through the
	 * CRUD when something changed. Whether it changed.
	 */
	private static function update( int $source_var, int $target_var, int $source_parent, int $target_parent, string $lang ): bool {
		$source = wc_get_product( $source_var );
		$target = wc_get_product( $target_var );
		if ( ! $source instanceof \WC_Product_Variation || ! $target instanceof \WC_Product_Variation ) {
			return false;
		}
		if ( $target_parent > 0 && $target->get_parent_id( 'edit' ) !== $target_parent ) {
			$target->set_parent_id( $target_parent );
		}
		$status = $source->get_status( 'edit' );
		if ( 'trash' !== $status && $target->get_status( 'edit' ) !== $status ) {
			$target->set_status( $status );
		}
		if ( $target->get_menu_order( 'edit' ) !== $source->get_menu_order( 'edit' ) ) {
			$target->set_menu_order( $source->get_menu_order( 'edit' ) );
		}
		$attributes = self::mapped_attributes( $source, $source_parent, $target->get_parent_id( 'edit' ), $lang );
		$current    = $target->get_attributes( 'edit' );
		ksort( $attributes );
		ksort( $current );
		if ( $attributes !== $current ) {
			$target->set_attributes( $attributes );
		}
		if ( ! $target->get_changes() ) {
			return false;
		}
		$target->save();
		return true;
	}

	/**
	 * Attributes of $source mapped for its translation under $target_parent.
	 *
	 * @return string[]
	 */
	private static function mapped_attributes( \WC_Product_Variation $source, int $source_parent, int $target_parent, string $lang ): array {
		$out = array();
		foreach ( $source->get_attributes( 'edit' ) as $key => $value ) {
			list( $new_key, $new_value ) = Attributes::map_attribute( (string) $key, (string) $value, $source_parent, $target_parent, $lang );
			$out[ $new_key ]             = $new_value;
		}
		return $out;
	}

	/**
	 * Prices, stock status and attributes of a variable product recomputed from its variations,
	 * and its lookup row rebuilt.
	 */
	private static function sync_parent( int $product_id ): void {
		if ( $product_id <= 0 ) {
			return;
		}
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
		$product = wc_get_product( $product_id );
		if ( $product instanceof \WC_Product_Variable ) {
			\WC_Product_Variable::sync( $product );
			Products::refresh_lookup( $product_id );
		}
	}

	/* ------------------------------------------------------------ Reads ------------------------------------------------------------ */

	/**
	 * Variations of a product (trashed ones included), in menu order. Not language-filtered.
	 *
	 * @return int[]
	 */
	private static function children( int $product_id ): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status <> 'auto-draft' ORDER BY menu_order ASC, ID ASC",
				$product_id
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The existing translation of $source_var in $lang, or null (a stale record is dropped).
	 */
	private static function linked( int $source_var, string $lang ): ?int {
		$id = self::translated_variation( $source_var, $lang );
		if ( null === $id || $id === $source_var ) {
			return null;
		}
		if ( ! get_post( $id ) ) {
			Translations::remove( self::TYPE, $id );
			return null;
		}
		return $id;
	}

	/**
	 * Record of a variation, created in the language of its product when missing.
	 */
	private static function ensure_row( int $variation_id, int $parent ): ?array {
		$row = Translations::row( self::TYPE, $variation_id );
		if ( null === $row ) {
			$lang = devorba_get_element_language( $parent, 'post_product' );
			Translations::set( self::TYPE, $variation_id, null !== $lang ? $lang : devorba_default_language() );
			$row = Translations::row( self::TYPE, $variation_id );
		}
		return $row;
	}

	/**
	 * Id of the original (no source language) of a group, for one element type.
	 */
	private static function original( string $type, int $group_id ): ?int {
		foreach ( Translations::group( $group_id ) as $member ) {
			if ( $type === $member['type'] && null === $member['source'] ) {
				return (int) $member['id'];
			}
		}
		return null;
	}
}
