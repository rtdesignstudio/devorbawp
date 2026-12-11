/**
 * WordPress dependencies
 */
import { SelectControl, ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import SwitcherPreview, { switcherLanguages } from './switcher-preview';
import SitePreview from './switcher-site-preview';
import HowTo from './switcher-howto';
import { catalogLanguages, nativeName } from './utils';

/**
 * Layouts (Settings::SWITCHER_TEMPLATES). '' is what the settings hold when no layout was chosen
 * (the default, and after an import from WPML without one): SwitcherLegacy shows the
 * horizontal list for it. It keeps its own choice, so it is saved back unchanged.
 *
 * @return {Object[]} { value, label, help }.
 */
function templates() {
	return [
		{
			value: '',
			label: __( 'Default (horizontal list)', 'devorba' ),
			help: __(
				'No layout chosen: the languages are shown in a row.',
				'devorba'
			),
		},
		{
			value: 'list',
			label: __( 'Horizontal list', 'devorba' ),
			help: __( 'The languages are shown in a row.', 'devorba' ),
		},
		{
			value: 'list_vertical',
			label: __( 'Vertical list', 'devorba' ),
			help: __(
				'The languages are shown one under the other.',
				'devorba'
			),
		},
		{
			value: 'dropdown',
			label: __( 'Dropdown', 'devorba' ),
			help: __(
				'The current language is shown; the others open below it on hover, focus or click.',
				'devorba'
			),
		},
		{
			value: 'dropdown_click',
			label: __( 'Dropdown, WPML “click” variant', 'devorba' ),
			help: __(
				'The same dropdown, with the class names of the WPML “click to open” template too, for themes styled for it.',
				'devorba'
			),
		},
	];
}

/**
 * How languages are named (Settings::SWITCHER_NAMES).
 *
 * @return {Object[]} { value, label, help }.
 */
function names() {
	return [
		{
			value: 'native',
			label: __( 'Native name', 'devorba' ),
			help: __(
				'Each language in its own language: English, Română, Русский.',
				'devorba'
			),
		},
		{
			value: 'current',
			label: __( 'Name in the language being read', 'devorba' ),
			help: __(
				'Each language named in the language of the page: on a page in English, “Romanian”.',
				'devorba'
			),
		},
		{
			value: 'both',
			label: __( 'Both', 'devorba' ),
			help: __(
				'The native name, followed by the name in the language being read when it differs: “Română (Romanian)”.',
				'devorba'
			),
		},
		{
			value: 'none',
			label: __( 'No name (flags only)', 'devorba' ),
			help: __(
				'Only the flags. A language without a flag, or every language when flags are off, shows its native name, so a link is never empty.',
				'devorba'
			),
		},
	];
}

/**
 * Layouts of the DeVorbaWP switcher (Settings::SWITCHER_LAYOUTS).
 *
 * @return {Object[]} { value, label, help }.
 */
function layouts() {
	return [
		{
			value: 'list',
			label: __( 'List', 'devorba' ),
			help: __( 'Every language, side by side.', 'devorba' ),
		},
		{
			value: 'dropdown',
			label: __( 'Dropdown', 'devorba' ),
			help: __(
				'The current language; the others open below it. In a menu, they are its submenu.',
				'devorba'
			),
		},
	];
}

/**
 * How the dropdown of the DeVorbaWP switcher opens (Settings::SWITCHER_DROPDOWN_OPEN).
 *
 * @return {Object[]} { value, label, help }.
 */
function openings() {
	const menus = __(
		'Menu items open the way the theme’s menus do; in a block theme, as set in the Navigation block (“Open on click”).',
		'devorba'
	);
	return [
		{
			value: 'click',
			label: __( 'On click', 'devorba' ),
			help:
				__(
					'The block, the shortcode and the PHP function open when their button is clicked or tapped.',
					'devorba'
				) +
				' ' +
				menus,
		},
		{
			value: 'hover',
			label: __( 'On hover', 'devorba' ),
			help:
				__(
					'The block, the shortcode and the PHP function open when the mouse is over them, and also with the keyboard and on tap; Escape closes them.',
					'devorba'
				) +
				' ' +
				menus,
		},
	];
}

/**
 * Language names of the DeVorbaWP switcher (Settings::SWITCHER_NAME_MODES): the compat ones but
 * flags only.
 *
 * @return {Object[]} { value, label, help }.
 */
function ownNames() {
	return names()
		.filter( ( choice ) => 'none' !== choice.value )
		.concat( [
			{
				value: 'code',
				label: __( 'Short code (Ro, En)', 'devorba' ),
				help: __(
					'Each language as its short code: Ro, En, Ru. Screen readers and the tooltip still give its full name.',
					'devorba'
				),
			},
		] );
}

const KEYS = [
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
];

/**
 * The draft: the section's settings as they are (the choices as strings, the switches as 0 / 1),
 * so values imported from WPML are kept as they are.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const on = ( value, fallback ) =>
		undefined === value ? fallback : ( value && 1 ) || 0;
	return {
		switcher_layout:
			'dropdown' === settings.switcher_layout ? 'dropdown' : 'list',
		switcher_dropdown_open:
			'hover' === settings.switcher_dropdown_open ? 'hover' : 'click',
		switcher_flags: on( settings.switcher_flags, 1 ),
		switcher_names: [ 'native', 'current', 'both', 'code' ].includes(
			settings.switcher_names
		)
			? settings.switcher_names
			: 'native',
		switcher_current: on( settings.switcher_current, 1 ),
		switcher_skip_missing: on( settings.switcher_skip_missing, 0 ),
		compat_switcher_template:
			'string' === typeof settings.compat_switcher_template
				? settings.compat_switcher_template
				: '',
		compat_switcher_current: settings.compat_switcher_current ? 1 : 0,
		compat_switcher_names: settings.compat_switcher_names || 'native',
		compat_switcher_flags: settings.compat_switcher_flags ? 1 : 0,
		compat_skip_missing: settings.compat_skip_missing ? 1 : 0,
	};
}

/**
 * POST /settings/switcher: every key of the section.
 *
 * @param {Object} draft Draft.
 * @return {Object} Request data.
 */
function payload( draft ) {
	const out = {};
	KEYS.forEach( ( key ) => {
		out[ key ] = draft[ key ];
	} );
	return out;
}

/**
 * A part of the section: a region named by its heading.
 *
 * @param {Object}  props
 * @param {string}  props.id       Id of the heading.
 * @param {string}  props.title    Heading.
 * @param {Element} props.children Content.
 */
function Part( { id, title, children } ) {
	return (
		<section
			className="devorba-switcher-settings__part"
			aria-labelledby={ id }
		>
			<h3 id={ id } className="devorba-switcher-settings__title">
				{ title }
			</h3>
			{ children }
		</section>
	);
}

/**
 * The "Preview in" choice: the languages of the site.
 *
 * @param {Object}   props
 * @param {Object}   props.settings Saved settings.
 * @param {Object}   props.known    Catalog languages by code.
 * @param {string}   props.value    Code.
 * @param {Function} props.onChange Called with a code.
 */
function PreviewIn( { settings, known, value, onChange } ) {
	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Preview in', 'devorba' ) }
			help={ __(
				'As a visitor reading a page in this language sees it, with the styles of DeVorbaWP; your theme may style it differently.',
				'devorba'
			) }
			value={ value }
			options={ settings.languages.map( ( code ) => ( {
				value: code,
				label: nativeName( known, code ),
			} ) ) }
			onChange={ onChange }
		/>
	);
}

