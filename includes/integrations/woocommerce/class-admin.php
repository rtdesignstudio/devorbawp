<?php
/**
 * WooCommerce admin (spec §5.15).
 *
 * - In the editor of a translated product, the fields copied from the original ("copy" mode:
 *   prices, SKU, GTIN, stock settings, dimensions…) and the stock (kept by Stock) are read-only,
 *   with the note "Edited in the original product." and a link to it: a change made there would
 *   be lost at the next sync. The product data panels are printed between the actions
 *   woocommerce_product_write_panel_tabs and woocommerce_product_data_panels; their HTML is
 *   buffered and the fields marked. The variations, loaded later by AJAX, are marked by
 *   assets/woo-admin-product.js, which also keeps the locked checkboxes and selects unchanged.
 * - The product type and the Virtual / Downloadable boxes, printed above the panels, are locked
 *   the same way (the whole meta box is buffered, output_box()), with the note; a form sent with
 *   other values anyway keeps the original's (keep_original_type()).
 * - The resync route of Settings → Advanced: POST devorba/v1/woo/resync.
 * - The notice of the 0.6.x stock alignment (Upgrade).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\FieldModes;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Admin {

	const SCRIPT = 'devorba-woo-admin-product';

	/**
	 * Original of the product whose panels are being buffered (0: not buffering).
	 *
	 * @var int
	 */
	private static $buffering = 0;

	/**
	 * Whether each meta key (of an original: "id|key") is locked, looked up in this request.
	 *
	 * @var array<string,bool>
	 */
	private static $locked = array();

	/**
	 * The callback WooCommerce registered for the product data meta box.
	 *
	 * @var callable|null
	 */
	private static $box_callback = null;

	/**
	 * Meta box id of the product data box.
	 */
	const BOX_ID = 'woocommerce-product-data';

	/**
	 * Fields of the type box that follow the original: the product type, then the flags whose
	 * meta key is locked (copy mode).
	 */
	const TYPE_FLAGS = array( '_virtual' => 'is_virtual', '_downloadable' => 'is_downloadable' );

	public static function init(): void {
		add_action( 'woocommerce_product_write_panel_tabs', array( __CLASS__, 'start_panels' ), PHP_INT_MAX );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'end_panels' ), PHP_INT_MIN );
		foreach ( array( 'woocommerce_product_options_pricing', 'woocommerce_product_options_sku', 'woocommerce_product_options_stock_fields', 'woocommerce_product_options_dimensions' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'note' ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'wrap_box' ), PHP_INT_MAX );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'keep_original_type' ), 1, 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_notices', array( Upgrade::class, 'notice' ) );
		add_action( 'admin_post_' . Upgrade::DISMISS_ACTION, array( Upgrade::class, 'dismiss_notice' ) );
	}

	/**
	 * Original of a translated product, or null (an original, no language, one language).
	 */
	public static function original_of( int $product_id ): ?int {
		if ( $product_id <= 0 || ! Module::active() || 'product' !== get_post_type( $product_id ) ) {
			return null;
		}
		$row = Translations::row( 'post_product', $product_id );
		if ( null === $row || null === $row['source_lang'] ) {
			return null;
		}
		foreach ( Translations::group( (int) $row['group_id'] ) as $member ) {
			if ( 'post_product' === $member['type'] && null === $member['source'] && (int) $member['id'] !== $product_id ) {
				return (int) $member['id'];
			}
		}
		return null;
	}

	/**
	 * Whether the field $meta_key of a translation of $original_id is edited in the original only.
	 */
	public static function is_locked( string $meta_key, int $original_id ): bool {
		if ( '_stock' === $meta_key || 'product-type' === $meta_key ) {
			return true;
		}
		if ( '' === $meta_key || '_' !== $meta_key[0] ) {
			return false;
		}
		$memo = $original_id . '|' . $meta_key;
		if ( ! isset( self::$locked[ $memo ] ) ) {
			self::$locked[ $memo ] = 'copy' === FieldModes::mode( $meta_key, $original_id );
		}
		return self::$locked[ $memo ];
	}

	/**
	 * The product being edited (the product data meta box sets $thepostid).
	 */
	private static function current_product(): int {
		global $thepostid, $post;
		if ( ! empty( $thepostid ) ) {
			return (int) $thepostid;
		}
		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}

	/* ------------------------------------------------------------ Product data panels ------------------------------------------------------------ */

	/**
	 * woocommerce_product_write_panel_tabs (last thing printed before the panels): buffer the
	 * panels of a translated product.
	 */
	public static function start_panels(): void {
		$original = self::original_of( self::current_product() );
		if ( null === $original || self::$buffering ) {
			return;
		}
		self::$buffering = $original;
		ob_start();
	}

	/**
	 * woocommerce_product_data_panels (first): print the buffered panels with the copied fields
	 * marked read-only.
	 */
	public static function end_panels(): void {
		if ( ! self::$buffering ) {
			return;
		}
		$original        = self::$buffering;
		self::$buffering = 0;
		echo self::lock_fields( (string) ob_get_clean(), $original ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's own escaped HTML, attributes added.
	}

	/**
	 * Mark the form fields of $html whose name is a field edited in the original: all get
	 * data-devorba-locked (the disabled look, locked_css()) and aria-disabled; text fields get
	 * readonly; checkboxes and selects (readonly does not apply) are kept unchanged by the script.
	 */
	public static function lock_fields( string $html, int $original_id ): string {
		return (string) preg_replace_callback(
			'/<(input|select|textarea)\b([^>]*)>/i',
			static function ( array $m ) use ( $original_id ): string {
				if ( ! preg_match( '/(?<![\w-])name=(["\'])([^"\']*)\1/', $m[2], $name ) || ! self::is_locked( $name[2], $original_id ) ) {
					return $m[0];
				}
				$tag    = strtolower( $m[1] );
				$toggle = 'select' === $tag || ( 'input' === $tag && preg_match( '/\btype=(["\'])(checkbox|radio)\1/i', $m[2] ) );
				if ( 'input' === $tag && preg_match( '/\btype=(["\'])hidden\1/i', $m[2] ) ) {
					return $m[0];
				}
				// Never disabled: WooCommerce's save must still get the value.
				$add = ( $toggle ? '' : ' readonly="readonly"' ) . ' data-devorba-locked="1" aria-disabled="true"';
				return '<' . $m[1] . $add . $m[2] . '>';
			},
			$html
		);
	}

	/* ------------------------------------------------------------ Type box ------------------------------------------------------------ */

	/**
	 * add_meta_boxes_product (after WooCommerce added its boxes): the product data box of a
	 * translated product is printed through output_box().
	 *
	 * @param mixed $post
	 */
	public static function wrap_box( $post ): void {
		global $wp_meta_boxes;
		if ( ! $post instanceof \WP_Post || null === self::original_of( (int) $post->ID ) || empty( $wp_meta_boxes['product'] ) ) {
			return;
		}
		foreach ( $wp_meta_boxes['product'] as $context => $priorities ) {
			foreach ( (array) $priorities as $priority => $boxes ) {
				if ( isset( $boxes[ self::BOX_ID ]['callback'] ) && array( __CLASS__, 'output_box' ) !== $boxes[ self::BOX_ID ]['callback'] ) {
					self::$box_callback = $boxes[ self::BOX_ID ]['callback'];
					$wp_meta_boxes['product'][ $context ][ $priority ][ self::BOX_ID ]['callback'] = array( __CLASS__, 'output_box' );
				}
			}
		}
	}

	/**
	 * The product data meta box with, for a translated product, the product type and the
	 * Virtual / Downloadable boxes locked and the note in the type box.
	 *
	 * @param mixed $post
	 * @param mixed $box
	 */
	public static function output_box( $post, $box = array() ): void {
		$callback = is_callable( self::$box_callback ) ? self::$box_callback : array( 'WC_Meta_Box_Product_Data', 'output' );
		$original = $post instanceof \WP_Post ? self::original_of( (int) $post->ID ) : null;
		if ( null === $original ) {
			call_user_func( $callback, $post, $box );
			return;
		}
		ob_start();
		try {
			call_user_func( $callback, $post, $box );
		} finally {
			$html = (string) ob_get_clean();
		}
		echo self::lock_type_box( $html, $original ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's own escaped HTML, attributes and an escaped note added.
	}

	/**
	 * Lock the fields of the type box (before the tabs) of the product data box HTML and add the note.
	 */
	public static function lock_type_box( string $html, int $original_id ): string {
		$start = strpos( $html, 'type_box' );
		$end   = false !== $start ? strpos( $html, '<ul class="product_data_tabs', $start ) : false;
		if ( false === $start || false === $end ) {
			return $html;
		}
		$start = (int) strrpos( substr( $html, 0, $start ), '<' );
		$box   = self::lock_fields( substr( $html, $start, $end - $start ), $original_id );
		$close = strrpos( $box, '</span>' );
		if ( false !== $close ) {
			$note = ' <span class="devorba-woo-locked-note description">' . esc_html__( 'Edited in the original product.', 'devorba' )
				. ' <a href="' . esc_url( (string) get_edit_post_link( $original_id, 'url' ) ) . '">' . esc_html__( 'Open the original', 'devorba' ) . '</a></span>';
			$box  = substr( $box, 0, $close ) . $note . substr( $box, $close );
		}
		return substr( $html, 0, $start ) . $box . substr( $html, $end );
	}

	/**
	 * woocommerce_process_product_meta (before WooCommerce saves the form): the product type and
	 * the locked Virtual / Downloadable flags of a translation stay the original's, whatever the
	 * form sent.
	 *
	 * @param mixed $post_id
	 */
	public static function keep_original_type( $post_id ): void {
		$original_id = self::original_of( (int) $post_id );
		$original    = null !== $original_id ? wc_get_product( $original_id ) : null;
		if ( ! $original instanceof \WC_Product ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by WooCommerce before this action.
		$_POST['product-type'] = $original->get_type();
		foreach ( self::TYPE_FLAGS as $key => $method ) {
			if ( ! self::is_locked( $key, $original_id ) ) {
				continue;
			}
			if ( $original->$method() ) {
				$_POST[ $key ] = 'on';
			} else {
				unset( $_POST[ $key ] );
			}
		}
		// phpcs:enable
	}

	/**
	 * woocommerce_product_options_*: the note under a group of copied fields.
	 */
	public static function note(): void {
		if ( ! self::$buffering ) {
			return;
		}
		echo self::note_html( self::$buffering ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in note_html().
	}

	public static function note_html( int $original_id ): string {
		return '<p class="form-field devorba-woo-locked-note"><span class="description">'
			. esc_html__( 'Edited in the original product.', 'devorba' )
			. ' <a href="' . esc_url( (string) get_edit_post_link( $original_id, 'url' ) ) . '">' . esc_html__( 'Open the original', 'devorba' ) . '</a>'
			. '</span></p>';
	}

	/**
	 * Style of the locked fields: WordPress's own look for disabled fields (forms.css: greyed
	 * text and border, faded check mark), with the not-allowed cursor. The fields are not
	 * disabled (the form must still post them): the look comes from data-devorba-locked. The
	 * label of a locked box is greyed in a rule of its own (browsers without :has() skip it).
	 */
	public static function locked_css(): string {
		$box = '#woocommerce-product-data ';
		return $box . 'input[data-devorba-locked],' . $box . 'select[data-devorba-locked],' . $box . 'textarea[data-devorba-locked]'
			. '{background-color:rgba(255,255,255,.5);border-color:rgba(220,220,222,.75);box-shadow:inset 0 1px 2px rgba(0,0,0,.04);color:rgba(44,51,56,.5);cursor:not-allowed}'
			. $box . 'input[type=checkbox][data-devorba-locked]:checked::before,' . $box . 'input[type=radio][data-devorba-locked]:checked::before{opacity:.7}'
			. $box . 'label:has(> input[data-devorba-locked]){color:rgba(44,51,56,.5);cursor:not-allowed}';
	}

	/**
	 * admin_enqueue_scripts: on the editor of a translated product, the script that marks the
	 * variations and keeps the locked checkboxes and selects unchanged.
	 *
	 * @param mixed $hook_suffix
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( 'post.php' !== $hook_suffix ) {
			return;
		}
		$original = self::original_of( self::current_product() );
		if ( null === $original ) {
			return;
		}
		$keys = array();
		foreach ( array_keys( (array) get_post_meta( $original ) ) as $key ) {
			if ( self::is_locked( (string) $key, $original ) ) {
				$keys[] = (string) $key;
			}
		}
		if ( ! in_array( '_stock', $keys, true ) ) {
			$keys[] = '_stock';
		}
		wp_enqueue_script( self::SCRIPT, DEVORBA_URL . 'assets/woo-admin-product.js', array( 'jquery' ), DEVORBA_VERSION, true );
		wp_register_style( self::SCRIPT, false, array(), DEVORBA_VERSION );
		wp_enqueue_style( self::SCRIPT );
		wp_add_inline_style( self::SCRIPT, self::locked_css() );
		wp_add_inline_script(
			self::SCRIPT,
			'window.devorbaWooLocked = ' . wp_json_encode(
				array(
					'keys' => $keys,
					'note' => self::note_html( $original ),
				)
			) . ';',
			'before'
		);
	}

	/* ------------------------------------------------------------ Resync route ------------------------------------------------------------ */

	public static function register_routes(): void {
		register_rest_route(
			\DeVorba\Admin\Rest::NS,
			'/woo/resync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'resync' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					// From the first product (a new run), not from where the previous one stopped.
					'start' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'batch' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 200,
						'default' => 50,
					),
				),
			)
		);
	}

	public static function resync( \WP_REST_Request $request ): \WP_REST_Response {
		// The restart happens under the resync lock: "Start again" in a second tab does not move
		// the cursor of a resync in progress (the answer is "busy").
		return rest_ensure_response( Upgrade::resync_all( (int) $request->get_param( 'batch' ), (bool) $request->get_param( 'start' ) ) );
	}
}
