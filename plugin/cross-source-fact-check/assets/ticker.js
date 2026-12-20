( function () {
	document.querySelectorAll( '.fc-ticker-pause' ).forEach( function ( button ) {
		var ticker = button.closest( '.fc-ticker' );
		button.hidden = false;
		button.addEventListener( 'click', function () {
			var paused = ticker.classList.toggle( 'fc-ticker-paused' );
			button.setAttribute( 'aria-pressed', paused ? 'true' : 'false' );
			button.textContent = paused ? button.getAttribute( 'data-play' ) : button.getAttribute( 'data-pause' );
		} );
	} );
}() );
