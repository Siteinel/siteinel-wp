/**
 * Protection settings: says when something is not saved, and offers to undo it.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'siteinel-protection' );
	if ( ! form ) {
		return;
	}
	var status = form.querySelector( '.siteinel-save [role="status"]' );
	var undo = form.querySelector( '.siteinel-save [type="reset"]' );
	var values = function () {
		return new URLSearchParams( new FormData( form ) ).toString();
	};
	// Browsers may put back what was typed before a reload, so compare with what the server sent.
	form.reset();
	var saved = values();

	function refresh() {
		var changed = values() !== saved;
		status.textContent = changed ? status.getAttribute( 'data-changed' ) : status.getAttribute( 'data-saved' );
		undo.hidden = ! changed;
	}

	refresh();
	form.addEventListener( 'input', refresh );
	form.addEventListener( 'change', refresh );
	form.addEventListener( 'reset', function () {
		setTimeout( function () {
			refresh();
			form.querySelector( '.siteinel-save [type="submit"]' ).focus();
		} );
	} );
}() );
