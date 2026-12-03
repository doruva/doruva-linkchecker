/**
 * Doruva Linkchecker - interactive link map (canvas renderer).
 */
( function ( window, document, wp, UI ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var h = UI.h;

	var PALETTES = {
		dark: {
			bg: '#0b1020',
			grid: 'rgba(148,163,184,0.045)',
			edge: 'rgba(148,163,184,0.20)',
			edgeHi: 'rgba(94,234,212,0.9)',
			edgeIn: 'rgba(251,191,36,0.9)',
			label: '#e2e8f0',
			labelBg: 'rgba(11,16,32,0.72)',
			ring: '#ffffff',
			status: { orphan: '#fb7185', deadend: '#fbbf24', weak: '#a78bfa', healthy: '#16c784' },
			none: '#64748b'
		},
		light: {
			bg: '#f8fafc',
			grid: 'rgba(15,23,42,0.045)',
			edge: 'rgba(71,85,105,0.22)',
			edgeHi: 'rgba(14,122,87,0.95)',
			edgeIn: 'rgba(217,119,6,0.95)',
			label: '#0f172a',
			labelBg: 'rgba(248,250,252,0.8)',
			ring: '#0f172a',
			status: { orphan: '#e5484d', deadend: '#d97706', weak: '#7c3aed', healthy: '#0e7a57' },
			none: '#94a3b8'
		}
	};
	var CATEGORICAL = [ '#38bdf8', '#f472b6', '#a3e635', '#fbbf24', '#c084fc', '#34d399', '#fb923c', '#60a5fa', '#f87171', '#16c784', '#e879f9', '#facc15' ];

	function store( key, val ) {
		try {
			if ( val === undefined ) {
				return window.localStorage.getItem( key );
			}
			window.localStorage.setItem( key, val );
		} catch ( e ) {
			return null;
		}
		return null;
	}

	/* ------------------------------------------------------------- State */

	var data = null; // { all, edges, terms, types }
	var view = {
		theme: store( 'dlcMapTheme' ) || 'dark',
		colorBy: 'status',
		types: {},
		term: '',
		filter: 'all',
		cluster: false,
		orphansApart: true,
		frozen: false,
		labels: true
	};
	var cam = { x: 0, y: 0, k: 1 };
	var sim = null;
	var nodes = [];
	var links = [];
	var hover = null;
	var selected = null;
	var canvas;
	var ctx;
	var wrap;
	var tip;
	var legendBox;
	var panel = null;
	var dpr = window.devicePixelRatio || 1;
	var W = 0;
	var H = 0;
	var rafId = 0;
	var camAnim = null;
	var colorCache = {};
	var termColors = {};
	var typeColors = {};
	var perf = { frames: 0, last: 0, fps: 0 };
	var ticks = 0;
	var autoFit = true;

	/**
	 * Keep the orphan ring just outside the connected part of the graph.
	 */
	function adaptRadial() {
		if ( ! sim || ! sim.radial ) {
			return;
		}
		var d = [];
		for ( var i = 0; i < nodes.length; i++ ) {
			var n = nodes[ i ];
			if ( ! sim.radial.test( n ) ) {
				d.push( Math.sqrt( n.x * n.x + n.y * n.y ) );
			}
		}
		if ( d.length < 3 ) {
			return;
		}
		d.sort( function ( a, b ) {
			return a - b;
		} );
		sim.radial.radius = d[ Math.floor( d.length * 0.92 ) ] * 1.15 + 50;
	}

	/* ------------------------------------------------------------- Data */

	function synthetic( n ) {
		var types = { post: 'Post', page: 'Page', product: 'Product' };
		var terms = [];
		for ( var t = 1; t <= 12; t++ ) {
			terms.push( { id: t, name: 'Category ' + t } );
		}
		var out = { nodes: [], edges: [], terms: terms, types: types };
		var inDeg = [];
		var i;
		for ( i = 0; i < n; i++ ) {
			inDeg.push( 0 );
		}
		var edges = {};
		for ( i = 1; i < n; i++ ) {
			if ( i % 17 === 0 ) {
				continue; // Isolated-ish.
			}
			var deg = 1 + Math.floor( Math.random() * 3 );
			for ( var d = 0; d < deg; d++ ) {
				var target = Math.random() < 0.55 ? Math.floor( Math.random() * n ) : Math.floor( Math.pow( Math.random(), 2.2 ) * i );
				if ( target % 23 === 0 && target !== 0 ) {
					target = 0; // Leave some pages without inbound links.
				}
				var key = i + '>' + target;
				if ( target !== i && ! edges[ key ] ) {
					edges[ key ] = true;
					out.edges.push( [ i, target, 1 ] );
					inDeg[ target ]++;
				}
			}
		}
		var outDeg = inDeg.map( function () {
			return 0;
		} );
		out.edges.forEach( function ( e ) {
			outDeg[ e[ 0 ] ]++;
		} );
		for ( i = 0; i < n; i++ ) {
			var st = inDeg[ i ] === 0 ? 'orphan' : ( outDeg[ i ] === 0 ? 'deadend' : ( inDeg[ i ] <= 1 ? 'weak' : 'healthy' ) );
			out.nodes.push( [ 100000 + i, 'Synthetic node ' + i, i % 7 === 0 ? 'page' : ( i % 5 === 0 ? 'product' : 'post' ), inDeg[ i ], outDeg[ i ], st, 1 + ( i % 12 ), 0, 300 + ( i % 900 ) ] );
		}
		return out;
	}

	function prepare( raw ) {
		var all = raw.nodes.map( function ( a ) {
			return {
				id: a[ 0 ],
				title: a[ 1 ],
				type: a[ 2 ],
				in: a[ 3 ],
				out: a[ 4 ],
				status: a[ 5 ],
				term: a[ 6 ],
				broken: a[ 7 ],
				words: a[ 8 ],
				r: Math.min( 26, 3.2 + Math.sqrt( a[ 3 ] ) * 2.4 ),
				nb: [],
				lower: ( a[ 1 ] || '' ).toLocaleLowerCase()
			};
		} );
		var edges = raw.edges.map( function ( e ) {
			all[ e[ 0 ] ].nb.push( all[ e[ 1 ] ] );
			all[ e[ 1 ] ].nb.push( all[ e[ 0 ] ] );
			return { s: all[ e[ 0 ] ], t: all[ e[ 1 ] ], c: e[ 2 ] };
		} );
		var termCount = {};
		all.forEach( function ( n ) {
			if ( n.term ) {
				termCount[ n.term ] = ( termCount[ n.term ] || 0 ) + 1;
			}
		} );
		var ranked = Object.keys( termCount ).sort( function ( a, b ) {
			return termCount[ b ] - termCount[ a ];
		} );
		termColors = {};
		ranked.forEach( function ( id, i ) {
			termColors[ id ] = i < CATEGORICAL.length ? CATEGORICAL[ i ] : null;
		} );
		typeColors = {};
		Object.keys( raw.types ).forEach( function ( t, i ) {
			typeColors[ t ] = CATEGORICAL[ i % CATEGORICAL.length ];
			view.types[ t ] = true;
		} );
		var termNames = {};
		raw.terms.forEach( function ( t ) {
			termNames[ t.id ] = t.name;
		} );
		return { all: all, edges: edges, terms: raw.terms, termNames: termNames, termCount: termCount, termRank: ranked, types: raw.types };
	}

	function colorOf( n ) {
		var pal = PALETTES[ view.theme ];
		if ( view.colorBy === 'type' ) {
			return typeColors[ n.type ] || pal.none;
		}
		if ( view.colorBy === 'term' ) {
			return ( n.term && termColors[ n.term ] ) || pal.none;
		}
		return pal.status[ n.status ] || pal.none;
	}

	function isVisible( n ) {
		if ( ! view.types[ n.type ] ) {
			return false;
		}
		if ( view.term && String( n.term ) !== String( view.term ) ) {
			return false;
		}
		if ( view.filter === 'orphans' && n.status !== 'orphan' ) {
			return false;
		}
		if ( view.filter === 'problems' && n.status === 'healthy' ) {
			return false;
		}
		return true;
	}

	/* ------------------------------------------------------------- Simulation */

	function rebuild( keepCamera ) {
		nodes = data.all.filter( isVisible );
		var vis = {};
		nodes.forEach( function ( n ) {
			vis[ n.id ] = true;
			n.fx = null;
			n.fy = null;
		} );
		links = [];
		data.edges.forEach( function ( e ) {
			if ( vis[ e.s.id ] && vis[ e.t.id ] ) {
				links.push( { source: e.s, target: e.t, c: e.c } );
			}
		} );
		var N = nodes.length;
		sim = new window.DoruvaForce( nodes, links, {
			charge: N > 1200 ? -26 : -40,
			linkDistance: N > 1200 ? 22 : 34,
			distanceMax: N > 1200 ? 600 : 1000,
			iterations: N > 1200 ? 220 : 300
		} );
		nodes.forEach( function ( n ) {
			n.m = 1 + Math.min( 6, n.in * 0.25 );
		} );
		applyForces();
		adaptRadial();
		autoFit = ! keepCamera;
		if ( ! keepCamera ) {
			// Settle the initial layout off-screen so the first frame is meaningful.
			var pre = N > 1500 ? 40 : ( N > 600 ? 80 : 160 );
			sim.tick( pre );
			fit( false );
		}
		sim.reheat( keepCamera ? 0.5 : 0.35 );
		updateLegend();
		kick();
	}

	function applyForces() {
		if ( ! sim ) {
			return;
		}
		var N = nodes.length || 1;
		var spread = Math.sqrt( N ) * ( N > 1200 ? 14 : 22 ) + 60;
		sim.radial = view.orphansApart && view.filter === 'all' ? {
			test: function ( n ) {
				return n.status === 'orphan' && n.out === 0;
			},
			radius: spread * 1.25,
			strength: 0.18
		} : null;
		if ( view.cluster ) {
			var anchors = {};
			var ranked = data.termRank;
			ranked.forEach( function ( id, i ) {
				var a = ( i / ranked.length ) * Math.PI * 2;
				anchors[ id ] = { x: Math.cos( a ) * spread * 0.75, y: Math.sin( a ) * spread * 0.75 };
			} );
			sim.targets = function ( n ) {
				return n.term && anchors[ n.term ] ? anchors[ n.term ] : null;
			};
		} else {
			sim.targets = null;
		}
	}

	/* ------------------------------------------------------------- Camera */

	function toWorld( sx, sy ) {
		return { x: ( sx - cam.x ) / cam.k, y: ( sy - cam.y ) / cam.k };
	}

	function bounds( list ) {
		var x0 = Infinity;
		var y0 = Infinity;
		var x1 = -Infinity;
		var y1 = -Infinity;
		list.forEach( function ( n ) {
			x0 = Math.min( x0, n.x - n.r );
			y0 = Math.min( y0, n.y - n.r );
			x1 = Math.max( x1, n.x + n.r );
			y1 = Math.max( y1, n.y + n.r );
		} );
		return { x0: x0, y0: y0, x1: x1, y1: y1 };
	}

	function animateCam( target, ms ) {
		var from = { x: cam.x, y: cam.y, k: cam.k };
		var start = performance.now();
		camAnim = function ( now ) {
			var t = Math.min( 1, ( now - start ) / ( ms || 450 ) );
			var e = 1 - Math.pow( 1 - t, 3 );
			cam.x = from.x + ( target.x - from.x ) * e;
			cam.y = from.y + ( target.y - from.y ) * e;
			cam.k = from.k + ( target.k - from.k ) * e;
			return t < 1;
		};
		kick();
	}

	function fit( animated ) {
		if ( ! nodes.length || ! W ) {
			return;
		}
		var b = bounds( nodes );
		var pad = 60;
		var k = Math.min( ( W - pad * 2 ) / Math.max( 1, b.x1 - b.x0 ), ( H - pad * 2 - 40 ) / Math.max( 1, b.y1 - b.y0 ) );
		k = Math.max( 0.04, Math.min( 2.2, k ) );
		var target = { k: k, x: W / 2 - ( ( b.x0 + b.x1 ) / 2 ) * k, y: H / 2 + 20 - ( ( b.y0 + b.y1 ) / 2 ) * k };
		if ( animated === false ) {
			cam = target;
		} else {
			animateCam( target );
		}
	}

	function focusNode( n, zoom ) {
		var k = zoom || Math.max( cam.k, 1.4 );
		var offset = panel ? -180 : 0;
		animateCam( { k: k, x: W / 2 + offset - n.x * k, y: H / 2 - n.y * k } );
	}

	function zoomBy( f, sx, sy ) {
		sx = sx === undefined ? W / 2 : sx;
		sy = sy === undefined ? H / 2 : sy;
		var k = Math.max( 0.04, Math.min( 8, cam.k * f ) );
		var w = toWorld( sx, sy );
		cam.k = k;
		cam.x = sx - w.x * k;
		cam.y = sy - w.y * k;
		kick();
	}

	/* ------------------------------------------------------------- Render */

	function kick() {
		if ( ! rafId ) {
			rafId = window.requestAnimationFrame( frame );
		}
	}

	function frame( now ) {
		rafId = 0;
		var more = false;
		if ( sim && ! view.frozen && sim.isActive() ) {
			sim.tick( 1 );
			more = true;
			ticks++;
			if ( ticks % 15 === 0 ) {
				adaptRadial();
			}
			if ( autoFit && sim.alpha < 0.06 ) {
				autoFit = false;
				fit();
			}
		}
		if ( camAnim ) {
			if ( ! camAnim( now ) ) {
				camAnim = null;
			} else {
				more = true;
			}
		}
		var d0 = performance.now();
		draw( ctx, W, H, false );
		perf.drawMs = Math.round( ( performance.now() - d0 ) * 10 ) / 10;
		perf.frames++;
		if ( now - perf.last > 1000 ) {
			perf.fps = Math.round( perf.frames * 1000 / ( now - perf.last ) );
			perf.frames = 0;
			perf.last = now;
			wrap.setAttribute( 'data-fps', perf.fps );
		}
		if ( more ) {
			kick();
		}
	}

	function focusSet() {
		var f = selected || hover;
		if ( ! f ) {
			return null;
		}
		var set = {};
		set[ f.id ] = 2;
		f.nb.forEach( function ( n ) {
			set[ n.id ] = 1;
		} );
		return set;
	}

	function draw( c, w, hgt, forExport ) {
		var pal = PALETTES[ view.theme ];
		c.setTransform( dpr, 0, 0, dpr, 0, 0 );
		c.fillStyle = pal.bg;
		c.fillRect( 0, 0, w, hgt );

		// Subtle dot grid for depth.
		var step = 40 * cam.k;
		if ( step > 14 ) {
			c.fillStyle = pal.grid;
			var ox = cam.x % step;
			var oy = cam.y % step;
			for ( var gx = ox; gx < w; gx += step ) {
				for ( var gy = oy; gy < hgt; gy += step ) {
					c.fillRect( gx, gy, 1.2, 1.2 );
				}
			}
		}

		c.setTransform( dpr * cam.k, 0, 0, dpr * cam.k, dpr * cam.x, dpr * cam.y );
		var fs = focusSet();
		var focus = selected || hover;
		var lw = 1 / cam.k;
		var showArrows = cam.k > 0.75 && links.length < 4000;

		// Base edges.
		c.lineWidth = lw * ( links.length > 3000 ? 0.7 : 1 );
		c.strokeStyle = pal.edge;
		c.globalAlpha = fs ? 0.25 : 1;
		c.beginPath();
		for ( var i = 0; i < links.length; i++ ) {
			var l = links[ i ];
			c.moveTo( l.source.x, l.source.y );
			c.lineTo( l.target.x, l.target.y );
		}
		c.stroke();
		if ( showArrows && ! fs ) {
			c.fillStyle = pal.edge;
			c.beginPath();
			for ( i = 0; i < links.length; i++ ) {
				arrowPath( c, links[ i ].source, links[ i ].target, 4.5 * lw * 1.4 );
			}
			c.fill();
		}
		c.globalAlpha = 1;

		// Highlighted edges (outbound teal, inbound amber).
		if ( focus ) {
			c.lineWidth = 1.8 * lw;
			[ [ 'out', pal.edgeHi ], [ 'in', pal.edgeIn ] ].forEach( function ( pass ) {
				c.strokeStyle = pass[ 1 ];
				c.fillStyle = pass[ 1 ];
				c.beginPath();
				var heads = [];
				for ( var j = 0; j < links.length; j++ ) {
					var e = links[ j ];
					if ( ( pass[ 0 ] === 'out' && e.source === focus ) || ( pass[ 0 ] === 'in' && e.target === focus ) ) {
						c.moveTo( e.source.x, e.source.y );
						c.lineTo( e.target.x, e.target.y );
						heads.push( e );
					}
				}
				c.stroke();
				c.beginPath();
				heads.forEach( function ( e ) {
					arrowPath( c, e.source, e.target, 7 * lw );
				} );
				c.fill();
			} );
		}

		// Nodes, batched by colour.
		var groups = {};
		for ( i = 0; i < nodes.length; i++ ) {
			var n = nodes[ i ];
			var col = colorOf( n );
			var dim = fs && ! fs[ n.id ];
			var key = col + ( dim ? '|d' : '' );
			( groups[ key ] = groups[ key ] || [] ).push( n );
		}
		Object.keys( groups ).forEach( function ( key ) {
			var parts = key.split( '|' );
			c.globalAlpha = parts[ 1 ] ? 0.16 : 1;
			c.fillStyle = parts[ 0 ];
			c.beginPath();
			groups[ key ].forEach( function ( n2 ) {
				c.moveTo( n2.x + n2.r, n2.y );
				c.arc( n2.x, n2.y, n2.r, 0, Math.PI * 2 );
			} );
			c.fill();
		} );
		c.globalAlpha = 1;

		// Orphan halo.
		if ( view.colorBy === 'status' ) {
			c.strokeStyle = pal.status.orphan;
			c.lineWidth = 1.2 * lw;
			c.globalAlpha = fs ? 0.15 : 0.55;
			c.beginPath();
			nodes.forEach( function ( n3 ) {
				if ( n3.status === 'orphan' ) {
					c.moveTo( n3.x + n3.r + 3 * lw, n3.y );
					c.arc( n3.x, n3.y, n3.r + 3 * lw, 0, Math.PI * 2 );
				}
			} );
			c.stroke();
			c.globalAlpha = 1;
		}

		// Selection ring.
		[ selected, hover ].forEach( function ( n4, idx ) {
			if ( ! n4 || ( idx === 1 && n4 === selected ) ) {
				return;
			}
			c.strokeStyle = pal.ring;
			c.lineWidth = ( idx === 0 ? 2.4 : 1.6 ) * lw;
			c.beginPath();
			c.arc( n4.x, n4.y, n4.r + 4 * lw, 0, Math.PI * 2 );
			c.stroke();
		} );

		// Labels in screen space for crisp text.
		if ( view.labels || forExport ) {
			c.setTransform( dpr, 0, 0, dpr, 0, 0 );
			c.font = '600 11.5px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
			c.textAlign = 'center';
			c.textBaseline = 'top';
			var cand = [];
			for ( i = 0; i < nodes.length; i++ ) {
				var nn = nodes[ i ];
				var sr = nn.r * cam.k;
				var important = fs ? fs[ nn.id ] : ( sr > 6.5 || cam.k > 1.7 );
				if ( ! important ) {
					continue;
				}
				var sx = nn.x * cam.k + cam.x;
				var sy = nn.y * cam.k + cam.y;
				if ( sx < -100 || sy < -40 || sx > w + 100 || sy > hgt + 40 ) {
					continue;
				}
				cand.push( { n: nn, sx: sx, sy: sy + sr + 4, p: ( fs && fs[ nn.id ] === 2 ? 1e6 : 0 ) + sr } );
			}
			cand.sort( function ( a, b ) {
				return b.p - a.p;
			} );
			var placed = [];
			var max = forExport ? 400 : 160;
			for ( i = 0; i < cand.length && placed.length < max; i++ ) {
				var cd = cand[ i ];
				var text = cd.n.title.length > 42 ? cd.n.title.slice( 0, 40 ) + '…' : cd.n.title;
				var tw = c.measureText( text ).width;
				var box = { x0: cd.sx - tw / 2 - 3, y0: cd.sy - 1, x1: cd.sx + tw / 2 + 3, y1: cd.sy + 15 };
				var clash = false;
				for ( var q = 0; q < placed.length; q++ ) {
					var pb = placed[ q ];
					if ( box.x0 < pb.x1 && box.x1 > pb.x0 && box.y0 < pb.y1 && box.y1 > pb.y0 ) {
						clash = true;
						break;
					}
				}
				if ( clash ) {
					continue;
				}
				placed.push( box );
				c.fillStyle = pal.labelBg;
				c.fillRect( box.x0, box.y0, box.x1 - box.x0, box.y1 - box.y0 );
				c.fillStyle = pal.label;
				c.fillText( text, cd.sx, cd.sy );
			}
		}
		c.setTransform( 1, 0, 0, 1, 0, 0 );
	}

	function arrowPath( c, s, t, size ) {
		var dx = t.x - s.x;
		var dy = t.y - s.y;
		var len = Math.sqrt( dx * dx + dy * dy );
		if ( len < t.r + size * 2 ) {
			return;
		}
		var ux = dx / len;
		var uy = dy / len;
		var tipX = t.x - ux * ( t.r + 1.5 / cam.k );
		var tipY = t.y - uy * ( t.r + 1.5 / cam.k );
		var bx = tipX - ux * size * 1.6;
		var by = tipY - uy * size * 1.6;
		c.moveTo( tipX, tipY );
		c.lineTo( bx - uy * size * 0.7, by + ux * size * 0.7 );
		c.lineTo( bx + uy * size * 0.7, by - ux * size * 0.7 );
		c.closePath();
	}

	/* ------------------------------------------------------------- Interaction */

	function nodeAt( sx, sy ) {
		var w = toWorld( sx, sy );
		var best = null;
		var bestD = Infinity;
		var slack = 4 / cam.k;
		for ( var i = nodes.length - 1; i >= 0; i-- ) {
			var n = nodes[ i ];
			var dx = n.x - w.x;
			var dy = n.y - w.y;
			var d = Math.sqrt( dx * dx + dy * dy ) - n.r;
			if ( d < slack && d < bestD ) {
				best = n;
				bestD = d;
			}
		}
		return best;
	}

	function showTip( n, sx, sy ) {
		if ( ! n ) {
			tip.hidden = true;
			return;
		}
		UI.clear( tip );
		UI.append( tip, [
			h( 'strong', null, n.title ),
			h( 'span', null, UI.STATUS[ n.status ] + ' · ' + UI.typeLabel( n.type ) + ( n.term && data.termNames[ n.term ] ? ' · ' + data.termNames[ n.term ] : '' ) ),
			h( 'div', null, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( '%1$s in · %2$s out', 'doruva-linkchecker' ), UI.num( n.in ), UI.num( n.out ) ) + ( n.broken ? ' · ' + sprintf( /* translators: %s: number, title or URL shown in the message. */ _n( '%s broken', '%s broken', n.broken, 'doruva-linkchecker' ), UI.num( n.broken ) ) : '' ) )
		] );
		tip.hidden = false;
		var x = Math.min( sx, W - 300 );
		tip.style.left = x + 'px';
		tip.style.top = sy + 'px';
	}

	function bindCanvas() {
		var drag = null;
		var down = null;
		canvas.addEventListener( 'pointerdown', function ( e ) {
			var rect = canvas.getBoundingClientRect();
			var sx = e.clientX - rect.left;
			var sy = e.clientY - rect.top;
			down = { x: sx, y: sy, t: Date.now() };
			autoFit = false;
			var n = nodeAt( sx, sy );
			canvas.setPointerCapture( e.pointerId );
			if ( n ) {
				drag = { node: n, moved: false };
				n.fx = n.x;
				n.fy = n.y;
			} else {
				drag = { pan: true, x: sx, y: sy, cx: cam.x, cy: cam.y, moved: false };
				canvas.classList.add( 'is-dragging' );
			}
		} );
		canvas.addEventListener( 'pointermove', function ( e ) {
			var rect = canvas.getBoundingClientRect();
			var sx = e.clientX - rect.left;
			var sy = e.clientY - rect.top;
			if ( drag ) {
				if ( down && Math.abs( sx - down.x ) + Math.abs( sy - down.y ) > 3 ) {
					drag.moved = true;
				}
				if ( drag.pan ) {
					cam.x = drag.cx + ( sx - drag.x );
					cam.y = drag.cy + ( sy - drag.y );
					kick();
				} else if ( drag.moved ) {
					var w = toWorld( sx, sy );
					drag.node.fx = w.x;
					drag.node.fy = w.y;
					drag.node.x = w.x;
					drag.node.y = w.y;
					if ( ! view.frozen ) {
						sim.alphaTarget = 0.25;
						sim.reheat( 0.25 );
					}
					kick();
				}
				tip.hidden = true;
				return;
			}
			var n = nodeAt( sx, sy );
			if ( n !== hover ) {
				hover = n;
				canvas.classList.toggle( 'is-hover', !! n );
				kick();
			}
			showTip( n, sx, sy );
		} );
		function end( e ) {
			if ( ! drag ) {
				return;
			}
			canvas.classList.remove( 'is-dragging' );
			try {
				canvas.releasePointerCapture( e.pointerId );
			} catch ( err ) {
				// Ignore.
			}
			if ( drag.node ) {
				if ( ! view.frozen ) {
					drag.node.fx = null;
					drag.node.fy = null;
				}
				sim.alphaTarget = 0;
				if ( ! drag.moved ) {
					select( drag.node );
				}
			} else if ( ! drag.moved ) {
				select( null );
			}
			drag = null;
			kick();
		}
		canvas.addEventListener( 'pointerup', end );
		canvas.addEventListener( 'pointercancel', end );
		canvas.addEventListener( 'pointerleave', function () {
			if ( ! drag && hover ) {
				hover = null;
				tip.hidden = true;
				kick();
			}
		} );
		canvas.addEventListener( 'wheel', function ( e ) {
			e.preventDefault();
			autoFit = false;
			var rect = canvas.getBoundingClientRect();
			var f = Math.exp( -e.deltaY * ( e.deltaMode === 1 ? 0.05 : 0.0016 ) );
			zoomBy( f, e.clientX - rect.left, e.clientY - rect.top );
		}, { passive: false } );
		canvas.addEventListener( 'dblclick', function ( e ) {
			var rect = canvas.getBoundingClientRect();
			var n = nodeAt( e.clientX - rect.left, e.clientY - rect.top );
			if ( n ) {
				focusNode( n, Math.max( 2, cam.k * 1.6 ) );
			} else {
				zoomBy( 1.6, e.clientX - rect.left, e.clientY - rect.top );
			}
		} );
		canvas.addEventListener( 'keydown', function ( e ) {
			var handled = true;
			switch ( e.key ) {
				case '+':
				case '=':
					zoomBy( 1.25 );
					break;
				case '-':
				case '_':
					zoomBy( 0.8 );
					break;
				case 'ArrowLeft':
					cam.x += 60;
					break;
				case 'ArrowRight':
					cam.x -= 60;
					break;
				case 'ArrowUp':
					cam.y += 60;
					break;
				case 'ArrowDown':
					cam.y -= 60;
					break;
				case '0':
				case 'f':
					fit();
					break;
				case 'Escape':
					select( null );
					break;
				default:
					handled = false;
			}
			if ( handled ) {
				e.preventDefault();
				kick();
			}
		} );
	}

	/* ------------------------------------------------------------- Side panel */

	function select( n ) {
		selected = n;
		kick();
		if ( ! n ) {
			closePanel();
			return;
		}
		openPanel( n );
	}

	function closePanel() {
		if ( panel && panel.parentNode ) {
			panel.parentNode.removeChild( panel );
		}
		panel = null;
		wrap.classList.remove( 'has-panel' );
		UI.setParams( { focus: '' } );
	}

	function nodeById( id ) {
		for ( var i = 0; i < data.all.length; i++ ) {
			if ( data.all[ i ].id === id ) {
				return data.all[ i ];
			}
		}
		return null;
	}

	function openPanel( n ) {
		if ( panel && panel.parentNode ) {
			panel.parentNode.removeChild( panel );
		}
		UI.setParams( { focus: n.id } );
		var body = h( 'div', { class: 'dlc-panel-body' } );
		panel = h( 'aside', { class: 'dlc-panel', 'aria-label': __( 'Content details', 'doruva-linkchecker' ) },
			h( 'div', { class: 'dlc-panel-head' },
				h( 'div', { class: 'dlc-row' }, UI.badge( n.status ), h( 'span', { class: 'dlc-badge dlc-badge-type' }, UI.typeLabel( n.type ) ), n.term && data.termNames[ n.term ] ? h( 'span', { class: 'dlc-badge dlc-badge-plain' }, data.termNames[ n.term ] ) : null ),
				h( 'h2', null, n.title ),
				UI.button( '', { variant: 'ghost', className: 'dlc-iconbtn dlc-panel-close', icon: 'close', ariaLabel: __( 'Close panel', 'doruva-linkchecker' ), onClick: function () {
					select( null );
					canvas.focus();
				} } ),
				h( 'div', { class: 'dlc-panel-stats' },
					h( 'div', null, h( 'strong', null, UI.num( n.in ) ), h( 'span', null, __( 'Inbound', 'doruva-linkchecker' ) ) ),
					h( 'div', null, h( 'strong', null, UI.num( n.out ) ), h( 'span', null, __( 'Outbound', 'doruva-linkchecker' ) ) ),
					h( 'div', null, h( 'strong', { class: n.broken ? 'dlc-num-bad' : null }, UI.num( n.broken ) ), h( 'span', null, __( 'Broken', 'doruva-linkchecker' ) ) ),
					h( 'div', null, h( 'strong', null, UI.num( n.words ) ), h( 'span', null, __( 'Words', 'doruva-linkchecker' ) ) )
				),
				h( 'div', { class: 'dlc-row', id: 'dlc-panel-actions' } )
			),
			body
		);
		wrap.appendChild( panel );
		wrap.classList.add( 'has-panel' );
		if ( n.id >= 100000 && UI.getParam( 'synthetic' ) ) {
			body.appendChild( h( 'p', { class: 'dlc-muted' }, __( 'Synthetic node — no details available.', 'doruva-linkchecker' ) ) );
			return;
		}
		body.appendChild( UI.loading() );
		UI.api( 'post/' + n.id ).then( function ( d ) {
			var actions = document.getElementById( 'dlc-panel-actions' );
			if ( actions ) {
				UI.append( actions, [
					d.edit ? UI.linkButton( __( 'Edit', 'doruva-linkchecker' ), d.edit, { small: true, icon: 'edit' } ) : null,
					UI.linkButton( __( 'View', 'doruva-linkchecker' ), d.view, { small: true, icon: 'external', target: '_blank' } ),
					UI.linkButton( __( 'Suggestions', 'doruva-linkchecker' ), UI.pageUrl( 'suggestions', { post: n.id } ), { small: true, icon: 'bulb' } )
				] );
			}
			UI.clear( body );
			var inList = h( 'ul', { class: 'dlc-plist' } );
			d.inbound.forEach( function ( s ) {
				var sn = nodeById( s.id );
				inList.appendChild( h( 'li', null,
					h( 'span', { class: 'dlc-dot dlc-dot-' + ( sn ? sn.status : 'healthy' ) } ),
					h( 'div', null,
						h( 'button', { type: 'button', class: 'dlc-linkbtn', onClick: function () {
							if ( sn ) {
								focusNode( sn );
								select( sn );
							}
						} }, s.title ),
						s.anchors.length ? h( 'small', null, '“' + s.anchors.slice( 0, 2 ).join( '”, “' ) + '”' ) : null
					)
				) );
			} );
			var outList = h( 'ul', { class: 'dlc-plist' } );
			var seen = {};
			var broken = [];
			d.outbound.forEach( function ( o ) {
				if ( [ 'broken', 'dns', 'ssl', 'timeout' ].indexOf( o.status ) !== -1 ) {
					broken.push( o );
				}
				if ( ! o.target || seen[ o.target ] ) {
					return;
				}
				seen[ o.target ] = true;
				var tn = nodeById( o.target );
				outList.appendChild( h( 'li', null,
					h( 'span', { class: 'dlc-dot dlc-dot-' + ( tn ? tn.status : 'orphan' ) } ),
					h( 'div', null,
						h( 'button', { type: 'button', class: 'dlc-linkbtn', onClick: function () {
							if ( tn ) {
								focusNode( tn );
								select( tn );
							}
						} }, o.title || o.url ),
						o.anchor ? h( 'small', null, '“' + o.anchor + '”' ) : null
					)
				) );
			} );
			UI.append( body, [
				h( 'h3', null, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Linked from (%s)', 'doruva-linkchecker' ), UI.num( d.inbound.length ) ) ),
				d.inbound.length ? inList : h( 'p', { class: 'dlc-muted' }, __( 'No content links here yet.', 'doruva-linkchecker' ) ),
				h( 'h3', null, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Links to (%s)', 'doruva-linkchecker' ), UI.num( Object.keys( seen ).length ) ) ),
				Object.keys( seen ).length ? outList : h( 'p', { class: 'dlc-muted' }, __( 'This page does not link to other content.', 'doruva-linkchecker' ) )
			] );
			if ( broken.length ) {
				var bl = h( 'ul', { class: 'dlc-plist' } );
				broken.forEach( function ( o ) {
					bl.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot dlc-dot-broken' } ), h( 'div', null, h( 'span', { class: 'dlc-url' }, o.url ), h( 'small', null, UI.errorText( o ) ) ) ) );
				} );
				UI.append( body, [ h( 'h3', null, __( 'Broken links', 'doruva-linkchecker' ), h( 'a', { class: 'dlc-linkbtn', href: UI.pageUrl( 'broken', { source: n.id } ) }, __( 'Fix', 'doruva-linkchecker' ) ) ), bl ] );
			}
			var sugBox = h( 'div' );
			body.appendChild( h( 'h3', null, __( 'Could link here', 'doruva-linkchecker' ) ) );
			body.appendChild( sugBox );
			var loadSug = function () {
				UI.clear( sugBox ).appendChild( UI.loading() );
				UI.api( 'post/' + n.id + '/suggestions', { query: { dir: 'inbound' } } ).then( function ( s ) {
					UI.clear( sugBox );
					var items = ( s.inbound && s.inbound.items ) || [];
					if ( ! items.length ) {
						sugBox.appendChild( h( 'p', { class: 'dlc-muted' }, __( 'No matching sentences found in other content.', 'doruva-linkchecker' ) ) );
						return;
					}
					var ul = h( 'ul', { class: 'dlc-plist' } );
					items.slice( 0, 5 ).forEach( function ( it ) {
						var li = h( 'li' );
						var btn = UI.button( __( 'Insert', 'doruva-linkchecker' ), { small: true, variant: 'accent', onClick: function () {
							UI.busy( btn, true );
							UI.api( 'suggestions/insert', { method: 'POST', data: { source: it.source.id, target: n.id, stems: it.match.stems.join( ' ' ), occurrence: it.match.occurrence, text: it.match.text } } ).then( function ( res ) {
								btn.replaceWith( UI.badge( 'ok', __( 'Linked', 'doruva-linkchecker' ) ) );
								addEdge( it.source.id, n.id );
								UI.undoToast( sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( 'Linked “%1$s” in “%2$s”.', 'doruva-linkchecker' ), it.match.text, it.source.title ), [ { post_id: res.post_id, token: res.undo } ], function () {
									removeEdge( it.source.id, n.id );
								} );
							} ).catch( function ( e ) {
								UI.busy( btn, false );
								UI.toast( UI.errMsg( e ), 'error' );
							} );
						} } );
						var m = /^(.*?)\[\[(.*?)\]\](.*)$/s.exec( it.match.sentence ) || [ '', it.match.sentence, '', '' ];
						UI.append( li, [
							h( 'span', { class: 'dlc-dot dlc-dot-' + ( it.source.status || 'healthy' ) } ),
							h( 'div', { style: { flex: 1, minWidth: 0 } }, h( 'strong', null, it.source.title ), h( 'small', null, m[ 1 ], h( 'mark', null, m[ 2 ] ), m[ 3 ] ) ),
							btn
						] );
						ul.appendChild( li );
					} );
					sugBox.appendChild( ul );
				} ).catch( function ( e ) {
					UI.clear( sugBox ).appendChild( h( 'p', { class: 'dlc-muted' }, UI.errMsg( e ) ) );
				} );
			};
			if ( n.status === 'orphan' || n.status === 'weak' ) {
				loadSug();
			} else {
				sugBox.appendChild( UI.button( __( 'Find suggestions', 'doruva-linkchecker' ), { small: true, icon: 'bulb', onClick: loadSug } ) );
			}
		} ).catch( function ( e ) {
			UI.clear( body ).appendChild( h( 'p', { class: 'dlc-muted' }, UI.errMsg( e ) ) );
		} );
	}

	function restatus( n ) {
		n.status = n.in === 0 ? 'orphan' : ( n.out === 0 ? 'deadend' : ( n.in <= UI.cfg.weakMax ? 'weak' : 'healthy' ) );
		n.r = Math.min( 26, 3.2 + Math.sqrt( n.in ) * 2.4 );
	}

	function addEdge( sid, tid ) {
		var s = nodeById( sid );
		var t = nodeById( tid );
		if ( ! s || ! t ) {
			return;
		}
		data.edges.push( { s: s, t: t, c: 1 } );
		s.nb.push( t );
		t.nb.push( s );
		s.out++;
		t.in++;
		restatus( s );
		restatus( t );
		if ( isVisible( s ) && isVisible( t ) ) {
			links.push( { source: s, target: t, c: 1, bias: 0.5, strength: 0.5 } );
			sim.reheat( 0.3 );
		}
		updateLegend();
		kick();
	}

	function removeEdge( sid, tid ) {
		var s = nodeById( sid );
		var t = nodeById( tid );
		if ( ! s || ! t ) {
			return;
		}
		data.edges = data.edges.filter( function ( e ) {
			return ! ( e.s === s && e.t === t );
		} );
		links = links.filter( function ( e ) {
			return ! ( e.source === s && e.target === t );
		} );
		sim.links = links;
		s.nb.splice( s.nb.indexOf( t ), 1 );
		t.nb.splice( t.nb.indexOf( s ), 1 );
		s.out = Math.max( 0, s.out - 1 );
		t.in = Math.max( 0, t.in - 1 );
		restatus( s );
		restatus( t );
		updateLegend();
		kick();
	}

	/* ------------------------------------------------------------- Toolbar & legend */

	function updateLegend() {
		if ( ! legendBox ) {
			return;
		}
		UI.clear( legendBox );
		var pal = PALETTES[ view.theme ];
		var ul = h( 'ul' );
		if ( view.colorBy === 'status' ) {
			var counts = { orphan: 0, deadend: 0, weak: 0, healthy: 0 };
			nodes.forEach( function ( n ) {
				counts[ n.status ]++;
			} );
			[ 'orphan', 'deadend', 'weak', 'healthy' ].forEach( function ( k ) {
				ul.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot', style: { background: pal.status[ k ] } } ), UI.STATUS[ k ] + ' ' + UI.num( counts[ k ] ) ) );
			} );
		} else if ( view.colorBy === 'type' ) {
			Object.keys( data.types ).forEach( function ( t ) {
				ul.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot', style: { background: typeColors[ t ] } } ), data.types[ t ] ) );
			} );
		} else {
			data.termRank.slice( 0, CATEGORICAL.length ).forEach( function ( id ) {
				ul.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot', style: { background: termColors[ id ] } } ), ( data.termNames[ id ] || id ) + ' ' + UI.num( data.termCount[ id ] ) ) );
			} );
			ul.appendChild( h( 'li', null, h( 'span', { class: 'dlc-dot', style: { background: pal.none } } ), __( 'Other / none', 'doruva-linkchecker' ) ) );
		}
		legendBox.appendChild( ul );
		legendBox.appendChild( h( 'div', { class: 'dlc-map-meta' }, sprintf( /* translators: numbered placeholders are counts, titles or URLs in the order shown. */ __( '%1$s pages · %2$s links · node size = inbound links · arrows show link direction', 'doruva-linkchecker' ), UI.num( nodes.length ), UI.num( links.length ) ) ) );
	}

	function toggleBtn( label, iconSvg, pressed, onToggle, title ) {
		var b = h( 'button', { type: 'button', 'aria-pressed': pressed ? 'true' : 'false', title: title || label }, iconSvg ? h( 'span', { html: iconSvg, style: { display: 'inline-flex' } } ) : null, label );
		b.addEventListener( 'click', function () {
			var on = b.getAttribute( 'aria-pressed' ) !== 'true';
			b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			onToggle( on );
		} );
		return b;
	}

	var SVG = {
		fit: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 7V3h4M13 3h4v4M17 13v4h-4M7 17H3v-4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		plus: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M10 4v12M4 10h12" stroke-linecap="round"/></svg>',
		minus: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 10h12" stroke-linecap="round"/></svg>',
		pause: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M7 4v12M13 4v12" stroke-linecap="round"/></svg>',
		cluster: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="6" cy="6" r="2.5"/><circle cx="14" cy="6" r="2.5"/><circle cx="10" cy="14" r="2.5"/></svg>',
		theme: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M16 12.5A6.5 6.5 0 0 1 7.5 4a6.5 6.5 0 1 0 8.5 8.5z" stroke-linejoin="round"/></svg>',
		image: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="4" width="14" height="12" rx="2"/><circle cx="8" cy="9" r="1.5"/><path d="m4 15 4-4 3 3 2-2 3 3" stroke-linejoin="round"/></svg>',
		expand: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 3h5v5M8 17H3v-5M17 3l-6 6M3 17l6-6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		label: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M4 6h12M4 10h8M4 14h10" stroke-linecap="round"/></svg>'
	};

	function searchControl() {
		var input = h( 'input', { type: 'search', placeholder: __( 'Find a page…', 'doruva-linkchecker' ), 'aria-label': __( 'Find a page on the map', 'doruva-linkchecker' ), autocomplete: 'off' } );
		var results = h( 'ul', { class: 'dlc-map-results', hidden: true, role: 'listbox' } );
		var active = -1;
		var matches = [];
		function pick( n ) {
			results.hidden = true;
			input.value = n.title;
			if ( ! isVisible( n ) ) {
				view.filter = 'all';
				view.term = '';
				Object.keys( view.types ).forEach( function ( t ) {
					view.types[ t ] = true;
				} );
				syncControls();
				rebuild( true );
			}
			focusNode( n, Math.max( cam.k, 1.8 ) );
			select( n );
		}
		function renderResults() {
			UI.clear( results );
			matches.forEach( function ( n, i ) {
				results.appendChild( h( 'li', { role: 'option', 'aria-selected': i === active ? 'true' : 'false' }, h( 'button', { type: 'button', class: i === active ? 'is-active' : null, tabindex: '-1', onMousedown: function ( e ) {
					e.preventDefault();
					pick( n );
				} }, h( 'span', { class: 'dlc-dot', style: { background: colorOf( n ) } } ), n.title ) ) );
			} );
			results.hidden = ! matches.length;
		}
		input.addEventListener( 'input', function () {
			var q = input.value.trim().toLocaleLowerCase();
			active = -1;
			matches = q.length < 2 ? [] : data.all.filter( function ( n ) {
				return n.lower.indexOf( q ) !== -1;
			} ).slice( 0, 12 );
			renderResults();
		} );
		input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
				e.preventDefault();
				active = Math.max( 0, Math.min( matches.length - 1, active + ( e.key === 'ArrowDown' ? 1 : -1 ) ) );
				renderResults();
			} else if ( e.key === 'Enter' && matches.length ) {
				e.preventDefault();
				pick( matches[ Math.max( 0, active ) ] );
			} else if ( e.key === 'Escape' ) {
				results.hidden = true;
			}
		} );
		input.addEventListener( 'blur', function () {
			setTimeout( function () {
				results.hidden = true;
			}, 150 );
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === '/' && document.activeElement && [ 'INPUT', 'TEXTAREA', 'SELECT' ].indexOf( document.activeElement.tagName ) === -1 ) {
				e.preventDefault();
				input.focus();
			}
		} );
		return h( 'div', { class: 'dlc-map-search' }, h( 'span', { html: UI.ICONS.search, style: { display: 'inline-flex' } } ), input, results );
	}

	var controls = {};

	function syncControls() {
		if ( controls.filter ) {
			controls.filter.value = view.filter;
			controls.term.value = view.term;
		}
	}

	function exportPng() {
		var off = document.createElement( 'canvas' );
		off.width = W * dpr;
		off.height = H * dpr;
		draw( off.getContext( '2d' ), W, H, true );
		var a = document.createElement( 'a' );
		a.download = 'link-map-' + new Date().toISOString().slice( 0, 10 ) + '.png';
		a.href = off.toDataURL( 'image/png' );
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		UI.toast( __( 'PNG exported.', 'doruva-linkchecker' ), 'success' );
	}

	function buildUI( root ) {
		wrap = h( 'div', { class: 'dlc-map' + ( view.theme === 'light' ? ' is-light' : '' ) } );
		canvas = h( 'canvas', { tabindex: '0', role: 'img', 'aria-label': __( 'Interactive map of internal links. Use the search box to find a page; plus and minus keys zoom, arrow keys pan, 0 fits the map.', 'doruva-linkchecker' ) } );
		ctx = canvas.getContext( '2d' );
		tip = h( 'div', { class: 'dlc-map-tip', hidden: true } );
		legendBox = h( 'div', { class: 'dlc-map-legend' } );

		var typeOpts = [ { value: '', label: __( 'All types', 'doruva-linkchecker' ) } ];
		Object.keys( data.types ).forEach( function ( t ) {
			typeOpts.push( { value: t, label: data.types[ t ] } );
		} );
		var typeSel = UI.select( typeOpts, '', function ( v ) {
			Object.keys( view.types ).forEach( function ( t ) {
				view.types[ t ] = ! v || v === t;
			} );
			select( null );
			rebuild( false );
		}, __( 'Content type', 'doruva-linkchecker' ) );

		var termOpts = [ { value: '', label: __( 'All categories', 'doruva-linkchecker' ) } ];
		data.termRank.forEach( function ( id ) {
			termOpts.push( { value: id, label: ( data.termNames[ id ] || id ) + ' (' + data.termCount[ id ] + ')' } );
		} );
		controls.term = UI.select( termOpts, view.term, function ( v ) {
			view.term = v;
			select( null );
			rebuild( false );
		}, __( 'Category', 'doruva-linkchecker' ) );

		controls.filter = UI.select( [
			{ value: 'all', label: __( 'All content', 'doruva-linkchecker' ) },
			{ value: 'problems', label: __( 'Needs links only', 'doruva-linkchecker' ) },
			{ value: 'orphans', label: __( 'Orphans only', 'doruva-linkchecker' ) }
		], view.filter, function ( v ) {
			view.filter = v;
			select( null );
			rebuild( false );
		}, __( 'Show', 'doruva-linkchecker' ) );

		var colorSel = UI.select( [
			{ value: 'status', label: __( 'Color: link status', 'doruva-linkchecker' ) },
			{ value: 'type', label: __( 'Color: content type', 'doruva-linkchecker' ) },
			{ value: 'term', label: __( 'Color: category', 'doruva-linkchecker' ) }
		], view.colorBy, function ( v ) {
			view.colorBy = v;
			updateLegend();
			kick();
		}, __( 'Color nodes by', 'doruva-linkchecker' ) );

		var bar = h( 'div', { class: 'dlc-map-bar' },
			h( 'div', { class: 'dlc-map-group' }, searchControl() ),
			h( 'div', { class: 'dlc-map-group' }, controls.filter, typeSel, data.termRank.length ? controls.term : null, colorSel ),
			h( 'div', { class: 'dlc-map-group' },
				toggleBtn( __( 'Cluster', 'doruva-linkchecker' ), SVG.cluster, view.cluster, function ( on ) {
					view.cluster = on;
					applyForces();
					sim.reheat( 0.8 );
					kick();
				}, __( 'Group nodes by category', 'doruva-linkchecker' ) ),
				toggleBtn( __( 'Freeze', 'doruva-linkchecker' ), SVG.pause, view.frozen, function ( on ) {
					view.frozen = on;
					if ( ! on ) {
						nodes.forEach( function ( n ) {
							n.fx = null;
							n.fy = null;
						} );
						sim.reheat( 0.3 );
					}
					kick();
				}, __( 'Freeze or resume the physics simulation', 'doruva-linkchecker' ) ),
				toggleBtn( __( 'Labels', 'doruva-linkchecker' ), SVG.label, view.labels, function ( on ) {
					view.labels = on;
					kick();
				} )
			),
			h( 'span', { class: 'dlc-spacer' } ),
			h( 'div', { class: 'dlc-map-group' },
				h( 'button', { type: 'button', title: __( 'Switch dark / light canvas', 'doruva-linkchecker' ), 'aria-label': __( 'Switch dark / light canvas', 'doruva-linkchecker' ), html: SVG.theme, onClick: function () {
					view.theme = view.theme === 'dark' ? 'light' : 'dark';
					store( 'dlcMapTheme', view.theme );
					wrap.classList.toggle( 'is-light', view.theme === 'light' );
					updateLegend();
					kick();
				} } ),
				h( 'button', { type: 'button', title: __( 'Export PNG', 'doruva-linkchecker' ), 'aria-label': __( 'Export PNG', 'doruva-linkchecker' ), html: SVG.image, onClick: exportPng } ),
				h( 'button', { type: 'button', title: __( 'Full screen', 'doruva-linkchecker' ), 'aria-label': __( 'Full screen', 'doruva-linkchecker' ), html: SVG.expand, onClick: function () {
					wrap.classList.toggle( 'is-full' );
					resize();
					fit();
				} } )
			)
		);
		var zoom = h( 'div', { class: 'dlc-map-group dlc-map-zoom' },
			h( 'button', { type: 'button', 'aria-label': __( 'Zoom in', 'doruva-linkchecker' ), title: __( 'Zoom in', 'doruva-linkchecker' ), html: SVG.plus, onClick: function () {
				zoomBy( 1.3 );
			} } ),
			h( 'button', { type: 'button', 'aria-label': __( 'Zoom out', 'doruva-linkchecker' ), title: __( 'Zoom out', 'doruva-linkchecker' ), html: SVG.minus, onClick: function () {
				zoomBy( 1 / 1.3 );
			} } ),
			h( 'button', { type: 'button', 'aria-label': __( 'Fit to screen', 'doruva-linkchecker' ), title: __( 'Fit to screen', 'doruva-linkchecker' ), html: SVG.fit, onClick: function () {
				fit();
			} } )
		);
		UI.append( wrap, [ canvas, bar, legendBox, zoom, tip ] );
		if ( UI.getParam( 'synthetic' ) ) {
			wrap.appendChild( h( 'div', { class: 'dlc-map-banner' }, sprintf( /* translators: %s: number, title or URL shown in the message. */ __( 'Performance preview with %s synthetic pages — not your content', 'doruva-linkchecker' ), UI.num( data.all.length ) ) ) );
		}
		root.appendChild( wrap );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && wrap.classList.contains( 'is-full' ) && ! panel ) {
				wrap.classList.remove( 'is-full' );
				resize();
			}
		} );
	}

	function resize() {
		var rect = wrap.getBoundingClientRect();
		W = Math.max( 300, rect.width );
		H = Math.max( 300, rect.height );
		dpr = window.devicePixelRatio || 1;
		canvas.width = Math.round( W * dpr );
		canvas.height = Math.round( H * dpr );
		canvas.style.width = W + 'px';
		canvas.style.height = H + 'px';
		kick();
	}

	function render( root ) {
		UI.headerActions( [ UI.linkButton( __( 'Table view', 'doruva-linkchecker' ), UI.cfg.urls.content, { icon: 'search' } ) ] );
		UI.clear( root ).appendChild( UI.loading( __( 'Building the link map…', 'doruva-linkchecker' ) ) );
		var synth = parseInt( UI.getParam( 'synthetic', '0' ), 10 );
		var source = synth ? Promise.resolve( synthetic( Math.min( 10000, synth ) ) ) : UI.api( 'graph' );
		source.then( function ( raw ) {
			UI.clear( root );
			if ( ! raw.nodes.length ) {
				root.appendChild( h( 'section', { class: 'dlc-card' }, UI.empty( __( 'The map is empty', 'doruva-linkchecker' ), __( 'Run a scan first. The map shows every published page as a dot and every internal link as a line.', 'doruva-linkchecker' ), UI.button( __( 'Scan my content', 'doruva-linkchecker' ), { variant: 'primary', onClick: function () {
					UI.scan.start();
				} } ) ) ) );
				return;
			}
			var t0 = performance.now();
			data = prepare( raw );
			buildUI( root );
			resize();
			bindCanvas();
			rebuild( false );
			wrap.setAttribute( 'data-layout-ms', Math.round( performance.now() - t0 ) );
			window.addEventListener( 'resize', function () {
				resize();
			} );
			var focus = parseInt( UI.getParam( 'focus', '0' ), 10 );
			if ( focus ) {
				var n = nodeById( focus );
				if ( n ) {
					setTimeout( function () {
						autoFit = false;
						focusNode( n, 1.8 );
						select( n );
					}, 600 );
				}
			}
			window.doruvaLCMap = { nodes: function () {
				return nodes;
			}, links: function () {
				return links;
			}, sim: function () {
				return sim;
			}, perf: perf, camera: function () {
				return cam;
			}, select: function ( id ) {
				var nn = nodeById( id );
				if ( nn ) {
					focusNode( nn );
					select( nn );
				}
			} };
		} ).catch( function ( e ) {
			UI.clear( root ).appendChild( UI.notice( UI.errMsg( e ), 'warn' ) );
		} );
	}

	UI.scan.onDone( function () {
		render( document.getElementById( 'dlc-root' ) );
	} );
	UI.boot( render );
}( window, document, window.wp, window.doruvaLCUI ) );
