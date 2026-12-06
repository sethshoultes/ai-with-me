/* AI With Me: app pills, Copy, the first-run poll, opening a More section from its link, and May do saving on change. */
( function () {
	'use strict';

	function pick( button ) {
		var root = button.closest( '[data-aiwm-picker]' );
		var app = button.getAttribute( 'data-aiwm-pick' );
		root.querySelectorAll( '[data-aiwm-pick]' ).forEach( function ( b ) {
			if ( 'A' === b.tagName ) { // The steps page: pills are links, the chosen one is the current page.
				if ( b === button ) {
					b.setAttribute( 'aria-current', 'page' );
				} else {
					b.removeAttribute( 'aria-current' );
				}
			} else {
				b.setAttribute( 'aria-selected', b === button ? 'true' : 'false' );
			}
		} );
		if ( 'A' === button.tagName && window.history.replaceState ) {
			window.history.replaceState( null, '', button.href );
		}
		root.querySelectorAll( '[data-app]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-app' ) !== app;
		} );
		root.querySelectorAll( '[data-aiwm-name]' ).forEach( function ( el ) {
			el.textContent = button.getAttribute( 'data-aiwm-label' );
		} );
	}

	// Says Copied only once the browser has copied; a refused or missing copy leaves the label alone.
	function copy( button ) {
		if ( ! navigator.clipboard ) {
			return;
		}
		var label = button.textContent;
		navigator.clipboard.writeText( button.getAttribute( 'data-aiwm-copy' ) ).then( function () {
			button.textContent = button.getAttribute( 'data-aiwm-copied' );
			setTimeout( function () {
				button.textContent = label;
			}, 2000 );
		}, function () {} );
	}

	function openTarget( hash ) {
		var el = hash && hash.length > 1 ? document.getElementById( hash.slice( 1 ) ) : null;
		var details = el ? el.closest( 'details' ) : null;
		if ( details ) {
			details.open = true;
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var t = e.target.closest( '[data-aiwm-pick], [data-aiwm-copy], [data-aiwm-toggle], a[href^="#"]' );
		if ( ! t ) {
			return;
		}
		if ( t.hasAttribute( 'data-aiwm-reconnect' ) ) {
			var pill = document.querySelector( '[data-aiwm-pick="' + t.getAttribute( 'data-aiwm-reconnect' ) + '"]' );
			if ( pill ) {
				pick( pill );
			}
		} else if ( t.hasAttribute( 'data-aiwm-pick' ) ) {
			e.preventDefault(); // A link pill still works without this script.
			pick( t );
		} else if ( t.hasAttribute( 'data-aiwm-copy' ) ) {
			copy( t );
		} else if ( t.hasAttribute( 'data-aiwm-toggle' ) ) {
			var panel = document.getElementById( t.getAttribute( 'data-aiwm-toggle' ) );
			panel.hidden = ! panel.hidden;
		} else {
			openTarget( t.getAttribute( 'href' ) );
		}
	} );

	// Disconnect asks first, in words that say how many connections go.
	document.addEventListener( 'submit', function ( e ) {
		var ask = e.target.getAttribute( 'data-aiwm-confirm' );
		if ( ask && ! window.confirm( ask ) ) {
			e.preventDefault();
		}
	} );

	openTarget( window.location.hash );

	// May do and Can see save when they change, with the same form and nonce a click on Save would send.
	document.addEventListener( 'change', function ( e ) {
		var form = e.target.closest( 'form[data-aiwm-role]' );
		if ( ! form ) {
			return;
		}
		if ( ! window.fetch ) {
			form.submit();
			return;
		}
		var tick = form.querySelector( '.aiwm-saved' );
		tick.hidden = true;
		// Can see keeps at least one box: the last one unticked is put back and the reason shown here, not on a refusal page.
		var none = form.getAttribute( 'data-aiwm-none' ), refused = form.querySelector( '.aiwm-refused' );
		if ( refused ) {
			refused.hidden = true;
		}
		if ( none && ! form.querySelector( 'input[type=checkbox]:checked' ) ) {
			e.target.checked = true;
			refused.textContent = none;
			refused.hidden = false;
			return;
		}
		// getAttribute: the form's own input named action shadows form.action.
		fetch( form.getAttribute( 'action' ), { method: 'POST', credentials: 'same-origin', body: new FormData( form ) } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( 'not saved' );
				}
				// A notice to read (posts it scheduled that will still publish) shows on the page the save lands on.
				if ( Number( new URL( r.url ).searchParams.get( 'aiwm_n' ) ) > 0 ) {
					window.location.assign( r.url );
					return;
				}
				tick.hidden = false;
			} )
			.catch( function () {
				// Refused or failed: submit it normally, so the page says why and shows what is stored.
				form.submit();
			} );
	} );

	// The first run asks every 5 seconds whether an app has connected, and shows the page with it once one has.
	var first = document.querySelector( '[data-aiwm-poll]' );
	if ( first && window.fetch ) {
		setInterval( function () {
			var body = new URLSearchParams( { action: 'aiwm_connected', _ajax_nonce: first.getAttribute( 'data-aiwm-nonce' ) } );
			fetch( first.getAttribute( 'data-aiwm-poll' ), { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( r ) {
					if ( r && r.success && r.data.connected ) {
						window.location.reload();
					}
				} )
				.catch( function () {} );
		}, 5000 );
	}
}() );
