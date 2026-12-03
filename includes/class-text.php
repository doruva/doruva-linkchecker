<?php
/**
 * Turkish-aware text processing: lowercasing, folding, stemming, stopwords.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Text utilities.
 */
class Text {

	/**
	 * Character variants used to build accent/case-insensitive patterns.
	 *
	 * @var array<string,string>
	 */
	private static $variants = array(
		'i' => 'iIİı',
		'c' => 'cCçÇ',
		's' => 'sSşŞ',
		'g' => 'gGğĞ',
		'o' => 'oOöÖ',
		'u' => 'uUüÜ',
	);

	/**
	 * Lowercase with Turkish rules (I -> ı, İ -> i).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function lower( $text ) {
		$text = str_replace( array( 'İ', 'I' ), array( 'i', 'ı' ), (string) $text );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Fold Turkish letters to ASCII for robust matching (after lower()).
	 *
	 * @param string $text Lowercase text.
	 * @return string
	 */
	public static function fold( $text ) {
		return strtr(
			$text,
			array(
				'ı' => 'i',
				'ç' => 'c',
				'ş' => 's',
				'ğ' => 'g',
				'ö' => 'o',
				'ü' => 'u',
				'â' => 'a',
				'î' => 'i',
				'û' => 'u',
				'é' => 'e',
				'è' => 'e',
				'á' => 'a',
				'ä' => 'a',
			)
		);
	}

	/**
	 * Stopwords (folded), Turkish and English.
	 *
	 * @return array<string,bool>
	 */
	public static function stopwords() {
		static $list = null;
		if ( null === $list ) {
			$tr   = 've veya ile ama fakat ancak ki de da mi mu bu su o bir iki uc icin gibi kadar daha cok en cok az her hic hep tum butun bazi baska diger olan olarak oldu olur olmak olmasi olan ise ya yani ne neden nasil niye hangi nerede kim ben sen biz siz onlar bunu sunu onu bunun onun bize size ona buna sana bana benim senin bizim sizin icinde uzerine uzerinde sonra once simdi artik bile yine hem dahi diye ayni sadece yalnizca zaten belki mi mu var yok degil gore dolayi karsi beri itibaren rağmen ragmen nedeniyle ile birlikte ayrica ise iste sey seyler sekilde bircok birkac biri birisi icerisinde arasinda olarak olan bunlar sunlar orada burada boyle soyle oyle cunku eger ki mi idi imis ise iken edilen eden etmek yapmak yapilan yeni';
			$en   = 'a an the and or but if then else of to in on at by for with from as is are was were be been being it its this that these those there here which who whom whose what when where why how all any both each few more most other some such no nor not only own same so than too very can will just should now i you he she we they me him her us them my your his our their do does did doing have has had having about above after again against below between into through during before under over out up down off once also get got how use using used one two new';
			$list = array_fill_keys( array_merge( explode( ' ', $tr ), explode( ' ', $en ) ), true );
			/**
			 * Filter stopwords (folded, lowercase).
			 *
			 * @param array<string,bool> $list Stopwords.
			 */
			$list = (array) apply_filters( 'doruva_lc_stopwords', $list );
		}
		return $list;
	}

