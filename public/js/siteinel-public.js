/**
 * Siteinel browser check. Tells this site whether the browser is being driven by software.
 *
 * Sends four numbers and the page path to this site, nothing else: no text, keystrokes, form
 * data, identity, cookies or browser fingerprint.
 */
( function () {
	'use strict';

	var config = window.siteinelCheck;
	// An element with this id would show up here too: only a text from our own inline script counts.
	if ( ! config || typeof config.url !== 'string' || ! navigator.sendBeacon || ! window.URLSearchParams ) {
		return;
	}

	// Always to the site the visitor is on, also when it is open under another name (www).
	var target = new URL( config.url, location.href );
	var url = location.origin + target.pathname + target.search;
	var framed = window.top !== window.self;

	var STORAGE_KEY = 'siteinel-check';
	var REPEAT_MS = 30 * 60 * 1000;
	var JUMP_PX = 100;
	var MIN_JUMPS = 2;
	var jumps = 0;

	function webdriver() {
		return navigator.webdriver === true ? 1 : 0;
	}

	/**
	 * Whether a script set this name. Browsers also list elements by their id or name, so a link
	 * with id="callPhantom" in a post or comment would otherwise make every reader look like a bot.
	 */
	function isSet( owner, name ) {
		if ( ! Object.prototype.hasOwnProperty.call( owner, name ) ) {
			return false;
		}
		var value = owner[ name ];
		return ! ( value instanceof Element || value instanceof HTMLCollection || ( value && value.window === value ) );
	}

	/** Names that automation tools leave behind in the page. */
	function globals() {
		var names = [ '__playwright__binding__', '__pwInitScripts', '__puppeteer_evaluation_script__', '__webdriver_evaluate', '__selenium_unwrapped', '__nightmare', '_phantom', 'callPhantom', 'domAutomation', 'domAutomationController' ];
		var found = names.filter( function ( name ) {
			return isSet( window, name ) || isSet( document, name );
		} ).length;
		return [ window, document ].reduce( function ( total, owner ) {
			return total + Object.keys( owner ).filter( function ( name ) {
				return /^\$?cdc_/.test( name ) && isSet( owner, name );
			} ).length;
		}, found );
	}

	function headless() {
		var brands = ( navigator.userAgentData && navigator.userAgentData.brands ) || [];
		var named = brands.some( function ( brand ) {
			return /headless/i.test( brand.brand );
		} );
		return ( named ? 1 : 0 ) + ( navigator.languages && navigator.languages.length === 0 ? 1 : 0 );
	}

	function report() {
		return { webdriver: webdriver(), globals: globals(), headless: headless(), jumps: jumps };
	}

	function send( values ) {
		values.siteinel_signal = '1';
		values.page = location.pathname;
		navigator.sendBeacon( url, new URLSearchParams( values ) );
	}

	function sentRecently() {
		try {
			var last = Number( sessionStorage.getItem( STORAGE_KEY ) );
			if ( last && Date.now() - last < REPEAT_MS ) {
				return true;
			}
			sessionStorage.setItem( STORAGE_KEY, String( Date.now() ) );
		} catch ( e ) {
			// Storage is off: report on every page.
		}
		return false;
	}

	var first = report();
	if ( first.webdriver || first.globals || first.headless || ! sentRecently() ) {
		send( first );
	}

	// In a frame, the page around it can move this one under a mouse that stands still.
	if ( framed ) {
		return;
	}

	// A hand moves the mouse across the page; software puts the pointer on the next button at once.
	var last = null;
	var moves = 0;

	window.addEventListener( 'pointermove', function ( event ) {
		if ( event.pointerType === 'mouse' ) {
			moves += event.getCoalescedEvents ? Math.max( 1, event.getCoalescedEvents().length ) : 1;
		}
	}, { passive: true, capture: true } );

	window.addEventListener( 'pointerdown', function ( event ) {
		if ( event.pointerType !== 'mouse' || ! event.isTrusted ) {
			return;
		}
		if ( last && moves <= 1 && Math.hypot( event.clientX - last.x, event.clientY - last.y ) > JUMP_PX ) {
			jumps++;
			if ( jumps === MIN_JUMPS ) {
				send( report() );
			}
		}
		last = { x: event.clientX, y: event.clientY };
		moves = 0;
	}, { passive: true, capture: true } );
}() );
