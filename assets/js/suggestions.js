/**
 * Doruva Linkchecker - Link suggestions screen.
 */
( function ( wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var h = UI.h;

	var state = {
		post: parseInt( UI.getParam( 'post', '0' ), 10 ) || 0,
		list: UI.getParam( 'list', 'orphan' ),
		dir: UI.getParam( 'dir', 'inbound' ),
		search: ''
	};
	var pickerList;
	var detail;

	/**
	 * Render a sentence where [[match]] is highlighted.
	 *
	 * @param {string} sentence Sentence.
	 * @return {Element} Paragraph.
	 */
	function sentenceEl( sentence ) {
		var p = h( 'p', { class: 'dlc-sentence' } );
		var m = /^(.*?)\[\[(.*?)\]\](.*)$/s.exec( sentence || '' );
		if ( ! m ) {
			p.textContent = sentence || '';
			return p;
		}
		UI.append( p, [ m[ 1 ], h( 'mark', null, m[ 2 ] ), m[ 3 ] ] );
		return p;
	}

	function suggestionCard( item, dir, reload ) {
		var card = h( 'article', { class: 'dlc-sugg' } );
		var arrow = h( 'span', { html: UI.ICONS.arrow, style: { display: 'inline-flex' } } );
		var route = h( 'div', { class: 'dlc-sugg-route' },
			h( 'a', { href: item.source.edit || item.source.view }, item.source.title ),
			arrow,
			h( 'a', { href: item.target.edit || item.target.view }, item.target.title ),
			item.target.status ? UI.badge( item.target.status ) : null
		);
		var actions = h( 'div', { class: 'dlc-row' } );
		if ( item.insertable ) {
			var btn = UI.button( __( 'Insert link', 'doruva-linkchecker' ), {
				variant: 'accent',
				small: true,
				icon: 'link',
				onClick: function () {
					UI.busy( btn, true );
					UI.api( 'suggestions/insert', {
						method: 'POST',
						data: {
							source: item.source.id,
							target: item.target.id,
							stems: item.match.stems.join( ' ' ),
							occurrence: item.match.occurrence,
							text: item.match.text
						}
					} ).then( function ( res ) {
						card.classList.add( 'is-done' );
						UI.clear( actions ).appendChild( h( 'span', { class: 'dlc-badge dlc-badge-ok' }, __( 'Link inserted', 'doruva-linkchecker' ) ) );
						UI.undoToast( sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Linked “%1$s” in “%2$s”.', 'doruva-linkchecker' ), item.match.text, item.source.title ), [ { post_id: res.post_id, token: res.undo } ], reload );
					} ).catch( function ( e ) {
						UI.busy( btn, false );
						UI.toast( UI.errMsg( e ), 'error' );
					} );
				}
			} );
			actions.appendChild( btn );
		}
		actions.appendChild( UI.linkButton( __( 'Open in editor', 'doruva-linkchecker' ), item.source.edit, { small: true, icon: 'edit' } ) );
		actions.appendChild( h( 'span', { class: 'dlc-spacer' } ) );
		if ( item.shared ) {
			actions.appendChild( h( 'span', { class: 'dlc-badge dlc-badge-plain' }, __( 'Shares categories or tags', 'doruva-linkchecker' ) ) );
		}
		actions.appendChild( h( 'span', { class: 'dlc-faint', title: __( 'Relevance score', 'doruva-linkchecker' ) }, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Score %s', 'doruva-linkchecker' ), UI.num( item.score ) ) ) );
		UI.append( card, [
			route,
			item.match ? sentenceEl( item.match.sentence ) : h( 'p', { class: 'dlc-muted' }, __( 'Related by topic, but the exact phrase was not found. Add a sentence that mentions it manually.', 'doruva-linkchecker' ) ),
			actions
		] );
		return card;
	}

	function loadDetail() {
		UI.setParams( { post: state.post || '', dir: state.dir === 'inbound' ? '' : state.dir, list: state.list === 'orphan' ? '' : state.list } );
		UI.clear( detail );
		if ( ! state.post ) {
			detail.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty(
				__( 'Pick a page to strengthen', 'doruva-linkchecker' ),
				__( 'Choose an orphan or weakly linked page on the left. Linkchecker finds sentences in your other content that already mention its topic, so you can link them with one click.', 'doruva-linkchecker' ),
				null,
				'bulb'
			) ) );
			return;
		}
		detail.appendChild( UI.loading() );
		Promise.all( [
			UI.api( 'post/' + state.post ),
			UI.api( 'post/' + state.post + '/suggestions', { query: { dir: state.dir } } )
		] ).then( function ( r ) {
			var post = r[ 0 ];
			var sug = r[ 1 ][ state.dir ] || { items: [], related: [] };
			UI.clear( detail );
			var head = h( 'section', { class: 'dlc-card' },
				h( 'div', { class: 'dlc-card-head', style: { marginBottom: '8px' } },
					h( 'div', null,
						h( 'div', { class: 'dlc-row' }, post.status ? UI.badge( post.status ) : null, h( 'span', { class: 'dlc-badge dlc-badge-type' }, UI.typeLabel( post.type ) ) ),
						h( 'h2', { class: 'dlc-card-title', style: { fontSize: '17px', marginTop: '8px' } }, post.title )
					),
					h( 'div', { class: 'dlc-row' },
						UI.linkButton( __( 'Map', 'doruva-linkchecker' ), UI.pageUrl( 'map', { focus: post.id } ), { small: true, icon: 'map' } ),
						post.edit ? UI.linkButton( __( 'Edit', 'doruva-linkchecker' ), post.edit, { small: true, icon: 'edit' } ) : null,
						UI.linkButton( __( 'View', 'doruva-linkchecker' ), post.view, { small: true, icon: 'external', target: '_blank' } )
					)
				),
				h( 'p', { class: 'dlc-muted', style: { margin: 0 } }, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( '%1$s inbound · %2$s outbound internal · %3$s external · %4$s words', 'doruva-linkchecker' ), UI.num( post.in ), UI.num( post.out ), UI.num( post.ext ), UI.num( post.words ) ) )
			);
			var tabs = h( 'div', { class: 'dlc-subtabs' }, UI.segment( [
				{ value: 'inbound', label: __( 'Link to this page from…', 'doruva-linkchecker' ) },
				{ value: 'outbound', label: __( 'Links to add on this page', 'doruva-linkchecker' ) }
			], state.dir, function ( v ) {
				state.dir = v;
				loadDetail();
			}, __( 'Suggestion direction', 'doruva-linkchecker' ) ) );
			var list = h( 'div' );
			if ( ! sug.items.length && ! sug.related.length ) {
				list.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty(
					__( 'No suggestions right now', 'doruva-linkchecker' ),
					state.dir === 'inbound' ? __( 'No other content mentions this topic yet. Consider writing about it in a related post, or link it from a hub page or menu.', 'doruva-linkchecker' ) : __( 'This page does not mention the topics of other pages that it is not linking already.', 'doruva-linkchecker' )
				) ) );
			}
			if ( sug.items.length ) {
				list.appendChild( h( 'p', { class: 'dlc-muted' }, state.dir === 'inbound'
					? sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s page mentions this topic without linking to it:', '%s pages mention this topic without linking to it:', sug.items.length, 'doruva-linkchecker' ), UI.num( sug.items.length ) )
					: sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s phrase on this page can link to related content:', '%s phrases on this page can link to related content:', sug.items.length, 'doruva-linkchecker' ), UI.num( sug.items.length ) ) ) );
				sug.items.forEach( function ( it ) {
					list.appendChild( suggestionCard( it, state.dir, loadDetail ) );
				} );
			}
			if ( sug.related.length ) {
				list.appendChild( h( 'h3', { class: 'dlc-card-title', style: { margin: '20px 0 10px' } }, __( 'Related by category or tag', 'doruva-linkchecker' ) ) );
				sug.related.forEach( function ( it ) {
					list.appendChild( suggestionCard( it, state.dir, loadDetail ) );
				} );
			}
			UI.append( detail, [ head, h( 'div', { style: { height: '14px' } } ), tabs, list ] );
		} ).catch( function ( e ) {
			UI.clear( detail ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
		} );
	}

	function loadPicker() {
		UI.clear( pickerList ).appendChild( UI.loading() );
		UI.api( 'content', { query: { status: state.search ? '' : state.list, search: state.search, per_page: 100, orderby: 'words', order: 'desc' } } ).then( function ( res ) {
			UI.clear( pickerList );
			if ( ! res.items.length ) {
				pickerList.appendChild( h( 'li', { class: 'dlc-muted', style: { padding: '12px 10px' } }, __( 'Nothing here — nice work.', 'doruva-linkchecker' ) ) );
				return;
			}
			res.items.forEach( function ( item ) {
				var b = h( 'button', {
					type: 'button',
					'aria-current': item.id === state.post ? 'true' : 'false',
					onClick: function () {
						state.post = item.id;
						pickerList.querySelectorAll( 'button' ).forEach( function ( x ) {
							x.setAttribute( 'aria-current', 'false' );
						} );
						b.setAttribute( 'aria-current', 'true' );
						loadDetail();
					}
				},
				h( 'span', { class: 'dlc-dot dlc-dot-' + item.status } ),
				h( 'span', null, h( 'span', { class: 'dlc-picker-title' }, item.title ), h( 'small', { class: 'dlc-muted' }, UI.typeLabel( item.type ) + ' · ' + sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s inbound', '%s inbound', item.in, 'doruva-linkchecker' ), UI.num( item.in ) ) ) ) );
				pickerList.appendChild( h( 'li', null, b ) );
			} );
			if ( ! state.post && res.items.length ) {
				state.post = res.items[ 0 ].id;
				pickerList.querySelector( 'button' ).setAttribute( 'aria-current', 'true' );
				loadDetail();
			}
		} );
	}

	function render( root ) {
		UI.headerActions();
		UI.clear( root );
		pickerList = h( 'ul', { class: 'dlc-picker-list' } );
		detail = h( 'div' );
		var listTabs = h( 'div' );
		function renderTabs() {
			UI.clear( listTabs ).appendChild( UI.segment( [
				{ value: 'orphan', label: UI.STATUS.orphan, dot: 'orphan' },
				{ value: 'weak', label: UI.STATUS.weak, dot: 'weak' },
				{ value: 'deadend', label: UI.STATUS.deadend, dot: 'deadend' }
			], state.list, function ( v ) {
				state.list = v;
				renderTabs();
				loadPicker();
			}, __( 'Content group', 'doruva-linkchecker' ) ) );
		}
		renderTabs();
		var picker = h( 'aside', { class: 'dlc-card dlc-picker', 'aria-label': __( 'Content needing links', 'doruva-linkchecker' ) },
			h( 'h2', { class: 'dlc-card-title', style: { marginBottom: '10px' } }, __( 'Needs links', 'doruva-linkchecker' ) ),
			listTabs,
			h( 'div', { style: { margin: '10px 0' } }, UI.searchBox( '', __( 'Find any content…', 'doruva-linkchecker' ), function ( v ) {
				state.search = v;
				loadPicker();
			} ) ),
			pickerList
		);
		root.appendChild( h( 'div', { class: 'dlc-suggest-layout' }, picker, detail ) );
		loadPicker();
		loadDetail();
	}

	UI.boot( render );
}( window.wp, window.doruvaLCUI ) );
