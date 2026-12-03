<?php
/**
 * URL normalization and internal URL resolution.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes hrefs and resolves internal URLs to content.
 */
class Url_Resolver {

	/**
	 * Per-request resolution cache.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * File extensions treated as media/files.
	 *
	 * @var string[]
	 */
	private static $media_ext = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'pdf', 'zip', 'rar', '7z', 'gz', 'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'mov', 'webm', 'avi', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'csv', 'txt', 'epub' );

	/**
	 * Clear cache (used by tests / after content changes).
	 */
	public static function flush() {
		self::$cache = array();
	}

	/**
	 * Home URL parts.
	 *
	 * @return array{scheme:string,host:string,port:string,path:string,origin:string}
	 */
	public static function home() {
		static $home = null;
		if ( null === $home ) {
			$url    = home_url( '/' );
			$parts  = wp_parse_url( $url );
			$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'http';
			$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
			$port   = isset( $parts['port'] ) ? (string) $parts['port'] : '';
			$home   = array(
				'scheme' => $scheme,
				'host'   => $host,
				'port'   => $port,
				'path'   => isset( $parts['path'] ) ? trailingslashit( $parts['path'] ) : '/',
				'origin' => $scheme . '://' . $host . ( $port ? ':' . $port : '' ),
			);
		}
		return $home;
	}

	/**
	 * Strip leading www.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private static function bare_host( $host ) {
		return preg_replace( '/^www\./', '', strtolower( (string) $host ) );
	}

	/**
	 * Is the given host/port internal?
	 *
	 * @param string $host Host.
	 * @param string $port Port.
	 * @return bool
	 */
	public static function is_internal_host( $host, $port = '' ) {
		$home = self::home();
		$bare = self::bare_host( $host );
		if ( $bare === self::bare_host( $home['host'] ) && (string) $port === (string) $home['port'] ) {
			return true;
		}
		return in_array( $bare, Settings::internal_hosts(), true );
	}

