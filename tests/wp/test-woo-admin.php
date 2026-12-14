<?php
/**
 * WooCommerce admin (spec §5.15): the copied fields of a translated product are read-only with a
 * note linking the original, the resync route of Settings → Advanced, and the duplicate command
 * creating the variations of a variable product.
 */

use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Upgrade;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-admin.php';

/**
 * The product data meta box of $post_id, as the product editor prints it.
 */
function devorba_test_woo_product_box( int $post_id ): string {
	if ( ! function_exists( 'wc_get_default_product_type_options' ) ) {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
	}
	if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
	}
	if ( ! class_exists( 'WC_Meta_Box_Product_Data' ) ) {
		require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-product-data.php';
	}
	$GLOBALS['post'] = get_post( $post_id );
	ob_start();
	try {
		\WC_Meta_Box_Product_Data::output( get_post( $post_id ) );
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
}

/**
 * The opening tag of the input named $name in $html, or ''.
 */
function devorba_test_woo_input( string $html, string $name ): string {
	return preg_match( '/<input[^>]*\bname="' . preg_quote( $name, '/' ) . '"[^>]*>/', $html, $m ) ? $m[0] : '';
}

function test_woo_translated_product_copy_fields_readonly() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ro = devorba_woo_simple( 'Cana admin', 'ro', array( 'sku' => 'ZZ-ADM', 'manage_stock' => true, 'stock_quantity' => 5 ) );
	list( , $en ) = devorba_woo_trio( $ro );

	$html = devorba_test_woo_product_box( $en );
	foreach ( array( '_regular_price', '_sale_price', '_sku', '_stock' ) as $name ) {
		$input = devorba_test_woo_input( $html, $name );
		devorba_assert( '' !== $input, "en: {$name} printed" );
		devorba_assert( false !== strpos( $input, ' readonly' ), "en: {$name} read-only" );
	}
	devorba_assert( false === strpos( devorba_test_woo_input( $html, '_purchase_note' ), ' readonly' ), 'en: a translated field stays editable' );
	devorba_assert( false !== strpos( $html, 'Edited in the original product' ), 'en: the note' );
	devorba_assert( false !== strpos( $html, esc_url( get_edit_post_link( $ro, 'url' ) ) ), 'en: the note links the original' );

	$html = devorba_test_woo_product_box( $ro );
	foreach ( array( '_regular_price', '_sku', '_stock' ) as $name ) {
		$input = devorba_test_woo_input( $html, $name );
		devorba_assert( '' !== $input && false === strpos( $input, ' readonly' ), "ro: {$name} editable" );
	}
	devorba_assert( false === strpos( $html, 'Edited in the original product' ), 'ro: no note' );
}

/**
 * The whole product data meta box of $post_id, through the callback the editor registers.
 */
function devorba_test_woo_full_box( int $post_id ): string {
	devorba_test_woo_product_box( $post_id ); // Loads WooCommerce's admin files.
	$GLOBALS['post'] = get_post( $post_id );
	ob_start();
	try {
		\DeVorba\Integrations\Woocommerce\Admin::output_box( get_post( $post_id ), array() );
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
}

function test_woo_translated_product_type_locked() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ro = devorba_woo_simple( 'Cana tip', 'ro', array( 'sku' => 'ZZ-TYPE' ) );
	list( , $en ) = devorba_woo_trio( $ro );

	$html   = devorba_test_woo_full_box( $en );
	$select = preg_match( '/<select[^>]*\bname="product-type"[^>]*>/', $html, $m ) ? $m[0] : '';
	devorba_assert( '' !== $select, 'en: the product type is printed' );
	devorba_assert( false !== strpos( $select, 'data-devorba-locked' ), 'en: the product type is locked' );
	foreach ( array( '_virtual', '_downloadable' ) as $name ) {
		devorba_assert( false !== strpos( devorba_test_woo_input( $html, $name ), 'data-devorba-locked' ), "en: {$name} is locked" );
	}
	$box = preg_match( '/<span class="product-data-wrapper type_box.*?<\/span>\s*<ul/s', $html, $m ) ? $m[0] : '';
	devorba_assert( false !== strpos( $box, 'Edited in the original product' ), 'en: the type box has the note' );
	devorba_assert( false !== strpos( $box, esc_url( get_edit_post_link( $ro, 'url' ) ) ), 'en: linking the original' );
	devorba_assert( false !== strpos( devorba_test_woo_input( $html, '_regular_price' ), ' readonly' ), 'en: the panels are still locked' );

	$html   = devorba_test_woo_full_box( $ro );
	$select = preg_match( '/<select[^>]*\bname="product-type"[^>]*>/', $html, $m ) ? $m[0] : '';
	devorba_assert( '' !== $select && false === strpos( $select, 'data-devorba-locked' ), 'ro: the product type is editable' );
	devorba_assert( false === strpos( devorba_test_woo_input( $html, '_virtual' ), 'data-devorba-locked' ), 'ro: virtual is editable' );
}

