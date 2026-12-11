/**
 * The Display menu of the Strings screen: a labelled button in the list toolbar that opens the
 * list's view options (density, strings per page, which columns are shown and in what order),
 * instead of DataViews' gear. It edits the same view the table uses (see DEFAULT_LAYOUT in
 * state.js).
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Dropdown,
	ToggleControl,
	// Still experimental in @wordpress/components, and present in WordPress 6.5.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';
import { __, _x, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronUp, layout as layoutIcon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { PER_PAGE_SIZES } from './state';

/**
 * The columns of the list. A locked one is the table's title or description: DataViews shows it
 * by a show* flag and it cannot move; the others are in view.fields, in their order.
 *
 * @return {Object[]} { id, label, flag?, canHide }.
 */
function columns() {
	return [
		{
			id: 'value',
			label: __( 'Original', 'devorba' ),
			flag: 'showTitle',
			canHide: false,
		},
		{
			id: 'meta',
			label: __( 'Context and location', 'devorba' ),
			flag: 'showDescription',
			canHide: true,
		},
		{ id: 'flags', label: __( 'Translations', 'devorba' ), canHide: true },
	];
}

/**
 * One column: a switch that shows or hides it and, for a movable visible one, up and down.
 *
 * @param {Object}   props
 * @param {Object}   props.column   The column.
 * @param {boolean}  props.visible  Shown.
 * @param {boolean}  props.movable  Can be moved (a visible field of view.fields).
 * @param {boolean}  props.isFirst  First of the movable ones.
 * @param {boolean}  props.isLast   Last of the movable ones.
 * @param {Function} props.onToggle Called to show or hide it.
 * @param {Function} props.onMove   Called with -1 (up) or 1 (down).
 */
function ColumnRow( {
	column,
	visible,
	movable,
	isFirst,
	isLast,
	onToggle,
	onMove,
} ) {
	return (
		<li className="devorba-display__column">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ column.label }
				checked={ visible }
				disabled={ ! column.canHide }
				help={ column.canHide ? null : __( 'Always shown', 'devorba' ) }
				onChange={ onToggle }
			/>
			{ movable && (
				<span className="devorba-display__move">
					<Button
						size="small"
						icon={ chevronUp }
						label={ sprintf(
							/* translators: %s: a column of the list. */
							__( 'Move %s up', 'devorba' ),
							column.label
						) }
						disabled={ isFirst }
						accessibleWhenDisabled
						onClick={ () => onMove( -1 ) }
					/>
					<Button
						size="small"
						icon={ chevronDown }
						label={ sprintf(
							/* translators: %s: a column of the list. */
							__( 'Move %s down', 'devorba' ),
							column.label
						) }
						disabled={ isLast }
						accessibleWhenDisabled
						onClick={ () => onMove( 1 ) }
					/>
				</span>
			) }
		</li>
	);
}

/**
 * The Display button and its options.
 *
 * @param {Object}   props
 * @param {Object}   props.layout          The list's view without its page.
 * @param {number}   props.perPage         Strings per page.
 * @param {Function} props.onChangeLayout  Called with the new layout.
 * @param {Function} props.onChangePerPage Called with a page size.
 */
export default function DisplayMenu( {
	layout,
	perPage,
	onChangeLayout,
	onChangePerPage,
} ) {
	const fields = layout.fields || [];
	const all = columns();
	const locked = all.filter( ( column ) => column.flag );
	const movable = fields
		.map( ( id ) => all.find( ( column ) => column.id === id ) )
		.filter( Boolean );
	const hidden = all.filter(
		( column ) => ! column.flag && ! fields.includes( column.id )
	);

	const move = ( index, step ) => {
		const next = [ ...fields ];
		const [ id ] = next.splice( index, 1 );
		next.splice( index + step, 0, id );
		onChangeLayout( { ...layout, fields: next } );
	};

	const options = (
		<div className="devorba-display__body">
			<ToggleGroupControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				isBlock
				label={ __( 'Density', 'devorba' ) }
				value={
					( layout.layout && layout.layout.density ) || 'balanced'
				}
				onChange={ ( density ) =>
					onChangeLayout( {
						...layout,
						layout: { ...layout.layout, density },
					} )
				}
			>
				<ToggleGroupControlOption
					value="comfortable"
					label={ _x(
						'Comfortable',
						'Density option for DataView layout',
						'devorba'
					) }
				/>
				<ToggleGroupControlOption
					value="balanced"
					label={ _x(
						'Balanced',
						'Density option for DataView layout',
						'devorba'
					) }
				/>
				<ToggleGroupControlOption
					value="compact"
					label={ _x(
						'Compact',
						'Density option for DataView layout',
						'devorba'
					) }
				/>
			</ToggleGroupControl>
			<ToggleGroupControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				isBlock
				label={ __( 'Items per page', 'devorba' ) }
				value={ String( perPage ) }
				onChange={ ( value ) =>
					onChangePerPage( parseInt( value, 10 ) )
				}
			>
				{ PER_PAGE_SIZES.map( ( size ) => (
					<ToggleGroupControlOption
						key={ size }
						value={ String( size ) }
						label={ String( size ) }
					/>
				) ) }
			</ToggleGroupControl>
			<fieldset className="devorba-display__columns">
				<legend className="devorba-display__legend">
					{ __( 'Properties', 'devorba' ) }
				</legend>
				<ul className="devorba-display__list">
					{ locked.map( ( column ) => (
						<ColumnRow
							key={ column.id }
							column={ column }
							visible={ false !== layout[ column.flag ] }
							onToggle={ ( on ) =>
								onChangeLayout( {
									...layout,
									[ column.flag ]: on,
								} )
							}
						/>
					) ) }
					{ movable.map( ( column, index ) => (
						<ColumnRow
							key={ column.id }
							column={ column }
							visible
							movable={ movable.length > 1 }
							isFirst={ 0 === index }
							isLast={ index === movable.length - 1 }
							onToggle={ () =>
								onChangeLayout( {
									...layout,
									fields: fields.filter(
										( id ) => id !== column.id
									),
								} )
							}
							onMove={ ( step ) => move( index, step ) }
						/>
					) ) }
					{ hidden.map( ( column ) => (
						<ColumnRow
							key={ column.id }
							column={ column }
							visible={ false }
							onToggle={ () =>
								onChangeLayout( {
									...layout,
									fields: [ ...fields, column.id ],
								} )
							}
						/>
					) ) }
				</ul>
			</fieldset>
		</div>
	);

	return (
		<Dropdown
			className="devorba-display"
			contentClassName="devorba-display__popover"
			popoverProps={ { placement: 'bottom-end' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					variant="secondary"
					icon={ layoutIcon }
					__next40pxDefaultSize
					aria-expanded={ isOpen }
					onClick={ onToggle }
				>
					{ __( 'Display', 'devorba' ) }
				</Button>
			) }
			renderContent={ () => (
				<div
					role="group"
					aria-label={ __( 'Display options', 'devorba' ) }
				>
					{ options }
				</div>
			) }
		/>
	);
}
