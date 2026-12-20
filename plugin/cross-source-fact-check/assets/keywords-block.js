( function ( blocks, element, i18n, serverSideRender, components, blockEditor ) {
	var el = element.createElement;
	blocks.registerBlockType( 'factchecker/keywords', {
		title: i18n.__( 'Top keywords', 'cross-source-fact-check' ),
		icon: 'tag',
		category: 'widgets',
		attributes: {
			count: { type: 'number', default: 20 },
			days: { type: 'number', default: 7 },
			min: { type: 'number', default: 2 },
			number: { type: 'boolean', default: false },
		},
		edit: function ( props ) {
			var a = props.attributes;
			function num( name, label ) {
				return el( components.TextControl, {
					type: 'number',
					label: label,
					value: a[ name ],
					onChange: function ( v ) {
						var o = {};
						o[ name ] = parseInt( v, 10 ) || 0;
						props.setAttributes( o );
					},
				} );
			}
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: i18n.__( 'Top keywords', 'cross-source-fact-check' ) },
						num( 'count', i18n.__( 'Number of keywords', 'cross-source-fact-check' ) ),
						num( 'days', i18n.__( 'Days (0 = all)', 'cross-source-fact-check' ) ),
						num( 'min', i18n.__( 'At least this many posts', 'cross-source-fact-check' ) ),
						el( components.ToggleControl, {
							label: i18n.__( 'Show the number of posts', 'cross-source-fact-check' ),
							checked: !! a.number,
							onChange: function ( v ) {
								props.setAttributes( { number: v } );
							},
						} )
					)
				),
				el( serverSideRender, { block: 'factchecker/keywords', attributes: a } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.serverSideRender, window.wp.components, window.wp.blockEditor );
