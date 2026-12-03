<?php
/**
 * Email digest and admin bar indicator.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Notifications (all off by default).
 */
class Notifications {

	const LAST_SENT = 'doruva_lc_digest_sent';

	/**
	 * Register hooks.
	 */
	public static function init() {
		if ( Settings::get( 'admin_bar' ) ) {
			add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		}
	}

	/**
	 * Number of URLs with problems (cached by index version).
	 *
	 * @return int
	 */
	public static function broken_count() {
		$version = (int) get_option( 'doruva_lc_index_version', 0 );
		$cached  = get_transient( 'doruva_lc_broken_count' );
		if ( is_array( $cached ) && isset( $cached['v'] ) && $cached['v'] === $version ) {
			return (int) $cached['c'];
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['urls']} u WHERE u.dismissed = 0 AND u.status IN ('broken','timeout','dns','ssl') AND EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id)" );
		set_transient(
			'doruva_lc_broken_count',
			array(
				'v' => $version,
				'c' => $count,
			),
			DAY_IN_SECONDS
		);
		return $count;
	}

	/**
	 * Admin bar node.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( Plugin::capability() ) || ! Indexer::tables_ready() ) {
			return;
		}
		$count = self::broken_count();
		$bar->add_node(
			array(
				'id'    => 'doruva-lc',
				'title' => '<span class="ab-icon dashicons dashicons-admin-links" aria-hidden="true"></span><span class="ab-label">' . esc_html( number_format_i18n( $count ) ) . '</span>',
				'href'  => admin_url( 'admin.php?page=doruva-linkchecker-broken' ),
				'meta'  => array(
					/* translators: %d: number of broken links */
					'title' => sprintf( _n( '%d broken link', '%d broken links', $count, 'doruva-linkchecker' ), $count ),
				),
			)
		);
	}

	/**
	 * Send the digest when due.
	 *
	 * @param bool $force Send regardless of schedule.
	 * @return bool Whether an email was sent.
	 */
	public static function maybe_send( $force = false ) {
		if ( ! Settings::get( 'email_digest' ) && ! $force ) {
			return false;
		}
		$last  = (int) get_option( self::LAST_SENT, 0 );
		$every = 'daily' === Settings::get( 'email_frequency' ) ? DAY_IN_SECONDS : WEEK_IN_SECONDS;
		if ( ! $force && time() - $last < $every - HOUR_IN_SECONDS ) {
			return false;
		}
		global $wpdb;
		$t     = Installer::tables();
		$since = gmdate( 'Y-m-d H:i:s', $last ? $last : time() - $every );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT u.url, u.status, u.http_code FROM {$t['urls']} u WHERE u.dismissed = 0 AND u.status IN ('broken','timeout','dns','ssl') AND u.created >= %s AND EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id) ORDER BY u.id DESC LIMIT 50", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		update_option( self::LAST_SENT, time(), false );
		$total = self::broken_count();
		if ( ! $rows && ! $force ) {
			return false;
		}
		$to = Settings::get( 'email_to' );
		$to = $to ? $to : get_option( 'admin_email' );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Link report: broken links found', 'doruva-linkchecker' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		/* translators: 1: new broken links, 2: total broken links */
		$body = sprintf( __( 'New broken links: %1$d. Total links with problems: %2$d.', 'doruva-linkchecker' ), count( $rows ), $total ) . "\n\n";
		foreach ( $rows as $row ) {
			$body .= '- ' . $row->url . ' (' . ( $row->http_code ? $row->http_code : strtoupper( $row->status ) ) . ")\n";
		}
		$body .= "\n" . admin_url( 'admin.php?page=doruva-linkchecker-broken' ) . "\n";
		return (bool) wp_mail( $to, $subject, $body );
	}
}
