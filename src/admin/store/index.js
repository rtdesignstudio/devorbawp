/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

/**
 * The config printed by DeVorba\Admin\App::config() as window.devorbaAdmin.
 *
 * @return {Object} Config (empty object when missing).
 */
export function getConfig() {
	return ( typeof window !== 'undefined' && window.devorbaAdmin ) || {};
}

/**
 * An active language of the config, by code.
 *
 * @param {string} code Language code.
 * @return {Object|undefined} { code, name, native, flag, isDefault, prefix }.
 */
export function getLanguage( code ) {
	return ( getConfig().languages || [] ).find(
		( language ) => language.code === code
	);
}

/**
 * Name of a language in its own language, or its code when it is not active.
 *
 * @param {string} code Language code.
 * @return {string} Native name.
 */
export function languageName( code ) {
	const language = getLanguage( code );
	return language ? language.native || language.name : code;
}

/**
 * URL of an admin page of the plugin: admin.php?page=$page&...$args.
 *
 * @param {string} page Page slug.
 * @param {Object} args Extra query arguments.
 * @return {string} URL.
 */
export function adminPage( page, args = {} ) {
	const query = new URLSearchParams( { page, ...args } );
	return `${ getConfig().adminUrl || '' }admin.php?${ query.toString() }`;
}

/**
 * GET a route of the plugin's REST namespace.
 *
 * @param {string} route Route, e.g. '/stats'.
 * @return {{data: *, error: Object|null, loading: boolean}} The response, the error or loading.
 */
export function useApi( route ) {
	const [ state, setState ] = useState( {
		data: null,
		error: null,
		loading: true,
	} );
	const path = `/${ getConfig().restNamespace || 'devorba/v1' }${ route }`;
	useEffect( () => {
		let live = true;
		setState( { data: null, error: null, loading: true } );
		apiFetch( { path } ).then(
			( data ) =>
				live && setState( { data, error: null, loading: false } ),
			( error ) =>
				live &&
				setState( { data: null, error: error || {}, loading: false } )
		);
		return () => {
			live = false;
		};
	}, [ path ] );
	return state;
}
