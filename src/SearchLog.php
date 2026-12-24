<?php
/**
 * Search counts: what visitors typed and how often, per day, never who (SPEC §8 F5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

// Our own table: its name comes from Tables::name(), every value goes through prepare(), and nothing is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * Static methods only. Each call is one statement; a database error comes back as a WP_Error, never an empty result.
 */
final class SearchLog {

	/** Most different words kept of one search. */
	const MAX_WORDS = 8;

	/** Longest recorded text, in characters. */
	const MAX_CHARS = 100;

	/** A text with this many digits in all looks like a phone number and is not kept. */
	const MAX_DIGITS = 7;

	/** Rows a list returns. */
	const LIST_SIZE = 50;

	/**
	 * Whether the owner has switched counts on. Reads the autoloaded option only.
	 */
	public static function enabled(): bool {
		$settings = get_option( 'perfsearch_settings' );
		return is_array( $settings ) && ! empty( $settings['log'] );
	}

	/**
	 * What would be kept of a typed text, or null when nothing is (an email, a phone number, empty or too long).
	 *
	 * @param string $typed The visitor's text.
	 */
	public static function recorded_text( string $typed ): ?string {
		$typed = wp_check_invalid_utf8( $typed, true );
		if ( str_contains( $typed, '@' ) || (int) preg_match_all( '/\p{Nd}/u', $typed ) >= self::MAX_DIGITS ) {
			return null;
		}
		$words = array_slice( array_values( array_unique( Tokenizer::words( $typed ) ) ), 0, self::MAX_WORDS );
		$text  = implode( ' ', $words );
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > self::MAX_CHARS ) {
			return null;
		}
		return $text;
	}

	/**
	 * Adds one search to today's count, in one statement; a new text is dropped once the day's cap is reached.
	 *
	 * @param string $typed The visitor's text.
	 * @param bool   $zero  Whether the search found nothing.
	 * @return WP_Error|null The database's error, or null.
	 */
	public static function record( string $typed, bool $zero ): ?WP_Error {
		$text = self::recorded_text( $typed );
		if ( null === $text ) {
			return null;
		}
		global $wpdb;
		$table    = Tables::name( 'log' );
		$day      = gmdate( 'Y-m-d' );
		$hash     = md5( $text );
		$cap      = max( 0, (int) apply_filters( 'perfsearch_log_daily_cap', 500 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		$z        = $zero ? 1 : 0;
		$sql      = $wpdb->prepare(
			"INSERT INTO $table (day, query_hash, query, searches, zero)
			SELECT %s, %s, %s, 1, $z FROM DUAL
			WHERE ( SELECT COUNT(*) FROM $table WHERE day = %s ) < %d
			OR EXISTS ( SELECT 1 FROM $table WHERE day = %s AND query_hash = %s )
			ON DUPLICATE KEY UPDATE searches = searches + 1, zero = zero + $z",
			$day,
			$hash,
			$text,
			$day,
			$cap,
			$day,
			$hash
		);
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		return false === $result ? self::error( $error ) : null;
	}

	/**
	 * The most searched texts, or the most searched that found nothing.
	 *
	 * @param int    $days 7, 30 or 90 (anything else is 30): today and the days before it, by UTC date.
	 * @param string $by   'searches' or 'zero'.
	 * @return array<int, array{query: string, count: int}>|WP_Error
	 */
	public static function top( int $days, string $by ) {
		$days   = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$column = 'zero' === $by ? 'zero' : 'searches';
		global $wpdb;
		$table    = Tables::name( 'log' );
		$since    = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$sql      = $wpdb->prepare(
			"SELECT MIN(query) AS q, SUM($column) AS cnt FROM $table WHERE day >= %s GROUP BY query_hash HAVING cnt > 0 ORDER BY cnt DESC, q ASC LIMIT %d",
			$since,
			self::LIST_SIZE
		);
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error || null === $rows ) {
			return self::error( $error );
		}
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'query' => (string) $row['q'],
				'count' => (int) $row['cnt'],
			);
		}
		return $list;
	}

	/**
	 * Empties the counts.
	 *
	 * @return WP_Error|null The database's error, or null.
	 */
	public static function clear(): ?WP_Error {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( 'TRUNCATE TABLE ' . Tables::name( 'log' ) );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		return false === $result ? self::error( $error ) : null;
	}

	/**
	 * The WP_Error for a failed statement.
	 *
	 * @param string $text The database's error text, possibly empty.
	 */
	private static function error( string $text ): WP_Error {
		return new WP_Error( 'perfsearch_db', '' !== $text ? $text : 'The search counts could not be read.' );
	}
}
