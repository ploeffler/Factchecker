( function ( blocks, element, i18n, serverSideRender, components, blockEditor ) {
	blocks.registerBlockType( 'factchecker/breaking', {
		title: i18n.__( 'Breaking news alerts', 'cross-source-fact-check' ),
		icon: 'megaphone',
		category: 'widgets',
		attributes: { style: { type: 'string', default: '' } },
		edit: function ( props ) {
			var control = element.createElement( components.SelectControl, {
				label: i18n.__( 'Display', 'cross-source-fact-check' ),
				value: props.attributes.style,
				options: [
					{ label: i18n.__( 'List', 'cross-source-fact-check' ), value: '' },
					{ label: i18n.__( 'Ticker', 'cross-source-fact-check' ), value: 'ticker' },
				],
				onChange: function ( value ) {
					props.setAttributes( { style: value } );
				},
			} );
			return element.createElement(
				element.Fragment,
				null,
				element.createElement( blockEditor.InspectorControls, null, element.createElement( components.PanelBody, { title: i18n.__( 'Breaking news', 'cross-source-fact-check' ) }, control ) ),
				element.createElement( serverSideRender, { block: 'factchecker/breaking', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.serverSideRender, window.wp.components, window.wp.blockEditor );
