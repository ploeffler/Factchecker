( function ( blocks, element, serverSideRender ) {
	blocks.registerBlockType( 'factchecker/eilmeldung', {
		title: 'Eilmeldungen',
		icon: 'megaphone',
		category: 'widgets',
		edit: function () {
			return element.createElement( serverSideRender, { block: 'factchecker/eilmeldung' } );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.serverSideRender );
