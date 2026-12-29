<?php
/**
 * Hashes of neighbouring words, stored per post for phrase searches (SPEC §8 F8, "Pairs").
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Settings;

// Our own tables: names come from Tables::name(), every value goes through prepare() or an integer cast.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * The database parts run inside the Indexer's transaction and let a database error show: the Indexer
 * turns it into a rollback.
 */
final class Pairs {

	const MAX_PAIRS = 3000;
	const CHUNK     = 500;

	/**
	 * The hash of two neighbouring words, unsigned.
	 *
	 * @param string $first  First word.
	 * @param string $second Second word.
	 */
	public static function hash( string $first, string $second ): int {
		return (int) sprintf( '%u', crc32( $first . ' ' . $second ) );
	}

	/**
	 * The hashes a phrase needs: one for each pair of neighbours, in order.
	 *
	 * @param string[] $words The phrase's words, from Tokenizer::words().
	 * @return int[]
	 */
	public static function for_phrase( array $words ): array {
		$words  = array_values( array_map( 'strval', $words ) );
		$hashes = array();
		$last   = count( $words );
		for ( $i = 1; $i < $last; $i++ ) {
			$hashes[] = self::hash( $words[ $i - 1 ], $words[ $i ] );
		}
		return $hashes;
	}

	/**
	 * The hashes of a post: neighbours inside one field, both words kept, the first 3,000 different pairs.
	 *
	 * @param array<int|string,string[]> $field_words Words of each field, in field order.
	 * @param array<int|string>          $kept        The kept words.
	 * @return int[]
	 */
	public static function for_fields( array $field_words, array $kept ): array {
		$kept   = array_fill_keys( array_map( 'strval', $kept ), true );
		$unique = array();
		foreach ( $field_words as $words ) {
			$words = array_values( array_map( 'strval', $words ) );
			$last  = count( $words );
			for ( $i = 1; $i < $last; $i++ ) {
				if ( ! isset( $kept[ $words[ $i - 1 ] ], $kept[ $words[ $i ] ] ) ) {
					continue;
				}
				$unique[ self::hash( $words[ $i - 1 ], $words[ $i ] ) ] = true;
				if ( count( $unique ) >= self::MAX_PAIRS ) {
					return array_keys( $unique );
				}
			}
		}
		return array_keys( $unique );
	}

	/**
	 * Replaces the post's pair rows.
	 *
	 * @param int   $post_id Post ID.
	 * @param int[] $hashes  From for_fields().
	 */
	public static function replace( int $post_id, array $hashes ): void {
		global $wpdb;
		self::remove( $post_id );
		foreach ( array_chunk( $hashes, self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $hash ) {
				$values[] = $wpdb->prepare( '(%d, %d)', $hash, $post_id );
			}
			self::run( 'INSERT INTO ' . Tables::name( 'pairs' ) . ' (pair, post_id) VALUES ' . implode( ', ', $values ) );
		}
	}

	/**
	 * Empties the table, as when phrase search is turned off. A missing table is not an error here.
	 */
	public static function clear(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Tables::name( 'pairs' ) ); // Not TRUNCATE: it would end a transaction. Table optimised by the next build.
	}

	/**
	 * Whether phrase search is on (SPEC F8).
	 */
	public static function enabled(): bool {
		return (bool) Settings::get()['phrases'];
	}

	/**
	 * Deletes the post's pair rows.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function remove( int $post_id ): void {
		global $wpdb;
		self::run( $wpdb->prepare( 'DELETE FROM ' . Tables::name( 'pairs' ) . ' WHERE post_id = %d', $post_id ) );
	}

	/**
	 * Runs one statement, or throws with the database's message.
	 *
	 * @param string $sql Prepared SQL.
	 * @throws \RuntimeException On a database error.
	 */
	private static function run( string $sql ): void {
		global $wpdb;
		$wpdb->query( $sql );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
