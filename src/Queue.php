<?php
/**
 * Reads and writes on the queue table: the changed posts and terms waiting to be indexed (SPEC §8 F2, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

// Our own table: its name comes from Tables::name(), every value goes through prepare(), and nothing is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * Static methods only. Each call is one statement (adds are split into statements of at most 500 rows). A
 * database error comes back as a WP_Error with the database's text (the caller redacts it, SPEC §13), never as
 * an empty result.
 */
final class Queue {

	/** A waiting post; object_id is the post ID. */
	const POST = 1;

	/** A waiting term; object_id is the term-taxonomy ID. */
	const TERM = 2;

	/** A post whose descendants must be checked; object_id is the post ID, cursor_id the last child ID added (SPEC F18). */
	const DESCENDANTS = 3;

	/** Above this many rows the queue is replaced by a build (SPEC F1, F2). */
	const CAP = 20000;

	/** Rows per INSERT statement, so one request that saves many posts stays bounded. */
	const CHUNK = 500;

	/**
	 * Adds the given IDs to the queue. A row already waiting is neither added twice nor moved, so its time stays.
	 * A waiting descendants row goes back to cursor 0, so a pass that was halfway starts again (SPEC F18).
	 *
	 * @param int   $kind One of the kind constants.
	 * @param int[] $ids  Post IDs or term-taxonomy IDs.
	 * @return int|WP_Error The statements' affected rows, or the first statement's database error.
	 */
	public static function add( int $kind, array $ids ) {
		return self::add_many( array( $kind => $ids ) );
	}

