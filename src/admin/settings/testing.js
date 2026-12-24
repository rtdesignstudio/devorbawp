/**
 * Test helpers of the Settings screen (imported by the Jest tests only, never by the app).
 */
/* eslint-env jest */

/**
 * External dependencies
 */
import { act, render, screen, waitFor } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import Settings from '../screens/settings';

export const ADMIN = 'http://example.test/wp-admin/';
const FLAGS = 'http://example.test/flags/';

export const CONFIG = {
	screen: 'settings',
	restNamespace: 'devorba/v1',
	canManage: true,
	canTranslate: true,
	adminUrl: ADMIN,
	flagBase: FLAGS,
	languages: [
		{
			code: 'ro',
			name: 'Romanian',
			native: 'Română',
			flag: `${ FLAGS }ro.svg`,
			isDefault: true,
			prefix: '/',
		},
		{
			code: 'en',
			name: 'English',
			native: 'English',
			flag: `${ FLAGS }gb.svg`,
			isDefault: false,
			prefix: '/en/',
		},
	],
};

/**
 * Field keys of the catalog (shape of SettingsCatalog::catalog()['fields']['keys']): the effective
 * source and mode, and the source and mode the key has without any setting made here.
 */
function fieldKeys() {
	return [
		{
			key: 'price',
			source: 'setting',
			mode: 'copy',
			baseSource: 'config',
			baseMode: 'translate',
		},
		{
			key: 'subtitle',
			source: 'acf',
			mode: 'ignore',
			baseSource: 'acf',
			baseMode: 'ignore',
		},
		{
			key: 'views',
			source: 'default',
			mode: 'copy_once',
			baseSource: 'default',
			baseMode: 'copy_once',
		},
		{
			key: 'zz_*',
			source: 'setting',
			mode: 'translate',
			baseSource: 'default',
			baseMode: 'copy_once',
		},
		{
			key: 'zz_note',
			source: 'setting',
			mode: 'translate',
			baseSource: 'default',
			baseMode: 'copy_once',
		},
	];
}

/**
 * A GET /settings response (shape of DeVorba\Admin\Rest::get_settings()). PHP sends empty maps
 * as [] (taxonomies, slugs.post_type): the screen must treat them as empty objects.
 *
 * @param {Object} overrides Settings overrides.
 */
export function settingsResponse( overrides = {} ) {
	return {
		settings: {
			languages: [ 'ro', 'en' ],
			default_language: 'ro',
			url: { mode: 'directory', prefix_default: 0 },
			language_names: { ru: 'Rusă' },
			language_display_names: { en: { ro: 'Romanian' } },
			post_types: { post: 1, page: 1 },
			taxonomies: [],
			slugs: {
				post_type: { book: { en: 'books' } },
				taxonomy: [],
			},
			sync: {
				parent: 1,
				template: 1,
				menu_order: 1,
				date: 1,
				format: 1,
				sticky: 1,
				comment_status: 1,
				taxonomies: 1,
				delete: 0,
			},
			fields: { price: 'copy', 'zz_*': 'translate' },
			media_duplicate: 1,
			hreflang: 1,
			latin_slugs: 1,
			untranslated: '404',
			adjust_ids: 0,
			compat_wpml: 1,
			acf_options_fallback: 1,
			acf_options_per_language: 0,
			compat_switcher_template: '',
			compat_switcher_current: 1,
			compat_switcher_names: 'native',
			compat_switcher_flags: 0,
			compat_skip_missing: 1,
			switcher_layout: 'list',
			switcher_dropdown_open: 'click',
			switcher_flags: 1,
			switcher_names: 'native',
			switcher_current: 1,
			switcher_skip_missing: 0,
			widget_languages: [],
			strings_autoregister: 0,
			strings_autoregister_domains: [],
			integrations: { woocommerce: 0 },
			...overrides,
		},
		schema: {
			languages: [
				'languages',
				'default_language',
				'url',
				'language_names',
				'language_display_names',
			],
			content: [ 'post_types', 'taxonomies', 'slugs' ],
			fields: [ 'fields' ],
			sync: [
				'sync.parent',
				'sync.template',
				'sync.menu_order',
				'sync.date',
				'sync.format',
				'sync.sticky',
				'sync.comment_status',
				'sync.taxonomies',
				'media_duplicate',
			],
			integrations: [ 'integrations.woocommerce' ],
			switcher: [
				'switcher_layout',
				'switcher_dropdown_open',
				'switcher_flags',
				'switcher_names',
				'switcher_current',
				'switcher_skip_missing',
				'compat_switcher_template',
				'compat_switcher_current',
				'compat_switcher_names',
				'compat_switcher_flags',
				'compat_skip_missing',
			],
			advanced: [
				'hreflang',
				'latin_slugs',
				'untranslated',
				'adjust_ids',
				'compat_wpml',
				'acf_options_fallback',
				'acf_options_per_language',
				'sync.delete',
				'strings_autoregister',
				'strings_autoregister_domains',
			],
		},
		catalog: {
			languages: [
				{
					code: 'ro',
					name: 'Romanian',
					native: 'Română',
					locale: 'ro_RO',
					rtl: false,
					flag: `${ FLAGS }ro.svg`,
				},
				{
					code: 'en',
					name: 'English',
					native: 'English',
					locale: 'en_US',
					rtl: false,
					flag: `${ FLAGS }gb.svg`,
				},
				{
					code: 'ru',
					name: 'Russian',
					native: 'Русский',
					translated: 'Rusă',
					locale: 'ru_RU',
					rtl: false,
					flag: `${ FLAGS }ru.svg`,
				},
				{
					code: 'fr',
					name: 'French',
					native: 'Français',
					locale: 'fr_FR',
					rtl: false,
					flag: `${ FLAGS }fr.svg`,
				},
			],
			postTypes: [
				{ name: 'post', label: 'Posts', rewrite: false, config: null },
				{ name: 'page', label: 'Pages', rewrite: false, config: null },
				{ name: 'book', label: 'Books', rewrite: true, config: null },
				{
					name: 'product',
					label: 'Products',
					rewrite: true,
					config: 1,
				},
			],
			taxonomies: [
				{
					name: 'category',
					label: 'Categories',
					rewrite: true,
					config: null,
				},
				{
					name: 'product_cat',
					label: 'Product categories',
					rewrite: true,
					config: 0,
				},
			],
			theme: {
				blockTheme: false,
				menus: true,
				menusUrl: `${ ADMIN }nav-menus.php`,
			},
			fields: {
				keys: fieldKeys(),
				truncated: false,
				limit: 500,
			},
		},
	};
}

