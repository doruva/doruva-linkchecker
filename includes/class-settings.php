<?php
/**
 * Settings storage and sanitization.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings.
 */
class Settings {

	const OPTION = 'doruva_lc_settings';

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		return array(
			'post_types'       => $types ? $types : array( 'post', 'page' ),
			'statuses'         => array( 'publish' ),
			'scan_menus'       => 1,
			'scan_widgets'     => 1,
			'scan_meta'        => 0,
			'meta_keys'        => '',
			'internal_domains' => '',
			'exclude_urls'     => '',
			'exclude_posts'    => '',
			'check_external'   => 0,
			'check_interval'   => 72,
			'recheck_broken'   => 24,
			'timeout'          => 10,
			'concurrency'      => 4,
			'host_delay'       => 2,
			'weak_max'         => 1,
			'frontend_strike'  => 0,
			'admin_bar'        => 0,
			'email_digest'     => 0,
			'email_frequency'  => 'weekly',
			'email_to'         => '',
			'retention_days'   => 30,
			'keep_data'        => 0,
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Reset the in-memory cache.
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Included post types (filtered to existing ones).
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array_values( array_filter( (array) self::get( 'post_types' ), 'post_type_exists' ) );
		/**
		 * Filter the post types that are indexed.
		 *
		 * @param string[] $types Post types.
		 */
		return (array) apply_filters( 'doruva_lc_post_types', $types ? $types : array( 'post', 'page' ) );
	}

	/**
	 * Included post statuses.
	 *
	 * @return string[]
	 */
	public static function statuses() {
		$statuses = array_values( array_intersect( (array) self::get( 'statuses' ), array( 'publish', 'private' ) ) );
		return $statuses ? $statuses : array( 'publish' );
	}

	/**
	 * Excluded post IDs.
	 *
	 * @return int[]
	 */
	public static function excluded_posts() {
		$ids = wp_parse_id_list( (string) self::get( 'exclude_posts' ) );
		return array_values( array_filter( $ids ) );
	}

	/**
	 * Excluded URL patterns as regular expressions.
	 *
	 * @return string[]
	 */
	public static function excluded_url_patterns() {
		$lines = preg_split( '/\r\n|\r|\n/', (string) self::get( 'exclude_urls' ) );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$out[] = '#' . str_replace( '\*', '.*', preg_quote( $line, '#' ) ) . '#i';
		}
		return $out;
	}

	/**
	 * Is a URL excluded from checking?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_url_excluded( $url ) {
		foreach ( self::excluded_url_patterns() as $re ) {
			if ( preg_match( $re, $url ) ) {
				return true;
			}
		}
		return (bool) apply_filters( 'doruva_lc_is_url_excluded', false, $url );
	}

	/**
	 * Additional hosts treated as internal.
	 *
	 * @return string[]
	 */
	public static function internal_hosts() {
		$lines = preg_split( '/[\s,]+/', (string) self::get( 'internal_domains' ) );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = strtolower( trim( $line ) );
			if ( '' === $line ) {
				continue;
			}
			$host = wp_parse_url( false === strpos( $line, '//' ) ? 'http://' . $line : $line, PHP_URL_HOST );
			if ( $host ) {
				$out[] = preg_replace( '/^www\./', '', $host );
			}
		}
		return $out;
	}

	/**
	 * Custom field keys to scan.
	 *
	 * @return string[]
	 */
	public static function meta_keys() {
		if ( ! self::get( 'scan_meta' ) ) {
			return array();
		}
		$keys = preg_split( '/[\s,]+/', (string) self::get( 'meta_keys' ) );
		return array_values( array_filter( array_map( 'sanitize_key', $keys ) ) );
	}

	/**
	 * Sanitize callback for register_setting.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$input    = is_array( $input ) ? $input : array();
		$out      = array();

		$all_types         = get_post_types( array( 'public' => true ) );
		$out['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', (array) ( isset( $input['post_types'] ) ? $input['post_types'] : array() ) ), $all_types ) );
		if ( ! $out['post_types'] ) {
			$out['post_types'] = $defaults['post_types'];
		}
		$out['statuses'] = array_values( array_intersect( array_map( 'sanitize_key', (array) ( isset( $input['statuses'] ) ? $input['statuses'] : array() ) ), array( 'publish', 'private' ) ) );
		if ( ! $out['statuses'] ) {
			$out['statuses'] = array( 'publish' );
		}

		foreach ( array( 'scan_menus', 'scan_widgets', 'scan_meta', 'check_external', 'frontend_strike', 'admin_bar', 'email_digest', 'keep_data' ) as $bool ) {
			$out[ $bool ] = empty( $input[ $bool ] ) ? 0 : 1;
		}

		$out['meta_keys']        = implode( ', ', array_filter( array_map( 'sanitize_key', preg_split( '/[\s,]+/', isset( $input['meta_keys'] ) ? (string) $input['meta_keys'] : '' ) ) ) );
		$out['internal_domains'] = sanitize_textarea_field( isset( $input['internal_domains'] ) ? $input['internal_domains'] : '' );
		$out['exclude_urls']     = sanitize_textarea_field( isset( $input['exclude_urls'] ) ? $input['exclude_urls'] : '' );
		$out['exclude_posts']    = implode( ', ', wp_parse_id_list( isset( $input['exclude_posts'] ) ? $input['exclude_posts'] : '' ) );

		$ranges = array(
			'check_interval' => array( 6, 720 ),
			'recheck_broken' => array( 1, 720 ),
			'timeout'        => array( 3, 60 ),
			'concurrency'    => array( 1, 10 ),
			'host_delay'     => array( 0, 30 ),
			'weak_max'       => array( 1, 5 ),
			'retention_days' => array( 1, 365 ),
		);
		foreach ( $ranges as $key => $range ) {
			$val         = isset( $input[ $key ] ) ? absint( $input[ $key ] ) : $defaults[ $key ];
			$out[ $key ] = max( $range[0], min( $range[1], $val ) );
		}

		$out['email_frequency'] = ( isset( $input['email_frequency'] ) && in_array( $input['email_frequency'], array( 'daily', 'weekly' ), true ) ) ? $input['email_frequency'] : 'weekly';
		$out['email_to']        = isset( $input['email_to'] ) ? implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,]+/', (string) $input['email_to'] ) ) ) ) : '';

		self::$cache = null;

		/**
		 * Filter sanitized settings (extension point for add-ons).
		 *
		 * @param array $out   Sanitized settings.
		 * @param array $input Raw input.
		 */
		return apply_filters( 'doruva_lc_sanitize_settings', $out, $input );
	}
}
