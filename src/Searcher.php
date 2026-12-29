<?php
/**
 * One answer to "which posts match this text": words, common words, matches and ranked IDs (SPEC §8 F4 steps 1 to 5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Error;

/**
 * Used by QueryHook, "Test a search" and the CLI. At most four statements, all on our own tables, none on the posts table.
 */
final class Searcher {

	/** Most different query words used. */
	const MAX_WORDS = 8;

	/** Weight of each kind of match (SPEC F4 step 3). */
	const WEIGHTS = array(
		'whole'   => 1.0,
		'partial' => 0.6,
		'swapped' => 0.4,
		'typo1'   => 0.4,
		'typo2'   => 0.2,
		'synonym' => 0.8,
	);

	/**
	 * Searches the index.
	 *
	 * @param string               $text       What the visitor typed.
	 * @param string[]             $post_types Post types to answer for.
	 * @param array<string, mixed> $state      The state, as State::get() returned it.
	 * @param string               $language   A language code, or empty for every post.
	 * @return array<string, mixed>|WP_Error words, dropped, matches, mode, total, rows; or perfsearch_search_failed.
	 */
	public static function search( string $text, array $post_types, array $state, string $language = '' ) {
		$result = self::empty_result();
		$parsed = QueryParser::parse( $text );
		if ( ! Pairs::enabled() ) {
			// Phrase search is off: a quoted phrase is searched as its plain words (SPEC F8).
			$parsed['phrases'] = array();
		}
		$words = array_slice( $parsed['words'], 0, self::MAX_WORDS );
		$docs  = (int) ( $state['docs'] ?? 0 );

		$result['required'] = $parsed['required'];
		$result['excluded'] = $parsed['excluded'];
		$result['phrases']  = $parsed['phrases'];
		if ( ! $words || $docs < 1 ) {
			$result['words'] = $words;
			return $result;
		}

		// Required and phrase words match as whole words only and are never dropped as common (SPEC F8).
		$strict = array_values( array_unique( array_merge( $parsed['required'], ...$parsed['phrases'] ) ) );
		$loose  = array_values( array_diff( $words, $strict ) );
		// One statement on rules, and none unless the synonyms setting is on (SPEC F14). Synonyms are for loose words only.
		$synonyms = Rules::synonyms_for( $loose );
		$exact    = Dictionary::exact( array_values( array_unique( array_merge( $strict, self::with_swaps( $loose ), $parsed['excluded'], ...array_values( $synonyms ) ) ) ) );
		if ( is_wp_error( $exact ) ) {
			return self::failed( $exact );
		}
		$kept = self::drop_common( $words, $exact, $docs, $strict );
		if ( array_diff( $strict, array_keys( $exact ) ) ) {
			$result['words']   = $kept;
			$result['dropped'] = array_values( array_diff( $words, $kept ) );
			return $result;
		}

		$partial = Dictionary::prefixes( array_values( array_diff( $kept, $strict ) ) );
		if ( is_wp_error( $partial ) ) {
			return self::failed( $partial );
		}

		$typos = Dictionary::typos( array_values( array_diff( $kept, $strict ) ) );
		if ( is_wp_error( $typos ) ) {
			return self::failed( $typos );
		}

		$result['words']   = $kept;
		$result['dropped'] = array_values( array_diff( $words, $kept ) );
		$by_term           = self::collect( $kept, $exact, $partial, $typos, $strict, $synonyms );
		$result['matches'] = self::describe( $by_term );
		if ( ! array_filter( $by_term ) ) {
			return $result;
		}

		$avg    = (int) ( $state['total_len'] ?? 0 ) / $docs;
		$limit  = (int) apply_filters( 'perfsearch_max_results', 500 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		$ranked = Ranker::rank( array_values( $by_term ), $post_types, $docs, $avg, $limit, Weights::get(), $language, self::rules( $kept, $strict, $parsed, $exact ) );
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
	 * What the Ranker must enforce: required query indexes, left-out term IDs, phrase pair hashes and OR.
	 *
	 * @param string[]                          $kept   Words used, in order.
	 * @param string[]                          $strict Required and phrase words.
	 * @param array<string, mixed>              $parsed QueryParser::parse().
	 * @param array<string, array<string, int>> $exact  Whole-word look-up.
	 * @return array<string, mixed>
	 */
	private static function rules( array $kept, array $strict, array $parsed, array $exact ): array {
		$ids = array();
		foreach ( $parsed['excluded'] as $word ) {
			if ( isset( $exact[ $word ] ) ) {
				$ids[] = $exact[ $word ]['term_id'];
			}
		}
		return array(
			'required' => array_keys( array_intersect( $kept, $strict ) ),
			'excluded' => $ids,
			'pairs'    => array_map( array( Pairs::class, 'for_phrase' ), $parsed['phrases'] ),
			'any'      => $parsed['any'],
		);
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
	 * The query words and the swapped-letter variants of those that may be typo-matched.
	 *
	 * @param string[] $words Query words.
	 * @return string[]
	 */
	private static function with_swaps( array $words ): array {
		$all = $words;
		foreach ( $words as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) >= Dictionary::TYPO_MIN_CHARS && ! preg_match( '/\p{N}/u', $word ) ) {
				$all = array_merge( $all, Typos::swaps( $word ) );
			}
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Common words (in more than half the posts) are left out, unless every word is common.
	 *
	 * @param string[]                          $words  Query words.
	 * @param array<string, array<string, int>> $exact  Whole-word look-up.
	 * @param int                               $docs   Indexed posts.
	 * @param string[]                          $strict Required and phrase words, never dropped.
	 * @return string[]
	 */
	private static function drop_common( array $words, array $exact, int $docs, array $strict = array() ): array {
		$rare = array();
		foreach ( $words as $word ) {
			if ( in_array( $word, $strict, true ) || ! isset( $exact[ $word ] ) || $exact[ $word ]['doc_count'] <= $docs / 2 ) {
				$rare[] = $word;
			}
		}
		return $rare ? $rare : $words;
	}

	/**
	 * Per kept word: term_id => weight, kind, doc_count, term. The highest weight wins per term;
	 * at equal weight the earlier kind (whole, partial, swapped, typo) stays.
	 * A word that matched nothing still has an entry, empty, so Ranker counts it as a query word.
	 *
	 * @param string[]                                         $kept    Words used.
	 * @param array<string, array<string, int>>                $exact   Whole and swapped-letter matches by dictionary word.
	 * @param array<string, array<string, array<string, int>>> $partial Partial matches by query word.
	 * @param array<string, array<string, array<string, int>>> $typos   Typo matches by query word.
	 * @param string[]                                         $strict  Words that match as whole words only.
	 * @param array<string, string[]>                          $synonyms Synonym words by typed word.
	 * @return array<string, array<int, array<string, mixed>>> Keyed by query word, in the kept words' order.
	 */
	private static function collect( array $kept, array $exact, array $partial, array $typos, array $strict = array(), array $synonyms = array() ): array {
		$out = array();
		foreach ( $kept as $word ) {
			$terms = array();
			if ( isset( $exact[ $word ] ) ) {
				self::add( $terms, $word, $exact[ $word ], 'whole' );
			}
			if ( in_array( $word, $strict, true ) ) {
				$out[ $word ] = $terms;
				continue;
			}
			foreach ( $partial[ $word ] ?? array() as $term => $row ) {
				self::add( $terms, $term, $row, 'partial' );
			}
			if ( mb_strlen( $word, 'UTF-8' ) >= Dictionary::TYPO_MIN_CHARS && ! preg_match( '/\p{N}/u', $word ) ) {
				foreach ( Typos::swaps( $word ) as $variant ) {
					if ( isset( $exact[ $variant ] ) ) {
						self::add( $terms, $variant, $exact[ $variant ], 'swapped' );
					}
				}
			}
			foreach ( $typos[ $word ] ?? array() as $term => $row ) {
				self::add( $terms, $term, $row, 1 === $row['typos'] ? 'typo1' : 'typo2' );
			}
			foreach ( $synonyms[ $word ] ?? array() as $synonym ) {
				if ( isset( $exact[ $synonym ] ) && $exact[ $synonym ]['doc_count'] > 0 ) {
					self::add( $terms, $synonym, $exact[ $synonym ], 'synonym' );
				}
			}
			$out[ $word ] = $terms;
		}
		return $out;
	}

	/**
	 * Adds one match unless the term already matched with the same or a higher weight.
	 *
	 * @param array<int, array<string, mixed>> $terms Entries so far, by term_id.
	 * @param string                           $term  The dictionary word.
	 * @param array<string, int>               $row   term_id and doc_count.
	 * @param string                           $kind  whole, partial, swapped, typo1, typo2 or synonym.
	 */
	private static function add( array &$terms, string $term, array $row, string $kind ): void {
		$weight = self::WEIGHTS[ $kind ];
		$id     = $row['term_id'];
		if ( isset( $terms[ $id ] ) && $terms[ $id ]['weight'] >= $weight ) {
			return;
		}
		$terms[ $id ] = array(
			'weight'    => $weight,
			'whole'     => 'whole' === $kind,
			'kind'      => $kind,
			'doc_count' => $row['doc_count'],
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
					'kind'      => $entry['kind'],
					'doc_count' => $entry['doc_count'],
					'weight'    => $entry['weight'],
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
			'words'    => array(),
			'dropped'  => array(),
			'matches'  => array(),
			'mode'     => 'any',
			'total'    => 0,
			'rows'     => array(),
			'required' => array(),
			'excluded' => array(),
			'phrases'  => array(),
		);
	}
}
