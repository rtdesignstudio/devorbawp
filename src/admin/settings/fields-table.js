/**
 * The list of the Fields section, in its own chunk (loaded by fields.js with import()): it is the
 * only part of Overview and Settings that uses DataViews, which is large.
 */

/**
 * WordPress dependencies
 */
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { SelectControl } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { describe, inheritLabel, modes, sourceLabel } from './fields';

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 50,
	sort: { field: 'key', direction: 'asc' },
	titleField: 'key',
	fields: [ 'mode', 'source' ],
	layout: {},
};

const LAYOUTS = { table: {} };

/**
 * The field list: key, mode (editable) and where the mode comes from, with search, filters and
 * pages, all in the browser (the catalog sends every key at once, at most a few hundred).
 *
 * @param {Object}   props
 * @param {Object[]} props.keys    catalog.fields.keys.
 * @param {Object}   props.draft   The fields map of the draft.
 * @param {Function} props.setMode ( key, mode ) => void; '' removes the key's own mode.
 */
export default function FieldsTable( { keys, draft, setMode } ) {
	const [ view, setView ] = useState( DEFAULT_VIEW );

	const items = useMemo(
		() =>
			keys.map( ( entry ) => ( {
				...entry,
				id: entry.key,
				state: describe( entry, draft ),
			} ) ),
		[ keys, draft ]
	);

	const fields = useMemo( () => {
		const modeElements = modes().map( ( mode ) => ( {
			value: mode.value,
			label: mode.label,
		} ) );
		const sources = [ 'setting', 'acf', 'config', 'default' ];
		keys.forEach( ( entry ) => {
			if ( ! sources.includes( entry.baseSource ) ) {
				sources.push( entry.baseSource );
			}
		} );
		return [
			{
				id: 'key',
				label: __( 'Custom field', 'devorba' ),
				enableGlobalSearch: true,
				enableHiding: false,
				getValue: ( { item } ) => item.key,
				render: ( { item } ) => <code>{ item.key }</code>,
			},
			{
				id: 'mode',
				label: __( 'Mode', 'devorba' ),
				enableHiding: false,
				elements: modeElements,
				filterBy: { operators: [ 'isAny' ], isPrimary: true },
				getValue: ( { item } ) => item.state.mode,
				render: ( { item } ) => (
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						hideLabelFromVision
						label={ sprintf(
							/* translators: %s: a custom field key. */
							__( 'Mode of %s', 'devorba' ),
							item.key
						) }
						value={ item.state.own }
						options={ [
							{ value: '', label: inheritLabel( item.state ) },
							...modeElements,
						] }
						onChange={ ( mode ) => setMode( item.key, mode ) }
					/>
				),
			},
			{
				id: 'source',
				label: __( 'Mode set by', 'devorba' ),
				elements: sources.map( ( source ) => ( {
					value: source,
					label: sourceLabel( source ),
				} ) ),
				filterBy: { operators: [ 'isAny' ] },
				getValue: ( { item } ) => item.state.source,
				render: ( { item } ) =>
					sourceLabel( item.state.source, item.state.pattern ),
			},
		];
	}, [ keys, setMode ] );

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ items, view, fields ]
	);

	return (
		<div className="devorba-fields__list">
			<DataViews
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ setView }
				paginationInfo={ paginationInfo }
				defaultLayouts={ LAYOUTS }
				searchLabel={ __( 'Search fields', 'devorba' ) }
			/>
		</div>
	);
}
