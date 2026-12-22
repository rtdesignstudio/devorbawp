/**
 * The list of strings, in its own chunk (loaded by screens/strings.js with import()): DataViews is
 * large and only the lists use it. Pages come from the server (GET /strings, the page size of the
 * Display panel); the filters and the search live in the screen's toolbar, not in DataViews.
 */

/**
 * WordPress dependencies
 */
import { DataViews } from '@wordpress/dataviews/wp';
import { VisuallyHidden } from '@wordpress/components';
import { useEffect, useMemo, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from '../components/flag';
import { languageName } from '../store';
import {
	DEFAULT_LAYOUT,
	formatStatus,
	isTranslated,
	ownTranslation,
	PER_PAGE,
} from './state';

const LAYOUTS = { table: {} };

/**
 * One flag per language: full when the string is translated into it, faded when not.
 *
 * @param {Object}   props
 * @param {Object}   props.item  A string.
 * @param {string[]} props.langs Languages.
 */
function Flags( { item, langs } ) {
	return (
		<span className="devorba-strings__flags">
			{ langs.map( ( code ) => {
				const done = isTranslated( item, code );
				const own =
					done &&
					!! ownTranslation( item, code ) &&
					! ( item.translations && item.translations[ code ] );
				const unsafe = 'unsafe' === formatStatus( item, code );
				let label;
				if ( unsafe ) {
					label = sprintf(
						/* translators: %s: a language name. */
						__( '%s: translated, but not shown', 'devorba' ),
						languageName( code )
					);
				} else if ( own ) {
					/* translators: %s: a language name. */
					label = sprintf(
						__( '%s: translated by its own file', 'devorba' ),
						languageName( code )
					);
				} else if ( done ) {
					/* translators: %s: a language name. */
					label = sprintf(
						__( '%s: translated', 'devorba' ),
						languageName( code )
					);
				} else {
					/* translators: %s: a language name. */
					label = sprintf(
						__( '%s: not translated', 'devorba' ),
						languageName( code )
					);
				}
				return (
					<span
						key={ code }
						className={
							'devorba-strings__flag ' +
							( done ? 'is-translated' : 'is-missing' )
						}
						title={ label }
					>
						<Flag code={ code } size={ 16 } />
						<VisuallyHidden>{ label }</VisuallyHidden>
					</span>
				);
			} ) }
		</span>
	);
}

/**
 * The strings of one page.
 *
 * @param {Object}   props
 * @param {Object[]} props.items             Strings of the page.
 * @param {number}   props.total             Strings of the filter.
 * @param {number}   props.page              Page.
 * @param {boolean}  props.isLoading         A request is running.
 * @param {string[]} props.langs             Target languages.
 * @param {number}   props.currentId         String open in the panel.
 * @param {number[]} props.unsaved           Ids of the strings with unsaved changes.
 * @param {Function} props.onOpen            Called with a string to open it.
 * @param {Function} props.onChangePage      Called with a page.
 * @param {boolean}  props.canSelect         Strings can be selected (for deletion).
 * @param {string[]} props.selection         Ids of the selected strings.
 * @param {Function} props.onChangeSelection Called with the selected ids.
 * @param {Function} props.onDelete          Called with ids to delete (after a confirmation).
 * @param {Function} props.onSetWhere        Called with ids and "admin" or "front" to mark them.
 * @param {Object}   props.layout            The view without its page (see DEFAULT_LAYOUT).
 * @param {number}   props.perPage           Strings per page.
 * @param {Function} props.onChangeLayout    Called with a new layout (a change made in the table).
 */
export default function StringsList( {
	items,
	total,
	page,
	isLoading,
	langs,
	currentId,
	unsaved = [],
	onOpen,
	onChangePage,
	canSelect,
	selection,
	onChangeSelection,
	onDelete,
	onSetWhere = () => {},
	layout = DEFAULT_LAYOUT,
	perPage = PER_PAGE,
	onChangeLayout = () => {},
} ) {
	const ref = useRef( null );
	const view = useMemo(
		() => ( {
			...layout,
			search: '',
			filters: [],
			page,
			perPage,
		} ),
		[ layout, page, perPage ]
	);

	// DataViews names the header checkbox "Select all": say what it selects. It has no prop for
	// that, so the label is set after every render (DataViews sets it again when it changes).
	const ids = items.map( ( item ) => String( item.id ) );
	const allSelected =
		ids.length > 0 && ids.every( ( id ) => selection.includes( id ) );
	const allLabel = allSelected
		? __( 'Deselect all strings on this page', 'devorba' )
		: __( 'Select all strings on this page', 'devorba' );
	useEffect( () => {
		const box =
			ref.current &&
			ref.current.querySelector(
				'.dataviews-view-table-selection-checkbox input'
			);
		if ( box && box.getAttribute( 'aria-label' ) !== allLabel ) {
			box.setAttribute( 'aria-label', allLabel );
		}
	} );

	const fields = useMemo(
		() => [
			{
				id: 'value',
				label: __( 'Original', 'devorba' ),
				enableHiding: false,
				enableSorting: false,
				// DataViews names each row's checkbox with this value (the cell shows render()).
				getValue: ( { item } ) =>
					sprintf(
						/* translators: %s: the original text of a string. */
						__( 'Select %s', 'devorba' ),
						item.value
					),
				render: ( { item } ) => (
					<span
						className={
							'devorba-strings__original' +
							( item.id === currentId ? ' is-current' : '' )
						}
						aria-current={
							item.id === currentId ? 'true' : undefined
						}
					>
						{ item.value }
					</span>
				),
			},
			{
				id: 'meta',
				label: __( 'Context and location', 'devorba' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					[ item.context, ( item.locations || [] )[ 0 ] ]
						.filter( Boolean )
						.join( ' · ' ),
				render: ( { item } ) => {
					const location = ( item.locations || [] )[ 0 ];
					const draft = unsaved.includes( item.id );
					const unsafe = langs.some(
						( code ) => 'unsafe' === formatStatus( item, code )
					);
					if (
						! item.context &&
						! location &&
						! draft &&
						! unsafe &&
						! item.adminOnly
					) {
						return null;
					}
					return (
						<span className="devorba-strings__meta">
							{ item.adminOnly && (
								<span className="devorba-badge devorba-strings__admin-only">
									{ __( 'Admin only', 'devorba' ) }
								</span>
							) }
							{ unsafe && (
								<span className="devorba-badge devorba-strings__not-shown">
									{ __( 'Translation not shown', 'devorba' ) }
								</span>
							) }
							{ draft && (
								<span className="devorba-badge devorba-strings__unsaved">
									{ __( 'Unsaved changes', 'devorba' ) }
								</span>
							) }
							{ item.context }
							{ item.context && location && ' · ' }
							{ location && <code>{ location }</code> }
						</span>
					);
				},
			},
			{
				id: 'flags',
				label: __( 'Translations', 'devorba' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					langs.filter( ( code ) => isTranslated( item, code ) )
						.length,
				render: ( { item } ) => <Flags item={ item } langs={ langs } />,
			},
		],
		[ langs, currentId, unsaved ]
	);

	const actions = useMemo(
		() =>
			canSelect
				? [
						{
							id: 'mark-admin',
							label: __( 'Mark as admin only', 'devorba' ),
							supportsBulk: true,
							isEligible: ( item ) => ! item.adminOnly,
							callback: ( selected ) =>
								onSetWhere(
									selected.map( ( item ) => item.id ),
									'admin'
								),
						},
						{
							id: 'mark-front',
							label: __( 'Mark as shown on the site', 'devorba' ),
							supportsBulk: true,
							isEligible: ( item ) => !! item.adminOnly,
							callback: ( selected ) =>
								onSetWhere(
									selected.map( ( item ) => item.id ),
									'front'
								),
						},
						{
							id: 'delete',
							label: __( 'Delete', 'devorba' ),
							isDestructive: true,
							supportsBulk: true,
							callback: ( selected ) =>
								onDelete( selected.map( ( item ) => item.id ) ),
						},
				  ]
				: [],
		[ canSelect, onDelete, onSetWhere ]
	);

	return (
		<div ref={ ref } className="devorba-strings__table">
			<DataViews
				data={ items }
				fields={ fields }
				view={ view }
				onChangeView={ ( next ) => {
					const { page: nextPage, ...rest } = next;
					const nextLayout = {
						type: rest.type,
						fields: rest.fields,
						titleField: rest.titleField,
						descriptionField: rest.descriptionField,
						showTitle: rest.showTitle,
						showDescription: rest.showDescription,
						layout: rest.layout,
					};
					if (
						JSON.stringify( nextLayout ) !==
						JSON.stringify( layout )
					) {
						onChangeLayout( nextLayout );
					}
					if ( nextPage && nextPage !== page ) {
						onChangePage( nextPage );
					}
				} }
				search={ false }
				actions={ actions }
				isLoading={ isLoading }
				paginationInfo={ {
					totalItems: total,
					totalPages: Math.max( 1, Math.ceil( total / perPage ) ),
				} }
				defaultLayouts={ LAYOUTS }
				getItemId={ ( item ) => String( item.id ) }
				isItemClickable={ () => true }
				onClickItem={ onOpen }
				selection={ canSelect ? selection : [] }
				onChangeSelection={ canSelect ? onChangeSelection : () => {} }
			/>
		</div>
	);
}