	/**
	 * Split text into raw lowercase word tokens (not folded).
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	public static function words( $text ) {
		$text = self::lower( $text );
		$text = preg_replace( "/['’`]\p{L}*/u", '', $text ); // Drop Turkish case suffix after apostrophe (WordPress'in).
		preg_match_all( '/[\p{L}\p{N}]+/u', (string) $text, $m );
		return $m[0];
	}

	/**
	 * Stem a folded lowercase word.
	 *
	 * @param string $word Folded word.
	 * @return string
	 */
	public static function stem( $word ) {
		$len = strlen( $word );
		if ( $len < 4 || is_numeric( $word ) ) {
			return $word;
		}
		static $tr = array( 'lerinden', 'larindan', 'lerinde', 'larinda', 'lerine', 'larina', 'lerini', 'larini', 'nizin', 'leri', 'lari', 'imiz', 'iniz', 'ler', 'lar', 'nin', 'nun', 'den', 'dan', 'ten', 'tan', 'nde', 'nda', 'yla', 'yle', 'niz', 'miz', 'ini', 'unu', 'ina', 'ine', 'si', 'su', 'yi', 'yu', 'ni', 'nu', 'na', 'ne', 'de', 'da', 'in', 'un', 'i', 'u', 'e', 'a' );
		static $en = array( 'ings', 'ing', 'ies', 'es', 'ed', 's' );
		// Strip up to two suffixes so that inflected and bare forms converge (eklentileri, eklenti -> eklent).
		for ( $pass = 0; $pass < 3; $pass++ ) {
			$len     = strlen( $word );
			$changed = false;
			foreach ( array( $tr, $en ) as $list ) {
				foreach ( $list as $suffix ) {
					$sl = strlen( $suffix );
					if ( $len - $sl >= ( 1 === $sl ? 3 : 4 ) && substr( $word, -$sl ) === $suffix ) {
						$word    = substr( $word, 0, -$sl );
						$changed = true;
						break 2;
					}
				}
			}
			if ( ! $changed ) {
				break;
			}
		}
		return $word;
	}

	/**
	 * Tokenize to stems, removing stopwords and short tokens.
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	public static function stems( $text ) {
		$stop = self::stopwords();
		$out  = array();
		foreach ( self::words( $text ) as $w ) {
			$f = self::fold( $w );
			if ( isset( $stop[ $f ] ) || strlen( $f ) < 3 || is_numeric( $f ) ) {
				continue;
			}
			$out[] = self::stem( $f );
		}
		return $out;
	}

	/**
	 * Term frequency map of stems.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max entries.
	 * @return array<string,int>
	 */
	public static function frequencies( $text, $limit = 400 ) {
		$freq = array_count_values( self::stems( $text ) );
		arsort( $freq );
		return array_slice( $freq, 0, $limit, true );
	}

	/**
	 * Convert HTML content to plain text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( $html ) {
		$html = preg_replace( '#<!--.*?-->#s', ' ', (string) $html );
		$html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html );
		$html = preg_replace( '#<(br|/p|/h[1-6]|/li|/div|/blockquote)\b[^>]*>#i', "$0\n", $html );
		$text = wp_strip_all_tags( $html, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text ) );
	}

	/**
	 * Word count of plain text (Unicode-aware).
	 *
	 * @param string $text Plain text.
	 * @return int
	 */
	public static function word_count( $text ) {
		return (int) preg_match_all( '/[\p{L}\p{N}]+(?:[\'’-][\p{L}\p{N}]+)*/u', (string) $text );
	}

	/**
	 * Build a case/diacritic-insensitive regex fragment for a folded stem.
	 *
	 * @param string $stem Folded stem.
	 * @return string
	 */
	public static function stem_pattern( $stem ) {
		$out   = '';
		$chars = preg_split( '//u', $stem, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $chars as $ch ) {
			if ( isset( self::$variants[ $ch ] ) ) {
				$out .= '[' . self::$variants[ $ch ] . ']';
			} else {
				$out .= preg_quote( $ch, '/' );
			}
		}
		return $out;
	}

	/**
	 * Regex that matches a phrase of stems as consecutive words in text.
	 * Each word may carry a suffix (Turkish agglutination, English plurals).
	 *
	 * @param string[] $stems Folded stems.
	 * @return string
	 */
	public static function phrase_regex( array $stems ) {
		$parts = array();
		foreach ( $stems as $stem ) {
			$parts[] = self::stem_pattern( $stem ) . '[\p{L}\p{M}]*';
		}
		return '/(?<![\p{L}\p{N}])' . implode( '(?:[\s\x{00A0}\-]+)', $parts ) . '(?![\p{L}\p{N}])/iu';
	}

	/**
	 * Key phrases describing a post (used as anchors for suggestions).
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int,array{stems:string[],label:string,weight:int}>
	 */
	public static function key_phrases( $post ) {
		$phrases = array();
		$stop    = self::stopwords();
		$add     = function ( $text, $weight ) use ( &$phrases, $stop ) {
			$stems = array();
			foreach ( self::words( $text ) as $w ) {
				$f = self::fold( $w );
				if ( isset( $stop[ $f ] ) || strlen( $f ) < 2 ) {
					continue;
				}
				$stems[] = self::stem( $f );
			}
			if ( ! $stems || count( $stems ) > 6 ) {
				return;
			}
			if ( 1 === count( $stems ) && strlen( $stems[0] ) < 4 ) {
				return;
			}
			$key = implode( ' ', $stems );
			if ( ! isset( $phrases[ $key ] ) || $phrases[ $key ]['weight'] < $weight ) {
				$phrases[ $key ] = array(
					'stems'  => $stems,
					'label'  => trim( $text ),
					'weight' => $weight,
				);
			}
		};

		// Focus keywords from popular SEO plugins (read only).
		foreach ( array( '_yoast_wpseo_focuskw', 'rank_math_focus_keyword', '_aioseo_keywords', '_doruva_seo_focus_keyword' ) as $meta ) {
			$val = get_post_meta( $post->ID, $meta, true );
			if ( is_string( $val ) && '' !== $val ) {
				foreach ( explode( ',', $val ) as $kw ) {
					$add( $kw, 100 );
				}
			}
		}

		$title = wp_strip_all_tags( get_the_title( $post ) );
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Title parts split by separators ("Topic: subtitle", "A – B").
		$add( $title, 80 );
		foreach ( preg_split( '/\s*[:\-–—|?!.,]\s+/u', $title ) as $part ) {
			$add( $part, 60 );
		}
		// Bigrams from title.
		$tw = array();
		foreach ( self::words( $title ) as $w ) {
			$f = self::fold( $w );
			if ( ! isset( $stop[ $f ] ) && strlen( $f ) >= 2 && ! is_numeric( $f ) ) {
				$tw[] = $w;
			} else {
				$tw[] = null;
			}
		}
		$n = count( $tw );
		for ( $i = 0; $i < $n - 1; $i++ ) {
			if ( null !== $tw[ $i ] && null !== $tw[ $i + 1 ] ) {
				$add( $tw[ $i ] . ' ' . $tw[ $i + 1 ], 40 );
				if ( $i < $n - 2 && null !== $tw[ $i + 2 ] ) {
					$add( $tw[ $i ] . ' ' . $tw[ $i + 1 ] . ' ' . $tw[ $i + 2 ], 50 );
				}
			}
		}
		// Tags.
		$tags = get_the_terms( $post, 'post_tag' );
		if ( is_array( $tags ) ) {
			foreach ( $tags as $tag ) {
				$add( $tag->name, 30 );
			}
		}
		// Long single title words.
		foreach ( $tw as $w ) {
			if ( null !== $w && strlen( self::fold( $w ) ) >= 6 ) {
				$add( $w, 15 );
			}
		}

		/**
		 * Filter key phrases for a post (extension point for AI add-ons).
		 *
		 * @param array    $phrases Phrases keyed by stem string.
		 * @param \WP_Post $post    Post.
		 */
		$phrases = (array) apply_filters( 'doruva_lc_key_phrases', $phrases, $post );
		uasort(
			$phrases,
			static function ( $a, $b ) {
				return $b['weight'] - $a['weight'];
			}
		);
		return array_values( $phrases );
	}
}
