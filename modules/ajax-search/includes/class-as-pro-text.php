<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Text handling shared by the index and the query side: tokens, a light
 * English stemmer, stop words and synonyms (both from the Settings tab).
 *
 * The stemmer is deliberately small: plurals and the common -ing / -ed
 * endings, with the doubled consonant undone (running → run). The same
 * function runs on the indexed text and on the query, so what matters is
 * that both sides agree, not linguistic perfection. Other languages keep
 * their words as typed (the stemmer only touches ASCII words).
 */
class Wing_Suite_Pro_AS_Text {

	/** Lower-case word tokens of a text (tags and entities gone), capped. */
	public static function tokens( $text, $cap = 20000 ) {
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		$words = preg_split( '/\s+/u', trim( (string) $text ) );
		$out   = array();
		foreach ( (array) $words as $w ) {
			if ( mb_strlen( $w ) >= 2 && mb_strlen( $w ) <= 64 ) {
				$out[] = $w;
				if ( count( $out ) >= $cap ) {
					break;
				}
			}
		}
		return $out;
	}

	/** The stem of one word (ASCII words only). */
	public static function stem( $w ) {
		if ( ! preg_match( '/^[a-z]+$/', $w ) || strlen( $w ) < 4 ) {
			return $w;
		}
		$len = strlen( $w );
		if ( substr( $w, -3 ) === 'ies' && $len > 4 ) {
			$w = substr( $w, 0, -3 ) . 'y';
		} elseif ( substr( $w, -4 ) === 'sses' ) {
			$w = substr( $w, 0, -2 );
		} elseif ( substr( $w, -2 ) === 'es' && $len > 4 && in_array( $w[ $len - 3 ], array( 's', 'x', 'z', 'h' ), true ) ) {
			$w = substr( $w, 0, -2 );
		} elseif ( substr( $w, -1 ) === 's' && substr( $w, -2 ) !== 'ss' && substr( $w, -2 ) !== 'us' && substr( $w, -2 ) !== 'is' ) {
			$w = substr( $w, 0, -1 );
		}
		$len = strlen( $w );
		if ( substr( $w, -3 ) === 'ing' && $len > 5 ) {
			$w = self::undouble( substr( $w, 0, -3 ) );
		} elseif ( substr( $w, -2 ) === 'ed' && $len > 4 ) {
			$w = self::undouble( substr( $w, 0, -2 ) );
		}
		return $w;
	}

	private static function undouble( $w ) {
		$len = strlen( $w );
		if ( $len > 3 && $w[ $len - 1 ] === $w[ $len - 2 ] && ! in_array( $w[ $len - 1 ], array( 'l', 's', 'z' ), true ) ) {
			return substr( $w, 0, -1 );
		}
		return $w;
	}

	/** Stemmed tokens, one string with a space at each end (so " word" matches a word start). */
	public static function indexed( $tokens ) {
		if ( ! $tokens ) {
			return '';
		}
		return ' ' . implode( ' ', array_map( array( __CLASS__, 'stem' ), $tokens ) ) . ' ';
	}

	/** The stop words from the Settings tab, as a lookup. */
	public static function stop_words() {
		static $stop = null;
		if ( null === $stop ) {
			$stop = array();
			foreach ( preg_split( '/[\s,;]+/u', mb_strtolower( (string) WINGSUITE_AS_Helper::get( 'stop_words', '' ), 'UTF-8' ) ) as $w ) {
				$w = trim( $w );
				if ( '' !== $w ) {
					$stop[ $w ] = true;
				}
			}
		}
		return $stop;
	}

	/** word => [ every word of its synonym group ], from the Settings tab. */
	public static function synonyms() {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			foreach ( preg_split( '/[\r\n]+/', (string) WINGSUITE_AS_Helper::get( 'synonyms', '' ) ) as $line ) {
				$group = array();
				foreach ( explode( ',', mb_strtolower( $line, 'UTF-8' ) ) as $w ) {
					$w = trim( $w );
					if ( '' !== $w ) {
						$group[] = $w;
					}
				}
				$group = array_values( array_unique( $group ) );
				if ( count( $group ) > 1 ) {
					foreach ( $group as $w ) {
						$map[ $w ] = isset( $map[ $w ] ) ? array_values( array_unique( array_merge( $map[ $w ], $group ) ) ) : $group;
					}
				}
			}
		}
		return $map;
	}

	/**
	 * Expand the query terms: drop stop words (unless nothing would be left),
	 * add synonyms as alternatives, and, for the index, the stems.
	 *
	 * @param array $terms  Free's terms (strings).
	 * @param bool  $stems  Add stems (index path with "match word endings" on).
	 */
	public static function expand( $terms, $stems ) {
		$stop = self::stop_words();
		$syn  = self::synonyms();
		$kept = array();
		foreach ( $terms as $t ) {
			$word = mb_strtolower( is_array( $t ) ? (string) reset( $t ) : (string) $t, 'UTF-8' );
			if ( '' === $word || isset( $stop[ $word ] ) ) {
				continue;
			}
			$kept[] = $word;
		}
		if ( ! $kept ) {
			$kept = array_map( function ( $t ) {
				return mb_strtolower( is_array( $t ) ? (string) reset( $t ) : (string) $t, 'UTF-8' );
			}, $terms );
		}
		$out = array();
		foreach ( $kept as $word ) {
			$alts = array( $word );
			if ( isset( $syn[ $word ] ) ) {
				$alts = array_values( array_unique( array_merge( $alts, $syn[ $word ] ) ) );
			}
			if ( $stems ) {
				$stemmed = array();
				foreach ( $alts as $a ) {
					$stemmed[] = self::stem( $a );
				}
				$alts = array_values( array_unique( array_merge( $alts, $stemmed ) ) );
			}
			$out[] = 1 === count( $alts ) ? $alts[0] : $alts;
		}
		return $out;
	}
}