	/**
	 * Normalize a raw href to an absolute URL.
	 *
	 * @param string $href Raw href from content.
	 * @param string $base Base URL (source permalink).
	 * @return array|null { url, fragment, host, port } or null when not a checkable link.
	 */
	public static function normalize( $href, $base = '' ) {
		$href = trim( html_entity_decode( (string) $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$href = preg_replace( '/[\x00-\x1F\x7F]/', '', $href );
		if ( '' === $href ) {
			return null;
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $href, $m ) && ! preg_match( '#^https?$#i', $m[1] ) ) {
			return null; // mailto:, tel:, javascript:, data: ...
		}
		$home = self::home();
		if ( '' === $base ) {
			$base = home_url( '/' );
		}

		if ( 0 === strpos( $href, '#' ) ) {
			return array(
				'url'      => strtok( $base, '#' ),
				'fragment' => substr( $href, 1 ),
				'anchor'   => true,
			);
		}

		if ( 0 === strpos( $href, '//' ) ) {
			$href = $home['scheme'] . ':' . $href;
		} elseif ( 0 === strpos( $href, '/' ) ) {
			$href = $home['origin'] . $href;
		} elseif ( 0 === strpos( $href, '?' ) ) {
			$href = strtok( strtok( $base, '#' ), '?' ) . $href;
		} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
			$base_clean = strtok( strtok( $base, '#' ), '?' );
			$dir        = preg_replace( '#/[^/]*$#', '/', $base_clean );
			$href       = $dir . $href;
		}

		$href  = str_replace( ' ', '%20', $href );
		$parts = wp_parse_url( $href );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : 'http' );
		$host   = strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? (string) $parts['port'] : '';
		if ( ( 'http' === $scheme && '80' === $port ) || ( 'https' === $scheme && '443' === $port ) ) {
			$port = '';
		}
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		// Resolve dot segments.
		if ( false !== strpos( $path, './' ) ) {
			$segments = array();
			foreach ( explode( '/', $path ) as $seg ) {
				if ( '..' === $seg ) {
					array_pop( $segments );
				} elseif ( '.' !== $seg ) {
					$segments[] = $seg;
				}
			}
			$path = implode( '/', $segments );
			if ( '' === $path || '/' !== $path[0] ) {
				$path = '/' . $path;
			}
		}
		$url = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $path . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );

		return array(
			'url'      => $url,
			'fragment' => isset( $parts['fragment'] ) ? $parts['fragment'] : '',
			'anchor'   => false,
			'host'     => $host,
			'port'     => $port,
		);
	}

	/**
	 * Classify and resolve a raw href.
	 *
	 * @param string $href        Raw href.
	 * @param string $base        Base URL for relative links.
	 * @param int    $source_id   Source post ID (for anchor detection).
	 * @return array|null
	 */
	public static function classify( $href, $base = '', $source_id = 0 ) {
		$norm = self::normalize( $href, $base );
		if ( null === $norm ) {
			return null;
		}
		if ( ! empty( $norm['anchor'] ) ) {
			return array(
				'url'         => $norm['url'] . '#' . $norm['fragment'],
				'host'        => self::home()['host'],
				'type'        => 'anchor',
				'is_internal' => 1,
				'target_id'   => (int) $source_id,
				'target_kind' => $source_id ? 'post' : '',
				'how'         => 'exact',
			);
		}

		$url      = $norm['url'];
		$internal = self::is_internal_host( $norm['host'], $norm['port'] );
		$out      = array(
			'url'         => $url,
			'host'        => $norm['host'],
			'type'        => $internal ? 'internal' : 'external',
			'is_internal' => $internal ? 1 : 0,
			'target_id'   => 0,
			'target_kind' => '',
			'how'         => '',
		);

		if ( ! $internal ) {
			return $out;
		}

		$res = self::resolve_internal( $url );
		$out = array_merge( $out, $res );
		if ( 'media' === $res['target_kind'] || 'attachment_file' === $res['target_kind'] ) {
			$out['type'] = 'media';
		}
		// Same-page link with a fragment.
		if ( '' !== $norm['fragment'] && $source_id && (int) $out['target_id'] === (int) $source_id && 'post' === $out['target_kind'] ) {
			$out['type'] = 'anchor';
			$out['url']  = $url . '#' . $norm['fragment'];
		}
		return $out;
	}

	/**
	 * Resolve an absolute internal URL.
	 *
	 * @param string $url Absolute URL (no fragment).
	 * @return array { target_id, target_kind, how }
	 */
	public static function resolve_internal( $url ) {
		if ( isset( self::$cache[ $url ] ) ) {
			return self::$cache[ $url ];
		}
		$result = self::do_resolve( $url );
		/**
		 * Filter internal URL resolution (lets add-ons map custom routes).
		 *
		 * @param array  $result { target_id, target_kind, how }.
		 * @param string $url    URL.
		 */
		$result              = apply_filters( 'doruva_lc_resolve_internal', $result, $url );
		self::$cache[ $url ] = $result;
		return $result;
	}

	/**
	 * Resolution implementation.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private static function do_resolve( $url ) {
		$none  = array(
			'target_id'   => 0,
			'target_kind' => '',
			'how'         => '',
		);
		$home  = self::home();
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '/';
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}

		// Rebuild with the canonical home origin (handles www/http/https/alias domains).
		$canonical = $home['origin'] . ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( ! empty( $parts['query'] ) ? '?' . $parts['query'] : '' );

		// Relative path to the WordPress home path.
		$rel = $path;
		if ( 0 === strpos( $rel, $home['path'] ) ) {
			$rel = substr( $rel, strlen( $home['path'] ) );
		} elseif ( rtrim( $rel, '/' ) === rtrim( $home['path'], '/' ) ) {
			$rel = '';
		}
		$rel = trim( $rel, '/' );

		// Uploaded files.
		$uploads = wp_get_upload_dir();
		$up_path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		$ext     = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ( $up_path && 0 === strpos( $path, trailingslashit( $up_path ) ) ) || ( $ext && in_array( $ext, self::$media_ext, true ) ) ) {
			$att = attachment_url_to_postid( $canonical );
			return array(
				'target_id'   => (int) $att,
				'target_kind' => 'media',
				'how'         => 'exact',
			);
		}

		// Admin, login, feeds, REST etc. are not content.
		if ( preg_match( '#^(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php|feed)(/|$)#', $rel ) ) {
			return array(
				'target_id'   => 0,
				'target_kind' => 'system',
				'how'         => 'exact',
			);
		}

		// Query-string IDs.
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $qv ) {
			if ( ! empty( $query[ $qv ] ) && is_numeric( $query[ $qv ] ) ) {
				return self::post_result( (int) $query[ $qv ], 'exact' );
			}
		}
		if ( ! empty( $query['cat'] ) && is_numeric( $query['cat'] ) ) {
			return self::term_result( get_term( (int) $query['cat'], 'category' ) );
		}
		if ( ! empty( $query['tag'] ) && is_string( $query['tag'] ) ) {
			return self::term_result( get_term_by( 'slug', sanitize_title( $query['tag'] ), 'post_tag' ) );
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( $tax->query_var && ! empty( $query[ $tax->query_var ] ) && is_string( $query[ $tax->query_var ] ) && ! in_array( $tax->query_var, array( 'cat', 'tag' ), true ) ) {
				return self::term_result( get_term_by( 'slug', sanitize_title( $query[ $tax->query_var ] ), $tax->name ) );
			}
		}
		if ( ! empty( $query['name'] ) || ! empty( $query['pagename'] ) ) {
			$slug  = ! empty( $query['name'] ) ? $query['name'] : $query['pagename'];
			$found = self::find_by_slug( (string) $slug, false );
			if ( $found ) {
				return self::post_result( $found['id'], 'exact' );
			}
		}

		// Front page.
		if ( '' === $rel && ( empty( $query ) || isset( $query['paged'] ) ) ) {
			if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) ) {
				return self::post_result( (int) get_option( 'page_on_front' ), 'exact' );
			}
			return array(
				'target_id'   => 0,
				'target_kind' => 'home',
				'how'         => 'exact',
			);
		}
		if ( '' === $rel && ( isset( $query['s'] ) || isset( $query['author'] ) || isset( $query['m'] ) || isset( $query['year'] ) || isset( $query['post_type'] ) ) ) {
			return array(
				'target_id'   => 0,
				'target_kind' => 'archive',
				'how'         => 'exact',
			);
		}

		// Core resolver (permalinks, pages, attachments, custom post types).
		$id = url_to_postid( $canonical );
		if ( ! $id && '' !== $rel && '/' !== substr( $canonical, -1 ) && empty( $parts['query'] ) ) {
			$id = url_to_postid( $canonical . '/' );
		}
		if ( $id ) {
			return self::post_result( (int) $id, 'exact' );
		}

		if ( '' === $rel ) {
			return $none;
		}

		global $wp_rewrite;
		$pretty = $wp_rewrite && $wp_rewrite->using_permalinks();

		// Term archives by rewrite slug.
		$segments = array_values( array_filter( explode( '/', $rel ), 'strlen' ) );
		// Drop pagination suffix.
		$count = count( $segments );
		if ( $count >= 2 && 'page' === $segments[ $count - 2 ] && is_numeric( $segments[ $count - 1 ] ) ) {
			$segments = array_slice( $segments, 0, $count - 2 );
		}
		if ( $pretty && $segments ) {
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( empty( $tax->rewrite['slug'] ) ) {
					continue;
				}
				$base = trim( $tax->rewrite['slug'], '/' );
				if ( 0 === strpos( implode( '/', $segments ) . '/', $base . '/' ) && count( $segments ) > count( explode( '/', $base ) ) ) {
					$term = get_term_by( 'slug', sanitize_title( end( $segments ) ), $tax->name );
					return self::term_result( $term );
				}
			}
			// Post type archives, author archives, date archives.
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
				if ( $pt->has_archive ) {
					$slug = true === $pt->has_archive ? ( ! empty( $pt->rewrite['slug'] ) ? $pt->rewrite['slug'] : $pt->name ) : $pt->has_archive;
					if ( trim( $slug, '/' ) === implode( '/', $segments ) ) {
						return array(
							'target_id'   => 0,
							'target_kind' => 'archive',
							'how'         => 'exact',
						);
					}
				}
			}
			$author_base = $wp_rewrite->author_base ? $wp_rewrite->author_base : 'author';
			if ( $segments && ( $segments[0] === $author_base || preg_match( '#^\d{4}$#', $segments[0] ) ) && ( count( $segments ) <= 3 ) && ! self::find_by_slug( end( $segments ), true ) ) {
				return array(
					'target_id'   => 0,
					'target_kind' => 'archive',
					'how'         => 'exact',
				);
			}
		}

		// Fallback: look up by slug (handles changed permalink structures, old slugs, trashed and draft targets).
		if ( $segments ) {
			$found = self::find_by_slug( end( $segments ), true );
			if ( $found ) {
				$how = $found['how'];
				if ( ! $pretty && 'slug' === $how ) {
					// Plain permalinks: a path URL does not reach the post; let the HTTP check decide.
					return $none;
				}
				return self::post_result( $found['id'], $how );
			}
		}

		return $none;
	}

	/**
	 * Find a post by slug, including old slugs and trashed posts.
	 *
	 * @param string $slug          Slug.
	 * @param bool   $allow_old     Allow old-slug and trash lookups.
	 * @return array|null { id, how }
	 */
	public static function find_by_slug( $slug, $allow_old = true ) {
		global $wpdb;
		$slug = sanitize_title( rawurldecode( (string) $slug ) );
		if ( '' === $slug ) {
			return null;
		}
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_name IN (%s, %s) AND post_type IN ($in) ORDER BY (post_status = 'publish') DESC, ID DESC LIMIT 5", array_merge( array( $slug, $slug . '__trashed' ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds generated %s placeholders.
		if ( $rows ) {
			return array(
				'id'  => (int) $rows[0]->ID,
				'how' => 'slug',
			);
		}
		if ( ! $allow_old ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_old_slug' AND meta_value = %s ORDER BY meta_id DESC LIMIT 1", $slug ) );
		if ( $old ) {
			return array(
				'id'  => (int) $old,
				'how' => 'old_slug',
			);
		}
		return null;
	}

	/**
	 * Result for a post target.
	 *
	 * @param int    $id  Post ID.
	 * @param string $how How it was resolved.
	 * @return array
	 */
	private static function post_result( $id, $how ) {
		$post = $id ? get_post( $id ) : null;
		if ( $post && 'attachment' === $post->post_type ) {
			return array(
				'target_id'   => (int) $id,
				'target_kind' => 'attachment',
				'how'         => $how,
			);
		}
		if ( $post && 'revision' === $post->post_type ) {
			$id = (int) $post->post_parent;
		}
		return array(
			'target_id'   => (int) $id,
			'target_kind' => 'post',
			'how'         => $how,
		);
	}

	/**
	 * Result for a term target.
	 *
	 * @param mixed $term Term or false.
	 * @return array
	 */
	private static function term_result( $term ) {
		if ( $term instanceof \WP_Term ) {
			return array(
				'target_id'   => (int) $term->term_id,
				'target_kind' => 'term',
				'how'         => 'exact',
			);
		}
		return array(
			'target_id'   => 0,
			'target_kind' => 'term_missing',
			'how'         => 'exact',
		);
	}

	/**
	 * Determine the status of an internal URL without HTTP when possible.
	 *
	 * @param string $url Absolute URL.
	 * @param array  $res Resolution result.
	 * @return array|null { status, code, final_url, error } or null if an HTTP check is needed.
	 */
	public static function internal_status( $url, $res ) {
		$ok = array(
			'status'    => 'ok',
			'code'      => 200,
			'final_url' => '',
			'error'     => '',
		);
		switch ( $res['target_kind'] ) {
			case 'home':
			case 'archive':
				return $ok;
			case 'system':
				return array(
					'status'    => 'skipped',
					'code'      => 0,
					'final_url' => '',
					'error'     => '',
				);
			case 'term':
				return $ok;
			case 'term_missing':
				return array(
					'status'    => 'broken',
					'code'      => 404,
					'final_url' => '',
					'error'     => 'term_missing',
				);
			case 'media':
				$uploads = wp_get_upload_dir();
				$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
				$up_path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
				if ( $up_path && 0 === strpos( $path, trailingslashit( $up_path ) ) ) {
					$file = trailingslashit( $uploads['basedir'] ) . rawurldecode( substr( $path, strlen( trailingslashit( $up_path ) ) ) );
					if ( file_exists( $file ) ) {
						return $ok;
					}
					return array(
						'status'    => 'broken',
						'code'      => 404,
						'final_url' => '',
						'error'     => 'file_missing',
					);
				}
				return null;
			case 'attachment':
				return get_post( $res['target_id'] ) ? $ok : array(
					'status'    => 'broken',
					'code'      => 404,
					'final_url' => '',
					'error'     => 'deleted',
				);
			case 'post':
				$post = get_post( $res['target_id'] );
				if ( ! $post ) {
					return array(
						'status'    => 'broken',
						'code'      => 404,
						'final_url' => '',
						'error'     => 'deleted',
					);
				}
				if ( 'publish' !== $post->post_status ) {
					$map = array(
						'trash'   => 'trashed',
						'draft'   => 'draft',
						'pending' => 'draft',
						'future'  => 'scheduled',
						'private' => 'private',
					);
					return array(
						'status'    => 'broken',
						'code'      => 404,
						'final_url' => '',
						'error'     => isset( $map[ $post->post_status ] ) ? $map[ $post->post_status ] : 'unpublished',
					);
				}
				if ( 'slug' === $res['how'] || 'old_slug' === $res['how'] ) {
					return array(
						'status'    => 'redirect',
						'code'      => 301,
						'final_url' => (string) get_permalink( $post ),
						'error'     => '',
					);
				}
				return $ok;
		}
		return null;
	}
}
