<?php
/**
 * Indexes or removes one post in one transaction (SPEC §8 F1).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;

// Our own tables: names come from Tables::name(), every value goes through prepare(), and nothing is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * Does not check that the post is searchable (the caller does, Extractor::is_searchable()) and keeps
 * no counters: the job writes those at the end of a batch.
 */
final class Indexer {

	const MAX_WORDS = 3000;
	const CHUNK     = 500;
	const WEIGHTS   = array(
		'title'    => 5,
		'excerpt'  => 2,
		'terms'    => 2,
		'content'  => 1,
		'comments' => 1,
	);
	const TF_CAPS   = array(
		'title'    => 255,
		'excerpt'  => 255,
		'terms'    => 255,
		'content'  => 65535,
		'comments' => 255,
	);

	/**
	 * Rows in the dictionary, kept up to date as words are added.
	 *
	 * @var int
	 */
	private $terms_count;

	/**
	 * Term IDs left out of the "terms" field.
	 *
	 * @var int[]
	 */
	private $skip_terms;

	/**
	 * Starts with the dictionary's size and the terms to skip.
	 *
	 * @param int   $terms_count Row count of the dictionary, as the job read it.
	 * @param int[] $skip_terms  From Extractor::skip_terms().
	 */
	public function __construct( int $terms_count, array $skip_terms = array() ) {
		$this->terms_count = $terms_count;
		$this->skip_terms  = $skip_terms;
	}

	/**
	 * Rows in the dictionary now, as far as this instance knows.
	 *
	 * The count may run ahead after a failed index(): it is raised as words are inserted, and a rollback does
	 * not lower it. Make a new Indexer after a failure. BuildJob::batch() does, so the count is reread.
	 */
	public function terms_count(): int {
		return $this->terms_count;
	}

	/**
	 * Replaces the post's rows in the index.
	 *
	 * @param WP_Post $post The post.
	 * @return array{indexed:bool,terms_full:bool}|WP_Error
	 */
	public function index( WP_Post $post ) {
		$post_id = (int) $post->ID;
		$fields  = array();
		foreach ( Extractor::fields( $post, $this->skip_terms ) as $key => $text ) {
			$fields[ $key ] = Tokenizer::words( $text );
		}
		$words = $this->count_words( $fields );
		$pairs = Pairs::enabled() ? Pairs::for_fields( $fields, array_keys( $words['tf'] ) ) : array();
		return $this->guarded(
			function () use ( $post, $post_id, $words, $pairs ) {
				$result = array(
					'indexed'    => false,
					'terms_full' => false,
				);
				if ( ! $this->make_room( $post_id ) ) {
					return $result;
				}
				$this->query( 'START TRANSACTION' );
				$this->drop_postings( $post_id );
				$ids      = $this->add_words( array_keys( $words['tf'] ), $result['terms_full'] );
				$rows     = array();
				$term_ids = array();
				foreach ( $words['tf'] as $word => $tf ) {
					if ( isset( $ids[ (string) $word ] ) ) {
						$term_ids[] = $ids[ (string) $word ];
						$rows[]     = array_merge( array( $ids[ (string) $word ], $post_id ), $tf );
					}
				}
				$this->insert_postings( $rows );
				Pairs::replace( $post_id, $pairs );
				$this->bump( $term_ids, 1 );
				global $wpdb;
				$this->query(
					$wpdb->prepare(
						'REPLACE INTO ' . Tables::name( 'docs' ) . ' (post_id, post_type, len, indexed, posted, lang) VALUES (%d, %s, %d, %s, %s, %s)',
						$post_id,
						$post->post_type,
						$words['len'],
						gmdate( 'Y-m-d H:i:s' ),
						self::posted( $post ),
						Languages::for_post( $post )
					)
				);
				$this->query( 'COMMIT' );
				$result['indexed'] = true;
				return $result;
			}
		);
	}

	/**
	 * The post's date in UTC (Y-m-d), for the newer-first boost.
	 *
	 * @param \WP_Post $post The post.
	 */
	private static function posted( $post ): string {
		$date = substr( (string) $post->post_date_gmt, 0, 10 );
		if ( '' === $date || str_starts_with( $date, '0000' ) ) {
			$date = (string) get_post_time( 'Y-m-d', true, $post );
		}
		return $date;
	}

