<?php
/**
 * Turns text into the words the index and the searches both use (SPEC §8 F1).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

/**
 * One pure function, so the index and a visitor's query can never disagree about what a word is.
 * Called on every handled search: it must cost CPU only, no database and no filters.
 */
final class Tokenizer {

	/**
	 * Version of these F1 rules. The index stores it (state key `tokenizer`); a release that changes
	 * the rules raises it, so the index is rebuilt (SPEC §14).
	 */
	const VERSION = 1;

	const MIN_LENGTH = 2;
	const MAX_LENGTH = 40;

	/**
	 * Every word in the text, in order, duplicates kept.
	 *
	 * @param string $text Post text or a visitor's query.
	 * @return string[] List of words; empty when the text has none.
	 */
	public static function words( string $text ): array {
		// Invalid UTF-8 costs a word, not a warning in debug.log.
		$text = wp_check_invalid_utf8( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = remove_accents( $text, 'en_US' );
		// Apostrophes join a word ("don't" is "dont"): U+0027, U+2019 and U+02BC.
		$text = str_replace( array( "'", "\u{2019}", "\u{02BC}" ), '', $text );

		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $parts ) {
			return array();
		}

		$words = array();
		foreach ( $parts as $part ) {
			if ( mb_strlen( $part, 'UTF-8' ) < self::MIN_LENGTH ) {
				continue;
			}
			$words[] = mb_substr( $part, 0, self::MAX_LENGTH, 'UTF-8' );
		}
		return $words;
	}
}
