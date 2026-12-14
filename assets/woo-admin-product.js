/**
 * Editor of a translated WooCommerce product (DeVorba\Integrations\Woocommerce\Admin): the fields
 * copied from the original are edited there only.
 * - The checkboxes and selects marked data-devorba-locked (readonly does not apply to them) keep
 *   their value. Locked fields look disabled (aria-disabled, greyed) but are never disabled, so
 *   the form still posts them.
 * - The variations, loaded later, get the same marks and the note linking the original.
 * window.devorbaWooLocked: { keys: meta keys edited in the original, note: HTML of the note }.
 */
( function ( $ ) {
	var config = window.devorbaWooLocked;
	if ( ! config || ! $ ) {
		return;
	}

	// Variation fields are named variable{meta key}[index], e.g. variable_regular_price[0].
	function variationKey( name ) {
		var match = /^variable(_[a-z0-9_]+)\[\d+\]$/.exec( name || '' );
		return match ? match[ 1 ] : null;
	}

	function lockVariations( $root ) {
		$root.find( 'input, select, textarea' ).each( function () {
			var key = variationKey( this.name );
			if ( ! key || config.keys.indexOf( key ) < 0 || 'hidden' === this.type ) {
				return;
			}
			// Never disabled: the form must still post the value.
			this.setAttribute( 'data-devorba-locked', '1' );
			this.setAttribute( 'aria-disabled', 'true' );
			if ( 'SELECT' !== this.tagName && 'checkbox' !== this.type && 'radio' !== this.type ) {
				this.readOnly = true;
			}
		} );
		$root.find( '.woocommerce_variation' ).each( function () {
			var $data = $( this ).find( '.woocommerce_variable_attributes' ).first();
			if ( $data.length && ! $data.children( '.devorba-woo-locked-note' ).length ) {
				$data.prepend( config.note );
			}
		} );
	}

	$( function () {
		var $box = $( '#woocommerce-product-data' );
		$box.on( 'click', 'input[data-devorba-locked]', function ( event ) {
			if ( 'checkbox' === this.type || 'radio' === this.type ) {
				event.preventDefault();
			}
		} );
		$box.on( 'mousedown keydown', 'select[data-devorba-locked]', function ( event ) {
			// Tab moves on; anything else would open or change the list.
			if ( 'keydown' !== event.type || 9 !== event.keyCode ) {
				event.preventDefault();
			}
		} );
		$box.on( 'woocommerce_variations_loaded woocommerce_variations_added', function () {
			lockVariations( $box );
		} );
		lockVariations( $box );
	} );
} )( window.jQuery );
