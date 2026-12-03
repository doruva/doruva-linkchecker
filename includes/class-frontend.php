<?php
/**
 * Optional frontend marking of broken links.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Frontend integration (off by default).
 */
class Frontend {

	/**
	 * Register hooks.
	 */
	public static function init() {
		if ( ! Settings::get( 'frontend_strike' ) || is_admin() ) {
			return;
		}
		add_filter( 'the_content', array( __CLASS__, 'mark' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	/**
	 * Inline style for marked links.
	 */
	public static function style() {
		wp_register_style( 'doruva-lc-front', false, array(), DORUVA_LC_VERSION );
		wp_enqueue_style( 'doruva-lc-front' );
		wp_add_inline_style( 'doruva-lc-front', 'a.doruva-lc-broken{text-decoration:line-through;opacity:.75}' );
	}

	/**
	 * Hashes of broken URLs.
	 *
	 * @return array<string,bool>
	 */
	private static function broken_hashes() {
		$version = (int) get_option( 'doruva_lc_index_version', 0 );
		$cached  = get_transient( 'doruva_lc_broken_hashes' );
		if ( is_array( $cached ) && isset( $cached['v'] ) && $cached['v'] === $version ) {
			return $cached['h'];
		}
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hashes = $wpdb->get_col( "SELECT url_hash FROM {$t['urls']} WHERE dismissed = 0 AND status IN ('broken','timeout','dns','ssl')" );
		$map    = array_fill_keys( (array) $hashes, true );
		set_transient(
			'doruva_lc_broken_hashes',
			array(
				'v' => $version,
				'h' => $map,
			),
			DAY_IN_SECONDS
		);
		return $map;
	}

	/**
	 * Add a class to broken links in content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function mark( $content ) {
		if ( false === stripos( (string) $content, '<a' ) || ! Indexer::tables_ready() ) {
			return $content;
		}
		$hashes = self::broken_hashes();
		if ( ! $hashes ) {
			return $content;
		}
		$base = (string) get_permalink();
		$proc = new \WP_HTML_Tag_Processor( $content );
		while ( $proc->next_tag( 'a' ) ) {
			$href = $proc->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$norm = Url_Resolver::normalize( $href, $base );
			if ( $norm && empty( $norm['anchor'] ) && isset( $hashes[ md5( $norm['url'] ) ] ) ) {
				$proc->add_class( 'doruva-lc-broken' );
			}
		}
		return $proc->get_updated_html();
	}
}