	/**
	 * Adds rows of several kinds in as few statements as possible: one for up to CHUNK rows.
	 *
	 * @param array<int, int[]> $by_kind Kind => IDs.
	 * @return int|WP_Error The statements' affected rows, or the first statement's database error.
	 */
	public static function add_many( array $by_kind ) {
		$rows = array();
		foreach ( $by_kind as $kind => $ids ) {
			foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
				$rows[] = array( (int) $kind, $id );
			}
		}
		global $wpdb;
		$table  = Tables::name( 'queue' );
		$queued = gmdate( 'Y-m-d H:i:s' );
		$added  = 0;
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$values = array();
			$resets = false;
			foreach ( $chunk as list( $kind, $id ) ) {
				$values[] = $wpdb->prepare( '(%d, %d, 0, %s)', $kind, $id, $queued );
				$resets   = $resets || self::DESCENDANTS === $kind;
			}
			$sql    = $resets
				? "INSERT INTO $table (kind, object_id, cursor_id, queued) VALUES " . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE cursor_id = IF(kind = ' . self::DESCENDANTS . ', 0, cursor_id)'
				: "INSERT IGNORE INTO $table (kind, object_id, cursor_id, queued) VALUES " . implode( ', ', $values );
			$result = self::execute( $sql );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$added += $result;
		}
		return $added;
	}

	/**
	 * The next rows to work, oldest first; ties by kind, then object ID.
	 *
	 * @param int      $limit Most rows to return.
	 * @param int|null $until A Unix time: when given, only rows queued at or before it (the build's catch-up).
	 * @return array<int, array{kind: int, object_id: int, cursor_id: int, queued: int}>|WP_Error
	 */
	public static function oldest( int $limit, ?int $until = null ) {
		global $wpdb;
		$table = Tables::name( 'queue' );
		$sql   = null === $until
			? $wpdb->prepare( "SELECT kind, object_id, cursor_id, queued FROM $table ORDER BY queued ASC, kind ASC, object_id ASC LIMIT %d", $limit )
			: $wpdb->prepare( "SELECT kind, object_id, cursor_id, queued FROM $table WHERE queued <= %s ORDER BY queued ASC, kind ASC, object_id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s', $until ), $limit );

		$rows = self::rows( $sql );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return array_map(
			static function ( $row ) {
				return array(
					'kind'      => (int) $row['kind'],
					'object_id' => (int) $row['object_id'],
					'cursor_id' => (int) $row['cursor_id'],
					'queued'    => self::time( $row['queued'] ),
				);
			},
			$rows
		);
	}

	/**
	 * Removes one post row once it is indexed or removed.
	 *
	 * @param int $kind      One of self::POST or self::TERM.
	 * @param int $object_id The post ID or term-taxonomy ID.
	 * @return true|WP_Error
	 */
	public static function delete( int $kind, int $object_id ) {
		global $wpdb;
		$sql = $wpdb->prepare( 'DELETE FROM ' . Tables::name( 'queue' ) . ' WHERE kind = %d AND object_id = %d', $kind, $object_id );
		return self::done( self::execute( $sql ) );
	}

	/**
	 * Moves a term or descendants row's cursor: the last ID its batch added.
	 *
	 * @param int $kind      self::TERM or self::DESCENDANTS.
	 * @param int $object_id The term-taxonomy ID or post ID.
	 * @param int $cursor_id The highest post ID added so far.
	 * @return true|WP_Error
	 */
	public static function advance( int $kind, int $object_id, int $cursor_id ) {
		global $wpdb;
		$sql = $wpdb->prepare(
			'UPDATE ' . Tables::name( 'queue' ) . ' SET cursor_id = %d WHERE kind = %d AND object_id = %d',
			$cursor_id,
			$kind,
			$object_id
		);
		return self::done( self::execute( $sql ) );
	}

	/**
	 * Empties the queue; used when the index is stopped.
	 *
	 * @return true|WP_Error
	 */
	public static function clear() {
		return self::done( self::execute( 'DELETE FROM ' . Tables::name( 'queue' ) ) );
	}

	/**
	 * How many rows are waiting, and the queue time of the oldest (null when empty).
	 *
	 * @return array{count: int, oldest: int|null}|WP_Error
	 */
	public static function stats() {
		$rows = self::rows( 'SELECT COUNT(*) AS count, MIN(queued) AS oldest FROM ' . Tables::name( 'queue' ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$row = $rows[0];
		return array(
			'count'  => (int) $row['count'],
			'oldest' => null === $row['oldest'] ? null : self::time( $row['oldest'] ),
		);
	}

	/**
	 * Whether the queue holds more rows than CAP.
	 *
	 * @return bool|WP_Error
	 */
	public static function over_cap() {
		$stats = self::stats();
		if ( is_wp_error( $stats ) ) {
			return $stats;
		}
		return $stats['count'] > self::CAP;
	}

	/**
	 * Runs one write statement with database errors silenced, returning the rows affected or the database's error.
	 *
	 * @param string $sql A prepared statement.
	 * @return int|WP_Error
	 */
	private static function execute( string $sql ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( false === $result ) {
			return self::error( $error );
		}
		return (int) $result;
	}

	/**
	 * Runs one read statement with database errors silenced, returning its rows or the database's error.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function rows( string $sql ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( '' !== $error || null === $rows ) {
			return self::error( $error );
		}
		return $rows;
	}

	/**
	 * Turns a write's outcome into true or its error.
	 *
	 * @param int|WP_Error $outcome From execute().
	 * @return true|WP_Error
	 */
	private static function done( $outcome ) {
		return is_wp_error( $outcome ) ? $outcome : true;
	}

	/**
	 * The WP_Error for a failed statement.
	 *
	 * @param string $text The database's error text, possibly empty.
	 * @return WP_Error
	 */
	private static function error( string $text ): WP_Error {
		return new WP_Error( 'perfsearch_db', '' !== $text ? $text : 'The queue could not be read.' );
	}

	/**
	 * A queue time (UTC, DATETIME text) as a Unix time.
	 *
	 * @param string $queued Such as 2026-01-01 10:00:00.
	 * @return int
	 */
	private static function time( string $queued ): int {
		return (int) strtotime( $queued . ' UTC' );
	}
}
