<?php
/**
 * Typo helpers (SPEC §8 F4, §9). Only the trigrams the indexer writes exist so far.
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
}
