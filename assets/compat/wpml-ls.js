/* WPML-compatible dropdown switcher: keeps the "#" toggle from jumping to the top and opens the menu on tap. */
( function () {
	'use strict';
	var TOGGLE = '.wpml-ls-legacy-dropdown .wpml-ls-item-toggle';
	function setOpen( item, open ) {
		var toggle = item.querySelector( '.wpml-ls-item-toggle' );
		item.classList.toggle( 'is-open', open );
		if ( toggle && toggle.hasAttribute( 'aria-expanded' ) ) {
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}
	}
	function closeAll( except ) {
		var items = document.querySelectorAll( '.wpml-ls-legacy-dropdown .is-open' );
		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ] !== except ) {
				setOpen( items[ i ], false );
			}
		}
	}
	document.addEventListener( 'click', function ( e ) {
		var toggle = e.target.closest ? e.target.closest( TOGGLE ) : null;
		if ( ! toggle ) {
			closeAll( null );
			return;
		}
		e.preventDefault();
		var item = toggle.parentNode;
		closeAll( item );
		setOpen( item, ! item.classList.contains( 'is-open' ) );
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeAll( null );
		}
	} );
}() );
