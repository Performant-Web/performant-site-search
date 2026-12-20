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
