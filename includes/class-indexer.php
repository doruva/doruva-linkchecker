<?php
/**
 * Link indexer: builds and maintains the link index.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Indexes links of content, menus and widgets.
 */
class Indexer {

	/**
	 * Post IDs whose inbound targets must be refreshed at shutdown.
	 *
	 * @var array<int,array>
	 */
	private static $pending = array();

	/**
	 * Old slugs captured before an update.
	 *
	 * @var array<int,string>
	 */
	private static $old = array();

	/**
	 * Register hooks for incremental indexing.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 99, 2 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ), 10, 1 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'queue_menus' ) );
		add_action( 'updated_option', array( __CLASS__, 'on_option' ), 10, 1 );
		add_action( 'edited_term', array( __CLASS__, 'on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term_change' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_pending' ) );
	}

	/**
	 * Is a post indexable as a content source/node?
	 *
	 * @param \WP_Post|int $post Post.
	 * @return bool
	 */
	public static function is_indexable( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		$ok = in_array( $post->post_type, Settings::post_types(), true )
			&& in_array( $post->post_status, Settings::statuses(), true )
			&& ! in_array( (int) $post->ID, Settings::excluded_posts(), true )
			&& '' === (string) $post->post_password;
		/**
		 * Filter whether a post is indexed.
		 *
		 * @param bool     $ok   Indexable.
		 * @param \WP_Post $post Post.
		 */
		return (bool) apply_filters( 'doruva_lc_is_indexable', $ok, $post );
	}

