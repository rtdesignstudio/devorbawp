/**
 * State of the Strings screen: the URL contract, the target languages and the numbers derived
 * from GET /strings/sources.
 *
 * URL (admin.php?page=devorba-strings&...):
 * - source  source id (theme:…, wordpress:…, plugin:…, mu-plugin:…, other:…); none = all sources
 * - status  all (default, left out) | untranslated | translated | unsafe (with a translation that is
 *           not shown on the site, see formatStatus())
 * - lang    language the status and the progress refer to; none = the first language with
 *           untranslated strings, written back once the sources are known
 * - s       search in originals and translations
 * - p       page of 50, from 1 (left out on the first page)
 * - id      string open in the editor panel
 * - new     1 = only the strings found by the last scan
 * - where   front (default, left out): strings shown on the site | admin: admin-only strings
 *           (found only in admin code, or marked so; left out of the source numbers) | all
 */

/**
 * Internal dependencies
 */
import { getConfig } from '../store';

export const PER_PAGE = 50;

/**
 * Page sizes offered in the Display panel (the server serves any of them).
 */
export const PER_PAGE_SIZES = [ 10, 20, 50, 100 ];

/**
 * The list's view before any change in the Display panel: a table with the original (title), its
 * context and location (description) and the translation flags.
 */
export const DEFAULT_LAYOUT = {
	type: 'table',
	fields: [ 'flags' ],
	titleField: 'value',
	descriptionField: 'meta',
	showTitle: true,
	showDescription: true,
	layout: { density: 'balanced' },
};

export const STATUSES = [ 'all', 'untranslated', 'translated', 'unsafe' ];

export const WHERES = [ 'front', 'admin', 'all' ];

/**
 * Longest search the REST API accepts.
 */
export const MAX_SEARCH = 190;

/**
 * The screen state in a query string.
 *
 * @param {string} search location.search.
 * @return {Object} { where, source, status, lang, s, p, id, isNew }.
 */
export function readQuery( search = window.location.search ) {
	const query = new URLSearchParams( search );
	const status = query.get( 'status' );
	const where = query.get( 'where' );
	return {
		where: WHERES.includes( where ) ? where : 'front',
		source: query.get( 'source' ) || '',
		status: STATUSES.includes( status ) ? status : 'all',
		lang: ( query.get( 'lang' ) || '' ).toLowerCase(),
		s: ( query.get( 's' ) || '' ).slice( 0, MAX_SEARCH ),
		p: Math.max( 1, parseInt( query.get( 'p' ), 10 ) || 1 ),
		id: Math.max( 0, parseInt( query.get( 'id' ), 10 ) || 0 ),
		isNew: '1' === query.get( 'new' ),
	};
}

/**
 * Point the address bar at a state: a new history entry ($push, for a filter or a page, so Back
 * returns to the previous place) or the current one replaced (typing, the open string).
 *
 * @param {Object}  state Screen state.
 * @param {boolean} push  Add a history entry.
 */
export function writeQuery( state, push = false ) {
	const url = new URL( window.location.href );
	const set = ( key, value ) => {
		if ( value ) {
			url.searchParams.set( key, String( value ) );
		} else {
			url.searchParams.delete( key );
		}
	};
	set( 'source', state.source );
	set( 'status', 'all' === state.status ? '' : state.status );
	set( 'lang', state.lang );
	set( 's', state.s );
	set( 'p', state.p > 1 ? state.p : '' );
	set( 'id', state.id || '' );
	set( 'new', state.isNew ? '1' : '' );
	set( 'where', ! state.where || 'front' === state.where ? '' : state.where );
	if ( url.toString() === window.location.href ) {
		return;
	}
	window.history[ push ? 'pushState' : 'replaceState' ](
		null,
		'',
		url.toString()
	);
}

/**
 * Languages strings are translated into, as the REST API orders them: the other languages, then
 * the default one (its translation replaces the original on its pages).
 *
 * @return {string[]} Codes.
 */
export function targetLanguages() {
	const languages = getConfig().languages || [];
	return [
		...languages.filter( ( language ) => ! language.isDefault ),
		...languages.filter( ( language ) => language.isDefault ),
	].map( ( language ) => language.code );
}

/**
 * The default language.
 *
 * @return {string} Code ('' when unknown).
 */
export function defaultLanguage() {
	const found = ( getConfig().languages || [] ).find(
		( language ) => language.isDefault
	);
	return found ? found.code : '';
}

