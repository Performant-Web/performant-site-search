<?php
/**
 * Typo helpers (SPEC §8 F4, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

/**
 * Pure functions, no database.
 */
final class Typos {

	/**
	 * The distinct runs of 3 characters of "$word$", in order of first appearance.
	 *
	 * @param string $word A word from the Tokenizer.
	 * @return string[]
	 */
	public static function trigrams( string $word ): array {
		$padded = '$' . $word . '$';
		$last   = mb_strlen( $padded, 'UTF-8' ) - 3;
		$grams  = array();
		for ( $i = 0; $i <= $last; $i++ ) {
			$grams[ mb_substr( $padded, $i, 3, 'UTF-8' ) ] = true;
		}
		return array_map( 'strval', array_keys( $grams ) );
	}

	/**
	 * Levenshtein distance counted in characters. Insertions, deletions and
	 * substitutions cost 1; a swap costs 2 (see swaps()). Stops early once every
	 * cell of a row is above $max, so a hostile query costs no more than a normal one.
	 *
	 * PHP's levenshtein() counts bytes, which would make "café" two away from "cafe".
	 *
	 * @param string $a   One word.
	 * @param string $b   The other word.
	 * @param int    $max The largest distance the caller cares about.
	 * @return int The distance, or $max + 1 when it is larger than $max.
	 */
	public static function distance( string $a, string $b, int $max = PHP_INT_MAX ): int {
		$from = mb_str_split( $a, 1, 'UTF-8' );
		$to   = mb_str_split( $b, 1, 'UTF-8' );
		$cols = count( $to );
		$prev = range( 0, $cols );
		foreach ( $from as $i => $char ) {
			$row = array( $i + 1 );
			for ( $j = 0; $j < $cols; $j++ ) {
				$cost  = $char === $to[ $j ] ? 0 : 1;
				$row[] = min( $prev[ $j + 1 ] + 1, $row[ $j ] + 1, $prev[ $j ] + $cost );
			}
			if ( min( $row ) > $max ) {
				return $max + 1;
			}
			$prev = $row;
		}
		return $prev[ $cols ];
	}

	/**
	 * The word with two neighbouring characters exchanged, for each pair after
	 * the first character (the first letter never moves). Variants equal to the
	 * word or to an earlier variant are left out.
	 *
	 * @param string $word A word from the Tokenizer.
	 * @return string[] At most mb_strlen( $word ) - 2 variants, in order of position.
	 */
	public static function swaps( string $word ): array {
		$chars = mb_str_split( $word, 1, 'UTF-8' );
		$count = count( $chars );
		$found = array();
		for ( $i = 1; $i <= $count - 2; $i++ ) {
			$swapped           = $chars;
			$swapped[ $i ]     = $chars[ $i + 1 ];
			$swapped[ $i + 1 ] = $chars[ $i ];
			$variant           = implode( '', $swapped );
			if ( $variant !== $word ) {
				$found[ $variant ] = true;
			}
		}
		return array_map( 'strval', array_keys( $found ) );
	}
}
