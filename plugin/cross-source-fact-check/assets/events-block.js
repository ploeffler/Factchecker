( function ( blocks, element, i18n, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;
	blocks.registerBlockType( 'factchecker/events', {
		title: __( 'Checked events', 'cross-source-fact-check' ),
		description: __( 'Latest events with rating, claims and outlets.', 'cross-source-fact-check' ),
		icon: 'list-view',
		category: 'widgets',
		attributes: {
			count: { type: 'number', default: 10 },
			filters: { type: 'boolean', default: true },
			style: { type: 'string', default: '' },
		},
		edit: function ( props ) {
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Settings', 'cross-source-fact-check' ) },
						el( components.RangeControl, {
							label: __( 'Number of events', 'cross-source-fact-check' ),
							min: 1,
							max: 50,
							value: props.attributes.count,
							onChange: function ( value ) {
								props.setAttributes( { count: value } );
							},
						} ),
						el( components.ToggleControl, {
							label: __( 'Let visitors filter by section, rating and country', 'cross-source-fact-check' ),
							checked: props.attributes.filters,
							onChange: function ( value ) {
								props.setAttributes( { filters: value } );
							},
						} ),
						el( components.SelectControl, {
							label: __( 'Display style', 'cross-source-fact-check' ),
							value: props.attributes.style,
							options: [
								{ label: __( 'As in the settings', 'cross-source-fact-check' ), value: '' },
								{ label: __( 'Default', 'cross-source-fact-check' ), value: 'mixed' },
								{ label: 'A', value: 'a' },
								{ label: 'B', value: 'b' },
								{ label: 'C', value: 'c' },
							],
							onChange: function ( value ) {
								props.setAttributes( { style: value } );
							},
						} )
					)
				),
				el( serverSideRender, { block: 'factchecker/events', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
