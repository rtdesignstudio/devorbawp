/**
 * DeVorbaWP: sends the page language with the Store API requests of the WooCommerce Cart and
 * Checkout blocks (/wp-json/wc/store/...), whose URLs carry no language prefix, so product names,
 * links, shipping and payment texts come back in the language of the page.
 * A header is used instead of a query argument so the preloaded responses still match.
 */
( function ( wp, settings ) {
	if ( ! wp || ! wp.apiFetch || ! settings || ! settings.lang ) {
		return;
	}
	wp.apiFetch.use( function ( options, next ) {
		var headers = Object.assign( {}, options.headers || {} );
		if ( ! headers[ settings.header ] ) {
			headers[ settings.header ] = settings.lang;
		}
		return next( Object.assign( {}, options, { headers: headers } ) );
	} );
} )( window.wp, window.devorbaStoreApi );
