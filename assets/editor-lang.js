/**
 * DeVorbaWP: sends the language of the content being edited with every REST request of the
 * block editor (category panel, link search, reusable blocks, navigation, media library...),
 * so lists show that language and new terms and blocks are created in it.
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
} )( window.wp, window.devorbaEditorLang );