	/**
	 * Save hook.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( in_array( $post->post_type, array( 'wp_template_part', 'wp_template' ), true ) ) {
			self::$pending['extras'] = true;
			return;
		}
		if ( 'nav_menu_item' === $post->post_type ) {
			return;
		}
		self::$pending[ (int) $post_id ] = true;
	}

	/**
	 * Track slug changes.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   After.
	 * @param \WP_Post $before  Before.
	 */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( $before->post_name !== $after->post_name && $before->post_name ) {
			self::$old[ (int) $post_id ] = $before->post_name;
		}
	}

	/**
	 * Status transitions (publish/unpublish/trash).
	 *
	 * @param string   $new_status New.
	 * @param string   $old_status Old.
	 * @param \WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && ! wp_is_post_revision( $post ) && 'nav_menu_item' !== $post->post_type ) {
			self::$pending[ (int) $post->ID ] = true;
		}
	}

	/**
	 * Before delete: remember slug.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ) {
		$post = get_post( $post_id );
		if ( $post && ! wp_is_post_revision( $post ) && 'nav_menu_item' !== $post->post_type ) {
			self::$old[ (int) $post_id ] = preg_replace( '/__trashed$/', '', $post->post_name );
		}
	}

	/**
	 * After delete.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_deleted( $post_id ) {
		if ( isset( self::$old[ (int) $post_id ] ) ) {
			self::$pending[ (int) $post_id ] = true;
		}
	}

	/**
	 * Menus changed.
	 */
	public static function queue_menus() {
		self::$pending['extras'] = true;
	}

	/**
	 * Widgets changed.
	 *
	 * @param string $option Option name.
	 */
	public static function on_option( $option ) {
		if ( in_array( $option, array( 'widget_block', 'widget_text', 'widget_custom_html' ), true ) ) {
			self::$pending['extras'] = true;
		}
		if ( 'permalink_structure' === $option || 'show_on_front' === $option || 'page_on_front' === $option ) {
			self::$pending['all_internal'] = true;
		}
	}

	/**
	 * Term changed: re-resolve term links.
	 */
	public static function on_term_change() {
		self::$pending['terms'] = true;
	}

	/**
	 * Process queued work at shutdown.
	 */
	public static function flush_pending() {
		if ( ! self::$pending || ! self::tables_ready() ) {
			return;
		}
		$pending       = self::$pending;
		self::$pending = array();
		Url_Resolver::flush();
		foreach ( $pending as $key => $unused ) {
			if ( is_int( $key ) ) {
				self::index_post( $key );
				self::refresh_target( $key, isset( self::$old[ $key ] ) ? self::$old[ $key ] : '' );
			}
		}
		if ( isset( $pending['extras'] ) ) {
			self::index_extras();
		}
		if ( isset( $pending['terms'] ) ) {
			self::refresh_where( "l.target_kind IN ('term','term_missing')" );
		}
		if ( isset( $pending['all_internal'] ) ) {
			self::refresh_where( "l.link_type IN ('internal','media')" );
		}
		self::bump();
	}

	/**
	 * Whether tables exist (guards against early hooks before install).
	 *
	 * @return bool
	 */
	public static function tables_ready() {
		return get_option( Installer::DB_OPTION ) === DORUVA_LC_DB_VERSION;
	}

	/**
	 * Increment index version (invalidates caches).
	 */
	public static function bump() {
		update_option( 'doruva_lc_index_version', (int) get_option( 'doruva_lc_index_version', 0 ) + 1, false );
		Repository::flush();
	}

	/**
	 * Index a single post (or remove it when not indexable).
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of links found.
	 */
	public static function index_post( $post_id ) {
		global $wpdb;
		$t    = Installer::tables();
		$post = get_post( $post_id );

		if ( ! $post || ! self::is_indexable( $post ) ) {
			self::remove_source( 'post', (int) $post_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $t['posts'], array( 'post_id' => (int) $post_id ), array( '%d' ) );
			return 0;
		}

		$base    = (string) get_permalink( $post );
		$sources = array( 'content' => (string) $post->post_content );
		foreach ( Settings::meta_keys() as $key ) {
			$val = get_post_meta( $post->ID, $key, true );
			if ( is_string( $val ) && '' !== $val ) {
				$sources[ 'meta:' . $key ] = $val;
			}
		}
		// ACF text-like fields are scanned when custom field scanning is enabled.
		if ( Settings::get( 'scan_meta' ) && function_exists( 'get_field_objects' ) ) {
			$fields = get_field_objects( $post->ID, false );
			if ( is_array( $fields ) ) {
				foreach ( $fields as $field ) {
					if ( isset( $field['type'], $field['name'], $field['value'] ) && in_array( $field['type'], array( 'text', 'textarea', 'wysiwyg', 'url' ), true ) && is_string( $field['value'] ) && '' !== $field['value'] ) {
						$val = 'url' === $field['type'] ? '<a href="' . esc_url( $field['value'] ) . '">' . esc_html( $field['label'] ) . '</a>' : $field['value'];

						$sources[ 'acf:' . sanitize_key( $field['name'] ) ] = $val;
					}
				}
			}
		}
		/**
		 * Filter the HTML sources scanned for a post, keyed by field name.
		 *
		 * @param array<string,string> $sources Sources.
		 * @param \WP_Post             $post    Post.
		 */
		$sources = (array) apply_filters( 'doruva_lc_post_sources', $sources, $post );

		$count = self::store_links( 'post', (int) $post->ID, $sources, $base );

		$plain = Text::plain( $post->post_content );
		$freq  = Text::frequencies( get_the_title( $post ) . "\n" . $plain );
		$row   = array(
			'post_id'      => (int) $post->ID,
			'word_count'   => Text::word_count( $plain ),
			'tokens'       => (string) wp_json_encode( $freq ),
			'phrases'      => (string) wp_json_encode( Suggestions::compact_phrases( Text::key_phrases( $post ) ) ),
			'content_hash' => md5( $post->post_content . '|' . $post->post_title ),
			'indexed_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$t['posts']} WHERE post_id = %d", $post->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $t['posts'], $row, array( 'post_id' => (int) $post->ID ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $t['posts'], $row );
		}

		/**
		 * Fires after a post has been indexed.
		 *
		 * @param int $post_id Post ID.
		 * @param int $count   Links found.
		 */
		do_action( 'doruva_lc_post_indexed', (int) $post->ID, $count );
		return $count;
	}

	/**
	 * Replace the stored links of a source.
	 *
	 * @param string $source_type Source type.
	 * @param int    $source_id   Source ID.
	 * @param array  $sources     field => html.
	 * @param string $base        Base URL.
	 * @return int
	 */
	public static function store_links( $source_type, $source_id, array $sources, $base ) {
		global $wpdb;
		$t = Installer::tables();
		self::remove_source( $source_type, $source_id, array_keys( $sources ) );
		$count = 0;
		foreach ( $sources as $field => $html ) {
			$links = Link_Parser::extract( (string) $html );
			foreach ( $links as $pos => $link ) {
				$c = Url_Resolver::classify( $link['href'], $base, 'post' === $source_type ? $source_id : 0 );
				if ( null === $c ) {
					continue;
				}
				$url_id = self::upsert_url( $c );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$t['links'],
					array(
						'source_id'   => $source_id,
						'source_type' => $source_type,
						'field'       => substr( (string) $field, 0, 100 ),
						'url_id'      => $url_id,
						'href'        => $link['href'],
						'target_id'   => (int) $c['target_id'],
						'target_kind' => $c['target_kind'],
						'link_type'   => $c['type'],
						'anchor'      => $link['anchor'],
						'rel'         => $link['rel'],
						'position'    => $pos,
					),
					array( '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d' )
				);
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Remove stored links for a source.
	 *
	 * @param string   $source_type Type.
	 * @param int      $source_id   ID.
	 * @param string[] $fields      Unused (all fields are replaced).
	 */
	public static function remove_source( $source_type, $source_id, $fields = array() ) {
		global $wpdb;
		$t = Installer::tables();
		unset( $fields );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$t['links'],
			array(
				'source_type' => $source_type,
				'source_id'   => (int) $source_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Insert or refresh a URL row; returns its ID.
	 *
	 * @param array $c Classification.
	 * @return int
	 */
	public static function upsert_url( array $c ) {
		global $wpdb;
		$t    = Installer::tables();
		$hash = md5( $c['url'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, dismissed FROM {$t['urls']} WHERE url_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status = self::static_status( $c );

		if ( $row ) {
			if ( $status && $c['is_internal'] ) {
				self::save_status( (int) $row->id, $status );
			}
			return (int) $row->id;
		}
		$data = array(
			'url_hash'    => $hash,
			'url'         => $c['url'],
			'host'        => substr( (string) $c['host'], 0, 191 ),
			'is_internal' => (int) $c['is_internal'],
			'status'      => 'unchecked',
			'http_code'   => 0,
			'final_url'   => '',
			'error'       => '',
			'created'     => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( $status ) {
			$data['status']       = $status['status'];
			$data['http_code']    = (int) $status['code'];
			$data['final_url']    = $status['final_url'];
			$data['error']        = $status['error'];
			$data['last_checked'] = gmdate( 'Y-m-d H:i:s' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( $t['urls'], $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Status determinable without HTTP.
	 *
	 * @param array $c Classification.
	 * @return array|null
	 */
	public static function static_status( array $c ) {
		if ( 'anchor' === $c['type'] ) {
			return array(
				'status'    => 'ok',
				'code'      => 0,
				'final_url' => '',
				'error'     => '',
			);
		}
		if ( Settings::is_url_excluded( $c['url'] ) ) {
			return array(
				'status'    => 'skipped',
				'code'      => 0,
				'final_url' => '',
				'error'     => 'excluded',
			);
		}
		if ( $c['is_internal'] ) {
			return Url_Resolver::internal_status( $c['url'], $c );
		}
		return null;
	}

	/**
	 * Persist a status for a URL.
	 *
	 * @param int   $url_id URL ID.
	 * @param array $status Status array.
	 */
	public static function save_status( $url_id, array $status ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$t['urls'],
			array(
				'status'       => $status['status'],
				'http_code'    => (int) $status['code'],
				'final_url'    => (string) $status['final_url'],
				'error'        => substr( (string) $status['error'], 0, 255 ),
				'last_checked' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $url_id )
		);
	}

	/**
	 * Re-resolve URLs pointing to a post (after publish/unpublish/trash/delete/slug change).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $old_slug Previous slug, if known.
	 */
	public static function refresh_target( $post_id, $old_slug = '' ) {
		global $wpdb;
		$t     = Installer::tables();
		$post  = get_post( $post_id );
		$where = $wpdb->prepare( "(l.target_id = %d AND l.target_kind IN ('post','attachment'))", $post_id );
		$slugs = array_filter( array( $old_slug, $post ? preg_replace( '/__trashed$/', '', $post->post_name ) : '' ) );
		foreach ( array_unique( $slugs ) as $slug ) {
			$where .= $wpdb->prepare( ' OR (u.is_internal = 1 AND u.url LIKE %s)', '%' . $wpdb->esc_like( $slug ) . '%' );
		}
		$where .= $wpdb->prepare( ' OR (u.is_internal = 1 AND l.target_id = 0 AND u.url LIKE %s)', '%=' . (int) $post_id . '%' );
		self::refresh_where( $where );
	}

	/**
	 * Re-resolve all URLs matching a WHERE clause (already prepared, aliases l/u).
	 *
	 * @param string $where SQL condition.
	 * @return int Number of URLs refreshed.
	 */
	public static function refresh_where( $where ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT DISTINCT u.id, u.url, l.source_id, l.source_type FROM {$t['links']} l INNER JOIN {$t['urls']} u ON u.id = l.url_id WHERE u.is_internal = 1 AND l.link_type <> 'anchor' AND ( {$where} )" );
		$done = array();
		Url_Resolver::flush();
		foreach ( (array) $rows as $row ) {
			if ( isset( $done[ $row->id ] ) ) {
				continue;
			}
			$done[ $row->id ] = true;
			$c                = Url_Resolver::classify( $row->url, $row->url, 0 );
			if ( ! $c ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$t['links'],
				array(
					'target_id'   => (int) $c['target_id'],
					'target_kind' => $c['target_kind'],
					'link_type'   => 'anchor' === $c['type'] ? 'internal' : $c['type'],
				),
				array( 'url_id' => (int) $row->id )
			);
			$status = self::static_status( $c );
			if ( $status ) {
				self::save_status( (int) $row->id, $status );
			} else {
				// Needs an HTTP check.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $t['urls'], array( 'status' => 'unchecked' ), array( 'id' => (int) $row->id ) );
			}
		}
		return count( $done );
	}

	/**
	 * Index menus, widgets and block template parts.
	 */
	public static function index_extras() {
		global $wpdb;
		$t = Installer::tables();

		// Menus.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['links']} WHERE source_type IN (%s, %s, %s)", 'menu', 'widget', 'template' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$home = home_url( '/' );
		if ( Settings::get( 'scan_menus' ) ) {
			foreach ( wp_get_nav_menus() as $menu ) {
				$items = wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) );
				$html  = array();
				foreach ( (array) $items as $item ) {
					if ( empty( $item->url ) || ! empty( $item->_invalid ) ) {
						continue;
					}
					$html[ 'item:' . $item->ID ] = '<a href="' . esc_attr( $item->url ) . '">' . esc_html( $item->title ) . '</a>';
				}
				if ( $html ) {
					self::store_links( 'menu', (int) $menu->term_id, $html, $home );
				}
			}
		}
		if ( Settings::get( 'scan_widgets' ) ) {
			$sources = array();
			foreach ( array(
				'widget_block'       => 'content',
				'widget_text'        => 'text',
				'widget_custom_html' => 'content',
			) as $option => $key ) {
				$widgets = get_option( $option, array() );
				if ( ! is_array( $widgets ) ) {
					continue;
				}
				foreach ( $widgets as $num => $widget ) {
					if ( is_array( $widget ) && ! empty( $widget[ $key ] ) && is_string( $widget[ $key ] ) ) {
						$sources[ $option . '-' . $num ] = $widget[ $key ];
					}
				}
			}
			if ( $sources ) {
				self::store_links( 'widget', 0, $sources, $home );
			}
			$templates = get_posts(
				array(
					'post_type'      => array( 'wp_template_part', 'wp_template' ),
					'post_status'    => 'publish',
					'posts_per_page' => 200,
					'no_found_rows'  => true,
				)
			);
			foreach ( $templates as $tpl ) {
				self::store_links( 'template', (int) $tpl->ID, array( 'content' => $tpl->post_content ), $home );
			}
		}
	}
}
