<?php
/**
 * One answer to "which posts match this text": words, common words, matches and ranked IDs (SPEC §8 F4 steps 1 to 5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

/**
 * Used by QueryHook, "Test a search" and the CLI. No typo matches yet (milestone 4).
 * At most three statements, all on our own tables, none on the posts table.
 */
final class Searcher {

	/** Most different query words used. */
	const MAX_WORDS = 8;

	/** Weight of a partial-word match; a whole word weighs 1. */
	const PARTIAL_WEIGHT = 0.6;

	/**
	 * Searches the index.
	 *
	 * @param string               $text       What the visitor typed.
	 * @param string[]             $post_types Post types to answer for.
	 * @param array<string, mixed> $state      The state, as State::get() returned it.
	 * @return array<string, mixed>|WP_Error words, dropped, matches, mode, total, rows; or perfsearch_search_failed.
	 */
	public static function search( string $text, array $post_types, array $state ) {
		$result = self::empty_result();
		$words  = array_slice( array_values( array_unique( Tokenizer::words( $text ) ) ), 0, self::MAX_WORDS );
		$docs   = (int) ( $state['docs'] ?? 0 );
		if ( ! $words || $docs < 1 ) {
			$result['words'] = $words;
			return $result;
		}

		$exact = Dictionary::exact( $words );
		if ( is_wp_error( $exact ) ) {
			return self::failed( $exact );
		}
		$kept = self::drop_common( $words, $exact, $docs );

		$partial = Dictionary::prefixes( $kept );
		if ( is_wp_error( $partial ) ) {
			return self::failed( $partial );
		}

		$result['words']   = $kept;
		$result['dropped'] = array_values( array_diff( $words, $kept ) );
		$by_term           = self::collect( $kept, $exact, $partial );
		$result['matches'] = self::describe( $by_term );
		if ( ! array_filter( $by_term ) ) {
			return $result;
		}

		$avg    = (int) ( $state['total_len'] ?? 0 ) / $docs;
		$limit  = (int) apply_filters( 'perfsearch_max_results', 500 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		$ranked = Ranker::rank( array_values( $by_term ), $post_types, $docs, $avg, $limit );
		if ( is_wp_error( $ranked ) ) {
			return self::failed( $ranked );
		}

		$rows            = self::filter( $ranked['rows'], $text );
		$result['mode']  = $ranked['mode'];
		$result['rows']  = $rows;
		$result['total'] = count( $rows );
		return $result;
	}

	/**
	 * Indexed post types that the index also covers.
	 *
	 * @param array<string, mixed> $state The state.
	 * @return string[] Slugs, sorted.
	 */
	public static function covered_types( array $state ): array {
		$types = array_values( array_intersect( Extractor::indexed_types(), array_map( 'strval', (array) ( $state['types'] ?? array() ) ) ) );
		sort( $types, SORT_STRING );
		return $types;
	}

	/**
	 * Common words (in more than half the posts) are left out, unless every word is common.
	 *
	 * @param string[]                          $words Query words.
	 * @param array<string, array<string, int>> $exact Whole-word look-up.
	 * @param int                               $docs  Indexed posts.
	 * @return string[]
	 */
	private static function drop_common( array $words, array $exact, int $docs ): array {
		$rare = array();
		foreach ( $words as $word ) {
			if ( ! isset( $exact[ $word ] ) || $exact[ $word ]['doc_count'] <= $docs / 2 ) {
				$rare[] = $word;
			}
		}
		return $rare ? $rare : $words;
	}

	/**
	 * Per kept word: term_id => weight, whole, doc_count, term. The highest weight wins per term.
	 * A word that matched nothing still has an entry, empty, so Ranker counts it as a query word.
	 *
	 * @param string[]                                         $kept    Words used.
	 * @param array<string, array<string, int>>                $exact   Whole matches.
	 * @param array<string, array<string, array<string, int>>> $partial Partial matches by query word.
	 * @return array<string, array<int, array<string, mixed>>> Keyed by query word, in the kept words' order.
	 */
	private static function collect( array $kept, array $exact, array $partial ): array {
		$out = array();
		foreach ( $kept as $word ) {
			$terms = array();
			foreach ( $partial[ $word ] ?? array() as $term => $row ) {
				$terms[ $row['term_id'] ] = self::entry( $term, $row['doc_count'], false );
			}
			if ( isset( $exact[ $word ] ) ) {
				$terms[ $exact[ $word ]['term_id'] ] = self::entry( $word, $exact[ $word ]['doc_count'], true );
			}
			$out[ $word ] = $terms;
		}
		return $out;
	}

	/**
	 * One match entry.
	 *
	 * @param string $term      The dictionary word.
	 * @param int    $doc_count Posts holding it.
	 * @param bool   $whole     Whole word or partial.
	 * @return array<string, mixed>
	 */
	private static function entry( string $term, int $doc_count, bool $whole ): array {
		return array(
			'weight'    => $whole ? 1.0 : self::PARTIAL_WEIGHT,
			'whole'     => $whole,
			'doc_count' => $doc_count,
			'term'      => $term,
		);
	}

	/**
	 * The matches as "Test a search" and the CLI show them.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $by_term Output of collect().
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function describe( array $by_term ): array {
		$out = array();
		foreach ( $by_term as $word => $terms ) {
			$out[ $word ] = array();
			foreach ( $terms as $entry ) {
				$out[ $word ][] = array(
					'term'      => $entry['term'],
					'kind'      => $entry['whole'] ? 'whole' : 'partial',
					'doc_count' => $entry['doc_count'],
				);
			}
		}
		return $out;
	}

	/**
	 * Lets developers reorder or remove results; IDs they add are dropped.
	 *
	 * @param array<int, array<string, mixed>> $rows Ranker rows.
	 * @param string                           $text The typed text.
	 * @return array<int, array<string, mixed>>
	 */
	private static function filter( array $rows, string $text ): array {
		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ $row['id'] ] = $row;
		}
		$ids = apply_filters( 'perfsearch_results', array_keys( $by_id ), $text );
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id = (int) $id;
			if ( isset( $by_id[ $id ] ) ) {
				$out[] = $by_id[ $id ];
				unset( $by_id[ $id ] );
			}
		}
		return $out;
	}

	/**
	 * A failure is an error with the database's text, never an empty result.
	 *
	 * @param WP_Error $error The lower error.
	 */
	private static function failed( WP_Error $error ): WP_Error {
		return new WP_Error( 'perfsearch_search_failed', $error->get_error_message() );
	}

	/**
	 * The result of a search with nothing to find.
	 *
	 * @return array<string, mixed>
	 */
	private static function empty_result(): array {
		return array(
			'words'   => array(),
			'dropped' => array(),
			'matches' => array(),
			'mode'    => 'any',
			'total'   => 0,
			'rows'    => array(),
		);
	}
}
