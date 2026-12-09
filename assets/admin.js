/* AI With Me: app pills, Copy, opening a More section from its link, and May do saving on change. */
( function () {
	'use strict';

	function pick( button ) {
		var root = button.closest( '[data-aiwm-picker]' );
		var app = button.getAttribute( 'data-aiwm-pick' );
		root.querySelectorAll( '[data-aiwm-pick]' ).forEach( function ( b ) {
			if ( 'tab' === b.getAttribute( 'role' ) ) { // Your AI apps: a tablist of links.
				b.setAttribute( 'aria-selected', b === button ? 'true' : 'false' );
			} else if ( b === button ) { // The steps page: the chosen link is the current page.
				b.setAttribute( 'aria-current', 'page' );
			} else {
				b.removeAttribute( 'aria-current' );
			}
		} );
		if ( button.href && window.history.replaceState ) { // The address names the picked pill, as its link does.
			window.history.replaceState( null, '', button.href );
		}
		root.querySelectorAll( '[data-app]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-app' ) !== app;
		} );
		root.querySelectorAll( 'details.aiwm-appsteps' ).forEach( function ( d ) { // Picking an app opens its steps (#362).
			d.open = true;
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
		var t = e.target.closest( '[data-aiwm-pick], [data-aiwm-copy], a[href^="#"]' );
		if ( ! t ) {
			return;
		}
		if ( t.hasAttribute( 'data-aiwm-pick' ) ) {
			e.preventDefault(); // A link pill still works without this script.
			pick( t );
		} else if ( t.hasAttribute( 'data-aiwm-copy' ) ) {
			copy( t );
		} else {
			openTarget( t.getAttribute( 'href' ) );
		}
	} );

	// The app pills are a tablist: the arrow keys, Home and End move to a pill and pick it, as a tablist should, so a
	// keyboard or an assistive tool that moves between tabs changes the steps too, not only a click.
	document.addEventListener( 'keydown', function ( e ) {
		var tab = e.target.closest( '[role="tab"][data-aiwm-pick]' );
		var keys = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1, Home: 'first', End: 'last' };
		if ( ! tab || ! ( e.key in keys ) ) {
			return;
		}
		var tabs = Array.prototype.slice.call( tab.closest( '[role="tablist"]' ).querySelectorAll( '[role="tab"]' ) );
		var i = tabs.indexOf( tab ), step = keys[ e.key ];
		var next = 'first' === step ? tabs[ 0 ] : 'last' === step ? tabs[ tabs.length - 1 ] : tabs[ ( i + step + tabs.length ) % tabs.length ];
		e.preventDefault();
		next.focus();
		pick( next );
	} );

	openTarget( window.location.hash );

	// On a narrow screen the tabs scroll sideways: bring the open one into view.
	var openTab = document.querySelector( '.aiwm-tab[aria-current="page"]' );
	if ( openTab ) {
		openTab.scrollIntoView( { block: 'nearest', inline: 'center' } );
	}

	// May do and Can see change nothing until Save (#342). Save stays off until the form differs from what is saved, and on
	// someone else's connection a level unticked first says which levels only its own person can turn back on.
	var changed = function ( form ) {
		var boxes = Array.prototype.slice.call( form.querySelectorAll( 'input[type=checkbox]' ) );
		var select = form.querySelector( 'select' ), dropped = boxes.filter( function ( box ) {
			return box.defaultChecked && ! box.checked;
		} );
		var picked = select && Array.prototype.some.call( select.options, function ( o ) {
			return o.selected !== o.defaultSelected;
		} );
		return { dirty: picked || boxes.some( function ( box ) {
			return box.checked !== box.defaultChecked;
		} ), dropped: dropped };
	};
	var settle = function ( form ) {
		var now = changed( form ), pending = form.querySelector( '.aiwm-pending' ), only = form.getAttribute( 'data-aiwm-only' );
		form.querySelector( 'button[type=submit]' ).disabled = ! now.dirty;
		if ( pending && only ) {
			var names = now.dropped.map( function ( box ) {
				return box.parentElement.textContent.trim();
			} );
			pending.textContent = names.length ? only.replace( '{levels}', new Intl.ListFormat( document.documentElement.lang || 'en', { type: 'conjunction' } ).format( names ) ) : '';
			pending.hidden = ! names.length;
		}
	};
	document.querySelectorAll( 'form[data-aiwm-role]' ).forEach( settle );
	document.addEventListener( 'change', function ( e ) {
		var form = e.target.closest( 'form[data-aiwm-role]' );
		if ( ! form ) {
			return;
		}
		form.querySelector( '.aiwm-saved' ).hidden = true;
		settle( form );
	} );

	// Save sends the form in place, with its own nonce, as a submit without this script would.
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target.closest( 'form[data-aiwm-role]' );
		if ( ! form || ! window.fetch ) {
			return;
		}
		e.preventDefault();
		var tick = form.querySelector( '.aiwm-saved' );
		// Can see keeps at least one box: the reason shows here, not on a refusal page.
		var none = form.getAttribute( 'data-aiwm-none' ), refused = form.querySelector( '.aiwm-refused' );
		if ( refused ) {
			refused.hidden = true;
		}
		if ( none && ! form.querySelector( 'input[type=checkbox]:checked' ) ) {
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
				// What is saved is now the starting point: Save goes off again, and a later untick warns against this.
				form.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( box ) {
					box.defaultChecked = box.checked;
				} );
				form.querySelectorAll( 'option' ).forEach( function ( o ) {
					o.defaultSelected = o.selected;
				} );
				// On someone else's connection a level saved off is theirs to give back: its box goes grey, as on a reload.
				if ( form.getAttribute( 'data-aiwm-only' ) ) {
					form.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( box ) {
						box.disabled = ! box.checked;
					} );
				}
				settle( form );
				tick.hidden = false;
			} )
			.catch( function () {
				// Refused or failed: submit it normally, so the page says why and shows what is stored.
				form.submit();
			} );
	} );

	// A Memory notes row opens its note wherever it is clicked, not only on Read it all (#342).
	document.addEventListener( 'click', function ( e ) {
		var row = e.target.closest( '.aiwm-table tr' ), open = row && row.querySelector( 'details.aiwm-open' );
		if ( ! open || e.target.closest( 'a, button, summary, input, select, label, details' ) ) {
			return;
		}
		open.open = ! open.open;
	} );

	// An ask or a disconnect that opens puts focus on its first field: a note's Edit on its text, an ask with only a
	// button on that button, so the next key acts on it and its ring shows; the clipped summary would otherwise hold
	// focus unseen (#378). toggle doesn't bubble, so it is caught on the way down.
	document.addEventListener( 'toggle', function ( e ) {
		var d = e.target, field = d.open && d.matches && d.matches( 'details.aiwm-ask, details.aiwm-confirm' ) && d.querySelector( 'textarea, input:not([type="hidden"]), select, button[type="submit"]' );
		if ( field ) {
			field.focus();
		}
	}, true );
}() );
