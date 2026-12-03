/**
 * Doruva Linkchecker - Overview screen.
 */
( function ( wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var h = UI.h;

	function verdict( score ) {
		if ( score === null ) {
			return __( 'Not enough data yet', 'doruva-linkchecker' );
		}
		if ( score >= 85 ) {
			return __( 'Excellent internal linking', 'doruva-linkchecker' );
		}
		if ( score >= 70 ) {
			return __( 'Good, with room to improve', 'doruva-linkchecker' );
		}
		if ( score >= 50 ) {
			return __( 'Needs attention', 'doruva-linkchecker' );
		}
		return __( 'Poorly connected site', 'doruva-linkchecker' );
	}

	function stat( label, value, note, href, dot ) {
		var inner = [
			h( 'span', { class: 'dlc-stat-label' }, dot ? h( 'span', { class: 'dlc-dot dlc-dot-' + dot } ) : null, label ),
			h( 'span', { class: 'dlc-stat-value' }, value ),
			note ? h( 'span', { class: 'dlc-stat-note' }, note ) : null
		];
		return href ? h( 'a', { class: 'dlc-stat', href: href }, inner ) : h( 'div', { class: 'dlc-stat' }, inner );
	}

	function scoreCard( s ) {
		var parts = s.score_parts || {};
		var labels = {
			orphans: __( 'Orphan content', 'doruva-linkchecker' ),
			deadends: __( 'Dead ends', 'doruva-linkchecker' ),
			weak: __( 'Weakly linked content', 'doruva-linkchecker' ),
			broken: __( 'Broken links', 'doruva-linkchecker' ),
			density: __( 'Low link density', 'doruva-linkchecker' )
		};
		var list = h( 'ul', { class: 'dlc-penalties', id: 'dlc-penalties', hidden: true } );
		Object.keys( labels ).forEach( function ( k ) {
			list.appendChild( h( 'li', null, h( 'span', null, labels[ k ] ), h( 'strong', null, '−' + UI.num( parts[ k ] || 0 ) ) ) );
		} );
		var toggle = h( 'button', { type: 'button', class: 'dlc-linkbtn', 'aria-expanded': 'false', 'aria-controls': 'dlc-penalties' }, __( 'How is this calculated?', 'doruva-linkchecker' ) );
		toggle.addEventListener( 'click', function () {
			var open = list.hidden;
			list.hidden = ! open;
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );
		return h( 'section', { class: 'dlc-card' },
			h( 'div', { class: 'dlc-score' },
				UI.ring( s.score, 104 ),
				h( 'div', null,
					h( 'div', { class: 'dlc-score-label' }, __( 'Link health score', 'doruva-linkchecker' ) ),
					h( 'div', { class: 'dlc-score-verdict' }, verdict( s.score ) ),
					h( 'p', { class: 'dlc-muted', style: { margin: '0 0 6px' } }, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Based on %1$s content items and %2$s internal connections.', 'doruva-linkchecker' ), UI.num( s.total ), UI.num( s.internal_edges ) ) ),
					toggle
				)
			),
			list
		);
	}

	function distribution( s ) {
		var c = s.counts;
		var total = Math.max( 1, s.total );
		var order = [ 'orphan', 'deadend', 'weak', 'healthy' ];
		var colors = { orphan: 'var(--dlc-orphan)', deadend: 'var(--dlc-deadend)', weak: 'var(--dlc-weak)', healthy: 'var(--dlc-healthy)' };
		var bar = h( 'div', { class: 'dlc-stackbar', role: 'img', 'aria-label': __( 'Content by linking status', 'doruva-linkchecker' ) } );
		var legend = h( 'ul', { class: 'dlc-legend' } );
		order.forEach( function ( k ) {
			bar.appendChild( h( 'span', { style: { width: ( 100 * c[ k ] / total ) + '%', background: colors[ k ] }, title: UI.STATUS[ k ] + ': ' + c[ k ] } ) );
			legend.appendChild( h( 'li', null,
				h( 'span', { class: 'dlc-dot dlc-dot-' + k } ),
				h( 'a', { href: UI.pageUrl( 'content', { status: k } ), style: { color: 'inherit', textDecoration: 'none' } }, UI.STATUS[ k ] ),
				h( 'strong', null, UI.num( c[ k ] ) ),
				h( 'span', { class: 'dlc-faint' }, Math.round( 100 * c[ k ] / total ) + '%' )
			) );
		} );
		return h( 'section', { class: 'dlc-card' },
			h( 'div', { class: 'dlc-card-head' },
				h( 'div', null, h( 'h2', { class: 'dlc-card-title' }, __( 'Content by linking status', 'doruva-linkchecker' ) ), h( 'p', { class: 'dlc-card-sub' }, __( 'Every page should be reachable from other pages and lead somewhere.', 'doruva-linkchecker' ) ) ),
				UI.linkButton( __( 'Open link map', 'doruva-linkchecker' ), UI.cfg.urls.map, { icon: 'map', small: true } )
			),
			bar,
			legend
		);
	}

	function linkTypes( s ) {
		var types = s.link_types || {};
		var rows = [
			[ 'internal', __( 'Internal', 'doruva-linkchecker' ), '#0e7a57' ],
			[ 'external', __( 'External', 'doruva-linkchecker' ), '#10a06c' ],
			[ 'media', __( 'Files & media', 'doruva-linkchecker' ), '#f59e0b' ],
			[ 'anchor', __( 'Same-page anchors', 'doruva-linkchecker' ), '#94a3b8' ]
		];
		var max = 1;
		rows.forEach( function ( r ) {
			max = Math.max( max, types[ r[ 0 ] ] || 0 );
		} );
		var list = h( 'ul', { class: 'dlc-barlist', 'aria-label': __( 'Links by type', 'doruva-linkchecker' ) } );
		rows.forEach( function ( r ) {
			var val = types[ r[ 0 ] ] || 0;
			list.appendChild( h( 'li', null,
				h( 'span', { style: { fontWeight: 550 } }, r[ 1 ] ),
				h( 'strong', { style: { fontVariantNumeric: 'tabular-nums' } }, UI.num( val ) ),
				h( 'div', { class: 'dlc-bar', style: { background: '#eef2f6', height: '8px' } }, h( 'span', { style: { width: ( 100 * val / max ) + '%', background: r[ 2 ] } } ) )
			) );
		} );
		return h( 'section', { class: 'dlc-card' },
			h( 'div', { class: 'dlc-card-head' }, h( 'div', null, h( 'h2', { class: 'dlc-card-title' }, __( 'Links by type', 'doruva-linkchecker' ) ), h( 'p', { class: 'dlc-card-sub' }, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( '%s links found in content, menus and widgets.', 'doruva-linkchecker' ), UI.num( s.links ) ) ) ) ),
			list
		);
	}

	function topList( s ) {
		var max = 1;
		s.top.forEach( function ( n ) {
			max = Math.max( max, n.in );
		} );
		var list = h( 'ol', { class: 'dlc-barlist' } );
		s.top.forEach( function ( n ) {
			list.appendChild( h( 'li', null,
				h( 'a', { href: UI.pageUrl( 'map', { focus: n.id } ), title: n.title }, n.title ),
				h( 'span', { class: 'dlc-muted dlc-nowrap' }, sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s inbound', '%s inbound', n.in, 'doruva-linkchecker' ), UI.num( n.in ) ) ),
				h( 'div', { class: 'dlc-bar' }, h( 'span', { style: { width: ( 100 * n.in / max ) + '%' } } ) )
			) );
		} );
		return h( 'section', { class: 'dlc-card' },
			h( 'div', { class: 'dlc-card-head' }, h( 'h2', { class: 'dlc-card-title' }, __( 'Most linked content', 'doruva-linkchecker' ) ) ),
			s.top.length ? list : h( 'p', { class: 'dlc-muted' }, __( 'No internal links between your content yet.', 'doruva-linkchecker' ) )
		);
	}

	function orphanList( s ) {
		var list = h( 'ul', { class: 'dlc-plist' } );
		s.orphans.forEach( function ( n ) {
			list.appendChild( h( 'li', null,
				h( 'span', { class: 'dlc-dot dlc-dot-orphan' } ),
				h( 'div', { style: { flex: '1', minWidth: 0 } },
					h( 'a', { href: UI.pageUrl( 'suggestions', { post: n.id } ), class: 'dlc-cell-title' }, n.title ),
					h( 'small', { class: 'dlc-muted' }, UI.typeLabel( n.type ) + ' · ' + sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s word', '%s words', n.words, 'doruva-linkchecker' ), UI.num( n.words ) ) )
				),
				UI.linkButton( __( 'Fix', 'doruva-linkchecker' ), UI.pageUrl( 'suggestions', { post: n.id } ), { small: true, icon: 'bulb' } )
			) );
		} );
		return h( 'section', { class: 'dlc-card' },
			h( 'div', { class: 'dlc-card-head' },
				h( 'div', null, h( 'h2', { class: 'dlc-card-title' }, __( 'Orphans to pull in', 'doruva-linkchecker' ) ), h( 'p', { class: 'dlc-card-sub' }, __( 'Nothing links to these pages, so visitors and search engines rarely find them.', 'doruva-linkchecker' ) ) ),
				s.counts.orphan > s.orphans.length ? UI.linkButton( __( 'View all', 'doruva-linkchecker' ), UI.pageUrl( 'content', { status: 'orphan' } ), { small: true, variant: 'ghost' } ) : null
			),
			s.orphans.length ? list : UI.empty( __( 'No orphans', 'doruva-linkchecker' ), __( 'Every piece of content has at least one internal link pointing to it.', 'doruva-linkchecker' ), null, 'party' )
		);
	}

	function render( root ) {
		UI.headerActions();
		UI.clear( root ).appendChild( UI.loading() );
		UI.api( 'stats' ).then( function ( s ) {
			UI.clear( root );
			if ( ! s.total ) {
				var startBtn = UI.button( __( 'Scan my content', 'doruva-linkchecker' ), { variant: 'primary', icon: 'refresh', onClick: function () {
					UI.busy( startBtn, true );
					UI.scan.start();
				} } );
				root.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty(
					UI.scan.state.status === 'running' ? __( 'Building your link index…', 'doruva-linkchecker' ) : __( 'Let’s map your internal links', 'doruva-linkchecker' ),
					__( 'Linkchecker reads every published post and page, finds all links and builds a map of how your content is connected. This runs in small batches and you can leave the page at any time.', 'doruva-linkchecker' ),
					UI.scan.state.status === 'running' ? null : startBtn
				) ) );
				return;
			}
			var c = s.counts;
			var stats = h( 'div', { class: 'dlc-stats' },
				stat( __( 'Content analysed', 'doruva-linkchecker' ), UI.num( s.total ), sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Avg. %1$s in · %2$s out', 'doruva-linkchecker' ), UI.num( s.avg_in ), UI.num( s.avg_out ) ), UI.cfg.urls.content ),
				stat( __( 'Orphans', 'doruva-linkchecker' ), UI.num( c.orphan ), __( '0 inbound links', 'doruva-linkchecker' ), UI.pageUrl( 'content', { status: 'orphan' } ), 'orphan' ),
				stat( __( 'Dead ends', 'doruva-linkchecker' ), UI.num( c.deadend ), __( '0 outbound links', 'doruva-linkchecker' ), UI.pageUrl( 'content', { status: 'deadend' } ), 'deadend' ),
				stat( __( 'Weakly linked', 'doruva-linkchecker' ), UI.num( c.weak ), sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s inbound link', 'up to %s inbound links', UI.cfg.weakMax, 'doruva-linkchecker' ), UI.cfg.weakMax ), UI.pageUrl( 'content', { status: 'weak' } ), 'weak' ),
				stat( __( 'Broken links', 'doruva-linkchecker' ), UI.num( s.broken ), sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s unique URL', '%s unique URLs', s.broken_urls, 'doruva-linkchecker' ), UI.num( s.broken_urls ) ), UI.cfg.urls.broken, 'broken' ),
				stat( __( 'Redirected links', 'doruva-linkchecker' ), UI.num( s.redirects ), __( 'Update to final URL', 'doruva-linkchecker' ), UI.pageUrl( 'reports', { tab: 'redirects' } ), 'info' )
			);
			var notices = [];
			if ( ! s.external_on ) {
				notices.push( UI.notice( __( 'External links are indexed but not checked. Enable external checking in Settings if you want Linkchecker to request linked websites and report broken ones.', 'doruva-linkchecker' ), null, h( 'a', { href: UI.cfg.settingsUrl, class: 'dlc-linkbtn' }, __( 'Open settings', 'doruva-linkchecker' ) ) ) );
			}
			if ( s.unchecked > 0 && s.external_on ) {
				notices.push( UI.notice( sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s URL is waiting to be checked in the background.', '%s URLs are waiting to be checked in the background.', s.unchecked, 'doruva-linkchecker' ), UI.num( s.unchecked ) ), 'warn' ) );
			}
			UI.append( root, [
				notices,
				h( 'div', { class: 'dlc-grid dlc-grid-main' },
					h( 'div', { class: 'dlc-stack' }, scoreCard( s ), distribution( s ) ),
					h( 'div', { class: 'dlc-stack' }, linkTypes( s ) )
				),
				h( 'div', { style: { height: '16px' } } ),
				stats,
				h( 'div', { style: { height: '16px' } } ),
				h( 'div', { class: 'dlc-grid dlc-grid-2' }, orphanList( s ), topList( s ) )
			] );
		} ).catch( function ( e ) {
			UI.clear( root ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
		} );
	}

	UI.scan.onDone( function () {
		render( document.getElementById( 'dlc-root' ) );
	} );
	UI.boot( render );
}( window.wp, window.doruvaLCUI ) );
