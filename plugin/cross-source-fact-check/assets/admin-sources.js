/*
 * Cross-Source Fact Check: side panel on the list of sources.
 * A click on a row (or the row action "Details") opens the main fields next to
 * the list. Escape closes it, Tab stays inside, focus returns to the row.
 */
( function () {
	'use strict';
	var cfg = window.fcSources;
	var drawer = document.getElementById( 'fc-drawer' );
	if ( ! cfg || ! drawer ) {
		return;
	}
	var body = drawer.querySelector( '.fc-drawer-body' );
	var title = drawer.querySelector( '#fc-drawer-title' );
	var opener = null;
	var currentId = 0;

	function post( action, data ) {
		var form = new FormData();
		form.append( 'action', 'factchecker_source_' + action );
		form.append( 'nonce', cfg.nonce );
		Object.keys( data ).forEach( function ( key ) {
			form.append( key, data[ key ] );
		} );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: form } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || cfg.text.failed );
				}
				return json.data;
			} );
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			node.setAttribute( key, attrs[ key ] );
		} );
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function field( id, label, input ) {
		var wrap = el( 'p', { 'class': 'fc-drawer-field' } );
		wrap.appendChild( el( 'label', { 'for': id }, label ) );
		wrap.appendChild( input );
		return wrap;
	}

	function say( text, isError ) {
		var box = body.querySelector( '.fc-drawer-message' );
		if ( box ) {
			box.textContent = text;
			box.className = 'fc-drawer-message' + ( isError ? ' is-error' : '' );
		}
	}

	function render( data ) {
		currentId = data.id;
		title.textContent = data.title;
		body.textContent = '';
		var l = data.labels;
		var name = el( 'input', { type: 'text', id: 'fc-d-title', 'class': 'widefat', value: data.title } );
		var feed = el( 'input', { type: 'url', id: 'fc-d-feed', 'class': 'widefat', value: data.feed_url } );
		if ( data.web ) {
			feed.setAttribute( 'readonly', 'readonly' );
		}
		var folder = el( 'select', { id: 'fc-d-folder', 'class': 'widefat' } );
		folder.appendChild( el( 'option', { value: '0' }, l.none ) );
		data.folders.forEach( function ( f ) {
			var option = el( 'option', { value: String( f.id ) }, f.name );
			if ( f.id === data.folder ) {
				option.selected = true;
			}
			folder.appendChild( option );
		} );
		var interval = el( 'input', { type: 'number', id: 'fc-d-interval', min: '1', max: '1440', value: String( data.interval ) } );
		var active = el( 'input', { type: 'checkbox', id: 'fc-d-active' } );
		active.checked = data.active;
		var fulltext = el( 'input', { type: 'checkbox', id: 'fc-d-fulltext' } );
		fulltext.checked = data.fulltext;

		body.appendChild( el( 'p', { 'class': 'fc-drawer-status' }, data.status ) );
		body.appendChild( field( 'fc-d-title', l.title, name ) );
		body.appendChild( field( 'fc-d-feed', l.feed, feed ) );
		if ( data.web ) {
			body.appendChild( el( 'p', { 'class': 'description' }, l.webnote ) );
		}
		body.appendChild( field( 'fc-d-folder', l.folder, folder ) );
		body.appendChild( field( 'fc-d-interval', l.interval, interval ) );
		var checks = el( 'p', { 'class': 'fc-drawer-checks' } );
		var a = el( 'label' ); a.appendChild( active ); a.appendChild( document.createTextNode( ' ' + l.active ) );
		var f = el( 'label' ); f.appendChild( fulltext ); f.appendChild( document.createTextNode( ' ' + l.fulltext ) );
		checks.appendChild( a ); checks.appendChild( el( 'br' ) ); checks.appendChild( f );
		body.appendChild( checks );

		var buttons = el( 'p', { 'class': 'fc-drawer-buttons' } );
		var save = el( 'button', { type: 'button', 'class': 'button button-primary' }, l.save );
		var fetchNow = el( 'button', { type: 'button', 'class': 'button' }, l.fetch );
		var test = el( 'button', { type: 'button', 'class': 'button' }, l.test );
		if ( data.web ) {
			test.disabled = true;
		}
		buttons.appendChild( save ); buttons.appendChild( fetchNow ); buttons.appendChild( test );
		body.appendChild( buttons );
		body.appendChild( el( 'p', { 'class': 'fc-drawer-message', role: 'status' } ) );
		body.appendChild( el( 'p', {} ) ).appendChild( el( 'a', { href: data.edit_url }, l.advanced ) );

		save.addEventListener( 'click', function () {
			say( cfg.text.working );
			post( 'save', {
				id: currentId,
				title: name.value,
				feed_url: feed.value,
				folder: folder.value,
				interval: interval.value,
				active: active.checked ? '1' : '0',
				fulltext: fulltext.checked ? '1' : '0'
			} ).then( function ( saved ) {
				updateRow( saved );
				render( saved );
				say( cfg.text.saved );
			} ).catch( function ( e ) { say( e.message, true ); } );
		} );
		fetchNow.addEventListener( 'click', function () {
			say( cfg.text.working );
			post( 'fetch', { id: currentId } ).then( function ( r ) {
				body.querySelector( '.fc-drawer-status' ).textContent = r.status;
				say( r.message );
			} ).catch( function ( e ) { say( e.message, true ); } );
		} );
		test.addEventListener( 'click', function () {
			say( cfg.text.working );
			post( 'test', { id: currentId, feed_url: feed.value } ).then( function ( r ) {
				say( r.message );
			} ).catch( function ( e ) { say( e.message, true ); } );
		} );
		name.focus();
	}

	function updateRow( data ) {
		var row = document.getElementById( 'post-' + data.id );
		if ( ! row ) {
			return;
		}
		var link = row.querySelector( '.row-title' );
		if ( link ) {
			link.textContent = data.title;
		}
	}

	function open( id, from ) {
		opener = from || document.activeElement;
		drawer.hidden = false;
		document.body.classList.add( 'fc-drawer-open' );
		title.textContent = cfg.text.loading;
		body.textContent = '';
		post( 'get', { id: id } ).then( render ).catch( function ( e ) {
			body.textContent = e.message;
		} );
		drawer.focus();
	}

	function close() {
		drawer.hidden = true;
		document.body.classList.remove( 'fc-drawer-open' );
		if ( opener && document.body.contains( opener ) ) {
			opener.focus();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.fc-open-drawer' );
		if ( button ) {
			event.preventDefault();
			open( button.getAttribute( 'data-id' ), button );
			return;
		}
		if ( event.target.closest( '.fc-drawer-close' ) ) {
			close();
			return;
		}
		var row = event.target.closest( 'tr.type-fc_source' );
		if ( row && ! event.target.closest( 'a, button, input, select, textarea, label, .row-actions, .check-column' ) && ! drawer.contains( event.target ) ) {
			open( row.id.replace( 'post-', '' ), row.querySelector( '.row-title' ) );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( drawer.hidden ) {
			return;
		}
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
			return;
		}
		if ( 'Tab' === event.key ) {
			var items = drawer.querySelectorAll( 'a[href], button:not([disabled]), input:not([readonly]):not([disabled]), select' );
			if ( ! items.length ) {
				return;
			}
			var first = items[ 0 ];
			var last = items[ items.length - 1 ];
			if ( event.shiftKey && ( document.activeElement === first || document.activeElement === drawer ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		}
	} );
}() );
