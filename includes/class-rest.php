<?php
/**
 * REST API routes.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * REST controller.
 */
class Rest {

	const NS = 'doruva-linkchecker/v1';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Admin permission.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( Plugin::capability() );
	}

	/**
	 * Permission for a single post (editor sidebar).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return bool
	 */
	public static function can_post( $req ) {
		return self::can_manage() || current_user_can( 'edit_post', (int) $req['id'] );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		$manage = array( __CLASS__, 'can_manage' );
		$int    = array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		);
		$str    = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/content',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'content' ),
				'permission_callback' => $manage,
				'args'                => array(
					'search'   => $str,
					'type'     => $str,
					'status'   => $str,
					'term'     => $int,
					'orderby'  => $str,
					'order'    => $str,
					'page'     => $int,
					'per_page' => $int,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/graph',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'graph' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/post/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'post' ),
				'permission_callback' => array( __CLASS__, 'can_post' ),
				'args'                => array( 'id' => $int ),
			)
		);
		register_rest_route(
			self::NS,
			'/post/(?P<id>\d+)/suggestions',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'suggestions' ),
				'permission_callback' => array( __CLASS__, 'can_post' ),
				'args'                => array(
					'id'  => $int,
					'dir' => $str,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/suggestions/insert',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'insert' ),
				'permission_callback' => static function ( $req ) {
					return current_user_can( 'edit_post', (int) $req['source'] );
				},
				'args'                => array(
					'source'     => $int,
					'target'     => $int,
					'stems'      => $str,
					'occurrence' => $int,
					'text'       => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'items' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/links',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'links' ),
				'permission_callback' => $manage,
				'args'                => array(
					'view'     => $str,
					'source'   => $int,
					'scope'    => $str,
					'status'   => $str,
					'search'   => $str,
					'orderby'  => $str,
					'order'    => $str,
					'page'     => $int,
					'per_page' => $int,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/links/action',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'link_action' ),
				'permission_callback' => $manage,
				'args'                => array(
					'ids'     => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'action'  => $str,
					'new_url' => array(
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
		foreach ( array( 'start', 'step', 'cancel' ) as $op ) {
			register_rest_route(
				self::NS,
				'/scan/' . $op,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'scan_' . $op ),
					'permission_callback' => $manage,
				)
			);
		}
		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'scan_state' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/check/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'check_run' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/reports/(?P<type>anchors|domains|redirects)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'report' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search' ),
				'permission_callback' => $manage,
				'args'                => array( 'q' => $str ),
			)
		);
	}

	/**
	 * Response helper.
	 *
	 * @param mixed $data Data.
	 * @return \WP_REST_Response
	 */
	private static function ok( $data ) {
		return rest_ensure_response( $data );
	}

	/**
	 * GET /stats.
	 *
	 * @return \WP_REST_Response
	 */
	public static function stats() {
		return self::ok( Repository::stats() );
	}

	/**
	 * GET /content.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function content( $req ) {
		return self::ok( Repository::content( $req->get_params() ) );
	}

	/**
	 * GET /graph.
	 *
	 * @return \WP_REST_Response
	 */
	public static function graph() {
		return self::ok( Repository::graph() );
	}

	/**
	 * GET /post/{id}.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post( $req ) {
		$data = Repository::post_detail( (int) $req['id'] );
		if ( ! $data ) {
			return new \WP_Error( 'doruva_lc_not_found', __( 'Content not found.', 'doruva-linkchecker' ), array( 'status' => 404 ) );
		}
		if ( ! self::can_manage() ) {
			// Editors of a single post only see other content they are allowed to read.
			$data['inbound'] = array_values(
				array_filter(
					$data['inbound'],
					static function ( $item ) {
						return current_user_can( 'read_post', (int) $item['id'] );
					}
				)
			);
			foreach ( $data['outbound'] as $i => $item ) {
				if ( $item['target'] && ! current_user_can( 'read_post', (int) $item['target'] ) ) {
					$data['outbound'][ $i ]['title'] = '';
				}
			}
		}
		return self::ok( $data );
	}

	/**
	 * Drop suggestions that involve content the current user may not read.
	 *
	 * @param array $list Suggestions ({ items, related }).
	 * @return array
	 */
	private static function readable_suggestions( array $list ) {
		foreach ( array( 'items', 'related' ) as $key ) {
			if ( empty( $list[ $key ] ) || ! is_array( $list[ $key ] ) ) {
				continue;
			}
			$list[ $key ] = array_values(
				array_filter(
					$list[ $key ],
					static function ( $item ) {
						return isset( $item['source']['id'], $item['target']['id'] )
							&& current_user_can( 'read_post', (int) $item['source']['id'] )
							&& current_user_can( 'read_post', (int) $item['target']['id'] );
					}
				)
			);
		}
		return $list;
	}

	/**
	 * GET /post/{id}/suggestions.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function suggestions( $req ) {
		$id  = (int) $req['id'];
		$dir = (string) $req['dir'];
		$out = array();
		if ( 'outbound' !== $dir ) {
			$out['inbound'] = Suggestions::inbound( $id, 10 );
		}
		if ( 'inbound' !== $dir ) {
			$out['outbound'] = Suggestions::outbound( $id, 10 );
		}
		if ( ! self::can_manage() ) {
			foreach ( array( 'inbound', 'outbound' ) as $key ) {
				if ( isset( $out[ $key ] ) ) {
					$out[ $key ] = self::readable_suggestions( $out[ $key ] );
				}
			}
		}
		$out['indexed'] = isset( Repository::metrics()['nodes'][ $id ] );
		return self::ok( $out );
	}

	/**
	 * POST /suggestions/insert.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function insert( $req ) {
		$stems = array_values( array_filter( explode( ' ', (string) $req['stems'] ), 'strlen' ) );
		if ( ! $stems ) {
			return new \WP_Error( 'doruva_lc_bad_request', __( 'Missing phrase.', 'doruva-linkchecker' ), array( 'status' => 400 ) );
		}
		$text = isset( $req['text'] ) ? wp_specialchars_decode( (string) $req['text'], ENT_QUOTES ) : '';
		$res  = Link_Editor::insert_link( (int) $req['source'], (int) $req['target'], $stems, (int) $req['occurrence'], $text );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 409 ) );
			return $res;
		}
		Indexer::index_post( (int) $req['source'] );
		Indexer::bump();
		return self::ok( $res );
	}

	/**
	 * POST /undo.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo( $req ) {
		$items  = (array) $req['items'];
		$done   = 0;
		$errors = array();
		foreach ( $items as $item ) {
			$pid   = isset( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
			$token = isset( $item['token'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $item['token'] ) : '';
			if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) {
				continue;
			}
			$res = Link_Editor::undo( $pid, $token );
			if ( is_wp_error( $res ) ) {
				$errors[] = $res->get_error_message();
			} else {
				Indexer::index_post( $pid );
				++$done;
			}
		}
		Indexer::bump();
		return self::ok(
			array(
				'undone' => $done,
				'errors' => array_values( array_unique( $errors ) ),
			)
		);
	}

	/**
	 * GET /links.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function links( $req ) {
		return self::ok( Repository::links( $req->get_params() ) );
	}

	/**
	 * POST /links/action.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function link_action( $req ) {
		global $wpdb;
		$t      = Installer::tables();
		$ids    = array_slice( array_filter( array_map( 'absint', (array) $req['ids'] ) ), 0, 200 );
		$action = (string) $req['action'];
		if ( ! $ids ) {
			return new \WP_Error( 'doruva_lc_bad_request', __( 'No links selected.', 'doruva-linkchecker' ), array( 'status' => 400 ) );
		}
		$out = array(
			'changed' => 0,
			'skipped' => 0,
			'undo'    => array(),
			'errors'  => array(),
		);
		switch ( $action ) {
			case 'recheck':
				$out['changed'] = Checker::recheck_ids( $ids );
				break;
			case 'dismiss':
			case 'undismiss':
				foreach ( $ids as $id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $t['urls'], array( 'dismissed' => 'dismiss' === $action ? 1 : 0 ), array( 'id' => $id ) );
					++$out['changed'];
				}
				Indexer::bump();
				break;
			case 'unlink':
			case 'nofollow':
			case 'replace':
			case 'use_final':
			case 'use_suggestion':
				foreach ( $ids as $id ) {
					$op  = $action;
					$new = (string) $req['new_url'];
					if ( 'use_final' === $action || 'use_suggestion' === $action ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['urls']} WHERE id = %d", $id ) );
						if ( ! $row ) {
							continue;
						}
						$item = Repository::url_item( $row );
						$new  = 'use_final' === $action ? (string) $row->final_url : ( $item['suggestion'] ? $item['suggestion']['url'] : '' );
						$op   = 'replace';
					}
					if ( 'replace' === $op && ( '' === $new || ! wp_http_validate_url( $new ) && 0 !== strpos( $new, '/' ) ) ) {
						$out['errors'][] = __( 'Please enter a valid URL.', 'doruva-linkchecker' );
						continue;
					}
					$res             = Link_Editor::apply( $id, $op, $new );
					$out['changed'] += $res['changed'];
					$out['skipped'] += $res['skipped'];
					$out['undo']     = array_merge( $out['undo'], $res['undo'] );
					$out['errors']   = array_merge( $out['errors'], $res['errors'] );
				}
				break;
			default:
				return new \WP_Error( 'doruva_lc_bad_request', __( 'Unknown action.', 'doruva-linkchecker' ), array( 'status' => 400 ) );
		}
		$out['errors'] = array_values( array_unique( $out['errors'] ) );
		return self::ok( $out );
	}

	/**
	 * POST /scan/start.
	 *
	 * @return \WP_REST_Response
	 */
	public static function scan_start() {
		return self::ok( Scanner::start( true ) );
	}

	/**
	 * POST /scan/step.
	 *
	 * @return \WP_REST_Response
	 */
	public static function scan_step() {
		$state = Scanner::step( 3.0, 40 );
		if ( 'done' === $state['status'] ) {
			// Resolve internal URLs that need an HTTP check right away (fast, local).
			Checker::run( 5.0, false );
		}
		return self::ok( $state );
	}

	/**
	 * POST /scan/cancel.
	 *
	 * @return \WP_REST_Response
	 */
	public static function scan_cancel() {
		return self::ok( Scanner::cancel() );
	}

	/**
	 * GET /scan.
	 *
	 * @return \WP_REST_Response
	 */
	public static function scan_state() {
		return self::ok( Scanner::state() );
	}

	/**
	 * POST /check/run.
	 *
	 * @return \WP_REST_Response
	 */
	public static function check_run() {
		return self::ok( Checker::run( 8.0 ) );
	}

	/**
	 * GET /reports/{type}.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function report( $req ) {
		switch ( $req['type'] ) {
			case 'anchors':
				return self::ok( Repository::report_anchors() );
			case 'domains':
				return self::ok( Repository::report_domains() );
			default:
				return self::ok( Repository::report_redirects() );
		}
	}

	/**
	 * GET /search.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function search( $req ) {
		$res = Repository::content(
			array(
				'search'   => (string) $req['q'],
				'per_page' => 10,
				'orderby'  => 'in',
			)
		);
		$out = array();
		foreach ( $res['items'] as $item ) {
			$out[] = array(
				'id'    => $item['id'],
				'title' => $item['title'],
				'url'   => $item['view'],
				'type'  => $item['type'],
			);
		}
		return self::ok( $out );
	}
}
