/**
 * WordPress dependencies
 */
import { Button, TextControl, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from '../components/flag';
import { asMap, catalogLanguages, nativeName } from './utils';

/**
 * The two groups of the section: settings key, catalog key, slugs key.
 */
const GROUPS = [
	{ key: 'post_types', catalog: 'postTypes', kind: 'post_type' },
	{ key: 'taxonomies', catalog: 'taxonomies', kind: 'taxonomy' },
];

/**
 * The draft of the section: the explicit choices (1 / 0; a type missing from the map follows the
 * XML configuration) and the translated slugs.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const slugs = asMap( settings.slugs );
	const draft = { slugs: {} };
	GROUPS.forEach( ( group ) => {
		draft[ group.key ] = asMap( settings[ group.key ] );
		draft.slugs[ group.kind ] = {};
		Object.entries( asMap( slugs[ group.kind ] ) ).forEach(
			( [ name, byLang ] ) => {
				draft.slugs[ group.kind ][ name ] = asMap( byLang );
			}
		);
	} );
	return draft;
}

/**
 * Whether the draft has its own choice for a type (else the type follows the configuration).
 *
 * @param {Object} map  post_types or taxonomies of the draft.
 * @param {string} name Type name.
 * @return {boolean} Explicit.
 */
function explicit( map, name ) {
	return Object.prototype.hasOwnProperty.call( map, name );
}

/**
 * Whether a type is translated with the draft (the setting wins over the configuration, as in
 * Settings::translatable()).
 *
 * @param {Object} map    post_types or taxonomies of the draft.
 * @param {Object} object A type of the catalog.
 * @return {boolean} Translated.
 */
function translated( map, object ) {
	return explicit( map, object.name )
		? !! map[ object.name ]
		: !! object.config;
}

/**
 * Languages that get translated slugs: the active ones but the default.
 *
 * @param {Object} settings Saved settings.
 * @return {string[]} Codes.
 */
function slugLanguages( settings ) {
	return settings.languages.filter(
		( code ) => code !== settings.default_language
	);
}

/**
 * POST /settings/content. post_types and taxonomies are replaced as a whole by the server
 * (SettingsCatalog::apply(): a public type missing from the map goes back to following the
 * configuration), so the full maps are sent. Slugs are merged per type: only the types shown with
 * slug fields are sent, with every language.
 *
 * @param {Object} draft    Draft.
 * @param {Object} settings Saved settings.
 * @param {Object} catalog  Catalog.
 * @return {Object} Request data.
 */
function payload( draft, settings, catalog ) {
	const langs = slugLanguages( settings );
	const slugs = {};
	GROUPS.forEach( ( group ) => {
		slugs[ group.kind ] = {};
		if ( ! langs.length ) {
			return;
		}
		( catalog[ group.catalog ] || [] ).forEach( ( object ) => {
			if (
				! object.rewrite ||
				! translated( draft[ group.key ], object )
			) {
				return;
			}
			const stored = asMap( draft.slugs[ group.kind ][ object.name ] );
			slugs[ group.kind ][ object.name ] = {};
			langs.forEach( ( lang ) => {
				slugs[ group.kind ][ object.name ][ lang ] =
					stored[ lang ] || '';
			} );
		} );
	} );
	return {
		post_types: draft.post_types,
		taxonomies: draft.taxonomies,
		slugs,
	};
}

/**
 * A slug as the user reads it: WordPress stores non-Latin slugs percent-encoded
 * (sanitize_title()). Only the saved value is decoded for display, and it is sent back untouched
 * until the field is edited, so the server keeps it byte-identical; an edited one is encoded again
 * by the server. What the user types is shown as typed.
 *
 * @param {string} slug Stored slug.
 * @return {string} Decoded slug, or the stored one when it is not valid encoding.
 */
function decodeSlug( slug ) {
	try {
		return decodeURIComponent( slug );
	} catch ( error ) {
		return slug;
	}
}

/**
 * What the configuration file says about a type.
 *
 * @param {Object} object A type of the catalog.
 * @return {string} Sentence.
 */
function configSays( object ) {
	return object.config
		? __(
				'The language configuration file (wpml-config.xml) of the theme or a plugin sets it as translated.',
				'devorba'
		  )
		: __(
				'The language configuration file (wpml-config.xml) of the theme or a plugin sets it as not translated.',
				'devorba'
		  );
}

/**
 * One post type or taxonomy: its switch and, when translated and it has URLs, its slugs.
 *
 * @param {Object}   props
 * @param {Object}   props.group    One of GROUPS.
 * @param {Object}   props.object   A type of the catalog.
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.settings Saved settings.
 * @param {Object}   props.known    catalogLanguages().
 */
function TypeRow( { group, object, draft, setDraft, settings, known } ) {
	const map = draft[ group.key ];
	const isExplicit = explicit( map, object.name );
	const fromConfig = null !== object.config && undefined !== object.config;
	const locked = fromConfig && ! isExplicit;
	const isOn = translated( map, object );
	const langs = slugLanguages( settings );

	const setChoice = ( value ) =>
		setDraft( ( current ) => {
			const next = { ...current[ group.key ] };
			if ( null === value ) {
				delete next[ object.name ];
			} else {
				next[ object.name ] = value;
			}
			return { ...current, [ group.key ]: next };
		} );

	// '' removes the language, as on the server: clearing a field leaves no change behind.
	const setSlug = ( lang, value ) =>
		setDraft( ( current ) => {
			const kind = { ...current.slugs[ group.kind ] };
			const byLang = { ...asMap( kind[ object.name ] ) };
			if ( '' === value ) {
				delete byLang[ lang ];
			} else {
				byLang[ lang ] = value;
			}
			if ( Object.keys( byLang ).length ) {
				kind[ object.name ] = byLang;
			} else {
				delete kind[ object.name ];
			}
			return {
				...current,
				slugs: { ...current.slugs, [ group.kind ]: kind },
			};
		} );

	// The help says what the switch does now; "Follow the configuration" is offered only when
	// following it would change the type (a type no configuration mentions has nothing to follow:
	// the switch alone decides).
	const agrees = fromConfig && isOn === !! object.config;
	let help;
	if ( locked ) {
		help = `${ configSays( object ) } ${ __(
			'It follows that file.',
			'devorba'
		) }`;
	} else if ( fromConfig ) {
		help = `${ configSays( object ) } ${
			agrees
				? __( 'This setting agrees with it.', 'devorba' )
				: __( 'This setting overrides it.', 'devorba' )
		}`;
	} else if ( isOn ) {
		help = __(
			'Translated: each item can have a version in every language.',
			'devorba'
		);
	} else {
		help = __(
			'Not translated: its items are the same in every language.',
			'devorba'
		);
	}
	const showConfigAction = locked || ( fromConfig && ! agrees );

	const stored = asMap( draft.slugs[ group.kind ][ object.name ] );
	const saved = asMap(
		asMap( asMap( settings.slugs )[ group.kind ] )[ object.name ]
	);
	// The saved slug is shown decoded; typing that decoded text back restores the saved value,
	// so it does not count as a change.
	const shown = ( lang ) => {
		const value = stored[ lang ] || '';
		return value && value === saved[ lang ] ? decodeSlug( value ) : value;
	};
	const typed = ( lang, value ) =>
		saved[ lang ] && value === decodeSlug( saved[ lang ] )
			? saved[ lang ]
			: value;

	return (
		<li className="devorba-content__row">
			<ToggleControl
				__nextHasNoMarginBottom
				label={
					<>
						{ object.label }{ ' ' }
						<span className="devorba-content__slug">
							{ object.name }
						</span>
					</>
				}
				help={ help }
				checked={ isOn }
				disabled={ locked }
				onChange={ ( on ) => setChoice( on ? 1 : 0 ) }
			/>
			{ showConfigAction && (
				<Button
					className="devorba-content__config-action"
					variant="link"
					aria-label={
						locked
							? sprintf(
									/* translators: %s: a post type or taxonomy name. */
									__(
										'Override the configuration for %s',
										'devorba'
									),
									object.label
							  )
							: sprintf(
									/* translators: %s: a post type or taxonomy name. */
									__(
										'Follow the configuration for %s',
										'devorba'
									),
									object.label
							  )
					}
					onClick={ () => {
						if ( locked ) {
							setChoice( object.config ? 1 : 0 );
						} else {
							setChoice( null );
						}
					} }
				>
					{ locked
						? __( 'Override the configuration', 'devorba' )
						: __( 'Follow the configuration', 'devorba' ) }
				</Button>
			) }
			{ isOn && object.rewrite && langs.length > 0 && (
				<fieldset className="devorba-content__slugs">
					<legend>{ __( 'Translated URL slug', 'devorba' ) }</legend>
					<p className="devorba-content__note">
						{ sprintf(
							/* translators: %s: a post type or taxonomy slug. */
							__(
								'The part of the address that names this type, “%s” in the default language. Leave it empty to keep the same slug.',
								'devorba'
							),
							object.name
						) }
					</p>
					{ langs.map( ( lang ) => (
						<div
							key={ lang }
							className="devorba-content__slug-field"
						>
							<span
								className="devorba-content__slug-language"
								aria-hidden="true"
							>
								<Flag
									code={ lang }
									src={ known[ lang ] && known[ lang ].flag }
									size={ 18 }
								/>
								{ nativeName( known, lang ) }
							</span>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								hideLabelFromVision
								label={ sprintf(
									/* translators: 1: a post type or taxonomy name, 2: a language name. */
									__( 'Slug of %1$s in %2$s', 'devorba' ),
									object.label,
									nativeName( known, lang )
								) }
								value={ shown( lang ) }
								placeholder={ object.name }
								onChange={ ( value ) =>
									setSlug( lang, typed( lang, value ) )
								}
							/>
						</div>
					) ) }
				</fieldset>
			) }
		</li>
	);
}

/**
 * The Content section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.settings Saved settings.
 * @param {Object}   props.catalog  Catalog of GET /settings.
 */
function Edit( { draft, setDraft, settings, catalog } ) {
	const known = catalogLanguages( catalog );
	const titles = {
		post_types: {
			title: __( 'Content types', 'devorba' ),
			description: __(
				'Pages, posts and the types added by the theme or plugins.',
				'devorba'
			),
		},
		taxonomies: {
			title: __( 'Taxonomies', 'devorba' ),
			description: __(
				'Categories, tags and the other ways of grouping content.',
				'devorba'
			),
		},
	};
	return (
		<div className="devorba-content">
			<p className="devorba-settings__intro">
				{ __(
					'Turn on translation for what should have a version in each language. What is not translated is the same in every language.',
					'devorba'
				) }
			</p>
			{ GROUPS.map( ( group ) => (
				<section
					key={ group.key }
					className="devorba-content__group"
					aria-labelledby={ `devorba-content-${ group.key }` }
				>
					<h3
						id={ `devorba-content-${ group.key }` }
						className="devorba-content__title"
					>
						{ titles[ group.key ].title }
					</h3>
					<p className="devorba-content__note">
						{ titles[ group.key ].description }
					</p>
					<ul className="devorba-content__list">
						{ ( catalog[ group.catalog ] || [] ).map(
							( object ) => (
								<TypeRow
									key={ object.name }
									group={ group }
									object={ object }
									draft={ draft }
									setDraft={ setDraft }
									settings={ settings }
									known={ known }
								/>
							)
						) }
					</ul>
				</section>
			) ) }
		</div>
	);
}

export default {
	id: 'content',
	title: () => __( 'Content', 'devorba' ),
	description: () =>
		__(
			'Which content types and taxonomies are translated, and their translated URL slugs.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
