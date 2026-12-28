/**
 * Inline save for a one-value form: a form marked data-inline-save posts by fetch instead of reloading the page.
 *
 * The server answers with JSON from LibertyInlineSave::reply():
 *   { ok: true,  value: "2.5" }                 the box is set to the value as stored
 *   { ok: true,  removed: true }                the row (the form's closest tr, or data-inline-row) is taken out
 *   { ok: false, message: "..." }               the message is shown beside the button and the typed value is kept
 *
 * Without script the form posts and redirects as it always did, so nothing here is needed for the page to work.
 * Attributes on the form:  data-inline-save  switches it on;  data-inline-row  CSS selector of the element to remove
 * (default: tr);  data-inline-value  CSS selector of the box to update (default: the first text input).
 */
( function() {
	'use strict';

	function flash( el, cls ) {
		el.classList.add( cls );
		setTimeout( function() { el.classList.remove( cls ); }, 1200 );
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

	var style = document.createElement( 'style' );
	style.textContent = '.inline-save-done { background-color: #dff0d8; transition: background-color .3s; }';
	document.head.appendChild( style );
}() );
