/*
 * Plugins UI Kit 0.3.0: tabs, parts of a form, views, rows that open, and what
 * a form says while it is changed and sent.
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

	/** A form with a Save bar says when something in it is not saved yet. */
	function changed( e ) {
		var form = e.target.form;
		var bar = form && form.querySelector( '.ak-savebar' );
		if ( bar ) {
			each( bar, '[data-ak-saved]', function ( t ) {
				t.hidden = true;
			} );
			each( bar, '[data-ak-changed]', function ( t ) {
				t.hidden = false;
			} );
		}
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
		root.addEventListener( 'input', changed );
		root.addEventListener( 'change', changed );
		root.addEventListener( 'submit', sent );
		// A value the browser refuses may stand in a part that is closed.
		root.addEventListener( 'invalid', function ( e ) {
			var p = e.target.closest( '[data-ak-part].is-closed' );
			if ( p ) {
				openPart( root, p.getAttribute( 'data-ak-part' ) );
			}
		}, true );
	}

	function ready() {
		each( document, '.wrap.ak', start );
		html.setAttribute( 'data-ak', 'ready' );
		if ( early ) {
			early.parentNode.removeChild( early );
		}
		window.addEventListener( 'pageshow', function ( e ) { // Back from the next page: the form can be sent again.
			if ( e.persisted ) {
				each( document, '.wrap.ak [data-ak-sent]', function ( f ) {
					f.removeAttribute( 'data-ak-sent' );
				} );
				each( document, '.wrap.ak [aria-busy]', function ( b ) {
					b.removeAttribute( 'aria-busy' );
				} );
			}
		} );
		window.addEventListener( 'hashchange', function () {
			each( document, '.wrap.ak', function ( root ) {
				if ( fromAddress( root ) ) {
					openPanel( root, fromAddress( root ) );
				}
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
