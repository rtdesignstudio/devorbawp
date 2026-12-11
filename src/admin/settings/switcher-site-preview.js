/**
 * Preview of the DeVorbaWP switcher (block, shortcode, PHP function): the markup of
 * DeVorba\Core\Switcher::render() and label_html() rebuilt in React, with the same elements, class
 * names and attributes, so the site's stylesheet (assets/switcher.css) styles it the same way.
 * Keep the two in step.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * short_name(): the code with a capital first letter, of its part before a hyphen; the whole code
 * with the rest uppercased when another language shown has the same first part (pt, pt-br).
 *
 * @param {string}   code  Language code.
 * @param {string[]} codes The codes shown with it.
 * @return {string} Short name.
 */
export function shortName( code, codes ) {
	const [ first, rest ] = code.toLowerCase().split( /-(.*)/ );
	const capital = first.charAt( 0 ).toUpperCase() + first.slice( 1 );
	if ( ! rest ) {
		return capital;
	}
	const clash = codes.some(
		( other ) =>
			other.toLowerCase() !== code.toLowerCase() &&
			other.toLowerCase().split( '-' )[ 0 ] === first
	);
	return clash ? `${ capital }-${ rest.toUpperCase() }` : capital;
}

/**
 * label_html(): the flag, then the name(s).
 *
 * @param {Object} language Entry of switcherLanguages().
 * @param {Object} options  { flags, names }.
 * @return {Element} Link content.
 */
function Label( language, options ) {
	const flag =
		options.flags && language.flag ? (
			<>
				<img
					className="devorba-switcher__flag"
					src={ language.flag }
					alt=""
					width="16"
					height="12"
				/>{ ' ' }
			</>
		) : null;
	if ( 'native' === options.names ) {
		return (
			<>
				{ flag }
				<span className="devorba-switcher__name">
					{ language.native }
				</span>
			</>
		);
	}
	if ( 'code' === options.names ) {
		return (
			<>
				{ flag }
				<span className="devorba-switcher__name">
					{ shortName( language.code, options.codes || [] ) }
				</span>
			</>
		);
	}
	if ( 'current' === options.names ) {
		return (
			<>
				{ flag }
				<span className="devorba-switcher__name">
					{ language.translated }
				</span>
			</>
		);
	}
	return (
		<>
			{ flag }
			<span className="devorba-switcher__name" lang={ language.code }>
				{ language.native }
			</span>
			{ language.translated !== language.native && (
				<>
					{ ' ' }
					<span className="devorba-switcher__translated">
						({ language.translated })
					</span>
				</>
			) }
		</>
	);
}

/**
 * The switcher as the site prints it for these values.
 *
 * @param {Object}   props
 * @param {Object}   props.options   { layout, open, flags, names, current }.
 * @param {Object[]} props.languages switcherLanguages().
 */
export default function SitePreview( { options: given, languages } ) {
	const options = {
		...given,
		codes: languages.map( ( language ) => language.code ),
	};
	// name_attributes(): the text is in the language itself (native name, short code); with the
	// short code, the native name is the accessible name and the tooltip.
	const nameAttributes = ( language ) => {
		if ( 'native' === options.names ) {
			return { lang: language.code };
		}
		if ( 'code' === options.names ) {
			// The accessible name starts with the visible code (WCAG 2.5.3): "Ro – Română".
			return {
				lang: language.code,
				'aria-label': `${ shortName(
					language.code,
					options.codes
				) } – ${ language.native }`,
				title: language.native,
			};
		}
		return {};
	};
	const active = languages.find( ( language ) => language.active );
	const shown = options.current
		? languages
		: languages.filter( ( language ) => ! language.active );
	const dropdown = 'dropdown' === options.layout;
	if ( ! languages.length || ( ! dropdown && ! shown.length ) ) {
		return (
			<p className="devorba-switcher-settings__empty">
				{ __(
					'Nothing is shown: there is no other language to switch to.',
					'devorba'
				) }
			</p>
		);
	}
	const list = (
		<ul className="devorba-switcher__list">
			{ shown.map( ( language ) => (
				<li
					key={ language.code }
					className={
						'devorba-switcher__item' +
						( language.active ? ' is-active' : '' )
					}
				>
					{ /* As on the site, but going nowhere: the preview has no addresses. */ }
					{ /* eslint-disable-next-line jsx-a11y/anchor-is-valid */ }
					<a
						href="#"
						hrefLang={ language.code }
						{ ...nameAttributes( language ) }
						aria-current={ language.active ? 'true' : undefined }
					>
						{ Label( language, options ) }
					</a>
				</li>
			) ) }
		</ul>
	);
	return (
		// A picture of the switcher: inert and hidden from assistive technology.
		<div
			className="devorba-switcher-settings__preview"
			inert=""
			aria-hidden="true"
		>
			{ dropdown ? (
				<nav
					className={
						'devorba-switcher devorba-switcher--dropdown' +
						( 'hover' === options.open
							? ' devorba-switcher--hover'
							: '' )
					}
					aria-label={ __( 'Language', 'devorba' ) }
				>
					{ /* Shown open: the preview cannot be clicked. */ }
					<details className="devorba-switcher__details" open>
						<summary
							className="devorba-switcher__summary"
							{ ...( 'code' === options.names && active
								? {
										'aria-label': `${ shortName(
											active.code,
											options.codes
										) } – ${ active.native }`,
										title: active.native,
								  }
								: {} ) }
						>
							{ active
								? Label( active, options )
								: __( 'Language', 'devorba' ) }
						</summary>
						{ list }
					</details>
				</nav>
			) : (
				<nav
					className="devorba-switcher devorba-switcher--list"
					aria-label={ __( 'Language', 'devorba' ) }
				>
					{ list }
				</nav>
			) }
		</div>
	);
}
