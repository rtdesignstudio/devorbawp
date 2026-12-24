/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	SelectControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getConfig } from '../store';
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
		latin_slugs: settings.latin_slugs ? 1 : 0,
		untranslated: 'redirect' === settings.untranslated ? 'redirect' : '404',
		adjust_ids: settings.adjust_ids ? 1 : 0,
		compat_wpml: settings.compat_wpml ? 1 : 0,
		acf_options_fallback: settings.acf_options_fallback ? 1 : 0,
		acf_options_per_language: settings.acf_options_per_language ? 1 : 0,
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
		latin_slugs: draft.latin_slugs,
		untranslated: draft.untranslated,
		adjust_ids: draft.adjust_ids,
		compat_wpml: draft.compat_wpml,
		acf_options_fallback: draft.acf_options_fallback,
		acf_options_per_language: draft.acf_options_per_language,
		sync: { delete: draft.delete },
		strings_autoregister: draft.strings_autoregister,
		strings_autoregister_domains: splitDomains( draft.domains ),
	};
}

/**
 * The choices of the setting `untranslated`, with their help.
 *
 * @return {Object[]} value, label, help.
 */
function untranslatedChoices() {
	return [
		{
			value: '404',
			label: __( 'Show “Not found”', 'devorba' ),
			help: __(
				'An address in another language whose content is not translated into it answers “Not found” (404).',
				'devorba'
			),
		},
		{
			value: 'redirect',
			label: __( 'Redirect to the default language', 'devorba' ),
			help: __(
				'An address in another language whose content is not translated into it is redirected (301) to the page in the default language, or to its translation when it has one under another address. The home of a language whose front page is not translated goes to the main home. This is what WPML does.',
				'devorba'
			),
		},
	];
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
 * "Resync products": POST /woo/resync until no product is left (a batch per request), with the
 * progress. A run that stopped (error, closed page) can be continued from where the server's
 * cursor is ("Continue the resync"), or started again from the first product. While another
 * request resyncs, the server answers busy and the run stops with a message.
 *
 * @param {Object}  props
 * @param {boolean} props.unfinished A resync stopped before the end (catalog.woocommerceResume).
 */
function ResyncProducts( { unfinished } ) {
	const [ busy, setBusy ] = useState( false );
	const [ status, setStatus ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ canContinue, setCanContinue ] = useState( !! unfinished );
	const namespace = getConfig().restNamespace || 'devorba/v1';
	const run = async ( fromStart ) => {
		setBusy( true );
		setError( '' );
		setStatus( '' );
		let done = 0;
		let start = fromStart;
		try {
			for (;;) {
				const result = await apiFetch( {
					path: `/${ namespace }/woo/resync`,
					method: 'POST',
					data: { start },
				} );
				start = false;
				if ( result.busy ) {
					// Another tab or request is resyncing: nothing was done here. Its cursor is
					// kept, so this one can continue once it is over.
					setCanContinue( true );
					setError(
						__(
							'Another resync is running. Try again when it is done.',
							'devorba'
						)
					);
					break;
				}
				done += Number( result.done ) || 0;
				const remaining = Number( result.remaining ) || 0;
				if ( 0 === remaining ) {
					setCanContinue( false );
					let finished = '';
					if ( 0 === done ) {
						// Continued after the last product: the earlier run did everything.
						finished = fromStart
							? __(
									'Nothing to resync: no product has a translation yet.',
									'devorba'
							  )
							: __( 'The resync is finished.', 'devorba' );
					}
					setStatus(
						finished ||
							sprintf(
								/* translators: %d: number of products. */
								_n(
									'Done: %d product resynced.',
									'Done: %d products resynced.',
									done,
									'devorba'
								),
								done
							)
					);
					break;
				}
				setStatus(
					sprintf(
						/* translators: 1: products resynced so far, 2: all products to resync. */
						_n(
							'Resynced %1$d of %2$d product…',
							'Resynced %1$d of %2$d products…',
							done + remaining,
							'devorba'
						),
						done,
						done + remaining
					)
				);
			}
		} catch ( failure ) {
			// The server keeps its place: the run can be continued.
			setCanContinue( true );
			setError(
				( failure && failure.message ) ||
					__(
						'The products could not be resynced. Try again.',
						'devorba'
					)
			);
		} finally {
			setBusy( false );
		}
	};
	return (
		<div className="devorba-switches__action">
			<p className="devorba-switches__help">
				{ __(
					'Saves every original product again, so its translations get the copied fields (prices, SKU, stock settings), the missing variations and the store lookup data. Translations made before WooCommerce support are repaired this way; the texts of the translations are kept.',
					'devorba'
				) }
			</p>
			{ canContinue && (
				<Button
					variant="primary"
					onClick={ () => run( false ) }
					isBusy={ busy }
					disabled={ busy }
				>
					{ __( 'Continue the resync', 'devorba' ) }
				</Button>
			) }{ ' ' }
			<Button
				variant="secondary"
				onClick={ () => run( true ) }
				isBusy={ busy }
				disabled={ busy }
			>
				{ canContinue
					? __( 'Start again', 'devorba' )
					: __( 'Resync products', 'devorba' ) }
			</Button>
			{ status && (
				<p className="devorba-switches__status" aria-live="polite">
					{ status }
				</p>
			) }
			{ error && (
				<p className="devorba-switches__status" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}

/**
 * The Advanced section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.settings Saved settings.
 * @param {Object}   props.catalog  Catalog (woocommerce: WooCommerce is active).
 */
function Edit( { draft, setDraft, settings, catalog } ) {
	// Products are translated only with two languages or more.
	const translated =
		!! settings &&
		Array.isArray( settings.languages ) &&
		settings.languages.length > 1;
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
				{ toggle(
					'latin_slugs',
					__(
						'Latin letters in the addresses of Cyrillic content',
						'devorba'
					),
					__(
						'New Russian, Ukrainian or Bulgarian content gets an address like /ru/prodaja-doma/. Addresses that exist do not change; to convert them, with redirects, run: wp devorba latin-slugs',
						'devorba'
					)
				) }
			</Group>
			<Group title={ __( 'Missing translations', 'devorba' ) }>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Content that is not translated', 'devorba' ) }
					help={
						(
							untranslatedChoices().find(
								( choice ) =>
									choice.value === draft.untranslated
							) || {}
						).help
					}
					value={ draft.untranslated }
					options={ untranslatedChoices().map(
						( { value, label } ) => ( { value, label } )
					) }
					onChange={ ( value ) => set( 'untranslated', value ) }
				/>
			</Group>
			<Group title={ __( 'Links and IDs', 'devorba' ) }>
				{ toggle(
					'adjust_ids',
					__(
						'Adjust links and IDs to the current language',
						'devorba'
					),
					__(
						'On the site, a page, post or term of another language that themes and plugins name by its ID gives its translation in the language being read, when there is one: links, query arguments (categories, tags, posts), terms read by ID and ACF relationship, post object, page link and taxonomy values, as WPML’s “Adjust IDs”. Custom field links and links in field text follow too. Never in the admin.',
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
				{ toggle(
					'acf_options_per_language',
					__(
						'ACF options pages: every language has its own values (as ACFML)',
						'devorba'
					),
					__(
						'Fields set to Copy or Don’t translate are read and saved per language too, as ACFML did. Off: they share the value of the default language. The WPML import turns it on for sites that used ACFML.',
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
			{ catalog && catalog.woocommerce && (
				<Group title={ __( 'WooCommerce', 'devorba' ) }>
					{ translated ? (
						<ResyncProducts
							unfinished={ !! catalog.woocommerceResume }
						/>
					) : (
						<p className="devorba-switches__help">
							{ __(
								'Resync products becomes available once a second language is active.',
								'devorba'
							) }
						</p>
					) }
				</Group>
			) }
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
			'Search engines, missing translations, links, compatibility with WPML, deleting translations and registering strings.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