/**
 * Every source of the groups.
 *
 * @param {Object[]} groups GET /strings/sources groups.
 * @return {Object[]} Sources.
 */
export function allSources( groups ) {
	return ( groups || [] ).reduce(
		( list, group ) => list.concat( group.sources || [] ),
		[]
	);
}

/**
 * Strings and translated strings in $lang of one source, or of every source ($id '').
 * The sources count the non-default languages only: null for the default language.
 *
 * @param {Object[]} groups GET /strings/sources groups.
 * @param {string}   id     Source id, '' for all.
 * @param {string}   lang   Language.
 * @return {Object|null} { count, translated }.
 */
export function sourceNumbers( groups, id, lang ) {
	if ( ! lang || lang === defaultLanguage() ) {
		return null;
	}
	const sources = allSources( groups ).filter(
		( source ) => ! id || source.id === id
	);
	if ( id && ! sources.length ) {
		return null;
	}
	return sources.reduce(
		( total, source ) => ( {
			count: total.count + ( source.count || 0 ),
			translated:
				total.translated +
				( ( source.translated && source.translated[ lang ] ) || 0 ),
		} ),
		{ count: 0, translated: 0 }
	);
}

/**
 * The language to open on when the URL names none: the first non-default language with
 * untranslated strings, else the first non-default language, else the default one.
 *
 * @param {Object[]} groups GET /strings/sources groups.
 * @return {string} Code.
 */
export function initialLanguage( groups ) {
	const langs = targetLanguages();
	const others = langs.filter( ( code ) => code !== defaultLanguage() );
	const missing = others.find( ( code ) => {
		const numbers = sourceNumbers( groups, '', code );
		return numbers && numbers.translated < numbers.count;
	} );
	return missing || others[ 0 ] || langs[ 0 ] || '';
}

/**
 * Whether a string has a translation in $lang: saved here, or in its plugin's or theme's own file.
 *
 * @param {Object} item A string of GET /strings.
 * @param {string} lang Language.
 * @return {boolean} Translated.
 */
export function isTranslated( item, lang ) {
	const value = item.translations && item.translations[ lang ];
	return (
		( 'string' === typeof value && '' !== value ) ||
		!! ownTranslation( item, lang )
	);
}

/**
 * How the saved translation in $lang fits the placeholders of the original: 'unsafe' (it asks for
 * more values, or has an invalid placeholder: saved, but not shown on the site), 'fewer' (it leaves
 * one out) or '' (nothing to say).
 *
 * @param {Object} item A string of GET /strings.
 * @param {string} lang Language.
 * @return {string} Status.
 */
export function formatStatus( item, lang ) {
	return ( item.format && item.format[ lang ] ) || '';
}

/**
 * The translation the plugin's or theme's own file gives a string with no translation saved
 * here (GET /strings "own"), or ''.
 *
 * @param {Object} item A string of GET /strings.
 * @param {string} lang Language.
 * @return {string} Text.
 */
export function ownTranslation( item, lang ) {
	const value = item.own && item.own[ lang ];
	return 'string' === typeof value ? value : '';
}

/**
 * The GET /strings request of a state, page $page.
 *
 * @param {Object} state   Screen state.
 * @param {number} page    Page.
 * @param {Object} options { status, perPage } overrides; after (only the strings after this id
 *                         in the list order) and at (serve the page holding this id).
 * @return {string} apiFetch path.
 */
export function listPath( state, page, options = {} ) {
	const query = new URLSearchParams();
	if ( state.source ) {
		query.set( 'source', state.source );
	}
	query.set( 'status', options.status || state.status );
	query.set( 'lang', state.lang );
	if ( state.s ) {
		query.set( 'search', state.s );
	}
	if ( state.isNew ) {
		query.set( 'new', '1' );
	}
	query.set( 'where', state.where || 'front' );
	if ( options.after ) {
		query.set( 'after', String( options.after ) );
	}
	if ( options.at ) {
		query.set( 'at', String( options.at ) );
	}
	query.set( 'page', String( page ) );
	query.set(
		'per_page',
		String( options.perPage || state.perPage || PER_PAGE )
	);
	return `/${
		getConfig().restNamespace || 'devorba/v1'
	}/strings?${ query.toString() }`;
}

/**
 * Path of a route of the plugin's REST namespace.
 *
 * @param {string} route Route, e.g. '/strings/scan'.
 * @return {string} apiFetch path.
 */
export function restPath( route ) {
	return `/${ getConfig().restNamespace || 'devorba/v1' }${ route }`;
}
