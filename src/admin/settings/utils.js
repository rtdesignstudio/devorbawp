/**
 * Helpers shared by the settings sections.
 */

/**
 * A copy of a map from the settings. PHP encodes an empty array as [], not {}: treat it as an
 * empty map.
 *
 * @param {*} value A map, [] or nothing.
 * @return {Object} A plain object.
 */
export function asMap( value ) {
	if ( ! value || Array.isArray( value ) || 'object' !== typeof value ) {
		return {};
	}
	return { ...value };
}

/**
 * JSON with the keys of every object sorted, so two values with the same content compare equal
 * whatever the order their keys were set in.
 *
 * @param {*} value Any JSON value.
 * @return {string} Canonical JSON.
 */
function canonical( value ) {
	if ( Array.isArray( value ) ) {
		return `[${ value.map( canonical ).join( ',' ) }]`;
	}
	if ( value && 'object' === typeof value ) {
		return `{${ Object.keys( value )
			.sort()
			.map(
				( key ) =>
					`${ JSON.stringify( key ) }:${ canonical( value[ key ] ) }`
			)
			.join( ',' ) }}`;
	}
	return JSON.stringify( value );
}

/**
 * Whether two drafts have the same content.
 *
 * @param {*} a A value.
 * @param {*} b Another value.
 * @return {boolean} Same content.
 */
export function sameValue( a, b ) {
	return canonical( a ) === canonical( b );
}

/**
 * Languages of the catalog by code.
 *
 * @param {Object} catalog The catalog of GET /settings.
 * @return {Object} code => { code, name, native, flag, ... }.
 */
export function catalogLanguages( catalog ) {
	const out = {};
	( ( catalog && catalog.languages ) || [] ).forEach( ( language ) => {
		out[ language.code ] = language;
	} );
	return out;
}

/**
 * Native name of a language of the catalog, or its code.
 *
 * @param {Object} languages catalogLanguages().
 * @param {string} code      Language code.
 * @return {string} Name.
 */
export function nativeName( languages, code ) {
	return languages[ code ] ? languages[ code ].native : code;
}

/**
 * Whether a field key pattern of the settings matches a key: `*` stands for any text, as
 * fnmatch() in SettingsCatalog::map_hit() (keys contain no other wildcard character).
 *
 * @param {string} pattern Pattern with `*`.
 * @param {string} key     Meta key.
 * @return {boolean} Matches.
 */
export function matchesPattern( pattern, key ) {
	const source = pattern
		.split( '*' )
		.map( ( part ) => part.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) )
		.join( '.*' );
	return new RegExp( `^${ source }$` ).test( key );
}
