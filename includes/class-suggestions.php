<?php
/**
 * Link suggestions engine.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Suggests internal links based on keyword, title and taxonomy overlap.
 */
class Suggestions {

	/**
	 * Loaded profiles.
	 *
	 * @var array|null
	 */
	private static $profiles = null;

	/**
	 * Store phrases compactly.
	 *
	 * @param array $phrases Phrases from Text::key_phrases().
	 * @return array
	 */
	public static function compact_phrases( array $phrases ) {
		$out = array();
		foreach ( array_slice( $phrases, 0, 14 ) as $p ) {
			$out[] = array( implode( ' ', $p['stems'] ), $p['label'], (int) $p['weight'] );
		}
		return $out;
	}

	/**
	 * Load token/phrase/term profiles of all indexed content.
	 *
	 * @return array
	 */
	public static function profiles() {
		if ( null !== self::$profiles ) {
			return self::$profiles;
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( "SELECT post_id, tokens, phrases FROM {$t['posts']}" );
		$m       = Repository::metrics();
		$profile = array();
		$df      = array();
		foreach ( (array) $rows as $r ) {
			$id = (int) $r->post_id;
			if ( ! isset( $m['nodes'][ $id ] ) ) {
				continue;
			}
			$tokens = json_decode( (string) $r->tokens, true );
			$tokens = is_array( $tokens ) ? $tokens : array();
			foreach ( $tokens as $tok => $unused ) {
				$df[ $tok ] = isset( $df[ $tok ] ) ? $df[ $tok ] + 1 : 1;
			}
			$phrases        = json_decode( (string) $r->phrases, true );
			$profile[ $id ] = array(
				'tokens'  => $tokens,
				'phrases' => is_array( $phrases ) ? $phrases : array(),
				'terms'   => array(),
			);
		}
		// All public terms (categories + tags) per post.
		$ids = array_keys( $profile );
		$tdf = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$objs = wp_get_object_terms(
				$chunk,
				array_values( get_taxonomies( array( 'public' => true ) ) ),
				array(
					'fields'                 => 'all_with_object_id',
					'update_term_meta_cache' => false,
				)
			);
			if ( is_wp_error( $objs ) ) {
				continue;
			}
			foreach ( $objs as $term ) {
				if ( 'post_format' === $term->taxonomy ) {
					continue;
				}
				$profile[ (int) $term->object_id ]['terms'][ (int) $term->term_id ] = $term->taxonomy;
				$tdf[ (int) $term->term_id ] = isset( $tdf[ (int) $term->term_id ] ) ? $tdf[ (int) $term->term_id ] + 1 : 1;
			}
		}
		self::$profiles = array(
			'posts' => $profile,
			'df'    => $df,
			'tdf'   => $tdf,
			'n'     => max( 1, count( $profile ) ),
		);
		return self::$profiles;
	}

	/**
	 * Score shared terms between two posts.
	 *
	 * @param array $a Profile A.
	 * @param array $b Profile B.
	 * @return float
	 */
	private static function term_score( array $a, array $b ) {
		$p     = self::profiles();
		$score = 0.0;
		foreach ( $a['terms'] as $tid => $tax ) {
			if ( isset( $b['terms'][ $tid ] ) ) {
				$share = $p['tdf'][ $tid ] / $p['n'];
				if ( $share > 0.5 ) {
					continue; // Site-wide terms carry no signal.
				}
				$score += ( 'category' === $tax ? 3 : 4 ) * ( 1 - $share );
			}
		}
		return $score;
	}

	/**
	 * Are all stems present in a token map?
	 *
	 * @param string[] $stems  Stems.
	 * @param array    $tokens Token map.
	 * @return bool
	 */
	private static function has_all( array $stems, array $tokens ) {
		$checked = 0;
		foreach ( $stems as $s ) {
			if ( strlen( $s ) < 3 ) {
				continue; // Short words are not stored in token maps; the regex check confirms them.
			}
			++$checked;
			if ( ! isset( $tokens[ $s ] ) ) {
				return false;
			}
		}
		return $checked > 0;
	}

	/**
	 * IDF weight of stems.
	 *
	 * @param string[] $stems Stems.
	 * @return float
	 */
	private static function idf( array $stems ) {
		$p   = self::profiles();
		$sum = 0.0;
		foreach ( $stems as $s ) {
			$df   = isset( $p['df'][ $s ] ) ? $p['df'][ $s ] : 1;
			$sum += log( 1 + $p['n'] / $df );
		}
		return $sum;
	}

	/**
	 * Single words that appear in many documents make poor anchors.
	 *
	 * @param string[] $stems Stems.
	 * @return bool
	 */
	private static function too_common( array $stems ) {
		if ( count( $stems ) > 1 ) {
			return false;
		}
		$p  = self::profiles();
		$df = isset( $p['df'][ $stems[0] ] ) ? $p['df'][ $stems[0] ] : 0;
		return $df > max( 3, 0.05 * $p['n'] );
	}

