/**
 * Doruva Linkchecker - Reports screen.
 */
( function ( wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var h = UI.h;

	var tab = UI.getParam( 'tab', 'anchors' );
	var body;

	function exportBtn( type ) {
		return h( 'a', { class: 'dlc-btn dlc-btn-sm', href: UI.cfg.exportUrl + '&type=' + type }, UI.icon( 'download' ), __( 'Export CSV', 'doruva-linkchecker' ) );
	}

	function card( title, sub, content, actions ) {
		return h( 'section', { class: 'dlc-card' + ( content && content.classList && content.classList.contains( 'dlc-table-wrap' ) ? ' dlc-card-flush' : '' ) },
			h( 'div', { class: 'dlc-card-head' }, h( 'div', null, h( 'h2', { class: 'dlc-card-title' }, title ), sub ? h( 'p', { class: 'dlc-card-sub' }, sub ) : null ), actions || null ),
			content
		);
	}

	function anchors() {
		UI.api( 'reports/anchors' ).then( function ( r ) {
			UI.clear( body );
			if ( ! r.anchors.length ) {
				body.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty( __( 'No internal links yet', 'doruva-linkchecker' ), __( 'Anchor texts appear here once your content links to each other.', 'doruva-linkchecker' ) ) ) );
				return;
			}
			var max = r.anchors[ 0 ].count;
			var top = UI.table( {
				rows: r.anchors.slice( 0, 50 ),
				idKey: 'anchor',
				cols: [
					{ key: 'anchor', label: __( 'Anchor text', 'doruva-linkchecker' ), render: function ( a ) {
						return [
							h( 'strong', null, a.anchor ),
							a.generic ? h( 'span', { class: 'dlc-badge dlc-badge-deadend', style: { marginLeft: '8px' } }, __( 'Generic', 'doruva-linkchecker' ) ) : null,
							h( 'div', { class: 'dlc-barlist', style: { marginTop: '6px' } }, h( 'div', { class: 'dlc-bar' }, h( 'span', { style: { width: ( 100 * a.count / max ) + '%' } } ) ) )
						];
					} },
					{ key: 'count', label: __( 'Links', 'doruva-linkchecker' ), num: true, render: function ( a ) {
						return UI.num( a.count );
					} },
					{ key: 'targets', label: __( 'Targets', 'doruva-linkchecker' ), num: true, render: function ( a ) {
						return UI.num( a.targets );
					} }
				]
			} );
			var overList = h( 'ul', { class: 'dlc-plist' } );
			r.over.forEach( function ( o ) {
				overList.appendChild( h( 'li', null,
					h( 'span', { class: 'dlc-dot dlc-dot-deadend' } ),
					h( 'div', { style: { flex: 1 } },
						h( 'a', { href: o.edit, class: 'dlc-cell-title' }, o.title ),
						h( 'small', null, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( '%1$s%% of %2$s inbound links use “%3$s”', 'doruva-linkchecker' ), o.share, UI.num( o.total ), o.anchor ) )
					)
				) );
			} );
			var ambList = h( 'ul', { class: 'dlc-plist' } );
			r.ambiguous.forEach( function ( a ) {
				ambList.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot dlc-dot-weak' } ), h( 'div', null, h( 'strong', null, a.anchor ), h( 'small', null, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'points to %s different pages', 'doruva-linkchecker' ), UI.num( a.targets ) ) ) ) ) );
			} );
			var genericCount = r.generic.reduce( function ( s, a ) {
				return s + a.count;
			}, 0 );
			UI.append( body, h( 'div', { class: 'dlc-grid dlc-grid-main' },
				card( __( 'Anchor text distribution', 'doruva-linkchecker' ), __( 'The words people click on. Descriptive, varied anchors help readers and search engines understand the target.', 'doruva-linkchecker' ), top, exportBtn( 'anchors' ) ),
				h( 'div', { class: 'dlc-stack' },
					card( __( 'Over-optimised anchors', 'doruva-linkchecker' ), __( 'Pages whose inbound links almost all use the same exact text. Vary the wording.', 'doruva-linkchecker' ), r.over.length ? overList : h( 'p', { class: 'dlc-muted' }, __( 'No over-optimised anchors found.', 'doruva-linkchecker' ) ) ),
					card( __( 'Generic anchors', 'doruva-linkchecker' ), sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s link uses text like “click here” or “read more”.', '%s links use text like “click here” or “read more”.', genericCount, 'doruva-linkchecker' ), UI.num( genericCount ) ), r.generic.length ? h( 'div', { class: 'dlc-row' }, r.generic.map( function ( g ) {
						return h( 'span', { class: 'dlc-badge dlc-badge-deadend' }, g.anchor + ' · ' + g.count );
					} ) ) : h( 'p', { class: 'dlc-muted' }, __( 'None — great.', 'doruva-linkchecker' ) ) ),
					card( __( 'Ambiguous anchors', 'doruva-linkchecker' ), __( 'The same text links to several different pages, which blurs what each page is about.', 'doruva-linkchecker' ), r.ambiguous.length ? ambList : h( 'p', { class: 'dlc-muted' }, __( 'None found.', 'doruva-linkchecker' ) ) )
				)
			) );
		} ).catch( fail );
	}

	function domains() {
		UI.api( 'reports/domains' ).then( function ( rows ) {
			UI.clear( body );
			if ( ! rows.length ) {
				body.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty( __( 'No external links', 'doruva-linkchecker' ), __( 'Your content does not link to other websites yet.', 'doruva-linkchecker' ) ) ) );
				return;
			}
			var max = rows[ 0 ].links;
			body.appendChild( card( __( 'Most linked external domains', 'doruva-linkchecker' ), __( 'Where your content sends visitors. Check that important outbound links are healthy and that paid links carry nofollow or sponsored.', 'doruva-linkchecker' ), UI.table( {
				rows: rows,
				idKey: 'host',
				cols: [
					{ key: 'host', label: __( 'Domain', 'doruva-linkchecker' ), render: function ( d ) {
						return [ h( 'strong', null, d.host ), h( 'div', { class: 'dlc-barlist', style: { marginTop: '6px' } }, h( 'div', { class: 'dlc-bar' }, h( 'span', { style: { width: ( 100 * d.links / max ) + '%', background: '#10a06c' } } ) ) ) ];
					} },
					{ key: 'links', label: __( 'Links', 'doruva-linkchecker' ), num: true, render: function ( d ) {
						return UI.num( d.links );
					} },
					{ key: 'urls', label: __( 'Unique URLs', 'doruva-linkchecker' ), num: true, render: function ( d ) {
						return UI.num( d.urls );
					} },
					{ key: 'sources', label: __( 'Linking pages', 'doruva-linkchecker' ), num: true, render: function ( d ) {
						return UI.num( d.sources );
					} },
					{ key: 'nofollow', label: __( 'Nofollow', 'doruva-linkchecker' ), num: true, render: function ( d ) {
						return UI.numCell( d.nofollow );
					} },
					{ key: 'broken', label: __( 'Broken', 'doruva-linkchecker' ), num: true, render: function ( d ) {
						return d.broken ? h( 'a', { class: 'dlc-num-bad', href: UI.pageUrl( 'broken', { search: d.host } ) }, UI.num( d.broken ) ) : UI.numCell( 0 );
					} }
				]
			} ), exportBtn( 'domains' ) ) );
		} ).catch( fail );
	}

	function redirects() {
		UI.api( 'reports/redirects' ).then( function ( rows ) {
			UI.clear( body );
			if ( ! rows.length ) {
				body.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty( __( 'No links to redirects', 'doruva-linkchecker' ), __( 'Every link points straight to its final address.', 'doruva-linkchecker' ), null, 'party' ) ) );
				return;
			}
			var allBtn = UI.button( sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Update all %s', 'doruva-linkchecker' ), UI.num( rows.length ) ), { small: true, variant: 'accent', icon: 'check', onClick: function () {
				UI.confirm( __( 'Update all redirected links?', 'doruva-linkchecker' ), __( 'Every listed link is changed to its final URL. Revisions are saved and you can undo right after.', 'doruva-linkchecker' ), __( 'Update links', 'doruva-linkchecker' ) ).then( function ( ok ) {
					if ( ! ok ) {
						return;
					}
					UI.busy( allBtn, true );
					UI.api( 'links/action', { method: 'POST', data: { ids: rows.map( function ( r ) {
						return r.id;
					} ), action: 'use_final' } } ).then( function ( res ) {
						UI.undoToast( sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'Updated %s link.', 'Updated %s links.', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) ), res.undo, redirects );
						redirects();
					} ).catch( function ( e ) {
						UI.busy( allBtn, false );
						UI.toast( UI.errMsg( e ), 'error' );
					} );
				} );
			} } );
			body.appendChild( card( __( 'Links pointing to redirects', 'doruva-linkchecker' ), __( 'Each redirect adds a round trip. Point these links straight to the final URL.', 'doruva-linkchecker' ), UI.table( {
				rows: rows,
				cols: [
					{ key: 'url', label: __( 'Linked URL', 'doruva-linkchecker' ), render: function ( r ) {
						return [ h( 'div', { class: 'dlc-url' }, r.url ), h( 'div', { class: 'dlc-muted', style: { marginTop: '3px' } }, '→ ', h( 'span', { class: 'dlc-url' }, r.final || '—' ) ) ];
					} },
					{ key: 'code', label: __( 'Code', 'doruva-linkchecker' ), render: function ( r ) {
						return h( 'span', { class: 'dlc-badge dlc-badge-redirect' }, String( r.code || 301 ) );
					} },
					{ key: 'count', label: __( 'Found in', 'doruva-linkchecker' ), num: true, render: function ( r ) {
						return UI.num( r.count );
					} },
					{ key: 'act', label: '', render: function ( r ) {
						var b = UI.button( __( 'Update', 'doruva-linkchecker' ), { small: true, onClick: function () {
							UI.busy( b, true );
							UI.api( 'links/action', { method: 'POST', data: { ids: [ r.id ], action: 'use_final' } } ).then( function ( res ) {
								UI.undoToast( sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'Updated %s link.', 'Updated %s links.', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) ), res.undo, redirects );
								redirects();
							} ).catch( function ( e ) {
								UI.busy( b, false );
								UI.toast( UI.errMsg( e ), 'error' );
							} );
						} } );
						return b;
					} }
				]
			} ), h( 'div', { class: 'dlc-row' }, exportBtn( 'redirects' ), allBtn ) ) );
		} ).catch( fail );
	}

	function fail( e ) {
		UI.clear( body ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
	}

	function render( root ) {
		UI.headerActions();
		UI.clear( root );
		var seg = h( 'div' );
		body = h( 'div' );
		function draw() {
			UI.clear( seg ).appendChild( UI.segment( [
				{ value: 'anchors', label: __( 'Anchor texts', 'doruva-linkchecker' ) },
				{ value: 'domains', label: __( 'External domains', 'doruva-linkchecker' ) },
				{ value: 'redirects', label: __( 'Redirected links', 'doruva-linkchecker' ) }
			], tab, function ( v ) {
				tab = v;
				UI.setParams( { tab: v === 'anchors' ? '' : v } );
				draw();
			}, __( 'Report', 'doruva-linkchecker' ) ) );
			UI.clear( body ).appendChild( UI.loading() );
			( { anchors: anchors, domains: domains, redirects: redirects }[ tab ] || anchors )();
		}
		UI.append( root, [ h( 'div', { class: 'dlc-toolbar' }, seg ), body ] );
		draw();
	}

	UI.boot( render );
}( window.wp, window.doruvaLCUI ) );
