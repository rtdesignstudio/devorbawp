/**
 * DeVorbaWP language switcher, dropdown that opens on hover (.devorba-switcher--hover).
 *
 * The switcher is a <details>, so a click or a tap on its button still opens and closes it (and it
 * works without this script). This adds: opening while the mouse is over it, closing shortly after
 * the mouse leaves; opening when the keyboard focus enters it, closing when the focus leaves it;
 * Escape closes it and returns the focus to the button; aria-expanded follows the state.
 */
( function () {
	'use strict';

	const CLOSE_DELAY = 300;

	function setup( nav ) {
		const details = nav.querySelector( 'details' );
		const summary = details && details.querySelector( 'summary' );
		let timer = null;
		let openedByPointer = false;
		if ( ! summary || nav.getAttribute( 'data-devorba-ready' ) ) {
			return;
		}
		nav.setAttribute( 'data-devorba-ready', '1' );

		function sync() {
			summary.setAttribute(
				'aria-expanded',
				details.open ? 'true' : 'false'
			);
		}
		function open() {
			clearTimeout( timer );
			details.open = true;
		}
		function close() {
			clearTimeout( timer );
			openedByPointer = false;
			details.open = false;
		}

		details.addEventListener( 'toggle', sync );
		sync();

		// The mouse (touch screens have no hover: a tap uses the <details> itself).
		nav.addEventListener( 'pointerenter', function ( event ) {
			if ( 'mouse' !== event.pointerType ) {
				return;
			}
			if ( ! details.open ) {
				openedByPointer = true;
			}
			open();
		} );
		// Whether the keyboard is working in it (then the mouse leaving does not close it).
		function keyboardInside() {
			try {
				return !! nav.querySelector( ':focus-visible' );
			} catch ( error ) {
				return nav.contains( nav.ownerDocument.activeElement );
			}
		}
		nav.addEventListener( 'pointerleave', function ( event ) {
			if ( 'mouse' !== event.pointerType || keyboardInside() ) {
				return;
			}
			clearTimeout( timer );
			timer = setTimeout( close, CLOSE_DELAY );
		} );
		// A click on the button of a menu the mouse has just opened keeps it open (the
		// <details> would close it); the next click closes it. Keyboard "clicks" toggle.
		summary.addEventListener( 'click', function ( event ) {
			if ( openedByPointer && event.detail > 0 ) {
				event.preventDefault();
				openedByPointer = false;
			}
		} );

		// The keyboard (focus from a click or a tap is left to the <details>, which toggles).
		nav.addEventListener( 'focusin', function ( event ) {
			let keyboard = true;
			try {
				keyboard = event.target.matches( ':focus-visible' );
			} catch ( error ) {}
			if ( keyboard ) {
				open();
			}
		} );
		nav.addEventListener( 'focusout', function ( event ) {
			if (
				! event.relatedTarget ||
				! nav.contains( event.relatedTarget )
			) {
				close();
			}
		} );
		nav.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && details.open ) {
				event.preventDefault();
				close();
				summary.focus();
				// Focusing the button would open it again.
				close();
			}
		} );
	}

	/**
	 * Set up the hover switchers in $root (itself included). setup() marks each one, so a
	 * switcher is never set up twice.
	 *
	 * @param {Element|Document} root Where to look.
	 */
	function init( root ) {
		if ( root.matches && root.matches( '.devorba-switcher--hover' ) ) {
			setup( root );
		}
		if ( ! root.querySelectorAll ) {
			return;
		}
		const navs = root.querySelectorAll( '.devorba-switcher--hover' );
		for ( let i = 0; i < navs.length; i++ ) {
			setup( navs[ i ] );
		}
	}

	function start() {
		init( document );
		// Switchers added later (AJAX, page builders, popups).
		if ( 'function' === typeof window.MutationObserver ) {
			new window.MutationObserver( function ( mutations ) {
				for ( let i = 0; i < mutations.length; i++ ) {
					const added = mutations[ i ].addedNodes;
					for ( let j = 0; j < added.length; j++ ) {
						if ( 1 === added[ j ].nodeType ) {
							init( added[ j ] );
						}
					}
				}
			} ).observe( document.documentElement, {
				childList: true,
				subtree: true,
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
