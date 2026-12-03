<?php
/**
 * Safe content edits: insert link, replace URL, unlink, nofollow, undo.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Edits links inside post content in a block-safe way.
 */
class Link_Editor {

	const UNDO_META = '_doruva_lc_undo';

	/**
	 * Tags whose text must never be wrapped in a new link.
	 *
	 * @var string[]
	 */
	private static $forbidden = array( 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'script', 'style', 'button', 'figcaption', 'textarea', 'select', 'label', 'kbd', 'sup', 'sub', 'title', 'svg' );

	/**
	 * Blocks whose rich text can safely receive inline links.
	 *
	 * @var string[]
	 */
	private static $text_blocks = array( 'paragraph', 'list', 'list-item', 'quote', 'table', 'freeform', 'details', 'verse' );

	/**
	 * Split HTML into linkable text segments.
	 *
	 * @param string $html HTML.
	 * @return array{segments:array<int,array{offset:int,text:string,plain_offset:int}>,plain:string}
	 */
	public static function segments( $html ) {
		$parts      = preg_split( '/(<!--.*?-->|<[^>]*>)/s', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE );
		$depth      = 0;
		$blocks     = array();
		$segments   = array();
		$plain      = '';
		$has_blocks = false !== strpos( (string) $html, '<!-- wp:' );
		foreach ( (array) $parts as $part ) {
			list( $str, $offset ) = $part;
			if ( '' === $str ) {
				continue;
			}
			if ( 0 === strpos( $str, '<!--' ) ) {
				if ( preg_match( '#^<!--\s+(/)?wp:([a-z0-9/_-]+)(.*?)(/)?-->$#s', $str, $m ) ) {
					$name = preg_replace( '#^core/#', '', $m[2] );
					if ( '/' === $m[1] ) {
						array_pop( $blocks );
					} elseif ( empty( $m[4] ) ) {
						$blocks[] = $name;
					}
					$plain .= "\n";
				}
				continue;
			}
			if ( '<' === $str[0] ) {
				if ( preg_match( '#^<(/)?([a-z][a-z0-9]*)\b#i', $str, $m ) ) {
					$tag = strtolower( $m[2] );
					if ( in_array( $tag, self::$forbidden, true ) && '/' !== substr( $str, -2, 1 ) ) {
						$depth += '/' === $m[1] ? -1 : 1;
						$depth  = max( 0, $depth );
					}
					if ( preg_match( '#^(p|li|div|br|h[1-6]|blockquote|td|th|tr|ul|ol|figure|section)$#', $tag ) ) {
						$plain .= "\n";
					}
				}
				continue;
			}
			$text = html_entity_decode( $str, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$ok   = 0 === $depth;
			if ( $ok && $has_blocks ) {
				$current = $blocks ? end( $blocks ) : 'freeform';
				$ok      = in_array( $current, self::$text_blocks, true );
			}
			if ( $ok && '' !== trim( $str ) ) {
				$segments[] = array(
					'offset'       => $offset,
					'text'         => $str,
					'plain_offset' => strlen( $plain ),
				);
			}
			$plain .= $text;
		}
		return array(
			'segments' => $segments,
			'plain'    => $plain,
		);
	}

	/**
	 * Find occurrences of a stem phrase in linkable text.
	 *
	 * @param string   $html  HTML.
	 * @param string[] $stems Folded stems.
	 * @param int      $max   Max matches.
	 * @return array<int,array{offset:int,length:int,text:string,occurrence:int,sentence:string}>
	 */
	public static function find_phrase( $html, array $stems, $max = 1 ) {
		$re    = Text::phrase_regex( $stems );
		$data  = self::segments( $html );
		$found = array();
		$occ   = 0;
		foreach ( $data['segments'] as $seg ) {
			// Work on raw segment text; entities are rare inside words, decode-free match keeps offsets exact.
			if ( ! preg_match_all( $re, $seg['text'], $mm, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $mm[0] as $match ) {
				$found[] = array(
					'offset'     => $seg['offset'] + $match[1],
					'length'     => strlen( $match[0] ),
					'text'       => $match[0],
					'occurrence' => $occ,
					'sentence'   => self::sentence( $data['plain'], $seg['plain_offset'] + $match[1], strlen( $match[0] ) ),
				);
				++$occ;
				if ( count( $found ) >= $max ) {
					return $found;
				}
			}
		}
		return $found;
	}

	/**
	 * Extract the sentence around a position of plain text.
	 *
	 * @param string $plain Plain text.
	 * @param int    $pos   Byte position (approximate).
	 * @param int    $len   Match length.
	 * @return string Sentence with the match wrapped in [[ ]].
	 */
	private static function sentence( $plain, $pos, $len ) {
		$pos   = min( max( 0, $pos ), strlen( $plain ) );
		$start = 0;
		for ( $i = $pos - 1; $i >= 0; $i-- ) {
			$ch = $plain[ $i ];
			if ( "\n" === $ch || ( ( '.' === $ch || '!' === $ch || '?' === $ch ) && isset( $plain[ $i + 1 ] ) && ' ' === $plain[ $i + 1 ] ) ) {
				$start = $i + 1;
				break;
			}
		}
		$end = strlen( $plain );
		for ( $i = $pos + $len; $i < strlen( $plain ); $i++ ) {
			$ch = $plain[ $i ];
			if ( "\n" === $ch ) {
				$end = $i;
				break;
			}
			if ( '.' === $ch || '!' === $ch || '?' === $ch ) {
				$end = $i + 1;
				break;
			}
		}
		$before = trim( substr( $plain, $start, $pos - $start ) );
		$match  = substr( $plain, $pos, $len );
		$after  = rtrim( substr( $plain, $pos + $len, $end - $pos - $len ) );
		if ( strlen( $before ) > 160 ) {
			$before = '…' . ltrim( substr( $before, -160 ) );
			$before = preg_replace( '/^…[^\s]*\s/u', '… ', $before );
		}
		if ( strlen( $after ) > 160 ) {
			$after = substr( $after, 0, 160 );
			$after = preg_replace( '/\s[^\s]*$/u', '', $after ) . '…';
		}
		$out = $before . ( '' !== $before ? ' ' : '' ) . '[[' . $match . ']]' . $after;
		return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $out, 'UTF-8', 'UTF-8' ) : $out;
	}

	/**
	 * Insert a link to $target_id around the given phrase occurrence in $source_id.
	 *
	 * @param int      $source_id  Source post.
	 * @param int      $target_id  Target post.
	 * @param string[] $stems      Phrase stems.
	 * @param int      $occurrence Occurrence index.
	 * @param string   $expected   Expected matched text.
	 * @return array|\WP_Error { undo, content }
	 */
	public static function insert_link( $source_id, $target_id, array $stems, $occurrence, $expected = '' ) {
		$source = get_post( $source_id );
		$target = get_post( $target_id );
		if ( ! $source || ! $target || 'publish' !== $target->post_status ) {
			return new \WP_Error( 'doruva_lc_invalid', __( 'The source or target content no longer exists or is not published.', 'doruva-linkchecker' ) );
		}
		$html    = (string) $source->post_content;
		$matches = self::find_phrase( $html, $stems, (int) $occurrence + 1 );
		$match   = null;
		foreach ( $matches as $m ) {
			if ( (int) $m['occurrence'] === (int) $occurrence ) {
				$match = $m;
			}
		}
		if ( ! $match && $matches && '' !== $expected ) {
			foreach ( $matches as $m ) {
				if ( $m['text'] === $expected ) {
					$match = $m;
					break;
				}
			}
		}
		if ( ! $match || ( '' !== $expected && $match['text'] !== $expected ) ) {
			return new \WP_Error( 'doruva_lc_not_found', __( 'The phrase could not be found anymore. The content may have changed; refresh the suggestions.', 'doruva-linkchecker' ) );
		}
		/**
		 * Filter the URL inserted for a suggested link.
		 *
		 * @param string $url       URL.
		 * @param int    $target_id Target ID.
		 */
		$url  = (string) apply_filters( 'doruva_lc_insert_link_url', get_permalink( $target ), $target_id );
		$link = '<a href="' . esc_url( $url ) . '">' . $match['text'] . '</a>';
		$new  = substr_replace( $html, $link, $match['offset'], $match['length'] );

		$undo = self::save_content( $source, $new, 'insert_link' );
		if ( is_wp_error( $undo ) ) {
			return $undo;
		}
		return array(
			'undo'    => $undo,
			'post_id' => (int) $source_id,
		);
	}

	/**
	 * Persist new content, creating a revision and an undo entry.
	 *
	 * @param \WP_Post $post   Post.
	 * @param string   $new    New content.
	 * @param string   $action Action label.
	 * @return string|\WP_Error Undo token.
	 */
	public static function save_content( $post, $new, $action ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'doruva_lc_forbidden', __( 'You are not allowed to edit this content.', 'doruva-linkchecker' ) );
		}
		$before = (string) $post->post_content;
		if ( $before === $new ) {
			return new \WP_Error( 'doruva_lc_nochange', __( 'Nothing to change.', 'doruva-linkchecker' ) );
		}
		// Make sure the pre-change state exists as a revision.
		if ( wp_revisions_enabled( $post ) && function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}
		$result = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_slash( $new ),
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$saved = get_post( $post->ID );
		$token = wp_generate_password( 12, false );
		$stack = get_post_meta( $post->ID, self::UNDO_META, true );
		$stack = is_array( $stack ) ? $stack : array();
		array_unshift(
			$stack,
			array(
				'token'  => $token,
				'time'   => time(),
				'action' => $action,
				'user'   => get_current_user_id(),
				'before' => $before,
				'after'  => md5( (string) $saved->post_content ),
			)
		);
		update_post_meta( $post->ID, self::UNDO_META, wp_slash( array_slice( $stack, 0, 5 ) ) );
		return $token;
	}

	/**
	 * Undo a change.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Token.
	 * @return true|\WP_Error
	 */
	public static function undo( $post_id, $token ) {
		$post  = get_post( $post_id );
		$stack = get_post_meta( $post_id, self::UNDO_META, true );
		if ( ! $post || ! is_array( $stack ) ) {
			return new \WP_Error( 'doruva_lc_undo_missing', __( 'Nothing to undo.', 'doruva-linkchecker' ) );
		}
		foreach ( $stack as $i => $entry ) {
			if ( isset( $entry['token'] ) && hash_equals( (string) $entry['token'], (string) $token ) ) {
				if ( md5( (string) $post->post_content ) !== $entry['after'] ) {
					return new \WP_Error( 'doruva_lc_undo_changed', __( 'The content was edited after this change. Use the revisions screen to restore an earlier version.', 'doruva-linkchecker' ) );
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new \WP_Error( 'doruva_lc_forbidden', __( 'You are not allowed to edit this content.', 'doruva-linkchecker' ) );
				}
				$res = wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => wp_slash( $entry['before'] ),
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				unset( $stack[ $i ] );
				update_post_meta( $post_id, self::UNDO_META, wp_slash( array_values( $stack ) ) );
				return true;
			}
		}
		return new \WP_Error( 'doruva_lc_undo_missing', __( 'Nothing to undo.', 'doruva-linkchecker' ) );
	}

	/**
	 * Does an href (from a given source) point to the URL?
	 *
	 * @param string $href   Raw href.
	 * @param string $url    Normalized URL.
	 * @param string $base   Base URL.
	 * @return bool
	 */
	private static function href_matches( $href, $url, $base ) {
		$norm = Url_Resolver::normalize( $href, $base );
		if ( ! $norm ) {
			return false;
		}
		if ( ! empty( $norm['anchor'] ) ) {
			return $norm['url'] . '#' . $norm['fragment'] === $url;
		}
		return $norm['url'] === $url || $norm['url'] . '#' . $norm['fragment'] === $url;
	}

	/**
	 * Apply a link operation to every occurrence of a URL.
	 *
	 * @param int    $url_id  URL ID.
	 * @param string $op      replace|unlink|nofollow.
	 * @param string $new_url New URL for replace.
	 * @return array { changed, skipped, undo: array<int,array{post_id:int,token:string}>, errors }
	 */
	public static function apply( $url_id, $op, $new_url = '' ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$url = $wpdb->get_var( $wpdb->prepare( "SELECT url FROM {$t['urls']} WHERE id = %d", $url_id ) );
		$out = array(
			'changed' => 0,
			'skipped' => 0,
			'undo'    => array(),
			'errors'  => array(),
		);
		if ( ! $url ) {
			$out['errors'][] = __( 'Link not found.', 'doruva-linkchecker' );
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sources = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT source_type, source_id, field FROM {$t['links']} WHERE url_id = %d", $url_id ) );
		foreach ( (array) $sources as $src ) {
			if ( 'post' === $src->source_type || 'template' === $src->source_type ) {
				$post = get_post( (int) $src->source_id );
				if ( ! $post ) {
					continue;
				}
				if ( 0 === strpos( $src->field, 'meta:' ) ) {
					$key = substr( $src->field, 5 );
					if ( ! current_user_can( 'edit_post', $post->ID ) ) {
						++$out['skipped'];
						continue;
					}
					$val = get_post_meta( $post->ID, $key, true );
					if ( is_string( $val ) ) {
						$res = self::transform( $val, $url, $op, $new_url, (string) get_permalink( $post ) );
						if ( $res['count'] ) {
							update_post_meta( $post->ID, $key, wp_slash( $res['html'] ) );
							$out['changed'] += $res['count'];
						}
						$out['skipped'] += $res['skipped'];
					}
					continue;
				}
				if ( 'content' !== $src->field ) {
					++$out['skipped'];
					continue;
				}
				$res = self::transform( (string) $post->post_content, $url, $op, $new_url, (string) get_permalink( $post ) );
				$out['skipped'] += $res['skipped'];
				if ( $res['count'] ) {
					$token = self::save_content( $post, $res['html'], $op );
					if ( is_wp_error( $token ) ) {
						$out['errors'][] = $token->get_error_message();
					} else {
						$out['changed'] += $res['count'];
						$out['undo'][]   = array(
							'post_id' => (int) $post->ID,
							'token'   => $token,
						);
					}
				}
			} elseif ( 'menu' === $src->source_type && 'replace' === $op && 0 === strpos( $src->field, 'item:' ) && current_user_can( 'edit_theme_options' ) ) {
				$item_id = (int) substr( $src->field, 5 );
				if ( 'custom' === get_post_meta( $item_id, '_menu_item_type', true ) ) {
					update_post_meta( $item_id, '_menu_item_url', esc_url_raw( $new_url ) );
					++$out['changed'];
				} else {
					++$out['skipped'];
				}
			} elseif ( 'widget' === $src->source_type && current_user_can( 'edit_theme_options' ) && preg_match( '/^(widget_block|widget_text|widget_custom_html)-(\d+)$/', $src->field, $wm ) ) {
				$opt     = get_option( $wm[1] );
				$num     = (int) $wm[2];
				$content = 'widget_text' === $wm[1] ? 'text' : 'content';
				if ( is_array( $opt ) && isset( $opt[ $num ][ $content ] ) ) {
					$res = self::transform( (string) $opt[ $num ][ $content ], $url, $op, $new_url, home_url( '/' ) );
					if ( $res['count'] ) {
						$opt[ $num ][ $content ] = $res['html'];
						update_option( $wm[1], $opt );
						$out['changed'] += $res['count'];
					}
					$out['skipped'] += $res['skipped'];
				}
			} else {
				++$out['skipped'];
			}
		}
		if ( 'menu' === ( $sources ? $sources[0]->source_type : '' ) || $out['changed'] ) {
			Indexer::index_extras();
		}
		// Re-index affected posts immediately so the UI is up to date.
		foreach ( $out['undo'] as $u ) {
			Indexer::index_post( $u['post_id'] );
		}
		if ( 'replace' === $op && $out['changed'] ) {
			Scanner::purge_urls();
		}
		Indexer::bump();
		return $out;
	}

	/**
	 * Transform anchors that point to a URL inside an HTML string.
	 *
	 * @param string $html    HTML.
	 * @param string $url     Normalized URL to match.
	 * @param string $op      replace|unlink|nofollow.
	 * @param string $new_url New URL.
	 * @param string $base    Base URL.
	 * @return array { html, count, skipped }
	 */
	public static function transform( $html, $url, $op, $new_url, $base ) {
		$count   = 0;
		$skipped = 0;
		if ( 'unlink' === $op ) {
			$html = preg_replace_callback(
				Link_Parser::ANCHOR_RE,
				static function ( $m ) use ( $url, $base, &$count, &$skipped ) {
					$href = Link_Parser::attr( $m[1], 'href' );
					if ( null === $href || ! self::href_matches( $href, $url, $base ) ) {
						return $m[0];
					}
					$class = (string) Link_Parser::attr( $m[1], 'class' );
					if ( false !== strpos( $class, 'wp-block-button__link' ) || false !== strpos( $class, 'wp-element-button' ) ) {
						++$skipped; // Removing a button link would invalidate the block.
						return $m[0];
					}
					++$count;
					return $m[2];
				},
				$html
			);
			return array(
				'html'    => $html,
				'count'   => $count,
				'skipped' => $skipped,
			);
		}

		$old_hrefs = array();
		$proc      = new \WP_HTML_Tag_Processor( $html );
		while ( $proc->next_tag( 'a' ) ) {
			$href = $proc->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! self::href_matches( $href, $url, $base ) ) {
				continue;
			}
			if ( 'replace' === $op ) {
				$old_hrefs[ $href ] = true;
				$proc->set_attribute( 'href', $new_url );
				++$count;
			} elseif ( 'nofollow' === $op ) {
				$rel   = (string) $proc->get_attribute( 'rel' );
				$parts = array_filter( preg_split( '/\s+/', strtolower( $rel ) ) );
				if ( ! in_array( 'nofollow', $parts, true ) ) {
					$parts[] = 'nofollow';
					$proc->set_attribute( 'rel', implode( ' ', array_unique( $parts ) ) );
					++$count;
				}
			}
		}
		$html = $proc->get_updated_html();

		// Block attributes in delimiter JSON (e.g. button/navigation "url").
		if ( 'replace' === $op && $old_hrefs ) {
			foreach ( array_keys( $old_hrefs ) as $old ) {
				$from = self::json_attr( $old );
				$to   = self::json_attr( $new_url );
				$html = preg_replace_callback(
					'#<!--\s+wp:[^>]*?-->#s',
					static function ( $m ) use ( $from, $to ) {
						return str_replace( '"' . $from . '"', '"' . $to . '"', $m[0] );
					},
					$html
				);
			}
		}
		return array(
			'html'    => $html,
			'count'   => $count,
			'skipped' => $skipped,
		);
	}

	/**
	 * Encode a string the way block attributes are serialized (without quotes).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function json_attr( $value ) {
		$json = (string) wp_json_encode( (string) $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$json = str_replace( array( '--', '<', '>', '&' ), array( '\u002d\u002d', '\u003c', '\u003e', '\u0026' ), $json );
		return substr( $json, 1, -1 );
	}
}
