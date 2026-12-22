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
		attributes: {
			count: { type: 'number', default: 50 },
			order: { type: 'string', default: 'reports' },
			layout: { type: 'string', default: 'simple' },
			columns: { type: 'number', default: 3 },
			image: { type: 'boolean', default: false },
			image_shape: { type: 'string', default: 'wide' },
			title: { type: 'boolean', default: true },
			subtitle: { type: 'boolean', default: false },
			count_show: { type: 'boolean', default: true },
			date: { type: 'boolean', default: false }
		},
		edit: function ( props ) {
			return el(
				element.Fragment,
				null,
				el( blockEditor.InspectorControls, null, listControls( props, true ) ),
				el( serverSideRender, { block: 'factchecker/focus-running', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
	var listControls = function ( props, running ) {
		var a = props.attributes;
		var set = function ( key ) {
			return function ( value ) {
				var patch = {};
				patch[ key ] = value;
				props.setAttributes( patch );
			};
		};
		return el(
			components.PanelBody,
			{ title: __( 'Focus topic list', 'cross-source-fact-check' ), initialOpen: true },
			el( components.RangeControl, { label: __( 'Number of topics', 'cross-source-fact-check' ), min: 1, max: 50, value: a.count, onChange: set( 'count' ) } ),
			el( components.SelectControl, { label: __( 'Order', 'cross-source-fact-check' ), value: a.order, onChange: set( 'order' ), options: [
				{ label: __( 'Most reports', 'cross-source-fact-check' ), value: 'reports' },
				{ label: __( 'Most recent', 'cross-source-fact-check' ), value: 'recent' },
				{ label: __( 'Name', 'cross-source-fact-check' ), value: 'name' }
			] } ),
			running ? null : el( components.SelectControl, { label: __( 'Topics shown', 'cross-source-fact-check' ), value: a.status, onChange: set( 'status' ), options: [
				{ label: __( 'All topics', 'cross-source-fact-check' ), value: 'all' },
				{ label: __( 'Running topics only', 'cross-source-fact-check' ), value: 'running' }
			] } ),
			el( components.SelectControl, { label: __( 'Layout', 'cross-source-fact-check' ), value: a.layout, onChange: set( 'layout' ), options: [
				running ? { label: __( 'Simple list', 'cross-source-fact-check' ), value: 'simple' } : null,
				{ label: __( 'Grid', 'cross-source-fact-check' ), value: 'grid' },
				{ label: __( 'List', 'cross-source-fact-check' ), value: 'list' },
				{ label: __( 'Cards', 'cross-source-fact-check' ), value: 'cards' }
			].filter( Boolean ) } ),
			el( components.RangeControl, { label: __( 'Columns (grid)', 'cross-source-fact-check' ), min: 1, max: 4, value: a.columns, onChange: set( 'columns' ) } ),
			el( components.ToggleControl, { label: __( 'Show picture', 'cross-source-fact-check' ), checked: a.image, onChange: set( 'image' ) } ),
			el( components.SelectControl, { label: __( 'Picture shape', 'cross-source-fact-check' ), value: a.image_shape, onChange: set( 'image_shape' ), options: [
				{ label: __( 'Wide', 'cross-source-fact-check' ), value: 'wide' },
				{ label: __( 'Square', 'cross-source-fact-check' ), value: 'square' },
				{ label: __( 'Round', 'cross-source-fact-check' ), value: 'round' }
			] } ),
			el( components.ToggleControl, { label: __( 'Show title', 'cross-source-fact-check' ), checked: a.title, onChange: set( 'title' ) } ),
			el( components.ToggleControl, { label: __( 'Show subtitle (description)', 'cross-source-fact-check' ), checked: a.subtitle, onChange: set( 'subtitle' ) } ),
			el( components.ToggleControl, { label: __( 'Show number of reports', 'cross-source-fact-check' ), checked: a.count_show, onChange: set( 'count_show' ) } ),
			el( components.ToggleControl, { label: __( 'Show date of latest report', 'cross-source-fact-check' ), checked: a.date, onChange: set( 'date' ) } )
		);
	};
	blocks.registerBlockType( 'factchecker/focus-list', {
		title: __( 'Focus topic list', 'cross-source-fact-check' ),
		description: __( 'Overview of the focus topics with pictures, titles and counters.', 'cross-source-fact-check' ),
		icon: 'list-view',
		category: 'widgets',
		attributes: {
			count: { type: 'number', default: 12 },
			order: { type: 'string', default: 'reports' },
			status: { type: 'string', default: 'all' },
			layout: { type: 'string', default: 'grid' },
			columns: { type: 'number', default: 3 },
			image: { type: 'boolean', default: false },
			image_shape: { type: 'string', default: 'wide' },
			title: { type: 'boolean', default: true },
			subtitle: { type: 'boolean', default: false },
			count_show: { type: 'boolean', default: true },
			date: { type: 'boolean', default: false }
		},
		edit: function ( props ) {
			return el(
				element.Fragment,
				null,
				el( blockEditor.InspectorControls, null, listControls( props ) ),
				el( serverSideRender, { block: 'factchecker/focus-list', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
