<?php
/**
 * Whole-word and partial-word look-ups in the dictionary, the `terms` table (SPEC §8 F4, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

// Our own table: its name comes from Tables::name(), every value goes through prepare(), and nothing is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * Static methods only. Each look-up is one statement; a database error comes back as a WP_Error with the
 * database's text (the caller redacts it, SPEC §13), never as an empty result.
 */
final class Dictionary {

	/** Partial-word look-ups use query words of at least this many characters. */
	const PREFIX_MIN_CHARS = 3;

	/** At most this many longer dictionary words per query word. */
	const PREFIX_LIMIT = 10;

	/** Typo look-ups use query words of at least this many characters (and no digit): one typo. */
	const TYPO_MIN_CHARS = 5;

	/** Query words of at least this many characters may have two typos. */
	const TWO_TYPOS_MIN_CHARS = 9;

	/** Trigram candidates read per query word, before the distance check. */
	const TYPO_CANDIDATES = 200;

	/** At most this many typo matches per query word. */
	const TYPO_LIMIT = 5;

	/**
	 * Dictionary words equal to any of the given words, with a doc_count above 0.
	 *
	 * @param string[] $words Words from the Tokenizer.
	 * @return array<string, array{term_id: int, doc_count: int}>|WP_Error The found words by term, or the database's error.
	 */
	public static function exact( array $words ) {
		if ( ! $words ) {
			return array();
		}
		global $wpdb;
		$marks = implode( ', ', array_fill( 0, count( $words ), '%s' ) );
		$sql   = $wpdb->prepare( 'SELECT term_id, term, doc_count FROM ' . Tables::name( 'terms' ) . " WHERE term IN ( $marks ) AND doc_count > 0", ...$words ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are built from the word count above.

		$rows = self::run( $sql );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$found = array();
		foreach ( $rows as $row ) {
			$found[ $row['term'] ] = array(
				'term_id'   => (int) $row['term_id'],
				'doc_count' => (int) $row['doc_count'],
			);
		}
		return $found;
	}

	/**
	 * For each given word of PREFIX_MIN_CHARS characters or more, the dictionary words that start with it
	 * and are longer, the PREFIX_LIMIT with the highest doc_count (ties in binary order of the term).
	 * Words with no such dictionary word are left out of the result.
	 *
	 * @param string[] $words Words from the Tokenizer.
	 * @return array<string, array<string, array{term_id: int, doc_count: int}>>|WP_Error By query word, then term; or the database's error.
	 */
	public static function prefixes( array $words ) {
		$long = array_values(
			array_filter(
				array_unique( $words ),
				static function ( $word ) {
					return mb_strlen( $word, 'UTF-8' ) >= self::PREFIX_MIN_CHARS;
				}
			)
		);
		if ( ! $long ) {
			return array();
		}

		global $wpdb;
		$table = Tables::name( 'terms' );
		$parts = array();
		foreach ( $long as $word ) {
			$parts[] = '(' . $wpdb->prepare(
				"SELECT %s AS query_word, term_id, term, doc_count FROM $table WHERE term LIKE %s AND len > %d AND doc_count > 0 ORDER BY doc_count DESC, term ASC LIMIT " . self::PREFIX_LIMIT,
				$word,
				$wpdb->esc_like( $word ) . '%',
				mb_strlen( $word, 'UTF-8' )
			) . ')';
		}

		$rows = self::run( implode( ' UNION ALL ', $parts ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$found = array();
		foreach ( $rows as $row ) {
			$found[ $row['query_word'] ][ $row['term'] ] = array(
				'term_id'   => (int) $row['term_id'],
				'doc_count' => (int) $row['doc_count'],
			);
		}
		return $found;
	}

	/**
	 * For each given word of TYPO_MIN_CHARS characters or more with no digit, the dictionary words one typo away
	 * (two for TWO_TYPOS_MIN_CHARS or more) that start with the same letter: candidates from the trigrams
	 * in one statement, then checked by Typos::distance(). At most TYPO_LIMIT per word: fewest typos, highest
	 * doc_count, then term in binary order. Words with no match are left out.
	 *
	 * @param string[] $words Words from the Tokenizer.
	 * @return array<string, array<string, array{term_id: int, doc_count: int, typos: int}>>|WP_Error By query word, then term; or the database's error.
	 */
	public static function typos( array $words ) {
		$max_by_word = array();
		foreach ( array_unique( $words ) as $word ) {
			$length = mb_strlen( $word, 'UTF-8' );
			if ( $length >= self::TYPO_MIN_CHARS && ! preg_match( '/\p{N}/u', $word ) ) {
				$max_by_word[ $word ] = $length >= self::TWO_TYPOS_MIN_CHARS ? 2 : 1;
			}
		}
		if ( ! $max_by_word ) {
			return array();
		}

		$rows = self::run( self::typo_statement( $max_by_word ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$matches = array();
		foreach ( $rows as $row ) {
			$word  = (string) $row['query_word'];
			$typos = Typos::distance( $word, $row['term'], $max_by_word[ $word ] );
			if ( $typos >= 1 && $typos <= $max_by_word[ $word ] ) {
				$matches[ $word ][] = array(
					'term'      => $row['term'],
					'term_id'   => (int) $row['term_id'],
					'doc_count' => (int) $row['doc_count'],
					'typos'     => $typos,
				);
			}
		}

		$found = array();
		foreach ( $matches as $word => $list ) {
			usort(
				$list,
				static function ( $a, $b ) {
					$order = array( $a['typos'], $b['doc_count'] ) <=> array( $b['typos'], $a['doc_count'] );
					return 0 !== $order ? $order : strcmp( $a['term'], $b['term'] );
				}
			);
			foreach ( array_slice( $list, 0, self::TYPO_LIMIT ) as $match ) {
				$found[ $word ][ $match['term'] ] = array(
					'term_id'   => $match['term_id'],
					'doc_count' => $match['doc_count'],
					'typos'     => $match['typos'],
				);
			}
		}
		return $found;
	}

	/**
	 * One UNION ALL of one candidate query per word.
	 *
	 * @param array<string, int> $max_by_word Query word => the most typos allowed.
	 * @return string A prepared statement.
	 */
	private static function typo_statement( array $max_by_word ): string {
		global $wpdb;
		$terms = Tables::name( 'terms' );
		$grams = Tables::name( 'trigrams' );
		$parts = array();
		foreach ( $max_by_word as $word => $max ) {
			$word     = (string) $word;
			$length   = mb_strlen( $word, 'UTF-8' );
			$trigrams = Typos::trigrams( $word );
			$marks    = implode( ', ', array_fill( 0, count( $trigrams ), '%s' ) );
			$args     = array_merge(
				array( $word ),
				$trigrams,
				array( $length - $max, $length + $max, $wpdb->esc_like( mb_substr( $word, 0, 1, 'UTF-8' ) ) . '%', max( 1, count( $trigrams ) - 3 * $max ) )
			);
			$parts[]  = '(' . $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are built from the trigram count.
				"SELECT %s AS query_word, t.term_id, t.term, t.doc_count FROM $grams g JOIN $terms t ON t.term_id = g.term_id WHERE g.gram IN ( $marks ) AND t.len BETWEEN %d AND %d AND t.doc_count > 0 AND t.term LIKE %s GROUP BY t.term_id HAVING COUNT(*) >= %d ORDER BY COUNT(*) DESC, t.doc_count DESC, t.term ASC LIMIT " . self::TYPO_CANDIDATES,
				...$args
			) . ')';
		}
		return implode( ' UNION ALL ', $parts );
	}

	/**
	 * Runs one statement with database errors silenced and returns its rows, or the database's error.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function run( string $sql ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( '' !== $error || null === $rows ) {
			return new WP_Error( 'perfsearch_db', '' !== $error ? $error : 'The dictionary could not be read.' );
		}
		return $rows;
	}
}
