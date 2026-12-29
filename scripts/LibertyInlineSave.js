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
 * (default: tr);  data-inline-value  CSS selector of the box to update (default: the first text input);
 * data-inline-refresh  after a save, bring every tab on the page up to date, for a value that changes other tabs (a kit count).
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
		return text.replace( /\s*\((?:\u00d7)?[\d.]+\)\s*$/, '' ).trim();
	}

	/**
	 * Put the fresh copy of a pane in place of the old one. Scripts that arrive with markup (the typeahead of an add form, say)
	 * do not run when set through innerHTML, so the inline ones are made again and run against the new elements.
	 */
	function replacePane( oldPane, newPane ) {
		oldPane.innerHTML = newPane.innerHTML;
		oldPane.querySelectorAll( 'script:not([src])' ).forEach( function( old ) {
			var script = document.createElement( 'script' );
			script.text = old.textContent;
			old.parentNode.replaceChild( script, old );
		} );
	}

	function bindTab( anchor ) {
		if( window.jQuery ) {
			window.jQuery( anchor ).click( function( e ) { e.preventDefault(); window.jQuery( this ).tab( 'show' ); } );
		}
	}

	function refreshTabs( actedPaneId, allPanes ) {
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
						if( oldPane && newPane && ( allPanes || oldPane.id === actedPaneId || key === 'History' ) ) {
							replacePane( oldPane, newPane );
						}
					} else if( newPane ) {
						var li = newA.parentNode.cloneNode( true );
						oldBar.appendChild( li );
						var added = document.createElement( 'div' );
						added.className = newPane.className;
						added.id = newPane.id;
						oldContent.appendChild( added );
						replacePane( added, newPane );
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
				if( form.hasAttribute( 'data-inline-refresh' ) ) {
					var host = form.closest( '.tab-pane' );
					refreshTabs( host ? host.id : '', true );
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

	/**
	 * The add/edit dialog. An Edit icon (in a data-inline-actions span) or an Add record link (in a data-xref-add
	 * block) opens edit_xref.php / add_xref.php with dialog=1 as a Bootstrap modal instead of a page. A save is
	 * answered in JSON and closes the dialog, then the tabs are refreshed; a refused save comes back as the form
	 * again with its errors. A form that needs its whole page (answered { page: true }) is opened as the page, as
	 * is every link when jQuery's modal is not there, so nothing depends on the dialog.
	 */
	function dialogAvailable() {
		return !!( window.jQuery && window.jQuery.fn && window.jQuery.fn.modal );
	}

	function dialogBox() {
		var box = document.getElementById( 'xrefDialog' );
		if( !box ) {
			box = document.createElement( 'div' );
			box.id = 'xrefDialog';
			box.className = 'modal fade';
			box.setAttribute( 'tabindex', '-1' );
			box.setAttribute( 'role', 'dialog' );
			// a click or a button release outside the box (the end of a drag, a dropdown list reaching past it) must not close it and lose the edit
			box.setAttribute( 'data-backdrop', 'static' );
			// the dialog sits below the page's own top bar (z-index 1000, above modals by the layer map) and clear of the bottom bar
			box.innerHTML = '<div class="modal-dialog modal-lg" role="document" style="margin-top:100px"><div class="modal-content">'
				+ '<div class="modal-header"><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>'
				+ '<h4 class="modal-title"></h4></div>'
				+ '<div class="modal-body" style="max-height:calc(100vh - 290px);overflow-y:auto;"></div></div></div>';
			document.body.appendChild( box );
		}
		return box;
	}

	function showFragment( html ) {
		var box = dialogBox();
		window.jQuery( box ).find( '.modal-body' ).html( html );
		// the add form's script wires its own item select when the document has already loaded; this sets the panel it opened on
		if( typeof window.updateXrefPanel === 'function' ) {
			window.updateXrefPanel();
		}
	}

	function openDialog( link, title, paneId ) {
		var url = link.href + ( link.href.indexOf( '?' ) < 0 ? '?' : '&' ) + 'dialog=1';
		fetch( url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } } ).then( function( response ) {
			var type = response.headers.get( 'Content-Type' ) || '';
			return type.indexOf( 'json' ) >= 0 ? response.json() : response.text();
		} ).then( function( answer ) {
			if( typeof answer === 'object' ) {
				if( answer.page || !answer.ok && !answer.message ) {
					window.location = link.href;
				} else {
					alert( answer.message );
				}
				return;
			}
			var box = dialogBox();
			box.querySelector( '.modal-title' ).textContent = title;
			box.setAttribute( 'data-pane', paneId || '' );
			showFragment( answer );
			window.jQuery( box ).modal( 'show' );
		} ).catch( function() {
			window.location = link.href;
		} );
	}

	document.addEventListener( 'click', function( event ) {
		if( !dialogAvailable() || !event.target.closest || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.button ) {
			return;
		}
		var link = event.target.closest( '[data-inline-actions] a[href*="edit_xref.php"]:not([href*="expunge="])' );
		var title = 'Edit';
		if( !link ) {
			link = event.target.closest( '[data-xref-add] a[href*="add_xref.php"]' );
			title = 'Add';
		}
		if( !link ) {
			return;
		}
		event.preventDefault();
		var pane = link.closest( '.tab-pane' );
		openDialog( link, title, pane ? pane.id : '' );
	} );

	document.addEventListener( 'submit', function( event ) {
		var form = event.target;
		var box = document.getElementById( 'xrefDialog' );
		if( !box || !form.closest || !form.closest( '#xrefDialog' ) ) {
			return;
		}
		event.preventDefault();
		var submitter = event.submitter;
		if( submitter && submitter.name === 'fCancel' ) {
			window.jQuery( box ).modal( 'hide' );
			return;
		}
		var data = new FormData( form );
		if( submitter && submitter.name ) {
			data.append( submitter.name, submitter.value );
		}
		var buttons = form.querySelectorAll( 'button, input[type=submit]' );
		buttons.forEach( function( b ) { b.disabled = true; } );
		fetch( form.getAttribute( 'action' ) || window.location.href, {
			method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
		} ).then( function( response ) {
			var type = response.headers.get( 'Content-Type' ) || '';
			return type.indexOf( 'json' ) >= 0 ? response.json() : response.text();
		} ).then( function( answer ) {
			if( typeof answer === 'object' && answer.ok ) {
				var paneId = box.getAttribute( 'data-pane' );
				window.jQuery( box ).modal( 'hide' );
				if( paneId ) {
					refreshTabs( paneId );
				} else {
					window.location.reload();
				}
			} else if( typeof answer === 'object' ) {
				buttons.forEach( function( b ) { b.disabled = false; } );
				alert( answer.message || 'Not saved' );
			} else {
				showFragment( answer );
			}
		} ).catch( function() {
			buttons.forEach( function( b ) { b.disabled = false; } );
			alert( 'Not saved, please try again' );
		} );
	} );

	var style = document.createElement( 'style' );
	style.textContent = '.inline-save-done { background-color: #dff0d8; transition: background-color .3s; }';
	document.head.appendChild( style );
}() );