/**
 * The locked fields look disabled (greyed, cursor not-allowed, aria-disabled) like WordPress's
 * disabled fields, but have no disabled attribute: the form still posts them.
 */
function test_woo_locked_fields_look_disabled() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ro = devorba_woo_simple( 'Cana gri', 'ro', array( 'sku' => 'ZZ-GREY' ) );
	list( , $en ) = devorba_woo_trio( $ro );

	$html   = devorba_test_woo_full_box( $en );
	$fields = array(
		'product-type'   => preg_match( '/<select[^>]*\bname="product-type"[^>]*>/', $html, $m ) ? $m[0] : '',
		'_virtual'       => devorba_test_woo_input( $html, '_virtual' ),
		'_downloadable'  => devorba_test_woo_input( $html, '_downloadable' ),
		'_regular_price' => devorba_test_woo_input( $html, '_regular_price' ),
	);
	foreach ( $fields as $name => $tag ) {
		devorba_assert( '' !== $tag, "en: {$name} is printed" );
		devorba_assert( false !== strpos( $tag, 'aria-disabled="true"' ), "en: {$name} is aria-disabled" );
		devorba_assert( ! preg_match( '/\sdisabled(=|\s|>)/', $tag ), "en: {$name} has no disabled attribute (still posted)" );
	}

	$css = \DeVorba\Integrations\Woocommerce\Admin::locked_css();
	foreach ( array( 'select[data-devorba-locked]', 'input[type=checkbox][data-devorba-locked]', 'input[data-devorba-locked]', 'textarea[data-devorba-locked]' ) as $selector ) {
		devorba_assert( false !== strpos( $css, $selector ), "the style covers {$selector}" );
	}
	devorba_assert( false !== strpos( $css, 'cursor:not-allowed' ), 'cursor not-allowed' );
	devorba_assert( false !== strpos( $css, 'rgba(44,51,56,.5)' ), 'greyed text, as WordPress\'s disabled fields' );
	devorba_assert( false !== strpos( $css, 'rgba(220,220,222,.75)' ), 'greyed border, as WordPress\'s disabled fields' );
	devorba_assert( false !== strpos( $css, 'label:has(' ), 'the label of a locked box is greyed too' );

	// The editor of the translation prints the style.
	set_current_screen( 'product' );
	$GLOBALS['post'] = get_post( $en );
	$_GET['post']    = $en;
	try {
		\DeVorba\Integrations\Woocommerce\Admin::enqueue( 'post.php' );
		$after = (array) wp_styles()->get_data( 'devorba-woo-admin-product', 'after' );
		devorba_assert( in_array( $css, $after, true ), 'the editor of the translation prints the style' );
	} finally {
		unset( $_GET['post'] );
	}
}

