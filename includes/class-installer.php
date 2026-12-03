<?php
/**
 * Database installer, activation and deactivation.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Creates and upgrades the custom tables.
 */
class Installer {

	const DB_OPTION = 'doruva_lc_db_version';

	/**
	 * Table names (without prefix).
	 *
	 * @return array<string,string>
	 */
	public static function tables() {
		global $wpdb;
		return array(
			'links' => $wpdb->prefix . 'doruva_lc_links',
			'urls'  => $wpdb->prefix . 'doruva_lc_urls',
			'posts' => $wpdb->prefix . 'doruva_lc_posts',
		);
	}

	/**
	 * Activation callback.
	 */
	public static function activate() {
		self::install();
		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true ); // Read on every request.
		}
		add_filter( 'cron_schedules', array( __NAMESPACE__ . '\Cron', 'schedules' ) );
		Cron::schedule();
		// Kick off an initial background scan.
		Scanner::start( false );
	}

	/**
	 * Deactivation callback.
	 */
	public static function deactivate() {
		Cron::unschedule();
	}

	/**
	 * Create or upgrade tables when the stored version differs.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_OPTION ) !== DORUVA_LC_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Run dbDelta for all tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$t       = self::tables();

		$sql = array();

		$sql[] = "CREATE TABLE {$t['links']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source_type varchar(20) NOT NULL DEFAULT 'post',
  field varchar(100) NOT NULL DEFAULT 'content',
  url_id bigint(20) unsigned NOT NULL DEFAULT 0,
  href text NOT NULL,
  target_id bigint(20) unsigned NOT NULL DEFAULT 0,
  target_kind varchar(20) NOT NULL DEFAULT '',
  link_type varchar(20) NOT NULL DEFAULT 'external',
  anchor text NOT NULL,
  rel varchar(100) NOT NULL DEFAULT '',
  position int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY source (source_type,source_id),
  KEY target_id (target_id),
  KEY url_id (url_id),
  KEY link_type (link_type)
) $charset;";

		$sql[] = "CREATE TABLE {$t['urls']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL DEFAULT '',
  url text NOT NULL,
  host varchar(191) NOT NULL DEFAULT '',
  is_internal tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'unchecked',
  http_code smallint(5) NOT NULL DEFAULT 0,
  final_url text NOT NULL,
  error varchar(255) NOT NULL DEFAULT '',
  dismissed tinyint(1) NOT NULL DEFAULT 0,
  check_count int(10) unsigned NOT NULL DEFAULT 0,
  last_checked datetime DEFAULT NULL,
  created datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status (status),
  KEY host (host)
) $charset;";

		$sql[] = "CREATE TABLE {$t['posts']} (
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  word_count int(10) unsigned NOT NULL DEFAULT 0,
  tokens longtext NOT NULL,
  phrases text NOT NULL,
  content_hash char(32) NOT NULL DEFAULT '',
  indexed_at datetime DEFAULT NULL,
  PRIMARY KEY  (post_id)
) $charset;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( self::DB_OPTION, DORUVA_LC_DB_VERSION, true ); // Read on every request.
	}

	/**
	 * Drop tables and remove all plugin data. Used by uninstall.php.
	 */
	public static function drop_all() {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}
}
