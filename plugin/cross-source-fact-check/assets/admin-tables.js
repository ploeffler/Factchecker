/*
 * Data tables of events and source evaluation on narrow screens: names every
 * cell after its column, so admin.css can show one block per row. The first
 * cell (the name of the row) goes without a label. The roles keep the table
 * semantics for screen readers when the display changes.
 */
( function () {
	'use strict';

	function each( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	each( document.querySelectorAll( '.wrap table.widefat' ), function ( table ) {
		// A table that scrolls sideways on narrow screens has to be reachable by keyboard.
		if ( window.matchMedia( '(min-width: 601px) and (max-width: 782px)' ).matches ) {
			table.setAttribute( 'tabindex', '0' );
		}
		var head = table.tHead && table.tHead.rows[ 0 ];
		if ( ! head || head.cells.length < 4 || table.parentElement.closest( 'table' ) ) {
			return;
		}
		var names = Array.prototype.map.call( head.cells, function ( cell ) {
			cell.setAttribute( 'role', 'columnheader' );
			return cell.textContent.trim();
		} );
		table.classList.add( 'fc-stack' );
		table.setAttribute( 'role', 'table' );
		head.setAttribute( 'role', 'row' );
		each( table.tBodies, function ( body ) {
			each( body.rows, function ( row ) {
				row.setAttribute( 'role', 'row' );
				each( row.cells, function ( cell, i ) {
					cell.setAttribute( 'role', 'cell' );
					if ( i > 0 && 1 === cell.colSpan && names[ i ] ) {
						cell.setAttribute( 'data-fc-label', names[ i ] );
					}
				} );
			} );
		} );
	} );
}() );
