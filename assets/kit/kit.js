/*
 * Plugins UI Kit 0.5.0: tabs, parts of a form, views, rows that open, a filter,
 * many rows at once, questions in the page, a button that copies, and what a
 * form says while it is changed, left and sent.
 *
 * This is a copy. Change it in the kit and copy it again, never here.
 *
 * Load it in the head, so the open tab is known before the page is drawn; at
 * the end of the page it works too. Everything it shows is in the page
 * already, so what was typed in one tab is still there after a look at
 * another. Without it all of it shows, one part below the other.
 */
( function () {
	'use strict';
	var html = document.documentElement;
	var helps = 0;
	var early, wanted;
	if ( html.hasAttribute( 'data-ak' ) ) {
		return; // A second copy on the page would open and close every row at once.
	}

	function each( from, sel, fn ) {
		Array.prototype.forEach.call( from.querySelectorAll( sel ), fn );
	}

	/** The panel the address names, or null. */
	function fromAddress( root ) {
		var id = window.location.hash.slice( 1 );
		var found = null;
		each( root, '[data-ak-panel]', function ( p ) {
			found = p.id && p.id === id ? p : found;
		} );
		return found;
	}

	function openPanel( root, panel ) {
		each( root, '[data-ak-panel]', function ( p ) {
			p.classList.toggle( 'is-closed', p !== panel );
		} );
		each( root, '.ak-tabs [data-ak-tab]', function ( a ) {
			if ( a.hash === '#' + panel.id ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		} );
	}

	/** Where the open part is remembered, apart for each plugin: saving a form loads the page again. */
	function key( root ) {
		return 'ak-part:' + ( root.getAttribute( 'data-ak-name' ) || window.location.pathname + window.location.search );
	}

	function openPart( root, name ) {
		var found = null;
		each( root, '[data-ak-part]', function ( p ) {
			found = p.getAttribute( 'data-ak-part' ) === name ? p : found;
		} );
		if ( ! found ) {
			return false;
		}
		each( root, '[data-ak-part]', function ( p ) {
			p.classList.toggle( 'is-closed', p !== found );
		} );
		each( root, '[data-ak-to-part]', function ( b ) {
			b.setAttribute( 'aria-pressed', b.getAttribute( 'data-ak-to-part' ) === name ? 'true' : 'false' );
		} );
		try {
			window.sessionStorage.setItem( key( root ), name );
		} catch ( e ) {} // A browser may forbid it. Then the first part opens.
		return true;
	}

	function openView( button ) {
		var name = button.getAttribute( 'data-ak-to' );
		var old = button.closest( '[data-ak-view]' );
		var view = null;
		each( old.parentNode, '[data-ak-view]', function ( v ) {
			view = v.getAttribute( 'data-ak-view' ) === name ? v : view;
		} );
		if ( ! view ) {
			return false;
		}
		old.hidden = true;
		view.hidden = false;
		// The same button in the view now shown, so the keyboard stays in place.
		each( view, '[data-ak-to]', function ( b ) {
			if ( b.getAttribute( 'data-ak-to' ) === name && b.textContent === button.textContent ) {
				b.focus( { preventScroll: true } );
			}
		} );
		return true;
	}

	function toggle( row ) {
		var on = row.classList.toggle( 'is-open' );
		row.querySelector( '.ak-caret' ).setAttribute( 'aria-expanded', on ? 'true' : 'false' );
	}

	/** Opens the row a link names, and puts the keyboard there. */
	function goToRow( root, hash ) {
		var row = null;
		var up;
		each( root, '.ak-row', function ( r ) {
			row = r.id && '#' + r.id === hash ? r : row;
		} );
		if ( ! row ) {
			return false;
		}
		if ( ! row.classList.contains( 'is-open' ) ) {
			toggle( row );
		}
		for ( up = row; up && up !== root; up = up.parentNode ) { // A filter of the plugin may have hidden it or its group.
			up.hidden = false;
		}
		row.scrollIntoView( { block: 'start' } );
		row.querySelector( '.ak-caret' ).focus( { preventScroll: true } );
		return true;
	}

	/** Opens or closes the question or the fields a button names, and puts the keyboard there. */
	function openMore( button ) {
		var box = document.getElementById( button.getAttribute( 'data-ak-open' ) );
		var on, first;
		if ( ! box ) {
			return false;
		}
		on = box.classList.toggle( 'is-open' );
		button.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		if ( on ) {
			// In a question the answer that changes nothing, else the first field.
			first = box.querySelector( '[data-ak-close]' ) || box.querySelector( 'input, select, textarea, button, a' );
			if ( first ) {
				first.focus();
			}
		}
		return true;
	}

	function closeMore( root, box ) {
		box.classList.remove( 'is-open' );
		each( root, '[data-ak-open]', function ( b ) {
			if ( b.getAttribute( 'data-ak-open' ) === box.id ) {
				b.setAttribute( 'aria-expanded', 'false' );
				b.focus();
			}
		} );
	}

	/** Opens the closed fields around a control, so that the browser can say what is wrong with it. */
	function showAround( root, control ) {
		var box = control.closest( '.ak-extra' );
		while ( box ) {
			box.classList.add( 'is-open' );
			each( root, '[data-ak-open]', function ( b ) {
				if ( b.getAttribute( 'data-ak-open' ) === box.id ) {
					b.setAttribute( 'aria-expanded', 'true' );
				}
			} );
			box = box.parentNode.closest( '.ak-extra' );
		}
	}

	/** Shows only the rows of a list that carry the word of the pressed button. "all" shows every row. */
	function only( button ) {
		var word = button.getAttribute( 'data-ak-only' );
		var list = button.closest( '[data-ak-list]' );
		var n = 0;
		if ( ! list ) {
			return;
		}
		each( list, '[data-ak-only]', function ( b ) {
			b.setAttribute( 'aria-pressed', b === button ? 'true' : 'false' );
		} );
		each( list, '[data-ak-is]', function ( r ) {
			var words = r.getAttribute( 'data-ak-is' ).split( ' ' );
			r.hidden = 'all' !== word && words.indexOf( word ) < 0;
			n += r.hidden ? 0 : 1;
		} );
		each( list, '.ak-found', function ( f ) {
			f.hidden = n > 0;
		} );
		each( list, '[data-ak-is][hidden] .ak-tick input', function ( c ) { // Nothing is done with a row nobody sees.
			c.checked = false;
		} );
		count( list );
	}

	/** Says how many rows are ticked, and shows what can be done with them. */
	function count( list ) {
		var n = 0;
		var all = list.querySelector( '.ak-all input' );
		var boxes = 0;
		each( list, '.ak-tick input', function ( c ) {
			boxes += c.closest( '[data-ak-is][hidden]' ) ? 0 : 1;
			n += c.checked ? 1 : 0;
		} );
		if ( all ) {
			all.checked = n > 0 && n === boxes;
			all.indeterminate = n > 0 && n < boxes;
		}
		each( list, '.ak-chosen', function ( bar ) {
			bar.classList.toggle( 'is-open', n > 0 );
			each( bar, '[data-ak-count]', function ( t ) {
				t.textContent = t.getAttribute( 'data-ak-count' ).replace( '%d', String( n ) );
			} );
		} );
	}

	function ticked( e ) {
		var list = e.target.closest( '[data-ak-list]' );
		if ( ! list || ! e.target.closest( '.ak-tick, .ak-all' ) ) {
			return;
		}
		if ( e.target.closest( '.ak-all' ) ) {
			each( list, '.ak-tick input', function ( c ) {
				c.checked = e.target.checked && ! c.closest( '[data-ak-is][hidden]' );
			} );
		}
		count( list );
	}

	/** What a form would send, and what was typed in fields without a name, as one text. An empty field counts like one that is switched off. A search or a picked file without a name is nothing to save. */
	function values( form ) {
		var all = [];
		new window.FormData( form ).forEach( function ( v, name ) {
			v = 'string' === typeof v ? v : v.name;
			if ( v ) {
				all.push( [ name, v ] );
			}
		} );
		Array.prototype.forEach.call( form.elements, function ( f ) {
			if ( ! f.name && f.matches( 'input:not([type="search"], [type="file"]), select, textarea:not([type="search"])' ) && ( 'SELECT' === f.tagName ? f.selectedIndex > 0 : f.value !== f.defaultValue || f.checked !== f.defaultChecked ) ) {
				all.push( [ f.id, f.value, f.checked, f.selectedIndex ] );
			}
		} );
		return JSON.stringify( all );
	}

	/** Remembers what the forms with a Save bar start with. */
	function asSaved( root ) {
		each( root, 'form', function ( form ) {
			if ( ! form.akTouched && form.querySelector( '.ak-savebar' ) ) {
				form.akSaved = values( form );
			}
		} );
	}

	/** A form with a Save bar says when something in it is not saved yet, and stops saying it when the change is taken back. */
	function changed( e ) {
		var form = e.target.form;
		var bar = form && form.querySelector( '.ak-savebar' );
		var is;
		if ( bar ) {
			form.akTouched = true;
			is = form.akSaved !== values( form );
			each( bar, '[data-ak-saved]', function ( t ) {
				t.hidden = is;
			} );
			each( bar, '[data-ak-changed]', function ( t ) {
				t.hidden = ! is;
			} );
			// Only while there is something to lose: a page with this question cannot be kept for the Back button.
			window.removeEventListener( 'beforeunload', leave );
			if ( unsaved() ) {
				window.addEventListener( 'beforeunload', leave );
			}
		}
	}

	/** Whether a form that is not on its way says that something is not saved. A plugin that saves without a new page sets its own words, and this follows them. */
	function unsaved() {
		return !! document.querySelector( '.wrap.ak form:not([data-ak-sent]) .ak-savebar [data-ak-changed]:not([hidden])' );
	}

	/** The browser asks before the page goes. Its words are its own. */
	function leave( e ) {
		if ( unsaved() ) {
			e.preventDefault();
			e.returnValue = true; // For Chrome and Edge before version 119.
			// Still here after a no: another form that was on its way can be sent again.
			// shortcut: a browser does not say what was chosen, so after a yes and 4 seconds of waiting a second press sends twice; use the Navigation API once all browsers of the policy have it.
			window.setTimeout( again, 4000 );
		}
	}

	/** Forms that were sent can be sent once more. */
	function again() {
		each( document, '.wrap.ak [data-ak-sent]', function ( f ) {
			f.removeAttribute( 'data-ak-sent' );
		} );
		each( document, '.wrap.ak :is(button, input)[aria-busy]', function ( b ) {
			b.removeAttribute( 'aria-busy' );
		} );
	}

	/** Ties the help in a settings table to its controls, so it is read out with them. Words that come and go have a role of their own and stay out. */
	function tie( cell ) {
		var to = cell.querySelectorAll( '[role="radiogroup"], [role="group"], fieldset' );
		to = to.length ? to : cell.querySelectorAll( 'input:not([type="hidden"], [type="checkbox"], [type="file"]), select, textarea' );
		to = to.length ? to : cell.querySelectorAll( 'input[type="checkbox"]' );
		each( cell, '.description:not([hidden], [role], [role="status"] *)', function ( help ) {
			while ( ! help.id ) {
				helps++;
				help.id = document.getElementById( 'ak-help-' + helps ) ? '' : 'ak-help-' + helps;
			}
			Array.prototype.forEach.call( to, function ( c ) {
				var ids = ( c.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( Boolean );
				if ( ids.indexOf( help.id ) < 0 ) {
					c.setAttribute( 'aria-describedby', ids.concat( help.id ).join( ' ' ) );
				}
			} );
		} );
	}

	/** Copies a text the old way, for a site without https. */
	function oldCopy( text ) {
		var had = document.activeElement;
		var box = document.createElement( 'textarea' );
		var done = false;
		box.value = text;
		box.readOnly = true;
		box.style.cssText = 'position:fixed;top:0;opacity:0';
		document.body.appendChild( box );
		box.select();
		try {
			done = document.execCommand( 'copy' );
		} catch ( e ) {}
		document.body.removeChild( box );
		if ( had ) {
			had.focus( { preventScroll: true } );
		}
		return done;
	}

	/** Copies what the button names, and says so beside it. When the browser refuses, the text is selected for a copy by hand. */
	function copy( button ) {
		var from = document.getElementById( button.getAttribute( 'data-ak-copy' ) );
		var says = button.parentNode.querySelector( '[data-ak-copied]' );
		var field = from && from.matches( 'input, textarea' );
		var text = from ? ( field ? from.value : from.textContent.trim() ) : '';

		function say( done ) {
			var words = says ? says.getAttribute( done ? 'data-ak-copied' : 'data-ak-not-copied' ) || '' : '';
			if ( ! done && field ) {
				from.select();
			} else if ( ! done ) {
				window.getSelection().selectAllChildren( from );
			}
			if ( says ) {
				window.clearTimeout( says.akTimer );
				says.textContent = '';
				says.classList.toggle( 'is-done', done );
				says.akSaid = words === says.akSaid ? words + '\u00a0' : words; // The same words twice are not read out.
				window.requestAnimationFrame( function () {
					says.textContent = says.akSaid;
				} );
				if ( done ) {
					says.akTimer = window.setTimeout( function () {
						says.textContent = '';
					}, 3000 );
				}
			}
		}

		if ( ! text ) {
			return;
		}
		if ( ! window.navigator.clipboard ) {
			say( oldCopy( text ) );
			return;
		}
		window.navigator.clipboard.writeText( text ).then( function () {
			say( true );
		}, function () {
			say( oldCopy( text ) );
		} );
	}

	/** While a form is on its way its button shows it, and a second press does nothing. */
	function sent( e ) {
		var b = e.submitter || e.target.querySelector( 'button:not([type="button"]), input[type="submit"]' );
		if ( e.defaultPrevented ) {
			return; // Someone said no in a question before it.
		}
		if ( e.target.hasAttribute( 'data-ak-sent' ) ) {
			e.preventDefault();
			return;
		}
		e.target.setAttribute( 'data-ak-sent', '' );
		if ( b ) {
			b.setAttribute( 'aria-busy', 'true' );
		}
	}

	function click( root, e ) {
		var t = e.target;
		var hit, caret;
		if ( e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return;
		}
		hit = t.closest( 'a[data-ak-tab]' );
		if ( hit ) {
			window.history.replaceState( null, '', hit.hash );
			if ( fromAddress( root ) ) {
				e.preventDefault();
				openPanel( root, fromAddress( root ) );
				if ( hit.hasAttribute( 'data-ak-open-part' ) ) {
					openPart( root, hit.getAttribute( 'data-ak-open-part' ) );
				}
				window.scrollTo( 0, 0 );
			}
			return;
		}
		hit = t.closest( 'a[data-ak-to-row]' );
		if ( hit ) {
			if ( goToRow( root, hit.hash ) ) {
				e.preventDefault();
			}
			return;
		}
		hit = t.closest( '[data-ak-to-part]' );
		if ( hit ) {
			openPart( root, hit.getAttribute( 'data-ak-to-part' ) );
			return;
		}
		hit = t.closest( '[data-ak-to]' );
		if ( hit ) {
			if ( openView( hit ) ) {
				e.preventDefault();
			}
			return;
		}
		hit = t.closest( '[data-ak-open]' );
		if ( hit ) {
			if ( openMore( hit ) ) {
				e.preventDefault();
			}
			return;
		}
		hit = t.closest( '[data-ak-close]' );
		if ( hit ) {
			e.preventDefault();
			closeMore( root, hit.closest( '.ak-ask, .ak-extra' ) );
			return;
		}
		hit = t.closest( '[data-ak-copy]' );
		if ( hit ) {
			copy( hit );
			return;
		}
		hit = t.closest( '[data-ak-only]' );
		if ( hit ) {
			only( hit );
			return;
		}
		hit = t.closest( '.ak-main' );
		if ( ! hit ) {
			return;
		}
		caret = t.closest( '.ak-caret' );
		if ( caret || ( ! t.closest( 'a, button, input, select, textarea, label, summary' ) && '' === String( window.getSelection() ) ) ) {
			toggle( hit.parentNode );
		}
	}

	function start( root ) {
		var first = root.querySelector( '[data-ak-panel]' );
		var part = root.querySelector( '[data-ak-part]' );
		var last = '';
		if ( first ) {
			openPanel( root, fromAddress( root ) || first );
		}
		if ( part ) {
			try {
				last = window.sessionStorage.getItem( key( root ) ) || '';
			} catch ( e ) {}
			if ( ! openPart( root, last ) ) {
				openPart( root, part.getAttribute( 'data-ak-part' ) );
			}
		}
		root.addEventListener( 'click', function ( e ) {
			click( root, e );
		} );
		each( root, '.form-table td', tie );
		asSaved( root );
		// The plugin's own script may set a field after this one ran, so look once more when a person comes.
		[ 'pointerdown', 'focusin' ].forEach( function ( on ) {
			root.addEventListener( on, function () {
				if ( ! root.akMet ) {
					root.akMet = true;
					asSaved( root );
				}
			} );
		} );
		root.addEventListener( 'input', changed );
		root.addEventListener( 'change', changed );
		root.addEventListener( 'change', ticked );
		each( root, '[data-ak-list]', count ); // A browser may bring ticks back after a reload.
		each( root, '[data-ak-open]', function ( b ) {
			var box = document.getElementById( b.getAttribute( 'data-ak-open' ) );
			b.setAttribute( 'aria-controls', b.getAttribute( 'data-ak-open' ) );
			b.setAttribute( 'aria-expanded', box && box.classList.contains( 'is-open' ) ? 'true' : 'false' );
		} );
		root.addEventListener( 'submit', sent );
		// A value the browser refuses may stand in a part or in fields that are closed.
		root.addEventListener( 'invalid', function ( e ) {
			var p = e.target.closest( '[data-ak-part].is-closed' );
			if ( p ) {
				openPart( root, p.getAttribute( 'data-ak-part' ) );
			}
			showAround( root, e.target );
		}, true );
		goToRow( root, window.location.hash ); // A link on another page, or on this one before a filter, named a row.
	}

	function ready() {
		each( document, '.wrap.ak', start );
		html.setAttribute( 'data-ak', 'ready' );
		if ( early ) {
			early.parentNode.removeChild( early );
		}
		window.addEventListener( 'pageshow', function ( e ) { // Back from the next page: the form can be sent again.
			if ( e.persisted ) {
				again();
			}
		} );
		window.addEventListener( 'hashchange', function () {
			each( document, '.wrap.ak', function ( root ) {
				if ( fromAddress( root ) ) {
					openPanel( root, fromAddress( root ) );
				}
				goToRow( root, window.location.hash );
			} );
		} );
	}

	if ( 'loading' !== document.readyState ) {
		html.setAttribute( 'data-ak', 'ready' );
		ready();
		return;
	}
	wanted = /^#[a-z][a-z0-9_-]*$/i.test( window.location.hash ) ? window.location.hash : '';
	html.setAttribute( 'data-ak', wanted ? 'named' : 'first' );
	if ( wanted ) { // Until the page is there, only the panel the address names.
		early = document.createElement( 'style' );
		early.textContent = '.wrap.ak:has(' + wanted + '[data-ak-panel]) [data-ak-panel]:not(' + wanted + '){display:none}';
		document.head.appendChild( early );
	}
	document.addEventListener( 'DOMContentLoaded', ready );
}() );
