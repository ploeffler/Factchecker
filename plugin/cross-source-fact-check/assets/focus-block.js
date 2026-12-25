( function ( blocks, element, i18n, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;
	var designPreview = function ( shapes ) {
		return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 160 112">' + '<rect width="160" height="112" fill="#fff"/>' + shapes + '</svg>' );
	};
	var designChoices = [
		{
			value: 'a',
			label: __( 'A – Picture on top', 'cross-source-fact-check' ),
			help: __( 'Large picture above, then title, status line and the events (the classic output).', 'cross-source-fact-check' ),
			image: designPreview(
				'<rect x="4" y="4" width="152" height="44" rx="3" fill="#a7aaad"/>' +
				'<rect x="4" y="56" width="100" height="8" rx="2" fill="#50575e"/>' +
				'<rect x="4" y="69" width="62" height="4" rx="2" fill="#c3c4c7"/>' +
				'<rect x="4" y="80" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="91" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="102" width="152" height="7" rx="2" fill="#dcdcde"/>'
			),
		},
		{
			value: 'b',
			recommended: true,
			label: __( 'B – Picture on the left', 'cross-source-fact-check' ),
			help: __( 'Small picture on the left, title and first sentence on the right, events across the full width.', 'cross-source-fact-check' ),
			image: designPreview(
				'<rect x="4" y="4" width="43" height="43" rx="3" fill="#a7aaad"/>' +
				'<rect x="55" y="8" width="101" height="8" rx="2" fill="#50575e"/>' +
				'<rect x="55" y="21" width="88" height="4" rx="2" fill="#c3c4c7"/>' +
				'<rect x="55" y="29" width="72" height="4" rx="2" fill="#c3c4c7"/>' +
				'<rect x="4" y="56" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="67" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="78" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="91" width="152" height="14" rx="2" fill="none" stroke="#dcdcde"/>' +
				'<rect x="70" y="97" width="20" height="3" rx="1.5" fill="#c3c4c7"/>'
			),
		},
		{
			value: 'c',
			label: __( 'C – Picture on the right', 'cross-source-fact-check' ),
			help: __( 'Small picture on the right, title and first sentence on the left, events across the full width.', 'cross-source-fact-check' ),
			image: designPreview(
				'<rect x="113" y="4" width="43" height="43" rx="3" fill="#a7aaad"/>' +
				'<rect x="4" y="8" width="101" height="8" rx="2" fill="#50575e"/>' +
				'<rect x="4" y="21" width="88" height="4" rx="2" fill="#c3c4c7"/>' +
				'<rect x="4" y="29" width="72" height="4" rx="2" fill="#c3c4c7"/>' +
				'<rect x="4" y="56" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="67" width="152" height="7" rx="2" fill="#dcdcde"/>' +
				'<rect x="4" y="78" width="152" height="7" rx="2" fill="#dcdcde"/>'
			),
		},
	];
	var designControl = function ( props ) {
		var current = props.attributes.design;
		var chosen = designChoices[ 1 ];
		var tiles = designChoices.map( function ( choice ) {
			var selected = choice.value === current;
			if ( selected ) {
				chosen = choice;
			}
			return el(
				'button',
				{
					key: choice.value,
					type: 'button',
					role: 'radio',
					'aria-checked': selected,
					onClick: function () {
						props.setAttributes( { design: choice.value } );
					},
					style: {
						display: 'block',
						width: '100%',
						height: 'auto',
						padding: '4px',
						margin: 0,
						textAlign: 'left',
						color: 'inherit',
						background: selected ? '#f0f6fc' : '#fff',
						border: '1px solid ' + ( selected ? '#2271b1' : '#dcdcde' ),
						borderRadius: '4px',
						boxShadow: selected ? '0 0 0 1px #2271b1' : 'none',
						cursor: 'pointer',
					},
				},
				el( 'img', { src: choice.image, alt: '', style: { display: 'block', width: '100%', height: 'auto', borderRadius: '2px' } } ),
				el( 'span', { style: { display: 'block', marginTop: '4px', fontSize: '11px', fontWeight: selected ? 600 : 400 } }, choice.label ),
				choice.recommended ? el( 'span', { style: { display: 'block', fontSize: '10px', color: '#2271b1' } }, __( 'Recommended', 'cross-source-fact-check' ) ) : null
			);
		} );
		return el(
			components.PanelBody,
			{ title: __( 'Design', 'cross-source-fact-check' ), initialOpen: true },
			el( 'div', { role: 'radiogroup', 'aria-label': __( 'Design of the focus block', 'cross-source-fact-check' ), style: { display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: '8px' } }, tiles ),
			el( 'p', { style: { marginTop: '8px', marginBottom: 0, fontSize: '11px', color: '#646970' } }, chosen.help )
		);
	};
	blocks.registerBlockType( 'factchecker/focus', {
		title: __( 'Focus topic', 'cross-source-fact-check' ),
		description: __( 'Header and timeline of the events of a focus topic.', 'cross-source-fact-check' ),
		icon: 'flag',
		category: 'widgets',
		attributes: {
			slug: { type: 'string', default: '' },
			count: { type: 'number', default: 50 },
			design: { type: 'string', default: 'b' },
			visible: { type: 'number', default: 0 },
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
						} ),
						el( components.RangeControl, {
							label: __( 'Rows before the accordion', 'cross-source-fact-check' ),
							help: __( '0 shows all events without an accordion.', 'cross-source-fact-check' ),
							min: 0,
							max: 50,
							value: props.attributes.visible,
							onChange: function ( value ) {
								props.setAttributes( { visible: value } );
							},
						} )
					),
					designControl( props )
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
