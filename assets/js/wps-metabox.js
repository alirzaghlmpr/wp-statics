( function () {
	'use strict';

	var STORAGE_KEY = 'wpsMbRange';
	var roots = document.querySelectorAll( '.wps-mb' );

	if ( ! roots.length ) {
		return;
	}

	function toArray( list ) {
		return Array.prototype.slice.call( list );
	}

	function remember( key ) {
		try {
			window.localStorage.setItem( STORAGE_KEY, key );
		} catch ( e ) {
			// Storage disabled — the default tab still works, just isn't sticky.
		}
	}

	function recall() {
		try {
			return window.localStorage.getItem( STORAGE_KEY );
		} catch ( e ) {
			return null;
		}
	}

	toArray( roots ).forEach( function ( root ) {
		var tabs = toArray( root.querySelectorAll( '[data-wps-tab]' ) );
		var panes = toArray( root.querySelectorAll( '[data-wps-pane]' ) );

		if ( ! tabs.length || ! panes.length ) {
			return;
		}

		function activate( key ) {
			tabs.forEach( function ( tab ) {
				var isActive = tab.getAttribute( 'data-wps-tab' ) === key;
				tab.classList.toggle( 'is-active', isActive );
				tab.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
			} );

			panes.forEach( function ( pane ) {
				pane.hidden = pane.getAttribute( 'data-wps-pane' ) !== key;
			} );
		}

		var saved = recall();
		var hasSaved = saved && tabs.some( function ( tab ) {
			return tab.getAttribute( 'data-wps-tab' ) === saved;
		} );

		if ( hasSaved ) {
			activate( saved );
		}

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				var key = tab.getAttribute( 'data-wps-tab' );
				activate( key );
				remember( key );
			} );
		} );
	} );
} )();
