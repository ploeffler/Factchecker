( function ( blocks, element, i18n, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;
	var data = window.factcheckerHomeFeed || {};
	var choices = function ( label, list ) {
		return [ { label: label, value: '' } ].concat( list || [] );
	};
	var setter = function ( props ) {
		return function ( key ) {
			return function ( value ) {
				var patch = {};
				patch[ key ] = value;
				props.setAttributes( patch );
			};
		};
	};
	blocks.registerBlockType( 'factchecker/home-feed', {
		title: __( 'Front page feed', 'cross-source-fact-check' ),
		description: __( 'Rows of cards and lists with the latest reports.', 'cross-source-fact-check' ),
		icon: 'grid-view',
		category: 'widgets',
		attributes: {
			rows: { type: 'number', default: 9 },
			cycle: { type: 'string', default: 'cards3,list5,cards4' },
			columns: { type: 'number', default: 0 },
			image: { type: 'boolean', default: true },
			title: { type: 'boolean', default: true },
			subtitle: { type: 'string', default: 'auto' },
			date: { type: 'boolean', default: true },
			time: { type: 'boolean', default: true },
			auto: { type: 'boolean', default: true },
			source: { type: 'boolean', default: true },
			ressort: { type: 'string', default: '' },
			focus: { type: 'string', default: '' }
		},
		edit: function ( props ) {
			var set = setter( props );
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Rows', 'cross-source-fact-check' ), initialOpen: true },
						el( components.RangeControl, {
							label: __( 'Number of rows', 'cross-source-fact-check' ),
							min: 1,
							max: 30,
							value: props.attributes.rows,
							onChange: set( 'rows' )
						} ),
						el( components.TextControl, {
							label: __( 'Cycle of rows', 'cross-source-fact-check' ),
							value: props.attributes.cycle,
							onChange: set( 'cycle' ),
							help: __( 'One row per entry: cards3 for three cards, list5 for five list lines. The cycle repeats until the number of rows is reached.', 'cross-source-fact-check' )
						} )
					),
					el(
						components.PanelBody,
						{ title: __( 'Cards', 'cross-source-fact-check' ), initialOpen: false },
						el( components.RangeControl, {
							label: __( 'Columns', 'cross-source-fact-check' ),
							min: 0,
							max: 4,
							value: props.attributes.columns,
							onChange: set( 'columns' ),
							help: __( '0 keeps the default look: three columns, four cards side by side.', 'cross-source-fact-check' )
						} ),
						el( components.ToggleControl, {
							label: __( 'Show picture', 'cross-source-fact-check' ),
							checked: props.attributes.image,
							onChange: set( 'image' )
						} ),
						el( components.ToggleControl, {
							label: __( 'Show title', 'cross-source-fact-check' ),
							checked: props.attributes.title,
							onChange: set( 'title' )
						} ),
						el( components.SelectControl, {
							label: __( 'Subtitle', 'cross-source-fact-check' ),
							value: props.attributes.subtitle,
							onChange: set( 'subtitle' ),
							options: [
								{ label: __( 'Automatic: lists only', 'cross-source-fact-check' ), value: 'auto' },
								{ label: __( 'Show', 'cross-source-fact-check' ), value: '1' },
								{ label: __( 'Hide', 'cross-source-fact-check' ), value: '0' }
							]
						} ),
						el( components.ToggleControl, {
							label: __( 'Show date', 'cross-source-fact-check' ),
							checked: props.attributes.date,
							onChange: set( 'date' )
						} ),
						el( components.ToggleControl, {
							label: __( 'Show time', 'cross-source-fact-check' ),
							checked: props.attributes.time,
							onChange: set( 'time' )
						} ),
						el( components.ToggleControl, {
							label: __( 'Show “Created automatically”', 'cross-source-fact-check' ),
							checked: props.attributes.auto,
							onChange: set( 'auto' )
						} ),
						el( components.ToggleControl, {
							label: __( 'Show source and folder', 'cross-source-fact-check' ),
							checked: props.attributes.source,
							onChange: set( 'source' )
						} )
					),
					el(
						components.PanelBody,
						{ title: __( 'Filters', 'cross-source-fact-check' ), initialOpen: false },
						el( components.SelectControl, {
							label: __( 'Section', 'cross-source-fact-check' ),
							value: props.attributes.ressort,
							onChange: set( 'ressort' ),
							options: choices( __( 'All sections', 'cross-source-fact-check' ), data.ressorts )
						} ),
						el( components.SelectControl, {
							label: __( 'Focus topic', 'cross-source-fact-check' ),
							value: props.attributes.focus,
							onChange: set( 'focus' ),
							options: choices( __( 'All focus topics', 'cross-source-fact-check' ), data.focus )
						} )
					)
				),
				el( serverSideRender, { block: 'factchecker/home-feed', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
