( function ( blocks, element, i18n, serverSideRender ) {
	blocks.registerBlockType( 'factchecker/breaking', {
		title: i18n.__( 'Breaking news alerts', 'cross-source-fact-check' ),
		icon: 'megaphone',
		category: 'widgets',
		edit: function () {
			return element.createElement( serverSideRender, { block: 'factchecker/breaking' } );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.serverSideRender );
