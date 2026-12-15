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
 * The post type a type follows while it has no setting of its own (WooCommerce attribute
 * taxonomies follow products), from the catalog.
 *
 * @param {Object} object  A type of the catalog.
 * @param {Object} catalog Catalog.
 * @return {Object|undefined} The followed post type.
 */
function followed( object, catalog ) {
	return object.follows
		? ( catalog.postTypes || [] ).find(
				( type ) => type.name === object.follows
		  )
		: undefined;
}

/**
 * What a type is without a setting of its own: what it follows, else the configuration.
 *
 * @param {Object} draft   Draft.
 * @param {Object} object  A type of the catalog.
 * @param {Object} catalog Catalog.
 * @return {boolean|null} Translated, or null when nothing decides it.
 */
function baseline( draft, object, catalog ) {
	const leader = followed( object, catalog );
	if ( leader ) {
		return translated( draft, GROUPS[ 0 ], leader, catalog );
	}
	return null === object.config || undefined === object.config
		? null
		: !! object.config;
}

/**
 * Whether a type is translated with the draft (the setting wins over the configuration, as in
 * Settings::translatable(); a type that follows another one is translated with it, as in
 * Integrations\Woocommerce\Types).
 *
 * @param {Object} draft   Draft.
 * @param {Object} group   One of GROUPS.
 * @param {Object} object  A type of the catalog.
 * @param {Object} catalog Catalog.
 * @return {boolean} Translated.
 */
function translated( draft, group, object, catalog ) {
	const map = draft[ group.key ];
	return explicit( map, object.name )
		? !! map[ object.name ]
		: !! baseline( draft, object, catalog );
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
				! translated( draft, group, object, catalog )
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
 * What a type follows says about it.
 *
 * @param {Object} leader The followed post type.
 * @return {string} Sentence.
 */
function followSays( leader ) {
	return sprintf(
		/* translators: %s: a post type name, e.g. Products. */
		__( 'It follows %s: translated when they are translated.', 'devorba' ),
		leader.label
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
 * @param {Object}   props.catalog  Catalog.
 * @param {Object}   props.known    catalogLanguages().
 */
function TypeRow( {
	group,
	object,
	draft,
	setDraft,
	settings,
	catalog,
	known,
} ) {
	const map = draft[ group.key ];
	const isExplicit = explicit( map, object.name );
	const leader = followed( object, catalog );
	const base = baseline( draft, object, catalog );
	const fromConfig = null !== base;
	const locked = fromConfig && ! isExplicit;
	const isOn = translated( draft, group, object, catalog );
	const langs = slugLanguages( settings );
	const urlBase = object.slug || object.name;
	const says = leader ? followSays( leader ) : configSays( object );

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
	const agrees = fromConfig && isOn === base;
	let help;
	if ( locked ) {
		help = leader
			? says
			: `${ says } ${ __( 'It follows that file.', 'devorba' ) }`;
	} else if ( fromConfig ) {
		help = `${ says } ${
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
							{ urlBase }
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
							setChoice( base ? 1 : 0 );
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
							urlBase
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
								placeholder={ urlBase }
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
 * Groups with a heading of their own (the catalog's `group` of a type).
 */
const OWN_GROUPS = [ 'woocommerce' ];

/**
 * Whether a type is shown under a group of its own rather than in its post types or taxonomies
 * list.
 *
 * @param {Object} object A type of the catalog.
 * @return {boolean} In its own group.
 */
function knownGroup( object ) {
	return OWN_GROUPS.includes( object.group );
}

/**
 * The types of the catalog a section lists, with the settings group of each.
 *
 * @param {Object}   catalog Catalog.
 * @param {Function} keep    ( object, group ) => boolean.
 * @return {Object[]} [ { group, object } ].
 */
function rowsOf( catalog, keep ) {
	const rows = [];
	GROUPS.forEach( ( group ) => {
		( catalog[ group.catalog ] || [] ).forEach( ( object ) => {
			if ( keep( object, group ) ) {
				rows.push( { group, object } );
			}
		} );
	} );
	return rows;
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
	const sections = [
		{
			id: 'post_types',
			title: __( 'Content types', 'devorba' ),
			description: __(
				'Pages, posts and the types added by the theme or plugins.',
				'devorba'
			),
			rows: rowsOf(
				catalog,
				( object, group ) =>
					'post_types' === group.key && ! knownGroup( object )
			),
		},
		{
			id: 'taxonomies',
			title: __( 'Taxonomies', 'devorba' ),
			description: __(
				'Categories, tags and the other ways of grouping content.',
				'devorba'
			),
			rows: rowsOf(
				catalog,
				( object, group ) =>
					'taxonomies' === group.key && ! knownGroup( object )
			),
		},
		{
			id: 'woocommerce',
			title: __( 'WooCommerce', 'devorba' ),
			description: __(
				'Products, their categories, tags and attributes. Variations follow their product; shipping classes and coupons are the same in every language.',
				'devorba'
			),
			rows: rowsOf(
				catalog,
				( object ) => 'woocommerce' === object.group
			),
		},
	].filter( ( section ) => section.rows.length > 0 );
	return (
		<div className="devorba-content">
			<p className="devorba-settings__intro">
				{ __(
					'Turn on translation for what should have a version in each language. What is not translated is the same in every language.',
					'devorba'
				) }
			</p>
			{ catalog.shopOff && (
				<p className="devorba-content__note devorba-content__shop-off">
					{ __(
						'Shop content is translated when WooCommerce translation is on (Settings → Integrations).',
						'devorba'
					) }
				</p>
			) }
			{ sections.map( ( section ) => (
				<section
					key={ section.id }
					className="devorba-content__group"
					aria-labelledby={ `devorba-content-${ section.id }` }
				>
					<h3
						id={ `devorba-content-${ section.id }` }
						className="devorba-content__title"
					>
						{ section.title }
					</h3>
					<p className="devorba-content__note">
						{ section.description }
					</p>
					<ul className="devorba-content__list">
						{ section.rows.map( ( { group, object } ) => (
							<TypeRow
								key={ `${ group.key }:${ object.name }` }
								group={ group }
								object={ object }
								draft={ draft }
								setDraft={ setDraft }
								settings={ settings }
								catalog={ catalog }
								known={ known }
							/>
						) ) }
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
