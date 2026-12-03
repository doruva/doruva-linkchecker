<?php
/**
 * Background processing with WP-Cron.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Cron scheduling.
 */
class Cron {

	const HOOK       = 'doruva_lc_cron';
	const DAILY_HOOK = 'doruva_lc_daily';
	const LOCK       = 'doruva_lc_cron_lock';
	const CONT_HOOK  = 'doruva_lc_continue';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::CONT_HOOK, array( __CLASS__, 'run' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'daily' ) );
		add_action( 'init', array( __CLASS__, 'ensure' ) );
	}

	/**
	 * Custom interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['doruva_lc_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (Doruva Linkchecker)', 'doruva-linkchecker' ),
		);
		return $schedules;
	}

	/**
	 * Schedule events.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'doruva_lc_15min', self::HOOK );
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Make sure events exist (e.g. after migration).
	 */
	public static function ensure() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			self::schedule();
		}
	}

	/**
	 * Remove events.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::CONT_HOOK );
	}

	/**
	 * Ask WP-Cron to continue background work shortly.
	 *
	 * @param int $delay Seconds.
	 */
	public static function kick( $delay = 30 ) {
		if ( ! wp_next_scheduled( self::CONT_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::CONT_HOOK );
		}
	}

	/**
	 * Background work: continue scans and check links.
	 */
	public static function run() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );
		$start = microtime( true );
		$state = Scanner::state();
		while ( 'running' === $state['status'] && microtime( true ) - $start < 20 ) {
			$state = Scanner::step( 5.0, 50 );
		}
		$left = max( 5, 40 - ( microtime( true ) - $start ) );
		$res  = Checker::run( $left );
		delete_transient( self::LOCK );
		if ( 'running' === $state['status'] || $res['remaining'] > 0 ) {
			self::kick( 60 );
		}
	}

	/**
	 * Daily maintenance.
	 */
	public static function daily() {
		Scanner::purge_urls();
		// Trim stale undo data.
		$days = (int) Settings::get( 'retention_days' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", Link_Editor::UNDO_META ) );
		foreach ( (array) $rows as $row ) {
			$stack = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $stack ) ) {
				continue;
			}
			$keep = array_values(
				array_filter(
					$stack,
					static function ( $e ) use ( $days ) {
						return isset( $e['time'] ) && $e['time'] > time() - $days * DAY_IN_SECONDS;
					}
				)
			);
			if ( $keep ) {
				update_post_meta( (int) $row->post_id, Link_Editor::UNDO_META, wp_slash( $keep ) );
			} else {
				delete_post_meta( (int) $row->post_id, Link_Editor::UNDO_META );
			}
		}
		Notifications::maybe_send();
	}
}
