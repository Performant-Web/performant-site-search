<?php
/**
 * Turns a visitor's typed text into words, phrases and operators (SPEC §8 F8).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

/**
 * Pure: no database, no WordPress state beyond the tokenizer, so a parsed word is always one the index could hold.
 */
final class QueryParser {

	const MAX_WORDS    = 8;
	const MAX_PHRASES  = 3;
	const MAX_EXCLUDED = 4;

	/**
	 * Parse the typed text.
	 *
	 * @param string $s What the visitor typed.
	 * @return array{words: string[], required: string[], excluded: string[], phrases: string[][], any: bool}
	 */
	public static function parse( string $s ): array {
		$items = self::items( $s );
		$any   = false;
		$count = count( $items );
		foreach ( $items as $i => $item ) {
			// "OR" in capitals, alone, between two other items; anywhere else it is the word "or".
			if ( 'plain' === $item['kind'] && '' === $item['sign'] && 'OR' === $item['text']
				&& $i > 0 && $i < $count - 1 && 'or' !== $items[ $i - 1 ]['kind'] ) {
				$items[ $i ]['kind'] = 'or';
				$any                 = true;
			}
		}

		$excluded = self::excluded( $items );
		$words    = array();
		$required = array();
		$phrases  = array();
		foreach ( $items as $item ) {
			if ( 'or' === $item['kind'] || ( 'phrase' === $item['kind'] && '-' === $item['sign'] ) ) {
				continue;
			}
			$list = Tokenizer::words( $item['text'] );
			if ( 'phrase' === $item['kind'] && count( $list ) >= 2 && count( $phrases ) < self::MAX_PHRASES ) {
				$phrases[] = $list;
			}
			foreach ( $list as $word ) {
				if ( '-' === $item['sign'] || in_array( $word, $excluded, true ) ) {
					continue;
				}
				if ( ! in_array( $word, $words, true ) && count( $words ) < self::MAX_WORDS ) {
					$words[] = $word;
				}
				if ( '+' === $item['sign'] && 'plain' === $item['kind'] ) {
					$required[ $word ] = true;
				}
			}
		}

		$kept = array();
		foreach ( $phrases as $phrase ) {
			$phrase = array_values( array_intersect( $phrase, $words ) );
			if ( count( $phrase ) >= 2 ) {
				$kept[] = $phrase;
			}
		}

		return array(
			'words'    => $words,
			'required' => array_values( array_intersect( $words, array_keys( $required ) ) ),
			'excluded' => $excluded,
			'phrases'  => $kept,
			'any'      => $any,
		);
	}

	/**
	 * The first different words after a minus sign, at most four.
	 *
	 * @param array<int, array{kind: string, sign: string, text: string}> $items Items from items().
	 * @return string[]
	 */
	private static function excluded( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( 'plain' !== $item['kind'] || '-' !== $item['sign'] ) {
				continue;
			}
			foreach ( Tokenizer::words( $item['text'] ) as $word ) {
				if ( count( $out ) < self::MAX_EXCLUDED && ! in_array( $word, $out, true ) ) {
					$out[] = $word;
				}
			}
		}
		return $out;
	}

	/**
	 * Split on whitespace, except that a quoted phrase is one item.
	 *
	 * @param string $s Typed text.
	 * @return array<int, array{kind: string, sign: string, text: string}>
	 */
	private static function items( string $s ): array {
		$chars = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			$chars = preg_split( '//u', wp_check_invalid_utf8( $s, true ), -1, PREG_SPLIT_NO_EMPTY );
			$chars = false === $chars ? array() : $chars;
		}
		$n        = count( $chars );
		$items    = array();
		$no_close = false;
		$i        = 0;
		while ( $i < $n ) {
			if ( self::is_space( $chars[ $i ] ) ) {
				++$i;
				continue;
			}
			$sign  = '';
			$start = $i;
			$next  = $chars[ $i + 1 ] ?? '';
			if ( ( '+' === $chars[ $i ] || '-' === $chars[ $i ] ) && '' !== $next
				&& ( self::is_quote( $next ) || 1 === preg_match( '/^[\p{L}\p{N}]$/u', $next ) ) ) {
				$sign = $chars[ $i ];
				++$i;
			}
			if ( self::is_quote( $chars[ $i ] ) && ! $no_close ) {
				$close = self::closing_quote( $chars, $i + 1, $n );
				if ( null === $close ) {
					$no_close = true;
				} else {
					$items[] = array(
						'kind' => 'phrase',
						'sign' => $sign,
						'text' => implode( '', array_slice( $chars, $i + 1, $close - $i - 1 ) ),
					);
					$i       = $close + 1;
					continue;
				}
			}
			if ( '' !== $sign && self::is_quote( $chars[ $i ] ) ) {
				// A sign before an unmatched quote is not a sign.
				$sign = '';
				$i    = $start;
			}
			$begin = $i;
			while ( $i < $n && ! self::is_space( $chars[ $i ] ) ) {
				++$i;
			}
			$items[] = array(
				'kind' => 'plain',
				'sign' => $sign,
				'text' => implode( '', array_slice( $chars, $begin, $i - $begin ) ),
			);
		}
		return $items;
	}

	/**
	 * Index of the first quote, from $from on, that ends an item; null if none.
	 *
	 * @param string[] $chars Characters.
	 * @param int      $from  Where to look from.
	 * @param int      $n     Number of characters.
	 */
	private static function closing_quote( array $chars, int $from, int $n ): ?int {
		for ( $j = $from; $j < $n; $j++ ) {
			if ( self::is_quote( $chars[ $j ] ) && ( $j + 1 === $n || self::is_space( $chars[ $j + 1 ] ) ) ) {
				return $j;
			}
		}
		return null;
	}

	/**
	 * Whether the character is a straight or curly double quote.
	 *
	 * @param string $c One character.
	 */
	private static function is_quote( string $c ): bool {
		return '"' === $c || "\u{201C}" === $c || "\u{201D}" === $c;
	}

	/**
	 * Whether the character is whitespace.
	 *
	 * @param string $c One character.
	 */
	private static function is_space( string $c ): bool {
		return 1 === preg_match( '/^\s$/u', $c );
	}
}
