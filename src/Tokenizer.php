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
	const VERSION = 2;

	const MIN_LENGTH = 2;
	const MAX_LENGTH = 40;

	/**
	 * Every word in the text, in order, duplicates kept.
	 *
	 * @param string $text Post text or a visitor's query.
	 * @return string[] List of words; empty when the text has none.
	 */
	public static function words( string $text ): array {
		// Invalid UTF-8 costs a word, not a warning in debug.log. Not wp_check_invalid_utf8(): its
		// strip mode (iconv) warns and returns false on WordPress 6.8 with PHP 8.0.
		if ( ! preg_match( '//u', $text ) ) {
			$text = mb_scrub( $text, 'UTF-8' );
		}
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
			// F12: split where the script changes; Han, Hiragana, Katakana and Thai runs become pairs.
			preg_match_all( '/\p{Han}+|\p{Hiragana}+|\p{Katakana}+|\p{Thai}+|[^\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]+/u', $part, $runs );
			foreach ( $runs[0] as $run ) {
				foreach ( self::run_words( $run ) as $word ) {
					$words[] = $word;
				}
			}
		}
		return $words;
	}

	/**
	 * The words one single-script run gives.
	 *
	 * @param string $run Letters and digits of one script.
	 * @return string[]
	 */
	private static function run_words( string $run ): array {
		$length = mb_strlen( $run, 'UTF-8' );
		if ( preg_match( '/^(?:\p{Han}|\p{Hiragana}|\p{Katakana}|\p{Thai})/u', $run ) ) {
			if ( 1 === $length ) {
				return array( $run );
			}
			$pairs = array();
			for ( $i = 0; $i < $length - 1; $i++ ) {
				$pairs[] = mb_substr( $run, $i, 2, 'UTF-8' );
			}
			return $pairs;
		}
		if ( $length < self::MIN_LENGTH ) {
			return array();
		}
		return array( mb_substr( $run, 0, self::MAX_LENGTH, 'UTF-8' ) );
	}
}
