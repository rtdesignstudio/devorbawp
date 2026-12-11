/**
 * WordPress dependencies
 */
import { Notice, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { asMap, matchesPattern } from './utils';

/**
 * The modes a field can have (Settings::FIELD_MODES), in menu order.
 *
 * @return {Object[]} { value, label, description }.
 */
export function modes() {
	return [
		{
			value: 'ignore',
			label: __( 'Ignore', 'devorba' ),
			description: __(
				'not copied: each translation starts without it.',
				'devorba'
			),
		},
		{
			value: 'copy',
			label: __( 'Copy', 'devorba' ),
			description: __(
				'copied, and kept the same: when the original changes, its translations get the new value.',
				'devorba'
			),
		},
		{
			value: 'copy_once',
			label: __( 'Copy once', 'devorba' ),
			description: __(
				'copied when the translation is created, then each language keeps its own value.',
				'devorba'
			),
		},
		{
			value: 'translate',
			label: __( 'Translate', 'devorba' ),
			description: __(
				'copied when the translation is created, as text to translate in each language.',
				'devorba'
			),
		},
	];
}

/**
 * Label of a mode.
 *
 * @param {string} mode Mode.
 * @return {string} Label.
 */
export function modeLabel( mode ) {
	const found = modes().find( ( item ) => item.value === mode );
	return found ? found.label : mode;
}

/**
 * Label of the place a mode comes from.
 *
 * @param {string} source  'setting', 'acf', 'config', 'default' or an integration slug.
 * @param {string} pattern For a setting made for a pattern: the pattern.
 * @return {string} Label.
 */
export function sourceLabel( source, pattern = '' ) {
	switch ( source ) {
		case 'setting':
			return pattern
				? sprintf(
						/* translators: %s: a custom field key pattern, e.g. price_* */
						__( 'Set here (%s)', 'devorba' ),
						pattern
				  )
				: __( 'Set here', 'devorba' );
		case 'acf':
			return __( 'ACF field', 'devorba' );
		case 'config':
			return __( 'Theme or plugin configuration', 'devorba' );
		case 'default':
			return __( 'Default', 'devorba' );
	}
	return source;
}

/**
 * Label of the "Inherit" choice: the mode the key gets without a setting of its own, and from
 * where.
 *
 * @param {Object} state describe().
 * @return {string} Label.
 */
export function inheritLabel( state ) {
	const mode = modeLabel( state.inheritedMode );
	if ( state.inheritedPattern ) {
		return sprintf(
			/* translators: 1: a field mode (e.g. Translate), 2: a custom field key pattern. */
			__( 'Inherit: %1$s (from %2$s, set here)', 'devorba' ),
			mode,
			state.inheritedPattern
		);
	}
	switch ( state.inheritedSource ) {
		case 'acf':
			return sprintf(
				/* translators: %s: a field mode (e.g. Translate). */
				__( 'Inherit: %s (from the ACF field)', 'devorba' ),
				mode
			);
		case 'config':
			return sprintf(
				/* translators: %s: a field mode (e.g. Translate). */
				__(
					'Inherit: %s (from the theme or plugin configuration)',
					'devorba'
				),
				mode
			);
		case 'default':
			/* translators: %s: a field mode (e.g. Copy once). */
			return sprintf( __( 'Inherit: %s (default)', 'devorba' ), mode );
	}
	return sprintf(
		/* translators: 1: a field mode (e.g. Translate), 2: where it comes from. */
		__( 'Inherit: %1$s (from %2$s)', 'devorba' ),
		mode,
		state.inheritedSource
	);
}

/**
 * A key of the catalog with the draft applied, resolved as FieldModes::mode() does: its own
 * setting, then a pattern set here, then what the catalog says without settings (ACF, the
 * configuration, the default).
 *
 * @param {Object} entry A key of catalog.fields.keys.
 * @param {Object} draft The fields map of the draft.
 * @return {Object} { own, mode, source, pattern, inheritedMode, inheritedSource, inheritedPattern }.
 */
export function describe( entry, draft ) {
	const own = Object.prototype.hasOwnProperty.call( draft, entry.key )
		? draft[ entry.key ]
		: '';
	const pattern =
		Object.keys( draft ).find(
			( candidate ) =>
				candidate !== entry.key &&
				candidate.includes( '*' ) &&
				matchesPattern( candidate, entry.key )
		) || '';
	const inheritedMode = pattern ? draft[ pattern ] : entry.baseMode;
	const inheritedSource = pattern ? 'setting' : entry.baseSource;
	return {
		own,
		mode: own || inheritedMode,
		source: own ? 'setting' : inheritedSource,
		pattern: own ? '' : pattern,
		inheritedMode,
		inheritedSource,
		inheritedPattern: pattern,
	};
}

/**
 * The draft: the field modes set here (exact keys and patterns).
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	return asMap( settings.fields );
}

/**
 * POST /settings/fields. The server merges the map per key ('' removes a key), so only the keys
 * whose mode changed are sent.
 *
 * @param {Object} draft    Draft.
 * @param {Object} settings Saved settings.
 * @return {Object} Request data.
 */
function payload( draft, settings ) {
	const saved = asMap( settings.fields );
	const fields = {};
	new Set( [ ...Object.keys( saved ), ...Object.keys( draft ) ] ).forEach(
		( key ) => {
			const now = Object.prototype.hasOwnProperty.call( draft, key )
				? draft[ key ]
				: '';
			const before = Object.prototype.hasOwnProperty.call( saved, key )
				? saved[ key ]
				: '';
			if ( now !== before ) {
				fields[ key ] = now;
			}
		}
	);
	return { fields };
}

/**
 * Load the field list (DataViews), split from the main bundle: only this section uses it.
 *
 * @return {Promise} The module.
 */
function loadTable() {
	return import( /* webpackChunkName: "fields-table" */ './fields-table' );
}

/**
 * The Fields section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.catalog  Catalog of GET /settings.
 */
function Edit( { draft, setDraft, catalog } ) {
	const [ Table, setTable ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const list = catalog.fields || { keys: [], truncated: false, limit: 0 };

	useEffect( () => {
		let live = true;
		loadTable().then(
			( module ) => live && setTable( () => module.default ),
			() => live && setFailed( true )
		);
		return () => {
			live = false;
		};
	}, [] );

	const setMode = useCallback(
		( key, mode ) =>
			setDraft( ( current ) => {
				const next = { ...current };
				if ( '' === mode ) {
					delete next[ key ];
				} else {
					next[ key ] = mode;
				}
				return next;
			} ),
		[ setDraft ]
	);

	let table;
	if ( failed ) {
		table = (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The list of fields could not be loaded. Reload the page to try again.',
					'devorba'
				) }
			</Notice>
		);
	} else if ( ! Table ) {
		table = (
			<Spinner
				role="img"
				aria-label={ __( 'Loading fields', 'devorba' ) }
			/>
		);
	} else {
		table = (
			<Table keys={ list.keys } draft={ draft } setMode={ setMode } />
		);
	}

	return (
		<div className="devorba-fields">
			<p className="devorba-settings__intro">
				{ __(
					'What happens to each custom field of a post when it is translated:',
					'devorba'
				) }
			</p>
			<ul className="devorba-fields__modes">
				{ modes().map( ( mode ) => (
					<li key={ mode.value }>
						<strong>{ mode.label }</strong>: { mode.description }
					</li>
				) ) }
			</ul>
			<p className="devorba-settings__intro">
				{ __(
					'Without a mode set here, a field follows its ACF field setting, then the language configuration file (wpml-config.xml) of the theme or a plugin, then the default, Copy once.',
					'devorba'
				) }
			</p>
			{ list.truncated && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: the number of custom fields listed. */
						__(
							'Only the first %d custom fields are listed. Fields that have a mode set here or in a configuration file are always listed.',
							'devorba'
						),
						list.limit
					) }
				</Notice>
			) }
			{ table }
		</div>
	);
}

export default {
	id: 'fields',
	title: () => __( 'Fields', 'devorba' ),
	description: () =>
		__(
			'What translations do with custom and ACF fields: copy, translate or leave them out.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
