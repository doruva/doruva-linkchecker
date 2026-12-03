/**
 * Doruva Linkchecker - shared admin UI kit.
 * Exposes window.doruvaLCUI used by the page scripts.
 */
( function ( window, document, wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var cfg = window.doruvaLC || {};

	/* ------------------------------------------------------------- DOM */

	function h( tag, attrs ) {
		var el = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( key ) {
			var val = attrs[ key ];
			if ( val === null || val === undefined || val === false ) {
				return;
			}
			if ( key === 'class' ) {
				el.className = val;
			} else if ( key === 'text' ) {
				el.textContent = val;
			} else if ( key === 'html' ) {
				el.innerHTML = val; // Only used with static, trusted markup (icons).
			} else if ( key.indexOf( 'on' ) === 0 && typeof val === 'function' ) {
				el.addEventListener( key.substring( 2 ).toLowerCase(), val );
			} else if ( key === 'style' && typeof val === 'object' ) {
				Object.keys( val ).forEach( function ( s ) {
					el.style[ s ] = val[ s ];
				} );
			} else if ( val === true ) {
				el.setAttribute( key, '' );
			} else {
				el.setAttribute( key, String( val ) );
			}
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			append( el, arguments[ i ] );
		}
		return el;
	}

	function append( el, child ) {
		if ( child === null || child === undefined || child === false ) {
			return;
		}
		if ( Array.isArray( child ) ) {
			child.forEach( function ( c ) {
				append( el, c );
			} );
			return;
		}
		if ( typeof child === 'string' || typeof child === 'number' ) {
			el.appendChild( document.createTextNode( String( child ) ) );
			return;
		}
		el.appendChild( child );
	}

	function clear( el ) {
		while ( el.firstChild ) {
			el.removeChild( el.firstChild );
		}
		return el;
	}

	var ICONS = {
		search: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="9" cy="9" r="6"/><path d="m14 14 4 4" stroke-linecap="round"/></svg>',
		refresh: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M16.5 10a6.5 6.5 0 1 1-1.9-4.6M16.5 3.5v3.8h-3.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		map: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="5" cy="6" r="2.2"/><circle cx="15" cy="5" r="2.2"/><circle cx="10" cy="15" r="2.2"/><path d="M7 7l2 6M13 7l-2 6M7.2 5.8l5.6-.6"/></svg>',
		link: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8.5 11.5a3.5 3.5 0 0 0 5 0l2.5-2.5a3.5 3.5 0 0 0-5-5l-1 1M11.5 8.5a3.5 3.5 0 0 0-5 0L4 11a3.5 3.5 0 0 0 5 5l1-1" stroke-linecap="round"/></svg>',
		unlink: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8.5 11.5a3.5 3.5 0 0 0 5 0l2.5-2.5a3.5 3.5 0 0 0-5-5M11.5 8.5a3.5 3.5 0 0 0-5 0L4 11a3.5 3.5 0 0 0 5 5M3 3l14 14" stroke-linecap="round"/></svg>',
		arrow: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 10h11m-4-4 4 4-4 4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		check: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		info: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10" cy="10" r="7.5"/><path d="M10 9v5M10 6.2v.1" stroke-linecap="round"/></svg>',
		close: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15" stroke-linecap="round"/></svg>',
		download: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M10 3v9m-4-4 4 4 4-4M4 16h12" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		sort: '<svg class="dlc-sort-icon" viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 7l3-3.5z" fill="currentColor"/></svg>',
		bulb: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M7.5 14.5h5M8 17h4M10 3a5 5 0 0 0-3 9c.6.5 1 1.2 1 2h4c0-.8.4-1.5 1-2a5 5 0 0 0-3-9z" stroke-linejoin="round"/></svg>',
		edit: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M13.5 3.5l3 3L7 16H4v-3z" stroke-linejoin="round"/></svg>',
		external: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M11 4h5v5M16 4l-7 7M14 12v4H4V6h4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		empty: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="6" cy="7" r="2.5"/><circle cx="18" cy="6" r="2.5"/><circle cx="12" cy="18" r="2.5"/><path d="M8 8.5l3 7M16.5 8l-3 7.5M8.5 6.7l7-.5"/></svg>',
		party: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 20l4.5-12 7.5 7.5zM14 4v2M18 6l-1.5 1.5M20 10h-2M12.5 2.5l.5 1" stroke-linecap="round" stroke-linejoin="round"/></svg>'
	};

	function icon( name ) {
		var span = h( 'span', { class: 'dlc-ico', 'aria-hidden': 'true', html: ICONS[ name ] || '' } );
		span.style.display = 'inline-flex';
		return span;
	}

	/* ------------------------------------------------------------- Formatting */

	var locale = ( document.documentElement.lang || 'en' ).replace( '_', '-' );
	var nf;
	try {
		nf = new Intl.NumberFormat( locale );
	} catch ( e ) {
		nf = new Intl.NumberFormat( 'en' );
	}
	function num( n ) {
		return nf.format( Number( n ) || 0 );
	}

	function date( iso ) {
		if ( ! iso ) {
			return '—';
		}
		var d = new Date( iso.indexOf( 'T' ) === -1 ? iso.replace( ' ', 'T' ) + 'Z' : iso );
		if ( isNaN( d.getTime() ) ) {
			return iso;
		}
		try {
			return d.toLocaleDateString( locale, { year: 'numeric', month: 'short', day: 'numeric' } );
		} catch ( e ) {
			return d.toDateString();
		}
	}

	function ago( iso ) {
		if ( ! iso ) {
			return __( 'never', 'doruva-linkchecker' );
		}
		var d = new Date( iso );
		var s = Math.round( ( Date.now() - d.getTime() ) / 1000 );
		if ( s < 60 ) {
			return __( 'just now', 'doruva-linkchecker' );
		}
		if ( s < 3600 ) {
			return sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%d minute ago', '%d minutes ago', Math.round( s / 60 ), 'doruva-linkchecker' ), Math.round( s / 60 ) );
		}
		if ( s < 86400 ) {
			return sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%d hour ago', '%d hours ago', Math.round( s / 3600 ), 'doruva-linkchecker' ), Math.round( s / 3600 ) );
		}
		return sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%d day ago', '%d days ago', Math.round( s / 86400 ), 'doruva-linkchecker' ), Math.round( s / 86400 ) );
	}

	var STATUS = {
		orphan: __( 'Orphan', 'doruva-linkchecker' ),
		deadend: __( 'Dead end', 'doruva-linkchecker' ),
		weak: __( 'Weak', 'doruva-linkchecker' ),
		healthy: __( 'Healthy', 'doruva-linkchecker' )
	};
	var STATUS_HELP = {
		orphan: __( 'No other content links here.', 'doruva-linkchecker' ),
		deadend: __( 'Does not link to any other content.', 'doruva-linkchecker' ),
		weak: __( 'Only a few internal links point here.', 'doruva-linkchecker' ),
		healthy: __( 'Linked from and linking to other content.', 'doruva-linkchecker' )
	};
	var LINK_STATUS = {
		ok: __( 'OK', 'doruva-linkchecker' ),
		redirect: __( 'Redirect', 'doruva-linkchecker' ),
		broken: __( 'Broken', 'doruva-linkchecker' ),
		timeout: __( 'Timeout', 'doruva-linkchecker' ),
		dns: __( 'DNS error', 'doruva-linkchecker' ),
		ssl: __( 'SSL error', 'doruva-linkchecker' ),
		unchecked: __( 'Not checked', 'doruva-linkchecker' ),
		skipped: __( 'Excluded', 'doruva-linkchecker' )
	};

	function errorText( item ) {
		var map = {
			deleted: __( 'The linked content was deleted.', 'doruva-linkchecker' ),
			trashed: __( 'The linked content is in the trash.', 'doruva-linkchecker' ),
			draft: __( 'The linked content is not published (draft).', 'doruva-linkchecker' ),
			scheduled: __( 'The linked content is scheduled and not live yet.', 'doruva-linkchecker' ),
			'private': __( 'The linked content is private.', 'doruva-linkchecker' ),
			unpublished: __( 'The linked content is not published.', 'doruva-linkchecker' ),
			file_missing: __( 'The file does not exist in the uploads folder.', 'doruva-linkchecker' ),
			term_missing: __( 'The category or tag does not exist.', 'doruva-linkchecker' ),
			excluded: __( 'Excluded by your settings.', 'doruva-linkchecker' ),
			blocked: __( 'Not checked: the address points to a local or private network.', 'doruva-linkchecker' ),
			no_response: __( 'The server did not respond.', 'doruva-linkchecker' )
		};
		if ( map[ item.error ] ) {
			return map[ item.error ];
		}
		if ( item.status === 'dns' ) {
			return __( 'The domain name could not be resolved.', 'doruva-linkchecker' );
		}
		if ( item.status === 'timeout' ) {
			return __( 'The server took too long to respond.', 'doruva-linkchecker' );
		}
		if ( item.status === 'ssl' ) {
			return __( 'The SSL certificate could not be verified.', 'doruva-linkchecker' );
		}
		if ( item.code === 404 ) {
			return __( 'Page not found (404).', 'doruva-linkchecker' );
		}
		if ( item.code === 410 ) {
			return __( 'Page permanently removed (410).', 'doruva-linkchecker' );
		}
		if ( item.code >= 500 ) {
			return sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Server error (%d).', 'doruva-linkchecker' ), item.code );
		}
		if ( item.code >= 400 ) {
			return sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Request refused (%d).', 'doruva-linkchecker' ), item.code );
		}
		return item.error || '';
	}

	function badge( status, label, title ) {
		var text = label || STATUS[ status ] || LINK_STATUS[ status ] || status;
		return h( 'span', { class: 'dlc-badge dlc-badge-' + status, title: title || STATUS_HELP[ status ] || null }, text );
	}

	function typeLabel( type ) {
		return ( cfg.types && cfg.types[ type ] ) || type;
	}

	/* ------------------------------------------------------------- API */

	function api( path, opts ) {
		opts = opts || {};
		var query = '';
		if ( opts.query ) {
			var parts = [];
			Object.keys( opts.query ).forEach( function ( k ) {
				var v = opts.query[ k ];
				if ( v !== '' && v !== null && v !== undefined ) {
					parts.push( encodeURIComponent( k ) + '=' + encodeURIComponent( v ) );
				}
			} );
			query = parts.length ? '?' + parts.join( '&' ) : '';
		}
		return wp.apiFetch( {
			path: '/' + cfg.ns + '/' + path + query,
			method: opts.method || 'GET',
			data: opts.data
		} );
	}

	function errMsg( err ) {
		return ( err && err.message ) || __( 'Something went wrong. Please try again.', 'doruva-linkchecker' );
	}

	/* ------------------------------------------------------------- Toasts */

	function toast( message, type, action ) {
		var box = document.getElementById( 'dlc-toasts' );
		if ( ! box ) {
			box = h( 'div', { class: 'dlc-toasts', id: 'dlc-toasts', role: 'status', 'aria-live': 'polite' } );
			document.body.appendChild( box );
		}
		var el = h( 'div', { class: 'dlc-toast dlc-toast-' + ( type || 'info' ) }, h( 'span', null, message ) );
		var timer;
		if ( action ) {
			el.appendChild(
				h( 'button', {
					type: 'button',
					onClick: function () {
						action.onClick();
						remove();
					}
				}, action.label )
			);
		}
		function remove() {
			clearTimeout( timer );
			if ( el.parentNode ) {
				el.parentNode.removeChild( el );
			}
		}
		box.appendChild( el );
		timer = setTimeout( remove, action ? 9000 : 4500 );
		return remove;
	}

	function undoToast( message, undoItems, after ) {
		if ( ! undoItems || ! undoItems.length ) {
			toast( message, 'success' );
			return;
		}
		toast( message, 'success', {
			label: __( 'Undo', 'doruva-linkchecker' ),
			onClick: function () {
				api( 'undo', { method: 'POST', data: { items: undoItems } } ).then( function ( res ) {
					if ( res.errors && res.errors.length ) {
						toast( res.errors[ 0 ], 'error' );
					} else {
						toast( __( 'Change undone.', 'doruva-linkchecker' ), 'success' );
					}
					if ( after ) {
						after();
					}
				} ).catch( function ( e ) {
					toast( errMsg( e ), 'error' );
				} );
			}
		} );
	}

	/* ------------------------------------------------------------- Modal */

	function modal( opts ) {
		var previous = document.activeElement;
		var titleId = 'dlc-modal-title-' + Date.now();
		var dialog = h( 'div', { class: 'dlc-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId } );
		var backdrop = h( 'div', { class: 'dlc-modal-backdrop' }, dialog );
		var body = h( 'div', { class: 'dlc-modal-body' }, opts.body );
		var foot = h( 'div', { class: 'dlc-modal-foot' } );

		function close() {
			document.removeEventListener( 'keydown', onKey, true );
			if ( backdrop.parentNode ) {
				backdrop.parentNode.removeChild( backdrop );
			}
			if ( previous && previous.focus ) {
				previous.focus();
			}
		}
		function onKey( e ) {
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close();
			} else if ( e.key === 'Tab' ) {
				var f = dialog.querySelectorAll( 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])' );
				if ( ! f.length ) {
					return;
				}
				var first = f[ 0 ];
				var last = f[ f.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			}
		}
		( opts.actions || [] ).forEach( function ( a ) {
			foot.appendChild(
				h( 'button', {
					type: 'button',
					class: 'dlc-btn ' + ( a.primary ? 'dlc-btn-primary' : '' ),
					onClick: function () {
						var r = a.onClick ? a.onClick( close ) : true;
						if ( r !== false && ! a.keepOpen ) {
							close();
						}
					}
				}, a.label )
			);
		} );
		append( dialog, [
			h( 'div', { class: 'dlc-modal-head' },
				h( 'h2', { id: titleId }, opts.title ),
				h( 'button', { type: 'button', class: 'dlc-btn dlc-btn-ghost dlc-iconbtn', 'aria-label': __( 'Close', 'doruva-linkchecker' ), onClick: close }, icon( 'close' ) )
			),
			body,
			foot
		] );
		backdrop.addEventListener( 'mousedown', function ( e ) {
			if ( e.target === backdrop ) {
				close();
			}
		} );
		document.addEventListener( 'keydown', onKey, true );
		( document.querySelector( '.dlc-wrap' ) || document.body ).appendChild( backdrop );
		var focusTarget = dialog.querySelector( 'input, select, textarea' ) || dialog.querySelector( '.dlc-modal-foot .dlc-btn-primary' ) || dialog.querySelector( 'button' );
		if ( focusTarget ) {
			focusTarget.focus();
		}
		return { close: close, body: body };
	}

	function confirmDialog( title, text, label ) {
		return new Promise( function ( resolve ) {
			var done = false;
			modal( {
				title: title,
				body: h( 'p', null, text ),
				actions: [
					{ label: __( 'Cancel', 'doruva-linkchecker' ), onClick: function () {
						done = true;
						resolve( false );
					} },
					{ label: label || __( 'Continue', 'doruva-linkchecker' ), primary: true, onClick: function () {
						done = true;
						resolve( true );
					} }
				]
			} );
			// Resolve false if closed via Esc/backdrop.
			var iv = setInterval( function () {
				if ( ! document.querySelector( '.dlc-modal-backdrop' ) ) {
					clearInterval( iv );
					if ( ! done ) {
						resolve( false );
					}
				}
			}, 300 );
		} );
	}

	/* ------------------------------------------------------------- Widgets */

	function button( label, opts ) {
		opts = opts || {};
		var b = h( 'button', {
			type: 'button',
			class: 'dlc-btn ' + ( opts.variant ? 'dlc-btn-' + opts.variant : '' ) + ( opts.small ? ' dlc-btn-sm' : '' ) + ( opts.className ? ' ' + opts.className : '' ),
			onClick: opts.onClick,
			'aria-label': opts.ariaLabel || null,
			title: opts.title || null,
			disabled: opts.disabled || null
		}, opts.icon ? icon( opts.icon ) : null, label );
		return b;
	}

	function busy( btn, on ) {
		if ( ! btn ) {
			return;
		}
		btn.classList.toggle( 'is-busy', !! on );
		btn.setAttribute( 'aria-busy', on ? 'true' : 'false' );
	}

	function linkButton( label, href, opts ) {
		opts = opts || {};
		return h( 'a', {
			class: 'dlc-btn ' + ( opts.variant ? 'dlc-btn-' + opts.variant : '' ) + ( opts.small ? ' dlc-btn-sm' : '' ),
			href: href,
			target: opts.target || null,
			rel: opts.target ? 'noopener' : null
		}, opts.icon ? icon( opts.icon ) : null, label );
	}

	function searchBox( value, placeholder, onInput ) {
		var input = h( 'input', { type: 'search', value: value || '', placeholder: placeholder, 'aria-label': placeholder } );
		var t;
		input.addEventListener( 'input', function () {
			clearTimeout( t );
			t = setTimeout( function () {
				onInput( input.value.trim() );
			}, 300 );
		} );
		return h( 'label', { class: 'dlc-search' }, icon( 'search' ), input );
	}

	function segment( options, current, onChange, label ) {
		var wrap = h( 'div', { class: 'dlc-segment', role: 'group', 'aria-label': label || null } );
		options.forEach( function ( o ) {
			wrap.appendChild(
				h( 'button', {
					type: 'button',
					'aria-pressed': o.value === current ? 'true' : 'false',
					onClick: function () {
						onChange( o.value );
					}
				}, o.dot ? h( 'span', { class: 'dlc-dot dlc-dot-' + o.dot } ) : null, o.label, o.count !== undefined ? h( 'span', { class: 'dlc-count' }, num( o.count ) ) : null )
			);
		} );
		return wrap;
	}

	function select( options, current, onChange, label ) {
		var s = h( 'select', { 'aria-label': label } );
		options.forEach( function ( o ) {
			var opt = h( 'option', { value: o.value }, o.label );
			if ( String( o.value ) === String( current ) ) {
				opt.selected = true;
			}
			s.appendChild( opt );
		} );
		s.addEventListener( 'change', function () {
			onChange( s.value );
		} );
		return s;
	}

	function empty( title, text, action, iconName ) {
		return h( 'div', { class: 'dlc-empty' },
			h( 'div', { class: 'dlc-empty-icon', html: ICONS[ iconName || 'empty' ] } ),
			h( 'h3', null, title ),
			text ? h( 'p', null, text ) : null,
			action || null
		);
	}

	function loading( text ) {
		return h( 'div', { class: 'dlc-loading' }, h( 'span', { class: 'dlc-spinner', 'aria-hidden': 'true' } ), text || __( 'Loading…', 'doruva-linkchecker' ) );
	}

	function notice( text, kind, extra ) {
		return h( 'div', { class: 'dlc-notice' + ( kind ? ' dlc-notice-' + kind : '' ) }, icon( 'info' ), h( 'div', null, h( 'p', null, text ), extra || null ) );
	}

	function ring( score, size ) {
		var r = 34;
		var c = 2 * Math.PI * r;
		var v = score === null || score === undefined ? 0 : Math.max( 0, Math.min( 100, score ) );
		var cls = v >= 80 ? 'good' : ( v >= 55 ? 'fair' : 'poor' );
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 80 80' );
		svg.setAttribute( 'width', size || 96 );
		svg.setAttribute( 'height', size || 96 );
		svg.setAttribute( 'class', 'dlc-ring dlc-ring-' + cls );
		svg.setAttribute( 'role', 'img' );
		svg.setAttribute( 'aria-label', sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Link health score %s out of 100', 'doruva-linkchecker' ), score === null ? '–' : v ) );
		var bg = document.createElementNS( ns, 'circle' );
		bg.setAttribute( 'cx', 40 );
		bg.setAttribute( 'cy', 40 );
		bg.setAttribute( 'r', r );
		bg.setAttribute( 'class', 'dlc-ring-bg' );
		var fg = document.createElementNS( ns, 'circle' );
		fg.setAttribute( 'cx', 40 );
		fg.setAttribute( 'cy', 40 );
		fg.setAttribute( 'r', r );
		fg.setAttribute( 'class', 'dlc-ring-fg' );
		fg.setAttribute( 'stroke-dasharray', c.toFixed( 2 ) );
		fg.setAttribute( 'stroke-dashoffset', c.toFixed( 2 ) );
		fg.setAttribute( 'transform', 'rotate(-90 40 40)' );
		var tx = document.createElementNS( ns, 'text' );
		tx.setAttribute( 'x', 40 );
		tx.setAttribute( 'y', 47 );
		tx.setAttribute( 'text-anchor', 'middle' );
		tx.setAttribute( 'class', 'dlc-ring-text' );
		tx.textContent = score === null || score === undefined ? '–' : String( v );
		svg.appendChild( bg );
		svg.appendChild( fg );
		svg.appendChild( tx );
		requestAnimationFrame( function () {
			requestAnimationFrame( function () {
				fg.setAttribute( 'stroke-dashoffset', ( c * ( 1 - v / 100 ) ).toFixed( 2 ) );
			} );
		} );
		return svg;
	}

	/**
	 * Sortable/selectable table.
	 * cols: [{ key, label, num, sortable, render(row), className }]
	 */
	function table( opts ) {
		var thead = h( 'thead' );
		var tr = h( 'tr' );
		var selected = opts.selected || {};
		var checkAll;
		if ( opts.selectable ) {
			checkAll = h( 'input', { type: 'checkbox', 'aria-label': __( 'Select all', 'doruva-linkchecker' ) } );
			var allOn = opts.rows.length && opts.rows.every( function ( r ) {
				return selected[ r[ opts.idKey || 'id' ] ];
			} );
			checkAll.checked = !! allOn;
			checkAll.addEventListener( 'change', function () {
				opts.rows.forEach( function ( r ) {
					if ( checkAll.checked ) {
						selected[ r[ opts.idKey || 'id' ] ] = true;
					} else {
						delete selected[ r[ opts.idKey || 'id' ] ];
					}
				} );
				if ( opts.onSelect ) {
					opts.onSelect( selected );
				}
			} );
			tr.appendChild( h( 'th', { class: 'dlc-col-check', scope: 'col' }, checkAll ) );
		}
		opts.cols.forEach( function ( col ) {
			var th = h( 'th', { scope: 'col', class: ( col.num ? 'is-num ' : '' ) + ( col.className || '' ) } );
			if ( col.sortable && opts.onSort ) {
				var active = opts.sort && opts.sort.key === col.key;
				if ( active ) {
					th.setAttribute( 'aria-sort', opts.sort.dir === 'asc' ? 'ascending' : 'descending' );
				}
				th.appendChild( h( 'button', {
					type: 'button',
					onClick: function () {
						var dir = active && opts.sort.dir === 'desc' ? 'asc' : 'desc';
						if ( ! active && ( col.key === 'title' || col.key === 'url' || col.key === 'type' ) ) {
							dir = 'asc';
						}
						opts.onSort( { key: col.key, dir: dir } );
					}
				}, col.label, h( 'span', { html: ICONS.sort, style: { display: 'inline-flex' } } ) ) );
			} else {
				th.appendChild( document.createTextNode( col.label ) );
			}
			tr.appendChild( th );
		} );
		thead.appendChild( tr );
		var tbody = h( 'tbody' );
		opts.rows.forEach( function ( row ) {
			var id = row[ opts.idKey || 'id' ];
			var r = h( 'tr', { class: selected[ id ] ? 'is-selected' : null } );
			if ( opts.selectable ) {
				var cb = h( 'input', { type: 'checkbox', 'aria-label': __( 'Select row', 'doruva-linkchecker' ) } );
				cb.checked = !! selected[ id ];
				cb.addEventListener( 'change', function () {
					if ( cb.checked ) {
						selected[ id ] = true;
					} else {
						delete selected[ id ];
					}
					r.classList.toggle( 'is-selected', cb.checked );
					if ( opts.onSelect ) {
						opts.onSelect( selected );
					}
				} );
				r.appendChild( h( 'td', { class: 'dlc-col-check' }, cb ) );
			}
			opts.cols.forEach( function ( col ) {
				var content = col.render ? col.render( row ) : row[ col.key ];
				var td = h( 'td', { class: ( col.num ? 'is-num ' : '' ) + ( col.className || '' ) } );
				append( td, content );
				r.appendChild( td );
			} );
			tbody.appendChild( r );
		} );
		return h( 'div', { class: 'dlc-table-wrap' }, h( 'table', { class: 'dlc-table' }, thead, tbody ) );
	}

	function numCell( n, bad ) {
		return h( 'span', { class: n === 0 ? 'dlc-num-zero' : ( bad ? 'dlc-num-bad' : null ) }, num( n ) );
	}

	function pager( page, pages, total, onPage ) {
		var info = sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s item', '%s items', total, 'doruva-linkchecker' ), num( total ) );
		var prev = button( __( 'Previous', 'doruva-linkchecker' ), { small: true, disabled: page <= 1, onClick: function () {
			onPage( page - 1 );
		} } );
		var next = button( __( 'Next', 'doruva-linkchecker' ), { small: true, disabled: page >= pages, onClick: function () {
			onPage( page + 1 );
		} } );
		return h( 'div', { class: 'dlc-table-foot' },
			h( 'span', null, info ),
			pages > 1 ? h( 'div', { class: 'dlc-pager' }, prev, h( 'span', null, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Page %1$s of %2$s', 'doruva-linkchecker' ), num( page ), num( pages ) ) ), next ) : null
		);
	}

	/* ------------------------------------------------------------- URL state */

	function getParam( name, fallback ) {
		var v = new URLSearchParams( window.location.search ).get( name );
		return v === null ? fallback : v;
	}

	function setParams( params ) {
		var url = new URL( window.location.href );
		Object.keys( params ).forEach( function ( k ) {
			if ( params[ k ] === '' || params[ k ] === null || params[ k ] === undefined ) {
				url.searchParams.delete( k );
			} else {
				url.searchParams.set( k, params[ k ] );
			}
		} );
		window.history.replaceState( null, '', url.toString() );
	}

	function pageUrl( page, params ) {
		var url = new URL( cfg.urls[ page ], window.location.href );
		Object.keys( params || {} ).forEach( function ( k ) {
			url.searchParams.set( k, params[ k ] );
		} );
		return url.toString();
	}

	/* ------------------------------------------------------------- Scan controller */

	var scan = {
		state: cfg.scan || { status: 'idle' },
		listeners: [],
		running: false,
		onDone: function ( fn ) {
			this.listeners.push( fn );
		},
		render: function () {
			var bar = document.getElementById( 'dlc-scanbar' );
			if ( ! bar ) {
				return;
			}
			var st = this.state;
			if ( st.status !== 'running' ) {
				bar.hidden = true;
				return;
			}
			var pct = st.total ? Math.min( 100, Math.round( ( st.done / st.total ) * 100 ) ) : 0;
			clear( bar );
			bar.hidden = false;
			append( bar, [
				h( 'span', { class: 'dlc-spinner', 'aria-hidden': 'true' } ),
				h( 'span', { class: 'dlc-scanbar-text' }, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Scanning content… %1$s of %2$s (%3$s%%)', 'doruva-linkchecker' ), num( st.done ), num( st.total ), pct ) ),
				h( 'div', { class: 'dlc-progress', role: 'progressbar', 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-valuenow': pct, 'aria-label': __( 'Scan progress', 'doruva-linkchecker' ) }, h( 'span', { style: { width: pct + '%' } } ) ),
				button( __( 'Pause', 'doruva-linkchecker' ), { small: true, variant: 'ghost', onClick: function () {
					scan.cancel();
				} } )
			] );
		},
		start: function () {
			var self = this;
			return api( 'scan/start', { method: 'POST' } ).then( function ( st ) {
				self.state = st;
				self.render();
				self.loop();
			} ).catch( function ( e ) {
				toast( errMsg( e ), 'error' );
			} );
		},
		cancel: function () {
			var self = this;
			api( 'scan/cancel', { method: 'POST' } ).then( function ( st ) {
				self.state = st;
				self.running = false;
				self.render();
				toast( __( 'Scan paused. It will continue in the background later or when you start it again.', 'doruva-linkchecker' ) );
			} );
		},
		loop: function () {
			var self = this;
			if ( self.running ) {
				return;
			}
			self.running = true;
			function step() {
				if ( self.state.status !== 'running' ) {
					self.running = false;
					return;
				}
				api( 'scan/step', { method: 'POST' } ).then( function ( st ) {
					self.state = st;
					self.render();
					if ( st.status === 'running' ) {
						setTimeout( step, 50 );
					} else {
						self.running = false;
						if ( st.status === 'done' ) {
							toast( sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Scan complete: %1$s items, %2$s links.', 'doruva-linkchecker' ), num( st.total ), num( st.links ) ), 'success' );
							self.listeners.forEach( function ( fn ) {
								fn( st );
							} );
						}
					}
				} ).catch( function ( e ) {
					self.running = false;
					toast( errMsg( e ), 'error' );
					setTimeout( function () {
						self.loop();
					}, 4000 );
				} );
			}
			step();
		}
	};

	function headerActions( extra ) {
		var box = document.getElementById( 'dlc-header-actions' );
		if ( ! box ) {
			return;
		}
		clear( box );
		append( box, extra || [] );
		var btn = button( __( 'Rescan', 'doruva-linkchecker' ), {
			icon: 'refresh',
			onClick: function () {
				busy( btn, true );
				scan.start().then( function () {
					busy( btn, false );
				} );
			},
			title: __( 'Rebuild the link index from all content', 'doruva-linkchecker' )
		} );
		box.appendChild( btn );
	}

	function boot( renderFn ) {
		var root = document.getElementById( 'dlc-root' );
		if ( ! root ) {
			return;
		}
		scan.render();
		if ( scan.state.status === 'running' ) {
			scan.loop();
		}
		renderFn( root );
	}

	window.doruvaLCUI = {
		cfg: cfg,
		h: h,
		append: append,
		clear: clear,
		icon: icon,
		ICONS: ICONS,
		num: num,
		date: date,
		ago: ago,
		STATUS: STATUS,
		STATUS_HELP: STATUS_HELP,
		LINK_STATUS: LINK_STATUS,
		errorText: errorText,
		badge: badge,
		typeLabel: typeLabel,
		api: api,
		errMsg: errMsg,
		toast: toast,
		undoToast: undoToast,
		modal: modal,
		confirm: confirmDialog,
		button: button,
		busy: busy,
		linkButton: linkButton,
		searchBox: searchBox,
		segment: segment,
		select: select,
		empty: empty,
		loading: loading,
		notice: notice,
		ring: ring,
		table: table,
		numCell: numCell,
		pager: pager,
		getParam: getParam,
		setParams: setParams,
		pageUrl: pageUrl,
		scan: scan,
		headerActions: headerActions,
		boot: boot
	};
}( window, document, window.wp ) );
