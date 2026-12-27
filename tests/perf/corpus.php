<?php
/**
 * Creates the SPEC §10 corpus: 10,000 published posts of 200 words each.
 *
 * Run: wp eval-file tests/perf/corpus.php, on a site that is empty apart from the default posts; then
 * wp performant-search build. Words come from an 8,000-word generated vocabulary with a Zipf-like skew
 * (weight of rank r is 1/r). Seeded, so two runs give the same text.
 * Dev-only: tests/ is not in the release zip.
 *
 * @package Performant\SiteSearch
 */

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput, WordPress.NamingConventions.PrefixAllGlobals

const PERFSEARCH_CORPUS_SEED       = 20261224;
const PERFSEARCH_CORPUS_POSTS      = 10000;
const PERFSEARCH_CORPUS_WORDS      = 200;
const PERFSEARCH_CORPUS_VOCABULARY = 8000;
const PERFSEARCH_CORPUS_BATCH      = 500;

/**
 * The vocabulary: word 0 is the most frequent. Each word is unique (a letter code of its rank).
 *
 * @return string[]
 */
function perfsearch_corpus_vocabulary(): array {
	$words = array();
	for ( $i = 0; $i < PERFSEARCH_CORPUS_VOCABULARY; $i++ ) {
		$word = '';
		$n    = $i;
		do {
			$word .= chr( 97 + $n % 26 );
			$n     = intdiv( $n, 26 );
		} while ( $n > 0 );
		$words[] = 'w' . $word . 'x' . str_pad( (string) ( $i % 97 ), 2, '0', STR_PAD_LEFT ) . chr( 97 + ( $i * 7 ) % 26 );
	}
	return $words;
}

/**
 * Cumulative Zipf weights (1/rank), for picking a rank from a uniform draw.
 *
 * @return float[]
 */
function perfsearch_corpus_cumulative(): array {
	$total = 0.0;
	$cum   = array();
	for ( $r = 1; $r <= PERFSEARCH_CORPUS_VOCABULARY; $r++ ) {
		$total += 1 / $r;
		$cum[]  = $total;
	}
	return $cum;
}

/**
 * Index of the first cumulative weight at or above $x.
 *
 * @param float[] $cum Cumulative weights.
 * @param float   $x   Value in [0, total).
 * @return int
 */
function perfsearch_corpus_pick( array $cum, float $x ): int {
	$low  = 0;
	$high = count( $cum ) - 1;
	while ( $low < $high ) {
		$mid = intdiv( $low + $high, 2 );
		if ( $cum[ $mid ] < $x ) {
			$low = $mid + 1;
		} else {
			$high = $mid;
		}
	}
	return $low;
}

mt_srand( PERFSEARCH_CORPUS_SEED );
$vocabulary = perfsearch_corpus_vocabulary();
$cumulative = perfsearch_corpus_cumulative();
$total      = $cumulative[ count( $cumulative ) - 1 ];
$started    = microtime( true );

wp_defer_term_counting( true );
wp_suspend_cache_invalidation( true );
for ( $n = 1; $n <= PERFSEARCH_CORPUS_POSTS; $n++ ) {
	$text = array();
	for ( $w = 0; $w < PERFSEARCH_CORPUS_WORDS; $w++ ) {
		$text[] = $vocabulary[ perfsearch_corpus_pick( $cumulative, mt_rand() / mt_getrandmax() * $total ) ];
	}
	$id = wp_insert_post(
		array(
			'post_title'   => 'Corpus post ' . $n,
			'post_content' => implode( ' ', $text ),
			'post_status'  => 'publish',
			'post_type'    => 'post',
		)
	);
	if ( 0 === $n % PERFSEARCH_CORPUS_BATCH ) {
		wp_suspend_cache_invalidation( false );
		wp_cache_flush();
		wp_suspend_cache_invalidation( true );
		WP_CLI::log( sprintf( '%d posts, %.0f s', $n, microtime( true ) - $started ) );
	}
}
wp_suspend_cache_invalidation( false );
wp_defer_term_counting( false );
WP_CLI::success( sprintf( '%d posts in %.0f s.', PERFSEARCH_CORPUS_POSTS, microtime( true ) - $started ) );
