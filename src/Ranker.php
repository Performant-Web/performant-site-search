<?php
/**
 * Ranks posts for dictionary matches with BM25 in one statement (SPEC §8 F4 steps 4 and 5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

// Our own tables: names come from Tables::name(), every value goes through prepare(), and nothing is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Choosing the matches is Searcher's job; this only scores and orders them.
 */
final class Ranker {

	const K1 = 1.2;
	const B  = 0.75;

	/**
	 * Ranked posts for the matches.
	 *
	 * @param array<int, array<int, array<string, mixed>>> $matches    One entry per query word: term_id => weight, whole, doc_count.
	 * @param string[]                                     $post_types Post types to rank (applied inside the statement, before the cap).
	 * @param int                                          $n          Indexed posts.
	 * @param float                                        $avg        Average length of an indexed post.
	 * @param int                                          $limit      Most rows to return.
	 * @param array<string, mixed>|null                    $weights    Weights::get(); null reads it.
	 * @param string                                       $language   A language code; empty means every post. Posts with no code always qualify.
	 * @param array<string, mixed>                         $rules      F8: required (query indexes), excluded (term IDs), pairs (hash lists, one per phrase), any (bool).
	 * @return array<string, mixed>|WP_Error Mode ('all' or 'any') and rows (id, score, matched, whole).
	 */
	public static function rank( array $matches, array $post_types, int $n, float $avg, int $limit, ?array $weights = null, string $language = '', array $rules = array() ) {
		$none = array(
			'mode' => 'any',
			'rows' => array(),
		);
		if ( $n < 1 || $avg <= 0 || $limit < 1 || ! $post_types ) {
			return $none;
		}
		$from = self::words_table( array_values( $matches ), $n );
		if ( '' === $from ) {
			return $none;
		}
		global $wpdb;
		$weights = $weights ?? Weights::get();
		$boost   = self::boost( $weights );
		$types   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$f       = self::field_sum( $weights['weights'] );
		$part    = "( m.idf * $f * 2.2e0 ) / ( $f + " . self::K1 . 'e0 * ( ' . ( 1 - self::B ) . 'e0 + ' . self::B . 'e0 * d.len / %s ) )';
		$sql     = 'SELECT r.post_id, SUM(r.s) AS score, COUNT(*) AS matched, SUM(r.w) AS whole FROM ('
			. " SELECT p.post_id, m.qi, MAX( m.weight * $part * {$boost[0]} ) AS s, MAX(m.whole) AS w FROM ( $from ) m"
			. ' JOIN ' . Tables::name( 'postings' ) . " p ON p.term_id = m.term_id AND $f > 0"
			. ' JOIN ' . Tables::name( 'docs' ) . " d ON d.post_id = p.post_id AND d.post_type IN ( $types )" . ( '' === $language ? '' : " AND ( d.lang = %s OR d.lang = '' )" )
			. self::exclusions( $rules ) . ' GROUP BY p.post_id, m.qi ) r GROUP BY r.post_id' . self::required( $rules )
			. ' ORDER BY matched DESC, whole DESC, score DESC, r.post_id DESC LIMIT %d';
		$args    = array_merge( array( self::num( $avg ) ), $boost[1], array_values( $post_types ), '' === $language ? array() : array( $language ), array( $limit ) );

		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error || ! is_array( $rows ) ) {
			return new WP_Error( 'perfsearch_db', $error );
		}
		return self::shape( $rows, count( $matches ), ! empty( $rules['any'] ) );
	}

	/**
	 * F8: a WHERE that drops posts holding a left-out term or lacking a phrase's word pairs (values are integers).
	 *
	 * @param array<string, mixed> $rules The rules.
	 */
	private static function exclusions( array $rules ): string {
		$sql = '';
		if ( ! empty( $rules['excluded'] ) ) {
			$sql .= ' NOT EXISTS ( SELECT 1 FROM ' . Tables::name( 'postings' ) . ' x WHERE x.post_id = p.post_id AND x.term_id IN ( '
				. implode( ', ', array_map( 'intval', $rules['excluded'] ) ) . ' ) )';
		}
		foreach ( (array) ( $rules['pairs'] ?? array() ) as $hashes ) {
			foreach ( $hashes as $hash ) {
				$sql .= ( '' === $sql ? '' : ' AND' ) . ' EXISTS ( SELECT 1 FROM ' . Tables::name( 'pairs' ) . ' q WHERE q.post_id = p.post_id AND q.pair = ' . (int) $hash . ' )';
			}
		}
		return '' === $sql ? '' : ' WHERE' . $sql;
	}

	/**
	 * F8: a HAVING that keeps posts matching every required and phrase word.
	 *
	 * @param array<string, mixed> $rules The rules.
	 */
	private static function required( array $rules ): string {
		$qis = array_values( array_unique( array_map( 'intval', (array) ( $rules['required'] ?? array() ) ) ) );
		return $qis ? ' HAVING SUM( r.qi IN ( ' . implode( ', ', $qis ) . ' ) ) = ' . count( $qis ) : '';
	}

	/**
	 * The weighted field sum f (SPEC F9); the weights are validated whole numbers.
	 *
	 * @param array<string, int> $w Field weights.
	 */
	private static function field_sum( array $w ): string {
		return '( ' . (int) $w['title'] . ' * p.tf_title + ' . (int) $w['excerpt'] . ' * p.tf_excerpt + ' . (int) $w['terms'] . ' * p.tf_terms + '
			. (int) $w['content'] . ' * p.tf_content + ' . (int) $w['comments'] . ' * p.tf_comments )';
	}

	/**
	 * The post type weight times the recency factor, as SQL on d, and its placeholder values.
	 *
	 * @param array<string, mixed> $weights Weights::get().
	 * @return array{0: string, 1: string[]}
	 */
	private static function boost( array $weights ): array {
		$sql  = '1e0';
		$args = array();
		if ( $weights['type_weights'] ) {
			$sql = 'CASE d.post_type';
			foreach ( $weights['type_weights'] as $slug => $w ) {
				$sql   .= ' WHEN %s THEN %s + 0e0';
				$args[] = (string) $slug;
				$args[] = self::num( (float) $w );
			}
			$sql .= ' ELSE 1e0 END';
		}
		$m = Weights::RECENCY[ $weights['recency'] ] ?? 0.0;
		if ( $m > 0 ) {
			$sql .= ' * ( 1e0 + ' . self::num( $m ) . ' * POW( 2e0, -GREATEST( DATEDIFF( UTC_DATE(), d.posted ), 0 ) / 365e0 ) )';
		}
		return array( '( ' . $sql . ' )', $args );
	}

	/**
	 * Keeps the all-words prefix when the best post holds every query word.
	 *
	 * @param array<int, array<string, mixed>> $rows  Database rows, ordered.
	 * @param int                              $words Query words.
	 * @param bool                             $any   Whether OR was used: the all-words test is skipped.
	 * @return array<string, mixed>
	 */
	private static function shape( array $rows, int $words, bool $any = false ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'      => (int) $row['post_id'],
				'score'   => (float) $row['score'],
				'matched' => (int) $row['matched'],
				'whole'   => (int) $row['whole'],
			);
		}
		$all = ! $any && $out && $words === $out[0]['matched'];
		if ( $all ) {
			$out = array_values(
				array_filter(
					$out,
					static function ( $row ) use ( $words ) {
						return $words === $row['matched'];
					}
				)
			);
		}
		return array(
			'mode' => $all ? 'all' : 'any',
			'rows' => $out,
		);
	}

	/**
	 * The derived table of (query word, term, weight, idf, whole) rows, as SQL with values already prepared.
	 *
	 * @param array<int, array<int, array<string, mixed>>> $matches Matches per query word, each by term_id.
	 * @param int                                          $n       Indexed posts.
	 * @return string Empty when there is nothing to rank.
	 */
	private static function words_table( array $matches, int $n ): string {
		global $wpdb;
		$selects = array();
		foreach ( $matches as $qi => $terms ) {
			foreach ( $terms as $term_id => $m ) {
				$df        = (int) $m['doc_count'];
				$idf       = log( 1 + ( $n - $df + 0.5 ) / ( $df + 0.5 ) );
				$selects[] = $wpdb->prepare(
					'SELECT %d AS qi, %d AS term_id, %s + 0e0 AS weight, %s + 0e0 AS idf, %d AS whole',
					$qi,
					$term_id,
					self::num( (float) $m['weight'] ),
					self::num( $idf ),
					empty( $m['whole'] ) ? 0 : 1
				);
			}
		}
		return implode( ' UNION ALL ', $selects );
	}

	/**
	 * A float as a full-precision SQL number literal, passed as a string and added to a double.
	 *
	 * @param float $value The number.
	 */
	private static function num( float $value ): string {
		return sprintf( '%.17e', $value );
	}
}