/**
 * Mock the REST API: GET /settings answers $response; POST /settings/{section} answers the
 * settings (unchanged) or $postResult when given (a function of the request, or a rejection).
 *
 * @param {Object}   response   GET /settings.
 * @param {Function} postResult ( options ) => Promise, for POST requests.
 */
export function mockApi( response = settingsResponse(), postResult = null ) {
	apiFetch.mockImplementation( ( options ) => {
		if ( 'POST' === options.method ) {
			return postResult
				? postResult( options )
				: Promise.resolve( { settings: response.settings } );
		}
		return Promise.resolve( response );
	} );
}

/**
 * The POST requests sent so far.
 *
 * @return {Object[]} apiFetch options of each POST.
 */
export function posts() {
	return apiFetch.mock.calls
		.map( ( call ) => call[ 0 ] )
		.filter( ( options ) => 'POST' === options.method );
}

/**
 * Render the Settings screen and wait for the settings to load.
 *
 * @param {string} section Section to open (?section=).
 */
export async function renderSettings( section = 'languages' ) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=devorba-settings&section=${ section }`
	);
	const result = render( <Settings /> );
	await screen.findByRole( 'button', { name: 'Save changes' } );
	return result;
}

/**
 * Click Save and wait for the request to finish.
 *
 * @param {Object} user fireEvent.
 * @return {Object} The data of the last POST.
 */
export async function save( user ) {
	const before = posts().length;
	user.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () => expect( posts().length ).toBe( before + 1 ) );
	// The request is answered: the screen is done with it.
	await waitFor( () =>
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).not.toHaveClass( 'is-busy' )
	);
	return posts()[ before ];
}

/**
 * Wait for a snackbar with $text (the a11y-speak copy of the message is left out).
 *
 * @param {string} text Message.
 * @return {Element} The snackbar.
 */
export async function findSnackbar( text ) {
	let found = null;
	await waitFor( () => {
		found = Array.from(
			document.querySelectorAll( '.components-snackbar' )
		).find( ( element ) => element.textContent.includes( text ) );
		expect( found ).toBeTruthy();
	} );
	return found;
}

/**
 * Setup shared by the Settings tests.
 */
export function setup() {
	beforeEach( () => {
		// jsdom has no scrolling: the snackbar animation and the combobox list use it.
		window.scrollTo = () => {};
		window.HTMLElement.prototype.scrollIntoView = () => {};
		// Nor ResizeObserver, which the field list (DataViews) uses.
		if ( ! window.ResizeObserver ) {
			window.ResizeObserver = class {
				observe() {}
				unobserve() {}
				disconnect() {}
			};
		}
		window.devorbaAdmin = CONFIG;
		apiFetch.mockReset();
	} );
	afterEach( () => {
		delete window.devorbaAdmin;
		act( () => {
			select( noticesStore )
				.getNotices()
				.forEach( ( notice ) =>
					dispatch( noticesStore ).removeNotice( notice.id )
				);
		} );
	} );
}
