<?php
/**
 * WP-CLI commands.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Manage the Doruva Linkchecker link index.
 */
class Cli {

	/**
	 * Run a full scan of all content.
	 *
	 * ## OPTIONS
	 *
	 * [--check]
	 * : Also check due links afterwards (external only when enabled in settings).
	 *
	 * ## EXAMPLES
	 *
	 *     wp doruva-linkchecker scan
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 */
	public function scan( $args, $assoc_args ) {
		Installer::maybe_upgrade();
		$state    = Scanner::start( true );
		$progress = \WP_CLI\Utils\make_progress_bar( 'Scanning content', max( 1, $state['total'] ) );
		$done     = 0;
		while ( 'running' === $state['status'] ) {
			$state = Scanner::step( 10.0, 100 );
			$progress->tick( max( 0, $state['done'] - $done ) );
			$done = $state['done'];
		}
		$progress->finish();
		$checked = Checker::run( 60.0, false );
		\WP_CLI::success( sprintf( 'Indexed %1$d items, %2$d links. Internal URLs checked over HTTP: %3$d.', $state['total'], $state['links'], $checked['checked'] ) );
		if ( isset( $assoc_args['check'] ) ) {
			$this->check( array(), array() );
		}
	}

	/**
	 * Check links that are due (internal always, external when enabled).
	 *
	 * ## OPTIONS
	 *
	 * [--time=<seconds>]
	 * : Time budget in seconds. Default 120.
	 *
	 * [--external]
	 * : Include external URLs even if external checking is disabled in settings.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 */
	public function check( $args, $assoc_args ) {
		$time     = isset( $assoc_args['time'] ) ? (float) $assoc_args['time'] : 120.0;
		$external = isset( $assoc_args['external'] ) ? true : null;
		$res      = Checker::run( $time, $external );
		\WP_CLI::success( sprintf( 'Checked %1$d URLs, %2$d remaining.', $res['checked'], $res['remaining'] ) );
	}

	/**
	 * Show link health statistics.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json. Default table.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 */
	public function stats( $args, $assoc_args ) {
		$s = Repository::stats();
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			\WP_CLI::line( (string) wp_json_encode( $s ) );
			return;
		}
		$pairs = array(
			'Health score'     => null === $s['score'] ? '-' : $s['score'],
			'Content'          => $s['total'],
			'Orphans'          => $s['counts']['orphan'],
			'Dead ends'        => $s['counts']['deadend'],
			'Weak'             => $s['counts']['weak'],
			'Healthy'          => $s['counts']['healthy'],
			'Avg inbound'      => $s['avg_in'],
			'Avg outbound'     => $s['avg_out'],
			'Links (all)'      => $s['links'],
			'Broken links'     => $s['broken'],
			'Redirected links' => $s['redirects'],
			'Unchecked URLs'   => $s['unchecked'],
		);
		$rows  = array();
		foreach ( $pairs as $metric => $value ) {
			$rows[] = array(
				'metric' => $metric,
				'value'  => $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'metric', 'value' ) );
	}
}