	/**
	 * Takes the post out of the index.
	 *
	 * @param int $post_id Post ID.
	 * @return true|WP_Error
	 */
	public function remove( int $post_id ) {
		$result = $this->guarded(
			function () use ( $post_id ) {
				global $wpdb;
				$this->query( 'START TRANSACTION' );
				$this->drop_postings( $post_id );
				Pairs::remove( $post_id );
				$this->query( $wpdb->prepare( 'DELETE FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $post_id ) );
				$this->query( 'COMMIT' );
				return true;
			}
		);
		return $result;
	}

	/**
	 * Runs the steps with database errors silenced; any error rolls back and becomes a WP_Error.
	 *
	 * @param callable $steps Does the work and returns the result.
	 * @return mixed|WP_Error
	 * @throws Throwable Anything but a database error, after the rollback.
	 */
	private function guarded( callable $steps ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return $steps();
		} catch ( RuntimeException $e ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'perfsearch_db', $e->getMessage() );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Runs one statement, or throws with the database's message.
	 *
	 * @param string $sql Prepared SQL.
	 * @throws RuntimeException On a database error.
	 * @return int Rows affected.
	 */
	private function query( string $sql ): int {
		global $wpdb;
		$wpdb->query( $sql );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return (int) $wpdb->rows_affected;
	}

	/**
	 * Reads rows, or throws with the database's message.
	 *
	 * @param string $sql Prepared SQL.
	 * @throws RuntimeException On a database error.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( string $sql ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Words of the five fields: the first 3,000 different ones with their counts, and the post's length.
	 *
	 * @param array<string,string[]> $fields Words of each field, from Tokenizer::words().
	 * @return array{tf:array<string|int,int[]>,len:int}
	 */
	private function count_words( array $fields ): array {
		$tf  = array();
		$len = 0;
		foreach ( Extractor::FIELD_KEYS as $slot => $key ) {
			foreach ( $fields[ $key ] as $word ) {
				if ( ! isset( $tf[ $word ] ) ) {
					if ( count( $tf ) >= self::MAX_WORDS ) {
						continue;
					}
					$tf[ $word ] = array( 0, 0, 0, 0, 0 );
				}
				$tf[ $word ][ $slot ] = min( $tf[ $word ][ $slot ] + 1, self::TF_CAPS[ $key ] );
				$len                 += self::WEIGHTS[ $key ];
			}
		}
		return array(
			'tf'  => $tf,
			'len' => $len,
		);
	}

	/**
	 * Applies the post cap (SPEC F1 "Caps"). Runs before index()'s transaction: when the index is full, the
	 * lowest post is removed in its own transaction first. If indexing then fails, the lowest post stays removed
	 * and the new post is not added; the batch is retried and the next attempt finds the room already made.
	 * A post whose ID is at or below the lowest is refused, so the cap never evicts a newer post for an older one.
	 *
	 * @param int $post_id Post ID.
	 * @throws RuntimeException On a database error.
	 * @return bool False when the post may not be added.
	 */
	private function make_room( int $post_id ): bool {
		global $wpdb;
		$docs = Tables::name( 'docs' );
		if ( $this->rows( $wpdb->prepare( "SELECT post_id FROM $docs WHERE post_id = %d", $post_id ) ) ) {
			return true;
		}
		$max   = (int) apply_filters( 'perfsearch_max_posts', 50000 );
		$stats = $this->rows( "SELECT COUNT(*) AS n, MIN(post_id) AS lowest FROM $docs" );
		if ( (int) $stats[0]['n'] < $max ) {
			return true;
		}
		if ( $post_id <= (int) $stats[0]['lowest'] ) {
			return false;
		}
		$removed = $this->remove( (int) $stats[0]['lowest'] );
		if ( is_wp_error( $removed ) ) {
			throw new RuntimeException( $removed->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return true;
	}

	/**
	 * Deletes the post's postings and lowers its words' doc_count.
	 *
	 * @param int $post_id Post ID.
	 */
	private function drop_postings( int $post_id ): void {
		global $wpdb;
		$postings = Tables::name( 'postings' );
		$old      = array_map( 'intval', array_column( $this->rows( $wpdb->prepare( "SELECT term_id FROM $postings WHERE post_id = %d", $post_id ) ), 'term_id' ) );
		if ( ! $old ) {
			return;
		}
		$this->query( $wpdb->prepare( "DELETE FROM $postings WHERE post_id = %d", $post_id ) );
		$this->bump( $old, -1 );
	}

	/**
	 * Changes doc_count by one for the given words.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @param int   $by       1 or -1.
	 */
	private function bump( array $term_ids, int $by ): void {
		if ( ! $term_ids ) {
			return;
		}
		$list  = implode( ',', array_map( 'intval', $term_ids ) );
		$value = $by > 0 ? 'doc_count + 1' : 'IF(doc_count > 0, doc_count - 1, 0)';
		$this->query( 'UPDATE ' . Tables::name( 'terms' ) . " SET doc_count = $value WHERE term_id IN ($list)" );
	}

	/**
	 * Finds the words' IDs, adding the missing ones (and their trigrams) while the dictionary has room.
	 *
	 * @param array<int|string> $words      Words.
	 * @param bool              $terms_full Set to true when a word was left out for lack of room.
	 * @throws RuntimeException On a database error.
	 * @return array<string,int> Word => term ID, without the words left out.
	 */
	private function add_words( array $words, bool &$terms_full ): array {
		$words = array_map( 'strval', $words );
		$ids   = $this->lookup( $words );
		$new   = array_values( array_diff( $words, array_keys( $ids ) ) );
		if ( ! $new ) {
			return $ids;
		}
		$room = max( 0, (int) apply_filters( 'perfsearch_max_terms', 500000 ) - $this->terms_count );
		if ( count( $new ) > $room ) {
			$terms_full = true;
			$new        = array_slice( $new, 0, $room );
		}
		if ( ! $new ) {
			return $ids;
		}
		global $wpdb;
		foreach ( array_chunk( $new, self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $word ) {
				$values[] = $wpdb->prepare( '(%s, %d, 0)', $word, mb_strlen( $word, 'UTF-8' ) );
			}
			$this->terms_count += $this->query( 'INSERT IGNORE INTO ' . Tables::name( 'terms' ) . ' (term, len, doc_count) VALUES ' . implode( ', ', $values ) );
		}
		$added = $this->lookup( $new );
		$this->add_trigrams( $added );
		return $ids + $added;
	}

	/**
	 * Term IDs of the words that are in the dictionary.
	 *
	 * @param string[] $words Words.
	 * @return array<string,int> Word => term ID for the words in the dictionary.
	 */
	private function lookup( array $words ): array {
		global $wpdb;
		$ids = array();
		foreach ( array_chunk( $words, self::MAX_WORDS ) as $chunk ) {
			$quoted = array();
			foreach ( $chunk as $word ) {
				$quoted[] = $wpdb->prepare( '%s', $word );
			}
			$list = implode( ', ', $quoted );
			foreach ( $this->rows( 'SELECT term_id, term FROM ' . Tables::name( 'terms' ) . " WHERE term IN ($list)" ) as $row ) {
				$ids[ (string) $row['term'] ] = (int) $row['term_id'];
			}
		}
		return $ids;
	}

	/**
	 * Writes the trigrams of the words of 4 characters or more.
	 *
	 * @param array<string,int> $added Word => term ID of the new words.
	 */
	private function add_trigrams( array $added ): void {
		global $wpdb;
		$values = array();
		foreach ( $added as $word => $term_id ) {
			if ( mb_strlen( (string) $word, 'UTF-8' ) < 4 ) {
				continue;
			}
			foreach ( Typos::trigrams( (string) $word ) as $gram ) {
				$values[] = $wpdb->prepare( '(%s, %d)', $gram, $term_id );
			}
		}
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			$this->query( 'INSERT IGNORE INTO ' . Tables::name( 'trigrams' ) . ' (gram, term_id) VALUES ' . implode( ', ', $chunk ) );
		}
	}

	/**
	 * Inserts the post's postings, 500 rows a statement.
	 *
	 * @param array<int,int[]> $rows Each: term_id, post_id, tf_title, tf_excerpt, tf_terms, tf_content, tf_comments.
	 */
	private function insert_postings( array $rows ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				$values[] = $wpdb->prepare( '(%d, %d, %d, %d, %d, %d, %d)', ...$row ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
			$this->query( 'INSERT INTO ' . Tables::name( 'postings' ) . ' (term_id, post_id, tf_title, tf_excerpt, tf_terms, tf_content, tf_comments) VALUES ' . implode( ', ', $values ) );
		}
	}
}
