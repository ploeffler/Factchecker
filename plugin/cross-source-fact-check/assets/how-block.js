( function ( blocks, element, i18n, serverSideRender ) {
	blocks.registerBlockType( 'factchecker/how', {
		title: i18n.__( 'How does FactChecker work?', 'cross-source-fact-check' ),
		icon: 'info-outline',
		category: 'widgets',
		edit: function () {
			return element.createElement( serverSideRender, { block: 'factchecker/how' } );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.serverSideRender );
