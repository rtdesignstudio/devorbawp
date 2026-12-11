/**
 * Preview of the legacy language switcher: the markup of DeVorba\Compat\Wpml\SwitcherLegacy
 * (list_html(), dropdown_html(), link(), flag(), names_mode()) rebuilt in React, with the same
 * elements, class names and attributes, so the site's stylesheet (assets/compat/wpml-ls.css)
 * styles it the same way. Keep the two in step.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { asMap, catalogLanguages } from './utils';

/**
 * The entries Module::languages() gives the switcher, for a visitor reading in $current:
 * native_name (with the custom name), translated_name (devorba_language_name_in()), flag, active.
 *
 * @param {Object} settings Saved settings.
 * @param {Object} catalog  Catalog of GET /settings.
 * @param {string} current  Code of the language being read.
 * @return {Object[]} Entries, in settings order.
 */
export function switcherLanguages( settings, catalog, current ) {
	const known = catalogLanguages( catalog );
	const custom = asMap( settings.language_names );
	const display = asMap(
		asMap( settings.language_display_names )[ current ]
	);
	const native = ( code ) => custom[ code ] || known[ code ].native;
	return settings.languages
		.filter( ( code ) => known[ code ] )
		.map( ( code ) => {
			let translated;
			if ( code === current ) {
				translated = native( code );
			} else if ( display[ code ] ) {
				translated = display[ code ];
			} else {
				translated =
					'en' === current ? known[ code ].name : native( code );
			}
			return {
				code,
				native: native( code ),
				translated,
				flag: known[ code ].flag || '',
				active: code === current,
			};
		} );
}

/**
 * names_mode(): flags only ('none') falls back to the native name when there is no flag.
 *
 * @param {Object}  options Display options.
 * @param {boolean} flag    Whether a flag is shown.
 * @return {string} Names mode.
 */
function namesMode( options, flag ) {
	return 'none' === options.names && ! flag ? 'native' : options.names;
}

/**
 * flag(): img.wpml-ls-flag, alt text only when no name is printed.
 *
 * @param {Object} language Entry.
 * @param {Object} options  Display options.
 * @return {Element|null} Flag.
 */
function Flag( language, options ) {
	if ( ! options.flags || ! language.flag ) {
		return null;
	}
	return (
		<img
			className="wpml-ls-flag"
			src={ language.flag }
			alt={ 'none' === options.names ? language.translated : '' }
			width="16"
			height="12"
		/>
	);
}

/**
 * link(): one language link with its flag and names.
 *
 * @param {Object}  language Entry.
 * @param {boolean} current  Whether it is the current language.
 * @param {Object}  options  Display options.
 * @return {Element} Link.
 */
function Link( language, current, options ) {
	const flag = Flag( language, options );
	const mode = namesMode( options, !! flag );
	const showNative = [ 'native', 'both' ].includes( mode );
	const showTranslated = [ 'current', 'both' ].includes( mode );
	const names = [];
	if ( current && ( showNative || showTranslated ) ) {
		names.push(
			<span key="native" className="wpml-ls-native">
				{ showNative ? language.native : language.translated }
			</span>
		);
	} else if ( ! current ) {
		if ( showNative ) {
			names.push(
				<span
					key="native"
					className="wpml-ls-native"
					lang={ language.code }
				>
					{ language.native }
				</span>
			);
		}
		if (
			showTranslated &&
			( ! showNative || language.translated !== language.native )
		) {
			names.push(
				<span key="display" className="wpml-ls-display">
					{ showNative && (
						<span className="wpml-ls-bracket"> (</span>
					) }
					{ language.translated }
					{ showNative && <span className="wpml-ls-bracket">)</span> }
				</span>
			);
		}
	}
	const label = sprintf(
		/* translators: %s: language name */
		__( 'Switch to %s', 'devorba' ),
		language.native
	);
	return (
		// As on the site, but going nowhere: the preview has no addresses.
		// eslint-disable-next-line jsx-a11y/anchor-is-valid
		<a
			href="#"
			hrefLang={ language.code }
			lang={ language.code }
			className="wpml-ls-link"
			aria-current={ current ? 'page' : undefined }
			aria-label={ label }
			title={ label }
		>
			{ flag }
			{ names }
		</a>
	);
}

/**
 * list_html(): the horizontal or vertical list.
 *
 * @param {Object}   props
 * @param {Object[]} props.languages Entries.
 * @param {boolean}  props.vertical  Vertical variant.
 * @param {Object}   props.options   Display options.
 */
