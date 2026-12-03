/**
 * Doruva Linkchecker - Broken links screen.
 */
( function ( wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var h = UI.h;

	var state = {
		view: UI.getParam( 'view', 'problems' ),
		scope: UI.getParam( 'scope', '' ),
		search: UI.getParam( 'search', '' ),
		source: UI.getParam( 'source', '' ),
		orderby: UI.getParam( 'orderby', 'count' ),
		order: UI.getParam( 'order', 'desc' ),
		page: 1
	};
	var selected = {};
	var root;
	var viewBox;
	var bulkBox;
	var listBox;
	var lastCounts = null;

	function persist() {
		UI.setParams( {
			view: state.view === 'problems' ? '' : state.view,
			scope: state.scope,
			search: state.search,
			source: state.source
		} );
	}

	function act( ids, action, extra, btn ) {
		UI.busy( btn, true );
		var data = { ids: ids, action: action };
		if ( extra ) {
			data.new_url = extra;
		}
		return UI.api( 'links/action', { method: 'POST', data: data } ).then( function ( res ) {
			UI.busy( btn, false );
			if ( res.errors && res.errors.length ) {
				UI.toast( res.errors[ 0 ], 'error' );
			}
			var msg;
			switch ( action ) {
				case 'recheck':
					msg = sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s link re-checked.', '%s links re-checked.', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) );
					break;
				case 'dismiss':
					msg = __( 'Marked as not broken.', 'doruva-linkchecker' );
					break;
				case 'undismiss':
					msg = __( 'Link restored to the list.', 'doruva-linkchecker' );
					break;
				case 'unlink':
					msg = sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'Removed %s link (text kept).', 'Removed %s links (text kept).', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) );
					break;
				case 'nofollow':
					msg = sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'Added nofollow to %s link.', 'Added nofollow to %s links.', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) );
					break;
				default:
					msg = sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'Updated %s link.', 'Updated %s links.', res.changed, 'doruva-linkchecker' ), UI.num( res.changed ) );
			}
			if ( res.skipped ) {
				msg += ' ' + sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s occurrence was skipped (button, menu item or no permission).', '%s occurrences were skipped (buttons, menu items or no permission).', res.skipped, 'doruva-linkchecker' ), UI.num( res.skipped ) );
			}
			if ( ! res.errors || ! res.errors.length || res.changed ) {
				UI.undoToast( msg, res.undo, load );
			}
			selected = {};
			load();
		} ).catch( function ( e ) {
			UI.busy( btn, false );
			UI.toast( UI.errMsg( e ), 'error' );
		} );
	}

	function editDialog( item ) {
		var input = h( 'input', { type: 'url', value: item.final || item.url, id: 'dlc-new-url' } );
		var results = h( 'ul', { class: 'dlc-picklist', hidden: true } );
		var search = h( 'input', { type: 'search', placeholder: __( 'Search your content…', 'doruva-linkchecker' ), 'aria-label': __( 'Search your content', 'doruva-linkchecker' ) } );
		var t;
		search.addEventListener( 'input', function () {
			clearTimeout( t );
			t = setTimeout( function () {
				var q = search.value.trim();
				if ( q.length < 2 ) {
					results.hidden = true;
					return;
				}
				UI.api( 'search', { query: { q: q } } ).then( function ( list ) {
					UI.clear( results );
					results.hidden = ! list.length;
					list.forEach( function ( p ) {
						results.appendChild( h( 'li', null, h( 'button', { type: 'button', onClick: function () {
							input.value = p.url;
							results.hidden = true;
							input.focus();
						} }, h( 'strong', null, p.title ), h( 'div', { class: 'dlc-muted dlc-mono' }, p.url ) ) ) );
					} );
				} );
			}, 250 );
		} );
		var body = h( 'div', null,
			h( 'p', { class: 'dlc-muted', style: { marginTop: 0 } }, sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'The new URL replaces this link in %s place. A revision is saved for every changed post.', 'The new URL replaces this link in %s places. A revision is saved for every changed post.', item.count, 'doruva-linkchecker' ), UI.num( item.count ) ) ),
			h( 'label', null, __( 'Current URL', 'doruva-linkchecker' ) ),
			h( 'p', { class: 'dlc-url', style: { margin: '0 0 14px' } }, item.url ),
			h( 'label', { for: 'dlc-new-url' }, __( 'New URL', 'doruva-linkchecker' ) ),
			input,
			h( 'div', { style: { marginTop: '12px' } }, search, results )
		);
		UI.modal( {
			title: __( 'Edit link URL everywhere', 'doruva-linkchecker' ),
			body: body,
			actions: [
				{ label: __( 'Cancel', 'doruva-linkchecker' ) },
				{ label: __( 'Replace URL', 'doruva-linkchecker' ), primary: true, onClick: function () {
					var v = input.value.trim();
					if ( ! v ) {
						input.focus();
						return false;
					}
					act( [ item.id ], 'replace', v );
				} }
			]
		} );
	}

	function unlinkDialog( ids, count ) {
		UI.confirm(
			__( 'Remove links?', 'doruva-linkchecker' ),
			sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( 'The link will be removed from %s place but its text stays in the content. You can undo this right after.', 'The links will be removed from %s places but their text stays in the content. You can undo this right after.', count, 'doruva-linkchecker' ), UI.num( count ) ),
			__( 'Unlink', 'doruva-linkchecker' )
		).then( function ( ok ) {
			if ( ok ) {
				act( ids, 'unlink' );
			}
		} );
	}

	function urlCell( item ) {
		var actions = h( 'div', { class: 'dlc-row-actions' } );
		function add( label, fn, danger ) {
			actions.appendChild( h( 'button', { type: 'button', class: danger ? 'is-danger' : null, onClick: fn }, label ) );
		}
		add( __( 'Edit URL', 'doruva-linkchecker' ), function () {
			editDialog( item );
		} );
		if ( item.status === 'redirect' && item.final ) {
			add( __( 'Update to final URL', 'doruva-linkchecker' ), function ( e ) {
				act( [ item.id ], 'use_final', null, e.target );
			} );
		}
		add( __( 'Unlink', 'doruva-linkchecker' ), function () {
			unlinkDialog( [ item.id ], item.count );
		}, true );
		add( __( 'Recheck', 'doruva-linkchecker' ), function ( e ) {
			act( [ item.id ], 'recheck', null, e.target );
		} );
		if ( item.dismissed ) {
			add( __( 'Restore', 'doruva-linkchecker' ), function ( e ) {
				act( [ item.id ], 'undismiss', null, e.target );
			} );
		} else if ( item.status !== 'ok' ) {
			add( __( 'Not broken', 'doruva-linkchecker' ), function ( e ) {
				act( [ item.id ], 'dismiss', null, e.target );
			} );
		}
		if ( ! item.internal && ! item.nofollow ) {
			add( __( 'Add nofollow', 'doruva-linkchecker' ), function ( e ) {
				act( [ item.id ], 'nofollow', null, e.target );
			} );
		}
		var detail = UI.errorText( item );
		return [
			h( 'div', { class: 'dlc-row', style: { marginBottom: '4px' } },
				UI.badge( item.dismissed ? 'ok' : item.status, item.dismissed ? __( 'Not broken', 'doruva-linkchecker' ) : null ),
				item.code ? h( 'span', { class: 'dlc-badge dlc-badge-plain' }, String( item.code ) ) : null,
				h( 'span', { class: 'dlc-badge dlc-badge-plain' }, item.internal ? __( 'Internal', 'doruva-linkchecker' ) : __( 'External', 'doruva-linkchecker' ) )
			),
			h( 'a', { class: 'dlc-url', href: item.url, target: '_blank', rel: 'noopener noreferrer' }, item.url ),
			detail ? h( 'div', { class: 'dlc-muted', style: { marginTop: '3px' } }, detail ) : null,
			item.status === 'redirect' && item.final ? h( 'div', { class: 'dlc-muted', style: { marginTop: '3px' } }, '→ ', h( 'span', { class: 'dlc-url' }, item.final ) ) : null,
			actions
		];
	}

	function sourcesCell( item ) {
		var list = h( 'ul', { class: 'dlc-sources' } );
		item.sources.slice( 0, 4 ).forEach( function ( s ) {
			list.appendChild( h( 'li', null,
				s.edit ? h( 'a', { href: s.edit }, s.title ) : h( 'strong', null, s.title ),
				s.anchor ? h( 'span', { class: 'dlc-anchor' }, ' · “' + s.anchor + '”' ) : null
			) );
		} );
		if ( item.count > 4 ) {
			list.appendChild( h( 'li', { class: 'dlc-muted' }, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( '+ %s more', 'doruva-linkchecker' ), UI.num( item.count - 4 ) ) ) );
		}
		return list;
	}

	function fixCell( item ) {
		if ( ! item.suggestion || item.status === 'redirect' ) {
			return item.status === 'redirect' ? h( 'span', { class: 'dlc-muted' }, __( 'Point the link to the final URL to save a redirect hop.', 'doruva-linkchecker' ) ) : h( 'span', { class: 'dlc-faint' }, '—' );
		}
		var btn = UI.button( __( 'Use this', 'doruva-linkchecker' ), { small: true, variant: 'accent', icon: 'check', onClick: function () {
			act( [ item.id ], 'use_suggestion', null, btn );
		} } );
		return h( 'div', { class: 'dlc-fix' },
			h( 'span', { class: 'dlc-muted' }, __( 'Did you mean', 'doruva-linkchecker' ) ),
			h( 'strong', null, item.suggestion.title ),
			h( 'span', { class: 'dlc-mono dlc-muted' }, item.suggestion.url ),
			h( 'div', null, btn )
		);
	}

	function renderViews() {
		UI.clear( viewBox );
		var c = lastCounts || {};
		viewBox.appendChild( UI.segment( [
			{ value: 'problems', label: __( 'Problems', 'doruva-linkchecker' ), count: c.problems },
			{ value: 'redirect', label: __( 'Redirects', 'doruva-linkchecker' ), count: c.redirect },
			{ value: 'unchecked', label: __( 'Not checked', 'doruva-linkchecker' ), count: c.unchecked },
			{ value: 'dismissed', label: __( 'Marked OK', 'doruva-linkchecker' ), count: c.dismissed },
			{ value: 'all', label: __( 'All links', 'doruva-linkchecker' ), count: c.all }
		], state.view, function ( v ) {
			state.view = v;
			state.page = 1;
			selected = {};
			renderViews();
			load();
		}, __( 'Link view', 'doruva-linkchecker' ) ) );
	}

	function renderBulk() {
		UI.clear( bulkBox );
		var ids = Object.keys( selected ).map( Number );
		if ( ! ids.length ) {
			bulkBox.hidden = true;
			return;
		}
		bulkBox.hidden = false;
		UI.append( bulkBox, [
			h( 'strong', null, sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s selected', '%s selected', ids.length, 'doruva-linkchecker' ), UI.num( ids.length ) ) ),
			h( 'span', { class: 'dlc-spacer' } ),
			UI.button( __( 'Recheck', 'doruva-linkchecker' ), { small: true, onClick: function ( e ) {
				act( ids, 'recheck', null, e.currentTarget );
			} } ),
			UI.button( __( 'Mark not broken', 'doruva-linkchecker' ), { small: true, onClick: function ( e ) {
				act( ids, 'dismiss', null, e.currentTarget );
			} } ),
			UI.button( __( 'Add nofollow', 'doruva-linkchecker' ), { small: true, onClick: function ( e ) {
				act( ids, 'nofollow', null, e.currentTarget );
			} } ),
			UI.button( __( 'Unlink', 'doruva-linkchecker' ), { small: true, onClick: function () {
				unlinkDialog( ids, ids.length );
			} } ),
			UI.button( __( 'Clear selection', 'doruva-linkchecker' ), { small: true, variant: 'ghost', onClick: function () {
				selected = {};
				load();
			} } )
		] );
	}

	function load() {
		persist();
		renderBulk();
		UI.clear( listBox ).appendChild( UI.loading() );
		UI.api( 'links', {
			query: {
				view: state.view,
				scope: state.scope,
				search: state.search,
				source: state.source,
				orderby: state.orderby,
				order: state.order,
				page: state.page,
				per_page: 25
			}
		} ).then( function ( res ) {
			lastCounts = res.counts;
			renderViews();
			UI.clear( listBox );
			if ( ! res.items.length ) {
				var title = state.view === 'problems' ? __( 'No broken links', 'doruva-linkchecker' ) : __( 'Nothing to show', 'doruva-linkchecker' );
				var text = state.view === 'problems' ? __( 'Every checked link works. Linkchecker keeps watching in the background.', 'doruva-linkchecker' ) : __( 'There are no links in this view.', 'doruva-linkchecker' );
				listBox.appendChild( UI.empty( title, text, null, state.view === 'problems' ? 'party' : 'empty' ) );
				return;
			}
			listBox.appendChild( UI.table( {
				rows: res.items,
				selectable: true,
				selected: selected,
				onSelect: function () {
					renderBulk();
				},
				sort: { key: state.orderby, dir: state.order },
				onSort: function ( s ) {
					state.orderby = s.key;
					state.order = s.dir;
					load();
				},
				cols: [
					{ key: 'url', label: __( 'Link', 'doruva-linkchecker' ), sortable: true, render: urlCell, className: 'dlc-col-url' },
					{ key: 'count', label: __( 'Found in', 'doruva-linkchecker' ), sortable: true, render: sourcesCell },
					{ key: 'fix', label: __( 'Suggested fix', 'doruva-linkchecker' ), render: fixCell, className: 'dlc-table-hide-sm' },
					{ key: 'checked', label: __( 'Checked', 'doruva-linkchecker' ), sortable: true, className: 'dlc-nowrap dlc-table-hide-sm', render: function ( r ) {
						return h( 'span', { class: 'dlc-muted', title: r.checked || '' }, r.checked ? UI.ago( r.checked ) : __( 'never', 'doruva-linkchecker' ) );
					} }
				]
			} ) );
			listBox.appendChild( UI.pager( res.page, res.pages, res.total, function ( p ) {
				state.page = p;
				load();
			} ) );
		} ).catch( function ( e ) {
			UI.clear( listBox ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
		} );
	}

	function render( r ) {
		root = r;
		var checkBtn = UI.button( __( 'Check now', 'doruva-linkchecker' ), { icon: 'refresh', variant: 'primary', onClick: function () {
			UI.busy( checkBtn, true );
			UI.api( 'check/run', { method: 'POST' } ).then( function ( res ) {
				UI.busy( checkBtn, false );
				UI.toast( sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Checked %1$s URLs, %2$s waiting.', 'doruva-linkchecker' ), UI.num( res.checked ), UI.num( res.remaining ) ), 'success' );
				load();
			} ).catch( function ( e ) {
				UI.busy( checkBtn, false );
				UI.toast( UI.errMsg( e ), 'error' );
			} );
		} } );
		UI.headerActions( [
			h( 'a', { class: 'dlc-btn', href: UI.cfg.exportUrl + '&type=broken' }, UI.icon( 'download' ), __( 'Export CSV', 'doruva-linkchecker' ) ),
			checkBtn
		] );
		UI.clear( root );
		if ( ! UI.cfg.externalOn ) {
			root.appendChild( UI.notice( __( 'Only internal links are being checked. External checking is off because it sends requests to other websites — turn it on in Settings when you are ready.', 'doruva-linkchecker' ), null, h( 'a', { href: UI.cfg.settingsUrl, class: 'dlc-linkbtn' }, __( 'Enable external checking', 'doruva-linkchecker' ) ) ) );
		}
		viewBox = h( 'div' );
		renderViews();
		var toolbar = h( 'div', { class: 'dlc-toolbar' },
			viewBox,
			h( 'span', { class: 'dlc-spacer' } ),
			UI.searchBox( state.search, __( 'Search URL or anchor…', 'doruva-linkchecker' ), function ( v ) {
				state.search = v;
				state.page = 1;
				load();
			} ),
			UI.select( [
				{ value: '', label: __( 'Internal & external', 'doruva-linkchecker' ) },
				{ value: 'internal', label: __( 'Internal only', 'doruva-linkchecker' ) },
				{ value: 'external', label: __( 'External only', 'doruva-linkchecker' ) }
			], state.scope, function ( v ) {
				state.scope = v;
				state.page = 1;
				load();
			}, __( 'Link scope', 'doruva-linkchecker' ) )
		);
		if ( state.source ) {
			toolbar.appendChild( UI.button( __( 'Showing one post — clear', 'doruva-linkchecker' ), { small: true, variant: 'ghost', icon: 'close', onClick: function () {
				state.source = '';
				load();
			} } ) );
		}
		bulkBox = h( 'div', { class: 'dlc-bulkbar', hidden: true } );
		listBox = h( 'div' );
		UI.append( root, [ toolbar, h( 'section', { class: 'dlc-card dlc-card-flush' }, bulkBox, listBox ) ] );
		load();
	}

	UI.scan.onDone( function () {
		load();
	} );
	UI.boot( render );
}( window.wp, window.doruvaLCUI ) );
