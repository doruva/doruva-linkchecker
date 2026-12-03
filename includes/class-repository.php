<?php
/**
 * Read model: metrics, graph, lists and reports.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Query layer over the link index.
 */
class Repository {

	/**
	 * In-request metrics cache.
	 *
	 * @var array|null
	 */
	private static $metrics = null;

	/**
	 * Clear memory cache.
	 */
	public static function flush() {
		self::$metrics = null;
	}

	/**
	 * Primary taxonomy for a post type.
	 *
	 * @param string $type Post type.
	 * @return string
	 */
	public static function primary_taxonomy( $type ) {
		static $cache = array();
		if ( ! isset( $cache[ $type ] ) ) {
			$cache[ $type ] = '';
			if ( 'post' === $type ) {
				$cache[ $type ] = 'category';
			} else {
				foreach ( get_object_taxonomies( $type, 'objects' ) as $tax ) {
					if ( $tax->public && $tax->hierarchical ) {
						$cache[ $type ] = $tax->name;
						break;
					}
				}
			}
		}
		return $cache[ $type ];
	}

	/**
	 * Compute per-content metrics.
	 *
	 * @return array{nodes:array<int,array>,edges:array<int,array{0:int,1:int,2:int}>,terms:array<int,array>}
	 */
	public static function metrics() {
		if ( null !== self::$metrics ) {
			return self::$metrics;
		}
		$version = (int) get_option( 'doruva_lc_index_version', 0 );
		$cached  = get_transient( 'doruva_lc_metrics' );
		if ( is_array( $cached ) && isset( $cached['v'], $cached['data'] ) && $cached['v'] === $version ) {
			self::$metrics = $cached['data'];
			return self::$metrics;
		}
		global $wpdb;
		$t = Installer::tables();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT p.ID, p.post_title, p.post_type, p.post_status, p.post_modified_gmt, p.post_date_gmt, x.word_count FROM {$t['posts']} x INNER JOIN {$wpdb->posts} p ON p.ID = x.post_id" );

		$nodes = array();
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		foreach ( (array) $rows as $r ) {
			$nodes[ (int) $r->ID ] = array(
				'id'       => (int) $r->ID,
				'title'    => '' !== $r->post_title ? html_entity_decode( $r->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : __( '(no title)', 'doruva-linkchecker' ),
				'type'     => $r->post_type,
				'modified' => $r->post_modified_gmt,
				'words'    => (int) $r->word_count,
				'in'       => 0,
				'out'      => 0,
				'ext'      => 0,
				'broken'   => 0,
				'terms'    => array(),
				'front'    => $front === (int) $r->ID,
			);
		}

		// Internal edges between content.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$edge_rows = $wpdb->get_results( "SELECT source_id, target_id, COUNT(*) AS c FROM {$t['links']} WHERE source_type = 'post' AND link_type = 'internal' AND target_kind = 'post' AND target_id <> source_id GROUP BY source_id, target_id", ARRAY_N );
		$edges     = array();
		foreach ( (array) $edge_rows as $e ) {
			$s = (int) $e[0];
			$d = (int) $e[1];
			if ( isset( $nodes[ $s ], $nodes[ $d ] ) ) {
				$edges[] = array( $s, $d, (int) $e[2] );
				++$nodes[ $s ]['out'];
				++$nodes[ $d ]['in'];
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ext = $wpdb->get_results( "SELECT source_id, COUNT(*) FROM {$t['links']} WHERE source_type = 'post' AND link_type = 'external' GROUP BY source_id", ARRAY_N );
		foreach ( (array) $ext as $e ) {
			if ( isset( $nodes[ (int) $e[0] ] ) ) {
				$nodes[ (int) $e[0] ]['ext'] = (int) $e[1];
			}
		}
		$problems = "'" . implode( "','", Checker::problem_statuses() ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$br = $wpdb->get_results( "SELECT l.source_id, COUNT(*) FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE l.source_type = 'post' AND u.dismissed = 0 AND u.status IN ({$problems}) GROUP BY l.source_id", ARRAY_N );
		foreach ( (array) $br as $e ) {
			if ( isset( $nodes[ (int) $e[0] ] ) ) {
				$nodes[ (int) $e[0] ]['broken'] = (int) $e[1];
			}
		}

		// Primary terms.
		$terms  = array();
		$by_tax = array();
		foreach ( $nodes as $id => $n ) {
			$tax = self::primary_taxonomy( $n['type'] );
			if ( $tax ) {
				$by_tax[ $tax ][] = $id;
			}
		}
		foreach ( $by_tax as $tax => $ids ) {
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$objs = wp_get_object_terms(
					$chunk,
					$tax,
					array(
						'fields'                 => 'all_with_object_id',
						'update_term_meta_cache' => false,
					)
				);
				if ( is_wp_error( $objs ) ) {
					continue;
				}
				foreach ( $objs as $term ) {
					$nodes[ (int) $term->object_id ]['terms'][] = (int) $term->term_id;
					if ( ! isset( $terms[ $term->term_id ] ) ) {
						$terms[ $term->term_id ] = array(
							'id'   => (int) $term->term_id,
							'name' => html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
							'tax'  => $tax,
						);
					}
				}
			}
		}

		$weak = (int) Settings::get( 'weak_max' );
		foreach ( $nodes as $id => $n ) {
			$nodes[ $id ]['status'] = self::status_for( $n, $weak );
		}

		self::$metrics = array(
			'nodes' => $nodes,
			'edges' => $edges,
			'terms' => $terms,
		);
		set_transient(
			'doruva_lc_metrics',
			array(
				'v'    => $version,
				'data' => self::$metrics,
			),
			DAY_IN_SECONDS
		);
		return self::$metrics;
	}

	/**
	 * Health status for a node.
	 *
	 * @param array $n    Node.
	 * @param int   $weak Weak threshold.
	 * @return string orphan|deadend|weak|healthy
	 */
	public static function status_for( array $n, $weak ) {
		if ( 0 === $n['in'] && empty( $n['front'] ) ) {
			return 'orphan';
		}
		if ( 0 === $n['out'] ) {
			return 'deadend';
		}
		if ( $n['in'] <= $weak && empty( $n['front'] ) ) {
			return 'weak';
		}
		return 'healthy';
	}

	/**
	 * Overview statistics.
	 *
	 * @return array
	 */
	public static function stats() {
		global $wpdb;
		$t     = Installer::tables();
		$m     = self::metrics();
		$nodes = $m['nodes'];
		$n     = count( $nodes );
		$c     = array(
			'orphan'  => 0,
			'deadend' => 0,
			'weak'    => 0,
			'healthy' => 0,
		);
		$in    = 0;
		$out   = 0;
		foreach ( $nodes as $node ) {
			++$c[ $node['status'] ];
			$in  += $node['in'];
			$out += $node['out'];
		}
		$problems = "'" . implode( "','", Checker::problem_statuses() ) . "'";
		$totals = $wpdb->get_results( "SELECT link_type, COUNT(*) AS c FROM {$t['links']} GROUP BY link_type", OBJECT_K );
		$broken = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE u.dismissed = 0 AND u.status IN ({$problems})" );
		$b_urls = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT u.id) FROM {$t['urls']} u INNER JOIN {$t['links']} l ON u.id = l.url_id WHERE u.dismissed = 0 AND u.status IN ({$problems})" );
		$redir  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE u.dismissed = 0 AND u.status = 'redirect'" );
		$unchk  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT u.id) FROM {$t['urls']} u INNER JOIN {$t['links']} l ON u.id = l.url_id WHERE u.status = 'unchecked'" );
		$by_st  = $wpdb->get_results( "SELECT u.status, COUNT(*) AS c FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE u.dismissed = 0 GROUP BY u.status", OBJECT_K );

		$total_links = 0;
		$types       = array();
		foreach ( (array) $totals as $type => $row ) {
			$types[ $type ] = (int) $row->c;
			$total_links   += (int) $row->c;
		}
		$statuses = array();
		foreach ( (array) $by_st as $st => $row ) {
			$statuses[ $st ] = (int) $row->c;
		}

		$avg_in  = $n ? $in / $n : 0;
		$avg_out = $n ? $out / $n : 0;
		$score   = null;
		$parts   = array();
		if ( $n ) {
			$parts = array(
				'orphans'  => round( 45 * $c['orphan'] / $n, 1 ),
				'deadends' => round( 20 * $c['deadend'] / $n, 1 ),
				'weak'     => round( 10 * $c['weak'] / $n, 1 ),
				'broken'   => round( min( 15, 150 * $broken / max( 1, $total_links ) ), 1 ),
				'density'  => round( $avg_in < 2 ? ( 2 - $avg_in ) * 5 : 0, 1 ),
			);
			$score = (int) max( 0, min( 100, round( 100 - array_sum( $parts ) ) ) );
		}
		/**
		 * Filter the link health score.
		 *
		 * @param int|null $score Score 0-100.
		 * @param array    $parts Penalties.
		 */
		$score = apply_filters( 'doruva_lc_health_score', $score, $parts );

		$top = $nodes;
		uasort(
			$top,
			static function ( $a, $b ) {
				return $b['in'] - $a['in'];
			}
		);
		$top_list = array();
		foreach ( array_slice( $top, 0, 8, true ) as $node ) {
			if ( $node['in'] > 0 ) {
				$top_list[] = self::node_public( $node );
			}
		}
		$orph = array();
		foreach ( $nodes as $node ) {
			if ( 'orphan' === $node['status'] ) {
				$orph[] = self::node_public( $node );
				if ( count( $orph ) >= 8 ) {
					break;
				}
			}
		}

		$by_type = array();
		foreach ( $nodes as $node ) {
			if ( ! isset( $by_type[ $node['type'] ] ) ) {
				$by_type[ $node['type'] ] = array(
					'total'  => 0,
					'orphan' => 0,
				);
			}
			++$by_type[ $node['type'] ]['total'];
			if ( 'orphan' === $node['status'] ) {
				++$by_type[ $node['type'] ]['orphan'];
			}
		}

		return array(
			'total'          => $n,
			'counts'         => $c,
			'avg_in'         => round( $avg_in, 2 ),
			'avg_out'        => round( $avg_out, 2 ),
			'links'          => $total_links,
			'link_types'     => $types,
			'internal_edges' => count( $m['edges'] ),
			'broken'         => $broken,
			'broken_urls'    => $b_urls,
			'redirects'      => $redir,
			'unchecked'      => $unchk,
			'statuses'       => $statuses,
			'score'          => $score,
			'score_parts'    => $parts,
			'top'            => $top_list,
			'orphans'        => $orph,
			'by_type'        => $by_type,
			'scan'           => Scanner::state(),
			'external_on'    => (bool) Settings::get( 'check_external' ),
		);
	}

	/**
	 * Public representation of a node.
	 *
	 * @param array $node Node.
	 * @return array
	 */
	public static function node_public( array $node ) {
		return array(
			'id'     => $node['id'],
			'title'  => $node['title'],
			'type'   => $node['type'],
			'in'     => $node['in'],
			'out'    => $node['out'],
			'ext'    => $node['ext'],
			'broken' => $node['broken'],
			'words'  => $node['words'],
			'status' => $node['status'],
			'edit'   => self::edit_link( $node['id'] ),
			'view'   => (string) get_permalink( $node['id'] ),
		);
	}

	/**
	 * Edit link without HTML encoding.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	public static function edit_link( $id ) {
		$link = get_edit_post_link( $id, 'raw' );
		return $link ? $link : '';
	}

	/**
	 * Content table rows.
	 *
	 * @param array $args Filters.
	 * @return array
	 */
	public static function content( array $args ) {
		$m     = self::metrics();
		$rows  = array();
		$s     = isset( $args['search'] ) ? Text::fold( Text::lower( $args['search'] ) ) : '';
		$type  = isset( $args['type'] ) ? $args['type'] : '';
		$st    = isset( $args['status'] ) ? $args['status'] : '';
		$term  = isset( $args['term'] ) ? (int) $args['term'] : 0;
		$types = array();
		foreach ( $m['nodes'] as $node ) {
			$types[ $node['type'] ] = true;
			if ( $type && $node['type'] !== $type ) {
				continue;
			}
			if ( $st && $node['status'] !== $st ) {
				continue;
			}
			if ( $term && ! in_array( $term, $node['terms'], true ) ) {
				continue;
			}
			if ( '' !== $s && false === strpos( Text::fold( Text::lower( $node['title'] ) ), $s ) ) {
				continue;
			}
			$rows[] = $node;
		}
		$orderby = isset( $args['orderby'] ) && in_array( $args['orderby'], array( 'title', 'in', 'out', 'ext', 'broken', 'words', 'type', 'modified', 'status' ), true ) ? $args['orderby'] : 'in';
		$desc    = ! isset( $args['order'] ) || 'asc' !== strtolower( $args['order'] );
		$rank    = array(
			'orphan'  => 0,
			'deadend' => 1,
			'weak'    => 2,
			'healthy' => 3,
		);
		usort(
			$rows,
			static function ( $a, $b ) use ( $orderby, $desc, $rank ) {
				if ( 'status' === $orderby ) {
					$r = $rank[ $a['status'] ] - $rank[ $b['status'] ];
				} elseif ( in_array( $orderby, array( 'title', 'type', 'modified' ), true ) ) {
					$r = strnatcasecmp( (string) $a[ $orderby ], (string) $b[ $orderby ] );
				} else {
					$r = $a[ $orderby ] - $b[ $orderby ];
				}
				if ( 0 === $r ) {
					$r = $a['id'] - $b['id'];
				}
				return $desc ? -$r : $r;
			}
		);
		$total    = count( $rows );
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 500, (int) $args['per_page'] ) ) : 25;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$slice    = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
		$out      = array();
		foreach ( $slice as $node ) {
			$item             = self::node_public( $node );
			$item['modified'] = $node['modified'];
			$item['terms']    = array();
			foreach ( $node['terms'] as $tid ) {
				if ( isset( $m['terms'][ $tid ] ) ) {
					$item['terms'][] = $m['terms'][ $tid ]['name'];
				}
			}
			$out[] = $item;
		}
		return array(
			'items' => $out,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
			'page'  => $page,
		);
	}

	/**
	 * All rows for export.
	 *
	 * @return array
	 */
	public static function content_all() {
		$res = self::content(
			array(
				'per_page' => 500,
				'page'     => 1,
				'orderby'  => 'in',
			)
		);
		$all = $res['items'];
		for ( $p = 2; $p <= $res['pages']; $p++ ) {
			$more = self::content(
				array(
					'per_page' => 500,
					'page'     => $p,
					'orderby'  => 'in',
				)
			);
			$all  = array_merge( $all, $more['items'] );
		}
		return $all;
	}

	/**
	 * Graph data for the link map.
	 *
	 * @return array
	 */
	public static function graph() {
		$m     = self::metrics();
		$nodes = array();
		$index = array();
		$i     = 0;
		foreach ( $m['nodes'] as $node ) {
			$index[ $node['id'] ] = $i++;
			$nodes[]              = array(
				$node['id'],
				$node['title'],
				$node['type'],
				$node['in'],
				$node['out'],
				$node['status'],
				$node['terms'] ? $node['terms'][0] : 0,
				$node['broken'],
				$node['words'],
			);
		}
		$edges = array();
		foreach ( $m['edges'] as $e ) {
			$edges[] = array( $index[ $e[0] ], $index[ $e[1] ], $e[2] );
		}
		$types = array();
		foreach ( array_unique( wp_list_pluck( $m['nodes'], 'type' ) ) as $type ) {
			$obj            = get_post_type_object( $type );
			$types[ $type ] = $obj ? $obj->labels->singular_name : $type;
		}
		return array(
			'nodes' => $nodes,
			'edges' => $edges,
			'terms' => array_values( $m['terms'] ),
			'types' => $types,
		);
	}

	/**
	 * Detail of a single post.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function post_detail( $post_id ) {
		global $wpdb;
		$t    = Installer::tables();
		$post = get_post( $post_id );
		if ( ! $post ) {
			return null;
		}
		$m    = self::metrics();
		$node = isset( $m['nodes'][ $post_id ] ) ? $m['nodes'][ $post_id ] : null;

		$inbound  = $wpdb->get_results( $wpdb->prepare( "SELECT l.source_id, l.anchor FROM {$t['links']} l WHERE l.source_type = 'post' AND l.link_type = 'internal' AND l.target_kind = 'post' AND l.target_id = %d AND l.source_id <> %d ORDER BY l.source_id", $post_id, $post_id ) );
		$outbound = $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.url_id, l.href, l.anchor, l.rel, l.link_type, l.target_id, l.target_kind, u.url, u.status, u.http_code, u.final_url, u.error, u.dismissed FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE l.source_type = 'post' AND l.source_id = %d ORDER BY l.field, l.position", $post_id ) );

		$in_list = array();
		foreach ( (array) $inbound as $r ) {
			$sid = (int) $r->source_id;
			if ( ! isset( $m['nodes'][ $sid ] ) ) {
				continue;
			}
			if ( ! isset( $in_list[ $sid ] ) ) {
				$in_list[ $sid ] = array(
					'id'      => $sid,
					'title'   => $m['nodes'][ $sid ]['title'],
					'anchors' => array(),
					'edit'    => self::edit_link( $sid ),
				);
			}
			$in_list[ $sid ]['anchors'][] = $r->anchor;
		}
		$out_list = array();
		foreach ( (array) $outbound as $r ) {
			$item = array(
				'url_id' => (int) $r->url_id,
				'href'   => $r->href,
				'url'    => $r->url,
				'anchor' => $r->anchor,
				'rel'    => $r->rel,
				'type'   => $r->link_type,
				'status' => $r->dismissed ? 'ok' : $r->status,
				'code'   => (int) $r->http_code,
				'final'  => $r->final_url,
				'error'  => $r->error,
				'target' => 0,
				'title'  => '',
			);
			if ( 'post' === $r->target_kind && (int) $r->target_id && 'internal' === $r->link_type ) {
				$item['target'] = (int) $r->target_id;
				$item['title']  = isset( $m['nodes'][ (int) $r->target_id ] ) ? $m['nodes'][ (int) $r->target_id ]['title'] : get_the_title( (int) $r->target_id );
			}
			$out_list[] = $item;
		}

		$pub = $node ? self::node_public( $node ) : array(
			'id'     => (int) $post->ID,
			'title'  => get_the_title( $post ),
			'type'   => $post->post_type,
			'in'     => count( $in_list ),
			'out'    => 0,
			'ext'    => 0,
			'broken' => 0,
			'words'  => 0,
			'status' => '',
			'edit'   => self::edit_link( $post->ID ),
			'view'   => (string) get_permalink( $post ),
		);
		$pub['indexed']  = (bool) $node;
		$pub['inbound']  = array_values( $in_list );
		$pub['outbound'] = $out_list;
		$pub['terms']    = array();
		if ( $node ) {
			foreach ( $node['terms'] as $tid ) {
				if ( isset( $m['terms'][ $tid ] ) ) {
					$pub['terms'][] = $m['terms'][ $tid ]['name'];
				}
			}
		}
		return $pub;
	}

	/**
	 * Link (URL) list for the broken links screen.
	 *
	 * @param array $args Filters.
	 * @return array
	 */
	public static function links( array $args ) {
		global $wpdb;
		$t     = Installer::tables();
		$view  = isset( $args['view'] ) ? $args['view'] : 'problems';
		$where = array( '1=1' );
		switch ( $view ) {
			case 'problems':
				$where[] = "u.dismissed = 0 AND u.status IN ('" . implode( "','", Checker::problem_statuses() ) . "')";
				break;
			case 'redirect':
				$where[] = "u.dismissed = 0 AND u.status = 'redirect'";
				break;
			case 'dismissed':
				$where[] = 'u.dismissed = 1';
				break;
			case 'unchecked':
				$where[] = "u.status = 'unchecked'";
				break;
			case 'ok':
				$where[] = "u.status = 'ok' AND u.dismissed = 0";
				break;
		}
		if ( ! empty( $args['scope'] ) && in_array( $args['scope'], array( 'internal', 'external' ), true ) ) {
			$where[] = 'internal' === $args['scope'] ? 'u.is_internal = 1' : 'u.is_internal = 0';
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'broken', 'timeout', 'dns', 'ssl', 'redirect', 'ok', 'unchecked', 'skipped' ), true ) ) {
			$where[] = $wpdb->prepare( 'u.status = %s', $args['status'] );
		}
		if ( ! empty( $args['source'] ) ) {
			$where[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM %i l3 WHERE l3.url_id = u.id AND l3.source_type = 'post' AND l3.source_id = %d)", $t['links'], (int) $args['source'] );
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = $wpdb->prepare( '(u.url LIKE %s OR EXISTS (SELECT 1 FROM %i l2 WHERE l2.url_id = u.id AND l2.anchor LIKE %s))', $like, $t['links'], $like );
		}
		$where_sql = implode( ' AND ', $where );
		$orderby   = isset( $args['orderby'] ) ? $args['orderby'] : 'status';
		$order_map = array(
			'url'     => 'u.url',
			'status'  => 'u.status',
			'code'    => 'u.http_code',
			'count'   => 'cnt',
			'checked' => 'u.last_checked',
		);
		$order_sql = isset( $order_map[ $orderby ] ) ? $order_map[ $orderby ] : 'u.status';
		$dir       = ( isset( $args['order'] ) && 'desc' === strtolower( $args['order'] ) ) ? 'DESC' : 'ASC';
		$per_page  = isset( $args['per_page'] ) ? max( 1, min( 200, (int) $args['per_page'] ) ) : 25;
		$page      = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset    = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE {$where_sql} AND EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id)" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.*, (SELECT COUNT(*) FROM {$t['links']} l WHERE l.url_id = u.id) AS cnt FROM {$t['urls']} u WHERE {$where_sql} AND EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id) ORDER BY {$order_sql} {$dir}, u.id ASC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			)
		);

		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::url_item( $r );
		}

		// View counts.
		$exists = "EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id)";
		$counts = array(
			'problems'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE u.dismissed = 0 AND u.status IN ('broken','timeout','dns','ssl') AND {$exists}" ),
			'redirect'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE u.dismissed = 0 AND u.status = 'redirect' AND {$exists}" ),
			'unchecked' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE u.status = 'unchecked' AND {$exists}" ),
			'dismissed' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE u.dismissed = 1 AND {$exists}" ),
			'all'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE {$exists}" ),
		);

		return array(
			'items'  => $items,
			'total'  => $total,
			'pages'  => (int) ceil( $total / $per_page ),
			'page'   => $page,
			'counts' => $counts,
		);
	}

	/**
	 * Build a URL list item with occurrences and fix suggestion.
	 *
	 * @param object $r URL row.
	 * @return array
	 */
	public static function url_item( $r ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$occ  = $wpdb->get_results( $wpdb->prepare( "SELECT source_id, source_type, field, anchor, rel, target_id, target_kind, href FROM {$t['links']} WHERE url_id = %d ORDER BY source_id LIMIT 20", $r->id ) );
		$srcs = array();
		$nf   = true;
		foreach ( (array) $occ as $o ) {
			$srcs[] = self::source_info( $o );
			if ( false === strpos( (string) $o->rel, 'nofollow' ) ) {
				$nf = false;
			}
		}
		$item = array(
			'id'          => (int) $r->id,
			'url'         => $r->url,
			'internal'    => (bool) $r->is_internal,
			'status'      => $r->status,
			'code'        => (int) $r->http_code,
			'final'       => $r->final_url,
			'error'       => $r->error,
			'dismissed'   => (bool) $r->dismissed,
			'checked'     => $r->last_checked ? mysql2date( 'c', $r->last_checked . ' +0000', false ) : '',
			'count'       => isset( $r->cnt ) ? (int) $r->cnt : count( $srcs ),
			'sources'     => $srcs,
			'nofollow'    => $nf && $srcs,
			'suggestion'  => null,
			'target_note' => '',
		);
		if ( $r->is_internal && in_array( $r->status, array( 'broken', 'redirect' ), true ) ) {
			$anchor             = $occ ? $occ[0]->anchor : '';
			$target             = $occ ? (int) $occ[0]->target_id : 0;
			$item['suggestion'] = 'redirect' === $r->status && $r->final_url ? self::suggestion_from_url( $r->final_url ) : Suggestions::fix_target( $r->url, $anchor, $target );
		}
		return $item;
	}

	/**
	 * Suggestion object for a final URL.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private static function suggestion_from_url( $url ) {
		$id = url_to_postid( $url );
		return array(
			'id'    => (int) $id,
			'title' => $id ? get_the_title( $id ) : $url,
			'url'   => $url,
			'score' => 100,
		);
	}

	/**
	 * Describe a link source.
	 *
	 * @param object $o Link row.
	 * @return array
	 */
	public static function source_info( $o ) {
		$id    = (int) $o->source_id;
		$title = '';
		$edit  = '';
		switch ( $o->source_type ) {
			case 'post':
			case 'template':
				$title = get_the_title( $id );
				$edit  = self::edit_link( $id );
				if ( 'template' === $o->source_type ) {
					/* translators: %s: template part title */
					$title = sprintf( __( 'Template: %s', 'doruva-linkchecker' ), $title );
					$edit  = admin_url( 'site-editor.php' );
				}
				break;
			case 'menu':
				$menu = wp_get_nav_menu_object( $id );
				/* translators: %s: menu name */
				$title = sprintf( __( 'Menu: %s', 'doruva-linkchecker' ), $menu ? $menu->name : $id );
				$edit  = admin_url( 'nav-menus.php?action=edit&menu=' . $id );
				break;
			case 'widget':
				/* translators: %s: widget ID */
				$title = sprintf( __( 'Widget: %s', 'doruva-linkchecker' ), $o->field );
				$edit  = admin_url( 'widgets.php' );
				break;
		}
		return array(
			'id'     => $id,
			'type'   => $o->source_type,
			'field'  => $o->field,
			'title'  => '' !== $title ? html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : __( '(no title)', 'doruva-linkchecker' ),
			'anchor' => $o->anchor,
			'rel'    => $o->rel,
			'edit'   => $edit,
			'href'   => $o->href,
		);
	}

	/**
	 * Anchor text report.
	 *
	 * @return array
	 */
	public static function report_anchors() {
		global $wpdb;
		$t = Installer::tables();
		$m = self::metrics();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( "SELECT anchor, target_id FROM {$t['links']} WHERE source_type = 'post' AND link_type = 'internal' AND target_kind = 'post' AND target_id <> source_id" );
		$anchors = array();
		$targets = array();
		$generic = array_fill_keys( array( 'click here', 'here', 'read more', 'more', 'link', 'this', 'learn more', 'continue reading', 'buraya tiklayin', 'buraya tikla', 'tikla', 'tiklayin', 'devami', 'devamini oku', 'devamini okuyun', 'detaylar', 'detayli bilgi', 'incele', 'burada', 'bu yazi', 'bu link', 'link' ), true );
		foreach ( (array) $rows as $r ) {
			$tid = (int) $r->target_id;
			if ( ! isset( $m['nodes'][ $tid ] ) ) {
				continue;
			}
			$a = trim( Text::lower( $r->anchor ) );
			if ( '' === $a ) {
				$a = '(empty)';
			}
			if ( ! isset( $anchors[ $a ] ) ) {
				$anchors[ $a ] = array(
					'anchor'  => $a,
					'count'   => 0,
					'targets' => array(),
					'generic' => isset( $generic[ Text::fold( $a ) ] ) || '(empty)' === $a,
				);
			}
			++$anchors[ $a ]['count'];
			$anchors[ $a ]['targets'][ $tid ] = true;
			$targets[ $tid ][ $a ]            = isset( $targets[ $tid ][ $a ] ) ? $targets[ $tid ][ $a ] + 1 : 1;
		}
		foreach ( $anchors as $k => $a ) {
			$anchors[ $k ]['targets'] = count( $a['targets'] );
		}
		usort(
			$anchors,
			static function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);
		$over = array();
		foreach ( $targets as $tid => $dist ) {
			$total = array_sum( $dist );
			arsort( $dist );
			$top   = key( $dist );
			$share = $dist[ $top ] / $total;
			if ( $total >= 4 && $share >= 0.6 && count( $dist ) <= 2 ) {
				$over[] = array(
					'id'     => $tid,
					'title'  => $m['nodes'][ $tid ]['title'],
					'anchor' => $top,
					'share'  => round( $share * 100 ),
					'total'  => $total,
					'unique' => count( $dist ),
					'edit'   => self::edit_link( $tid ),
				);
			}
		}
		usort(
			$over,
			static function ( $a, $b ) {
				return $b['total'] - $a['total'];
			}
		);
		$ambiguous = array();
		foreach ( $anchors as $a ) {
			if ( $a['targets'] >= 3 && ! $a['generic'] ) {
				$ambiguous[] = $a;
			}
		}
		return array(
			'anchors'   => array_slice( $anchors, 0, 200 ),
			'over'      => array_slice( $over, 0, 100 ),
			'ambiguous' => array_slice( $ambiguous, 0, 50 ),
			'generic'   => array_values(
				array_filter(
					$anchors,
					static function ( $a ) {
						return $a['generic'];
					}
				)
			),
		);
	}

	/**
	 * External domains report.
	 *
	 * @return array
	 */
	public static function report_domains() {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT u.host, COUNT(*) AS links, COUNT(DISTINCT u.id) AS urls, COUNT(DISTINCT l.source_id) AS sources, SUM(CASE WHEN u.status IN ('broken','timeout','dns','ssl') AND u.dismissed = 0 THEN 1 ELSE 0 END) AS broken, SUM(CASE WHEN l.rel LIKE '%nofollow%' OR l.rel LIKE '%sponsored%' THEN 1 ELSE 0 END) AS nofollow FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE l.link_type = 'external' GROUP BY u.host ORDER BY links DESC LIMIT 200" );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'host'     => $r->host,
				'links'    => (int) $r->links,
				'urls'     => (int) $r->urls,
				'sources'  => (int) $r->sources,
				'broken'   => (int) $r->broken,
				'nofollow' => (int) $r->nofollow,
			);
		}
		return $out;
	}

	/**
	 * Links pointing to redirects.
	 *
	 * @return array
	 */
	public static function report_redirects() {
		$res = self::links(
			array(
				'view'     => 'redirect',
				'per_page' => 200,
				'orderby'  => 'count',
				'order'    => 'desc',
			)
		);
		return $res['items'];
	}
}