function List( { languages, vertical, options } ) {
	const shown = options.current
		? languages
		: languages.filter( ( language ) => ! language.active );
	if ( ! shown.length ) {
		return null;
	}
	const variant = vertical
		? 'legacy-list-vertical'
		: 'legacy-list-horizontal';
	return (
		<div
			role="navigation"
			aria-label={ __( 'Language Switcher', 'devorba' ) }
			className={ `wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-${ variant }` }
		>
			<ul>
				{ shown.map( ( language, i ) => {
					const classes = [
						'wpml-ls-slot-shortcode_actions',
						'wpml-ls-item',
						`wpml-ls-item-${ language.code }`,
					];
					if ( language.active ) {
						classes.push( 'wpml-ls-current-language' );
					}
					if ( 0 === i ) {
						classes.push( 'wpml-ls-first-item' );
					}
					if ( shown.length - 1 === i ) {
						classes.push( 'wpml-ls-last-item' );
					}
					classes.push( `wpml-ls-item-${ variant }` );
					return (
						<li
							key={ language.code }
							className={ classes.join( ' ' ) }
						>
							{ Link( language, language.active, options ) }
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}

/**
 * dropdown_html(): the current language as the toggle, the others in a submenu. On the site the
 * toggle opens the submenu (assets/compat/wpml-ls.js, hover and focus through the stylesheet); the
 * preview cannot be clicked, so it shows the submenu open.
 *
 * @param {Object}   props
 * @param {Object[]} props.languages Entries.
 * @param {Object}   props.options   Display options.
 * @param {boolean}  props.click     Click-to-open class names.
 */
function Dropdown( { languages, options, click } ) {
	if ( ! languages.length ) {
		return null;
	}
	const current = languages.find( ( language ) => language.active );
	const toggleLanguage = current || languages[ 0 ];
	const others = languages.filter(
		( language ) => language.code !== toggleLanguage.code
	);
	const flag = Flag( toggleLanguage, options );
	const mode = namesMode( options, !! flag );
	const name =
		[ 'current', 'both' ].includes( mode ) && toggleLanguage.translated
			? toggleLanguage.translated
			: toggleLanguage.native;
	const label = current
		? sprintf(
				/* translators: %s: language name */
				__( 'Current language: %s', 'devorba' ),
				name
		  )
		: name;
	const itemClasses = [
		'wpml-ls-slot-shortcode_actions',
		'wpml-ls-item',
		`wpml-ls-item-${ toggleLanguage.code }`,
		'wpml-ls-current-language',
		'wpml-ls-item-legacy-dropdown',
	];
	if ( click ) {
		itemClasses.push( 'wpml-ls-item-legacy-dropdown-click' );
	}
	itemClasses.push( 'is-open' );
	return (
		<div
			className={
				'wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-dropdown' +
				( click ? ' wpml-ls-legacy-dropdown-click' : '' )
			}
		>
			<ul>
				<li className={ itemClasses.join( ' ' ) }>
					{ /* The site's toggle is href="#" too (wpml-ls.js opens the menu). */ }
					{ /* eslint-disable-next-line jsx-a11y/anchor-is-valid */ }
					<a
						href="#"
						className="wpml-ls-item-toggle"
						aria-haspopup={ others.length ? 'true' : undefined }
						aria-expanded={ others.length ? 'true' : undefined }
						aria-label={ label }
						title={ label }
					>
						{ flag }
						{ 'none' === mode ? null : (
							<span className="wpml-ls-native">{ name }</span>
						) }
					</a>
					{ others.length > 0 && (
						<ul className="wpml-ls-sub-menu">
							{ others.map( ( language ) => (
								<li
									key={ language.code }
									className={ `wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-${ language.code }` }
								>
									{ Link( language, false, options ) }
								</li>
							) ) }
						</ul>
					) }
				</li>
			</ul>
		</div>
	);
}

/**
 * The switcher as the site prints it for these values (SwitcherLegacy::template(): '' and any
 * unknown value give the horizontal list).
 *
 * @param {Object}   props
 * @param {string}   props.template  compat_switcher_template.
 * @param {Object}   props.options   { current, names, flags }.
 * @param {Object[]} props.languages switcherLanguages().
 */
export default function SwitcherPreview( { template, options, languages } ) {
	const dropdown = [ 'dropdown', 'dropdown_click' ].includes( template );
	const empty = dropdown
		? ! languages.length
		: ! languages.some(
				( language ) => options.current || ! language.active
		  );
	if ( empty ) {
		return (
			<p className="devorba-switcher-settings__empty">
				{ __(
					'Nothing is shown: there is no other language to switch to.',
					'devorba'
				) }
			</p>
		);
	}
	return (
		// A picture of the switcher: inert and hidden from assistive technology, so its links,
		// its navigation landmark and its toggle add nothing to the settings page.
		<div
			className="devorba-switcher-settings__preview"
			inert=""
			aria-hidden="true"
		>
			{ dropdown ? (
				<Dropdown
					languages={ languages }
					options={ options }
					click={ 'dropdown_click' === template }
				/>
			) : (
				<List
					languages={ languages }
					vertical={ 'list_vertical' === template }
					options={ options }
				/>
			) }
		</div>
	);
}
