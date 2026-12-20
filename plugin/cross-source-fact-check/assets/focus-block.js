( function ( blocks, element, i18n, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;
	blocks.registerBlockType( 'factchecker/focus', {
		title: __( 'Focus topic', 'cross-source-fact-check' ),
		description: __( 'Header and timeline of the events of a focus topic.', 'cross-source-fact-check' ),
		icon: 'flag',
		category: 'widgets',
		attributes: {
			slug: { type: 'string', default: '' },
			count: { type: 'number', default: 20 },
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
						{ title: __( 'Focus topic', 'cross-source-fact-check' ) },
						el( components.TextControl, {
							label: __( 'Slug of the focus topic', 'cross-source-fact-check' ),
							value: props.attributes.slug,
							onChange: function ( value ) {
								props.setAttributes( { slug: value } );
							},
						} ),
						el( components.RangeControl, {
							label: __( 'Number of events', 'cross-source-fact-check' ),
							min: 1,
							max: 50,
							value: props.attributes.count,
							onChange: function ( value ) {
								props.setAttributes( { count: value } );
							},
						} )
					)
				),
				el( serverSideRender, { block: 'factchecker/focus', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
	blocks.registerBlockType( 'factchecker/focus-running', {
		title: __( 'Running focus topics', 'cross-source-fact-check' ),
		icon: 'flag',
		category: 'widgets',
		edit: function () {
			return el( serverSideRender, { block: 'factchecker/focus-running' } );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
