<?php
/**
 * Resumable batched full scan.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Full scan controller.
 */
class Scanner {

	const OPTION = 'doruva_lc_scan';

	/**
	 * Current state.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'status'   => 'idle',
				'total'    => 0,
				'done'     => 0,
				'last_id'  => 0,
				'started'  => 0,
				'finished' => 0,
				'links'    => 0,
			)
		);
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Count of indexable posts.
	 *
	 * @param int $after_id Only IDs greater than this.
	 * @return int
	 */
	public static function count_posts( $after_id = 0 ) {
		global $wpdb;
		$types    = Settings::post_types();
		$statuses = Settings::statuses();
		$sql      = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID > %d AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( array( (int) $after_id ), $types, $statuses ) ) );
	}

	/**
	 * Next batch of IDs.
	 *
	 * @param int $after_id After ID.
	 * @param int $limit    Limit.
	 * @return int[]
	 */
	private static function next_ids( $after_id, $limit ) {
		global $wpdb;
		$types    = Settings::post_types();
		$statuses = Settings::statuses();
		$sql      = "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY ID ASC LIMIT %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( (int) $after_id ), $types, $statuses, array( (int) $limit ) ) ) ) );
	}

	/**
	 * Start (or restart) a full scan.
	 *
	 * @param bool $restart Restart even when one is running.
	 * @return array State.
	 */
	public static function start( $restart = true ) {
		$state = self::state();
		if ( 'running' === $state['status'] && ! $restart ) {
			return $state;
		}
		$state = array(
			'status'   => 'running',
			'total'    => self::count_posts(),
			'done'     => 0,
			'last_id'  => 0,
			'started'  => time(),
			'finished' => 0,
			'links'    => 0,
		);
		self::save( $state );
		Cron::kick( 20 );
		/**
		 * Fires when a full scan starts.
		 */
		do_action( 'doruva_lc_scan_started' );
		return $state;
	}

	/**
	 * Cancel the running scan.
	 *
	 * @return array
	 */
	public static function cancel() {
		$state           = self::state();
		$state['status'] = 'idle';
		self::save( $state );
		return $state;
	}

	/**
	 * Process one batch.
	 *
	 * @param float $budget Seconds.
	 * @param int   $batch  Max posts.
	 * @return array State.
	 */
	public static function step( $budget = 4.0, $batch = 50 ) {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		Installer::maybe_upgrade();
		$start = microtime( true );
		$ids   = self::next_ids( $state['last_id'], $batch );

		foreach ( $ids as $id ) {
			$state['links']  += Indexer::index_post( $id );
			$state['last_id'] = $id;
			if ( ! wp_using_ext_object_cache() ) {
				// Long CLI/cron runs process many batches in one request; release cached posts.
				wp_cache_delete( $id, 'posts' );
				wp_cache_delete( $id, 'post_meta' );
			}
			++$state['done'];
			if ( microtime( true ) - $start > $budget ) {
				break;
			}
		}

		if ( ! $ids ) {
			Indexer::index_extras();
			self::cleanup();
			Indexer::refresh_where( "l.link_type IN ('internal','media')" );
			$state['status']   = 'done';
			$state['finished'] = time();
			$state['done']     = $state['total'];
			Indexer::bump();
			self::save( $state );
			/**
			 * Fires when a full scan has finished.
			 *
			 * @param array $state Scan state.
			 */
			do_action( 'doruva_lc_scan_finished', $state );
			return $state;
		}
		// Total may change while scanning.
		$state['total'] = max( $state['done'] + self::count_posts( $state['last_id'] ), $state['done'] );
		self::save( $state );
		Indexer::bump();
		return $state;
	}

	/**
	 * Remove rows for sources that are no longer indexable and unreferenced URLs.
	 */
	public static function cleanup() {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( "SELECT DISTINCT source_id FROM {$t['links']} WHERE source_type = 'post' UNION SELECT post_id FROM {$t['posts']}" );
		foreach ( (array) $ids as $id ) {
			if ( ! Indexer::is_indexable( (int) $id ) ) {
				Indexer::remove_source( 'post', (int) $id );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $t['posts'], array( 'post_id' => (int) $id ), array( '%d' ) );
			}
			if ( ! wp_using_ext_object_cache() ) {
				wp_cache_delete( (int) $id, 'posts' ); // Keep memory flat on large sites.
			}
		}
		self::purge_urls();
	}

	/**
	 * Delete URL rows no longer referenced by any link.
	 */
	public static function purge_urls() {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$t['urls']} WHERE id NOT IN (SELECT DISTINCT url_id FROM {$t['links']})" );
	}
}
