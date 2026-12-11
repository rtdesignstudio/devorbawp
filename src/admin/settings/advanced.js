/**
 * WordPress dependencies
 */
import { TextareaControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { asMap } from './utils';

/**
 * Text domains from the textarea: one per line or separated by commas (and spaces), as the old
 * Strings screen read them. The server keeps only valid domain characters.
 *
 * @param {string} text Textarea value.
 * @return {string[]} Domains.
 */
export function splitDomains( text ) {
	return text.split( /[\s,]+/ ).filter( ( domain ) => '' !== domain );
}

/**
 * The draft: the switches as 0 / 1, and the domains as the text of the textarea.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const domains = settings.strings_autoregister_domains;
	return {
		hreflang: settings.hreflang ? 1 : 0,
		adjust_ids: settings.adjust_ids ? 1 : 0,
		compat_wpml: settings.compat_wpml ? 1 : 0,
		acf_options_fallback: settings.acf_options_fallback ? 1 : 0,
		delete: asMap( settings.sync ).delete ? 1 : 0,
		strings_autoregister: settings.strings_autoregister ? 1 : 0,
		domains: ( Array.isArray( domains ) ? domains : [] ).join( '\n' ),
	};
}

/**
 * POST /settings/advanced. sync.delete goes under `sync` (the other sync flags are in the
 * Synchronization section and keep their value).
 *
 * @param {Object} draft Draft.
 * @return {Object} Request data.
 */
function payload( draft ) {
	return {
		hreflang: draft.hreflang,
		adjust_ids: draft.adjust_ids,
		compat_wpml: draft.compat_wpml,
		acf_options_fallback: draft.acf_options_fallback,
		sync: { delete: draft.delete },
		strings_autoregister: draft.strings_autoregister,
		strings_autoregister_domains: splitDomains( draft.domains ),
	};
}

/**
 * A group of settings with a heading.
 *
 * @param {Object}  props
 * @param {string}  props.title    Heading.
 * @param {Element} props.children Settings.
 */
function Group( { title, children } ) {
	return (
		<section className="devorba-switches__group">
			<h3 className="devorba-switches__title">{ title }</h3>
			{ children }
		</section>
	);
}

/**
 * The Advanced section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 */
function Edit( { draft, setDraft } ) {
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
	return (
		<div className="devorba-switches">
			<Group title={ __( 'Search engines', 'devorba' ) }>
				{ toggle(
					'hreflang',
					__(
						'Tell search engines about translations (hreflang)',
						'devorba'
					),
					__(
						'Each page lists the addresses of its translations in its head (hreflang alternate links), so search engines show visitors the page in their language.',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Links', 'devorba' ) }>
				{ toggle(
					'adjust_ids',
					__( 'Adjust links to the current language', 'devorba' ),
					__(
						'On the site, links that themes and plugins build to a page in another language point to its translation in the language being read, when there is one. Custom field links and links in field text follow too.',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Custom fields', 'devorba' ) }>
				{ toggle(
					'acf_options_fallback',
					__(
						'Fill empty option fields from the default language',
						'devorba'
					),
					__(
						'ACF and SCF options pages: on the site, a field that has no value in a language shows the value of the default language. Nothing is copied. A field can opt out with its setting “Leave empty in other languages”.',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Compatibility', 'devorba' ) }>
				{ toggle(
					'compat_wpml',
					__( 'WPML compatibility', 'devorba' ),
					__(
						'Themes and plugins written for WPML keep working: DeVorbaWP answers the WPML functions and hooks they use, and prints the language switcher they ask for. Turn it off only when nothing on the site uses them.',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Deleting', 'devorba' ) }>
				{ toggle(
					'delete',
					__(
						'Delete translations together with the original',
						'devorba'
					),
					__(
						'Moving any version of a post to the trash, restoring it or deleting it permanently does the same to all its translations.',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Strings', 'devorba' ) }>
				{ toggle(
					'strings_autoregister',
					__(
						'Register strings automatically while pages are viewed',
						'devorba'
					),
					__(
						'The texts of the text domains below are added to Strings when a page that shows them is viewed, so texts a scan cannot find can be translated too.',
						'devorba'
					)
				) }
				<div className="devorba-switches__indent">
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Text domains to register', 'devorba' ) }
						help={ __(
							'One per line, or separated by commas. For example the text domain of the theme.',
							'devorba'
						) }
						rows={ 3 }
						value={ draft.domains }
						disabled={ ! draft.strings_autoregister }
						onChange={ ( value ) => set( 'domains', value ) }
					/>
				</div>
			</Group>
		</div>
	);
}

export default {
	id: 'advanced',
	title: () => __( 'Advanced', 'devorba' ),
	description: () =>
		__(
			'Search engines, links, compatibility with WPML, deleting translations and registering strings.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
