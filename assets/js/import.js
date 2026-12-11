/**
 * Tonguana: continues an import by itself, one batch per page load.
 */
( function () {
	'use strict';
	var form = document.getElementById( 'tonguana-import-continue' );
	if ( form ) {
		form.submit();
	}
} )();
