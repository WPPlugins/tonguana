/**
 * Tonguana: suggests the page in the visitor's browser language.
 * Never redirects. A dismissal is remembered in localStorage (no cookie).
 */
( function () {
	'use strict';

	var KEY = 'tonguanaSuggestDismissed';
	var data = window.tonguanaSuggest;
	if ( ! data || 'object' !== typeof data ) {
		return;
	}
	try {
		if ( window.localStorage && window.localStorage.getItem( KEY ) ) {
			return;
		}
	} catch ( e ) {}

	function primary( tag ) {
		return String( tag ).toLowerCase().split( '-' )[ 0 ];
	}

	function matches( code, wanted ) {
		code = code.toLowerCase();
		wanted = wanted.toLowerCase();
		return code === wanted || primary( code ) === primary( wanted );
	}

	// The visitor's languages, most preferred first. Stop at the first one we
	// have: if that is the page's own language, there is nothing to suggest.
	var wanted = navigator.languages && navigator.languages.length ? navigator.languages : [ navigator.language || '' ];
	var choice = null;
	for ( var i = 0; i < wanted.length && ! choice; i++ ) {
		if ( ! wanted[ i ] ) {
			continue;
		}
		if ( matches( data.current, wanted[ i ] ) ) {
			return;
		}
		for ( var j = 0; j < data.options.length; j++ ) {
			if ( matches( data.options[ j ].code, wanted[ i ] ) ) {
				choice = data.options[ j ];
				break;
			}
		}
	}
	if ( ! choice ) {
		return;
	}

	function dismiss() {
		try {
			window.localStorage.setItem( KEY, '1' );
		} catch ( e ) {}
	}

	var banner = document.createElement( 'div' );
	banner.className = 'tonguana-suggest';
	banner.setAttribute( 'role', 'region' );
	banner.setAttribute( 'aria-label', data.labels.region );

	var link = document.createElement( 'a' );
	link.className = 'tonguana-suggest__link';
	link.href = choice.url;
	link.lang = choice.code;
	link.hreflang = choice.code;
	link.dir = choice.dir;
	link.textContent = '🌐 ' + choice.label + ' →';
	link.addEventListener( 'click', dismiss );

	var close = document.createElement( 'button' );
	close.type = 'button';
	close.className = 'tonguana-suggest__close';
	close.setAttribute( 'aria-label', data.labels.close );
	close.textContent = '×';
	close.addEventListener( 'click', function () {
		dismiss();
		banner.parentNode.removeChild( banner );
	} );

	banner.appendChild( link );
	banner.appendChild( close );
	document.body.appendChild( banner );
} )();
