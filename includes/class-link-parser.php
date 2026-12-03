<?php
/**
 * Extracts links from HTML.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * HTML link parser.
 */
class Link_Parser {

	/**
	 * Regex matching anchor elements.
	 */
	const ANCHOR_RE = '#<a\b([^>]*)>(.*?)</a\s*>#is';

	/**
	 * Read an attribute value from an attribute string.
	 *
	 * @param string $attrs Attribute string.
	 * @param string $name  Attribute name.
	 * @return string|null
	 */
	public static function attr( $attrs, $name ) {
		if ( preg_match( '#(?:^|\s)' . preg_quote( $name, '#' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $attrs, $m ) ) {
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				return $m[3];
			}
			if ( isset( $m[2] ) && '' !== $m[2] ) {
				return $m[2];
			}
			return $m[1];
		}
		return null;
	}

	/**
	 * Extract links.
	 *
	 * @param string $html HTML.
	 * @return array<int,array{href:string,anchor:string,rel:string}>
	 */
	public static function extract( $html ) {
		$links = array();
		if ( '' === (string) $html || false === stripos( $html, '<a' ) ) {
			return $links;
		}
		// Ignore commented-out markup but keep block delimiters harmless.
		$html = preg_replace( '#<!--(?!\s*/?wp:).*?-->#s', '', $html );
		if ( ! preg_match_all( self::ANCHOR_RE, $html, $matches, PREG_SET_ORDER ) ) {
			return $links;
		}
		foreach ( $matches as $m ) {
			$href = self::attr( $m[1], 'href' );
			if ( null === $href ) {
				continue;
			}
			$anchor = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $m[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' === $anchor && preg_match( '#<img\b[^>]*>#i', $m[2], $img ) ) {
				$alt    = self::attr( $img[0], 'alt' );
				$anchor = '[img] ' . ( $alt ? html_entity_decode( $alt, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '' );
			}
			$rel     = strtolower( (string) self::attr( $m[1], 'rel' ) );
			$rel     = implode( ' ', array_intersect( preg_split( '/\s+/', $rel ), array( 'nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer' ) ) );
			$links[] = array(
				'href'   => $href,
				'anchor' => function_exists( 'mb_substr' ) ? mb_substr( $anchor, 0, 250 ) : substr( $anchor, 0, 250 ),
				'rel'    => $rel,
			);
		}
		return $links;
	}
}