	/**
	 * Existing internal link pairs.
	 *
	 * @return array<string,bool>
	 */
	private static function existing_pairs() {
		$m     = Repository::metrics();
		$pairs = array();
		foreach ( $m['edges'] as $e ) {
			$pairs[ $e[0] . '>' . $e[1] ] = true;
		}
		return $pairs;
	}

	/**
	 * Suggestions for posts that should link TO the target.
	 *
	 * @param int $target_id Target post.
	 * @param int $limit     Limit.
	 * @return array
	 */
	public static function inbound( $target_id, $limit = 10 ) {
		$p = self::profiles();
		if ( ! isset( $p['posts'][ $target_id ] ) ) {
			return array();
		}
		$target  = $p['posts'][ $target_id ];
		$pairs   = self::existing_pairs();
		$phrases = $target['phrases'];
		$cands   = array();
		foreach ( $p['posts'] as $sid => $src ) {
			if ( $sid === $target_id || isset( $pairs[ $sid . '>' . $target_id ] ) ) {
				continue;
			}
			$best  = null;
			$score = 0.0;
			foreach ( $phrases as $ph ) {
				$stems = explode( ' ', $ph[0] );
				if ( ! self::too_common( $stems ) && self::has_all( $stems, $src['tokens'] ) ) {
					$s = $ph[2] / 10 + self::idf( $stems );
					if ( $s > $score ) {
						$score = $s;
						$best  = $ph;
					}
				}
			}
			$ts = self::term_score( $target, $src );
			if ( null === $best && $ts <= 0 ) {
				continue;
			}
			$cands[ $sid ] = array(
				'score'  => $score + $ts,
				'phrase' => $best,
				'terms'  => $ts,
			);
		}
		uasort(
			$cands,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return self::confirm( $cands, $target_id, $phrases, 'inbound', $limit );
	}

	/**
	 * Suggestions for posts the source should link to.
	 *
	 * @param int $source_id Source post.
	 * @param int $limit     Limit.
	 * @return array
	 */
	public static function outbound( $source_id, $limit = 10 ) {
		$p = self::profiles();
		if ( ! isset( $p['posts'][ $source_id ] ) ) {
			return array();
		}
		$src   = $p['posts'][ $source_id ];
		$pairs = self::existing_pairs();
		$m     = Repository::metrics();
		$cands = array();
		foreach ( $p['posts'] as $tid => $target ) {
			if ( $tid === $source_id || isset( $pairs[ $source_id . '>' . $tid ] ) ) {
				continue;
			}
			$best  = null;
			$score = 0.0;
			foreach ( $target['phrases'] as $ph ) {
				$stems = explode( ' ', $ph[0] );
				if ( ! self::too_common( $stems ) && self::has_all( $stems, $src['tokens'] ) ) {
					$s = $ph[2] / 10 + self::idf( $stems );
					if ( $s > $score ) {
						$score = $s;
						$best  = $ph;
					}
				}
			}
			if ( null === $best ) {
				continue;
			}
			$ts = self::term_score( $target, $src );
			// Boost targets that need inbound links.
			$boost = isset( $m['nodes'][ $tid ] ) && in_array( $m['nodes'][ $tid ]['status'], array( 'orphan', 'weak' ), true ) ? 2 : 0;

			$cands[ $tid ] = array(
				'score'  => $score + $ts + $boost,
				'phrase' => $best,
				'terms'  => $ts,
			);
		}
		uasort(
			$cands,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return self::confirm( $cands, $source_id, null, 'outbound', $limit );
	}

	/**
	 * Confirm candidates by locating the phrase in actual content.
	 *
	 * @param array      $cands     Candidates keyed by the other post ID.
	 * @param int        $anchor_id The fixed post (target for inbound, source for outbound).
	 * @param array|null $phrases   Phrases of the target (inbound) or null (outbound).
	 * @param string     $dir       inbound|outbound.
	 * @param int        $limit     Limit.
	 * @return array
	 */
	private static function confirm( array $cands, $anchor_id, $phrases, $dir, $limit ) {
		$p       = self::profiles();
		$m       = Repository::metrics();
		$out     = array();
		$related = array();
		$checked = 0;
		$used    = array();
		foreach ( $cands as $other_id => $cand ) {
			if ( count( $out ) >= $limit || $checked >= 40 ) {
				break;
			}
			$source_id = 'inbound' === $dir ? $other_id : $anchor_id;
			$target_id = 'inbound' === $dir ? $anchor_id : $other_id;
			$list      = 'inbound' === $dir ? $phrases : $p['posts'][ $other_id ]['phrases'];
			$found     = null;
			if ( null !== $cand['phrase'] ) {
				++$checked;
				$content = (string) get_post_field( 'post_content', $source_id, 'raw' );
				foreach ( $list as $ph ) {
					$stems = explode( ' ', $ph[0] );
					if ( self::too_common( $stems ) || ! self::has_all( $stems, $p['posts'][ $source_id ]['tokens'] ) ) {
						continue;
					}
					$hits = Link_Editor::find_phrase( $content, $stems, 1 );
					if ( $hits && 'outbound' === $dir && isset( $used[ $hits[0]['offset'] ] ) ) {
						continue; // This spot is already suggested for another target.
					}
					if ( $hits ) {
						$used[ $hits[0]['offset'] ] = true;
						$found = array(
							'stems'      => $stems,
							'label'      => $ph[1],
							'text'       => $hits[0]['text'],
							'occurrence' => $hits[0]['occurrence'],
							'sentence'   => $hits[0]['sentence'],
						);
						break;
					}
				}
			}
			$item = array(
				'source'     => self::brief( $source_id, $m ),
				'target'     => self::brief( $target_id, $m ),
				'score'      => round( $cand['score'], 1 ),
				'shared'     => $cand['terms'] > 0,
				'match'      => $found,
				'insertable' => null !== $found,
			);
			if ( $found ) {
				$out[] = $item;
			} elseif ( $cand['terms'] > 0 && count( $related ) < 5 ) {
				$related[] = $item;
			}
		}
		/**
		 * Filter link suggestions (extension point for AI add-ons).
		 *
		 * @param array  $out       Suggestions.
		 * @param int    $anchor_id Post ID.
		 * @param string $dir       inbound|outbound.
		 */
		$out = (array) apply_filters( 'doruva_lc_suggestions', $out, $anchor_id, $dir );
		return array(
			'items'   => array_values( $out ),
			'related' => $related,
		);
	}

	/**
	 * Brief post info.
	 *
	 * @param int   $id Post ID.
	 * @param array $m  Metrics.
	 * @return array
	 */
	private static function brief( $id, array $m ) {
		$node = isset( $m['nodes'][ $id ] ) ? $m['nodes'][ $id ] : null;
		return array(
			'id'     => (int) $id,
			'title'  => $node ? $node['title'] : get_the_title( $id ),
			'status' => $node ? $node['status'] : '',
			'in'     => $node ? $node['in'] : 0,
			'edit'   => Repository::edit_link( $id ),
			'view'   => (string) get_permalink( $id ),
		);
	}

	/**
	 * Suggest a replacement target for a broken internal URL.
	 *
	 * @param string $url       Broken URL.
	 * @param string $anchor    Anchor text.
	 * @param int    $target_id Resolved (unpublished) target ID, if any.
	 * @return array|null
	 */
	public static function fix_target( $url, $anchor, $target_id = 0 ) {
		static $slugs = null;
		$m = Repository::metrics();
		if ( null === $slugs ) {
			$slugs = array();
			$ids   = array_keys( $m['nodes'] );
			global $wpdb;
			// Only the slugs are needed; avoid loading full post objects on large sites.
			foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
				$in   = implode( ',', $chunk );
				$rows = $wpdb->get_results( "SELECT ID, post_name FROM {$wpdb->posts} WHERE ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				$names = array();
				foreach ( (array) $rows as $row ) {
					$names[ (int) $row->ID ] = $row->post_name;
				}
				foreach ( $chunk as $id ) {
					if ( isset( $names[ $id ] ) ) {
						$slugs[ $id ] = Text::fold( Text::lower( rawurldecode( $names[ $id ] ) ) );
					}
				}
			}
		}
		$want = '';
		if ( $target_id ) {
			$t = get_post( $target_id );
			if ( $t ) {
				$want = preg_replace( '/__trashed$/', '', $t->post_name );
			}
		}
		if ( '' === $want ) {
			$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
			$segs = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
			$want = $segs ? end( $segs ) : '';
		}
		$want  = Text::fold( Text::lower( rawurldecode( (string) $want ) ) );
		$a_st  = array_unique( Text::stems( (string) $anchor ) );
		$best  = null;
		$score = 0.0;
		foreach ( $slugs as $id => $slug ) {
			if ( (int) $id === (int) $target_id ) {
				continue;
			}
			$s = 0.0;
			if ( '' !== $want && strlen( $want ) > 2 ) {
				similar_text( $want, $slug, $pct );
				$s = $pct;
			}
			if ( $a_st ) {
				$t_st = array_unique( Text::stems( $m['nodes'][ $id ]['title'] ) );
				$inter = count( array_intersect( $a_st, $t_st ) );
				$union = count( array_unique( array_merge( $a_st, $t_st ) ) );
				if ( $union ) {
					$s = max( $s, 100 * $inter / $union );
				}
			}
			if ( $s > $score ) {
				$score = $s;
				$best  = $id;
			}
		}
		if ( ! $best || $score < 60 ) {
			return null;
		}
		return array(
			'id'    => (int) $best,
			'title' => $m['nodes'][ $best ]['title'],
			'url'   => (string) get_permalink( $best ),
			'score' => (int) round( $score ),
		);
	}
}
