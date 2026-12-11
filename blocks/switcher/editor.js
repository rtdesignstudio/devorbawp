( function ( wp ) {
	const el = wp.element.createElement;
	const __ = wp.i18n.__;

	/*
	 * Every attribute is optional: one left unset follows DeVorbaWP → Settings → Language switcher.
	 * The choice "Site setting" ('') unsets it.
	 */
	function choice( props, name, label, options ) {
		const value = props.attributes[ name ];
		return el( wp.components.SelectControl, {
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			label,
			value: undefined === value ? '' : String( value ),
			options: [
				{ label: __( 'Site setting', 'devorba' ), value: '' },
			].concat( options ),
			onChange( v ) {
				const update = {};
				if ( '' === v ) {
					update[ name ] = undefined;
				} else if ( 'true' === v || 'false' === v ) {
					update[ name ] = 'true' === v;
				} else {
					update[ name ] = v;
				}
				props.setAttributes( update );
			},
		} );
	}

	function yesNo( yes, no ) {
		return [
			{ label: yes, value: 'true' },
			{ label: no, value: 'false' },
		];
	}

	wp.blocks.registerBlockType( 'devorba/switcher', {
		edit( props ) {
			const attrs = props.attributes;
			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el(
					wp.blockEditor.InspectorControls,
					null,
					el(
						wp.components.PanelBody,
						{ title: __( 'Language switcher', 'devorba' ) },
						el(
							'p',
							null,
							__(
								'Each choice left on “Site setting” follows DeVorbaWP → Settings → Language switcher.',
								'devorba'
							)
						),
						choice( props, 'layout', __( 'Layout', 'devorba' ), [
							{ label: __( 'List', 'devorba' ), value: 'list' },
							{
								label: __( 'Dropdown', 'devorba' ),
								value: 'dropdown',
							},
						] ),
						choice(
							props,
							'dropdownOpen',
							__( 'Dropdown opens', 'devorba' ),
							[
								{
									label: __( 'On click', 'devorba' ),
									value: 'click',
								},
								{
									label: __( 'On hover', 'devorba' ),
									value: 'hover',
								},
							]
						),
						choice(
							props,
							'flags',
							__( 'Flags', 'devorba' ),
							yesNo(
								__( 'Show', 'devorba' ),
								__( 'Hide', 'devorba' )
							)
						),
						choice(
							props,
							'names',
							__( 'Language names', 'devorba' ),
							[
								{
									label: __( 'Native name', 'devorba' ),
									value: 'native',
								},
								{
									label: __(
										'Name in the language being read',
										'devorba'
									),
									value: 'current',
								},
								{
									label: __( 'Both', 'devorba' ),
									value: 'both',
								},
								{
									label: __(
										'Short code (Ro, En)',
										'devorba'
									),
									value: 'code',
								},
							]
						),
						choice(
							props,
							'showCurrent',
							__( 'Current language', 'devorba' ),
							yesNo(
								__( 'Show', 'devorba' ),
								__( 'Hide', 'devorba' )
							)
						),
						choice(
							props,
							'skipMissing',
							__( 'Languages without a translation', 'devorba' ),
							yesNo(
								__( 'Hide', 'devorba' ),
								__(
									'Show (link to their home page)',
									'devorba'
								)
							)
						)
					)
				),
				el( wp.serverSideRender, {
					block: 'devorba/switcher',
					attributes: attrs,
				} )
			);
		},
		save() {
			return null;
		},
	} );
} )( window.wp );