/**
 * The Language switcher section: how to add the switcher, its look, and the switcher of themes
 * made for WPML (only when the WPML compatibility is on).
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.settings Saved settings.
 * @param {Object}   props.catalog  Catalog of GET /settings.
 */
function Edit( { draft, setDraft, settings, catalog } ) {
	const [ ownIn, setOwnIn ] = useState( settings.default_language );
	const [ previewIn, setPreviewIn ] = useState( settings.default_language );
	const known = catalogLanguages( catalog );
	const set = ( key, value ) =>
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
	const toggle = ( key, label, help ) => (
		<ToggleControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			checked={ !! draft[ key ] }
			onChange={ ( on ) => set( key, on ? 1 : 0 ) }
		/>
	);
	const select = ( key, label, choices ) => (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			help={
				(
					choices.find(
						( choice ) => choice.value === draft[ key ]
					) || {}
				).help
			}
			value={ draft[ key ] }
			options={ choices.map( ( { value, label: text } ) => ( {
				value,
				label: text,
			} ) ) }
			onChange={ ( value ) => set( key, value ) }
		/>
	);
	const reading = ( code ) =>
		settings.languages.includes( code ) ? code : settings.default_language;
	const flagsHelp = __( 'A flag before each language name.', 'devorba' );
	const skipHelp = __(
		'On a page that has no translation in a language, that language is left out. When off, it is shown and leads to the home page of that language.',
		'devorba'
	);
	const previewNote = __(
		'The preview shows every language as translated. On the site, a language without a translation follows “Hide languages without a translation”.',
		'devorba'
	);

	return (
		<div className="devorba-switcher-settings">
			<Part
				id="devorba-switcher-howto"
				title={ __( 'Add the switcher to your site', 'devorba' ) }
			>
				<HowTo theme={ catalog.theme } />
			</Part>

			<Part
				id="devorba-switcher-appearance"
				title={ __(
					'Appearance of the DeVorbaWP switcher',
					'devorba'
				) }
			>
				<div className="devorba-switcher-settings__layout">
					<div className="devorba-switcher-settings__controls">
						{ select(
							'switcher_layout',
							__( 'Layout', 'devorba' ),
							layouts()
						) }
						{ 'dropdown' === draft.switcher_layout &&
							select(
								'switcher_dropdown_open',
								__( 'Dropdown opens', 'devorba' ),
								openings()
							) }
						{ select(
							'switcher_names',
							__( 'Language names', 'devorba' ),
							ownNames()
						) }
						{ toggle(
							'switcher_flags',
							__( 'Show flags', 'devorba' ),
							flagsHelp
						) }
						{ toggle(
							'switcher_current',
							__( 'Show the current language', 'devorba' ),
							__(
								'The language being read is in the list too. The dropdown always shows it, as its button.',
								'devorba'
							)
						) }
						{ toggle(
							'switcher_skip_missing',
							__(
								'Hide languages without a translation',
								'devorba'
							),
							skipHelp
						) }
					</div>
					<div className="devorba-switcher-settings__preview-panel">
						<h4 className="devorba-switcher-settings__preview-title">
							{ __( 'Preview', 'devorba' ) }
						</h4>
						<PreviewIn
							settings={ settings }
							known={ known }
							value={ reading( ownIn ) }
							onChange={ setOwnIn }
						/>
						<SitePreview
							options={ {
								layout: draft.switcher_layout,
								open: draft.switcher_dropdown_open,
								flags: !! draft.switcher_flags,
								names: draft.switcher_names,
								current: !! draft.switcher_current,
							} }
							languages={ switcherLanguages(
								settings,
								catalog,
								reading( ownIn )
							) }
						/>
						<p className="devorba-switcher-settings__note">
							{ previewNote }
						</p>
					</div>
				</div>
			</Part>

			{ !! settings.compat_wpml && (
				<Part
					id="devorba-switcher-compat"
					title={ __( 'WPML compatibility', 'devorba' ) }
				>
					<p className="devorba-settings__intro">
						{ __(
							"Themes made for WPML print their own switcher with do_action( 'wpml_add_language_selector' ). This is how it looks. It is used only by those themes; the block, the shortcode and the menu item follow the settings above.",
							'devorba'
						) }
					</p>
					<div className="devorba-switcher-settings__layout">
						<div className="devorba-switcher-settings__controls">
							{ select(
								'compat_switcher_template',
								__( 'Layout', 'devorba' ),
								templates()
							) }
							{ select(
								'compat_switcher_names',
								__( 'Language names', 'devorba' ),
								names()
							) }
							{ toggle(
								'compat_switcher_flags',
								__( 'Show flags', 'devorba' ),
								flagsHelp
							) }
							{ toggle(
								'compat_switcher_current',
								__( 'Show the current language', 'devorba' ),
								__(
									'The language being read is in the list too. The dropdown always shows it, as its button.',
									'devorba'
								)
							) }
							{ toggle(
								'compat_skip_missing',
								__(
									'Hide languages without a translation',
									'devorba'
								),
								skipHelp
							) }
						</div>
						<div className="devorba-switcher-settings__preview-panel">
							<h4 className="devorba-switcher-settings__preview-title">
								{ __( 'Preview', 'devorba' ) }
							</h4>
							<PreviewIn
								settings={ settings }
								known={ known }
								value={ reading( previewIn ) }
								onChange={ setPreviewIn }
							/>
							<SwitcherPreview
								template={ draft.compat_switcher_template }
								options={ {
									current: !! draft.compat_switcher_current,
									names: draft.compat_switcher_names,
									flags: !! draft.compat_switcher_flags,
								} }
								languages={ switcherLanguages(
									settings,
									catalog,
									reading( previewIn )
								) }
							/>
							<p className="devorba-switcher-settings__note">
								{ previewNote }
							</p>
						</div>
					</div>
				</Part>
			) }
		</div>
	);
}

export default {
	id: 'switcher',
	title: () => __( 'Language switcher', 'devorba' ),
	description: () =>
		__(
			'Where visitors switch language, and how the switcher looks.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
