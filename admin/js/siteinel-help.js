/**
 * Help tab: copy a text with one click.
 */
( function () {
	'use strict';

	var status = document.getElementById( 'siteinel-copied' );
	if ( ! status ) {
		return;
	}

	// Without https, or in an old browser, there is no clipboard API: select the text and copy that.
	function copySelected( source ) {
		var selection = window.getSelection();
		selection.selectAllChildren( source );
		var done = false;
		try {
			done = document.execCommand( 'copy' );
		} catch ( e ) {} // eslint-disable-line no-empty
		if ( done ) {
			selection.removeAllRanges();
		}
		return done;
	}

	document.querySelectorAll( '[data-siteinel-copy]' ).forEach( function ( button ) {
		var label = button.textContent;
		var timer;
		button.hidden = false;
		button.addEventListener( 'click', function () {
			var source = document.getElementById( button.getAttribute( 'data-siteinel-copy' ) );
			function say( done ) {
				var text = status.getAttribute( done ? 'data-copied' : 'data-failed' );
				// Emptied first, so that the same words are read out again.
				status.textContent = '';
				setTimeout( function () {
					status.textContent = text;
				}, 50 );
				button.textContent = done ? text : label;
				clearTimeout( timer );
				timer = setTimeout( function () {
					button.textContent = label;
				}, 2500 );
			}
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( source.textContent ).then( function () {
					say( true );
				}, function () {
					say( copySelected( source ) );
				} );
			} else {
				say( copySelected( source ) );
			}
		} );
	} );
}() );
