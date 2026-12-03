/**
 * Doruva Linkchecker - lightweight force-directed layout engine.
 *
 * Original code (GPL-2.0-or-later). Inspired by the velocity Verlet approach
 * popularised by d3-force; implemented from scratch with a Barnes-Hut quadtree
 * so that graphs with thousands of nodes stay interactive on a 2D canvas.
 *
 * Exposes window.DoruvaForce.
 */
( function ( window ) {
	'use strict';

	function Quad( x0, y0, x1, y1 ) {
		this.x0 = x0;
		this.y0 = y0;
		this.x1 = x1;
		this.y1 = y1;
		this.mass = 0;
		this.cx = 0;
		this.cy = 0;
		this.body = null;
		this.kids = null;
	}

	function insert( q, n, depth ) {
		if ( q.mass === 0 && ! q.kids ) {
			q.body = n;
			q.mass = n.m;
			q.cx = n.x;
			q.cy = n.y;
			return;
		}
		if ( q.body && depth < 48 ) {
			var b = q.body;
			q.body = null;
			q.kids = [ null, null, null, null ];
			put( q, b, depth );
		}
		if ( q.kids ) {
			put( q, n, depth );
		}
		q.cx = ( q.cx * q.mass + n.x * n.m ) / ( q.mass + n.m );
		q.cy = ( q.cy * q.mass + n.y * n.m ) / ( q.mass + n.m );
		q.mass += n.m;
	}

	function put( q, n, depth ) {
		var mx = ( q.x0 + q.x1 ) / 2;
		var my = ( q.y0 + q.y1 ) / 2;
		var right = n.x >= mx;
		var bottom = n.y >= my;
		var i = ( right ? 1 : 0 ) + ( bottom ? 2 : 0 );
		if ( ! q.kids[ i ] ) {
			q.kids[ i ] = new Quad( right ? mx : q.x0, bottom ? my : q.y0, right ? q.x1 : mx, bottom ? q.y1 : my );
		}
		insert( q.kids[ i ], n, depth + 1 );
	}

	function jiggle() {
		return ( Math.random() - 0.5 ) * 1e-3;
	}

	/**
	 * @param {Array}  nodes Nodes with optional x/y; gets x, y, vx, vy, m.
	 * @param {Array}  links Objects { source: node, target: node }.
	 * @param {Object} opts  Options.
	 */
	function DoruvaForce( nodes, links, opts ) {
		opts = opts || {};
		this.nodes = nodes;
		this.links = links;
		this.alpha = 1;
		this.alphaMin = 0.002;
		this.alphaTarget = 0;
		this.alphaDecay = 1 - Math.pow( 0.002, 1 / ( opts.iterations || 300 ) );
		this.velocityDecay = 0.42;
		this.charge = opts.charge || -38;
		this.theta2 = 0.81;
		this.linkDistance = opts.linkDistance || 36;
		this.gravity = opts.gravity || 0.045;
		this.distanceMax2 = Math.pow( opts.distanceMax || 900, 2 );
		this.radial = null; // { test: fn(node), radius: number, strength }
		this.targets = null; // fn(node) => { x, y } or null
		this.collide = opts.collide !== false;
		this.init();
	}

	DoruvaForce.prototype.init = function () {
		var golden = Math.PI * ( 3 - Math.sqrt( 5 ) );
		var deg = {};
		this.nodes.forEach( function ( n, i ) {
			if ( typeof n.x !== 'number' || isNaN( n.x ) ) {
				var r = 12 * Math.sqrt( 0.5 + i );
				var a = i * golden;
				n.x = r * Math.cos( a );
				n.y = r * Math.sin( a );
			}
			n.vx = n.vx || 0;
			n.vy = n.vy || 0;
			n.m = n.m || 1;
			n.index = i;
			deg[ i ] = 0;
		} );
		this.links.forEach( function ( l ) {
			deg[ l.source.index ]++;
			deg[ l.target.index ]++;
		} );
		this.links.forEach( function ( l ) {
			var ds = deg[ l.source.index ];
			var dt = deg[ l.target.index ];
			l.bias = ds / ( ds + dt );
			l.strength = 1 / Math.min( ds, dt );
		} );
	};

	DoruvaForce.prototype.reheat = function ( a ) {
		this.alpha = Math.max( this.alpha, a === undefined ? 0.6 : a );
	};

	DoruvaForce.prototype.isActive = function () {
		return this.alpha >= this.alphaMin || this.alphaTarget > 0;
	};

	DoruvaForce.prototype.tick = function ( iterations ) {
		iterations = iterations || 1;
		for ( var it = 0; it < iterations; it++ ) {
			this.alpha += ( this.alphaTarget - this.alpha ) * this.alphaDecay;
			this.step( this.alpha );
		}
	};

	DoruvaForce.prototype.step = function ( alpha ) {
		var nodes = this.nodes;
		var n = nodes.length;
		var i;
		if ( ! n ) {
			return;
		}

		// Link springs.
		var links = this.links;
		var dist = this.linkDistance;
		for ( i = 0; i < links.length; i++ ) {
			var l = links[ i ];
			var s = l.source;
			var t = l.target;
			var x = t.x + t.vx - s.x - s.vx || jiggle();
			var y = t.y + t.vy - s.y - s.vy || jiggle();
			var len = Math.sqrt( x * x + y * y );
			var want = dist + ( s.r || 0 ) + ( t.r || 0 );
			len = ( len - want ) / len * alpha * l.strength;
			x *= len;
			y *= len;
			t.vx -= x * l.bias;
			t.vy -= y * l.bias;
			s.vx += x * ( 1 - l.bias );
			s.vy += y * ( 1 - l.bias );
		}

		// Barnes-Hut repulsion.
		var x0 = Infinity;
		var y0 = Infinity;
		var x1 = -Infinity;
		var y1 = -Infinity;
		for ( i = 0; i < n; i++ ) {
			var nd = nodes[ i ];
			if ( nd.x < x0 ) {
				x0 = nd.x;
			}
			if ( nd.y < y0 ) {
				y0 = nd.y;
			}
			if ( nd.x > x1 ) {
				x1 = nd.x;
			}
			if ( nd.y > y1 ) {
				y1 = nd.y;
			}
		}
		var size = Math.max( x1 - x0, y1 - y0 ) + 1;
		var root = new Quad( x0 - 1, y0 - 1, x0 + size, y0 + size );
		for ( i = 0; i < n; i++ ) {
			insert( root, nodes[ i ], 0 );
		}
		var strength = this.charge;
		var theta2 = this.theta2;
		var dmax2 = this.distanceMax2;
		var stack = [];
		for ( i = 0; i < n; i++ ) {
			var node = nodes[ i ];
			stack.length = 0;
			stack.push( root );
			while ( stack.length ) {
				var q = stack.pop();
				if ( q.mass === 0 || q.body === node ) {
					continue;
				}
				var dx = q.cx - node.x;
				var dy = q.cy - node.y;
				var w = q.x1 - q.x0;
				var d2 = dx * dx + dy * dy;
				if ( ! q.kids || ( w * w ) / theta2 < d2 ) {
					if ( d2 > dmax2 ) {
						continue;
					}
					if ( dx === 0 ) {
						dx = jiggle();
						d2 += dx * dx;
					}
					if ( dy === 0 ) {
						dy = jiggle();
						d2 += dy * dy;
					}
					if ( d2 < 4 ) {
						d2 = Math.sqrt( 4 * d2 );
					}
					var k = strength * q.mass * alpha / d2;
					node.vx += dx * k;
					node.vy += dy * k;
					continue;
				}
				for ( var c = 0; c < 4; c++ ) {
					if ( q.kids[ c ] ) {
						stack.push( q.kids[ c ] );
					}
				}
			}
		}

		// Gravity / cluster targets / radial ring.
		var g = this.gravity;
		var targets = this.targets;
		var radial = this.radial;
		for ( i = 0; i < n; i++ ) {
			var m = nodes[ i ];
			if ( radial && radial.test( m ) ) {
				var r = Math.sqrt( m.x * m.x + m.y * m.y ) || 1;
				var kr = ( radial.radius - r ) * radial.strength * alpha / r;
				m.vx += m.x * kr;
				m.vy += m.y * kr;
				continue;
			}
			var tg = targets ? targets( m ) : null;
			if ( tg ) {
				m.vx += ( tg.x - m.x ) * 0.12 * alpha;
				m.vy += ( tg.y - m.y ) * 0.12 * alpha;
			} else {
				m.vx -= m.x * g * alpha;
				m.vy -= m.y * g * alpha;
			}
		}

		// Integrate.
		var decay = 1 - this.velocityDecay;
		for ( i = 0; i < n; i++ ) {
			var p = nodes[ i ];
			if ( p.fx !== null && p.fx !== undefined ) {
				p.x = p.fx;
				p.y = p.fy;
				p.vx = 0;
				p.vy = 0;
				continue;
			}
			p.vx *= decay;
			p.vy *= decay;
			p.x += p.vx;
			p.y += p.vy;
		}
	};

	window.DoruvaForce = DoruvaForce;
}( window ) );
