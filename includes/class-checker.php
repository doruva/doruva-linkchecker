<?php
/**
 * HTTP link checker (internal loopback + opt-in external).
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; names come from Installer::tables() ($wpdb->prefix + fixed suffix), values are prepared. Results are cached via versioned transients where it matters.

/**
 * Checks URL status codes.
 */
class Checker {

	const HOSTS_TRANSIENT = 'doruva_lc_host_times';

	/**
	 * Statuses considered problems.
	 *
	 * @return string[]
	 */
	public static function problem_statuses() {
		return array( 'broken', 'timeout', 'dns', 'ssl' );
	}

	/**
	 * User agent string.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'Mozilla/5.0 (compatible; DoruvaLinkchecker/' . DORUVA_LC_VERSION . '; +' . home_url( '/' ) . ')';
	}

	/**
	 * Select URLs due for checking.
	 *
	 * @param int  $limit    Limit.
	 * @param bool $external Include external URLs.
	 * @param bool $force    Ignore schedule (check everything unchecked first).
	 * @return array
	 */
	public static function due( $limit, $external, $force = false ) {
		global $wpdb;
		$t        = Installer::tables();
		$now      = time();
		$interval = gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS * (int) Settings::get( 'check_interval' ) );
		$broken   = gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS * (int) Settings::get( 'recheck_broken' ) );
		if ( $force ) {
			$interval = gmdate( 'Y-m-d H:i:s', $now + 60 );
			$broken   = $interval;
		}
		$ext_clause = $external ? $wpdb->prepare(
			" OR ( u.is_internal = 0 AND u.status NOT IN ('skipped') AND ( u.status = 'unchecked' OR u.last_checked IS NULL OR ( u.status IN ('ok','redirect') AND u.last_checked < %s ) OR ( u.status IN ('broken','timeout','dns','ssl') AND u.last_checked < %s ) ) )",
			$interval,
			$broken
		) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.id, u.url, u.host, u.is_internal, u.check_count FROM {$t['urls']} u WHERE u.dismissed = 0 AND EXISTS (SELECT 1 FROM {$t['links']} l WHERE l.url_id = u.id) AND ( ( u.is_internal = 1 AND u.status = 'unchecked' ) {$ext_clause} ) ORDER BY u.is_internal DESC, (u.status = 'unchecked') DESC, u.last_checked ASC, u.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			)
		);
	}

	/**
	 * Count URLs waiting for a check.
	 *
	 * @return int
	 */
	public static function count_due() {
		return count( self::due( 1000, (bool) Settings::get( 'check_external' ) ) );
	}

	/**
	 * Run checks within a time budget.
	 *
	 * @param float $budget   Seconds.
	 * @param bool  $external Include external.
	 * @param bool  $force    Force recheck of everything selected.
	 * @return array { checked, remaining }
	 */
	public static function run( $budget = 15.0, $external = null, $force = false ) {
		if ( null === $external ) {
			$external = (bool) Settings::get( 'check_external' );
		}
		$start       = microtime( true );
		$concurrency = max( 1, (int) Settings::get( 'concurrency' ) );
		$delay       = (int) Settings::get( 'host_delay' );
		$hosts       = get_transient( self::HOSTS_TRANSIENT );
		$hosts       = is_array( $hosts ) ? $hosts : array();
		$checked     = 0;
		$skipped     = array();

		while ( microtime( true ) - $start < $budget ) {
			$rows = self::due( 200, $external, false );
			if ( ! $rows ) {
				break;
			}
			$batch      = array();
			$used_hosts = array();
			$now        = microtime( true );
			foreach ( $rows as $row ) {
				if ( isset( $skipped[ $row->id ] ) ) {
					continue;
				}
				$host = $row->host;
				if ( ! $row->is_internal ) {
					if ( isset( $used_hosts[ $host ] ) || ( isset( $hosts[ $host ] ) && $now - $hosts[ $host ] < $delay ) ) {
						continue;
					}
				}
				$used_hosts[ $host ] = true;
				$batch[]             = $row;
				if ( count( $batch ) >= ( $row->is_internal ? min( 2, $concurrency ) : $concurrency ) ) {
					break;
				}
			}
			if ( ! $batch && count( array_diff_key( array_flip( wp_list_pluck( $rows, 'id' ) ), $skipped ) ) === 0 ) {
				break; // Only rows queued for a later retry are left.
			}
			if ( ! $batch ) {
				// Every remaining host is rate-limited: wait briefly if the budget allows, else continue next run.
				if ( $delay > 0 && microtime( true ) - $start + $delay < $budget ) {
					usleep( (int) ( min( $delay, 2 ) * 1000000 ) );
					continue;
				}
				break;
			}
			$results = self::check_many( $batch );
			foreach ( $batch as $row ) {
				$res = isset( $results[ $row->id ] ) ? $results[ $row->id ] : array(
					'status'    => 'broken',
					'code'      => 0,
					'final_url' => '',
					'error'     => 'no_response',
				);
				$res = self::soften_internal( $row, $res );
				if ( 'unchecked' === $res['status'] ) {
					$skipped[ $row->id ] = true; // Retry on a later run.
				}
				self::store( (int) $row->id, $res );
				$hosts[ $row->host ] = microtime( true );
				++$checked;
			}
		}
		set_transient( self::HOSTS_TRANSIENT, array_slice( $hosts, -500, null, true ), HOUR_IN_SECONDS );
		if ( $checked ) {
			Indexer::bump();
		}
		return array(
			'checked'   => $checked,
			'remaining' => count( self::due( 500, $external ) ),
		);
	}

	/**
	 * A loopback request to our own site can time out when the server is busy.
	 * Keep such internal URLs queued for a few retries instead of reporting them.
	 *
	 * @param object $row URL row.
	 * @param array  $res Result.
	 * @return array
	 */
	private static function soften_internal( $row, array $res ) {
		if ( ! empty( $row->is_internal ) && in_array( $res['status'], array( 'timeout', 'error' ), true ) && (int) ( isset( $row->check_count ) ? $row->check_count : 0 ) < 3 ) {
			$res['status'] = 'unchecked';
		}
		return $res;
	}

	/**
	 * Store a check result.
	 *
	 * @param int   $url_id URL ID.
	 * @param array $res    Result.
	 */
	public static function store( $url_id, array $res ) {
		global $wpdb;
		$t = Installer::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t['urls']} SET status = %s, http_code = %d, final_url = %s, error = %s, last_checked = %s, check_count = check_count + 1 WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$res['status'],
				(int) $res['code'],
				(string) $res['final_url'],
				substr( (string) $res['error'], 0, 255 ),
				gmdate( 'Y-m-d H:i:s' ),
				$url_id
			)
		);
		/**
		 * Fires after a URL has been checked.
		 *
		 * @param int   $url_id URL ID.
		 * @param array $res    Result.
		 */
		do_action( 'doruva_lc_url_checked', $url_id, $res );
	}

	/**
	 * Recheck specific URL IDs now (bypasses schedule and opt-in for internal URLs).
	 *
	 * @param int[] $ids URL IDs.
	 * @return int
	 */
	public static function recheck_ids( array $ids ) {
		global $wpdb;
		$t = Installer::tables();
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( "SELECT id, url, host, is_internal FROM {$t['urls']} WHERE id IN ({$in})" );
		$batch   = array();
		$checked = 0;
		foreach ( (array) $rows as $row ) {
			if ( $row->is_internal ) {
				Url_Resolver::flush();
				$c      = Url_Resolver::classify( $row->url, $row->url, 0 );
				$status = $c ? Indexer::static_status( $c ) : null;
				if ( $status ) {
					Indexer::save_status( (int) $row->id, $status );
					++$checked;
					continue;
				}
			} elseif ( ! Settings::get( 'check_external' ) ) {
				continue;
			}
			$batch[] = $row;
		}
		foreach ( array_chunk( $batch, max( 1, (int) Settings::get( 'concurrency' ) ) ) as $chunk ) {
			$results = self::check_many( $chunk );
			foreach ( $chunk as $row ) {
				if ( isset( $results[ $row->id ] ) ) {
					self::store( (int) $row->id, $results[ $row->id ] );
					++$checked;
				}
			}
		}
		Indexer::bump();
		return $checked;
	}

	/**
	 * Check several URLs in parallel (HEAD, then GET fallback).
	 *
	 * @param array $rows Rows with id, url, is_internal.
	 * @return array<int,array> Results keyed by URL ID.
	 */
	public static function check_many( array $rows ) {
		$timeout = (int) Settings::get( 'timeout' );
		$results = array();
		$retry   = array();

		$requests = array();
		$targets  = array();
		foreach ( $rows as $row ) {
			$targets[ $row->id ] = self::request_url( $row );
			if ( ! $row->is_internal ) {
				$problem = self::url_problem( $targets[ $row->id ] );
				if ( '' !== $problem ) {
					$results[ $row->id ] = self::problem_result( $problem );
					continue;
				}
			}
			$requests[ $row->id ] = array(
				'url'     => $targets[ $row->id ],
				'type'    => 'HEAD',
				'headers' => array( 'Accept' => '*/*' ),
			);
		}

		$responses = array();
		if ( class_exists( '\WpOrg\Requests\Requests' ) && count( $requests ) > 1 ) {
			$options = self::request_options( $timeout, false );
			foreach ( $rows as $row ) {
				if ( isset( $requests[ $row->id ] ) && ! $row->is_internal ) {
					// Each request needs its own hooks object; Requests registers its parser on it per request.
					$requests[ $row->id ]['options'] = self::request_options( $timeout, true );
				}
			}
			try {
				$responses = \WpOrg\Requests\Requests::request_multiple( $requests, $options );
			} catch ( \Exception $e ) {
				$responses = array();
			}
		}

		foreach ( $rows as $row ) {
			if ( ! isset( $requests[ $row->id ] ) ) {
				continue; // Blocked or unresolvable; result already set.
			}
			if ( isset( $responses[ $row->id ] ) ) {
				$resp = $responses[ $row->id ];
				if ( $resp instanceof \WpOrg\Requests\Response ) {
					$res = self::from_requests_response( $resp, $targets[ $row->id ] );
				} else {
					$res = self::from_error( $resp instanceof \Exception ? $resp->getMessage() : 'error' );
				}
			} else {
				$res = self::single( $targets[ $row->id ], 'HEAD', $timeout );
			}
			// Fallback to GET when HEAD is not supported or reports an error.
			if ( in_array( $res['status'], array( 'broken' ), true ) || ( 'error' === $res['status'] ) ) {
				$retry[ $row->id ] = $row;
			}
			$results[ $row->id ] = $res;
		}
		foreach ( $retry as $id => $row ) {
			$get = self::single( $targets[ $id ], 'GET', $timeout );
			if ( 'broken' !== $get['status'] || $get['code'] ) {
				$results[ $id ] = $get;
			}
		}
		foreach ( $results as $id => $res ) {
			if ( 'error' === $res['status'] ) {
				$results[ $id ]['status'] = 'broken';
			}
		}
		return $results;
	}

	/**
	 * Requests library options.
	 *
	 * @param int  $timeout  Timeout.
	 * @param bool $external Options for external URLs (IPv4 only, see force_ipv4()).
	 * @return array
	 */
	private static function request_options( $timeout, $external = false ) {
		$options = array(
			'timeout'          => $timeout,
			'connect_timeout'  => min( $timeout, 8 ),
			'useragent'        => self::user_agent(),
			'follow_redirects' => true,
			'redirects'        => 6,
			'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
		);
		// Requests does not apply "verify" to multi handles; set the CA bundle explicitly.
		$ca    = $options['verify'];
		$hooks = new \WpOrg\Requests\Hooks();
		$hooks->register(
			'curl.before_multi_add',
			static function ( &$handle ) use ( $ca, $external ) {
				if ( defined( 'CURLOPT_CAINFO' ) ) {
					curl_setopt( $handle, CURLOPT_CAINFO, $ca ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- works around missing CA option on parallel Requests handles.
				}
				if ( $external ) {
					Checker::force_ipv4( $handle );
				}
			}
		);
		if ( $external ) {
			// Redirect hops are sent as single requests.
			$hooks->register(
				'curl.before_send',
				static function ( &$handle ) {
					Checker::force_ipv4( $handle );
				}
			);
		}
		// Every redirect target must pass the same address checks as the original URL.
		$hooks->register(
			'requests.before_redirect',
			static function ( &$location ) {
				if ( ! Checker::is_home_url( $location ) && '' !== Checker::url_problem( $location ) ) {
					throw new \WpOrg\Requests\Exception( 'Redirect to a blocked address', 'doruva_lc_blocked' );
				}
			}
		);
		$options['hooks'] = $hooks;
		$proxy            = new \WP_HTTP_Proxy();
		if ( $proxy->is_enabled() ) {
			$options['proxy'] = $proxy->use_authentication()
				? array( $proxy->host() . ':' . $proxy->port(), $proxy->username(), $proxy->password() )
				: $proxy->host() . ':' . $proxy->port();
		}
		return $options;
	}

	/**
	 * Single request through the WordPress HTTP API.
	 *
	 * @param string $url     URL.
	 * @param string $method  HEAD|GET.
	 * @param int    $timeout Timeout.
	 * @return array
	 */
	public static function single( $url, $method, $timeout ) {
		$headers = array( 'Accept' => 'text/html,*/*' );
		if ( 'GET' === $method ) {
			// Only the first bytes are needed to confirm the URL works.
			$headers['Range'] = 'bytes=0-65535';
		}
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'user-agent'          => self::user_agent(),
			'limit_response_size' => 65536,
			'headers'             => $headers,
		);
		// Redirects are followed here so that every hop is validated before it is requested.
		$current = $url;
		$redir   = 0;
		while ( true ) {
			$home = self::is_home_url( $current );
			if ( ! $home ) {
				$problem = self::url_problem( $current );
				if ( '' !== $problem ) {
					return self::problem_result( $problem );
				}
				add_action( 'http_api_curl', array( __CLASS__, 'force_ipv4' ) );
			}
			$resp = wp_safe_remote_request( $current, $args );
			if ( ! $home ) {
				remove_action( 'http_api_curl', array( __CLASS__, 'force_ipv4' ) );
			}
			if ( is_wp_error( $resp ) ) {
				return self::from_error( $resp->get_error_message() );
			}
			$code     = (int) wp_remote_retrieve_response_code( $resp );
			$location = wp_remote_retrieve_header( $resp, 'location' );
			$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) && '' !== $location ) {
				if ( $redir >= 6 ) {
					return self::from_error( 'Too many redirects' );
				}
				$current = \WP_Http::make_absolute_url( $location, $current );
				++$redir;
				continue;
			}
			if ( 416 === $code && 'GET' === $method ) {
				$code = 200; // Range not satisfiable: the resource exists but is empty.
			}
			return self::classify_code( $code, $redir, $redir ? $current : '', $url );
		}
	}

	/**
	 * URL to request for a row. Internal URLs are always requested on the
	 * site's own origin, so an alias host can never point the check elsewhere.
	 *
	 * @param object $row URL row.
	 * @return string
	 */
	private static function request_url( $row ) {
		if ( empty( $row->is_internal ) ) {
			return (string) $row->url;
		}
		$parts = wp_parse_url( (string) $row->url );
		$home  = Url_Resolver::home();
		return $home['origin'] . ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * Is the URL on the site's own origin (host and port)?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_home_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! $parts || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$home   = Url_Resolver::home();
		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (string) $parts['port'] : '';
		if ( ( 'http' === $scheme && '80' === $port ) || ( 'https' === $scheme && '443' === $port ) ) {
			$port = '';
		}
		return strtolower( $parts['host'] ) === $home['host'] && $port === $home['port'];
	}

	/**
	 * Check whether an external URL may be requested.
	 *
	 * Only http(s) URLs on the ports allowed by WordPress are accepted, and every
	 * IPv4 address the host resolves to must be public. Loopback, private,
	 * link-local (including cloud metadata), reserved and IPv6 literal hosts are
	 * refused. External requests are made over IPv4 only, see force_ipv4().
	 *
	 * @param string $url URL.
	 * @return string Empty when the URL may be requested, 'dns' when the host does not resolve, 'blocked' otherwise.
	 */
	public static function url_problem( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! $parts || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return 'blocked';
		}
		$host = strtolower( trim( $parts['host'], '.' ) );
		if ( '' === $host || 'localhost' === $host || '.localhost' === substr( $host, -10 ) || false !== strpbrk( $host, ':[]' ) ) {
			return 'blocked';
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ips = array( $host );
		} else {
			$ips = gethostbynamel( $host );
			if ( ! $ips ) {
				return 'dns';
			}
		}
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) && ! apply_filters( 'http_request_host_is_external', false, $host, $url ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				return 'blocked';
			}
		}
		return wp_http_validate_url( $url ) ? '' : 'blocked';
	}

	/**
	 * Result for a URL that is not requested.
	 *
	 * @param string $problem 'dns' or 'blocked'.
	 * @return array
	 */
	private static function problem_result( $problem ) {
		if ( 'dns' === $problem ) {
			return self::from_error( 'Could not resolve host' );
		}
		return array(
			'status'    => 'skipped',
			'code'      => 0,
			'final_url' => '',
			'error'     => 'blocked',
		);
	}

	/**
	 * Restrict a cURL handle to IPv4, so the connection uses the addresses validated in url_problem().
	 *
	 * @param resource|\CurlHandle $handle cURL handle.
	 */
	public static function force_ipv4( $handle ) {
		if ( defined( 'CURLOPT_IPRESOLVE' ) && defined( 'CURL_IPRESOLVE_V4' ) ) {
			curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- no HTTP API option for the address family.
		}
	}

	/**
	 * Result from a Requests response.
	 *
	 * @param \WpOrg\Requests\Response $resp Response.
	 * @param string                   $url  Requested URL.
	 * @return array
	 */
	private static function from_requests_response( $resp, $url ) {
		return self::classify_code( (int) $resp->status_code, (int) $resp->redirects, (string) $resp->url, $url );
	}

	/**
	 * Classify an HTTP code.
	 *
	 * @param int    $code     Status code.
	 * @param int    $redirects Number of redirects followed.
	 * @param string $final    Final URL.
	 * @param string $original Original URL.
	 * @return array
	 */
	private static function classify_code( $code, $redirects, $final, $original ) {
		if ( $code >= 200 && $code < 400 ) {
			$is_redirect = ( $redirects > 0 && $final && $final !== $original ) || $code >= 300;
			return array(
				'status'    => $is_redirect ? 'redirect' : 'ok',
				'code'      => $code,
				'final_url' => $redirects > 0 ? $final : '',
				'error'     => '',
			);
		}
		if ( 0 === $code ) {
			return self::from_error( 'no_response' );
		}
		return array(
			'status'    => 'broken',
			'code'      => $code,
			'final_url' => $redirects > 0 ? $final : '',
			'error'     => 'http_' . $code,
		);
	}

	/**
	 * Map transport errors to statuses.
	 *
	 * @param string $message Error message.
	 * @return array
	 */
	public static function from_error( $message ) {
		$m      = strtolower( (string) $message );
		$status = 'error';
		if ( preg_match( '/curl error 6\b|resolve host|getaddrinfo|name or service|no such host|could not resolve|dns/', $m ) ) {
			$status = 'dns';
		} elseif ( preg_match( '/curl error 28\b|timed out|timeout/', $m ) ) {
			$status = 'timeout';
		} elseif ( preg_match( '/ssl|certificate|curl error (35|51|58|60|77)\b/', $m ) ) {
			$status = 'ssl';
		}
		return array(
			'status'    => $status,
			'code'      => 0,
			'final_url' => '',
			'error'     => substr( (string) $message, 0, 250 ),
		);
	}
}