function test_woo_translated_product_type_follows_original_on_save() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ro = devorba_woo_simple( 'Cana salvata', 'ro', array( 'sku' => 'ZZ-SAVE', 'virtual' => true ) );
	list( , $en ) = devorba_woo_trio( $ro );
	devorba_test_woo_product_box( $en ); // Loads WooCommerce's admin files.
	// As WC_Admin_Meta_Boxes hooks it in the admin.
	if ( ! has_action( 'woocommerce_process_product_meta', 'WC_Meta_Box_Product_Data::save' ) ) {
		add_action( 'woocommerce_process_product_meta', 'WC_Meta_Box_Product_Data::save', 10, 2 );
	}
	$saved = $_POST;
	try {
		// A form sent without the script (or changed by hand): another type and flags.
		$_POST = array(
			'product-type'  => 'grouped',
			'_downloadable' => 'on',
		);
		do_action( 'woocommerce_process_product_meta', $en, get_post( $en ) );
	} finally {
		$_POST = $saved;
	}
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $en );
	$product = wc_get_product( $en );
	devorba_assert_eq( $product->get_type(), 'simple', 'the translation keeps the type of the original' );
	devorba_assert( $product->is_virtual(), 'and its Virtual flag' );
	devorba_assert( ! $product->is_downloadable(), 'and its Downloadable flag' );
}

function test_woo_readonly_inert_with_one_language() {
	devorba_test_langs( array( 'ro' ) );
	devorba_admin_user( 'administrator' );
	$ro   = devorba_woo_simple( 'Cana singura', 'ro', array( 'sku' => 'ZZ-ONE' ) );
	$html = devorba_test_woo_product_box( $ro );
	devorba_assert( false === strpos( devorba_test_woo_input( $html, '_sku' ), ' readonly' ), 'one language: editable' );
}

function test_woo_resync_rest_permissions() {
	devorba_test_langs();
	delete_option( Upgrade::RESYNC_CURSOR );
	devorba_admin_user( 'editor' );
	$request = new \WP_REST_Request( 'POST', '/devorba/v1/woo/resync' );
	devorba_assert_eq( rest_do_request( $request )->get_status(), 403, 'an editor is refused' );

	devorba_admin_user( 'administrator' );
	$request = new \WP_REST_Request( 'POST', '/devorba/v1/woo/resync' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'start' => true ) ) );
	$response = rest_do_request( $request );
	devorba_assert_eq( $response->get_status(), 200, 'an administrator may' );
	$data = $response->get_data();
	devorba_assert( isset( $data['done'], $data['remaining'] ), 'answers done and remaining' );
}

function test_woo_settings_say_woocommerce_active() {
	devorba_admin_user( 'administrator' );
	$data = rest_do_request( new \WP_REST_Request( 'GET', '/devorba/v1/settings' ) )->get_data();
	devorba_assert_eq( $data['catalog']['woocommerce'] ?? null, true, 'catalog.woocommerce' );
	devorba_assert_eq( $data['catalog']['woocommerceResume'] ?? null, Upgrade::resync_unfinished(), 'catalog.woocommerceResume' );
	update_option( Upgrade::RESYNC_CURSOR, 5, false );
	$data = rest_do_request( new \WP_REST_Request( 'GET', '/devorba/v1/settings' ) )->get_data();
	devorba_assert_eq( $data['catalog']['woocommerceResume'] ?? null, true, 'an unfinished resync is reported' );
}

function test_woo_cli_duplicate_variable() {
	devorba_test_langs();
	$ro = devorba_woo_variable(
		'Tricou cli',
		'ro',
		array(
			array( 'attributes' => array( 'Marime' => 'S' ) ),
			array( 'attributes' => array( 'Marime' => 'M' ) ),
		)
	);
	$out = \WP_CLI::runcommand(
		'devorba duplicate ' . $ro . ' --lang=en',
		array(
			'launch'     => false,
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	devorba_assert_eq( $out->return_code, 0, 'command succeeded: ' . $out->stderr );
	$en = Translations::translation( 'post_product', $ro, 'en' );
	devorba_assert( null !== $en && $en !== $ro, 'en product created' );
	devorba_assert_eq( wc_get_product( $en )->get_type(), 'variable', 'en is variable' );
	devorba_assert_eq( count( wc_get_product( $en )->get_children() ), 2, 'en has the variations' );
}
