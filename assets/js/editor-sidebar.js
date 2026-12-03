/**
 * Doruva Linkchecker - block editor sidebar.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useCallback = wp.element.useCallback;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var components = wp.components;
	var useSelect = wp.data.useSelect;
	var editorPkg = wp.editor || {};
	var editPost = wp.editPost || {};
	var PluginSidebar = editorPkg.PluginSidebar || editPost.PluginSidebar;
	var PluginSidebarMoreMenuItem = editorPkg.PluginSidebarMoreMenuItem || editPost.PluginSidebarMoreMenuItem;
	var cfg = window.doruvaLCEditor || {};

	if ( ! PluginSidebar || ! wp.plugins ) {
		return;
	}

	var STATUS = {
		orphan: __( 'Orphan', 'doruva-linkchecker' ),
		deadend: __( 'Dead end', 'doruva-linkchecker' ),
		weak: __( 'Weak', 'doruva-linkchecker' ),
		healthy: __( 'Healthy', 'doruva-linkchecker' )
	};

	var icon = el( 'svg', { width: 24, height: 24, viewBox: '0 0 24 24', 'aria-hidden': true },
		el( 'circle', { cx: 6, cy: 7, r: 2.6, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6 } ),
		el( 'circle', { cx: 18, cy: 6, r: 2.6, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6 } ),
		el( 'circle', { cx: 12, cy: 18, r: 2.6, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6 } ),
		el( 'path', { d: 'M8 8.8l3 6.6M16.6 8.3l-3.3 7.2M8.6 6.8l6.8-.5', fill: 'none', stroke: 'currentColor', strokeWidth: 1.6 } )
	);

	function api( path, opts ) {
		opts = opts || {};
		return wp.apiFetch( { path: '/' + cfg.ns + '/' + path, method: opts.method || 'GET', data: opts.data } );
	}

	/* ---------- Client-side link insertion into blocks (for unsaved editor content) ---------- */

	var VARIANTS = { i: 'iIİı', c: 'cCçÇ', s: 'sSşŞ', g: 'gGğĞ', o: 'oOöÖ', u: 'uUüÜ' };

	function phraseRegex( stems ) {
		var parts = stems.map( function ( stem ) {
			var out = '';
			Array.from( stem ).forEach( function ( ch ) {
				out += VARIANTS[ ch ] ? '[' + VARIANTS[ ch ] + ']' : ch.replace( /[.*+?^${}()|[\]\\\/-]/g, '\\$&' );
			} );
			return out + '[\\p{L}\\p{M}]*';
		} );
		return new RegExp( '(?<![\\p{L}\\p{N}])' + parts.join( '(?:[\\s\\u00A0\\-]+)' ) + '(?![\\p{L}\\p{N}])', 'iu' );
	}

	/**
	 * Wrap the first linkable occurrence of the phrase in an HTML string.
	 *
	 * @return {string|null} New HTML or null.
	 */
	function linkInHtml( html, re, url ) {
		var parts = html.split( /(<[^>]*>)/ );
		var depth = 0;
		var forbidden = /^(a|h[1-6]|code|pre|button|script|style)$/i;
		for ( var i = 0; i < parts.length; i++ ) {
			var p = parts[ i ];
			if ( p.charAt( 0 ) === '<' ) {
				var m = /^<(\/)?([a-z0-9]+)/i.exec( p );
				if ( m && forbidden.test( m[ 2 ] ) ) {
					depth += m[ 1 ] ? -1 : 1;
				}
				continue;
			}
			if ( depth > 0 || ! p ) {
				continue;
			}
			var match = re.exec( p );
			if ( match ) {
				parts[ i ] = p.slice( 0, match.index ) + '<a href="' + url.replace( /"/g, '&quot;' ) + '">' + match[ 0 ] + '</a>' + p.slice( match.index + match[ 0 ].length );
				return parts.join( '' );
			}
		}
		return null;
	}

	function insertInEditor( stems, url ) {
		var re = phraseRegex( stems );
		var be = wp.data.select( 'core/block-editor' );
		var dispatch = wp.data.dispatch( 'core/block-editor' );
		var allowed = [ 'core/paragraph', 'core/list-item', 'core/quote', 'core/verse', 'core/details' ];
		function walk( blocks ) {
			for ( var i = 0; i < blocks.length; i++ ) {
				var b = blocks[ i ];
				if ( allowed.indexOf( b.name ) !== -1 && b.attributes && b.attributes.content !== undefined ) {
					var html = String( b.attributes.content );
					var next = linkInHtml( html, re, url );
					if ( next ) {
						dispatch.updateBlockAttributes( b.clientId, { content: next } );
						return true;
					}
				}
				if ( b.innerBlocks && b.innerBlocks.length && walk( b.innerBlocks ) ) {
					return true;
				}
			}
			return false;
		}
		return walk( be.getBlocks() );
	}

	/* ---------- Components ---------- */

	function Stat( props ) {
		return el( 'div', { className: 'doruva-lc-ed-stat' + ( props.bad ? ' is-bad' : '' ) }, el( 'strong', null, props.value ), el( 'span', null, props.label ) );
	}

	function Sentence( props ) {
		var m = /^(.*?)\[\[(.*?)\]\](.*)$/s.exec( props.text || '' );
		if ( ! m ) {
			return el( 'p', { className: 'doruva-lc-ed-sentence' }, props.text );
		}
		return el( 'p', { className: 'doruva-lc-ed-sentence' }, m[ 1 ], el( 'mark', null, m[ 2 ] ), m[ 3 ] );
	}

	function Sidebar() {
		var postId = useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostId();
		}, [] );
		var isSaving = useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return ed.isSavingPost() && ! ed.isAutosavingPost();
		}, [] );
		var stateHook = useState( { loading: true } );
		var state = stateHook[ 0 ];
		var setState = stateHook[ 1 ];
		var doneHook = useState( {} );
		var done = doneHook[ 0 ];
		var setDone = doneHook[ 1 ];
		var noticeHook = useState( null );
		var notice = noticeHook[ 0 ];
		var setNotice = noticeHook[ 1 ];

		var load = useCallback( function () {
			if ( ! postId ) {
				return;
			}
			setState( { loading: true } );
			Promise.all( [ api( 'post/' + postId ), api( 'post/' + postId + '/suggestions' ) ] ).then( function ( r ) {
				setState( { loading: false, post: r[ 0 ], sug: r[ 1 ] } );
			} ).catch( function ( e ) {
				setState( { loading: false, error: e.message || __( 'Could not load link data.', 'doruva-linkchecker' ) } );
			} );
		}, [ postId ] );

		useEffect( function () {
			load();
		}, [ load ] );

		// Refresh after a manual save completes.
		var wasSaving = useState( false );
		useEffect( function () {
			if ( wasSaving[ 0 ] && ! isSaving ) {
				setTimeout( load, 800 );
			}
			wasSaving[ 1 ]( isSaving );
		}, [ isSaving ] );

		if ( state.loading ) {
			return el( components.PanelBody, null, el( components.Spinner ) );
		}
		if ( state.error ) {
			return el( components.PanelBody, null, el( components.Notice, { status: 'error', isDismissible: false }, state.error ) );
		}
		var post = state.post;
		var sug = state.sug || {};
		var inbound = ( sug.inbound && sug.inbound.items ) || [];
		var outbound = ( sug.outbound && sug.outbound.items ) || [];

		function insertHere( item, key ) {
			var ok = insertInEditor( item.match.stems, item.target.view );
			if ( ok ) {
				var d = Object.assign( {}, done );
				d[ key ] = true;
				setDone( d );
				setNotice( { status: 'success', text: __( 'Link added. Save the post to keep it.', 'doruva-linkchecker' ) } );
			} else {
				setNotice( { status: 'warning', text: __( 'The phrase was not found in an editable paragraph. It may be inside a heading or another link.', 'doruva-linkchecker' ) } );
			}
		}

		function insertRemote( item, key ) {
			api( 'suggestions/insert', { method: 'POST', data: { source: item.source.id, target: item.target.id, stems: item.match.stems.join( ' ' ), occurrence: item.match.occurrence, text: item.match.text } } ).then( function ( res ) {
				var d = Object.assign( {}, done );
				d[ key ] = res;
				setDone( d );
				setNotice( { status: 'success', text: sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Link added in “%s”.', 'doruva-linkchecker' ), item.source.title ) } );
			} ).catch( function ( e ) {
				setNotice( { status: 'error', text: e.message } );
			} );
		}

		function undoRemote( key ) {
			var res = done[ key ];
			api( 'undo', { method: 'POST', data: { items: [ { post_id: res.post_id, token: res.undo } ] } } ).then( function () {
				var d = Object.assign( {}, done );
				delete d[ key ];
				setDone( d );
				setNotice( { status: 'info', text: __( 'Change undone.', 'doruva-linkchecker' ) } );
			} );
		}

		var children = [];
		if ( notice ) {
			children.push( el( components.Notice, { key: 'n', status: notice.status, onRemove: function () {
				setNotice( null );
			} }, notice.text ) );
		}
		children.push( el( components.PanelBody, { key: 'stats', title: __( 'Link health', 'doruva-linkchecker' ), initialOpen: true },
			! post.indexed ? el( 'p', { className: 'doruva-lc-ed-muted' }, __( 'This content is not part of the link index yet (it may be unpublished or excluded). Publish it to see its links.', 'doruva-linkchecker' ) ) : null,
			post.status ? el( 'p', null, el( 'span', { className: 'doruva-lc-ed-badge is-' + post.status }, STATUS[ post.status ] ) ) : null,
			el( 'div', { className: 'doruva-lc-ed-stats' },
				el( Stat, { value: post.in, label: __( 'Inbound', 'doruva-linkchecker' ), bad: post.indexed && post.in === 0 } ),
				el( Stat, { value: post.out, label: __( 'Outbound', 'doruva-linkchecker' ), bad: post.indexed && post.out === 0 } ),
				el( Stat, { value: post.ext, label: __( 'External', 'doruva-linkchecker' ) } ),
				el( Stat, { value: post.broken, label: __( 'Broken', 'doruva-linkchecker' ), bad: post.broken > 0 } )
			),
			el( 'p', { className: 'doruva-lc-ed-muted' }, __( 'Counts reflect the last saved version.', 'doruva-linkchecker' ) ),
			el( 'div', { className: 'doruva-lc-ed-actions' },
				el( components.Button, { variant: 'secondary', onClick: load, size: 'compact' }, __( 'Refresh', 'doruva-linkchecker' ) ),
				cfg.mapUrl ? el( components.Button, { variant: 'tertiary', href: cfg.mapUrl + '&focus=' + postId, target: '_blank', size: 'compact' }, __( 'Open on link map', 'doruva-linkchecker' ) ) : null
			)
		) );

		children.push( el( components.PanelBody, { key: 'out', title: sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Links to add here (%d)', 'doruva-linkchecker' ), outbound.length ), initialOpen: true },
			outbound.length ? outbound.map( function ( item, i ) {
				var key = 'o' + i;
				return el( 'div', { className: 'doruva-lc-ed-sugg', key: key },
					el( 'strong', null, item.target.title ),
					el( Sentence, { text: item.match.sentence } ),
					done[ key ] ? el( 'span', { className: 'doruva-lc-ed-badge is-healthy' }, __( 'Added', 'doruva-linkchecker' ) ) : el( components.Button, { variant: 'secondary', size: 'compact', onClick: function () {
						insertHere( item, key );
					} }, __( 'Add link', 'doruva-linkchecker' ) )
				);
			} ) : el( 'p', { className: 'doruva-lc-ed-muted' }, __( 'No phrases in this content match other pages yet.', 'doruva-linkchecker' ) )
		) );

		children.push( el( components.PanelBody, { key: 'in', title: sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Could link here (%d)', 'doruva-linkchecker' ), inbound.length ), initialOpen: post.in === 0 },
			inbound.length ? inbound.map( function ( item, i ) {
				var key = 'i' + i;
				return el( 'div', { className: 'doruva-lc-ed-sugg', key: key },
					el( 'strong', null, item.source.title ),
					el( Sentence, { text: item.match.sentence } ),
					done[ key ] ? el( components.Button, { variant: 'link', onClick: function () {
						undoRemote( key );
					} }, __( 'Undo', 'doruva-linkchecker' ) ) : el( components.Button, { variant: 'secondary', size: 'compact', onClick: function () {
						insertRemote( item, key );
					} }, __( 'Insert link in that post', 'doruva-linkchecker' ) )
				);
			} ) : el( 'p', { className: 'doruva-lc-ed-muted' }, __( 'No other content mentions this topic without linking to it.', 'doruva-linkchecker' ) )
		) );

		if ( post.outbound && post.outbound.length ) {
			var broken = post.outbound.filter( function ( o ) {
				return [ 'broken', 'dns', 'ssl', 'timeout' ].indexOf( o.status ) !== -1;
			} );
			if ( broken.length ) {
				children.push( el( components.PanelBody, { key: 'br', title: sprintf( /* translators: %d: number of broken links */ _n( '%d broken link', '%d broken links', broken.length, 'doruva-linkchecker' ), broken.length ), initialOpen: true },
					broken.map( function ( o, i ) {
						return el( 'div', { className: 'doruva-lc-ed-sugg', key: 'b' + i }, el( 'code', null, o.url ), o.anchor ? el( 'p', { className: 'doruva-lc-ed-muted' }, '“' + o.anchor + '”' ) : null );
					} )
				) );
			}
		}
		return el( 'div', { className: 'doruva-lc-ed' }, children );
	}

	wp.plugins.registerPlugin( 'doruva-linkchecker', {
		icon: icon,
		render: function () {
			return el( wp.element.Fragment, null,
				PluginSidebarMoreMenuItem ? el( PluginSidebarMoreMenuItem, { target: 'doruva-linkchecker-sidebar', icon: icon }, __( 'Linkchecker', 'doruva-linkchecker' ) ) : null,
				el( PluginSidebar, { name: 'doruva-linkchecker-sidebar', title: __( 'Linkchecker', 'doruva-linkchecker' ), icon: icon }, el( Sidebar ) )
			);
		}
	} );
}( window.wp ) );
