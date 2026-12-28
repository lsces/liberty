/**
 * Inline save for a one-value form: a form marked data-inline-save posts by fetch instead of reloading the page.
 *
 * The server answers with JSON from LibertyInlineSave::reply():
 *   { ok: true,  value: "2.5" }                 the box is set to the value as stored
 *   { ok: true,  removed: true }                the row (the form's closest tr, or data-inline-row) is taken out
 *   { ok: false, message: "..." }               the message is shown beside the button and the typed value is kept
 *
 * Without script the form posts and redirects as it always did, so nothing here is needed for the page to work.
 *
 * Row actions: a link inside an element marked data-inline-actions whose address has expunge= (Archive, Restore,
 * Delete in xref/action_icons.tpl) is fetched instead of followed, and the answer { ok: true, removed: true } takes
 * its row (closest tr) out. A link that asks first (onclick confirm) is left alone if the person says no.
 *
 * Attributes on the form:  data-inline-save  switches it on;  data-inline-row  CSS selector of the element to remove
 * (default: tr);  data-inline-value  CSS selector of the box to update (default: the first text input).
 */
( function() {
	'use strict';

	if( window.LibertyInlineSaveLoaded ) {
		return;
	}
	window.LibertyInlineSaveLoaded = true;

	function flash( el, cls ) {
		el.classList.add( cls );
		setTimeout( function() { el.classList.remove( cls ); }, 1200 );
	}

	/**
	 * After a row action the tabs are brought up to date from a fresh copy of the page: every tab's title (the counts),
	 * the pane the row was in, and the History pane, which is created when the first row is archived and dropped when
	 * the last one goes. Other panes are left alone, so anything typed in them is not lost. Tabs are matched by title
	 * without the count. Nothing here is needed for the action itself, which has already worked.
	 */
	function tabKey( text ) {
		return text.replace( /\s*\(\d+\)\s*$/, '' ).trim();
	}

	function bindTab( anchor ) {
		if( window.jQuery ) {
			window.jQuery( anchor ).click( function( e ) { e.preventDefault(); window.jQuery( this ).tab( 'show' ); } );
		}
	}

	function refreshTabs( actedPaneId ) {
		fetch( window.location.href, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } } ).then( function( response ) {
			return response.text();
		} ).then( function( html ) {
			var fresh = new DOMParser().parseFromString( html, 'text/html' );
			var oldBars = document.querySelectorAll( 'ul.nav-tabs[data-tab]' );
			var newBars = fresh.querySelectorAll( 'ul.nav-tabs[data-tab]' );
			if( oldBars.length !== newBars.length ) {
				return;
			}
			oldBars.forEach( function( oldBar, k ) {
				var newBar = newBars[k];
				var oldContent = oldBar.nextElementSibling;
				var newContent = newBar.nextElementSibling;
				if( !oldContent || !newContent || !oldContent.classList.contains( 'tab-content' ) ) {
					return;
				}
				var oldItems = {};
				oldBar.querySelectorAll( 'li > a' ).forEach( function( a ) { oldItems[tabKey( a.textContent )] = a; } );
				var seen = {};
				newBar.querySelectorAll( 'li > a' ).forEach( function( newA ) {
					var key = tabKey( newA.textContent );
					var newPane = newContent.querySelector( newA.getAttribute( 'href' ) );
					seen[key] = true;
					var oldA = oldItems[key];
					if( oldA ) {
						oldA.textContent = newA.textContent;
						var oldPane = oldContent.querySelector( oldA.getAttribute( 'href' ) );
						if( oldPane && newPane && ( oldPane.id === actedPaneId || key === 'History' ) ) {
							oldPane.innerHTML = newPane.innerHTML;
						}
					} else if( newPane ) {
						var li = newA.parentNode.cloneNode( true );
						oldBar.appendChild( li );
						oldContent.appendChild( newPane.cloneNode( true ) );
						bindTab( li.querySelector( 'a' ) );
					}
				} );
				Object.keys( oldItems ).forEach( function( key ) {
					if( !seen[key] ) {
						var a = oldItems[key];
						var pane = oldContent.querySelector( a.getAttribute( 'href' ) );
						var wasActive = a.parentNode.classList.contains( 'active' );
						if( pane ) { pane.remove(); }
						a.parentNode.remove();
						if( wasActive ) {
							var first = oldBar.querySelector( 'li > a' );
							if( first && window.jQuery ) { window.jQuery( first ).tab( 'show' ); }
						}
					}
				} );
			} );
		} ).catch( function() {} );
	}

	function messageFor( form ) {
		var span = form.querySelector( '.inline-save-message' );
		if( !span ) {
			span = document.createElement( 'span' );
			span.className = 'inline-save-message text-danger small';
			form.appendChild( span );
		}
		return span;
	}

	function submit( form ) {
		var box = form.querySelector( form.getAttribute( 'data-inline-value' ) || 'input[type=text]' );
		var buttons = form.querySelectorAll( 'button, input[type=submit]' );
		var message = messageFor( form );
		message.textContent = '';
		buttons.forEach( function( b ) { b.disabled = true; } );

		fetch( form.getAttribute( 'action' ) || window.location.href, {
			method: 'POST',
			body: new FormData( form ),
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		} ).then( function( response ) {
			return response.json();
		} ).then( function( reply ) {
			if( reply.ok && reply.removed ) {
				var row = form.closest( form.getAttribute( 'data-inline-row' ) || 'tr' );
				if( row ) {
					row.style.transition = 'opacity .4s';
					row.style.opacity = '0';
					setTimeout( function() { row.remove(); }, 400 );
				}
			} else if( reply.ok ) {
				if( box && reply.value !== undefined ) {
					box.value = reply.value;
				}
				if( box ) {
					flash( box, 'inline-save-done' );
				}
			} else {
				message.textContent = reply.message || 'Not saved';
			}
		} ).catch( function() {
			message.textContent = 'Not saved, please try again';
		} ).then( function() {
			buttons.forEach( function( b ) { b.disabled = false; } );
		} );
	}

	document.addEventListener( 'submit', function( event ) {
		var form = event.target;
		if( form.matches && form.matches( 'form[data-inline-save]' ) ) {
			event.preventDefault();
			submit( form );
		}
	} );

	document.addEventListener( 'click', function( event ) {
		var link = event.target.closest ? event.target.closest( '[data-inline-actions] a[href*="expunge="]' ) : null;
		if( !link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.button ) {
			return;
		}
		var span = link.closest( '[data-inline-actions]' );
		var row = link.closest( 'tr' );
		if( !row ) {
			return;
		}
		event.preventDefault();
		var message = span.querySelector( '.inline-save-message' );
		if( !message ) {
			message = document.createElement( 'span' );
			message.className = 'inline-save-message text-danger small';
			span.appendChild( message );
		}
		message.textContent = '';
		row.style.opacity = '.5';
		fetch( link.href, {
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		} ).then( function( response ) {
			return response.json();
		} ).then( function( reply ) {
			if( reply.ok && reply.removed ) {
				var pane = row.closest( '.tab-pane' );
				row.style.transition = 'opacity .4s';
				row.style.opacity = '0';
				setTimeout( function() { row.remove(); refreshTabs( pane ? pane.id : '' ); }, 400 );
			} else {
				row.style.opacity = '';
				message.textContent = reply.message || 'Not done';
			}
		} ).catch( function() {
			row.style.opacity = '';
			message.textContent = 'Not done, please try again';
		} );
	} );

	var style = document.createElement( 'style' );
	style.textContent = '.inline-save-done { background-color: #dff0d8; transition: background-color .3s; }';
	document.head.appendChild( style );
}() );
