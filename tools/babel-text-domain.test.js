/**
 * External dependencies
 */
// eslint-disable-next-line import/no-extraneous-dependencies -- Babel comes with @wordpress/scripts.
const { transformSync } = require( '@babel/core' );

/**
 * Internal dependencies
 */
const textDomain = require( './babel-text-domain' );

function remap( code ) {
	return transformSync( code, {
		babelrc: false,
		configFile: false,
		plugins: [ [ textDomain, { domain: 'devorba' } ] ],
	} ).code;
}

describe( 'babel-text-domain', () => {
	it( 'adds the domain to calls that use the default one', () => {
		const out = remap(
			[
				'import { __, _x, _n, _nx } from "@wordpress/i18n";',
				'__( "Actions" );',
				'_x( "Filter", "verb" );',
				'_n( "%d Item", "%d Items", n );',
				'_nx( "%d row", "%d rows", n, "noun" );',
			].join( '\n' )
		);
		expect( out ).toContain( '__("Actions", "devorba")' );
		expect( out ).toContain( '_x("Filter", "verb", "devorba")' );
		expect( out ).toContain( '_n("%d Item", "%d Items", n, "devorba")' );
		expect( out ).toContain(
			'_nx("%d row", "%d rows", n, "noun", "devorba")'
		);
	} );

	it( 'replaces an explicit domain and follows renamed imports', () => {
		const out = remap(
			[
				'import { __ as __2, _x as tx } from "@wordpress/i18n";',
				'__2( "Search", "default" );',
				'tx( "Sort", "verb", "default" );',
			].join( '\n' )
		);
		expect( out ).toContain( '__2("Search", "devorba")' );
		expect( out ).toContain( 'tx("Sort", "verb", "devorba")' );
	} );

	it( 'leaves other functions and other modules alone', () => {
		const out = remap(
			[
				'import { sprintf } from "@wordpress/i18n";',
				'import { __ } from "./not-i18n";',
				'function _x( a ) { return a; }',
				'sprintf( "%s", "a" );',
				'__( "Mine" );',
				'_x( "Local" );',
			].join( '\n' )
		);
		expect( out ).toContain( 'sprintf("%s", "a")' );
		expect( out ).toContain( '__("Mine")' );
		expect( out ).toContain( '_x("Local")' );
		expect( out ).not.toContain( 'devorba' );
	} );

	it( 'requires a domain', () => {
		expect( () =>
			transformSync( 'x();', {
				babelrc: false,
				configFile: false,
				plugins: [ textDomain ],
			} )
		).toThrow( /domain/ );
	} );
} );
