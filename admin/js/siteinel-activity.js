/**
 * Draws the AI visits graph: one line each for suspected, challenged and blocked.
 */
( function () {
	'use strict';

	var NS = 'http://www.w3.org/2000/svg';
	var KINDS = [ 'suspected', 'challenged', 'blocked' ];
	var HEIGHT = 200;
	var PAD = { top: 12, right: 12, bottom: 26, left: 40 };

	function svg( name, attributes, parent ) {
		var node = document.createElementNS( NS, name );
		Object.keys( attributes ).forEach( function ( key ) {
			node.setAttribute( key, attributes[ key ] );
		} );
		parent.appendChild( node );
		return node;
	}

	function html( name, className, text, parent ) {
		var node = document.createElement( name );
		if ( className ) {
			node.className = className;
		}
		if ( text !== null ) {
			node.textContent = text;
		}
		parent.appendChild( node );
		return node;
	}

	/** Top of the scale: 2, 4, 6, 8 or 10 times a power of ten, so half of it is a whole number too. */
	function ceiling( max ) {
		var steps = [ 2, 4, 6, 8, 10 ];
		var power = 1;
		while ( 10 * power < max ) {
			power *= 10;
		}
		return power * steps.filter( function ( step ) {
			return step * power >= max;
		} )[ 0 ];
	}

	function draw( box, names, period ) {
		var chart = box.querySelector( '.siteinel-activity-chart' );
		chart.textContent = '';
		var width = Math.max( 220, chart.clientWidth );
		var count = period.labels.length;
		var top = ceiling( Math.max.apply( null, period.series.suspected ) );
		var x = function ( i ) {
			return PAD.left + i * ( width - PAD.left - PAD.right ) / ( count - 1 );
		};
		var y = function ( value ) {
			return HEIGHT - PAD.bottom - value * ( HEIGHT - PAD.top - PAD.bottom ) / top;
		};
		var root = svg( 'svg', { width: width, height: HEIGHT, viewBox: '0 0 ' + width + ' ' + HEIGHT, role: 'img', tabindex: '0', 'aria-label': KINDS.map( function ( kind ) {
			return names[ kind ] + ': ' + period.totals[ kind ];
		} ).join( ', ' ) }, chart );

		[ 0, top / 2, top ].forEach( function ( value ) {
			svg( 'line', { x1: PAD.left, x2: width - PAD.right, y1: y( value ), y2: y( value ), 'class': value ? 'siteinel-grid' : 'siteinel-axis' }, root );
			svg( 'text', { x: PAD.left - 8, y: y( value ) + 4, 'text-anchor': 'end' }, root ).textContent = value.toLocaleString();
		} );
		var every = Math.ceil( count / Math.max( 2, Math.floor( ( width - PAD.left ) / 90 ) ) );
		period.labels.forEach( function ( label, i ) {
			var back = count - 1 - i;
			if ( back % every === 0 && ( back === 0 || width - PAD.right - x( i ) > 60 ) ) {
				svg( 'text', { x: x( i ), y: HEIGHT - 8, 'text-anchor': back === 0 ? 'end' : ( i === 0 ? 'start' : 'middle' ) }, root ).textContent = label;
			}
		} );
		KINDS.forEach( function ( kind ) {
			svg( 'polyline', { points: period.series[ kind ].map( function ( value, i ) {
				return x( i ) + ',' + y( value );
			} ).join( ' ' ), 'class': 'siteinel-line siteinel-line-' + kind }, root );
		} );

		var hair = svg( 'line', { y1: PAD.top, y2: HEIGHT - PAD.bottom, 'class': 'siteinel-hair', visibility: 'hidden' }, root );
		var dots = KINDS.map( function ( kind ) {
			return svg( 'circle', { r: 4, 'class': 'siteinel-dot siteinel-dot-' + kind, visibility: 'hidden' }, root );
		} );
		var tip = html( 'div', 'siteinel-tip', null, chart );
		tip.hidden = true;
		var current = count - 1;

		function show( i ) {
			current = Math.min( count - 1, Math.max( 0, i ) );
			hair.setAttribute( 'x1', x( current ) );
			hair.setAttribute( 'x2', x( current ) );
			hair.setAttribute( 'visibility', 'visible' );
			tip.textContent = '';
			html( 'div', 'siteinel-tip-title', period.labels[ current ], tip );
			KINDS.forEach( function ( kind, k ) {
				dots[ k ].setAttribute( 'cx', x( current ) );
				dots[ k ].setAttribute( 'cy', y( period.series[ kind ][ current ] ) );
				dots[ k ].setAttribute( 'visibility', 'visible' );
				var row = html( 'div', '', null, tip );
				html( 'span', 'siteinel-key siteinel-key-' + kind, null, row );
				html( 'strong', '', period.series[ kind ][ current ].toLocaleString(), row );
				html( 'span', '', ' ' + names[ kind ], row );
			} );
			tip.hidden = false;
			var left = x( current ) + 12;
			tip.style.left = ( left + tip.offsetWidth > width ? x( current ) - tip.offsetWidth - 12 : left ) + 'px';
		}

		function hide() {
			tip.hidden = true;
			hair.setAttribute( 'visibility', 'hidden' );
			dots.forEach( function ( dot ) {
				dot.setAttribute( 'visibility', 'hidden' );
			} );
		}

		root.addEventListener( 'pointermove', function ( event ) {
			show( Math.round( ( event.clientX - root.getBoundingClientRect().left - PAD.left ) * ( count - 1 ) / ( width - PAD.left - PAD.right ) ) );
		} );
		root.addEventListener( 'pointerleave', hide );
		root.addEventListener( 'focus', function () {
			show( current );
		} );
		root.addEventListener( 'blur', hide );
		root.addEventListener( 'keydown', function ( event ) {
			var step = { ArrowLeft: -1, ArrowRight: 1 }[ event.key ];
			if ( step ) {
				event.preventDefault();
				show( current + step );
			}
		} );
	}

	function table( box, names, period ) {
		var target = box.querySelector( '.siteinel-activity-table table' );
		target.textContent = '';
		var head = html( 'tr', '', null, html( 'thead', '', null, target ) );
		html( 'th', '', '', head );
		KINDS.forEach( function ( kind ) {
			html( 'th', '', names[ kind ], head ).scope = 'col';
		} );
		var body = html( 'tbody', '', null, target );
		for ( var i = period.labels.length - 1; i >= 0; i-- ) {
			var row = html( 'tr', '', null, body );
			html( 'th', '', period.labels[ i ], row ).scope = 'row';
			KINDS.forEach( function ( kind ) {
				html( 'td', '', period.series[ kind ][ i ].toLocaleString(), row );
			} );
		}
	}

	function start( box ) {
		var buttons = box.querySelectorAll( '[data-period]' );
		if ( ! buttons.length ) {
			return;
		}
		var data = JSON.parse( box.getAttribute( 'data-activity' ) );
		var names = JSON.parse( box.getAttribute( 'data-names' ) );
		var chosen = 'day';

		function refresh() {
			buttons.forEach( function ( button ) {
				button.setAttribute( 'aria-pressed', String( button.getAttribute( 'data-period' ) === chosen ) );
			} );
			box.querySelectorAll( '[data-numbers]' ).forEach( function ( numbers ) {
				numbers.hidden = numbers.getAttribute( 'data-numbers' ) !== chosen;
			} );
			if ( box.querySelector( '.siteinel-activity-chart' ) ) {
				draw( box, names, data[ chosen ] );
				table( box, names, data[ chosen ] );
			}
		}

		box.querySelectorAll( '[hidden]' ).forEach( function ( part ) {
			part.hidden = false;
		} );
		box.classList.add( 'siteinel-activity-live' );
		buttons.forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				chosen = button.getAttribute( 'data-period' );
				refresh();
			} );
		} );
		refresh();
		var width = box.clientWidth;
		window.addEventListener( 'resize', function () {
			if ( box.clientWidth !== width ) {
				width = box.clientWidth;
				refresh();
			}
		} );
	}

	document.querySelectorAll( '.siteinel-activity' ).forEach( start );
}() );
