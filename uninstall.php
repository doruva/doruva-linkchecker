<?php
/**
 * Uninstall cleanup.
 *
 * @package Doruva\Linkchecker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
defined( 'ABSPATH' ) || exit;

/**
 * Remove plugin data for the current site.
 */
function doruva_lc_uninstall_site() {
	global $wpdb;
	$settings = get_option( 'doruva_lc_settings', array() );
	wp_clear_scheduled_hook( 'doruva_lc_cron' );
	wp_clear_scheduled_hook( 'doruva_lc_daily' );
	wp_clear_scheduled_hook( 'doruva_lc_continue' );
	if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
		return;
	}
	foreach ( array( 'doruva_lc_links', 'doruva_lc_urls', 'doruva_lc_posts' ) as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared
	}
	foreach ( array( 'doruva_lc_settings', 'doruva_lc_db_version', 'doruva_lc_scan', 'doruva_lc_index_version', 'doruva_lc_digest_sent' ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'doruva_lc_metrics', 'doruva_lc_broken_hashes', 'doruva_lc_broken_count', 'doruva_lc_host_times', 'doruva_lc_cron_lock' ) as $transient ) {
		delete_transient( $transient );
	}
	delete_post_meta_by_key( '_doruva_lc_undo' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $doruva_lc_site_id ) {
		switch_to_blog( $doruva_lc_site_id );
		doruva_lc_uninstall_site();
		restore_current_blog();
	}
} else {
	doruva_lc_uninstall_site();
}
