/**
 * Doruva Linkchecker - Content (internal linking) table.
 */
( function ( wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var h = UI.h;

	var state = {
		search: UI.getParam( 'search', '' ),
		type: UI.getParam( 'type', '' ),
		status: UI.getParam( 'status', '' ),
		term: UI.getParam( 'term', '' ),
		orderby: UI.getParam( 'orderby', 'in' ),
		order: UI.getParam( 'order', 'asc' ),
		page: parseInt( UI.getParam( 'paged', '1' ), 10 ) || 1
	};
	var counts = null;
	var root;
	var tableBox;
	var segBox;

	function persist() {
		UI.setParams( {
			search: state.search,
			type: state.type,
			status: state.status,
			term: state.term,
			orderby: state.orderby === 'in' ? '' : state.orderby,
			order: state.order === 'asc' ? '' : state.order,
			paged: state.page > 1 ? state.page : ''
		} );
	}

	function renderSegment() {
		UI.clear( segBox );
		var c = counts || { orphan: undefined, deadend: undefined, weak: undefined, healthy: undefined };
		segBox.appendChild( UI.segment( [
			{ value: '', label: __( 'All', 'doruva-linkchecker' ) },
			{ value: 'orphan', label: UI.STATUS.orphan, dot: 'orphan', count: c.orphan },
			{ value: 'deadend', label: UI.STATUS.deadend, dot: 'deadend', count: c.deadend },
			{ value: 'weak', label: UI.STATUS.weak, dot: 'weak', count: c.weak },
			{ value: 'healthy', label: UI.STATUS.healthy, dot: 'healthy', count: c.healthy }
		], state.status, function ( v ) {
			state.status = v;
			state.page = 1;
			renderSegment();
			load();
		}, __( 'Filter by status', 'doruva-linkchecker' ) ) );
	}

	function titleCell( row ) {
		return [
			h( 'a', { class: 'dlc-cell-title', href: row.edit || row.view }, row.title ),
			h( 'div', { class: 'dlc-cell-meta' },
				h( 'span', { class: 'dlc-badge dlc-badge-type' }, UI.typeLabel( row.type ) ),
				row.terms && row.terms.length ? h( 'span', null, row.terms.join( ', ' ) ) : null
			),
			h( 'div', { class: 'dlc-row-actions' },
				h( 'a', { href: UI.pageUrl( 'suggestions', { post: row.id } ) }, __( 'Suggestions', 'doruva-linkchecker' ) ),
				h( 'a', { href: UI.pageUrl( 'map', { focus: row.id } ) }, __( 'Show on map', 'doruva-linkchecker' ) ),
				row.edit ? h( 'a', { href: row.edit }, __( 'Edit', 'doruva-linkchecker' ) ) : null,
				h( 'a', { href: row.view, target: '_blank', rel: 'noopener' }, __( 'View', 'doruva-linkchecker' ) )
			)
		];
	}

	function load() {
		persist();
		UI.clear( tableBox ).appendChild( UI.loading() );
		UI.api( 'content', {
			query: {
				search: state.search,
				type: state.type,
				status: state.status,
				term: state.term,
				orderby: state.orderby,
				order: state.order,
				page: state.page,
				per_page: 25
			}
		} ).then( function ( res ) {
			UI.clear( tableBox );
			if ( ! res.items.length ) {
				tableBox.appendChild( UI.empty(
					state.status === 'orphan' ? __( 'No orphans found', 'doruva-linkchecker' ) : __( 'Nothing matches these filters', 'doruva-linkchecker' ),
					state.search || state.type || state.term ? __( 'Try a different search or clear the filters.', 'doruva-linkchecker' ) : __( 'Great — there is nothing to fix in this group.', 'doruva-linkchecker' ),
					null,
					state.status === 'orphan' ? 'party' : 'empty'
				) );
				return;
			}
			tableBox.appendChild( UI.table( {
				rows: res.items,
				sort: { key: state.orderby, dir: state.order },
				onSort: function ( s ) {
					state.orderby = s.key;
					state.order = s.dir;
					state.page = 1;
					load();
				},
				cols: [
					{ key: 'title', label: __( 'Content', 'doruva-linkchecker' ), sortable: true, render: titleCell },
					{ key: 'status', label: __( 'Status', 'doruva-linkchecker' ), sortable: true, render: function ( r ) {
						return UI.badge( r.status );
					} },
					{ key: 'in', label: __( 'Inbound', 'doruva-linkchecker' ), num: true, sortable: true, render: function ( r ) {
						return UI.numCell( r.in, r.in === 0 );
					} },
					{ key: 'out', label: __( 'Outbound', 'doruva-linkchecker' ), num: true, sortable: true, render: function ( r ) {
						return UI.numCell( r.out, r.out === 0 );
					} },
					{ key: 'ext', label: __( 'External', 'doruva-linkchecker' ), num: true, sortable: true, className: 'dlc-table-hide-sm', render: function ( r ) {
						return UI.numCell( r.ext );
					} },
					{ key: 'broken', label: __( 'Broken', 'doruva-linkchecker' ), num: true, sortable: true, render: function ( r ) {
						return r.broken ? h( 'a', { href: UI.pageUrl( 'broken', { source: r.id } ), class: 'dlc-num-bad' }, UI.num( r.broken ) ) : UI.numCell( 0 );
					} },
					{ key: 'words', label: __( 'Words', 'doruva-linkchecker' ), num: true, sortable: true, className: 'dlc-table-hide-sm', render: function ( r ) {
						return UI.numCell( r.words );
					} },
					{ key: 'modified', label: __( 'Modified', 'doruva-linkchecker' ), sortable: true, className: 'dlc-table-hide-sm dlc-nowrap', render: function ( r ) {
						return h( 'span', { class: 'dlc-muted' }, UI.date( r.modified ) );
					} }
				]
			} ) );
			tableBox.appendChild( UI.pager( res.page, res.pages, res.total, function ( p ) {
				state.page = p;
				load();
				root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} ) );
		} ).catch( function ( e ) {
			UI.clear( tableBox ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
		} );
	}

	function render( r ) {
		root = r;
		UI.headerActions( [
			h( 'a', { class: 'dlc-btn', href: UI.cfg.exportUrl + '&type=content' }, UI.icon( 'download' ), __( 'Export CSV', 'doruva-linkchecker' ) )
		] );
		UI.clear( root );
		segBox = h( 'div' );
		renderSegment();
		var typeOpts = [ { value: '', label: __( 'All content types', 'doruva-linkchecker' ) } ];
		Object.keys( UI.cfg.types || {} ).forEach( function ( k ) {
			typeOpts.push( { value: k, label: UI.cfg.types[ k ] } );
		} );
		var catOpts = [ { value: '', label: __( 'All categories', 'doruva-linkchecker' ) } ];
		( UI.cfg.categories || [] ).forEach( function ( c ) {
			catOpts.push( { value: String( c.id ), label: c.name } );
		} );
		var toolbar = h( 'div', { class: 'dlc-toolbar' },
			segBox,
			h( 'span', { class: 'dlc-spacer' } ),
			UI.searchBox( state.search, __( 'Search titles…', 'doruva-linkchecker' ), function ( v ) {
				state.search = v;
				state.page = 1;
				load();
			} ),
			UI.select( typeOpts, state.type, function ( v ) {
				state.type = v;
				state.page = 1;
				load();
			}, __( 'Content type', 'doruva-linkchecker' ) ),
			catOpts.length > 1 ? UI.select( catOpts, state.term, function ( v ) {
				state.term = v;
				state.page = 1;
				load();
			}, __( 'Category', 'doruva-linkchecker' ) ) : null
		);
		tableBox = h( 'div' );
		UI.append( root, [ toolbar, h( 'section', { class: 'dlc-card dlc-card-flush' }, tableBox ) ] );
		UI.api( 'stats' ).then( function ( s ) {
			counts = s.counts;
			renderSegment();
		} );
		load();
	}

	UI.scan.onDone( function () {
		render( document.getElementById( 'dlc-root' ) );
	} );
	UI.boot( render );
}( window.wp, window.doruvaLCUI ) );
